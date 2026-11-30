<?php
/**
 * PluginPrintgestionPrioritymute — alertes prioritaires masquées (onglet « Alertes ») : « Ne plus alerter pendant… »
 * ou « définitivement », pour UNE alerte (type + expédition), depuis le clic droit de sa carte.
 *
 * Une alerte masquée n'est pas résolue : l'expédition garde son statut, l'alerte est seulement cachée (et sortie de
 * la pastille) jusqu'à la date choisie, ou jusqu'à « Réactiver » pour un masquage définitif. Elle reste listée en bas
 * de l'onglet, sous « Alertes masquées », d'où elle se réactive. Une alerte qui disparaît d'elle-même (livraison
 * constatée, pose, annulation) n'a plus rien à masquer : sa ligne ne sert plus, sans gêner.
 *
 * La table est créée au premier usage si elle manque (Schema::createIfMissing()) : une base passée en beta2 avant son
 * ajout n'a pas besoin d'un nouveau « Mettre à jour ».
 *
 * Un masquage ne cache jamais un autre problème que le sien (tâche horaire, cleanup()) : retiré quand son sujet n'a
 * plus de problème ouvert, ou quand un problème plus récent que lui est apparu (réglage mute_auto_clear). Une commande
 * sans nouvelles, une livraison en retard ou une pose avant l'envoi ne se masquent pas définitivement, et leur
 * masquage tombe quand le toner devient critique (réglage mute_guard) : une commande morte ne disparaît plus pour
 * toujours pendant que la cartouche reste verrouillée.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrioritymute {

    const TABLE = 'glpi_plugin_printgestion_priority_mutes';

    /** Types d'alertes prioritaires qu'on peut masquer (Alert::listPriorityAlerts()). */
    const KINDS = ['wrong_printer', 'late_shipment', 'late_delivery', 'stale_order', 'printer_error', 'probe_update', 'early_install'];

    /**
     * Cartes d'une commande qui verrouille la cartouche sans la livrer : jamais masquées définitivement, et démasquées
     * quand le toner devient critique (réglage mute_guard).
     */
    const NO_FOREVER_KINDS = ['stale_order', 'late_delivery', 'early_install'];

    /** 1.0.3 : natures dont l'identifiant n'est pas une expédition — table et objet qui portent l'entité. */
    const OBJECT_TABLES = ['printer_error' => 'glpi_printers', 'probe_update' => 'glpi_agents'];

    /** Durée maximale d'un masquage daté ; au-delà, « définitivement ». */
    const MAX_DAYS = 3650;

    /** Masquages en cours, chargés une fois par requête : "type|expédition" => ligne. */
    private static ?array $active = null;

    private static function ensureTable(): void {
        PluginPrintgestionSchema::createIfMissing(self::TABLE);
    }

    private static function now(): string {
        return $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
    }

    /** Masquages en cours (définitifs, ou datés et pas encore échus). */
    public static function getActive(): array {
        global $DB;

        if (self::$active !== null) {
            return self::$active;
        }
        self::ensureTable();
        self::$active = [];
        foreach ($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['OR' => [['mute_until' => null], ['mute_until' => ['>', self::now()]]]],
        ]) as $row) {
            self::$active[(string) $row['kind'] . '|' . (int) $row['expeditions_id']] = $row;
        }
        return self::$active;
    }

    /** Clé d'une alerte de listPriorityAlerts() : son type et son expédition. */
    public static function keyOf(array $alert): string {
        return (string) $alert['kind'] . '|' . (int) ($alert['expedition_id'] ?? $alert['expeditions_id'] ?? 0);
    }

    /**
     * Sépare les alertes affichées des alertes masquées.
     *
     * @return array{0: array, 1: array} [visibles, masquées (chacune avec 'mute' => ligne du masquage)]
     */
    public static function split(array $alerts): array {
        $active  = self::getActive();
        $visible = [];
        $muted   = [];
        foreach ($alerts as $alert) {
            $key = self::keyOf($alert);
            if (isset($active[$key])) {
                $muted[] = $alert + ['mute' => $active[$key]];
            } else {
                $visible[] = $alert;
            }
        }
        return [$visible, $muted];
    }

    /** « Définitivement » permis pour ce type d'alerte ? (Le menu des cartes ne le propose que s'il l'est.) */
    public static function allowsForever(string $kind): bool {
        return !in_array($kind, self::NO_FOREVER_KINDS, true) || PluginPrintgestionConfig::getTonerSetting('mute_guard') !== 1;
    }

    /**
     * Masque une alerte : $days jours (1 à MAX_DAYS), ou définitivement ($days = 0). Remplace un masquage existant.
     */
    public static function mute(string $kind, int $expeditions_id, int $days): bool {
        global $DB;

        if (!in_array($kind, self::KINDS, true) || $expeditions_id <= 0 || $days < 0 || $days > self::MAX_DAYS) {
            return false;
        }
        if ($days === 0 && !self::allowsForever($kind)) {
            return false;
        }
        self::ensureTable();
        // L'entité du masquage : celle de l'expédition, ou de l'imprimante, ou de l'agent (1.0.3).
        $table      = self::OBJECT_TABLES[$kind] ?? PluginPrintgestionExpedition::getTable();
        $expedition = $DB->request([
            'FROM'   => $table,
            'WHERE'  => ['id' => $expeditions_id],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($expedition)) {
            return false;
        }
        $fields = [
            'mute_until'    => $days > 0 ? date('Y-m-d H:i:s', strtotime(self::now()) + $days * DAY_TIMESTAMP) : null,
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => self::now(),
            'entities_id'   => (int) $expedition['entities_id'],
            'is_recursive'  => (int) $expedition['is_recursive'],
        ];
        // État du toner au masquage : le masquage tombe s'il devient critique ensuite (pas s'il l'était déjà).
        if (!isset(self::OBJECT_TABLES[$kind]) && $DB->fieldExists(self::TABLE, 'toner_status')) {
            $view = $DB->request([
                'SELECT' => ['status'],
                'FROM'   => PluginPrintgestionAlertview::getTable(),
                'WHERE'  => ['printers_id' => (int) ($expedition['printers_id'] ?? 0), 'toner_property' => (string) ($expedition['toner_property'] ?? '')],
                'LIMIT'  => 1,
            ])->current();
            $fields['toner_status'] = is_array($view) ? (string) $view['status'] : null;
        }
        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['kind' => $kind, 'expeditions_id' => $expeditions_id],
            'LIMIT'  => 1,
        ])->current();
        $ok = is_array($existing)
            ? $DB->update(self::TABLE, $fields, ['id' => (int) $existing['id']])
            : $DB->insert(self::TABLE, $fields + ['kind' => $kind, 'expeditions_id' => $expeditions_id]);
        self::$active = null;
        return (bool) $ok;
    }

    /** Réactive une alerte masquée. */
    public static function unmute(string $kind, int $expeditions_id): bool {
        global $DB;

        if (!in_array($kind, self::KINDS, true) || $expeditions_id <= 0) {
            return false;
        }
        self::ensureTable();
        $ok = $DB->delete(self::TABLE, ['kind' => $kind, 'expeditions_id' => $expeditions_id]);
        self::$active = null;
        return (bool) $ok;
    }

    /**
     * Masquages devenus sans objet (tâche horaire), en une requête par nature :
     *   - réglage mute_auto_clear : le sujet n'a plus de problème ouvert, ou un problème plus récent que le masquage est
     *     apparu (une nouvelle panne sur la même imprimante, un nouveau départ du même envoi) ; masquages échus ;
     *   - réglage mute_guard : masquage d'une commande qui verrouille la cartouche (NO_FOREVER_KINDS) quand son toner
     *     est devenu critique depuis, et masquage définitif de ces cartes posé avant la règle.
     * Les natures de la collecte (erreurs d'imprimante, sondes) ne sont jugées que module Déploiement allumé : sans lui,
     * leurs problèmes ne sont pas lus, rien n'est retiré.
     *
     * @return int masquages retirés
     */
    public static function cleanup(?string $now = null): int {
        global $DB;

        $now   ??= self::now();
        $auto  = PluginPrintgestionConfig::getTonerSetting('mute_auto_clear') === 1;
        $guard = PluginPrintgestionConfig::getTonerSetting('mute_guard') === 1;
        if (!$auto && !$guard) {
            return 0;
        }
        self::ensureTable();
        $mutes = iterator_to_array($DB->request(['FROM' => self::TABLE]), false);
        if (empty($mutes)) {
            return 0;
        }
        $ids_of = static fn(array $kinds): array => array_values(array_unique(array_map(
            static fn(array $m): int => (int) $m['expeditions_id'],
            array_filter($mutes, static fn(array $m): bool => in_array((string) $m['kind'], $kinds, true))
        )));

        $problems = [];
        $critical = [];
        $skip     = [];
        $expedition_kinds = ['wrong_printer', 'late_shipment', 'late_delivery', 'stale_order', 'early_install'];
        $exp_ids  = $ids_of($expedition_kinds);
        if (!empty($exp_ids)) {
            [$problems, $critical] = self::expeditionProblems($exp_ids, $now);
        }
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            $problems += self::printerProblems($ids_of(['printer_error']));
            $problems += self::probeProblems($ids_of(['probe_update']));
        } else {
            $skip = ['printer_error', 'probe_update'];
        }

        $obsolete = self::selectObsolete($mutes, $problems, $critical, $now, $auto, $guard, $skip);
        if (!empty($obsolete)) {
            $DB->delete(self::TABLE, ['id' => $obsolete]);
        }
        self::$active = null;
        return count($obsolete);
    }

    /**
     * Masquages à retirer, sans base : la règle de cleanup().
     *
     * @param array  $mutes    lignes de la table
     * @param array  $problems « nature|identifiant » => date de début du problème ouvert ('' si inconnue)
     * @param array  $critical expédition => vrai, pour celles dont le toner est critique maintenant
     * @param array  $skip     natures non jugées (problèmes non lus)
     * @return int[] identifiants des masquages à retirer
     */
    public static function selectObsolete(array $mutes, array $problems, array $critical, string $now, bool $auto, bool $guard, array $skip = []): array {
        $out = [];
        foreach ($mutes as $mute) {
            $kind    = (string) $mute['kind'];
            $id      = (int) $mute['expeditions_id'];
            $created = (string) ($mute['date_creation'] ?? '');
            $locking = in_array($kind, self::NO_FOREVER_KINDS, true);
            if ($guard && $locking && ($mute['mute_until'] === null
                || (isset($critical[$id]) && (string) ($mute['toner_status'] ?? '') !== PluginPrintgestionAlert::STATUS_CRITICAL))) {
                $out[] = (int) $mute['id'];
                continue;
            }
            if (!$auto) {
                continue;
            }
            if ($mute['mute_until'] !== null && (string) $mute['mute_until'] <= $now) {
                $out[] = (int) $mute['id'];
                continue;
            }
            if (in_array($kind, $skip, true)) {
                continue;
            }
            $key = $kind . '|' . $id;
            if (!array_key_exists($key, $problems)) {
                $out[] = (int) $mute['id']; // plus rien d'ouvert : le prochain problème doit se voir
                continue;
            }
            $start = (string) $problems[$key];
            if ($start !== '' && $created !== '' && $start > $created) {
                $out[] = (int) $mute['id']; // un problème plus récent que le masquage : ce n'est plus le même
            }
        }
        return $out;
    }

    /**
     * Problèmes ouverts des expéditions masquées, comme Alert::listPriorityAlerts() les calcule : « nature|id » =>
     * début, et les expéditions dont le toner est critique maintenant.
     *
     * @return array{0: array, 1: array}
     */
    private static function expeditionProblems(array $ids, string $now): array {
        global $DB;

        $problems = [];
        $critical = [];
        $config   = PluginPrintgestionConfig::getInstance();
        $reminder = max(1, (int) ($config->fields['reminder_days'] ?? 7));
        $late_cut = date('Y-m-d H:i:s', strtotime($now) - $reminder * DAY_TIMESTAMP);
        $rows     = iterator_to_array($DB->request([
            'SELECT' => ['id', 'statut', 'date_shipped', 'date_alert', 'transport_carrier', 'group_id', 'printers_id', 'toner_property'],
            'FROM'   => PluginPrintgestionExpedition::getTable(),
            'WHERE'  => ['id' => $ids],
        ]), false);

        // Commandes pas encore transmises aux Achats : leur carte est ailleurs (« non transmises »), pas « sans nouvelles ».
        $groups   = array_values(array_filter(array_unique(array_map(static fn(array $r): string => (string) ($r['group_id'] ?? ''), $rows))));
        $not_sent = [];
        if (!empty($groups)) {
            foreach ($DB->request([
                'SELECT' => ['group_id'],
                'FROM'   => PluginPrintgestionPurchaseorder::getTable(),
                'WHERE'  => ['group_id' => $groups, 'NOT' => ['status' => PluginPrintgestionPurchaseorder::STATUS_SENT]],
            ]) as $order) {
                $not_sent[(string) $order['group_id']] = true;
            }
        }
        foreach ($rows as $e) {
            $id      = (int) $e['id'];
            $statut  = (string) $e['statut'];
            $shipped = (string) ($e['date_shipped'] ?? '');
            if (in_array($statut, PluginPrintgestionExpedition::DEPARTED_STATUSES, true) && $shipped !== ''
                && $shipped <= $late_cut && PluginPrintgestionConfig::isInstallReminderEnabled()) {
                $problems['late_shipment|' . $id] = $shipped;
            }
            if (in_array($statut, PluginPrintgestionDelivery::FROM_STATUSES, true) && $shipped !== ''
                && PluginPrintgestionDelivery::businessDaysSince($shipped, $now) >= PluginPrintgestionDelivery::delayThreshold((string) ($e['transport_carrier'] ?? ''))) {
                $problems['late_delivery|' . $id] = $shipped;
            }
            if ($statut === PluginPrintgestionExpedition::STATUS_PENDING && (string) $e['date_alert'] <= $late_cut
                && !isset($not_sent[(string) ($e['group_id'] ?? '')])) {
                $problems['stale_order|' . $id] = (string) $e['date_alert'];
            }
        }
        // « Mauvaise imprimante » et « posée avant l'envoi » : une alerte encore ouverte (la plus récente fait foi).
        foreach ($DB->request([
            'SELECT'  => ['expeditions_id', 'alert_type', new \Glpi\DBAL\QueryExpression('MAX(`date_alert`) AS `last_date`')],
            'FROM'    => 'glpi_plugin_printgestion_alerts',
            'WHERE'   => ['expeditions_id' => $ids, 'alert_type' => ['wrong_printer', PluginPrintgestionAlert::ALERT_EARLY_INSTALL], 'is_resolved' => 0],
            'GROUPBY' => ['expeditions_id', 'alert_type'],
        ]) as $alert) {
            $problems[(string) $alert['alert_type'] . '|' . (int) $alert['expeditions_id']] = (string) ($alert['last_date'] ?? '');
        }
        // Toners critiques maintenant (écran des alertes, recalculé juste avant par la tâche horaire).
        $slots = [];
        foreach ($rows as $e) {
            $slots[(int) $e['printers_id'] . '|' . (string) $e['toner_property']][] = (int) $e['id'];
        }
        if (!empty($slots)) {
            foreach ($DB->request([
                'SELECT' => ['printers_id', 'toner_property'],
                'FROM'   => PluginPrintgestionAlertview::getTable(),
                'WHERE'  => [
                    'printers_id' => array_values(array_unique(array_map(static fn(array $e): int => (int) $e['printers_id'], $rows))),
                    'status'      => PluginPrintgestionAlert::STATUS_CRITICAL,
                ],
            ]) as $view) {
                foreach ($slots[(int) $view['printers_id'] . '|' . (string) $view['toner_property']] ?? [] as $id) {
                    $critical[$id] = true;
                }
            }
        }
        return [$problems, $critical];
    }

    /**
     * Imprimantes masquées qui ont encore une erreur en alerte (Printerstatus::listAlerts() : ouverte, signalée,
     * imprimante présente et qui répond) : « printer_error|id » => date de la plus récente mise en alerte.
     */
    private static function printerProblems(array $printer_ids): array {
        global $DB;

        $events = 'glpi_plugin_printgestion_printerevents';
        $states = 'glpi_plugin_printgestion_printerstates';
        if (empty($printer_ids) || !$DB->tableExists($events) || !$DB->tableExists($states)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['e.printers_id', new \Glpi\DBAL\QueryExpression('MAX(`e`.`date_alert`) AS `last_date`')],
            'FROM'       => $events . ' AS e',
            'INNER JOIN' => [
                'glpi_printers AS p' => ['ON' => ['e' => 'printers_id', 'p' => 'id']],
                $states . ' AS s'    => ['ON' => ['s' => 'printers_id', 'p' => 'id']],
            ],
            'WHERE'      => [
                'e.printers_id' => $printer_ids,
                'e.date_end'    => null,
                'NOT'           => ['e.date_alert' => null],
                'p.is_deleted'  => 0,
                's.answered'    => 1,
            ] + PluginPrintgestionPrinterstatus::notSolved('e.'),
            'GROUPBY'    => ['e.printers_id'],
        ]) as $row) {
            $out['printer_error|' . (int) $row['printers_id']] = (string) ($row['last_date'] ?? '');
        }
        return $out;
    }

    /** Sondes masquées encore en difficulté (Probekey::getProblems()) : « probe_update|agent » => ''. */
    private static function probeProblems(array $agent_ids): array {
        if (empty($agent_ids)) {
            return [];
        }
        $out = [];
        foreach (PluginPrintgestionProbekey::getProblems() as $row) {
            if (in_array((int) $row['agents_id'], $agent_ids, true)) {
                $out['probe_update|' . (int) $row['agents_id']] = '';
            }
        }
        return $out;
    }

    /** « jusqu'au 15/11/2026 » ou « définitivement », et par qui. */
    public static function describe(array $mute): string {
        $until = $mute['mute_until'] === null
            ? __('définitivement', 'printgestion')
            : sprintf(__('jusqu\'au %s', 'printgestion'), Html::convDateTime((string) $mute['mute_until']));
        return (int) $mute['users_id'] > 0 ? sprintf(__('%1$s, par %2$s', 'printgestion'), $until, getUserName((int) $mute['users_id'])) : $until;
    }
}
