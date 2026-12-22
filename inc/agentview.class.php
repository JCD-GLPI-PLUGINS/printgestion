<?php
/**
 * Ce que le plugin sait de chaque agent GLPI en tant que sonde, matérialisé pour le moteur de recherche natif.
 *
 * Sonde ou non (PluginPrintgestionProbe::getProbeAgentIds() : script de sonde, imprimante collectée, raccordement),
 * sans contact, conformité de version, imprimantes collectées, mise à jour automatique déclarée par l'installation,
 * dernier inventaire réseau réussi : autant de choses que la fiche native de l'Agent ne connaît pas, calculées ici une
 * ligne par agent, toutes entités confondues (lecture toujours sous la restriction d'entité native). Les colonnes
 * s'ajoutent à la liste native des Agents (hook getAddSearchOptionsNew) comme à celle du module (PluginPrintgestionSonde).
 *
 * Recalculée avec la vue des imprimantes (PluginPrintgestionCollectview::rebuild()), dont elle tire les dates : les
 * deux vues sont remplacées ensemble, dans une seule transaction.
 */
class PluginPrintgestionAgentview extends CommonDBTM {

    /** Options de recherche ajoutées aux agents : plage réservée au plugin, jamais réutilisée ailleurs. */
    const OPTION_PROBE      = 74001;
    const OPTION_SILENT     = 74002;
    const OPTION_COMPLIANCE = 74003;
    const OPTION_PRINTERS   = 74004;
    const OPTION_UPDATE     = 74005;
    const OPTION_INVENTORY  = 74006;
    /** 1.0.3 : dernière vérification de version par le script de sonde, et son issue. */
    const OPTION_CHECK      = 74007;
    /** 1.0.3 : erreur rencontrée sur la sonde (PluginPrintgestionProbeevent), en une ligne. */
    const OPTION_ERRORS     = 74008;
    /** 1.0.5 : script de sonde du PC comparé à celui du serveur (PluginPrintgestionProbekey::scriptState()). */
    const OPTION_SCRIPT     = 74009;

    static string $rightname = 'plugin_printgestion_deploiement';

    private static bool $table_checked = false;

    public static function getTable($classname = null) {
        return 'glpi_plugin_printgestion_agentviews';
    }

    static function getTypeName($nb = 0) {
        return __('Sonde Print Gestion', 'printgestion');
    }

    // ── Calcul ─────────────────────────────────────────────────────────────

    public static function ensureTable(): void {
        if (self::$table_checked) {
            return;
        }
        self::$table_checked = true;
        PluginPrintgestionSchema::createIfMissing(self::getTable());
        // 1.0.3 : colonnes « Erreurs de la sonde », posées sur une vue créée avant elles.
        PluginPrintgestionProbeevent::ensureSchema();
    }

    /** Nombre d'agents rangés par le dernier remplacement de la vue (replaceRows()). */
    private static int $last_count = 0;

    /**
     * Recalcule la vue des sondes. Elle tire ses dates de celle des imprimantes : les deux sont recalculées et
     * remplacées ensemble (PluginPrintgestionCollectview::rebuild(), verrou et transaction).
     *
     * @param ?array $analysis résultat de Collect::analyze(false), ou null pour le calculer
     * @return int agents rangés ; 0 si un autre calcul des vues était déjà en cours (rien n'a été écrit)
     */
    public static function rebuild(?array $analysis = null): int {
        self::$last_count = 0;
        PluginPrintgestionCollectview::rebuild($analysis);
        return self::$last_count;
    }

    /**
     * Lignes de la vue, une par agent de GLPI, sonde ou non — rien n'est écrit ici. Tout ce qui peut toucher au
     * schéma (ensureTable(), colonnes 1.0.3) est fait avant : l'écriture suit dans une transaction, où une
     * modification de schéma validerait tout d'un coup.
     *
     * @param array $analysis résultat de Collect::analyze(false)
     * @return array ['records' => lignes sans date_compute, 'versions' => pour trackVersions()]
     */
    public static function prepare(array $analysis): array {
        global $DB;

        self::ensureTable();
        $coverage = PluginPrintgestionAgentsetting::getCoverage();
        $probes   = PluginPrintgestionAgentalert::getProbes(false, $coverage);
        $settings = PluginPrintgestionAgentsetting::getSettingsFor(array_keys($probes));
        $latest   = PluginPrintgestionAgentsetting::getLatestVersion();
        $reports  = PluginPrintgestionAgentreport::index();
        $cutoff   = date('Y-m-d H:i:s', time() - PluginPrintgestionCollect::getSilentDays() * DAY_TIMESTAMP);

        // Nom du PC de chaque agent : seulement dans les entités où un installeur a laissé un compte rendu (ailleurs,
        // rien à rapprocher), et en une requête pour les ordinateurs. La boucle porte sur TOUS les agents de GLPI,
        // postes inventoriés compris, et chargeait la fiche de chacun (deux requêtes par agent).
        $report_entities = [];
        foreach ($reports as $entry) {
            $report_entities[(int) ($entry['entities_id'] ?? 0)] = true;
        }
        $computer_names = [];
        if ($report_entities !== []) {
            $computer_ids = [];
            foreach ($DB->request([
                'SELECT' => ['items_id'],
                'FROM'   => Agent::getTable(),
                'WHERE'  => ['itemtype' => Computer::class, 'entities_id' => array_keys($report_entities)],
            ]) as $row) {
                $computer_ids[] = (int) $row['items_id'];
            }
            foreach (array_chunk(array_values(array_unique(array_filter($computer_ids))), 1000) as $chunk) {
                foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Computer::getTable(), 'WHERE' => ['id' => $chunk]]) as $row) {
                    $computer_names[(int) $row['id']] = (string) ($row['name'] ?? '');
                }
            }
        }

        // Dernier inventaire réseau réussi par sonde : la plus récente des dates d'inventaire de ses imprimantes.
        $last_inventory = [];
        foreach ($analysis['printers'] as $printer) {
            $agents_id = (int) ($printer['agents_id'] ?? 0);
            $date      = $printer['last_inventory'] ?? null;
            if ($agents_id > 0 && $date !== null && (!isset($last_inventory[$agents_id]) || (string) $date > $last_inventory[$agents_id])) {
                $last_inventory[$agents_id] = (string) $date;
            }
        }

        // 1.0.3 : erreurs ouvertes des sondes, lues en une fois (jamais une requête par agent).
        $errors   = PluginPrintgestionProbeevent::ensureSchema() ? PluginPrintgestionProbeevent::getAllOpen() : null;

        $versions = [];
        $records  = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'entities_id', 'last_contact', 'version', 'itemtype', 'items_id'],
            'FROM'   => Agent::getTable(),
        ]) as $agent) {
            $agents_id = (int) $agent['id'];
            $probe     = $probes[$agents_id] ?? null;
            $version   = PluginPrintgestionAgentsetting::getAgentVersion($agent);
            $report    = null;
            if (isset($report_entities[(int) $agent['entities_id']])) {
                $host   = (string) $agent['itemtype'] === Computer::class
                    ? ($computer_names[(int) $agent['items_id']] ?? '')
                    : PluginPrintgestionAgentsetting::getHostName($agent);
                $report = $reports[PluginPrintgestionAgentreport::key((int) $agent['entities_id'], $host)] ?? null;
            }
            $declared  = 'none';
            if ($report !== null) {
                $declared = !empty($report['removed']) ? 'retire' : (!empty($report['scheduled']) ? 'posee' : 'non_posee');
            }
            $agent_settings = $settings[$agents_id] ?? PluginPrintgestionAgentsetting::getSettings($agents_id);
            $compliance     = $probe !== null ? PluginPrintgestionAgentsetting::getCompliance($version, $agent_settings, $latest) : null;
            $record = [
                'agents_id'              => $agents_id,
                'entities_id'            => (int) $agent['entities_id'],
                'is_probe'               => $probe !== null ? 1 : 0,
                'is_silent'              => empty($agent['last_contact']) || (string) $agent['last_contact'] < $cutoff ? 1 : 0,
                'compliance'             => $compliance['state'] ?? null,
                'target_version'         => $compliance['target'] ?? null,
                'version_status'         => $probe !== null ? PluginPrintgestionCollect::getAgentVersionStatus($version, $agent_settings) : null,
                'printers_count'         => count($coverage[$agents_id] ?? []),
                'update_declared'        => $declared,
                'last_network_inventory' => $last_inventory[$agents_id] ?? null,
            ];
            if ($errors !== null) {
                $record += PluginPrintgestionProbeevent::viewFields($errors[$agents_id] ?? []);
            }
            $records[] = $record;
            $versions[$agents_id] = [
                'version'        => $version,
                'is_probe'       => $probe !== null,
                'entities_id'    => (int) $agent['entities_id'],
                'last_inventory' => $last_inventory[$agents_id] ?? null,
            ];
        }
        return ['records' => $records, 'versions' => $versions];
    }

    /**
     * Remplace toutes les lignes de la vue. À appeler dans la transaction de l'appelant
     * (PluginPrintgestionCollectview::rebuild()) : DELETE et non TRUNCATE, qui validerait la transaction en cours et
     * laisserait voir une vue vide.
     *
     * @param array  $records lignes de prepare()
     * @param string $now     date du calcul, posée sur chaque ligne
     */
    public static function replaceRows(array $records, string $now): void {
        global $DB;

        foreach ($records as &$record) {
            $record['date_compute'] = $now;
        }
        unset($record);
        // Toutes les lignes : depuis GLPI 12, un critère doit être un tableau ou une expression (plus « [1] »).
        $DB->delete(self::getTable(), [new \Glpi\DBAL\QueryExpression('true')]);
        // Par paquets de 500 lignes, et non une requête par sonde.
        PluginPrintgestionSchema::insertBulk(self::getTable(), $records);
        self::$last_count = count($records);
    }

    /**
     * Sondes passées à une autre version de GLPI Agent : relèvent-elles encore ? Après l'écriture de la vue (la
     * vue n'attend pas ce suivi), jamais bloquant pour elle.
     */
    public static function trackVersions(array $versions): void {
        try {
            PluginPrintgestionAgentversion::track($versions);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('agentversion', 'Suivi des versions des sondes non mis à jour.', $e);
        }
    }

    /** Sondes des entités de l'utilisateur : total, sans contact, à mettre à jour, plus récentes que le parc. */
    public static function getCounts(): array {
        global $DB;

        self::ensureTable();
        $row = $DB->request([
            'SELECT' => [
                new \Glpi\DBAL\QueryExpression('COUNT(*) AS `probes`'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`is_silent` = 1), 0) AS `silent`'),
                new \Glpi\DBAL\QueryExpression("COALESCE(SUM(`compliance` = 'update'), 0) AS `update`"),
                new \Glpi\DBAL\QueryExpression("COALESCE(SUM(`compliance` = 'ahead'), 0) AS `ahead`"),
            ],
            'FROM'   => self::getTable(),
            'WHERE'  => array_merge(['is_probe' => 1], getEntitiesRestrictCriteria(self::getTable(), '', '', false)),
        ])->current();
        // 1.0.3 : sondes en erreur — toutes les lignes de la vue (une sonde dont l'installation a échoué n'est pas
        // forcément encore reconnue comme sonde).
        $errors = 0;
        if (PluginPrintgestionProbeevent::ensureSchema()) {
            $errors = (int) ($DB->request([
                'SELECT' => [new \Glpi\DBAL\QueryExpression('COUNT(*) AS `n`')],
                'FROM'   => self::getTable(),
                'WHERE'  => array_merge(['probe_error' => 1], getEntitiesRestrictCriteria(self::getTable(), '', '', false)),
            ])->current()['n'] ?? 0);
        }
        return [
            'probes' => (int) ($row['probes'] ?? 0),
            'silent' => (int) ($row['silent'] ?? 0),
            'update' => (int) ($row['update'] ?? 0),
            'ahead'  => (int) ($row['ahead'] ?? 0),
            'errors' => $errors,
        ];
    }

    /** Agents qui collectent des imprimantes, pour la ligne des prérequis : total, sans contact, trop anciens, à mettre à jour. */
    public static function getPrerequisiteCounts(): array {
        global $DB;

        self::ensureTable();
        $row = $DB->request([
            'SELECT' => [
                new \Glpi\DBAL\QueryExpression('COUNT(*) AS `agents`'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`is_silent` = 1), 0) AS `silent`'),
                new \Glpi\DBAL\QueryExpression("COALESCE(SUM(`version_status` = 'old'), 0) AS `old`"),
                new \Glpi\DBAL\QueryExpression("COALESCE(SUM(`version_status` = 'update'), 0) AS `update`"),
            ],
            'FROM'   => self::getTable(),
            'WHERE'  => array_merge(['printers_count' => ['>', 0]], getEntitiesRestrictCriteria(self::getTable(), '', '', false)),
        ])->current();
        return [
            'agents' => (int) ($row['agents'] ?? 0),
            'silent' => (int) ($row['silent'] ?? 0),
            'old'    => (int) ($row['old'] ?? 0),
            'update' => (int) ($row['update'] ?? 0),
        ];
    }

    // ── Options de recherche des agents ────────────────────────────────────

    /** Conformité de version : libellé et classe de pastille par état. */
    public static function getComplianceLabels(): array {
        return [
            'ok'        => [__('À jour', 'printgestion'), 'bg-green text-green-fg'],
            'update'    => [__('À mettre à jour', 'printgestion'), 'bg-orange text-orange-fg'],
            'ahead'     => [__('Plus récente que le parc', 'printgestion'), 'bg-blue text-blue-fg'],
            'unknown'   => [__('Version installée inconnue', 'printgestion'), 'bg-secondary text-secondary-fg'],
            'no_latest' => [__('Version du parc inconnue', 'printgestion'), 'bg-secondary text-secondary-fg'],
        ];
    }

    /** Mise à jour automatique déclarée par le fichier d'installation, ou par le retrait. */
    public static function getUpdateLabels(): array {
        return [
            'none'      => __('non déclarée', 'printgestion'),
            'posee'     => __('posée', 'printgestion'),
            'non_posee' => __('non posée', 'printgestion'),
            'retire'    => __('agent retiré', 'printgestion'),
        ];
    }

    /**
     * Colonnes ajoutées aux agents : jointure sur la vue par agents_id.
     *
     * Dans la liste native de GLPI (hook), sous un groupe « Print Gestion » : le moteur préfixe alors chaque en-tête
     * du nom du groupe. Dans la liste du module (rawSearchOptions du type dédié), sans groupe : en-tête nu.
     * `searchequalsonfield` : sans lui, « égal » sur une table jointe compare son `id`, pas la colonne.
     */
    public static function getOptionsForAgents(bool $with_group = true): array {
        self::ensureTable();
        $table   = self::getTable();
        $join    = ['jointype' => 'child'];
        $options = [
            ['id' => self::OPTION_PROBE, 'table' => $table, 'field' => 'is_probe', 'name' => __('Sonde', 'printgestion'),
             'datatype' => 'bool', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_SILENT, 'table' => $table, 'field' => 'is_silent', 'name' => __('Sans contact', 'printgestion'),
             'datatype' => 'bool', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_COMPLIANCE, 'table' => $table, 'field' => 'compliance', 'name' => __('Conformité de version', 'printgestion'),
             'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_PRINTERS, 'table' => $table, 'field' => 'printers_count', 'name' => __('Imprimantes collectées', 'printgestion'),
             'datatype' => 'number', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_UPDATE, 'table' => $table, 'field' => 'update_declared', 'name' => __('Mise à jour automatique déclarée', 'printgestion'),
             'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_INVENTORY, 'table' => $table, 'field' => 'last_network_inventory', 'name' => __('Dernier inventaire réseau réussi', 'printgestion'),
             'datatype' => 'datetime', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            // 1.0.3 : ce que le script de sonde a rendu compte, jointure directe sur sa clé (agents_id).
            ['id' => self::OPTION_CHECK, 'table' => PluginPrintgestionProbekey::getTable(), 'field' => 'update_state', 'name' => __('Dernière vérification', 'printgestion'),
             'datatype' => 'specific', 'additionalfields' => ['update_date', 'update_to', 'update_from', 'update_message', 'last_contact'],
             'nosearch' => true, 'nosort' => true, 'joinparams' => $join, 'massiveaction' => false],
            // 1.0.3 : erreur rencontrée sur la sonde (installation, lanceur, script, agent, mise à jour, relevé), distincte
            // de la conformité de version.
            ['id' => self::OPTION_ERRORS, 'table' => $table, 'field' => 'probe_error', 'name' => __('Erreurs de la sonde', 'printgestion'),
             'datatype' => 'specific', 'additionalfields' => ['probe_error_label'], 'searchtype' => ['equals', 'notequals'],
             'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            // 1.0.5 : calculé par la requête, sur la jointure de « Dernière vérification » — un nouveau script sur le
            // serveur se voit aussitôt sur toutes les lignes. Filtre : plugin_printgestion_addWhere().
            ['id' => self::OPTION_SCRIPT, 'table' => PluginPrintgestionProbekey::getTable(), 'field' => 'sonde_sha', 'name' => __('Script de sonde', 'printgestion'),
             'datatype' => 'specific', 'computation' => PluginPrintgestionProbekey::scriptStateSql(PluginPrintgestionProbekey::getScriptSha()),
             'additionalfields' => ['last_contact', 'last_ip'], 'searchtype' => ['equals', 'notequals'],
             'nometa' => true, 'joinparams' => $join, 'massiveaction' => false],
        ];
        return $with_group ? array_merge([['id' => 'printgestion', 'name' => 'Print Gestion']], $options) : $options;
    }

    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $esc   = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $value = (string) ($values[$field] ?? '');
        switch ($field) {
            case 'compliance':
                if ($value === '') {
                    return "<span class='text-muted'>—</span>";
                }
                [$label, $class] = self::getComplianceLabels()[$value] ?? [$value, 'bg-secondary text-secondary-fg'];
                // La version visée du parc est un détail d'administrateur : le technicien voit l'état, pas le numéro.
                $target = (string) ($values['target_version'] ?? ($options['raw_data']['target_version'] ?? ''));
                if ($target !== '' && in_array($value, ['update', 'ahead'], true) && PluginPrintgestionUi::isAdmin()) {
                    $label .= ' (' . $target . ')';
                }
                return "<span class='badge {$class}'>" . $esc($label) . "</span>";

            case 'update_declared':
                return $value === '' ? "<span class='text-muted'>—</span>" : $esc(self::getUpdateLabels()[$value] ?? $value);

            case 'probe_error':
                if ((int) $value !== 1) {
                    return "<span class='text-muted'>—</span>";
                }
                $label = (string) ($values['probe_error_label'] ?? ($options['raw_data']['probe_error_label'] ?? ''));
                // Où et pourquoi dans la bulle : le détail, avec l'historique, est sur la page de la sonde.
                return "<span class='badge bg-red text-red-fg' title='" . $esc($label) . "'><i class='ti ti-alert-octagon me-1'></i>" . $esc(__('Erreur rencontrée', 'printgestion')) . "</span>"
                    . PluginPrintgestionUi::hint($label);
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
            case 'compliance':
                return Dropdown::showFromArray($name, array_map(static fn(array $c): string => $c[0], self::getComplianceLabels()), $options);
            case 'update_declared':
                return Dropdown::showFromArray($name, self::getUpdateLabels(), $options);
            case 'probe_error':
                return Dropdown::showFromArray($name, ['1' => __('Erreur rencontrée', 'printgestion'), '0' => __('Aucune', 'printgestion')], $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** Liste des sondes du module, filtrée : option => valeur (recherche « égal »). */
    public static function getListURL(array $filters): string {
        $criteria = [];
        foreach ($filters as $option => $value) {
            $criteria[] = ['field' => (int) $option, 'searchtype' => 'equals', 'value' => $value];
        }
        return PluginPrintgestionSonde::getSearchURL() . '?' . http_build_query(['criteria' => $criteria, 'reset' => 'reset']);
    }
}
