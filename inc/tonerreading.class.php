<?php
/**
 * PluginPrintgestionTonerreading — archivage horodaté des niveaux toner.
 *
 * Lit glpi_printers_cartridgeinfos (SNMP inventaire GLPI 11) et écrit un
 * snapshot dans glpi_plugin_printgestion_toner_readings à chaque passage cron.
 *
 * Gère les 3 types de valeurs SNMP : % numérique, "OK", "WARNING".
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionTonerreading extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_dashboard';

    /**
     * Niveau figé : un relevé au niveau inchangé est conservé, marqué suspect, quand
     * l'imprimante a imprimé au moins l'équivalent de ce nombre de points de pourcentage
     * (rendement de la cartouche / 100) depuis le relevé précédent.
     */
    const FROZEN_PERCENT_STEPS = 3;

    static function getTypeName($nb = 0) {
        return _n('Relevé toner', 'Relevés toner', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_toner_readings';
        }
        return parent::getTable($classname);
    }

    /**
     * Lecture d'une valeur SNMP (PluginPrintgestionSnmpadapter). Avec la propriété et
     * l'imprimante : règles par constructeur et pourcentage reconstitué depuis les états
     * bruts ; sinon lecture de la valeur seule (pourcentage, OK / WARNING, sentinelles
     * -1 / -2 / -3, jamais lues comme un pourcentage).
     * Retourne ['type', 'value' => int|null, 'usable' => bool].
     */
    public static function parseTonerValue(string $raw, string $property = '', int $printers_id = 0): array {
        return PluginPrintgestionSnmpadapter::parse($raw, $property, $printers_id);
    }

    /**
     * Enregistre un snapshot des niveaux toner actuels pour TOUTES les imprimantes.
     *
     * Optimisé pour 10k+ imprimantes :
     * - Dedup : ne stocke que si le niveau diffère du dernier relevé connu
     * - Bulk insert : 1 seule requête multi-lignes au lieu de N
     * - Unique key daily en BDD → les réinsertions même jour sont automatiquement ignorées
     */
    public static function snapshotAllPrinters(): int {
        global $DB;

        // Un inventaire reçu après un relevé manuel rend ce relevé caduc : retiré avant de photographier.
        PluginPrintgestionManualreading::supersedeByInventory();

        $table = self::getTable();
        // Normalisé à minuit du jour courant — garantit que 2 runs le même jour
        // produisent la même clé (printer, property, reading_date) → le unique key
        // daily déclenche ON DUPLICATE KEY UPDATE et overwrite au lieu de doublonner.
        $now = date('Y-m-d 00:00:00');

        // 1. Dernier relevé de chaque toner, en une requête : retrouvé par jointure sur sa date maximale (index
        //    uniq_daily), et non par la liste de toutes les dernières dates, qui ramenait presque toute la table.
        $latest_levels = [];
        $latest_pages  = [];
        $result = $DB->doQuery(
            "SELECT t.`printers_id`, t.`property_name`, t.`level_percent`, t.`total_pages`, t.`bw_pages`, t.`color_pages`"
            . " FROM `{$table}` t"
            . " INNER JOIN (SELECT `printers_id`, `property_name`, MAX(`reading_date`) AS `max_date` FROM `{$table}`"
            . " GROUP BY `printers_id`, `property_name`) m"
            . " ON m.`printers_id` = t.`printers_id` AND m.`property_name` = t.`property_name` AND m.`max_date` = t.`reading_date`"
        );
        while ($result && ($r = $DB->fetchAssoc($result))) {
            $key = $r['printers_id'] . '|' . $r['property_name'];
            $latest_levels[$key] = (int)$r['level_percent'];
            $latest_pages[$key]  = ['total' => (int)$r['total_pages'], 'bw' => (int)$r['bw_pages'], 'color' => (int)$r['color_pages']];
        }

        // Rendement par imprimante (pages par cartouche) : seuil de détection d'un niveau figé.
        $default_yield  = max(100, (int)(PluginPrintgestionConfig::getInstance()->fields['default_pages_per_cartridge'] ?? 5000));
        $printer_yields = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'pages_per_cartridge'],
            'FROM'   => 'glpi_plugin_printgestion_printer_thresholds',
            'WHERE'  => ['pages_per_cartridge' => ['>', 0]],
        ]) as $r) {
            $printer_yields[(int)$r['printers_id']] = (int)$r['pages_per_cartridge'];
        }

        // 2. Compteurs pages COURANTS (dernier relevé natif glpi_printerlogs) par imprimante, en une requête : jointure
        //    sur la date maximale (clé unique itemtype, items_id, date). Total/bw/color selon la logique universelle
        //    (même que printercoststab::getCountersForPeriod).
        $printer_counters = self::latestCounters();

        // 3. Niveaux lisibles de l'inventaire SNMP (sentinelles écartées, règles appliquées,
        //    pourcentages reconstitués) et préparation des inserts
        $to_insert = [];
        $slots     = [];
        foreach (PluginPrintgestionSnmpadapter::getLevels() as $pid => $properties) {
            foreach ($properties as $prop => $parsed) {
                $slots[] = [(int)$pid, (string)$prop, $parsed];
            }
        }
        // Entité et récursivité des imprimantes, portées par chaque relevé (cloisonnement natif).
        $scopes = [];
        if (!empty($slots)) {
            foreach ($DB->request([
                'SELECT' => ['id', 'entities_id', 'is_recursive'],
                'FROM'   => 'glpi_printers',
                'WHERE'  => ['id' => array_values(array_unique(array_column($slots, 0)))],
            ]) as $printer) {
                $scopes[(int) $printer['id']] = [(int) $printer['entities_id'], (int) $printer['is_recursive']];
            }
        }
        foreach ($slots as [$pid, $prop, $parsed]) {
            // Sans pourcentage (OK, WARNING, sentinelles) : rien à archiver ; l'alerte le juge sur son état
            // (Alert::slotStates(), WARNING et alertes « consommable » de l'imprimante).
            if (!$parsed['usable']) {
                continue;
            }
            $level = (int)$parsed['value'];
            $key   = $pid . '|' . $prop;

            $pc         = $printer_counters[$pid] ?? ['total' => 0, 'bw' => 0, 'color' => 0];
            $is_suspect = 0;

            // Niveau identique au dernier relevé stocké : relevé inutile… sauf si l'imprimante a
            // imprimé nettement plus que ce que représente un point de pourcentage. Niveau figé
            // suspect : conservé et marqué, plutôt qu'écarté (ses compteurs restent exploitables).
            // Dépendance notée (Déploiement Agent, correction 3), à traiter avec le moteur d'alertes, pas avant
            // les données du site pilote : l'alerte « imprimante qui ne remonte plus de niveaux » ne pourra reposer
            // sur cette table que lorsqu'un niveau inchangé sera gardé et marqué au lieu d'être écarté ici, et que
            // reading_date sera la date d'une vraie lecture SNMP (aujourd'hui : jour du passage de la tâche, copie
            // des valeurs courantes de GLPI, relues ou non). Voir DOC_TECHNIQUE, phase 5 du Déploiement Agent.
            if (isset($latest_levels[$key]) && $latest_levels[$key] === $level) {
                $counter   = in_array(PluginPrintgestionSnmpmapping::detectColor($prop), ['cyan', 'magenta', 'yellow'], true) ? 'color' : 'total';
                // Compteur de départ inconnu (0) ou revenu en arrière : pages imprimées inconnues, rien à conclure.
                $baseline  = (int) ($latest_pages[$key][$counter] ?? 0);
                $printed   = ($baseline > 0 && $pc[$counter] >= $baseline) ? $pc[$counter] - $baseline : 0;
                $threshold = self::FROZEN_PERCENT_STEPS * max(1, (int)round(($printer_yields[$pid] ?? $default_yield) / 100));
                if ($printed < $threshold) {
                    continue;
                }
                $is_suspect = 1;
            }

            $to_insert[] = [
                'printers_id'   => $pid,
                'property_name' => $prop,
                'level_percent' => $level,
                'total_pages'   => $pc['total'],
                'bw_pages'      => $pc['bw'],
                'color_pages'   => $pc['color'],
                'is_suspect'    => $is_suspect,
                'reading_date'  => $now,
                'entities_id'   => $scopes[$pid][0] ?? 0,
                'is_recursive'  => $scopes[$pid][1] ?? 0,
            ];
        }

        if (empty($to_insert)) {
            return 0;
        }

        // 4. Bulk insert — un seul INSERT ... VALUES (...), (...), ... ON DUPLICATE KEY UPDATE
        //    L'ON DUPLICATE protège contre le cas où 2 runs le même jour essaient d'insérer
        //    (unique key daily en BDD). On splitte en batchs de 500 pour éviter les limites
        //    de taille du paquet MySQL (max_allowed_packet).
        $inserted = 0;
        foreach (array_chunk($to_insert, 500) as $chunk) {
            $values_sql = [];
            foreach ($chunk as $ins) {
                $values_sql[] = sprintf(
                    "(%d, %s, %d, %d, %d, %d, %d, %s, %d, %d)",
                    $ins['printers_id'],
                    $DB->quote($ins['property_name']),
                    $ins['level_percent'],
                    $ins['total_pages'],
                    $ins['bw_pages'],
                    $ins['color_pages'],
                    $ins['is_suspect'],
                    $DB->quote($ins['reading_date']),
                    $ins['entities_id'],
                    $ins['is_recursive']
                );
            }
            $sql = "INSERT INTO `{$table}` "
                 . "(`printers_id`, `property_name`, `level_percent`, `total_pages`, `bw_pages`, `color_pages`, `is_suspect`, `reading_date`, `entities_id`, `is_recursive`) "
                 . "VALUES " . implode(', ', $values_sql)
                 . " ON DUPLICATE KEY UPDATE "
                 . "`level_percent` = VALUES(`level_percent`), "
                 . "`total_pages`   = VALUES(`total_pages`), "
                 . "`bw_pages`      = VALUES(`bw_pages`), "
                 . "`color_pages`   = VALUES(`color_pages`), "
                 . "`is_suspect`    = VALUES(`is_suspect`), "
                 . "`entities_id`   = VALUES(`entities_id`), "
                 . "`is_recursive`  = VALUES(`is_recursive`), "
                 . "`reading_date`  = VALUES(`reading_date`)";
            try {
                $DB->doQuery($sql);
                $inserted += count($chunk);
            } catch (Throwable $e) {
                // Un lot en échec ne bloque pas les suivants, mais les relevés perdus sont tracés.
                PluginPrintgestionLogger::error(
                    'Tonerreading::snapshotAllPrinters',
                    sprintf('Insertion d\'un lot de %d relevé(s) toner en échec : relevés non enregistrés.', count($chunk)),
                    $e
                );
            }
        }
        return $inserted;
    }

    /**
     * Compteurs d'une ligne de glpi_printerlogs selon la logique universelle (identique à
     * printercoststab::getCountersForPeriod) : total, noir, couleur.
     */
    public static function countersFromLog(array $row): array {
        $total_p  = (int) ($row['total_pages'] ?? 0);
        $bw_p     = (int) ($row['bw_pages'] ?? 0);
        $color_p  = (int) ($row['color_pages'] ?? 0);
        $color_pr = (int) ($row['color_prints'] ?? 0);
        $color_co = (int) ($row['color_copies'] ?? 0);
        $sum_gran = (int) ($row['bw_prints'] ?? 0) + $color_pr + (int) ($row['bw_copies'] ?? 0) + $color_co;
        $total    = max($total_p, $bw_p + $color_p, $sum_gran);
        $color    = max($color_p, $color_pr + $color_co);
        return ['total' => $total, 'bw' => max(0, $total - $color), 'color' => $color];
    }

    /**
     * Compteurs COURANTS (dernier relevé natif glpi_printerlogs) par imprimante, en une requête : jointure sur la date
     * maximale (clé unique itemtype, items_id, date). Tout le parc, ou ces imprimantes.
     *
     * @return array printers_id => ['total', 'bw', 'color']
     */
    public static function latestCounters(?array $printer_ids = null): array {
        global $DB;

        $filter = '';
        if ($printer_ids !== null) {
            $ids = array_values(array_unique(array_map('intval', $printer_ids)));
            if (empty($ids)) {
                return [];
            }
            $filter = ' AND `items_id` IN (' . implode(', ', $ids) . ')';
        }
        $out    = [];
        $result = $DB->doQuery(
            "SELECT l.`items_id`, l.`total_pages`, l.`bw_pages`, l.`color_pages`, l.`bw_prints`, l.`color_prints`, l.`bw_copies`, l.`color_copies`"
            . " FROM `glpi_printerlogs` l"
            . " INNER JOIN (SELECT `items_id`, MAX(`date`) AS `max_date` FROM `glpi_printerlogs` WHERE `itemtype` = 'Printer'" . $filter
            . " GROUP BY `items_id`) m"
            . " ON m.`items_id` = l.`items_id` AND m.`max_date` = l.`date`"
            . " WHERE l.`itemtype` = 'Printer'"
        );
        while ($result && ($row = $DB->fetchAssoc($result))) {
            $out[(int) $row['items_id']] = self::countersFromLog($row);
        }
        return $out;
    }

    /** Conservation des relevés : 400 jours, pour le graphique des cartouches sur l'année (calcul des alertes : 30 j). */
    const RETENTION_DAYS = 400;

    /**
     * Purge les relevés de plus de $days jours (par défaut RETENTION_DAYS) : de quoi tracer l'année en cours et la
     * comparer à la précédente dans le graphique des cartouches (PluginPrintgestionTonerchart). Par paquets (index
     * reading_date) : après une longue coupure de la tâche, le rattrapage ne bloque pas la table.
     *
     * @return int relevés effacés
     */
    public static function purgeOld(int $days = self::RETENTION_DAYS): int {
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$days} days"));
        return PluginPrintgestionPurge::deleteInBatches(self::getTable(), [
            'reading_date' => ['<', $cutoff],
        ], 'tonerreading');
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
