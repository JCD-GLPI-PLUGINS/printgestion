<?php
/**
 * PluginPrintgestionAlertview — écran des alertes toner sur le moteur de recherche natif GLPI.
 *
 * Les alertes sont CALCULÉES (niveaux SNMP, rendements, cycles, verrous) par
 * PluginPrintgestionAlert::listAll() — coûteux. Le résultat est matérialisé ici, une ligne par
 * imprimante et toner : recalcul complet par la tâche horaire et par « Recalculer », recalcul
 * des imprimantes concernées après chaque action de masse. Recherche, tri, filtres, colonnes
 * et export natifs ; restriction d'entité native (colonne entities_id).
 *
 * Actions de masse :
 *   - Commander (droit de validation) : Expedition::createPurchaseOrder(), transactionnelle,
 *     verrous et références revérifiés côté serveur — une ligne verrouillée fait refuser
 *     toute la commande ; une ligne que Gesconso ne peut pas recevoir est retirée sur
 *     confirmation au clic (pg_exclude), une référence manquante se saisit dans la fenêtre
 *     (Cartridgesnmp::renderQuickLink(), aperçu en direct par ajax/order_preview.php) ;
 *   - Ne plus alerter / Réactiver les alertes (modification des alertes).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionAlertview extends CommonDBTM implements \Glpi\Search\DefaultSearchRequestInterface {

    static string $rightname = 'plugin_printgestion_dashboard';

    /** Cache GLPI : date de la dernière action qui a rendu la vue périmée. */
    const STALE_KEY = 'plugin_printgestion_alertview_stale';

    /**
     * Icône de l'itemtype, reprise par GLPI dans les listes, les en-têtes et les onglets. Écran des alertes toner : ce qui demande une décision.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui ne montre rien.
     */
    static function getIcon() {
        return 'ti ti-alert-triangle';
    }

    static function getTypeName($nb = 0) {
        return _n('Alerte toner', 'Alertes toner', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_alertview';
        }
        return parent::getTable($classname);
    }

    public static function canView(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('toner') && Session::haveRight('plugin_printgestion_dashboard', READ);
    }

    /** Table calculée : aucune création, modification ou suppression manuelle. */
    public static function canCreate(): bool {
        return false;
    }

    public static function canDelete(): bool {
        return false;
    }

    public static function canPurge(): bool {
        return false;
    }

    public function getForbiddenStandardMassiveAction() {
        return array_merge(parent::getForbiddenStandardMassiveAction(), [
            'update', 'clone', 'delete', 'purge', 'restore', 'add_transfer_list', 'amend_comment', 'add_note',
        ]);
    }

    /**
     * URL de la liste : pagination / tri / recherche natifs doivent pointer vers le
     * dashboard d'alertes (sinon GLPI génère front/alertview.php → 404).
     */
    static function getSearchURL($full = true) {
        $dir = $full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR;
        return $dir . '/front/dashboard_alerts.php';
    }

    /**
     * Par défaut : les toners critiques dont personne ne s'occupe (ni envoi ni demande en cours, ni garde, ni ticket ;
     * une alerte coupée est « Bon »), les plus urgents d'abord. Le reste, d'un clic sur les compteurs.
     */
    public static function getDefaultSearchRequest(): array {
        return [
            'criteria' => [
                ['field' => 6, 'searchtype' => 'equals', 'value' => PluginPrintgestionAlert::STATUS_CRITICAL],
                ['link' => 'AND', 'criteria' => self::getTodoCriteria()],
            ],
            'sort'  => 5,
            'order' => 'ASC',
        ];
    }

    /** Tri par jours restants (crochet addOrderBy) : les lignes sans estimation en dernier, le niveau le plus bas d'abord. */
    public static function daysOrderSql(string $order): string {
        $table = self::getTable();
        return "`{$table}`.`days_remaining` IS NULL ASC, `{$table}`.`days_remaining` " . ($order === 'DESC' ? 'DESC' : 'ASC') . ", `{$table}`.`level_percent` ASC";
    }

    /** Critères « à traiter » : aucune prise en charge (colonne vide) ou contournement (commandable). */
    public static function getTodoCriteria(): array {
        return [
            ['link' => 'AND', 'field' => 11, 'searchtype' => 'contains', 'value' => 'NULL'],
            ['link' => 'OR', 'field' => 11, 'searchtype' => 'equals', 'value' => 'bypassed'],
        ];
    }

    /**
     * Niveau d'un toner que l'imprimante ne chiffre pas, rangé dans level_percent (colonne entière) : jamais un
     * pourcentage, toujours affiché par son état (« Presque vide », « Vide »), et rendu null à tout ce qui commande.
     */
    const LEVEL_LOW_STATE   = -1;
    const LEVEL_EMPTY_STATE = -2;

    /** Valeur de level_percent pour une ligne de calcul : le pourcentage, ou la marque de l'état. */
    public static function levelValueOf(array $row): int {
        return match ($row['level_state'] ?? null) {
            PluginPrintgestionAlert::STATE_EMPTY => self::LEVEL_EMPTY_STATE,
            PluginPrintgestionAlert::STATE_LOW   => self::LEVEL_LOW_STATE,
            default                              => (int) ($row['level'] ?? 0),
        };
    }

    /** Niveau d'une ligne de la table pour une commande, une demande, un transfert : null pour un toner sans pourcentage. */
    public static function levelOf(array $fields): ?int {
        return $fields['level_percent'] === null || (int) $fields['level_percent'] < 0 ? null : (int) $fields['level_percent'];
    }

    /** État (presque vide, vide) d'une ligne de la table, null pour un toner chiffré. */
    public static function levelStateOf(array $fields): ?string {
        return match ((int) ($fields['level_percent'] ?? 0)) {
            self::LEVEL_EMPTY_STATE => PluginPrintgestionAlert::STATE_EMPTY,
            self::LEVEL_LOW_STATE   => PluginPrintgestionAlert::STATE_LOW,
            default                 => null,
        };
    }

    /** Niveau lisible : « 35 % », ou l'état de l'imprimante. */
    public static function levelLabel(int $level_percent): string {
        return match ($level_percent) {
            self::LEVEL_EMPTY_STATE => __('Vide (sans %)', 'printgestion'),
            self::LEVEL_LOW_STATE   => __('Presque vide (sans %)', 'printgestion'),
            default                 => $level_percent . ' %',
        };
    }

    /**
     * Base de l'estimation, en clair : d'où vient le rendement qui fait les jours restants, et des relevés arrêtés.
     *
     * @param string $source  colonne estimate_source (« model:4 » : moyenne de 4 cartouches du même modèle)
     * @param ?int   $age     jours sans inventaire, null s'il est récent
     */
    public static function describeEstimate(string $source, ?int $age): string {
        [$kind, $cycles] = array_pad(explode(':', $source, 2), 2, '');
        $text = match ($kind) {
            'measured'   => __('Rendement mesuré sur la cartouche en place', 'printgestion'),
            'historical' => __('Rendement des cartouches précédentes de ce toner', 'printgestion'),
            'model'      => sprintf(_n('Rendement moyen du même modèle d\'imprimante (%d cartouche mesurée)', 'Rendement moyen du même modèle d\'imprimante (%d cartouches mesurées)', (int) $cycles, 'printgestion'), (int) $cycles),
            'capacity'   => __('Capacité annoncée de la cartouche (fichier fournisseur)', 'printgestion'),
            'state'      => __('Sans pourcentage : état signalé par l\'imprimante', 'printgestion'),
            'printer'    => __('Pages par cartouche saisies sur l\'imprimante', 'printgestion'),
            'pending'    => __('En cours de mesure : pas encore de jours restants', 'printgestion'),
            default      => __('Rendement par défaut de la configuration', 'printgestion'),
        };
        if ($age !== null) {
            $text .= ' — ' . sprintf(_n('relevés arrêtés depuis %d j', 'relevés arrêtés depuis %d j', $age, 'printgestion'), $age);
        }
        return $text;
    }


    /**
     * Lignes de toners à l'alerte coupée (« Ne plus alerter »), et celles revenues sans remplacement constaté, avec leur
     * mise en veille : lues une fois par affichage, id => ligne.
     */
    private static ?array $snoozed_rows = null;

    private static function getSnooze(int $id): ?array {
        global $DB;
        if (self::$snoozed_rows === null) {
            self::$snoozed_rows = [];
            $snoozes  = PluginPrintgestionAlert::SNOOZES;
            $extended = $DB->fieldExists($snoozes, 'until_replaced');
            foreach ($DB->request([
                'SELECT'    => array_merge(
                    ['a.id', 'a.is_snoozed', 's.snooze_until', 's.date_creation', 's.users_id', 'u.name AS login', 'u.realname', 'u.firstname'],
                    $extended ? ['s.until_replaced'] : []
                ),
                'FROM'      => self::getTable() . ' AS a',
                'LEFT JOIN' => [
                    $snoozes . ' AS s' => ['ON' => ['s' => 'printers_id', 'a' => 'printers_id', ['AND' => ['s.toner_property' => new \Glpi\DBAL\QueryExpression($DB::quoteName('a.toner_property'))]]]],
                    'glpi_users AS u'  => ['ON' => ['s' => 'users_id', 'u' => 'id']],
                ],
                'WHERE'     => ['OR' => array_merge([['a.is_snoozed' => 1]], $extended ? [['s.until_replaced' => 1]] : [])],
            ]) as $row) {
                self::$snoozed_rows[(int) $row['id']] = $row;
            }
        }
        return self::$snoozed_rows[$id] ?? null;
    }

    /** Pastille grise d'une alerte coupée, et en bulle depuis quand, par qui et jusqu'à quand. */
    private static function renderSnooze(array $snooze): string {
        $waiting = (int) ($snooze['until_replaced'] ?? 0) === 1;
        $detail  = '';
        // Veille levée depuis le dernier calcul : plus rien à en dire, la ligne suivra au prochain.
        if (!empty($snooze['snooze_until'])) {
            $until  = Html::convDate(substr((string) $snooze['snooze_until'], 0, 10));
            $author = PluginPrintgestionAlert::snoozeAuthor($snooze);
            $detail = $waiting
                ? sprintf(__('Depuis le %1$s par %2$s, au plus tard le %3$s', 'printgestion'), Html::convDate(substr((string) $snooze['date_creation'], 0, 10)), $author, $until)
                : sprintf(__('Jusqu\'au %1$s par %2$s', 'printgestion'), $until, $author);
        }
        return "<span class='badge bg-secondary-lt'><i class='ti " . ($waiting ? 'ti-hourglass' : 'ti-lock') . " me-1'></i>"
            . htmlspecialchars($waiting ? __('En attente de remplacement', 'printgestion') : __('Verrouillé', 'printgestion'), ENT_QUOTES, 'UTF-8')
            . '</span>' . PluginPrintgestionUi::hint($detail);
    }

    /** Alerte revenue à la date limite, sans remplacement constaté : la bulle qui le dit, sinon rien. */
    private static function renderNeverReplaced(?array $snooze): string {
        if ((int) ($snooze['until_replaced'] ?? 0) !== 1 || (string) $snooze['snooze_until'] > date('Y-m-d H:i:s')) {
            return '';
        }
        return PluginPrintgestionUi::hint(sprintf(
            __('Remplacement jamais constaté depuis le %1$s (demandé par %2$s). Vérifiez chez le client, puis commandez ou relancez « Ne plus alerter jusqu\'au remplacement ».', 'printgestion'),
            Html::convDate(substr((string) $snooze['date_creation'], 0, 10)),
            PluginPrintgestionAlert::snoozeAuthor($snooze)
        ));
    }

    // La table est créée par le schéma versionné (PluginPrintgestionSchema).

    static function uninstall(Migration $migration) {
        global $DB;
        $DB->dropTable(self::getTable(), true);
        return true;
    }

    // ── Calcul ────────────────────────────────────────────────────────────────

    /**
     * Recalcule la table à partir du calcul d'alertes.
     *
     * @param ?array $printer_ids null : tout (vidage puis reconstruction) ; sinon seulement
     *                            ces imprimantes (après une action de masse).
     * Un seul calcul à la fois (verrou LOCK_NAME) : un recalcul complet déjà en cours fait sauter un autre complet ;
     * un recalcul partiel qui le croise devient une demande, traitée par la tâche dans la minute.
     *
     * @param ?array $rows       calcul des alertes déjà fait (tâche horaire, recalcul complet seulement) : pas de second
     *                           calcul pour la vue.
     * @param float  $rows_seconds durée du calcul déjà fait ($rows) : comptée dans la durée affichée et journalisée.
     * @return int Nombre de lignes matérialisées (0 si le calcul a été reporté).
     */
    public static function rebuild(?array $printer_ids = null, ?array $rows = null, float $rows_seconds = 0.0): int {
        global $GLPI_CACHE;

        $ids = null;
        if ($printer_ids !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids))));
            if (empty($ids)) {
                return 0;
            }
        }
        // Début du calcul qui fonde la table : une demande de recalcul plus ancienne est servie par lui, une demande
        // faite pendant, non (la tâche minute la refera). Calcul déjà fait par l'appelant : il a commencé avant.
        $since = microtime(true) - ($ids === null && $rows !== null ? max(0.0, $rows_seconds) : 0.0);
        self::$last_skipped = !PluginPrintgestionLogger::lock(self::LOCK_NAME);
        if (self::$last_skipped) {
            if ($ids === null) {
                PluginPrintgestionLogger::info('alertes', 'Recalcul complet des alertes sauté : un autre est déjà en cours.');
            } else {
                // Le recalcul complet en cours a pu lire l'état d'avant l'action : un autre est demandé.
                self::requestRebuild();
            }
            return 0;
        }
        // Calcul déjà fait par l'appelant (tâche horaire) : sa durée compte, comme si le chrono était parti avec lui.
        $timer = microtime(true) - ($ids === null && $rows !== null ? max(0.0, $rows_seconds) : 0.0);
        try {
            $count = self::doRebuild($ids, $ids === null ? $rows : null, $since);
        } finally {
            PluginPrintgestionLogger::releaseLock(self::LOCK_NAME);
        }
        PluginPrintgestionLogger::duration(
            'alertes',
            $ids === null ? 'Recalcul complet des alertes' : sprintf('Recalcul des alertes de %d imprimante(s)', count($ids)),
            $timer,
            sprintf('%d toner(s)', $count)
        );
        // Durée et volume du dernier recalcul complet : en bulle sur sa date, à l'écran des alertes.
        if ($ids === null && isset($GLPI_CACHE)) {
            $GLPI_CACHE->set(self::LAST_RUN_KEY, ['seconds' => round(microtime(true) - $timer, 1), 'toners' => $count]);
        }
        return $count;
    }

    /** Cache GLPI : durée (s) et nombre de toners du dernier recalcul complet. */
    const LAST_RUN_KEY = 'plugin_printgestion_alertview_lastrun';

    /** Durée et volume du dernier recalcul complet (['seconds' => float, 'toners' => int]), sinon null. */
    public static function getLastRun(): ?array {
        global $GLPI_CACHE;

        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::LAST_RUN_KEY) : null;
        return (is_array($value) && isset($value['seconds'], $value['toners'])) ? $value : null;
    }

    /** Verrou du calcul (Logger::lock()). */
    const LOCK_NAME = 'alertview';

    private static function doRebuild(?array $ids, ?array $rows = null, ?float $since = null): int {
        global $DB, $GLPI_CACHE;

        $since ??= microtime(true);
        $started = date('Y-m-d H:i:s', (int) floor($since));
        $table   = self::getTable();

        // Un inventaire reçu après un relevé manuel rend ce relevé caduc : la sonde a raison.
        PluginPrintgestionManualreading::supersedeByInventory();
        // Calcul lourd, TOUTES entités : la table est lue ensuite avec la restriction
        // d'entité native (colonne entities_id) — ne jamais l'exposer sans elle.
        $rows ??= PluginPrintgestionAlert::listAll(null, false, $ids);
        $now  = $_SESSION['glpi_currenttime'] ?? $started;

        $records = self::buildRecords($rows, $now);

        // Remplacement dans une transaction courte (lignes déjà prêtes) : pendant le calcul, l'écran montre les
        // alertes d'avant, jamais une table vide (ce que faisait le vidage TRUNCATE, hors transaction par nature).
        $DB->beginTransaction();
        try {
            // Toutes les lignes : depuis GLPI 12, un critère doit être un tableau ou une expression (plus « [1] »).
            $DB->delete($table, $ids === null ? [new \Glpi\DBAL\QueryExpression('true')] : ['printers_id' => $ids]);
            // Par paquets de 500 lignes : un parc de 10 000 toners en 20 requêtes, pas 10 000.
            PluginPrintgestionSchema::insertBulk($table, $records);
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('alertes', 'Recalcul des alertes annulé : la table garde le calcul précédent.', $e);
            throw $e;
        }

        // Recalcul complet abouti, même sans aucun toner (parc sans relevé) : c'est lui qui dit « déjà calculé », pas
        // une table non vide. Sans lui, un parc sans niveau lisible redemandait un calcul à chaque affichage.
        if ($ids === null && isset($GLPI_CACHE)) {
            $GLPI_CACHE->set(self::COMPUTED_KEY, $now);
        }

        // Recalcul complet postérieur à la dernière action : la vue n'est plus périmée, et une demande de recalcul
        // faite avant lui est servie — la tâche minute ne refait pas aussitôt le même calcul complet.
        if ($ids === null && isset($GLPI_CACHE)) {
            $stale = self::getStaleSince();
            if ($stale !== null && $stale <= $started) {
                $GLPI_CACHE->delete(self::STALE_KEY);
            }
            if (self::isRequestServedBy($since, self::getRequestedAt(), self::getLastRequestAt())) {
                $GLPI_CACHE->delete(self::REQUEST_KEY);
                $GLPI_CACHE->delete(self::REQUEST_LAST_KEY);
            }
        }
        return count($rows);
    }

    /**
     * Une demande de recalcul est-elle servie par un calcul complet commencé à $started (microtime) ? Oui si elle
     * existe et que la plus récente demande lui est antérieure — une demande faite pendant le calcul attend la tâche
     * minute. Sans heure fine de la dernière demande (cache d'avant), la date de la demande, à la seconde, strictement.
     */
    public static function isRequestServedBy(float $started, ?string $requested, ?float $last): bool {
        if ($requested === null) {
            return false;
        }
        if ($last !== null) {
            return $last < $started;
        }
        $stamp = strtotime($requested);
        return $stamp !== false && $stamp < (int) floor($started);
    }

    /** Cache GLPI : heure fine (microtime) de la plus récente demande de recalcul (REQUEST_KEY garde la première). */
    const REQUEST_LAST_KEY = 'plugin_printgestion_alertview_request_last';

    /** Heure fine de la plus récente demande de recalcul, sinon null. */
    public static function getLastRequestAt(): ?float {
        global $GLPI_CACHE;

        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::REQUEST_LAST_KEY) : null;
        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * Lignes de la table, prêtes à insérer : référence de cartouche résolue pour les toners en alerte. La colonne
     * Cartouche porte ce qu'on commandera, lisible : « Toner noir C-EXV 54 (C-EXV54BK) », noms et références lus en
     * une seule requête pour toutes les lignes.
     */
    private static function buildRecords(array $rows, string $now): array {
        global $DB;

        $resolved = [];
        foreach ($rows as $i => $r) {
            // Référence : résolue pour les toners en alerte (ceux qu'on commande). Aucun stock :
            // il est dans Sage. Un toner mis en veille garde sa référence à l'écran.
            if ($r['status'] !== PluginPrintgestionAlert::STATUS_OK || !empty($r['snoozed'])) {
                $resolved[$i] = PluginPrintgestionSnmpmapping::resolveCartridge((int) $r['printers_id'], (string) $r['property']);
            }
        }
        $cartridges = [];
        $ids        = array_values(array_unique(array_filter(array_map(static fn(array $ref) => (int) $ref['cartridgeitems_id'], $resolved))));
        if (!empty($ids)) {
            foreach ($DB->request(['SELECT' => ['id', 'name', 'ref'], 'FROM' => 'glpi_cartridgeitems', 'WHERE' => ['id' => $ids]]) as $item) {
                $cartridges[(int) $item['id']] = PluginPrintgestionDemande::cartridgeLabel((string) $item['name'], (string) $item['ref']);
            }
        }

        // Dernier transfert de chaque ligne (30 jours), relu de sa table : il survit au recalcul.
        $transfers = self::getTransferInfos(array_map(static fn(array $r) => (int) $r['printers_id'], $rows));

        // Colonnes venues après (base pas encore complétée) : seulement si la table les porte.
        $with_estimate = $DB->fieldExists(self::getTable(), 'estimate_source');
        $with_install  = $DB->fieldExists(self::getTable(), 'last_install');
        $with_levels   = $DB->fieldExists(self::getTable(), 'printer_levels');
        // Tous les toners de chaque imprimante, avec chacune de ses lignes : niveaux déjà lus par le calcul, aucune requête.
        $printer_levels = $with_levels
            ? PluginPrintgestionTonercell::collect($rows, PluginPrintgestionSnmpadapter::getLevels(array_map(static fn(array $r) => (int) $r['printers_id'], $rows)))
            : [];

        $records = [];
        foreach ($rows as $i => $r) {
            $ref_error = null;
            $label     = (string) ($r['cartridge_type'] ?? '');
            if (isset($resolved[$i])) {
                $id        = (int) $resolved[$i]['cartridgeitems_id'];
                $ref_error = $id > 0 || $r['status'] === PluginPrintgestionAlert::STATUS_OK ? null : (string) $resolved[$i]['message'];
                $label     = $cartridges[$id] ?? $label;
            }
            // Sans cartouche connue, le libellé retombait sur le nom technique de l'emplacement : rien plutôt que lui.
            if ($label === (string) ($r['property'] ?? '')) {
                $label = '';
            }
            $lock = $r['lock'] ?? null;

            $record = [
                'printers_id'       => (int) $r['printers_id'],
                'entities_id'       => (int) $r['entities_id'],
                'toner_property'    => $r['property'] ?? null,
                'toner_color'       => $r['toner_color'] ?? null,
                // Toner sans pourcentage : la marque de son état, jamais un % inventé.
                'level_percent'     => self::levelValueOf($r),
                'days_remaining'    => $r['days_remaining'] !== null ? (int) $r['days_remaining'] : null,
                'status'            => $r['status'] ?? 'ok',
                'cartridge_label'   => $label !== '' ? $label : null,
                'has_expedition'    => !empty($r['expedition']) ? 1 : 0,
                'expedition_statut' => !empty($r['expedition']) ? (string) $r['expedition']['statut'] : null,
                'is_snoozed'        => !empty($r['snoozed']) ? 1 : 0,
                'is_estimate'       => !empty($r['is_estimate']) ? 1 : 0,
                'level_suspect'     => !empty($r['level_suspect']) ? 1 : 0,
                // Verrou contourné (consommation anormale) : commandable, signalé à part.
                'lock_reason'       => $lock === null ? null : ($lock['blocking'] ? $lock['reason'] : 'bypassed'),
                'lock_message'      => $lock['message'] ?? null,
                'ref_error'         => $ref_error,
                'transfer_info'     => $transfers[(int) $r['printers_id'] . '|' . (string) ($r['property'] ?? '')] ?? null,
                'date_compute'      => $now,
            ];
            if ($with_estimate) {
                $record['estimate_source'] = (string) ($r['estimate_source'] ?? '') !== '' ? mb_substr((string) $r['estimate_source'], 0, 20) : null;
                $record['readings_age']    = isset($r['readings_age']) ? (int) $r['readings_age'] : null;
            }
            if ($with_install) {
                // Le jour seul : le filtre natif « est » d'une date compare à minuit.
                $record['last_install'] = !empty($r['last_install']) ? substr((string) $r['last_install'], 0, 10) . ' 00:00:00' : null;
            }
            if ($with_levels) {
                $record['printer_levels'] = $printer_levels[(int) $r['printers_id']] ?? null;
            }
            $records[] = $record;
        }
        return $records;
    }

    // ── Recalcul demandé depuis l'écran, fait par la tâche PrintgestionRebuildAlerts ──

    /** Cache GLPI : date de la demande de recalcul complet en attente. */
    const REQUEST_KEY = 'plugin_printgestion_alertview_request';

    /** Demande en attente depuis plus longtemps : la tâche ne passe pas (affiché à l'écran). */
    const REQUEST_LATE_SECONDS = 300;

    /**
     * Demande un recalcul complet, fait hors de la page par la tâche minute PrintgestionRebuildAlerts. Une demande
     * déjà en attente garde sa date. La tâche est enregistrée si elle manque (plugin mis à jour par copie).
     */
    public static function requestRebuild(): void {
        global $GLPI_CACHE;

        if (!isset($GLPI_CACHE)) {
            return;
        }
        if (self::getRequestedAt() === null) {
            $GLPI_CACHE->set(self::REQUEST_KEY, date('Y-m-d H:i:s'), DAY_TIMESTAMP);
        }
        // La plus récente aussi : un calcul complet ne sert que les demandes faites avant lui.
        $GLPI_CACHE->set(self::REQUEST_LAST_KEY, microtime(true), DAY_TIMESTAMP);
        // Cette tâche seulement : une autre tâche absente l'a peut-être été voulue (carte Santé pour celles-là).
        $task = new CronTask();
        if (!$task->getFromDBbyName(PluginPrintgestionReminder::class, 'PrintgestionRebuildAlerts')) {
            foreach (PluginPrintgestionReminder::getCronTaskDefinitions() as $definition) {
                if ($definition['name'] === 'PrintgestionRebuildAlerts') {
                    CronTask::register($definition['itemtype'], $definition['name'], $definition['frequency'], $definition['options']);
                }
            }
        }
    }

    /** Cache GLPI : date de la demande en cours de traitement par la tâche (l'écran attend la fin du calcul). */
    const RUNNING_KEY = 'plugin_printgestion_alertview_running';

    /** Date de la demande pas encore prise par la tâche, sinon null. */
    public static function getRequestedAt(): ?string {
        global $GLPI_CACHE;

        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::REQUEST_KEY) : null;
        return (is_string($value) && $value !== '') ? $value : null;
    }

    /** Date de la demande de recalcul en attente ou en cours de calcul, sinon null (affichage, état AJAX). */
    public static function getPendingRequest(): ?string {
        global $GLPI_CACHE;

        $requested = self::getRequestedAt();
        if ($requested !== null || !isset($GLPI_CACHE)) {
            return $requested;
        }
        $value = $GLPI_CACHE->get(self::RUNNING_KEY);
        return (is_string($value) && $value !== '') ? $value : null;
    }

    /** Cache GLPI : date du dernier recalcul complet abouti, posée même quand il n'a trouvé aucun toner. */
    const COMPUTED_KEY = 'plugin_printgestion_alertview_computed';

    /**
     * Date du dernier recalcul complet : celle des lignes, ou à défaut celle du dernier calcul sans aucun toner ; null
     * si aucun calcul n'a encore abouti. Un cache vidé ne fait que redemander un calcul, une fois.
     */
    public static function getComputedAt(): ?string {
        global $DB, $GLPI_CACHE;

        $row = $DB->request([
            'SELECT' => [new \Glpi\DBAL\QueryExpression('MAX(`date_compute`) AS `last`')],
            'FROM'   => self::getTable(),
        ])->current();
        if (!empty($row['last'])) {
            return (string) $row['last'];
        }
        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::COMPUTED_KEY) : null;
        return (is_string($value) && $value !== '') ? $value : null;
    }

    /** Dernier appel de rebuild() reporté (verrou déjà pris). */
    private static bool $last_skipped = false;

    /**
     * Tâche minute : traite la demande en attente, ou le tout premier calcul (aucun encore abouti). La demande est
     * retirée avant le calcul : une demande posée pendant le calcul (action non prise en compte) attend le passage
     * suivant ; un calcul reporté remet la demande, avec sa date d'origine. Un parc sans aucun toner lisible garde
     * une table vide : la date du dernier calcul (getComputedAt) évite de le recalculer à chaque passage.
     *
     * @return ?int toners recalculés, null s'il n'y avait rien à faire
     */
    public static function processRequest(): ?int {
        global $GLPI_CACHE;

        $requested = self::getRequestedAt();
        if ($requested === null && self::getComputedAt() !== null) {
            return null;
        }
        if ($requested !== null && isset($GLPI_CACHE)) {
            $GLPI_CACHE->set(self::RUNNING_KEY, $requested, HOUR_TIMESTAMP);
            $GLPI_CACHE->delete(self::REQUEST_KEY);
        }
        try {
            $count = self::rebuild();
        } finally {
            if (isset($GLPI_CACHE)) {
                $GLPI_CACHE->delete(self::RUNNING_KEY);
            }
        }
        if (self::$last_skipped && $requested !== null && isset($GLPI_CACHE) && self::getRequestedAt() === null) {
            $GLPI_CACHE->set(self::REQUEST_KEY, $requested, DAY_TIMESTAMP);
        }
        return $count;
    }

    /**
     * Aucun calcul encore abouti (1ʳᵉ visite avant le passage de la tâche horaire) : calcul demandé, jamais fait dans
     * la page. Une table vide après un calcul (aucun toner lisible) ne redemande rien : avant, l'écran se rechargeait
     * et redemandait un calcul toutes les 15 secondes, sans fin.
     */
    public static function rebuildIfEmpty(): void {
        if (self::getComputedAt() === null) {
            self::requestRebuild();
        }
    }

    /**
     * Signale une action qui rend la vue périmée (commande, annulation, seuils…), et demande le recalcul complet qui
     * la remet à jour en arrière-plan : le bandeau « pas encore reflétées » tombe dans la minute, pas à l'heure.
     */
    public static function markStale(): void {
        global $GLPI_CACHE;
        if (isset($GLPI_CACHE)) {
            $GLPI_CACHE->set(self::STALE_KEY, date('Y-m-d H:i:s'), 7 * DAY_TIMESTAMP);
        }
        self::requestRebuild();
    }

    /** Date de la dernière action non encore reflétée par un recalcul complet, sinon null. */
    public static function getStaleSince(): ?string {
        global $GLPI_CACHE;
        if (!isset($GLPI_CACHE)) {
            return null;
        }
        $value = $GLPI_CACHE->get(self::STALE_KEY);
        return (is_string($value) && $value !== '') ? $value : null;
    }

    // ── Actions de masse ──────────────────────────────────────────────────────

    function getSpecificMassiveActions($checkitem = null) {
        $actions = parent::getSpecificMassiveActions($checkitem);
        $self    = __CLASS__;
        $sep     = MassiveAction::CLASS_ACTION_SEPARATOR;
        if (Session::haveRight('plugin_printgestion_validation', UPDATE)) {
            $actions[$self . $sep . 'pg_order'] = "<i class='ti ti-shopping-cart me-1'></i>" . __('Commander', 'printgestion');
            // Seulement si le circuit des demandes d'envoi sert (un seul chemin de commande sinon).
            if (PluginPrintgestionUserpref::isShown('demandes')) {
                $actions[$self . $sep . 'pg_to_demande'] = "<i class='ti ti-clipboard-plus me-1'></i>" . __('Mettre en demande d\'envoi…', 'printgestion');
            }
        }
        if (Session::haveRight('plugin_printgestion_dashboard', UPDATE)) {
            $actions[$self . $sep . 'pg_snooze_replaced'] = "<i class='ti ti-bell-check me-1'></i>" . __('Ne plus alerter jusqu\'au remplacement', 'printgestion');
            $actions[$self . $sep . 'pg_snooze']     = "<i class='ti ti-bell-off me-1'></i>" . __('Ne plus alerter pendant…', 'printgestion');
            $actions[$self . $sep . 'pg_unsnooze']   = "<i class='ti ti-bell me-1'></i>" . __('Réactiver les alertes', 'printgestion');
            $actions[$self . $sep . 'pg_thresholds'] = "<i class='ti ti-adjustments me-1'></i>" . __('Seuils d\'alerte de l\'imprimante…', 'printgestion');
            $actions[$self . $sep . 'pg_suspect']    = "<i class='ti ti-snowflake me-1'></i>" . __('Niveau figé suspect…', 'printgestion');
            // Transférer l'alerte par mail aux groupes réglés dans la configuration (rôles Planification, Technicien).
            $actions[$self . $sep . 'pg_transfer_planif'] = "<i class='ti ti-share-3 me-1'></i>" . __('Transférer à la planification…', 'printgestion');
            $actions[$self . $sep . 'pg_transfer_tech']   = "<i class='ti ti-share-3 me-1'></i>" . __('Transférer au technicien…', 'printgestion');
            $actions[$self . $sep . 'pg_transfer_both']   = "<i class='ti ti-share-3 me-1'></i>" . __('Transférer à la planification et au technicien…', 'printgestion');
        }
        if (Session::haveRight('plugin_printgestion_expedition', UPDATE)) {
            $actions[$self . $sep . 'pg_cancel_shipment'] = "<i class='ti ti-truck-off me-1'></i>" . __('Annuler l\'envoi en cours…', 'printgestion');
        }
        if (PluginPrintgestionPrinternote::canWrite()) {
            $actions[$self . $sep . PluginPrintgestionPrinternote::ACTION] = PluginPrintgestionPrinternote::getActionLabel();
        }
        return $actions;
    }

    static function showMassiveActionsSubForm(MassiveAction $ma) {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        switch ($ma->getAction()) {
            case 'pg_order':
                self::renderOrderForm(array_map('intval', array_values($ma->getItems()[self::class] ?? [])));
                return true;

            case 'pg_transfer_planif':
            case 'pg_transfer_tech':
            case 'pg_transfer_both':
                // Qui recevra le mail, dit avant le clic : un rôle sans personne se voit ici, pas après.
                echo "<div class='text-start'><p class='text-muted small'>" . $esc(__('Les alertes cochées partent par mail aux personnes ci-dessous (client, imprimante, lieu, consommable, niveau, jours restants). La ligne garde la trace du transfert ; rien d\'autre ne change, elle reste commandable.', 'printgestion')) . "</p>";
                foreach (self::transferRoles($ma->getAction()) as $role => $label) {
                    $emails = PluginPrintgestionAlert::resolveRecipientsForRole($role);
                    echo "<div class='mb-1'><strong>" . $esc($label) . "</strong> : " . (empty($emails)
                        ? "<span class='text-danger'>" . $esc(__('aucun destinataire : choisissez son groupe dans Configuration → Print Gestion → Rôles & notifications', 'printgestion')) . "</span>"
                        : $esc(implode(', ', $emails))) . "</div>";
                }
                echo "<textarea class='form-control my-2' name='pg_transfer_comment' rows='2' maxlength='1000' placeholder='"
                    . $esc(__('Message (facultatif) : ce qu\'il faut faire, qui appeler…', 'printgestion')) . "'></textarea></div>";
                echo Html::submit(__('Transférer', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
                return true;

            case 'pg_snooze_replaced':
                $limit = strtotime('+' . PluginPrintgestionConfig::getTonerSetting('snooze_replaced_max_days') . ' days');
                echo "<div class='text-start'><p class='text-muted small'>" . $esc(sprintf(
                    __('L\'alerte reviendra d\'elle-même pour la prochaine cartouche. D\'ici là, ce toner ne peut pas être commandé (« Réactiver les alertes » le permet de nouveau). Sans remplacement constaté, elle revient le %s.', 'printgestion'),
                    Html::convDate(date('Y-m-d', $limit))
                )) . "</p></div>";
                echo Html::submit(__('Ne plus alerter jusqu\'au remplacement', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
                return true;

            case 'pg_snooze':
                echo "<input type='number' name='days' value='7' min='1' max='365' class='form-control d-inline-block' style='width:90px'> ";
                echo "<span class='me-2'>" . $esc(__('jours', 'printgestion')) . "</span>";
                echo Html::submit(__('Ne plus alerter', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
                return true;

            case 'pg_unsnooze':
                echo Html::submit(__('Réactiver', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
                return true;

            case 'pg_suspect':
                // Forçage jusqu'au prochain changement de cartouche du toner ; « Automatique » rend la main au calcul.
                echo "<div class='text-start'><p class='text-muted small'>" . $esc(sprintf(__('Un toner est dit « figé » quand son niveau ne bouge plus depuis au moins %d jours alors que l\'imprimante a imprimé de quoi le faire baisser. Votre choix passe avant ce calcul, jusqu\'au prochain changement de cartouche de ce toner.', 'printgestion'), PluginPrintgestionAlert::FROZEN_DAYS)) . "</p>";
                Dropdown::showFromArray('pg_suspect', [
                    '1'    => __('Oui : niveau figé suspect', 'printgestion'),
                    '0'    => __('Non : le niveau est fiable', 'printgestion'),
                    'auto' => __('Automatique (calcul du plugin)', 'printgestion'),
                ], ['value' => 'auto']);
                echo "</div><div class='mt-2'>" . Html::submit(__('Appliquer', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']) . "</div>";
                return true;

            case 'pg_cancel_shipment':
                echo "<div class='text-start'><p class='text-muted small'>" . $esc(__('L\'envoi en cours de chaque toner coché passe « Annulée » : la cartouche redevient commandable, le motif est gardé dans les notes de l\'envoi.', 'printgestion')) . "</p>"
                    . "<textarea class='form-control mb-2' name='pg_cancel_reason' rows='2' required maxlength='1000' placeholder='"
                    . $esc(__('Motif de l\'annulation (obligatoire)', 'printgestion')) . "'></textarea>"
                    . PluginPrintgestionDemande::reproposableCheckbox('pg_reproposable', 'pg-alert-cancel-reproposable', __('Cartouche d\'une demande d\'envoi : reproposable tout de suite par la proposition automatique', 'printgestion'))
                    . "</div>";
                echo Html::submit(__('Annuler l\'envoi', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-danger']);
                return true;

            case 'pg_to_demande':
                echo "<div class='text-start'><p class='text-muted small'>" . $esc(__('Chaque toner coché est ajouté à la demande d\'envoi à valider de son client et de son site (créée s\'il n\'y en a pas), même s\'il n\'est pas encore critique : lieu de livraison et quantité se règlent dans la demande avant validation. Les verrous anti-double-envoi s\'appliquent (envoi ou demande en cours, attente de remplacement, garde après pose, ticket récent).', 'printgestion')) . "</p></div>";
                echo Html::submit(__('Mettre en demande', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
                return true;

            case 'pg_thresholds':
                // Par imprimante, pour toutes ses cartouches ; un champ vide ne change rien.
                $global = PluginPrintgestionConfig::getInstance()->fields;
                echo "<div class='text-start'><p class='text-muted small'>" . $esc(__('Seuils propres aux imprimantes des lignes cochées (toutes leurs cartouches). Un champ laissé vide ne change rien ; « Revenir au réglage général » efface les seuils propres.', 'printgestion')) . "</p><div class='row g-2'>";
                foreach ([
                    'threshold_level'         => [__('Critique sous (%)', 'printgestion'), (int) ($global['threshold_level'] ?? 15)],
                    'threshold_days_critical' => [__('Critique sous (jours restants)', 'printgestion'), (int) ($global['threshold_days_critical'] ?? PluginPrintgestionAlert::DEFAULT_DAYS_CRITICAL)],
                    'threshold_days'          => [__('À surveiller sous (jours restants)', 'printgestion'), (int) ($global['threshold_days'] ?? 30)],
                    'pages_per_cartridge'     => [__('Pages par cartouche', 'printgestion'), (int) ($global['default_pages_per_cartridge'] ?? 5000)],
                ] as $name => [$label, $default]) {
                    echo "<div class='col-sm-6'><label class='form-label mb-1'>" . $esc($label) . "</label>"
                        . "<input type='number' min='0' class='form-control' name='pg_th[" . $name . "]' placeholder='" . $esc(sprintf(__('général : %d', 'printgestion'), $default)) . "'></div>";
                }
                echo "</div><div class='form-check mt-2'><input type='checkbox' class='form-check-input' name='pg_th_reset' value='1' id='pg-th-reset'>"
                    . "<label class='form-check-label' for='pg-th-reset'>" . $esc(__('Revenir au réglage général', 'printgestion')) . "</label></div></div>";
                echo "<div class='mt-2'>" . Html::submit(__('Enregistrer', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']) . "</div>";
                return true;

            case PluginPrintgestionPrinternote::ACTION:
                return PluginPrintgestionPrinternote::showForm($ma, self::class);
        }
        return parent::showMassiveActionsSubForm($ma);
    }

    /**
     * Préparation d'une commande, la même partout — fenêtre « Commander » des alertes et page « Commande du jour » :
     * lieux de livraison à choisir, contrôle du fichier Gesconso en direct, références à saisir, mails de suite.
     * À poser dans un formulaire ; l'envoi lui-même est fait par orderLines().
     *
     * @param int[]     $ids    lignes d'Alertes toner à commander
     * @param string    $submit nom du bouton d'envoi : « massiveaction » dans la fenêtre native des actions
     * @param ?string[] $also   autres toners déjà choisis à l'étape d'avant (clés de getCompanions()) ; null : les proposer ici
     */
    public static function renderOrderForm(array $ids, string $submit = 'massiveaction', ?array $also = null): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        // Avant le clic : ce qui ne pourra pas être commandé, et ce qui mérite d'être vu (décompte, liste).
        // Lieu de livraison proposé : dernier sous-lieu choisi pour l'imprimante, sinon rien (choix obligatoire).
        $items   = self::getOrderItems($ids, self::getDefaultLocations(self::getOrderItems($ids)), $also ?? []);
        $preview = self::renderOrderPreview($items, []);
        $rand    = mt_rand();
        $flags   = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
        // Bloc recalculé en direct pendant la saisie d'une référence ou le choix d'un lieu (ajax/order_preview.php).
        // Fenêtre native centrée (classe « center ») : le contenu de la commande se lit aligné à gauche.
        echo "<div class='text-start'>";
        if ($also === null) {
            echo self::renderCompanionChoice(self::getCompanions($ids));
        }
        foreach ($also ?? [] as $key) {
            echo "<input type='hidden' name='pg_also[]' value='" . $esc($key) . "'>";
        }
        echo self::renderLocationChoice($items);
        echo "<div id='pg-order-preview-{$rand}'>" . $preview['html'] . "</div>";
        // Toner sans cartouche liée : sa référence se saisit ici, la cartouche est créée à l'envoi.
        echo PluginPrintgestionCartridgesnmp::renderQuickLink(PluginPrintgestionCartridgesnmp::getMissingReferences($items));
        echo "<p class='text-muted small'>" . $esc(__('Une commande pour les toners cochés : fichier Gesconso envoyé aux Achats, une expédition par toner. Une cartouche sans référence, code client ou adresse de livraison est retirée de la commande, après confirmation à l\'envoi. Refusée en entier si une ligne est verrouillée (envoi ou demande en cours, garde, ticket) : rien n\'est alors enregistré.', 'printgestion')) . "</p>";
        // Options de l'envoi, regroupées : chaque case à côté de son libellé. Planification et courtoisie
        // cochées par défaut, comme à l'export des demandes : un envoi prévient la logistique et le client.
        // Une notification désactivée (Configuration → Notifications) : sa case grisée, avec la raison.
        $mails = PluginPrintgestionExpedition::followUpMailsActive();
        echo "<div class='border rounded px-3 py-2 mb-3'>";
        echo PluginPrintgestionExpedition::renderFollowUpCheckbox('send_planif', 'pg-ma-planif', 'ti ti-truck', __('Prévenir la planification (logistique)', 'printgestion'), $mails['planif']);
        echo PluginPrintgestionExpedition::renderFollowUpCheckbox('send_courtesy', 'pg-ma-courtesy', 'ti ti-mail', __('Mail de courtoisie au client (mails du lieu de livraison, sinon utilisateur de la fiche imprimante, sinon messagerie de l\'entité)', 'printgestion'), $mails['courtesy']);
        echo "<div class='form-check my-1'><input type='checkbox' class='form-check-input' name='download_gesconso' value='1' id='pg-ma-download'>"
            . "<label class='form-check-label' for='pg-ma-download'><i class='ti ti-file-spreadsheet me-1'></i>" . $esc(__('Télécharger le fichier Gesconso envoyé aux Achats', 'printgestion')) . "</label></div>";
        echo "</div></div>";
        echo Html::submit(__('Envoyer la commande', 'printgestion'), ['name' => $submit, 'class' => 'btn btn-primary', 'id' => "pg-order-submit-{$rand}"]);
        // Fenêtre des actions : le script du plugin est déjà là. Page entière : GLPI le charge en pied de page, après
        // ce bloc — l'appel attend la fin du chargement, sinon ni aperçu recalculé ni confirmation à l'envoi.
        echo "<script>(function (config) {"
            . " var start = function () { window.pgOrderPreview && window.pgOrderPreview(config); };"
            . " if (window.pgOrderPreview) { start(); } else { document.addEventListener('DOMContentLoaded', start); }"
            . " })(" . json_encode([
            'box'      => "pg-order-preview-{$rand}",
            'button'   => "pg-order-submit-{$rand}",
            'url'      => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/order_preview.php',
            'ids'      => $ids,
            'blocked'  => (object) $preview['blocked'],
            'total'    => $preview['total'],
            'messages' => [
                'location' => __('Choisissez le lieu de livraison de : %s', 'printgestion'),
                'none'    => __('Aucune cartouche ne peut être commandée : corrigez les lignes en rouge avant d\'envoyer.', 'printgestion'),
                'head'    => __('Ces cartouches ne peuvent pas être écrites dans le fichier Gesconso et ne seront PAS commandées :', 'printgestion'),
                'confirm' => __('Envoyer quand même la commande des %d autre(s) cartouche(s) ?', 'printgestion'),
            ],
        ], $flags) . ");</script>";
    }

    /**
     * Lignes cochées à commander, réduites au périmètre de l'utilisateur : [['printers_id', 'property', 'locations_id']].
     *
     * @param array    $locations printers_id => lieu de livraison choisi (0 ou absent : aucun choix)
     * @param string[] $also      autres toners ajoutés (clés de getCompanions(), le reste est ignoré)
     */
    public static function getOrderItems(array $ids, array $locations = [], array $also = []): array {
        $items = [];
        foreach ($ids as $id) {
            $row = new self();
            if ($row->getFromDB((int) $id) && PluginPrintgestionSecurity::canAccessPrinter((int) $row->fields['printers_id'])) {
                $printers_id = (int) $row->fields['printers_id'];
                $items[] = [
                    'printers_id'  => $printers_id,
                    'property'     => (string) $row->fields['toner_property'],
                    'locations_id' => max(0, (int) ($locations[$printers_id] ?? 0)),
                ];
            }
        }
        foreach ($also === [] ? [] : array_intersect_key(self::getCompanions($ids), array_flip($also)) as $row) {
            $items[] = [
                'printers_id'  => (int) $row['printers_id'],
                'property'     => (string) $row['toner_property'],
                'locations_id' => max(0, (int) ($locations[(int) $row['printers_id']] ?? 0)),
            ];
        }
        return $items;
    }

    // ── Autres toners de la même imprimante ───────────────────────────────────

    /** Un toner encore « Bon » qui a plus de jours devant lui n'est pas proposé, même sous le pourcentage. */
    const COMPANION_MAX_DAYS = 60;

    /**
     * Autres toners, bientôt à commander, des imprimantes de ces lignes : proposés, jamais ajoutés d'office, pour ne
     * faire qu'un seul envoi. En alerte, ou sous « Bientôt à commander sous (%) ». Jamais un toner en veille, pris en
     * charge, au niveau figé suspect ou sans cartouche connue, ni deux fois la même cartouche (trois couleurs en une).
     *
     * @param int[] $ids lignes d'Alertes toner déjà choisies
     * @return array « printers_id|propriété » => ligne ; cette clé survit à un recalcul, l'id de la ligne non
     */
    public static function getCompanions(array $ids): array {
        global $DB;

        $limit = PluginPrintgestionConfig::getTonerSetting('companion_level');
        if ($limit <= 0 || $ids === []) {
            return [];
        }
        $chosen = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'toner_property'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['id' => $ids, getEntitiesRestrictCriteria(self::getTable(), 'entities_id', '', false)],
        ]) as $row) {
            $chosen[(int) $row['printers_id'] . '|' . (string) $row['toner_property']] = [(int) $row['printers_id'], (string) $row['toner_property']];
        }
        if ($chosen === []) {
            return [];
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['a.printers_id', 'a.toner_property', 'a.toner_color', 'a.level_percent', 'a.days_remaining', 'a.status',
                'a.cartridge_label', 'p.name AS printer', 'e.completename AS client'],
            'FROM'       => self::getTable() . ' AS a',
            'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['a' => 'printers_id', 'p' => 'id']]],
            'LEFT JOIN'  => ['glpi_entities AS e' => ['ON' => ['a' => 'entities_id', 'e' => 'id']]],
            'WHERE'      => [
                'a.printers_id'    => array_values(array_unique(array_column($chosen, 0))),
                'a.has_expedition' => 0,
                'a.is_snoozed'     => 0,
                'a.level_suspect'  => 0,
                'p.is_deleted'     => 0,
                ['OR' => [['a.lock_reason' => null], ['a.lock_reason' => 'bypassed']]],
                ['OR' => [
                    ['a.status' => [PluginPrintgestionAlert::STATUS_CRITICAL, PluginPrintgestionAlert::STATUS_WATCH]],
                    [
                        ['a.level_percent' => ['>=', 0]],
                        ['a.level_percent' => ['<=', $limit]],
                        ['OR' => [['a.days_remaining' => null], ['a.days_remaining' => ['<=', self::COMPANION_MAX_DAYS]]]],
                    ],
                ]],
                getEntitiesRestrictCriteria('a', 'entities_id', '', false),
            ],
            'ORDER'      => ['p.name', 'a.level_percent', 'a.toner_property'],
        ]) as $row) {
            $key = (int) $row['printers_id'] . '|' . (string) $row['toner_property'];
            if (!isset($chosen[$key]) && PluginPrintgestionAlert::isToner((string) $row['toner_property'])) {
                $rows[$key] = $row;
            }
        }
        if ($rows === []) {
            return [];
        }
        PluginPrintgestionSnmpmapping::preloadResolutions(array_merge(
            array_values($chosen),
            array_map(static fn(array $r) => [(int) $r['printers_id'], (string) $r['toner_property']], array_values($rows))
        ));
        $taken = [];
        foreach ($chosen as [$printers_id, $property]) {
            $taken[$printers_id . '|' . (int) PluginPrintgestionSnmpmapping::resolveCartridge($printers_id, $property)['cartridgeitems_id']] = true;
        }
        foreach ($rows as $key => $row) {
            $printers_id  = (int) $row['printers_id'];
            $cartridge_id = (int) PluginPrintgestionSnmpmapping::resolveCartridge($printers_id, (string) $row['toner_property'])['cartridgeitems_id'];
            if ($cartridge_id <= 0 || isset($taken[$printers_id . '|' . $cartridge_id])) {
                unset($rows[$key]);
                continue;
            }
            $taken[$printers_id . '|' . $cartridge_id] = true;
            // Toner encore « Bon » : le calcul ne garde sa référence que pour les alertes.
            if ((string) ($row['cartridge_label'] ?? '') === '') {
                $rows[$key]['cartridge_label'] = PluginPrintgestionSnmpmapping::getCartridgeLabelForProperty($printers_id, (string) $row['toner_property']);
            }
        }
        return $rows;
    }

    /** Clés de getCompanions() reçues d'un formulaire : des chaînes, une seule fois chacune. */
    public static function companionKeys(mixed $raw): array {
        return array_values(array_unique(array_filter((array) $raw, 'is_string')));
    }

    /** « Autres toners de cette imprimante, bientôt à commander » : cases décochées, avec le niveau et les jours restants. */
    public static function renderCompanionChoice(array $companions): string {
        if ($companions === []) {
            return '';
        }
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $several = count(array_unique(array_column($companions, 'printers_id'))) > 1;
        $rand    = mt_rand();
        $html    = "<div class='border rounded px-3 py-2 mb-3'><div class='fw-bold mb-1'><i class='ti ti-droplet-half-2 me-1'></i>"
            . $esc($several
                ? __('Autres toners de ces imprimantes, bientôt à commander', 'printgestion')
                : __('Autres toners de cette imprimante, bientôt à commander', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Un toner coché part dans la même commande : un seul envoi.', 'printgestion')) . "</div><div style='max-height:16rem;overflow:auto'>";
        foreach (array_keys($companions) as $i => $key) {
            $row   = $companions[$key];
            $facts = [
                self::levelLabel((int) $row['level_percent']),
                $row['days_remaining'] !== null
                    ? sprintf(_n('%d jour restant', '%d jours restants', (int) $row['days_remaining'], 'printgestion'), (int) $row['days_remaining'])
                    : __('jours restants inconnus', 'printgestion'),
                (string) $row['cartridge_label'],
            ];
            $html .= "<div class='form-check my-1'><input type='checkbox' class='form-check-input' name='pg_also[]' value='" . $esc($key) . "' id='pg-also-{$rand}-{$i}'>"
                . "<label class='form-check-label' for='pg-also-{$rand}-{$i}'>" . self::tonerDot((string) $row['toner_color'])
                . $esc(($several ? $row['printer'] . ' — ' : '') . PluginPrintgestionManualreading::labelFor((string) $row['toner_property']))
                . " <span class='text-muted'>· " . $esc(implode(' · ', $facts)) . '</span></label></div>';
        }
        return $html . '</div></div>';
    }

    /** Pastille à la couleur du toner, devant son nom (jamais seule) ; rien pour une couleur inconnue. */
    private static function tonerDot(string $color): string {
        return isset(PluginPrintgestionTonerchart::COLORS[$color])
            ? "<span class='d-inline-block rounded-circle border me-1' style='width:.7em;height:.7em;background:" . PluginPrintgestionTonerchart::COLORS[$color] . "' aria-hidden='true'></span>"
            : '';
    }

    /**
     * Imprimantes de la commande dont le lieu a des sous-lieux : c'est pour elles que le lieu de livraison se choisit.
     *
     * @return array printers_id => ['name' => string, 'locations_id' => lieu de l'imprimante, 'entities_id' => int]
     */
    public static function getPrintersToLocate(array $items): array {
        $out = [];
        foreach ($items as $item) {
            $printers_id = (int) $item['printers_id'];
            if (isset($out[$printers_id])) {
                continue;
            }
            $printer = new Printer();
            if (!$printer->getFromDB($printers_id)) {
                continue;
            }
            $locations_id = (int) $printer->fields['locations_id'];
            if (!empty(PluginPrintgestionDeliverylocation::subLocations($locations_id))) {
                $out[$printers_id] = [
                    'name'         => (string) $printer->fields['name'],
                    'locations_id' => $locations_id,
                    'entities_id'  => (int) $printer->fields['entities_id'],
                ];
            }
        }
        return $out;
    }

    /** Lieux proposés d'office : le dernier sous-lieu choisi pour chaque imprimante qui en a (printers_id => locations_id). */
    public static function getDefaultLocations(array $items): array {
        $out = [];
        foreach (self::getPrintersToLocate($items) as $printers_id => $printer) {
            $last = PluginPrintgestionExpedition::getLastDeliveryLocation($printers_id, $printer['locations_id']);
            if ($last > 0) {
                $out[$printers_id] = $last;
            }
        }
        return $out;
    }

    /**
     * Choix du lieu de livraison, une ligne par imprimante dont le lieu a des sous-lieux : liste native des lieux
     * (Location::dropdown), réduite au lieu de l'imprimante et à tous ses sous-lieux. Rien pour les autres
     * imprimantes : elles sont livrées à leur lieu.
     */
    public static function renderLocationChoice(array $items): string {
        $printers = self::getPrintersToLocate($items);
        if (empty($printers)) {
            return '';
        }
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $chosen = [];
        foreach ($items as $item) {
            $chosen[(int) $item['printers_id']] = (int) ($item['locations_id'] ?? 0);
        }
        $html = "<div class='border rounded px-3 py-2 mb-3'><div class='fw-bold mb-1'><i class='ti ti-map-pin me-1'></i>"
            . $esc(__('Lieu de livraison', 'printgestion')) . "</div><div class='text-muted small mb-2'>"
            . $esc(__('Ces imprimantes ont des sous-lieux (étages, services…) : choisissez où livrer. Le lieu choisi donne l\'adresse de livraison Sage et le contact du mail de courtoisie ; il est proposé à la commande suivante.', 'printgestion'))
            . "</div>";
        foreach ($printers as $printers_id => $printer) {
            $html .= "<div class='row g-2 align-items-center mb-1' data-pg-location-for='" . $esc($printer['name']) . "'>"
                . "<div class='col-sm-4 text-truncate'>" . $esc($printer['name']) . "</div><div class='col-sm-8'>"
                . Location::dropdown([
                    'name'                => 'pg_location[' . $printers_id . ']',
                    'value'               => $chosen[$printers_id] ?? 0,
                    'condition'           => ['glpi_locations.id' => array_merge([$printer['locations_id']], PluginPrintgestionDeliverylocation::subLocations($printer['locations_id']))],
                    'display_emptychoice' => true,
                    'emptylabel'          => __('— Choisir le lieu de livraison —', 'printgestion'),
                    'width'               => '100%',
                    'display'             => false,
                ])
                . "</div></div>";
        }
        return $html . "</div>";
    }

    /**
     * Imprimantes dont le lieu de livraison reste à choisir : lieu à sous-lieux, et aucun lieu choisi sous le sien.
     *
     * @return string[] noms des imprimantes
     */
    public static function getMissingLocations(array $items): array {
        $missing = [];
        $chosen  = [];
        foreach ($items as $item) {
            $chosen[(int) $item['printers_id']] = (int) ($item['locations_id'] ?? 0);
        }
        foreach (self::getPrintersToLocate($items) as $printers_id => $printer) {
            if (!PluginPrintgestionDeliverylocation::isWithin($chosen[$printers_id] ?? 0, $printer['locations_id'])) {
                $missing[] = $printer['name'];
            }
        }
        return $missing;
    }

    /**
     * Aperçu de la commande, avec les références saisies (pg_newcart) contrôlées comme si les cartouches existaient :
     * en rouge ce qui ne pourra pas être écrit dans le fichier Gesconso, en vert ce que la saisie débloque.
     *
     * @return array ['html' => string, 'blocked' => « printers_id|property » => motif, 'total' => int]
     */
    public static function renderOrderPreview(array $items, $newcart): array {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $quick   = PluginPrintgestionCartridgesnmp::previewQuickLink(PluginPrintgestionCartridgesnmp::getMissingReferences($items), $newcart);
        $preview = PluginPrintgestionExpedition::previewPurchaseOrder($items, $quick['cartridges']);
        $blocked = $preview['line_errors'];
        // Saisie refusée (référence inconnue de Sage, doublon…) : son motif remplace « aucune cartouche liée ».
        foreach ($quick['errors'] as $key => $message) {
            if (isset($blocked[$key])) {
                $blocked[$key] = [($preview['labels'][$key] ?? $key) . ' : ' . $message];
            }
        }
        $ready = array_diff_key($quick['notes'], $blocked);
        $total = count($preview['labels']);
        $html  = '';

        if (!empty($blocked)) {
            $html .= "<div class='alert alert-danger py-2'><div class='w-100'><div class='fw-bold'><i class='ti ti-alert-circle me-1'></i>" . $esc(sprintf(
                _n('%d cartouche ne peut pas être écrite dans le fichier Gesconso : elle ne sera pas commandée.', '%d cartouches ne peuvent pas être écrites dans le fichier Gesconso : elles ne seront pas commandées.', count($blocked), 'printgestion'),
                count($blocked)
            )) . "</div><ul class='small mb-1'>";
            foreach (array_slice(array_merge(...array_values($blocked)), 0, 20) as $message) {
                $html .= '<li>' . $esc($message) . '</li>';
            }
            $html .= "</ul><div class='small'>" . $esc($total > count($blocked)
                ? sprintf(__('Les %d autre(s) partent normalement, après confirmation à l\'envoi.', 'printgestion'), $total - count($blocked))
                : __('Aucune cartouche commandable en l\'état.', 'printgestion')) . "</div></div></div>";
        }
        if ((empty($blocked) && $total > 0) || !empty($ready)) {
            $html .= "<div class='alert alert-success py-2'><div class='w-100'><div class='fw-bold'><i class='ti ti-circle-check me-1'></i>" . $esc(empty($blocked)
                ? sprintf(_n('%d cartouche pourra être écrite dans le fichier Gesconso.', 'Les %d cartouches pourront être écrites dans le fichier Gesconso.', $total, 'printgestion'), $total)
                : __('Débloquées par votre saisie :', 'printgestion')) . "</div>";
            if (!empty($ready)) {
                $html .= "<ul class='small mb-0'>";
                foreach ($ready as $key => $note) {
                    $html .= '<li>' . $esc(($preview['labels'][$key] ?? $key) . ' : ' . $note) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '</div></div>';
        }

        return [
            'html'    => $html . self::renderDeliverySummary($items)
                . PluginPrintgestionGesconso::renderNoticesSummary($preview['notices'], 'pg-order-notices'),
            'blocked' => array_map(static fn(array $messages) => (string) reset($messages), $blocked),
            'total'   => $total,
        ];
    }

    /**
     * Où part chaque imprimante, avant le clic : lieu de livraison, intitulé Sage (et d'où il vient), adresses du mail
     * de courtoisie (et d'où elles viennent). Un lieu encore à choisir est en rouge.
     */
    public static function renderDeliverySummary(array $items): string {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $missing = array_flip(self::getMissingLocations($items));
        $lines   = [];
        $seen    = [];
        foreach ($items as $item) {
            $printers_id = (int) $item['printers_id'];
            if (isset($seen[$printers_id])) {
                continue;
            }
            $seen[$printers_id] = true;
            $printer = new Printer();
            if (!$printer->getFromDB($printers_id)) {
                continue;
            }
            $name = (string) $printer->fields['name'];
            if (isset($missing[$name])) {
                $lines[] = "<li class='text-danger'><strong>" . $esc($name) . '</strong> : '
                    . $esc(__('lieu de livraison à choisir ci-dessus.', 'printgestion')) . '</li>';
                continue;
            }
            $entities_id = (int) $printer->fields['entities_id'];
            $delivery_id = PluginPrintgestionDeliverylocation::resolveForPrinter((int) $printer->fields['locations_id'], (int) ($item['locations_id'] ?? 0));
            $delivery    = PluginPrintgestionDeliverylocation::describe($delivery_id, $entities_id);
            $rule        = PluginPrintgestionSage::describeRule($entities_id, $delivery);
            $courtesy    = PluginPrintgestionExpedition::resolveCourtesyRecipients($printers_id, $delivery_id);

            $parts   = [$delivery['completename'] !== ''
                ? sprintf(__('livraison « %s »', 'printgestion'), $delivery['completename'])
                : __('imprimante sans lieu', 'printgestion')];
            $parts[] = $rule['label'] === ''
                ? __('intitulé Sage absent', 'printgestion')
                : sprintf(
                    $rule['label_source'] === 'location' ? __('intitulé Sage « %1$s » (code du lieu « %2$s »)', 'printgestion') : __('intitulé Sage « %1$s » (commentaires de l\'entité)', 'printgestion'),
                    $rule['label'],
                    $rule['label_location']
                );
            $sources = [
                'location' => __('commentaire du lieu « %s »', 'printgestion'),
                'user'     => __('utilisateur %s', 'printgestion'),
                'entity'   => __('messagerie de l\'entité « %s »', 'printgestion'),
            ];
            $parts[] = empty($courtesy['recipients'])
                ? __('courtoisie : aucune adresse', 'printgestion')
                : sprintf(
                    __('courtoisie : %1$s (%2$s)', 'printgestion'),
                    implode(', ', array_column($courtesy['recipients'], 'email')),
                    sprintf($sources[$courtesy['source']], $courtesy['from'])
                );
            $lines[] = '<li><strong>' . $esc($name) . '</strong> : ' . $esc(implode(' · ', $parts)) . '</li>';
        }
        if (empty($lines)) {
            return '';
        }
        return "<div class='alert alert-info py-2'><div class='w-100'><div class='fw-bold'><i class='ti ti-map-pin me-1'></i>"
            . $esc(__('Livraison et courtoisie', 'printgestion')) . "</div><ul class='small mb-0'>" . implode('', $lines) . '</ul></div></div>';
    }

    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {
        if ($ma->getAction() === 'pg_order') {
            self::processOrder($ma, $item, $ids);
            return;
        }
        if ($ma->getAction() === 'pg_to_demande') {
            self::processToDemande($ma, $item, $ids);
            return;
        }
        if (str_starts_with($ma->getAction(), 'pg_transfer_')) {
            self::processTransfer($ma, $item, $ids);
            return;
        }
        if (in_array($ma->getAction(), ['pg_snooze_replaced', 'pg_snooze', 'pg_unsnooze'], true)) {
            self::processSnooze($ma, $item, $ids);
            return;
        }
        if ($ma->getAction() === PluginPrintgestionPrinternote::ACTION) {
            PluginPrintgestionPrinternote::process($ma, self::class, $ids);
            return;
        }

        $input       = $ma->getInput();
        $action      = $ma->getAction();
        $printer_ids = [];
        // Droit de chaque action : l'annulation d'un envoi relève des expéditions, le reste des alertes toner.
        $right       = $action === 'pg_cancel_shipment' ? 'plugin_printgestion_expedition' : 'plugin_printgestion_dashboard';
        $reason      = trim((string) ($input['pg_cancel_reason'] ?? ''));
        if ($action === 'pg_cancel_shipment' && $reason === '') {
            $ma->addMessage(htmlspecialchars(__('Motif de l\'annulation obligatoire : aucun envoi annulé.', 'printgestion'), ENT_QUOTES, 'UTF-8'));
            foreach ($ids as $id) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
            }
            return;
        }
        // Seuils : saisis une fois pour toutes les lignes, appliqués une fois par imprimante.
        $thresholds = [];
        if ($action === 'pg_thresholds') {
            foreach (array_keys(PluginPrintgestionPrinterThresholdsTab::FIELDS) as $field) {
                $raw = trim((string) ($input['pg_th'][$field] ?? ''));
                if (!empty($input['pg_th_reset'])) {
                    $thresholds[$field] = '';
                } elseif ($raw !== '') {
                    $thresholds[$field] = $raw;
                }
            }
        }
        $done_printers = [];

        foreach ($ids as $id) {
            if (!$item->getFromDB($id)) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
                continue;
            }
            // Droit d'agir et cloisonnement client, vérifiés à chaque ligne.
            if (!Session::haveRight($right, UPDATE)
                || !PluginPrintgestionSecurity::canAccessPrinter((int) $item->fields['printers_id'])) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            $printers_id = (int) $item->fields['printers_id'];
            $property    = (string) $item->fields['toner_property'];

            $ok = false;
            if ($action === 'pg_suspect') {
                $choice = (string) ($input['pg_suspect'] ?? 'auto');
                $ok     = PluginPrintgestionToneroverride::set($printers_id, $property, $choice === 'auto' ? null : $choice === '1')
                    || $choice === 'auto';
            } elseif ($action === 'pg_cancel_shipment') {
                $expedition = PluginPrintgestionExpedition::getActiveForPrinterProperty($printers_id, $property);
                $ok         = $expedition !== null && PluginPrintgestionExpedition::cancel((int) $expedition['id'], $reason);
                if ($ok && !empty($input['pg_reproposable'])) {
                    PluginPrintgestionDemande::markReproposableForExpedition((int) $expedition['id']);
                }
                if ($expedition === null) {
                    $ma->addMessage(htmlspecialchars(sprintf(
                        __('%1$s — %2$s : aucun envoi en cours à annuler.', 'printgestion'),
                        Dropdown::getDropdownName('glpi_printers', $printers_id),
                        $property
                    ), ENT_QUOTES, 'UTF-8'));
                }
            } elseif ($action === 'pg_thresholds') {
                $ok = empty($thresholds)
                    || isset($done_printers[$printers_id])
                    || PluginPrintgestionPrinterThresholdsTab::saveFor($printers_id, $thresholds);
                $done_printers[$printers_id] = true;
            }
            $ma->itemDone($item->getType(), $id, $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
            if ($ok) {
                $printer_ids[$printers_id] = $printers_id;
            }
        }

        // Lignes des imprimantes touchées recalculées aussitôt (statut, verrous).
        if (!empty($printer_ids)) {
            self::rebuild(array_values($printer_ids));
        }
    }

    /**
     * Mettre en veille ou réactiver l'alerte des toners cochés et accessibles : écriture et recalcul en groupe, messages,
     * puis itemDone() une fois avec la liste — passé 5 secondes, GLPI y recharge la page et ce qui suit n'est jamais fait.
     */
    private static function processSnooze(MassiveAction $ma, CommonDBTM $item, array $ids): void {
        global $DB;

        $action = $ma->getAction();
        $done   = [MassiveAction::ACTION_OK => [], MassiveAction::ACTION_NORIGHT => [], MassiveAction::ACTION_KO => []];
        $rows   = [];
        foreach ($DB->request(['SELECT' => ['id', 'printers_id', 'toner_property'], 'FROM' => self::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $rows[(int) $row['id']] = ['printers_id' => (int) $row['printers_id'], 'property' => (string) $row['toner_property']];
        }
        // Droit d'agir et cloisonnement client, vérifiés à chaque ligne (une lecture par imprimante).
        $right  = Session::haveRight('plugin_printgestion_dashboard', UPDATE);
        $access = [];
        $slots  = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                $done[MassiveAction::ACTION_KO][] = $id;
                continue;
            }
            $printers_id = $rows[$id]['printers_id'];
            $access[$printers_id] ??= $right && PluginPrintgestionSecurity::canAccessPrinter($printers_id);
            if ($access[$printers_id]) {
                $slots[$id] = $rows[$id];
            } else {
                $done[MassiveAction::ACTION_NORIGHT][] = $id;
            }
        }
        // Envoi ou demande déjà en cours : ce verrou tient déjà jusqu'à la pose, et la veille gênerait la demande.
        if ($action === 'pg_snooze_replaced') {
            $locks = PluginPrintgestionGuard::evaluate(array_values($slots));
            foreach ($slots as $id => $slot) {
                $lock = $locks[$slot['printers_id'] . '|' . $slot['property']] ?? null;
                if ($lock !== null && in_array($lock['reason'], [PluginPrintgestionGuard::REASON_IN_PROGRESS, PluginPrintgestionGuard::REASON_DEMANDE], true)) {
                    unset($slots[$id]);
                    $done[MassiveAction::ACTION_KO][] = $id;
                    $ma->addMessage(htmlspecialchars(sprintf(
                        __('%1$s — %2$s : déjà pris en charge, alerte inchangée — %3$s', 'printgestion'),
                        Dropdown::getDropdownName('glpi_printers', $slot['printers_id']),
                        PluginPrintgestionManualreading::labelFor($slot['property']),
                        $lock['message']
                    ), ENT_QUOTES, 'UTF-8'));
                }
            }
        }
        if ($slots !== []) {
            $list = array_values($slots);
            $ok   = match ($action) {
                'pg_snooze_replaced' => PluginPrintgestionAlert::snooze($list, PluginPrintgestionConfig::getTonerSetting('snooze_replaced_max_days'), true),
                'pg_snooze'          => PluginPrintgestionAlert::snooze($list, max(1, min(365, (int) ($ma->getInput()['days'] ?? 7)))),
                default              => PluginPrintgestionAlert::clearSnoozes($list),
            };
            if ($ok) {
                self::rebuild(array_column($list, 'printers_id'));
            }
            $result        = $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO;
            $done[$result] = array_merge($done[$result], array_keys($slots));
        }
        // Les lignes faites d'abord : si GLPI recharge la page ici, il ne reste que les refusées.
        foreach ($done as $result => $list) {
            if ($list !== []) {
                $ma->itemDone($item->getType(), $list, $result);
            }
        }
    }

    /**
     * Mettre en demande d'envoi : les toners cochés, accessibles, ajoutés à la demande à valider de leur client et
     * de leur site (Demande::addLines()). Un toner verrouillé est refusé, motif à l'appui.
     */
    private static function processToDemande(MassiveAction $ma, CommonDBTM $item, array $ids): void {
        $items  = [];
        $by_key = [];
        foreach ($ids as $id) {
            if (!PluginPrintgestionDemande::canUpdate()
                || !$item->getFromDB($id)
                || !PluginPrintgestionSecurity::canAccessPrinter((int) $item->fields['printers_id'])) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            $key            = (int) $item->fields['printers_id'] . '|' . (string) $item->fields['toner_property'];
            $by_key[$key][] = $id;
            $items[]        = [
                'printers_id' => (int) $item->fields['printers_id'],
                'property'    => (string) $item->fields['toner_property'],
                'level'       => self::levelOf($item->fields),
                'days'        => $item->fields['days_remaining'] !== null ? (int) $item->fields['days_remaining'] : null,
            ];
        }
        if (empty($items)) {
            return;
        }
        $result = PluginPrintgestionDemande::addLines($items);
        $states = [MassiveAction::ACTION_OK => [], MassiveAction::ACTION_KO => []];
        foreach ($by_key as $key => $row_ids) {
            $ok    = isset($result['added'][$key]);
            $state = $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO;
            array_push($states[$state], ...$row_ids);
            if (!$ok) {
                [$printers_id, $property] = explode('|', $key, 2);
                $ma->addMessage(htmlspecialchars(sprintf(
                    __('%1$s — %2$s : non mis en demande — %3$s', 'printgestion'),
                    Dropdown::getDropdownName('glpi_printers', (int) $printers_id),
                    PluginPrintgestionManualreading::labelFor($property),
                    (string) ($result['refused'][$key] ?? '')
                ), ENT_QUOTES, 'UTF-8'));
            }
        }
        $demandes = array_values(array_unique($result['added']));
        if (!empty($demandes)) {
            // Réussite : en message de session. GLPI affiche ceux de addMessage() en rouge, sous le titre « Erreur ».
            Session::addMessageAfterRedirect(htmlspecialchars(sprintf(
                _n('Mis en demande d\'envoi : demande #%s, à valider.', 'Mis en demande d\'envoi : demandes #%s, à valider.', count($demandes), 'printgestion'),
                implode(', #', $demandes)
            ), ENT_QUOTES, 'UTF-8'), false, INFO);
            self::rebuild(array_values(array_unique(array_map(static fn(array $i) => $i['printers_id'], $items))));
        }
        // En dernier : au-delà de 5 secondes, GLPI recharge la page dès itemDone().
        foreach (array_filter($states) as $state => $row_ids) {
            $ma->itemDone($item->getType(), $row_ids, $state);
        }
    }

    // ── Transférer une alerte (planification, technicien) ─────────────────────

    /** Rôles visés par une action de transfert : rôle => libellé. */
    public static function transferRoles(string $action): array {
        $labels = [
            'planif'     => __('Planification', 'printgestion'),
            'technicien' => __('Technicien', 'printgestion'),
        ];
        return match ($action) {
            'pg_transfer_planif' => ['planif' => $labels['planif']],
            'pg_transfer_tech'   => ['technicien' => $labels['technicien']],
            'pg_transfer_both'   => $labels,
            default              => [],
        };
    }

    /** Trace lisible du dernier transfert d'une ligne : « à la planification le 12/11 par J. Dupont ». */
    public static function describeTransfer(string $roles, string $date, int $users_id): string {
        return mb_substr(sprintf(
            __('%1$s le %2$s par %3$s', 'printgestion'),
            self::transferTargetsText(explode(',', $roles)),
            Html::convDate(substr($date, 0, 10)),
            $users_id > 0 ? getUserName($users_id) : __('GLPI', 'printgestion')
        ), 0, 255);
    }

    /** « à la planification », « au technicien », « à la planification et au technicien ». */
    public static function transferTargetsText(array $roles): string {
        $names = ['planif' => __('à la planification', 'printgestion'), 'technicien' => __('au technicien', 'printgestion')];
        return implode(__(' et ', 'printgestion'), array_values(array_intersect_key($names, array_flip($roles))));
    }

    /**
     * Transférer : un seul mail pour toutes les lignes cochées, aux rôles choisis ; chaque ligne garde la trace du
     * transfert (table alerttransfers, colonne « Transférée »). Rien d'autre ne change : la ligne reste commandable.
     */
    private static function processTransfer(MassiveAction $ma, CommonDBTM $item, array $ids): void {
        global $DB;

        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $roles   = array_keys(self::transferRoles($ma->getAction()));
        $comment = mb_substr(trim((string) ($ma->getInput()['pg_transfer_comment'] ?? '')), 0, 1000);
        $rows    = [];
        $done    = [];
        foreach ($ids as $id) {
            if (!Session::haveRight('plugin_printgestion_dashboard', UPDATE)
                || !$item->getFromDB($id)
                || !PluginPrintgestionSecurity::canAccessPrinter((int) $item->fields['printers_id'])) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            $printer = new Printer();
            $printer->getFromDB((int) $item->fields['printers_id']);
            $rows[] = [
                'printers_id'    => (int) $item->fields['printers_id'],
                'printer_name'   => (string) ($printer->fields['name'] ?? ''),
                'entity_name'    => (string) Dropdown::getDropdownName('glpi_entities', (int) $item->fields['entities_id']),
                'location'       => (int) ($printer->fields['locations_id'] ?? 0) > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $printer->fields['locations_id']) : '',
                'property'       => (string) $item->fields['toner_property'],
                'level'          => self::levelOf($item->fields),
                'level_state'    => self::levelStateOf($item->fields),
                'days_remaining' => $item->fields['days_remaining'] !== null ? (int) $item->fields['days_remaining'] : null,
                'cartridge'      => (string) ($item->fields['cartridge_label'] ?? ''),
            ];
            $done[] = $id;
        }
        if (empty($rows)) {
            return;
        }
        // Un rôle sans destinataire ne bloque pas l'autre ; aucun destinataire du tout : rien ne part, et on le dit.
        $empty = array_filter($roles, static fn(string $role) => empty(PluginPrintgestionAlert::resolveRecipientsForRole($role)));
        $sent  = PluginPrintgestionNotify::raise(new PluginPrintgestionAlert(), 'alert_transfer', [
            'rows'        => $rows,
            'roles'       => $roles,
            'comment'     => $comment,
            'author'      => getUserName((int) Session::getLoginUserID()),
            'entities_id' => 0,
        ]);
        if (!$sent['ok']) {
            $ma->addMessage($esc(sprintf(__('Alerte non transférée : %s.', 'printgestion'), $sent['error'])));
            $ma->itemDone($item->getType(), $done, MassiveAction::ACTION_KO);
            return;
        }
        $now  = $_SESSION['glpi_currenttime'];
        $info = self::describeTransfer(implode(',', $roles), $now, (int) Session::getLoginUserID());
        foreach ($rows as $row) {
            $DB->insert('glpi_plugin_printgestion_alerttransfers', [
                'printers_id'    => $row['printers_id'],
                'toner_property' => $row['property'],
                'roles'          => implode(',', $roles),
                'comment'        => $comment,
                'users_id'       => (int) Session::getLoginUserID(),
                'date_creation'  => $now,
            ]);
        }
        // La trace se lit tout de suite, sans attendre le recalcul horaire (qui la reprendra de la table).
        $DB->update(self::getTable(), ['transfer_info' => $info], ['id' => $done]);
        Session::addMessageAfterRedirect($esc(sprintf(
            _n('%1$d alerte transférée %2$s.', '%1$d alertes transférées %2$s.', count($rows), 'printgestion'),
            count($rows),
            self::transferTargetsText($roles)
        )), false, INFO);
        if (!empty($empty)) {
            $ma->addMessage($esc(sprintf(
                __('Rôle sans destinataire, non prévenu : %s. Choisissez son groupe dans Configuration → Print Gestion → Rôles & notifications.', 'printgestion'),
                implode(', ', array_intersect_key(self::transferRoles('pg_transfer_both'), array_flip($empty)))
            )));
        }
        // En dernier : au-delà de 5 secondes, GLPI recharge la page dès itemDone(), et le mail repartirait.
        $ma->itemDone($item->getType(), $done, MassiveAction::ACTION_OK);
    }

    /**
     * Derniers transferts (30 jours) des imprimantes données : « printers_id|propriété » => trace lisible.
     *
     * @param int[] $printer_ids
     */
    public static function getTransferInfos(array $printer_ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids))));
        if (empty($ids) || !$DB->tableExists('glpi_plugin_printgestion_alerttransfers')) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'toner_property', 'roles', 'users_id', 'date_creation'],
            'FROM'   => 'glpi_plugin_printgestion_alerttransfers',
            'WHERE'  => ['printers_id' => $ids, 'date_creation' => ['>=', date('Y-m-d H:i:s', strtotime('-30 days'))]],
            'ORDER'  => ['id DESC'],
        ]) as $row) {
            $out[(int) $row['printers_id'] . '|' . (string) $row['toner_property']] ??= self::describeTransfer((string) $row['roles'], (string) $row['date_creation'], (int) $row['users_id']);
        }
        return $out;
    }

    /** Messages écrits au transfert, lus une fois par affichage : « printers_id|propriété » => message. */
    private static ?array $transfer_messages = null;

    /** Message du dernier transfert d'un toner (30 jours, comme sa trace) ; vide s'il n'y en avait pas. */
    private static function getTransferMessage(int $printers_id, string $property): string {
        global $DB;

        if (self::$transfer_messages === null) {
            self::$transfer_messages = [];
            foreach ($DB->request([
                'SELECT'     => ['t.printers_id', 't.toner_property', 't.comment'],
                'FROM'       => 'glpi_plugin_printgestion_alerttransfers AS t',
                'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['t' => 'printers_id', 'p' => 'id']]],
                'WHERE'      => array_merge(
                    ['t.date_creation' => ['>=', date('Y-m-d H:i:s', strtotime('-30 days'))]],
                    PluginPrintgestionSecurity::getPrinterCriteria('p')
                ),
                'ORDER'      => ['t.id DESC'],
            ]) as $row) {
                self::$transfer_messages[(int) $row['printers_id'] . '|' . (string) $row['toner_property']] ??= trim((string) $row['comment']);
            }
        }
        return self::$transfer_messages[$printers_id . '|' . $property] ?? '';
    }

    /** Commander : une seule commande pour toutes les lignes cochées, accessibles. */
    private static function processOrder(MassiveAction $ma, CommonDBTM $item, array $ids): void {
        $result = self::orderLines($ids, $ma->getInput());
        foreach ($result['messages'] as $message) {
            Session::addMessageAfterRedirect(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), false, $result['level']);
        }
        // Messages d'abord, puis un appel par résultat, lignes commandées en tête : au-delà de 5 secondes, GLPI recharge
        // la page dès le premier itemDone() et rejoue les lignes restantes, dont les identifiants viennent de changer.
        // Seulement les lignes cochées au départ : un toner ajouté n'est pas dans la liste de GLPI.
        foreach ([MassiveAction::ACTION_OK, MassiveAction::ACTION_KO, MassiveAction::ACTION_NORIGHT] as $state) {
            $done = array_keys($result['done'], $state, true);
            if ($done !== []) {
                $ma->itemDone($item->getType(), $done, $state);
            }
        }
    }

    /**
     * La commande elle-même, sans la fenêtre des actions : appelée par l'action « Commander » et par la page
     * « Commande du jour ». Une seule commande pour toutes les lignes données et accessibles ; le lien vers le fichier
     * Gesconso archivé est posé en message de session, son téléchargement mis en attente si la case est cochée.
     *
     * @param array $input ce que le formulaire de renderOrderForm() envoie (pg_also, pg_exclude, pg_location, pg_newcart,
     *                     send_planif, send_courtesy, download_gesconso)
     * @return array ['ok' => bool, 'level' => ERROR, WARNING (partie, mais à lire) ou INFO, 'done' => [id => MassiveAction::ACTION_*],
     *                'messages' => string[] (texte brut)]
     */
    public static function orderLines(array $ids, array $input): array {
        $out         = ['ok' => false, 'level' => ERROR, 'done' => [], 'messages' => []];
        $attention   = false;
        $item        = new self();
        $items       = [];
        $ordered_ids = [];
        $printer_ids = [];
        // Lignes que Gesconso ne pouvait pas recevoir, retirées sur confirmation au clic : ni commandées ni enregistrées.
        $exclude  = array_flip(array_map('strval', (array) ($input['pg_exclude'] ?? [])));
        $excluded = [];
        // Lieu de livraison choisi par imprimante (liste du sous-formulaire), revérifié par Expedition::buildPurchaseRowData().
        $locations = array_map('intval', (array) ($input['pg_location'] ?? []));
        $seen      = [];
        $to_item   = static fn(array $fields): array => [
            'printers_id'  => (int) $fields['printers_id'],
            'property'     => (string) $fields['toner_property'],
            'level'        => self::levelOf($fields),
            'level_state'  => self::levelStateOf($fields),
            'days'         => $fields['days_remaining'] !== null ? (int) $fields['days_remaining'] : null,
            'locations_id' => max(0, $locations[(int) $fields['printers_id']] ?? 0),
        ];
        $to_label  = static fn(array $fields): string => Dropdown::getDropdownName('glpi_printers', (int) $fields['printers_id'])
            . ' — ' . PluginPrintgestionManualreading::labelFor((string) $fields['toner_property']);

        foreach ($ids as $id) {
            if (!Session::haveRight('plugin_printgestion_validation', UPDATE)
                || !$item->getFromDB($id)
                || !PluginPrintgestionSecurity::canAccessPrinter((int) $item->fields['printers_id'])) {
                $out['done'][$id] = MassiveAction::ACTION_NORIGHT;
                continue;
            }
            $seen[] = $id;
            if (isset($exclude[(int) $item->fields['printers_id'] . '|' . (string) $item->fields['toner_property']])) {
                $excluded[]       = $to_label($item->fields);
                $out['done'][$id] = MassiveAction::ACTION_KO;
                continue;
            }
            $items[]       = $to_item($item->fields);
            $ordered_ids[] = $id;
            $printer_ids[(int) $item->fields['printers_id']] = (int) $item->fields['printers_id'];
        }
        // Autres toners cochés : liste repassée côté serveur et verrous relus. Celui qui n'est plus commandable est retiré
        // de la commande avec son motif ; il ne fait pas refuser les autres.
        $also = $seen === [] ? [] : self::companionKeys($input['pg_also'] ?? []);
        if ($also !== []) {
            $companions = array_intersect_key(self::getCompanions($seen), array_flip($also));
            $locks      = PluginPrintgestionGuard::evaluateLive(array_map($to_item, array_values($companions)));
            foreach ($companions as $key => $row) {
                if (!empty($locks[$key]['blocking'])) {
                    $attention         = true;
                    $out['messages'][] = sprintf(__('%1$s retiré de la commande : %2$s', 'printgestion'), $to_label($row), $locks[$key]['message']);
                } elseif (isset($exclude[$key])) {
                    $excluded[] = $to_label($row);
                } else {
                    $items[] = $to_item($row);
                    $printer_ids[(int) $row['printers_id']] = (int) $row['printers_id'];
                }
            }
            $gone = count($also) - count($companions);
            // Rien de commandé dans ce passage (reprise de GLPI après 5 secondes) : rien à dire des autres toners.
            if ($gone > 0 && $ordered_ids !== []) {
                $attention         = true;
                $out['messages'][] = self::companionsGoneMessage($gone);
            }
        }
        $all = static function (int $state) use (&$out, &$ordered_ids): void {
            foreach ($ordered_ids as $id) {
                $out['done'][$id] = $state;
            }
        };
        if (!empty($excluded)) {
            $out['messages'][] = sprintf(
                __('Non commandée(s), retirée(s) de la commande à votre demande : %s.', 'printgestion'),
                implode(', ', $excluded)
            );
        }
        if (empty($items)) {
            return $out;
        }
        // Lieu de livraison obligatoire pour une imprimante dont le lieu a des sous-lieux : jamais livrée au hasard.
        $missing = self::getMissingLocations($items);
        if (!empty($missing)) {
            $out['messages'][] = sprintf(
                __('Commande non envoyée : lieu de livraison à choisir pour %s. Rien n\'a été enregistré.', 'printgestion'),
                implode(', ', $missing)
            );
            $all(MassiveAction::ACTION_KO);
            return $out;
        }

        // Références saisies dans le sous-formulaire : cartouches créées ou liées avant la commande, qui les résout.
        if (!empty($input['pg_newcart'])) {
            $quick = PluginPrintgestionCartridgesnmp::applyQuickLink(
                PluginPrintgestionCartridgesnmp::getMissingReferences($items),
                $input['pg_newcart']
            );
            foreach ($quick['messages'] as $message) {
                $out['messages'][] = (string) $message;
            }
            if (!$quick['ok']) {
                $out['messages'][] = __('Commande non envoyée : aucune cartouche n\'a été créée.', 'printgestion');
                $all(MassiveAction::ACTION_KO);
                return $out;
            }
            if ($quick['done']) {
                // Colonne « référence » des lignes à jour même si la commande est refusée ensuite.
                self::rebuild(array_values($printer_ids));
            }
        }

        $result = PluginPrintgestionExpedition::createPurchaseOrder(
            $items,
            !empty($input['send_planif']),
            !empty($input['send_courtesy'])
        );
        $out['ok'] = (bool) $result['ok'];
        if ($out['ok']) {
            $out['level'] = $attention || !empty($result['not_sent']) || !empty($result['warnings']) ? WARNING : INFO;
        }
        $all($result['ok'] ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);

        $messages = !$result['ok']
            ? explode("\n", (string) $result['error'])
            : (!empty($result['not_sent'])
                ? [sprintf(__('%d expédition(s) enregistrée(s).', 'printgestion'), (int) $result['created']), $result['not_sent']]
                : [sprintf(__('Commande envoyée aux Achats : %d expédition(s) enregistrée(s).', 'printgestion'), (int) $result['created'])]);
        foreach (array_merge($messages, (array) $result['warnings']) as $message) {
            $message = trim(ltrim((string) $message, '- '));
            if ($message !== '') {
                $out['messages'][] = $message;
            }
        }

        if ($result['ok']) {
            self::rebuild(array_values($printer_ids));
        }

        // Fichier archivé de la commande : lien dans le message de fin, et téléchargement direct si la case est cochée.
        $orders_id = (int) ($result['order_id'] ?? 0);
        if ($result['ok'] && $orders_id > 0) {
            Session::addMessageAfterRedirect(
                "<i class='ti ti-file-spreadsheet me-1'></i><a href='" . htmlspecialchars(PluginPrintgestionPurchaseorder::getDownloadURL($orders_id), ENT_QUOTES, 'UTF-8') . "'>"
                    . htmlspecialchars(__('Télécharger le fichier Gesconso de cette commande', 'printgestion'), ENT_QUOTES, 'UTF-8') . '</a>',
                false,
                INFO
            );
            if (!empty($input['download_gesconso'])) {
                PluginPrintgestionPurchaseorder::queueDownload($orders_id);
            }
        }
        return $out;
    }

    // ── Commande du jour ──────────────────────────────────────────────────────

    /** Lignes d'une commande du jour, au plus : au-delà, les plus urgentes d'abord, la suite à la commande suivante. */
    const TODAY_MAX = 150;

    public static function getTodayURL(array $params = []): string {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/ordertoday.php' . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    /**
     * Cartouches prêtes à commander pour l'utilisateur : en alerte critique (et « à surveiller » sur demande), sans
     * envoi ni demande en cours, sans verrou, non mises en veille, niveau non douteux. Les plus urgentes d'abord
     * (jours restants, puis niveau), par imprimante.
     */
    public static function getReadyRows(bool $with_watch = false): array {
        global $DB;

        $rows  = [];
        $where = [
            'a.status'         => $with_watch
                ? [PluginPrintgestionAlert::STATUS_CRITICAL, PluginPrintgestionAlert::STATUS_WATCH]
                : [PluginPrintgestionAlert::STATUS_CRITICAL],
            'a.has_expedition' => 0,
            'a.is_snoozed'     => 0,
            'a.level_suspect'  => 0,
            'p.is_deleted'     => 0,
            ['OR' => [['a.lock_reason' => null], ['a.lock_reason' => 'bypassed']]],
        ];
        $where[] = getEntitiesRestrictCriteria('a', 'entities_id', '', false);
        foreach ($DB->request([
            'SELECT'     => ['a.id', 'a.printers_id', 'a.toner_property', 'a.level_percent', 'a.days_remaining', 'a.status',
                'a.cartridge_label', 'a.ref_error', 'p.name AS printer', 'e.completename AS client'],
            'FROM'       => self::getTable() . ' AS a',
            'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['a' => 'printers_id', 'p' => 'id']]],
            'LEFT JOIN'  => ['glpi_entities AS e' => ['ON' => ['a' => 'entities_id', 'e' => 'id']]],
            'WHERE'      => $where,
        ]) as $row) {
            $rows[] = $row;
        }
        usort($rows, static fn(array $a, array $b): int => [$a['days_remaining'] === null ? 1 : 0, (int) $a['days_remaining'], (int) $a['level_percent'], (string) $a['printer']]
            <=> [$b['days_remaining'] === null ? 1 : 0, (int) $b['days_remaining'], (int) $b['level_percent'], (string) $b['printer']]);
        // Toners d'une même imprimante côte à côte, à la place du plus urgent d'entre eux.
        $groups = [];
        foreach ($rows as $row) {
            $groups[(int) $row['printers_id']][] = $row;
        }
        return array_merge(...array_values($groups));
    }

    /** Bouton « Commande du jour » de l'écran des alertes, avec le nombre de cartouches prêtes ; vide sans le droit. */
    public static function renderTodayButton(): string {
        // Allumé par l'administrateur (Configuration → Print Gestion) et pas masqué par l'utilisateur (Mes préférences).
        if (!Session::haveRight('plugin_printgestion_validation', UPDATE) || !PluginPrintgestionUserpref::isShown('ordertoday')) {
            return '';
        }
        $ready = count(self::getReadyRows());
        return "<a href='" . htmlspecialchars(self::getTodayURL(), ENT_QUOTES, 'UTF-8') . "' class='btn btn-sm "
            . ($ready > 0 ? 'btn-primary' : 'btn-outline-secondary') . " flex-shrink-0 align-self-center me-2' title='"
            . htmlspecialchars(__('Toutes les cartouches en alerte critique prêtes à commander, en une seule commande', 'printgestion'), ENT_QUOTES, 'UTF-8') . "'>"
            . "<i class='ti ti-shopping-cart me-1'></i>" . htmlspecialchars(__('Commande du jour', 'printgestion'), ENT_QUOTES, 'UTF-8')
            . " <span class='badge " . ($ready > 0 ? 'bg-white text-primary' : 'bg-secondary-lt') . " ms-1'>" . $ready . '</span></a>';
    }

    /** Première étape : la liste des cartouches prêtes, toutes cochées, et « Tout commander ». */
    public static function showOrderToday(bool $with_watch): void {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $all    = self::getReadyRows($with_watch);
        $rows   = array_slice($all, 0, self::TODAY_MAX);
        $labels = self::getStatusLabels();
        // Autres toners des mêmes imprimantes : sous les lignes de la leur, décochés.
        $companions = [];
        foreach (self::getCompanions(array_map('intval', array_column($rows, 'id'))) as $key => $row) {
            $companions[(int) $row['printers_id']][$key] = $row;
        }

        echo "<div class='card mb-3'><div class='card-header d-flex justify-content-between align-items-center flex-wrap gap-2'>"
            . "<h3 class='card-title mb-0'><i class='ti ti-shopping-cart me-2'></i>" . $esc(__('Commande du jour', 'printgestion')) . '</h3>'
            . "<a class='btn btn-sm btn-outline-secondary' href='" . $esc(self::getTodayURL($with_watch ? [] : ['watch' => 1])) . "'>"
            . $esc($with_watch ? __('Critiques seulement', 'printgestion') : __('Ajouter les « À surveiller »', 'printgestion')) . '</a></div>';
        echo "<div class='card-body'>";
        if ($rows === []) {
            echo "<div class='alert alert-success mb-0'><i class='ti ti-circle-check me-1'></i>" . $esc($with_watch
                ? __('Aucune cartouche à commander : rien en alerte, ou tout est déjà commandé.', 'printgestion')
                : __('Aucune cartouche critique à commander aujourd\'hui : tout est déjà commandé, ou rien n\'est en alerte critique.', 'printgestion')) . '</div></div></div>';
            return;
        }
        echo "<p class='text-muted'>" . $esc(__('Les cartouches en alerte prêtes à partir : sans envoi ni demande en cours, alerte non coupée. Décochez celles qui ne doivent pas partir aujourd\'hui, puis « Tout commander » : l\'étape suivante montre les lieux de livraison, le contrôle du fichier Gesconso et les mails, rien n\'est envoyé avant.', 'printgestion'))
            . ($companions === [] ? '' : ' ' . $esc(__('Les lignes non cochées sont d\'autres toners des mêmes imprimantes : cochez-les pour ne faire qu\'un seul envoi.', 'printgestion'))) . '</p>';
        if (count($all) > count($rows)) {
            echo "<div class='alert alert-info py-2'>" . $esc(sprintf(
                __('%1$d cartouches prêtes : les %2$d plus urgentes sont listées, les suivantes après cette commande.', 'printgestion'),
                count($all),
                count($rows)
            )) . '</div>';
        }
        echo "<form method='get' action='" . $esc(self::getTodayURL()) . "' id='pg-today-form'><input type='hidden' name='prepare' value='1'>";
        echo "<div class='table-responsive'><table class='table table-sm table-hover align-middle'><thead><tr>"
            . "<th style='width:40px'><input type='checkbox' class='form-check-input' id='pg-today-all' checked title='" . $esc(__('Tout cocher / tout décocher', 'printgestion')) . "'></th>";
        foreach ([__('Client', 'printgestion'), __('Imprimante', 'printgestion'), __('Consommable', 'printgestion'), __('Niveau', 'printgestion'),
            __('Jours restants', 'printgestion'), __('État', 'printgestion'), __('Cartouche à commander', 'printgestion')] as $head) {
            echo '<th>' . $esc($head) . '</th>';
        }
        echo '</tr></thead><tbody>';
        $line = static function (array $row, string $name, string $value, string $badge) use ($esc): string {
            $id = 'pg-today-' . $esc(str_replace('|', '-', $value));
            return "<tr><td><input type='checkbox' class='form-check-input' name='{$name}' value='" . $esc($value) . "' id='{$id}' data-pg-printer='" . (int) $row['printers_id'] . "'" . ($name === 'ids[]' ? ' checked' : '') . '></td>'
                . "<td title='" . $esc($row['client'] ?? '') . "'>" . $esc(PluginPrintgestionTonercell::shortEntity((string) ($row['client'] ?? ''))) . "</td><td><label class='mb-0' for='{$id}'>" . $esc($row['printer']) . '</label></td>'
                . '<td>' . $esc(PluginPrintgestionManualreading::labelFor((string) $row['toner_property'])) . '</td>'
                . '<td>' . $esc(self::levelLabel((int) $row['level_percent'])) . '</td>'
                . '<td>' . ($row['days_remaining'] !== null ? (int) $row['days_remaining'] . ' j' : '—') . '</td>'
                . '<td>' . $badge . '</td>'
                . '<td>' . ((string) ($row['cartridge_label'] ?? '') !== ''
                    ? $esc($row['cartridge_label'])
                    : "<span class='text-danger'>" . $esc(__('référence à saisir à l\'étape suivante', 'printgestion')) . '</span>') . '</td></tr>';
        };
        $soon = "<span class='badge bg-secondary-lt'>" . $esc(__('Bientôt', 'printgestion')) . '</span>'
            . PluginPrintgestionUi::hint(__('Autre toner de cette imprimante, bientôt à commander : cochez-le pour ne faire qu\'un seul envoi.', 'printgestion'));
        $badge = static fn(string $status): string => "<span class='badge " . ($status === PluginPrintgestionAlert::STATUS_CRITICAL ? 'bg-danger-lt' : 'bg-warning-lt') . "'>" . $esc($labels[$status] ?? $status) . '</span>';
        foreach ($rows as $i => $row) {
            echo $line($row, 'ids[]', (string) (int) $row['id'], $badge((string) $row['status']));
            if ((int) ($rows[$i + 1]['printers_id'] ?? 0) !== (int) $row['printers_id']) {
                foreach ($companions[(int) $row['printers_id']] ?? [] as $key => $companion) {
                    echo $line($companion, 'also[]', $key, $companion['status'] === PluginPrintgestionAlert::STATUS_OK ? $soon : $badge((string) $companion['status']));
                }
            }
        }
        echo '</tbody></table></div>';
        echo "<button type='submit' class='btn btn-primary mt-3' id='pg-today-submit'><i class='ti ti-shopping-cart me-1'></i>"
            . $esc(__('Tout commander', 'printgestion')) . " <span class='badge bg-white text-primary ms-1' id='pg-today-count'>" . count($rows) . '</span></button>';
        echo '</form></div></div>';
        echo <<<HTML
<script>
(function () {
  var form = document.getElementById('pg-today-form');
  if (!form) { return; }
  var all = document.getElementById('pg-today-all');
  var count = document.getElementById('pg-today-count');
  var button = document.getElementById('pg-today-submit');
  function boxes() { return form.querySelectorAll('input[name="ids[]"]'); }
  function sync() {
    var n = form.querySelectorAll('input[name="ids[]"]:checked').length;
    button.disabled = n === 0;
    // Un autre toner ne part qu'avec une cartouche cochée de son imprimante.
    form.querySelectorAll('input[name="also[]"]').forEach(function (box) {
      box.disabled = !form.querySelector('input[name="ids[]"][data-pg-printer="' + box.getAttribute('data-pg-printer') + '"]:checked');
      if (box.disabled) { box.checked = false; }
      n += box.checked ? 1 : 0;
    });
    count.textContent = n;
  }
  all.addEventListener('change', function () {
    boxes().forEach(function (box) { box.checked = all.checked; });
    sync();
  });
  form.addEventListener('change', function (event) {
    if (event.target && (event.target.name === 'ids[]' || event.target.name === 'also[]')) { sync(); }
  });
  sync();
})();
</script>
HTML;
    }

    /** Autres toners cochés qui ne sont plus proposés : dit à l'utilisateur, jamais tu. */
    private static function companionsGoneMessage(int $count): string {
        return sprintf(
            _n('%d autre toner retiré de la commande : il n\'est plus à commander (pris en charge, alerte coupée ou changé).', '%d autres toners retirés de la commande : ils ne sont plus à commander (pris en charge, alerte coupée ou changés).', $count, 'printgestion'),
            $count
        );
    }

    /**
     * Seconde étape : la préparation de la commande (la même que « Commander »), puis l'envoi.
     *
     * @param string[] $also autres toners cochés à la première étape (clés de getCompanions())
     */
    public static function showOrderTodayConfirm(array $ids, array $also = []): void {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $kept = $also === [] ? [] : array_values(array_intersect($also, array_keys(self::getCompanions($ids))));
        if (count($kept) < count($also)) {
            echo "<div class='alert alert-warning'>" . $esc(self::companionsGoneMessage(count($also) - count($kept))) . '</div>';
        }
        $count = count($ids) + count($kept);
        echo "<form method='post' action='" . $esc(self::getTodayURL()) . "' class='card mb-3'>"
            . "<div class='card-header'><h3 class='card-title'><i class='ti ti-shopping-cart me-2'></i>" . $esc(sprintf(
                _n('Commande du jour : %d cartouche', 'Commande du jour : %d cartouches', $count, 'printgestion'),
                $count
            )) . "</h3></div><div class='card-body'>";
        foreach ($ids as $id) {
            echo "<input type='hidden' name='ids[]' value='" . (int) $id . "'>";
        }
        self::renderOrderForm($ids, 'send_order', $kept);
        echo " <a class='btn btn-outline-secondary ms-2' href='" . $esc(self::getTodayURL()) . "'>" . $esc(__('Revenir à la liste', 'printgestion')) . '</a>';
        echo '</div>';
        Html::closeForm();
    }

    // ── Moteur de recherche ───────────────────────────────────────────────────

    public static function getStatusLabels(): array {
        return [
            PluginPrintgestionAlert::STATUS_CRITICAL => __('Critique', 'printgestion'),
            PluginPrintgestionAlert::STATUS_WATCH    => __('À surveiller', 'printgestion'),
            PluginPrintgestionAlert::STATUS_OK       => __('Bon', 'printgestion'),
        ];
    }

    public static function getLockLabels(): array {
        return [
            PluginPrintgestionGuard::REASON_IN_PROGRESS => __('Envoi en cours', 'printgestion'),
            PluginPrintgestionGuard::REASON_DEMANDE     => __('Demande en cours', 'printgestion'),
            PluginPrintgestionGuard::REASON_GUARD       => __('Garde après pose', 'printgestion'),
            PluginPrintgestionGuard::REASON_TICKET      => __('Ticket récent', 'printgestion'),
            PluginPrintgestionGuard::REASON_SNOOZED     => __('Déjà traitée', 'printgestion'),
            'bypassed'                                  => __('Contournement (commandable)', 'printgestion'),
        ];
    }

    /**
     * Colonnes du tableau quand « Transférée » ou « Commentaire » a quelque chose à montrer à l'utilisateur : ses
     * colonnes à lui (forcetoview les remplace, GLPI ne lit plus ses préférences), puis celles-là. Vide sinon : GLPI lit
     * les préférences lui-même.
     */
    public static function getShownColumns(): array {
        $extra = [];
        if (countElementsInTable(self::getTable(), array_merge(
            ['NOT' => ['transfer_info' => null]],
            getEntitiesRestrictCriteria(self::getTable(), '', '', false)
        )) > 0) {
            $extra[] = 18;
        }
        if (PluginPrintgestionPrinternote::lastNotes(self::class) !== []) {
            $extra[] = 21;
        }
        if ($extra === []) {
            return [];
        }
        $columns = DisplayPreference::getForTypeUser(self::class, (int) Session::getLoginUserID(), Session::getCurrentInterface());
        return array_values(array_unique(array_merge(array_map('intval', $columns), $extra)));
    }

    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $value = (string) ($values[$field] ?? '');
        $esc   = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        switch ($field) {
            case 'toner_property':
                return $esc(PluginPrintgestionManualreading::labelFor($value));

            case 'status':
                // Alerte coupée (« Ne plus alerter ») : « Verrouillé » ou « En attente de remplacement », pas « Bon ».
                $snooze = self::getSnooze((int) ($options['raw_data']['id'] ?? 0));
                if ($value === PluginPrintgestionAlert::STATUS_OK && !empty($snooze['is_snoozed'])) {
                    return self::renderSnooze($snooze)
                        . PluginPrintgestionContextmenu::rowMarker(self::class, (int) ($options['raw_data']['id'] ?? 0));
                }
                $classes = ['critical' => 'bg-red-lt', 'watch' => 'bg-orange-lt', 'ok' => 'bg-green-lt'];
                // Marqueur du menu clic droit : l'identité de la ligne quand la case native manque (lecture seule).
                return "<span class='badge " . ($classes[$value] ?? 'bg-secondary-lt') . "'>"
                    . $esc(self::getStatusLabels()[$value] ?? $value) . '</span>'
                    . ($value !== PluginPrintgestionAlert::STATUS_OK ? self::renderNeverReplaced($snooze) : '')
                    . PluginPrintgestionContextmenu::rowMarker(self::class, (int) ($options['raw_data']['id'] ?? 0));

            case 'lock_reason':
                if ($value === '') {
                    return "<span class='text-muted'>—</span>";
                }
                // Une couleur par motif : on distingue d'un coup d'œil un colis parti d'une demande en attente.
                $classes = [
                    PluginPrintgestionGuard::REASON_IN_PROGRESS => 'bg-azure text-azure-fg',
                    PluginPrintgestionGuard::REASON_DEMANDE     => 'bg-purple text-purple-fg',
                    PluginPrintgestionGuard::REASON_GUARD       => 'bg-teal text-teal-fg',
                    PluginPrintgestionGuard::REASON_TICKET      => 'bg-indigo text-indigo-fg',
                    'bypassed'                                  => 'bg-yellow-lt',
                ];
                $class = $classes[$value] ?? 'bg-secondary-lt';
                // Quel envoi, quelle demande, jusqu'à quand : en bulle.
                return "<span class='text-nowrap'><span class='badge {$class}'>" . $esc(self::getLockLabels()[$value] ?? $value) . '</span>'
                    . PluginPrintgestionUi::hint((string) ($values['lock_message'] ?? '')) . '</span>';

            case 'printer_levels':
                return PluginPrintgestionTonercell::gauges($value, (string) ($values['toner_property'] ?? ''));

            case 'expedition_statut':
                return $value === ''
                    ? "<span class='text-muted'>—</span>"
                    : PluginPrintgestionExpedition::getSpecificValueToDisplay('statut', ['statut' => $value]);

            case 'is_estimate':
                // Oui / Non, et d'où vient l'estimation en bulle (mesurée, modèle, défaut…) ; relevés arrêtés signalés.
                // Base et âge lus avec la ligne (additionalfields), sans requête de plus.
                $source = (string) ($values['estimate_source'] ?? '');
                $age    = isset($values['readings_age']) && $values['readings_age'] !== '' ? (int) $values['readings_age'] : null;
                $out = $esc((int) $value === 1 ? __('Oui') : __('Non'));
                if ($source !== '' || $age !== null) {
                    $out .= PluginPrintgestionUi::hint(self::describeEstimate($source, $age));
                }
                if ($age !== null) {
                    $out .= " <i class='ti ti-clock-pause text-warning' title='" . $esc(sprintf(_n('relevés arrêtés depuis %d j', 'relevés arrêtés depuis %d j', $age, 'printgestion'), $age)) . "'></i>";
                }
                return $out;

            case 'transfer_info':
                // Le message écrit au transfert en bulle ; à l'export, la trace seule.
                return $esc($value) . ($value !== '' && (int) Search::$output_type === Search::HTML_OUTPUT
                    ? PluginPrintgestionUi::hint(self::getTransferMessage((int) ($values['printers_id'] ?? 0), (string) ($values['toner_property'] ?? '')))
                    : '');

            case 'printers_id':
                return PluginPrintgestionPrinternote::renderCell(self::class, (int) $value);
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $options['display'] = false;
        $options['value']   = $values[$field] ?? '';
        switch ($field) {
            case 'status':
                return Dropdown::showFromArray($name, self::getStatusLabels(), $options);
            case 'lock_reason':
                return Dropdown::showFromArray($name, self::getLockLabels(), $options);
            case 'toner_property':
                return Dropdown::showFromArray($name, self::getTonerChoices(), $options);
            case 'is_estimate':
                return Dropdown::showYesNo($name, $options['value'], -1, ['display' => false]);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** Emplacements proposés au filtre « Toner », avec leur nom lisible : toners, tambours, kits. */
    public static function getTonerChoices(): array {
        $choices = [];
        foreach (['toner', 'drum', 'cartridge'] as $kind) {
            foreach (['black', 'cyan', 'magenta', 'yellow'] as $color) {
                $choices[$kind . $color] = PluginPrintgestionManualreading::labelFor($kind . $color);
            }
        }
        foreach (['developer', 'wastetoner', 'fuserkit', 'transferkit', 'maintenancekit'] as $property) {
            $choices[$property] = PluginPrintgestionManualreading::labelFor($property);
        }
        return $choices;
    }

    public function rawSearchOptions() {
        global $DB;

        $table = self::getTable();
        $tab   = [];

        $tab[] = ['id' => 'common', 'name' => self::getTypeName(2)];

        $tab[] = ['id' => '1', 'table' => 'glpi_printers', 'field' => 'name',
                  'name' => _n('Imprimante', 'Imprimantes', 1, 'printgestion'), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '80', 'table' => 'glpi_entities', 'field' => 'completename',
                  'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false];
        // Nom lisible (« Toner noir ») à l'affichage et au filtre ; le nom technique reste en base.
        $tab[] = ['id' => '2', 'table' => $table, 'field' => 'toner_property',
                  'name' => __('Toner', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '3', 'table' => $table, 'field' => 'cartridge_label',
                  'name' => __('Cartouche', 'printgestion'), 'datatype' => 'string', 'additionalfields' => ['ref_error'], 'massiveaction' => false];
        // Toner sans pourcentage : son état à la place du nombre (marques négatives, jamais un %). À l'écran, une barre
        // (PluginPrintgestionTonercell) : le type reste un nombre, pour le tri et les filtres « < » et « > ».
        $tab[] = ['id' => '4', 'table' => $table, 'field' => 'level_percent',
                  'name' => __('Niveau', 'printgestion'), 'datatype' => 'number', 'unit' => '%', 'massiveaction' => false,
                  'additionalfields' => ['toner_color', 'toner_property', 'printers_id', 'level_suspect'],
                  'toadd' => [self::LEVEL_LOW_STATE => __('Presque vide (sans %)', 'printgestion'), self::LEVEL_EMPTY_STATE => __('Vide (sans %)', 'printgestion')]];
        $tab[] = ['id' => '5', 'table' => $table, 'field' => 'days_remaining',
                  'name' => __('Jours restants', 'printgestion'), 'datatype' => 'number', 'massiveaction' => false,
                  'additionalfields' => array_merge(['level_percent'], $DB->fieldExists($table, 'readings_age') ? ['readings_age'] : [])];
        $tab[] = ['id' => '6', 'table' => $table, 'field' => 'status',
                  'name' => __('Statut', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '7', 'table' => $table, 'field' => 'toner_color',
                  'name' => __('Couleur', 'printgestion'), 'datatype' => 'string', 'massiveaction' => false];
        $tab[] = ['id' => '8', 'table' => $table, 'field' => 'has_expedition',
                  'name' => __('Expédition en cours', 'printgestion'), 'datatype' => 'bool', 'massiveaction' => false];
        $tab[] = ['id' => '9', 'table' => $table, 'field' => 'is_snoozed',
                  'name' => __('Verrouillé (ne plus alerter)', 'printgestion'), 'datatype' => 'bool', 'massiveaction' => false];
        $tab[] = ['id' => '10', 'table' => $table, 'field' => 'date_compute',
                  'name' => __('Calculé le', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '11', 'table' => $table, 'field' => 'lock_reason',
                  'name' => __('Pris en charge', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals', 'contains'],
                  'additionalfields' => ['lock_message'], 'massiveaction' => false];
        $tab[] = ['id' => '12', 'table' => $table, 'field' => 'lock_message',
                  'name' => __('Pris en charge : détail', 'printgestion'), 'datatype' => 'text', 'massiveaction' => false];
        $tab[] = ['id' => '13', 'table' => $table, 'field' => 'ref_error',
                  'name' => __('Référence non résolue', 'printgestion'), 'datatype' => 'text', 'massiveaction' => false];
        $tab[] = ['id' => '15', 'table' => $table, 'field' => 'level_suspect',
                  'name' => __('Niveau figé suspect', 'printgestion'), 'datatype' => 'bool', 'massiveaction' => false];
        $tab[] = ['id' => '16', 'table' => $table, 'field' => 'expedition_statut',
                  'name' => __('Envoi en cours', 'printgestion'), 'datatype' => 'specific', 'nosearch' => true, 'massiveaction' => false];
        // Oui / Non, et la base de l'estimation en bulle (Alertview::describeEstimate()), lue avec la ligne.
        $estimate = ['id' => '17', 'table' => $table, 'field' => 'is_estimate',
                     'name' => __('Estimation approximative', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        if ($DB->fieldExists($table, 'estimate_source')) {
            $estimate['additionalfields'] = ['estimate_source', 'readings_age'];
        }
        $tab[] = $estimate;
        // Dernier transfert par mail (planification, technicien), 30 jours ; colonne montrée seulement s'il y en a.
        $tab[] = ['id' => '18', 'table' => $table, 'field' => 'transfer_info',
                  'name' => __('Transférée', 'printgestion'), 'datatype' => 'specific',
                  'additionalfields' => ['printers_id', 'toner_property'], 'massiveaction' => false];
        // Dernier changement de cartouche vu (hausse de niveau, pose constatée ou confirmée) ; le détail dans l'historique.
        if ($DB->fieldExists($table, 'last_install')) {
            $tab[] = ['id' => '20', 'table' => $table, 'field' => 'last_install',
                      'name' => __('Changé le', 'printgestion'), 'datatype' => 'date', 'massiveaction' => false];
        }
        // Dernier commentaire de l'imprimante (Notes natives de GLPI) : lu à part, en une requête pour tout le tableau, et
        // montrée seulement s'il y en a (getShownColumns()).
        if (PluginPrintgestionPrinternote::canRead()) {
            $tab[] = ['id' => '21', 'table' => $table, 'field' => 'printers_id',
                      'name' => __('Commentaire', 'printgestion'), 'datatype' => 'specific', 'nosearch' => true, 'nosort' => true, 'massiveaction' => false];
        }
        // Une mini-jauge par toner de l'imprimante, écrites par le calcul (buildRecords()).
        if ($DB->fieldExists($table, 'printer_levels')) {
            $tab[] = ['id' => '19', 'table' => $table, 'field' => 'printer_levels', 'additionalfields' => ['toner_property'],
                      'name' => __('Tous les toners', 'printgestion'), 'datatype' => 'specific', 'nosearch' => true, 'nosort' => true, 'massiveaction' => false];
        }

        return $tab;
    }
}
