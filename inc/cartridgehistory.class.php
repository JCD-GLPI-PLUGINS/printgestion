<?php
/**
 * PluginPrintgestionCartridgehistory — Point 3 : détection automatique des
 * changements de cartouches via analyse des hausses de niveau toner.
 *
 * Algorithme : pour chaque imprimante × propriété toner,
 *   level_t = relevé actuel, level_t-1 = relevé le plus récent précédent.
 *   si level_t - level_t-1 >= detection_delta (%) → changement détecté.
 *
 * Le seuil detection_delta est paramétrable dans la configuration (défaut 20%).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionCartridgehistory extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_dashboard';

    static function getTypeName($nb = 0) {
        return _n('Historique cartouche', 'Historiques cartouches', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_cartridge_history';
        }
        return parent::getTable($classname);
    }

    /**
     * Boucle sur toutes les imprimantes × propriétés et détecte les changements.
     * À appeler juste après PluginPrintgestionTonerreading::snapshotAllPrinters().
     *
     * @param ?int[] $printer_ids null : tout le parc (tâche quotidienne) ; sinon ces imprimantes seulement (relevé
     *                            manuel : la même détection, sans reparcourir tout le parc pendant la page).
     * @return int Nombre de changements détectés.
     */
    public static function detectChanges(?array $printer_ids = null): int {
        global $DB;

        $config         = PluginPrintgestionConfig::getInstance();
        $delta_threshold = max(1, min(100, (int)($config->fields['detection_delta'] ?? 20)));

        $detected = 0;
        $started  = microtime(true);

        // Type d'alerte « posée avant l'envoi » posé dans la colonne énumérée avant toute transaction (un ALTER TABLE
        // en pleine transaction la validerait à moitié).
        if (PluginPrintgestionConfig::getTonerSetting('early_install_alert') === 1) {
            try {
                PluginPrintgestionExpedition::ensureEarlyInstallType();
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('cartouches', 'Type d\'alerte « posée avant l\'envoi » non ajouté : ces alertes attendront.', $e);
            }
        }

        // Les deux derniers relevés de chaque toner, en UNE requête (ROW_NUMBER : MariaDB 10.6 / MySQL 8, versions
        // exigées par GLPI) au lieu d'une par toner. Toners d'au moins deux relevés seulement, du plus récent au précédent.
        $where = '';
        if ($printer_ids !== null) {
            $where = ' WHERE `printers_id` IN (' . implode(', ', array_map('intval', $printer_ids) ?: [0]) . ')';
        }
        $result = $DB->doQuery(
            'SELECT `printers_id`, `property_name`, `id`, `level_percent`, `reading_date` FROM ('
            . 'SELECT `printers_id`, `property_name`, `id`, `level_percent`, `reading_date`,'
            . ' ROW_NUMBER() OVER (PARTITION BY `printers_id`, `property_name` ORDER BY `reading_date` DESC) AS `rn`'
            . ' FROM `glpi_plugin_printgestion_toner_readings`' . $where
            . ') x WHERE `rn` <= 2 ORDER BY `printers_id`, `property_name`, `rn`'
        );
        $last_two = [];
        while ($result && ($r = $DB->fetchAssoc($result))) {
            $last_two[(int) $r['printers_id'] . '|' . $r['property_name']][] = $r;
        }

        foreach ($last_two as $twoLast) {
            $printers_id = (int)$twoLast[0]['printers_id'];
            $property    = (string)$twoLast[0]['property_name'];

            if (count($twoLast) < 2) {
                continue;
            }

            $current  = $twoLast[0];
            $previous = $twoLast[1];

            $delta = (int)$current['level_percent'] - (int)$previous['level_percent'];
            if ($delta < $delta_threshold) {
                continue;
            }

            // Hausse significative détectée → changement de cartouche
            // Vérifier qu'on n'a pas déjà enregistré ce changement (idempotence)
            $alreadyLogged = $DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => [
                    'printers_id'    => $printers_id,
                    'toner_property' => $property,
                    'date_install'   => $current['reading_date'],
                ],
                'LIMIT' => 1,
            ])->current();

            if (is_array($alreadyLogged)) {
                continue;
            }

            // Une pose = une transaction : une erreur au milieu (historique écrit, envoi pas clos) ne laisse rien à
            // moitié — tout est repris au passage suivant, et l'erreur est journalisée.
            $DB->beginTransaction();
            $in_transaction = true;
            try {
                self::recordChange($printers_id, $property, $current, $previous);
                $DB->commit();
                $in_transaction = false;
                $detected++;
            } catch (Throwable $e) {
                if ($in_transaction) {
                    try {
                        $DB->rollBack();
                    } catch (Throwable $rollback_error) {
                        PluginPrintgestionLogger::error('cartouches', 'Annulation impossible après une pose en échec.', $rollback_error);
                    }
                }
                PluginPrintgestionLogger::error('cartouches', sprintf(
                    'Pose détectée sur l\'imprimante #%d (%s) le %s non enregistrée : reprise au passage suivant.',
                    $printers_id,
                    $property,
                    (string) $current['reading_date']
                ), $e);
            }
        }

        if ($printer_ids === null) {
            PluginPrintgestionLogger::duration('cartouches', 'Détection des changements de cartouche (tout le parc)', $started, sprintf('%d changement(s)', $detected));
        }
        return $detected;
    }

    /** Toner devenu chiffrable après la livraison : au moins ce niveau pour y voir la cartouche neuve. */
    const STATE_INSTALL_MIN_LEVEL = 50;

    /** Lecture de l'imprimante (inventaire, sonde) assez récente pour juger son état : jours. */
    const STATE_FRESH_DAYS = 2;

    /**
     * Pose d'un toner sans pourcentage (réglage state_install_detect) : aucune hausse de niveau ne la montre, la
     * commande restait en cours et son verrou bloquait l'alerte suivante. Une cartouche LIVRÉE (commandée sur l'état
     * de l'imprimante) dont le toner n'est plus dit presque vide ni vide — ou se chiffre maintenant à
     * STATE_INSTALL_MIN_LEVEL % ou plus — par une lecture faite après la livraison et récente : posée, par le même
     * chemin qu'une pose détectée, journalisé. Jamais un envoi pas encore livré (secouer une cartouche efface un
     * « presque vide » quelques jours).
     *
     * @return int poses constatées
     */
    public static function detectStateInstalls(?string $now = null): int {
        global $DB;

        if (PluginPrintgestionConfig::getTonerSetting('state_install_detect') !== 1
            || PluginPrintgestionConfig::getTonerSetting('state_alerts') !== 1) {
            return 0;
        }
        $now   ??= date('Y-m-d H:i:s');
        $fresh   = date('Y-m-d H:i:s', strtotime($now) - self::STATE_FRESH_DAYS * DAY_TIMESTAMP);
        $orders  = iterator_to_array($DB->request([
            'SELECT' => ['id', 'printers_id', 'toner_property', 'date_delivered'],
            'FROM'   => PluginPrintgestionExpedition::getTable(),
            'WHERE'  => ['statut' => PluginPrintgestionExpedition::STATUS_DELIVERED, 'level_at_alert' => null, 'NOT' => ['date_delivered' => null]],
        ]), false);
        if (empty($orders)) {
            return 0;
        }
        $printer_ids = array_values(array_unique(array_map(static fn(array $e): int => (int) $e['printers_id'], $orders)));
        $read   = self::getLastReads($printer_ids);
        $levels = PluginPrintgestionSnmpadapter::getLevels($printer_ids);
        $states = PluginPrintgestionAlert::currentSlotStates($printer_ids);

        $detected = 0;
        foreach ($orders as $e) {
            $pid      = (int) $e['printers_id'];
            $property = (string) $e['toner_property'];
            $last     = $read[$pid] ?? '';
            $parsed   = $levels[$pid][$property] ?? null;
            if (!self::isStateCleared($last, (string) $e['date_delivered'], $fresh, $states[$pid][$property] ?? null, $parsed)) {
                continue;
            }
            $level = !empty($parsed['usable']) ? (int) $parsed['value'] : null;
            $DB->beginTransaction();
            $in_transaction = true;
            try {
                self::recordStateInstall($pid, $property, $level, $now);
                $DB->commit();
                $in_transaction = false;
                $detected++;
                PluginPrintgestionLogger::warning('cartouches', sprintf(
                    'Expédition #%d livrée : toner %s de l\'imprimante #%d plus signalé presque vide ni vide (lecture du %s) — pose constatée.',
                    (int) $e['id'],
                    $property,
                    $pid,
                    $last
                ));
            } catch (Throwable $exception) {
                if ($in_transaction) {
                    try {
                        $DB->rollBack();
                    } catch (Throwable $rollback_error) {
                        PluginPrintgestionLogger::error('cartouches', 'Annulation impossible après une pose en échec.', $rollback_error);
                    }
                }
                PluginPrintgestionLogger::error('cartouches', sprintf('Pose du toner %s de l\'imprimante #%d non enregistrée : reprise au passage suivant.', $property, $pid), $exception);
            }
        }
        if ($detected > 0) {
            PluginPrintgestionAlert::invalidateCache();
        }
        return $detected;
    }

    /** Dernière lecture réelle de chaque imprimante, inventaire ou relevé d'état de la sonde : printers_id => date. */
    public static function getLastReads(array $printer_ids): array {
        global $DB;

        $read = [];
        foreach ($DB->request(['SELECT' => ['id', 'last_inventory_update'], 'FROM' => 'glpi_printers', 'WHERE' => ['id' => $printer_ids]]) as $p) {
            $read[(int) $p['id']] = (string) ($p['last_inventory_update'] ?? '');
        }
        $states_table = 'glpi_plugin_printgestion_printerstates';
        if ($DB->tableExists($states_table)) {
            foreach ($DB->request(['SELECT' => ['printers_id', 'date_answer'], 'FROM' => $states_table, 'WHERE' => ['printers_id' => $printer_ids]]) as $s) {
                $read[(int) $s['printers_id']] = max($read[(int) $s['printers_id']] ?? '', (string) ($s['date_answer'] ?? ''));
            }
        }
        return $read;
    }

    /**
     * Le toner d'une cartouche livrée a-t-il quitté son état « presque vide / vide » ? Lecture de l'imprimante après la
     * livraison ET récente (une imprimante muette garde son dernier état, une alerte vieillie n'efface rien), plus
     * aucun état bas, et — s'il se chiffre maintenant — au moins STATE_INSTALL_MIN_LEVEL %. « WARNING » (niveau
     * inconnu : bac de récupération, tambour) ne prouve rien.
     */
    public static function isStateCleared(string $last_read, string $date_delivered, string $fresh_after, ?string $state, ?array $parsed): bool {
        if ($last_read === '' || $last_read <= $date_delivered || $last_read < $fresh_after || $state !== null
            || ($parsed['type'] ?? '') === 'warning') {
            return false;
        }
        return empty($parsed['usable']) || (int) $parsed['value'] >= self::STATE_INSTALL_MIN_LEVEL;
    }

    /** Pose d'un toner sans pourcentage : le même chemin qu'une pose détectée (historique, natives, envoi clos). */
    private static function recordStateInstall(int $printers_id, string $property, ?int $level, string $now): void {
        global $DB;

        PluginPrintgestionAlert::onInstall($printers_id, $property);
        $counter = self::getPrinterPagesCounter($printers_id);
        $DB->update(self::getTable(), [
            'date_removal'               => $now,
            'printer_counter_at_removal' => $counter,
        ], ['printers_id' => $printers_id, 'toner_property' => $property, 'date_removal' => null]);
        $DB->insert(self::getTable(), PluginPrintgestionEntityscope::forPrinter($printers_id) + [
            'printers_id'                => $printers_id,
            'toner_property'             => $property,
            'toner_color'                => PluginPrintgestionSnmpmapping::detectColor($property),
            'level_at_install'           => $level,
            'date_install'               => $now,
            'printer_counter_at_install' => $counter,
            'is_detected'                => 1,
        ]);
        self::syncNativeCartridges($printers_id, $property, $now, $counter);
        PluginPrintgestionExpedition::markInstalledOnDetection($printers_id, $property, $now, $level);
        self::resolveWrongPrinterAlertsForIntended($printers_id, $property);
    }

    /**
     * Rendement du cycle qui se termine, mesuré sur le compteur que l'estimation prend pour ce toner : couleur pour
     * cyan, magenta et jaune, noir sinon, total si l'imprimante ne sépare pas. Mesurer sur le total un toner couleur
     * rendait des estimations 3 à 5 fois trop optimistes.
     *
     * @param array  $first premier relevé du cycle (pose)
     * @param array  $last  dernier relevé fiable du cycle (avant la nouvelle pose)
     * @return ?array ['yield' => pages par point, 'pages' => int, 'counter' => bw|color|total] ; null : pas mesurable
     *                (moins de 10 points consommés, compteur de départ inconnu ou revenu en arrière)
     */
    public static function measureCycleYield(array $first, array $last, string $color): ?array {
        $is_color = in_array($color, ['cyan', 'magenta', 'yellow'], true);
        $key      = $is_color ? 'color_pages' : 'bw_pages';
        $counter  = $is_color ? 'color' : 'bw';
        $start    = (int) ($first[$key] ?? 0);
        $end      = (int) ($last[$key] ?? 0);
        if ($end === 0 && (int) ($last['total_pages'] ?? 0) > 0) {
            $start   = (int) ($first['total_pages'] ?? 0);
            $end     = (int) $last['total_pages'];
            $counter = 'total';
        }
        $points = (int) ($first['level_percent'] ?? 0) - (int) ($last['level_percent'] ?? 0);
        $pages  = $end - $start;
        if ($points < 10 || $start <= 0 || $pages <= 0) {
            return null;
        }
        return ['yield' => round($pages / $points, 2), 'pages' => $pages, 'counter' => $counter];
    }

    /**
     * Une pose détectée : cartouche précédente close (et son rendement mesuré), nouvelle cartouche ouverte, cartouches
     * natives, envoi en cours clos (ou « posée avant l'envoi » s'il attend encore), alertes obsolètes résolues. À
     * exécuter en transaction.
     */
    private static function recordChange(int $printers_id, string $property, array $current, array $previous): void {
        global $DB;

        // Nouvelle cartouche : sa mise en veille et un « niveau figé suspect » forcé à la main ne valent plus pour elle.
        PluginPrintgestionAlert::onInstall($printers_id, $property);

        // ══════════════════════════════════════════════════════════════
        //  Check "mauvaise imprimante" :
        //  uniquement si CETTE imprimante n'attendait aucun envoi pour ce toner
        //  (sinon la cartouche posée est la sienne) et qu'un envoi EN COURS
        //  existe sur une AUTRE imprimante de la MÊME entité → alerte
        //  wrong_printer. La pose est tout de même enregistrée dans l'historique
        //  ci-dessous : elle ouvre la garde anti-double-envoi de cette imprimante.
        // ══════════════════════════════════════════════════════════════
        $wrong_printer_alert_id = PluginPrintgestionExpedition::getActiveForPrinterProperty($printers_id, $property) === null
            ? self::detectAndLogWrongPrinter(
                $printers_id,
                $property,
                (int)$current['level_percent'],
                (string)$current['reading_date']
            )
            : 0;

        // Clôture la cartouche précédente (si existe)
        $openEntry = $DB->request([
            'SELECT' => ['id', 'level_at_install', 'printer_counter_at_install', 'date_install'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'printers_id'    => $printers_id,
                'toner_property' => $property,
                'date_removal'   => null,
            ],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();

        // Résout le type de cartouche
        $mapping = PluginPrintgestionSnmpmapping::resolveForPrinter($printers_id, $property);
        $color   = is_array($mapping) ? (string)($mapping['toner_color'] ?? 'black') : 'black';
        // Couleur du compteur : celle du mapping, sinon celle du nom de l'emplacement (comme l'estimation).
        $counter_color = $color !== 'other' && is_array($mapping) ? $color : PluginPrintgestionSnmpmapping::detectColor($property);

        // Récupère le dernier compteur pages imprimées — avec fallback natif GLPI
        $currentCounter = self::getPrinterPagesCounter($printers_id);

        if (is_array($openEntry)) {
            $pagesPrinted = null;
            if (isset($openEntry['printer_counter_at_install'])) {
                $pagesPrinted = max(0, $currentCounter - (int)$openEntry['printer_counter_at_install']);
            }
            $DB->update(self::getTable(), [
                'level_at_removal'           => (int)$previous['level_percent'],
                'date_removal'               => $current['reading_date'],
                'printer_counter_at_removal' => $currentCounter,
                'pages_printed'              => $pagesPrinted,
            ], ['id' => (int)$openEntry['id']]);

            // ── Mémoization du yield mesuré pour le cycle qui vient de se terminer ──
            // Sur les relevés du cycle (premier, dernier fiable), et sur le compteur de CE toner : le prochain
            // cycle a une estimation juste dès le 1er relevé, et le modèle d'imprimante une moyenne de plus.
            $cycle = iterator_to_array($DB->request([
                'SELECT' => ['level_percent', 'reading_date', 'total_pages', 'bw_pages', 'color_pages', 'is_suspect'],
                'FROM'   => PluginPrintgestionTonerreading::getTable(),
                'WHERE'  => [
                    'printers_id'   => $printers_id,
                    'property_name' => $property,
                    ['reading_date' => ['>=', (string) $openEntry['date_install']]],
                    ['reading_date' => ['<=', (string) $previous['reading_date']]],
                ],
                'ORDER'  => ['reading_date ASC'],
            ]), false);
            $reliable = array_values(array_filter($cycle, static fn(array $r) => empty($r['is_suspect'])));
            $measure  = count($reliable) >= 2 ? self::measureCycleYield($reliable[0], end($reliable), $counter_color) : null;
            if ($measure !== null) {
                $yield_row = PluginPrintgestionEntityscope::forPrinter($printers_id) + [
                    'printers_id'       => $printers_id,
                    'property_name'     => $property,
                    'yield_per_percent' => $measure['yield'],
                    'cycle_pages'       => $measure['pages'],
                    'cycle_start_date'  => (string) $openEntry['date_install'],
                    'cycle_end_date'    => (string)$current['reading_date'],
                ];
                if ($DB->fieldExists('glpi_plugin_printgestion_historical_yields', 'counter')) {
                    $yield_row['counter'] = $measure['counter'];
                }
                $DB->insert('glpi_plugin_printgestion_historical_yields', $yield_row);
            }
        }

        // Nouvelle entrée d'installation : pose réellement détectée (is_detected = 1,
        // contrairement aux lignes d'amorçage) — point de départ de la garde.
        $DB->insert(self::getTable(), PluginPrintgestionEntityscope::forPrinter($printers_id) + [
            'printers_id'                => $printers_id,
            'toner_property'             => $property,
            'toner_color'                => $color,
            'level_at_install'           => (int)$current['level_percent'],
            'date_install'               => $current['reading_date'],
            'printer_counter_at_install' => $currentCounter,
            'is_detected'                => 1,
        ]);

        if ($wrong_printer_alert_id > 0) {
            // Cartouche d'un envoi destiné à une autre imprimante : cartouches natives
            // et clôture de l'envoi sont faites à la réattribution.
            return;
        }

        // Sync avec les tables natives GLPI (glpi_cartridges) :
        // → GLPI affiche nativement "Cartouches en cours" / "Cartouches usagées"
        //    dans l'onglet Cartouches de la fiche imprimante.
        // Le paramètre cartridge_type n'est plus utilisé (le résolveur lit le mapping).
        self::syncNativeCartridges(
            $printers_id,
            $property,
            $current['reading_date'],
            $currentCounter
        );

        // Pose détectée : clôt l'envoi en cours de cette imprimante et de ce toner — s'il est parti. Encore en
        // attente : la commande est gardée, une alerte laisse le technicien décider.
        PluginPrintgestionExpedition::markInstalledOnDetection($printers_id, $property, (string)$current['reading_date'], (int) $current['level_percent']);

        // Auto-résolution des alertes wrong_printer qui pointaient vers cette
        // imprimante : elle vient enfin de recevoir sa cartouche, donc les alertes
        // disant "cartouche attendue ici, détectée ailleurs" sont obsolètes.
        self::resolveWrongPrinterAlertsForIntended($printers_id, $property);
    }

    /**
     * Détecte le cas « mauvaise imprimante » et crée une alerte wrong_printer : une
     * proposition à confirmer par un humain, jamais une réattribution automatique.
     *
     * Rapprochement strict, pour ne jamais conclure à tort qu'un envoi a été posé ailleurs :
     *   - envoi déjà parti (expédié, en transit ou livré) dans la fenêtre de détection ;
     *     jamais un envoi encore en attente, dont la cartouche n'a pas pu être posée ;
     *   - autre imprimante de la même entité, pour la même propriété SNMP ;
     *   - même site de livraison (racine du lieu) ;
     *   - même référence de cartouche, résolue pour les deux imprimantes.
     * Site ou référence inconnus : aucun rapprochement.
     *
     * Retourne l'ID de l'alerte créée, ou 0 si pas de cas wrong_printer.
     *
     * Anti-doublon : si une alerte wrong_printer non résolue existe déjà pour
     * ce couple (detected_printer, property), on la retourne sans en créer une
     * nouvelle.
     */
    public static function detectAndLogWrongPrinter(
        int $detected_printers_id,
        string $property,
        int $level_at_detection,
        string $detected_at
    ): int {
        global $DB;

        $config = PluginPrintgestionConfig::getInstance();
        $lookback_days = max(1, (int)($config->fields['wrong_printer_lookback_days'] ?? 30));
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$lookback_days} days"));

        // Entité, site et référence de l'imprimante détectée
        $detectedRow = $DB->request([
            'SELECT' => ['entities_id', 'locations_id'],
            'FROM'   => 'glpi_printers',
            'WHERE'  => ['id' => $detected_printers_id],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($detectedRow)) {
            return 0;
        }
        $detected_entity = (int)$detectedRow['entities_id'];
        $detected_site   = PluginPrintgestionDemande::getSiteLocationId((int)$detectedRow['locations_id']);
        $detected_ref    = (int)PluginPrintgestionSnmpmapping::resolveCartridge($detected_printers_id, $property)['cartridgeitems_id'];
        if ($detected_site <= 0 || $detected_ref <= 0) {
            return 0;
        }

        // Envoi parti le plus récent pour une autre imprimante du même site, même référence
        $expedition = null;
        foreach ($DB->request([
            'SELECT'    => ['e.id', 'e.printers_id', 'p.locations_id'],
            'FROM'      => 'glpi_plugin_printgestion_expeditions AS e',
            'INNER JOIN'=> [
                'glpi_printers AS p' => [
                    'ON' => ['e' => 'printers_id', 'p' => 'id'],
                ],
            ],
            'WHERE' => [
                'e.toner_property' => $property,
                'e.printers_id'    => ['<>', $detected_printers_id],
                'p.entities_id'    => $detected_entity,
                'e.date_alert'     => ['>=', $cutoff],
                'e.statut'         => PluginPrintgestionExpedition::DEPARTED_STATUSES,
            ],
            'ORDER' => ['e.date_alert DESC'],
        ]) as $candidate) {
            if (PluginPrintgestionDemande::getSiteLocationId((int)$candidate['locations_id']) !== $detected_site) {
                continue;
            }
            if ((int)PluginPrintgestionSnmpmapping::resolveCartridge((int)$candidate['printers_id'], $property)['cartridgeitems_id'] !== $detected_ref) {
                continue;
            }
            $expedition = $candidate;
            break;
        }

        if ($expedition === null) {
            return 0; // Pas de cas wrong_printer
        }

        $intended_printers_id = (int)$expedition['printers_id'];
        $expeditions_id       = (int)$expedition['id'];

        // Anti-doublon : alerte non résolue déjà présente ?
        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_plugin_printgestion_alerts',
            'WHERE'  => [
                'alert_type'           => 'wrong_printer',
                'detected_printers_id' => $detected_printers_id,
                'intended_printers_id' => $intended_printers_id,
                'toner_property'       => $property,
                'is_resolved'          => 0,
            ],
            'LIMIT' => 1,
        ])->current();

        if (is_array($existing)) {
            return (int)$existing['id'];
        }

        $DB->insert('glpi_plugin_printgestion_alerts', PluginPrintgestionEntityscope::forPrinter($detected_printers_id) + [
            'alert_type'           => 'wrong_printer',
            'printers_id'          => $detected_printers_id,
            'detected_printers_id' => $detected_printers_id,
            'intended_printers_id' => $intended_printers_id,
            'expeditions_id'       => $expeditions_id,
            'toner_property'       => $property,
            'level_percent'        => $level_at_detection,
            'date_alert'           => $detected_at,
            'is_resolved'          => 0,
            'mail_sent'            => 0,
        ]);

        return (int)$DB->insertId();
    }

    /**
     * Auto-résolution d'une alerte wrong_printer quand une hausse est détectée
     * sur l'imprimante prévue (scénario chemin A : le client a remis la cartouche
     * à la bonne place physiquement).
     */
    public static function resolveWrongPrinterAlertsForIntended(int $intended_printers_id, string $property): void {
        global $DB;

        $DB->update('glpi_plugin_printgestion_alerts', [
            'is_resolved' => 1,
        ], [
            'alert_type'           => 'wrong_printer',
            'intended_printers_id' => $intended_printers_id,
            'toner_property'       => $property,
            'is_resolved'          => 0,
        ]);
    }

    /**
     * Retourne le compteur total de pages d'une imprimante avec fallback robuste :
     *   1. Dernière ligne de glpi_printerlogs (collectée par l'agent)
     *   2. glpi_printers.last_pages_counter (valeur live de l'agent)
     *   3. 0 si rien de dispo
     */
    public static function getPrinterPagesCounter(int $printers_id): int {
        global $DB;

        // 1. glpi_printerlogs (historique détaillé)
        $row = $DB->request([
            'SELECT' => ['total_pages'],
            'FROM'   => 'glpi_printerlogs',
            'WHERE'  => [
                'itemtype' => 'Printer',
                'items_id' => $printers_id,
            ],
            'ORDER'  => ['date DESC'],
            'LIMIT'  => 1,
        ])->current();
        if (is_array($row) && (int)($row['total_pages'] ?? 0) > 0) {
            return (int)$row['total_pages'];
        }

        // 2. glpi_printers.last_pages_counter (fallback natif)
        $row = $DB->request([
            'SELECT' => ['last_pages_counter'],
            'FROM'   => 'glpi_printers',
            'WHERE'  => ['id' => $printers_id],
            'LIMIT'  => 1,
        ])->current();
        if (is_array($row)) {
            return (int)($row['last_pages_counter'] ?? 0);
        }

        return 0;
    }

    /**
     * Ouvre une cartouche native sur une imprimante, par la classe Cartridge de GLPI.
     *
     * add() puis update() : Cartridge::prepareInputForAdd() ne garde de l'entrée que la référence — l'entité et la date
     * d'entrée viennent d'elle, comme l'ajout au stock de l'écran natif. Pas install() : elle prendrait une cartouche du
     * stock réel de l'administrateur, et une détection SNMP n'a pas à consommer son stock. La trace posée sur
     * l'imprimante est celle d'install(), avec son texte traduit par GLPI.
     *
     * @return int identifiant de la cartouche ; 0 si GLPI a refusé (elle n'est alors pas laissée à moitié créée)
     */
    private static function openNativeCartridge(int $cartridgeitems_id, int $printers_id, string $date, int $pages): int {
        $cartridge = new Cartridge();
        $id        = (int) $cartridge->add(['cartridgeitems_id' => $cartridgeitems_id]);
        if ($id <= 0) {
            return 0;
        }
        if (!$cartridge->update(['id' => $id, 'printers_id' => $printers_id, 'date_in' => $date, 'date_use' => $date, 'pages' => $pages])) {
            $cartridge->delete(['id' => $id], true);
            return 0;
        }
        Log::history($printers_id, Printer::class, ['0', '', __('Installing a cartridge')], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
        return $id;
    }

    /**
     * Clôt une cartouche native, par la classe Cartridge de GLPI.
     *
     * update() plutôt qu'uninstall() : uninstall() prend le dernier compteur enregistré sur l'imprimante, alors que le
     * plugin a déjà le plus récent (le journal des pages). GLPI stocke dans « pages » le compteur de l'imprimante au
     * moment de la clôture, pas un écart. La trace posée sur l'imprimante est celle d'uninstall().
     */
    private static function closeNativeCartridge(int $cartridges_id, int $printers_id, string $date, int $pages): bool {
        $cartridge = new Cartridge();
        if (!$cartridge->update(['id' => $cartridges_id, 'date_out' => $date, 'pages' => $pages])) {
            return false;
        }
        Log::history($printers_id, Printer::class, ['0', '', __('Uninstalling a cartridge')], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);
        return true;
    }

    /**
     * Bootstrap initial : pour chaque imprimante × propriété toner usable,
     * crée une entrée native glpi_cartridges "en cours d'utilisation" si aucune
     * n'existe déjà. Idempotent : skip les couples déjà présents.
     *
     * Appelé depuis le cron snapshot pour donner une visibilité immédiate dans
     * l'onglet Cartouches natif de GLPI, sans attendre une détection de changement.
     *
     * @return int Nombre de cartouches natives créées.
     */
    public static function bootstrapNativeCartridges(): int {
        global $DB;

        $created = 0;

        // Toutes les propriétés SNMP live avec valeur exploitable
        $rows = iterator_to_array($DB->request([
            'SELECT' => ['ci.printers_id', 'ci.property', 'ci.value', 'ci.date_creation', 'p.entities_id'],
            'FROM'   => 'glpi_printers_cartridgeinfos AS ci',
            'INNER JOIN' => [
                'glpi_printers AS p' => [
                    'ON' => ['ci' => 'printers_id', 'p' => 'id'],
                ],
            ],
            'WHERE'  => [
                'p.is_deleted'  => 0,
                'p.is_template' => 0,
            ],
        ]), false);

        // Tout le parc d'un coup, en quelques requêtes : niveaux lisibles, références des cartouches, cartouches natives
        // actives et lignes internes ouvertes. La boucle ne lit plus la base que pour une cartouche à créer.
        PluginPrintgestionSnmpadapter::getLevels(array_values(array_unique(array_map(static fn(array $r) => (int) $r['printers_id'], $rows))));
        $usable = [];
        foreach ($rows as $r) {
            $parsed = PluginPrintgestionTonerreading::parseTonerValue((string)$r['value'], (string)$r['property'], (int)$r['printers_id']);
            if ($parsed['usable']) {
                $usable[] = $r + ['_parsed' => $parsed];
            }
        }
        PluginPrintgestionSnmpmapping::preloadResolutions(array_map(static fn(array $r) => [(int) $r['printers_id'], (string) $r['property']], $usable));
        $active_native = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'cartridgeitems_id'],
            'FROM'   => 'glpi_cartridges',
            'WHERE'  => ['date_out' => null, 'printers_id' => ['>', 0]],
        ]) as $cartridge) {
            $active_native[(int) $cartridge['printers_id'] . '|' . (int) $cartridge['cartridgeitems_id']] = true;
        }
        $open_internal = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'toner_property'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['date_removal' => null],
        ]) as $entry) {
            $open_internal[(int) $entry['printers_id'] . '|' . mb_strtolower((string) $entry['toner_property'])] = true;
        }

        foreach ($usable as $r) {
            $printers_id = (int)$r['printers_id'];
            $property    = (string)$r['property'];

            // Résolution stricte (modèle obligatoire) : pas de cartouche native sans référence sûre.
            $cartridgeitems_id = PluginPrintgestionSnmpmapping::resolveCartridgeItemForSnmp($printers_id, $property);
            if ($cartridgeitems_id <= 0) {
                continue;
            }

            // Déjà une cartouche active pour ce couple (printer, cartridgeitems_id) ?
            if (isset($active_native[$printers_id . '|' . $cartridgeitems_id])) {
                continue;
            }

            // Création : on utilise la date_creation SNMP comme date d'installation
            // (première fois que l'agent a vu cette propriété = approximation raisonnable)
            $date_creation_snmp = (string)($r['date_creation'] ?? '');
            $install_date = ($date_creation_snmp !== '' && $date_creation_snmp !== '0000-00-00 00:00:00')
                ? substr($date_creation_snmp, 0, 10)
                : date('Y-m-d');
            // Compteur imprimante actuel (utilisé pour la cartouche native ET
            // pour la ligne miroir interne — une seule query)
            $current_counter = self::getPrinterPagesCounter($printers_id);

            if (self::openNativeCartridge($cartridgeitems_id, $printers_id, $install_date, $current_counter) <= 0) {
                continue;
            }
            $active_native[$printers_id . '|' . $cartridgeitems_id] = true;

            // Création miroir dans la table interne — sert à suivre level_at_install
            // et à garder un historique SNMP cohérent au prochain changement.
            $internal_key = $printers_id . '|' . mb_strtolower($property);
            if (!isset($open_internal[$internal_key])) {
                $open_internal[$internal_key] = true;
                // Niveau à l'install : la valeur live, déjà lue
                $parsed_live = $r['_parsed'];
                $level_at_install = $parsed_live['usable'] ? (int)$parsed_live['value'] : 100;

                $DB->insert(self::getTable(), PluginPrintgestionEntityscope::forPrinter($printers_id) + [
                    'printers_id'                => $printers_id,
                    'toner_property'             => $property,
                    'toner_color'                => PluginPrintgestionSnmpmapping::detectColor($property),
                    'level_at_install'           => $level_at_install,
                    'date_install'               => $install_date . ' 00:00:00',
                    'printer_counter_at_install' => $current_counter,
                ]);
            }

            $created++;
        }

        return $created;
    }

    /**
     * Synchronise une détection de changement cartouche avec les tables natives GLPI.
     *
     * - Ferme la cartouche native active (date_out = now, pages = delta compteur)
     * - Ouvre une nouvelle cartouche native (date_in = date_use = now)
     *
     * Le cartridgeitems_id est résolu par nom (LIKE) dans glpi_cartridgeitems.
     * Si aucun match, pas de sync native (mais ma table interne garde la trace).
     *
     * @param int    $printers_id     ID de l'imprimante
     * @param string $property        Propriété SNMP (ex : "Toner Cyan")
     * @param string $detected_at     Date/heure de la détection (Y-m-d H:i:s)
     * @param int    $current_counter Compteur total_pages de l'imprimante
     * @param string $cartridge_type  Nom cartouche issu du mapping (ex : "Toner Cyan")
     */
    public static function syncNativeCartridges(
        int $printers_id,
        string $property,
        string $detected_at,
        int $current_counter,
        string $cartridge_type = '' // conservé pour compat (non utilisé, le résolveur lit le mapping)
    ): void {
        global $DB;

        // L'imprimante doit exister. Son entité n'est plus lue : la cartouche prend celle de sa référence,
        // la règle de la classe native.
        if (countElementsInTable(Printer::getTable(), ['id' => $printers_id]) === 0) {
            return;
        }

        // Résolution stricte (modèle obligatoire) : pas de synchronisation native sans référence sûre.
        $cartridgeitems_id = PluginPrintgestionSnmpmapping::resolveCartridgeItemForSnmp($printers_id, $property);
        if ($cartridgeitems_id <= 0) {
            return;
        }
        $today = substr($detected_at, 0, 10); // date seule pour glpi_cartridges

        // 1. Clôture la/les cartouches natives actives sur cette imprimante pour ce
        //    cartridgeitems_id (date_out NULL). On calcule les pages imprimées en
        //    delta sur le compteur imprimante.
        $activeCartridges = $DB->request([
            'SELECT' => ['id', 'date_use'],
            'FROM'   => 'glpi_cartridges',
            'WHERE'  => [
                'printers_id'       => $printers_id,
                'cartridgeitems_id' => $cartridgeitems_id,
                'date_out'          => null,
            ],
        ]);

        foreach ($activeCartridges as $active) {
            self::closeNativeCartridge((int) $active['id'], $printers_id, $today, $current_counter);
        }

        // 2. La nouvelle cartouche active, pages initialisées au compteur actuel.
        self::openNativeCartridge($cartridgeitems_id, $printers_id, $today, $current_counter);
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
