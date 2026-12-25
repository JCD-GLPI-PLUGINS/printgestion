<?php
/**
 * PluginPrintgestionEntityscope — entité des données client du plugin.
 *
 * Les tables métier portent `entities_id` et `is_recursive` : GLPI restreint alors nativement
 * ce qui s'appuie sur ses mécanismes (canView / canUpdate d'un objet, moteur de recherche, actions de
 * masse). Les contrôles applicatifs (PluginPrintgestionSecurity) restent en seconde barrière et lisent
 * la même entité.
 *
 * Deux règles, selon la nature de la donnée :
 *  - Technique (relevés toner, rendements, historique des cartouches, seuils, mises en veille) : la ligne
 *    suit son imprimante. Quand l'imprimante change d'entité (fiche ou transfert), ses lignes suivent
 *    aussitôt ; un tarif suit de même son contrat. La tâche quotidienne PrintgestionEntityScope recale ces
 *    tables et journalise en erreur chaque écart : il révèle un chemin d'écriture qui a oublié l'entité.
 *  - Commerciale (expéditions, alertes, liaisons BL, demandes et leurs lignes) : l'entité est figée à la
 *    création et n'est plus jamais recalculée. Une imprimante transférée d'un client à un autre laisse son
 *    historique commercial chez le premier. Un écart avec l'entité actuelle de l'imprimante est normal :
 *    ni la tâche ni aucun crochet ne lit ces tables.
 *
 * Ligne orpheline : son objet de rattachement a été purgé et son entité n'a pas pu être déterminée
 * (entité racine, non récursive : invisible des comptes clients). findOrphans() les liste pour qu'un
 * administrateur tranche (configuration du plugin) ; rien n'est supprimé ni rattaché d'office.
 *
 * Portée de l'inventaire réseau (règle unique, voir inventoryReaches()) : ce que GLPI Inventory relève depuis une
 * plage IP. La couverture des sondes, la carte « Sonde responsable » et les résultats d'un raccordement la lisent
 * toutes ici, avec relation() pour dire où se trouve une entité par rapport à une autre, et zeroReason() pour dire
 * pourquoi une sonde n'a rien à relever.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionEntityscope {

    /** Données techniques rattachées à une imprimante (colonne printers_id) : suivent l'imprimante. */
    const PRINTER_TABLES = [
        'glpi_plugin_printgestion_alert_snoozes',
        'glpi_plugin_printgestion_cartridge_history',
        'glpi_plugin_printgestion_toner_readings',
        'glpi_plugin_printgestion_historical_yields',
        'glpi_plugin_printgestion_printer_thresholds',
        // 1.0.3 : erreurs et alertes des imprimantes, état courant.
        'glpi_plugin_printgestion_printerevents',
        'glpi_plugin_printgestion_printerstates',
    ];

    /** Données rattachées à un contrat : suivent le contrat. table => [table parente, colonne de liaison]. */
    const CONTRACT_TABLES = [
        'glpi_plugin_printgestion_contractrates' => ['glpi_contracts', 'contracts_id'],
        'glpi_plugin_printgestion_contractfees'  => ['glpi_contracts', 'contracts_id'],
    ];

    /** Données commerciales : entité figée à la création. table => [table de rattachement, colonne]. */
    const FROZEN_TABLES = [
        'glpi_plugin_printgestion_expeditions'    => ['glpi_printers', 'printers_id'],
        'glpi_plugin_printgestion_alerts'         => ['glpi_printers', 'printers_id'],
        'glpi_plugin_printgestion_expedition_bls' => ['glpi_plugin_printgestion_expeditions', 'expeditions_id'],
        'glpi_plugin_printgestion_demandelines'   => ['glpi_plugin_printgestion_demandes', 'plugin_printgestion_demandes_id'],
    ];

    /** @var array<string, array{entities_id: int, is_recursive: int}> */
    private static array $cache = [];

    /** Raison d'une sonde sans imprimante à relever, gardée en cache GLPI par sonde (préfixe + agents_id). */
    const ZERO_CACHE_PREFIX = 'printgestion_zero_reason_';
    const ZERO_CACHE_TTL    = 600;

    /** Même raison, version courte envoyée au journal du PC (Probekey::getZeroReason(), cache d'une heure par sonde). */
    const PROBE_ZERO_CACHE_PREFIX = 'printgestion_probe_zero_';

    /** Codes de zeroReason(). */
    const ZERO_CODES = ['no_range', 'no_task', 'other_entity', 'no_snmp', 'no_printer'];

    /** @var array<int, int>|null entité => entité mère (-1 pour la racine), une lecture par requête */
    private static ?array $parents = null;

    /** @var array<int, int[]> entité => ses ancêtres, de la mère à la racine */
    private static array $ancestors = [];

    /** Jobs de GLPI Inventory et plages IP, une lecture par requête (getInventoryJobs()). */
    private static ?array $jobs_index = null;

    /**
     * Entité et récursivité d'une imprimante, à écrire sur une ligne qui lui est rattachée. Imprimante
     * introuvable : entité racine, non récursive (visible des seuls comptes de la racine), avec une trace.
     *
     * @return array{entities_id: int, is_recursive: int}
     */
    public static function forPrinter(int $printers_id): array {
        return self::fromTable('glpi_printers', $printers_id);
    }

    /** @return array{entities_id: int, is_recursive: int} */
    public static function forExpedition(int $expeditions_id): array {
        return self::fromTable('glpi_plugin_printgestion_expeditions', $expeditions_id);
    }

    /** @return array{entities_id: int, is_recursive: int} */
    public static function forContract(int $contracts_id): array {
        return self::fromTable('glpi_contracts', $contracts_id);
    }

    private static function fromTable(string $table, int $id): array {
        global $DB;

        $key = $table . '#' . $id;
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $row = $id > 0 ? $DB->request([
            'SELECT' => ['entities_id', 'is_recursive'],
            'FROM'   => $table,
            'WHERE'  => ['id' => $id],
            'LIMIT'  => 1,
        ])->current() : null;
        if (!is_array($row)) {
            PluginPrintgestionLogger::warning('entityscope', sprintf('%s #%d introuvable : ligne rattachée à l\'entité racine, non récursive.', $table, $id));
            return ['entities_id' => 0, 'is_recursive' => 0];
        }
        return self::$cache[$key] = ['entities_id' => (int) $row['entities_id'], 'is_recursive' => (int) $row['is_recursive']];
    }

    /**
     * Recale l'entité des données techniques sur celle de leur imprimante ou de leur contrat. Ne lit jamais
     * les tables commerciales (FROZEN_TABLES).
     *
     * @param string|null $parent_table glpi_printers ou glpi_contracts pour ne traiter que ce qui en dépend ; null : tout
     * @param int|null    $parent_id    identifiant de cet objet ; null : tous
     * @return array<string, int> table => lignes corrigées
     */
    public static function reconcile(?string $parent_table = null, ?int $parent_id = null): array {
        global $DB;

        $fixed = [];
        $jobs  = [];
        foreach (self::PRINTER_TABLES as $table) {
            $jobs[$table] = ['glpi_printers', 'printers_id'];
        }
        $jobs += self::CONTRACT_TABLES;
        foreach ($jobs as $table => [$source, $column]) {
            if (($parent_table !== null && $source !== $parent_table)
                || !$DB->tableExists($table) || !$DB->fieldExists($table, 'entities_id')) {
                continue;
            }
            // Recopie depuis l'objet de rattachement, par l'API de GLPI : elle quote les noms et bâtit la jointure.
            $src_entity    = new \Glpi\DBAL\QueryExpression($DB::quoteName("{$source}.entities_id"));
            $src_recursive = new \Glpi\DBAL\QueryExpression($DB::quoteName("{$source}.is_recursive"));
            $where = ['OR' => [
                "{$table}.entities_id"  => ['<>', $src_entity],
                "{$table}.is_recursive" => ['<>', $src_recursive],
            ]];
            if ($parent_table !== null) {
                $where = ['AND' => [$where, ["{$source}.id" => (int) $parent_id]]];
            } elseif (count($DB->request([
                'SELECT'     => ["{$table}.id"],
                'FROM'       => $table,
                'INNER JOIN' => [$source => ['ON' => [$table => $column, $source => 'id']]],
                'WHERE'      => $where,
                'LIMIT'      => 1,
            ])) === 0) {
                // Passe complète (tâche quotidienne) : une simple lecture d'abord, qui ne verrouille rien. Le plus
                // souvent aucun écart, et la mise à jour par jointure parcourait et verrouillait toute la table
                // (1,5 million de relevés pour 2 500 imprimantes) le temps du parcours.
                continue;
            }
            $DB->update(
                $table,
                ["{$table}.entities_id" => $src_entity, "{$table}.is_recursive" => $src_recursive],
                $where,
                ['INNER JOIN' => [$source => ['ON' => [$table => $column, $source => 'id']]]]
            );
            $count = (int) $DB->getAffectedRows();
            if ($count > 0) {
                $fixed[$table] = $count;
            }
        }
        self::$cache = [];
        return $fixed;
    }

    /**
     * Lignes orphelines : objet de rattachement purgé et entité restée à la racine, non récursive (entité
     * indéterminable). Invisibles des comptes clients ; à trancher par un administrateur.
     *
     * @return array<string, array{count: int, ids: int[]}> table => nombre et premiers identifiants
     */
    public static function findOrphans(int $max_ids = 20): array {
        global $DB;

        $orphans = [];
        $sources = array_fill_keys(self::PRINTER_TABLES, ['glpi_printers', 'printers_id']) + self::CONTRACT_TABLES + self::FROZEN_TABLES;
        foreach ($sources as $table => [$source, $column]) {
            if (!$DB->tableExists($table) || !$DB->fieldExists($table, 'entities_id')) {
                continue;
            }
            $criteria = [
                'FROM'      => $table . ' AS t',
                'LEFT JOIN' => [$source . ' AS s' => ['ON' => ['t' => $column, 's' => 'id']]],
                'WHERE'     => ['s.id' => null, 't.entities_id' => 0, 't.is_recursive' => 0],
            ];
            $count = (int) ($DB->request($criteria + ['COUNT' => 'cnt'])->current()['cnt'] ?? 0);
            if ($count === 0) {
                continue;
            }
            $ids = [];
            foreach ($DB->request($criteria + ['SELECT' => ['t.id'], 'ORDER' => ['t.id'], 'LIMIT' => $max_ids]) as $row) {
                $ids[] = (int) $row['id'];
            }
            $orphans[$table] = ['count' => $count, 'ids' => $ids];
        }
        return $orphans;
    }

    /** Résumé lisible de findOrphans() : « table : n (#1, #2…) ». */
    public static function describeOrphans(array $orphans): string {
        return implode(', ', array_map(
            static fn($table, $o) => sprintf('%s : %d (#%s%s)', $table, $o['count'], implode(', #', $o['ids']), $o['count'] > count($o['ids']) ? '…' : ''),
            array_keys($orphans),
            $orphans
        ));
    }

    /** Hook item_update d'une imprimante : ses données techniques suivent sa nouvelle entité (fiche ou transfert). */
    public static function onPrinterUpdate(CommonDBTM $item): void {
        global $DB;

        // Changement de client : le message d'un transfert d'alerte, écrit pour l'ancien, ne se lit plus chez le nouveau.
        if (in_array('entities_id', (array) ($item->updates ?? []), true) && $DB->tableExists('glpi_plugin_printgestion_alerttransfers')) {
            $DB->update('glpi_plugin_printgestion_alerttransfers', ['comment' => null], ['printers_id' => (int) $item->getID()]);
        }
        if (array_intersect(['entities_id', 'is_recursive'], (array) ($item->updates ?? []))) {
            $fixed = self::reconcile('glpi_printers', (int) $item->getID());
            if (!empty($fixed)) {
                PluginPrintgestionAlertview::markStale();
            }
            // Coût à la page : l'imprimante change de client, les chiffres en cache se refont tout de suite.
            PluginPrintgestionBilling::invalidateCache();
        }
    }

    /** Hook item_update d'un contrat : ses tarifs suivent sa nouvelle entité. */
    public static function onContractUpdate(CommonDBTM $item): void {
        if (array_intersect(['entities_id', 'is_recursive'], (array) ($item->updates ?? []))) {
            self::reconcile('glpi_contracts', (int) $item->getID());
        }
    }

    // ── Portée de l'inventaire réseau : la règle de GLPI Inventory ────────────
    //
    // Depuis une plage IP, GLPI Inventory ne relève que les imprimantes de l'entité de la plage ou d'une de ses
    // entités mères (networkinventory.class.php, getDevicesOfIPRange, identique en 1.6 et 1.7), quand le job
    // restreint à l'entité de la tâche — c'est le cas de toutes les tâches de l'assistant. Une imprimante d'une
    // entité fille, sœur ou étrangère n'est jamais relevée depuis cette plage, même si son adresse y est. Une cible
    // directe {"Printer": id} n'est filtrée ni par plage ni par entité. Seules les imprimantes dont l'identifiant SNMP
    // existe sont relevées.

    /**
     * Règle de GLPI Inventory : une plage de l'entité $range_entities_id relève-t-elle une imprimante de l'entité
     * $printer_entities_id ? Vrai si l'imprimante est dans l'entité de la plage ou une de ses entités mères. Plage
     * « toutes entités » (-1) : vrai.
     */
    public static function inventoryReaches(int $range_entities_id, int $printer_entities_id): bool {
        if ($range_entities_id < 0 || $range_entities_id === $printer_entities_id) {
            return true;
        }
        return self::reachesFromAncestors($range_entities_id, self::getAncestors($range_entities_id), $printer_entities_id);
    }

    /** inventoryReaches() sur des ancêtres déjà connus (logique pure, testée sans base). */
    public static function reachesFromAncestors(int $range_entities_id, array $range_ancestors, int $printer_entities_id): bool {
        return $range_entities_id < 0
            || $printer_entities_id === $range_entities_id
            || in_array($printer_entities_id, array_map('intval', $range_ancestors), true);
    }

    /**
     * Règle de Print Gestion, la même pour la couverture des sondes, la carte « Sonde responsable » et les résultats d'un
     * raccordement : celle de GLPI Inventory (inventoryReaches()), plus une preuve pour une imprimante rangée dans une
     * entité strictement mère de la plage (racine, revendeur). Les adresses privées se répètent d'un client à l'autre :
     * sans preuve que la sonde la voit sur son réseau ($seen, getSightings()), une imprimante de la racine serait
     * confiée aux sondes de tous les clients dont une plage contient son adresse.
     */
    public static function probeReaches(int $range_entities_id, int $printer_entities_id, bool $seen): bool {
        if ($range_entities_id < 0 || $range_entities_id === $printer_entities_id) {
            return true;
        }
        return self::probeReachesFromAncestors($range_entities_id, self::getAncestors($range_entities_id), $printer_entities_id, $seen);
    }

    /** probeReaches() sur des ancêtres déjà connus (logique pure, testée sans base). */
    public static function probeReachesFromAncestors(int $range_entities_id, array $range_ancestors, int $printer_entities_id, bool $seen): bool {
        if (!self::reachesFromAncestors($range_entities_id, $range_ancestors, $printer_entities_id)) {
            return false;
        }
        return $range_entities_id < 0 || $printer_entities_id === $range_entities_id || $seen;
    }

    /** L'imprimante est-elle rangée dans une entité strictement mère de celle de la plage (preuve exigée) ? */
    public static function isStrictAncestor(int $range_entities_id, int $printer_entities_id): bool {
        return $range_entities_id >= 0 && $range_entities_id !== $printer_entities_id
            && in_array($printer_entities_id, self::getAncestors($range_entities_id), true);
    }

    /** Résultats d'adresse d'un raccordement qui prouvent que sa sonde voit l'imprimante sur son réseau. */
    const SIGHTING_RESULTS = ['found', 'no_levels', 'waiting_inventory'];

    /**
     * Preuves qu'une sonde voit une imprimante sur son réseau : trouvée par la découverte d'un de ses raccordements non
     * abandonnés (résultat SIGHTING_RESULTS), ou importée par elle (sonde du dernier inventaire réseau, à défaut de la
     * dernière découverte : PluginPrintgestionCollect::getImportDates()). Lectures indexées, aucune recherche dans le
     * texte des journaux.
     *
     * @param int[]|null $printer_ids        imprimantes à examiner ; null : toutes (couverture)
     * @param array|null $import_dates       getImportDates() déjà lu pour ces imprimantes ; null : lu ici (seulement
     *                                       pour une liste d'imprimantes)
     * @param int        $except_raccordement raccordement dont les lignes ne comptent pas (celui qu'on est en train de
     *                                       classer : sa propre découverte fait la preuve)
     * @return array<int, array<int, true>> agents_id => [printers_id => true]
     */
    public static function getSightings(?array $printer_ids = null, ?array $import_dates = null, int $except_raccordement = 0): array {
        global $DB;

        $out = [];
        if ($printer_ids !== null) {
            $printer_ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids))));
            if ($printer_ids === []) {
                return $out;
            }
        }
        $where = [
            'i.itemtype'  => Printer::class,
            'i.result'    => self::SIGHTING_RESULTS,
            'r.agents_id' => ['>', 0],
            'NOT'         => ['r.status' => PluginPrintgestionRaccordement::STATUS_ABANDONED],
        ];
        if ($except_raccordement > 0) {
            $where['r.id'] = ['<>', $except_raccordement];
        }
        foreach ($printer_ids === null ? [null] : array_chunk($printer_ids, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT'     => ['i.items_id', 'r.agents_id'],
                'DISTINCT'   => true,
                'FROM'       => PluginPrintgestionRaccordement::IPS_TABLE . ' AS i',
                'INNER JOIN' => [
                    PluginPrintgestionRaccordement::getTable() . ' AS r' => ['ON' => ['i' => 'plugin_printgestion_raccordements_id', 'r' => 'id']],
                ],
                'WHERE'      => $chunk === null ? $where : $where + ['i.items_id' => $chunk],
            ]) as $row) {
                $out[(int) $row['agents_id']][(int) $row['items_id']] = true;
            }
        }
        if ($import_dates === null && $printer_ids !== null) {
            $import_dates = PluginPrintgestionCollect::getImportDates($printer_ids);
        }
        foreach ($import_dates ?? [] as $printers_id => $dates) {
            if ((int) ($dates['agents_id'] ?? 0) > 0) {
                $out[(int) $dates['agents_id']][(int) $printers_id] = true;
            }
        }
        return $out;
    }

    /**
     * Position de l'entité $to vue de l'entité $from : 'same', 'ancestor' (une de ses entités mères), 'descendant'
     * (une de ses entités filles), 'sister' (même entité mère directe), 'other'.
     */
    public static function relation(int $from_entities_id, int $to_entities_id): string {
        if ($from_entities_id === $to_entities_id) {
            return 'same';
        }
        return self::relationFromAncestors(
            $from_entities_id,
            self::getAncestors($from_entities_id),
            $to_entities_id,
            self::getAncestors($to_entities_id)
        );
    }

    /** relation() sur des ancêtres déjà connus, de la mère directe à la racine (logique pure, testée sans base). */
    public static function relationFromAncestors(int $from_entities_id, array $from_ancestors, int $to_entities_id, array $to_ancestors): string {
        $from_ancestors = array_values(array_map('intval', $from_ancestors));
        $to_ancestors   = array_values(array_map('intval', $to_ancestors));
        if ($from_entities_id === $to_entities_id) {
            return 'same';
        }
        if (in_array($to_entities_id, $from_ancestors, true)) {
            return 'ancestor';
        }
        if (in_array($from_entities_id, $to_ancestors, true)) {
            return 'descendant';
        }
        if ($from_ancestors !== [] && $to_ancestors !== [] && $from_ancestors[0] === $to_ancestors[0]) {
            return 'sister';
        }
        return 'other';
    }

    /**
     * Libellé court d'une relation : « même entité », « entité mère », « entité fille », « entité sœur », « autre entité » ;
     * au pluriel quand $count entités sont citées (« entités filles »).
     */
    public static function relationLabel(string $relation, int $count = 1): string {
        return match ($relation) {
            'same'       => __('même entité', 'printgestion'),
            'ancestor'   => _n('entité mère', 'entités mères', $count, 'printgestion'),
            'descendant' => _n('entité fille', 'entités filles', $count, 'printgestion'),
            'sister'     => _n('entité sœur', 'entités sœurs', $count, 'printgestion'),
            default      => _n('autre entité', 'autres entités', $count, 'printgestion'),
        };
    }

    /** Même libellé en ASCII, pour le journal de la sonde (écrit octet par octet sur le PC). */
    public static function relationAscii(string $relation, int $count = 1): string {
        $plural = $count > 1;
        return match ($relation) {
            'same'       => 'meme entite',
            'ancestor'   => $plural ? 'entites meres' : 'entite mere',
            'descendant' => $plural ? 'entites filles' : 'entite fille',
            'sister'     => $plural ? 'entites soeurs' : 'entite soeur',
            default      => $plural ? 'autres entites' : 'autre entite',
        };
    }

    /**
     * Ancêtres d'une entité dans un arbre entité => mère, de la mère directe à la racine, sans l'entité elle-même.
     * Un arbre abîmé (boucle, mère inconnue) s'arrête au lieu de tourner sans fin. Logique pure.
     */
    public static function ancestorsFromParents(array $parents, int $entities_id): array {
        $out     = [];
        $seen    = [$entities_id => true];
        $current = $entities_id;
        while (isset($parents[$current]) && (int) $parents[$current] >= 0 && !isset($seen[(int) $parents[$current]])) {
            $current        = (int) $parents[$current];
            $seen[$current] = true;
            $out[]          = $current;
        }
        return $out;
    }

    /** Ancêtres d'une entité (de la mère directe à la racine), depuis l'arbre lu une fois par requête. */
    public static function getAncestors(int $entities_id): array {
        global $DB;

        if (isset(self::$ancestors[$entities_id])) {
            return self::$ancestors[$entities_id];
        }
        if (self::$parents === null) {
            // Un seul aller-retour pour tout l'arbre : la couverture interroge des centaines d'entités de plages.
            self::$parents = [];
            foreach ($DB->request(['SELECT' => ['id', 'entities_id'], 'FROM' => Entity::getTable()]) as $row) {
                self::$parents[(int) $row['id']] = $row['entities_id'] === null ? -1 : (int) $row['entities_id'];
            }
        }
        return self::$ancestors[$entities_id] = self::ancestorsFromParents(self::$parents, $entities_id);
    }

    /** Oublie l'arbre des entités et l'index des jobs : pour un calcul qui doit lire l'état du moment. */
    public static function resetInventoryCache(): void {
        self::$parents    = null;
        self::$ancestors  = [];
        self::$jobs_index = null;
    }

    /**
     * Nom d'une entité pour l'écran : son nom complet si l'utilisateur y a accès, sinon une mention neutre (on ne
     * montre pas le nom d'un autre client).
     */
    public static function entityLabel(int $entities_id): string {
        if (Session::haveAccessToEntity($entities_id)) {
            return (string) Dropdown::getDropdownName(Entity::getTable(), $entities_id);
        }
        return __('une entité hors de vos droits', 'printgestion');
    }

    /** Une adresse IPv4 (entier) est-elle dans une plage ['start' => int, 'end' => int] ? Logique pure. */
    public static function rangeContains(array $range, int $long): bool {
        return (int) $range['start'] <= $long && $long <= (int) $range['end'];
    }

    /**
     * Jobs de découverte et d'inventaire réseau de GLPI Inventory, lus une fois par requête, avec leur tâche, les
     * plages et imprimantes qu'ils visent et leurs sondes (postes traduits en agents par une seule requête) ; plages IP
     * de GLPI Inventory ; index par sonde et par imprimante ciblée. GLPI Inventory absent : available = false, le
     * reste vide.
     *
     * @return array{available: bool,
     *     jobs: array<int, array{id: int, method: string, tasks_id: int, task_name: string, task_entities_id: int,
     *         task_active: bool, restrict: bool, range_ids: int[], printer_ids: int[], agent_ids: int[], computer_ids: int[]}>,
     *     ranges: array<int, array{id: int, name: string, entities_id: int, start: int, end: int}>,
     *     by_agent: array<int, int[]>, by_printer: array<int, int[]>}
     */
    public static function getInventoryJobs(): array {
        global $DB;

        if (self::$jobs_index !== null) {
            return self::$jobs_index;
        }
        $index = ['available' => false, 'jobs' => [], 'ranges' => [], 'by_agent' => [], 'by_printer' => []];
        if (!PluginPrintgestionCollectsetup::isAvailable()) {
            return self::$jobs_index = $index;
        }
        $index['available'] = true;

        $computers = [];
        foreach ($DB->request([
            'SELECT'     => [
                'j.id', 'j.method', 'j.targets', 'j.actors', 'j.restrict_to_task_entity',
                't.id AS tasks_id', 't.name AS task_name', 't.entities_id AS task_entities_id', 't.is_active',
            ],
            'FROM'       => PluginGlpiinventoryTaskjob::getTable() . ' AS j',
            'INNER JOIN' => [
                PluginGlpiinventoryTask::getTable() . ' AS t' => ['ON' => ['j' => 'plugin_glpiinventory_tasks_id', 't' => 'id']],
            ],
            'WHERE'      => ['j.method' => array_keys(PluginPrintgestionCollectsetup::METHODS)],
            'ORDER'      => ['j.id'],
        ]) as $row) {
            $targets = self::decodeItemList((string) $row['targets']);
            $actors  = self::decodeItemList((string) $row['actors']);
            $job     = [
                'id'               => (int) $row['id'],
                'method'           => (string) $row['method'],
                'tasks_id'         => (int) $row['tasks_id'],
                'task_name'        => (string) $row['task_name'],
                'task_entities_id' => (int) $row['task_entities_id'],
                'task_active'      => (int) $row['is_active'] === 1,
                // Colonne absente d'une très vieille version : GLPI Inventory restreint par défaut.
                'restrict'         => (int) ($row['restrict_to_task_entity'] ?? 1) !== 0,
                'range_ids'        => $targets[PluginPrintgestionCollectsetup::RANGE_TYPE] ?? [],
                'printer_ids'      => $targets[Printer::class] ?? [],
                'agent_ids'        => $actors[Agent::class] ?? [],
                'computer_ids'     => $actors[Computer::class] ?? [],
            ];
            foreach ($job['computer_ids'] as $computers_id) {
                $computers[$computers_id] = true;
            }
            $index['jobs'][$job['id']] = $job;
        }
        if ($computers !== []) {
            $by_computer = [];
            foreach ($DB->request([
                'SELECT' => ['id', 'items_id'],
                'FROM'   => Agent::getTable(),
                'WHERE'  => ['itemtype' => Computer::class, 'items_id' => array_keys($computers)],
            ]) as $row) {
                $by_computer[(int) $row['items_id']][] = (int) $row['id'];
            }
            foreach (array_keys($index['jobs']) as $jobs_id) {
                foreach ($index['jobs'][$jobs_id]['computer_ids'] as $computers_id) {
                    $index['jobs'][$jobs_id]['agent_ids'] = array_merge($index['jobs'][$jobs_id]['agent_ids'], $by_computer[$computers_id] ?? []);
                }
                $index['jobs'][$jobs_id]['agent_ids'] = array_values(array_unique($index['jobs'][$jobs_id]['agent_ids']));
            }
        }
        foreach ($index['jobs'] as $jobs_id => $job) {
            foreach ($job['agent_ids'] as $agents_id) {
                $index['by_agent'][$agents_id][] = $jobs_id;
            }
            foreach (array_unique($job['printer_ids']) as $printers_id) {
                $index['by_printer'][$printers_id][] = $jobs_id;
            }
        }

        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'ip_start', 'ip_end'],
            'FROM'   => PluginGlpiinventoryIPRange::getTable(),
            'ORDER'  => ['id'],
        ]) as $row) {
            $start = ip2long(trim((string) $row['ip_start']));
            $end   = ip2long(trim((string) $row['ip_end']));
            if ($start === false || $end === false) {
                continue;
            }
            $index['ranges'][(int) $row['id']] = [
                'id'          => (int) $row['id'],
                'name'        => (string) $row['name'],
                'entities_id' => (int) $row['entities_id'],
                'start'       => min($start, $end),
                'end'         => max($start, $end),
            ];
        }
        return self::$jobs_index = $index;
    }

    /** Liste d'éléments de GLPI Inventory ([{"Type":"id"}, …]) : Type => [id, …]. */
    private static function decodeItemList(string $json): array {
        $list = importArrayFromDB($json);
        $out  = [];
        if (is_array($list)) {
            foreach ($list as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                foreach ($entry as $itemtype => $id) {
                    if ((int) $id > 0) {
                        $out[(string) $itemtype][] = (int) $id;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * L'imprimante est-elle une cible directe d'un job d'inventaire réseau actif d'une tâche de cette entité
     * (« Relever quand même », PluginPrintgestionDirecttarget) ? Elle est alors relevée hors de la règle des plages.
     * $agents_id > 0 : seulement par cette sonde — une cible posée pour une autre sonde de la même entité ne la fait
     * pas relever par celle-ci.
     */
    public static function isDirectTarget(int $printers_id, int $task_entities_id, int $agents_id = 0): bool {
        $index = self::getInventoryJobs();
        foreach ($index['by_printer'][$printers_id] ?? [] as $jobs_id) {
            $job = $index['jobs'][$jobs_id];
            if ($job['method'] === 'networkinventory' && $job['task_active'] && $job['task_entities_id'] === $task_entities_id
                && ($agents_id <= 0 || in_array($agents_id, $job['agent_ids'], true))) {
                return true;
            }
        }
        return false;
    }

    // ── Sonde sans imprimante à relever : pourquoi ────────────────────────────

    /**
     * Pourquoi une sonde n'a aucune imprimante à relever. null si elle en a au moins une (couverture en cache, ou
     * analyse qui en trouve une : le cache de la couverture est alors en retard).
     *
     * Codes : no_range (aucune plage ni imprimante confiée, ou GLPI Inventory absent), no_task (plages, mais aucune
     * tâche d'inventaire réseau active), other_entity (imprimantes vues dans ses plages mais hors de portée : entité
     * fille, sœur ou autre), no_snmp (imprimantes à portée, sans identifiant SNMP), no_printer (aucune imprimante
     * connue dans ses plages).
     *
     * @return array{code: string, text: string, short: string, range_entities: int[], printer_entities: int[]}|null
     *         text : pour l'écran, noms d'entités masqués sans droit ; short : ASCII, numéros d'entité seulement, pour
     *         le journal de la sonde
     */
    public static function zeroReason(int $agents_id): ?array {
        global $GLPI_CACHE;

        $coverage = PluginPrintgestionAgentalert::getCachedCoverage();
        if (!empty($coverage[$agents_id])) {
            return null;
        }
        // Analyse gardée quelques minutes par sonde : la sonde la demande à chaque contact.
        $key   = self::ZERO_CACHE_PREFIX . $agents_id;
        $facts = $GLPI_CACHE->get($key);
        if (!is_array($facts) || !array_key_exists('code', $facts)) {
            $facts = self::analyseZero($agents_id);
            $GLPI_CACHE->set($key, $facts, self::ZERO_CACHE_TTL);
        }
        return $facts['code'] === '' ? null : self::describeZero($facts);
    }

    /**
     * Oublie la raison du zéro imprimante d'une sonde (ses cibles, ses plages ou ses tâches viennent de changer) :
     * l'analyse de l'écran et la ligne envoyée au journal du PC. Jamais d'exception.
     */
    public static function forgetZeroReason(int $agents_id): void {
        global $GLPI_CACHE;

        if ($agents_id <= 0) {
            return;
        }
        try {
            $GLPI_CACHE->delete(self::ZERO_CACHE_PREFIX . $agents_id);
            $GLPI_CACHE->delete(self::PROBE_ZERO_CACHE_PREFIX . $agents_id);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('entityscope', sprintf('Raison du zéro imprimante de la sonde (agent %d) non effacée du cache.', $agents_id), $e);
        }
    }

    /**
     * Les faits, sans texte (le texte dépend des droits de qui le lit) : code ('' = la sonde a de quoi relever),
     * entités des plages et des imprimantes en cause, nombre d'imprimantes en cause, GLPI Inventory absent.
     */
    private static function analyseZero(int $agents_id): array {
        global $DB;

        $facts = ['code' => 'no_range', 'range_entities' => [], 'printer_entities' => [], 'count' => 0, 'missing_inventory' => false, 'relation' => '', 'unseen' => false];
        $index = self::getInventoryJobs();
        if (!$index['available']) {
            $facts['missing_inventory'] = true;
            return $facts;
        }

        $jobs = [];
        foreach ($index['by_agent'][$agents_id] ?? [] as $jobs_id) {
            $jobs[] = $index['jobs'][$jobs_id];
        }
        $all_ranges = [];
        $has_target = false;
        foreach ($jobs as $job) {
            foreach ($job['range_ids'] as $range_id) {
                if (isset($index['ranges'][$range_id])) {
                    $all_ranges[$range_id] = true;
                }
            }
            $has_target = $has_target || $job['printer_ids'] !== [];
        }
        if ($all_ranges === [] && !$has_target) {
            return $facts;
        }

        // Ce que GLPI Inventory relève : les jobs d'inventaire réseau des tâches actives.
        $ranges = [];
        $direct = [];
        foreach ($jobs as $job) {
            if ($job['method'] !== 'networkinventory' || !$job['task_active']) {
                continue;
            }
            foreach ($job['range_ids'] as $range_id) {
                if (isset($index['ranges'][$range_id])) {
                    $ranges[$range_id]['open']   = ($ranges[$range_id]['open'] ?? false) || !$job['restrict'];
                    $ranges[$range_id]['strict'] = ($ranges[$range_id]['strict'] ?? false) || $job['restrict'];
                }
            }
            foreach ($job['printer_ids'] as $printers_id) {
                $direct[$printers_id] = true;
            }
        }
        if ($ranges === [] && $direct === []) {
            $facts['code']           = 'no_task';
            $facts['range_entities'] = self::entitiesOfRanges(array_keys($all_ranges), $index);
            return $facts;
        }
        $facts['range_entities'] = self::entitiesOfRanges(array_keys($ranges), $index);

        // Imprimantes dont une adresse est dans ces plages, toutes entités : une seule lecture des adresses.
        $hits = [];
        if ($ranges !== []) {
            foreach ($DB->request([
                'SELECT'   => ['name', 'mainitems_id'],
                'DISTINCT' => true,
                'FROM'     => 'glpi_ipaddresses',
                'WHERE'    => ['mainitemtype' => Printer::class, 'version' => 4, 'is_deleted' => 0],
            ]) as $row) {
                $long = ip2long(trim((string) $row['name']));
                if ($long === false) {
                    continue;
                }
                foreach (array_keys($ranges) as $range_id) {
                    if (self::rangeContains($index['ranges'][$range_id], $long)) {
                        $hits[(int) $row['mainitems_id']][$range_id] = true;
                    }
                }
            }
        }
        $ids = array_keys($hits + $direct);
        if ($ids === []) {
            $facts['code'] = 'no_printer';
            return $facts;
        }

        $printers    = [];
        $credentials = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'entities_id', 'snmpcredentials_id'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $printers[(int) $row['id']] = $row;
                $credentials[(int) $row['snmpcredentials_id']] = false;
            }
        }
        unset($credentials[0]);
        if ($credentials !== []) {
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => SNMPCredential::getTable(), 'WHERE' => ['id' => array_keys($credentials)]]) as $row) {
                $credentials[(int) $row['id']] = true;
            }
        }

        // Imprimantes d'une entité mère des plages : la preuve que la sonde les voit (probeReaches()), lue une fois.
        $seen = [];
        $ask  = [];
        foreach ($printers as $printers_id => $row) {
            foreach (array_keys($hits[$printers_id] ?? []) as $range_id) {
                if (self::isStrictAncestor($index['ranges'][$range_id]['entities_id'], (int) $row['entities_id'])) {
                    $ask[] = $printers_id;
                    break;
                }
            }
        }
        if ($ask !== []) {
            $seen = self::getSightings($ask)[$agents_id] ?? [];
        }

        $outside = [];
        $unseen  = [];
        $no_snmp = [];
        foreach ($printers as $printers_id => $row) {
            $entity = (int) $row['entities_id'];
            $reach  = isset($direct[$printers_id]);
            $within = false;
            foreach (array_keys($hits[$printers_id] ?? []) as $range_id) {
                $range_entity = $index['ranges'][$range_id]['entities_id'];
                $reach        = $reach || $ranges[$range_id]['open'] || self::probeReaches($range_entity, $entity, isset($seen[$printers_id]));
                $within       = $within || self::inventoryReaches($range_entity, $entity);
            }
            if (!$reach && $within) {
                // Entité mère des plages, jamais vue par cette sonde : pas confiée (adresse sans doute d'un autre client).
                $unseen[$entity] = ($unseen[$entity] ?? 0) + 1;
            } elseif (!$reach) {
                $outside[$entity] = ($outside[$entity] ?? 0) + 1;
            } elseif (empty($credentials[(int) $row['snmpcredentials_id']])) {
                $no_snmp[$entity] = ($no_snmp[$entity] ?? 0) + 1;
            } else {
                // Une imprimante à relever : la couverture en cache est en retard, rien à expliquer.
                $facts['code'] = '';
                return $facts;
            }
        }
        if ($outside !== []) {
            $facts['code']             = 'other_entity';
            $facts['printer_entities'] = array_keys($outside);
            $facts['count']            = array_sum($outside);
            // La relation est dite quand elle est la même pour toutes les paires (plages d'une entité mère,
            // imprimantes de plusieurs entités filles : « entité fille ») ; sinon le texte s'en passe.
            $relations = [];
            foreach ($facts['range_entities'] as $range_entity) {
                foreach ($facts['printer_entities'] as $printer_entity) {
                    $relations[self::relation((int) $range_entity, (int) $printer_entity)] = true;
                    if (count($relations) > 1) {
                        break 2;
                    }
                }
            }
            if (count($relations) === 1) {
                $facts['relation'] = (string) array_key_first($relations);
            }
        } elseif ($unseen !== []) {
            // Même code (imprimantes dans une autre entité que les plages), texte propre à l'entité mère.
            $facts['code']             = 'other_entity';
            $facts['printer_entities'] = array_keys($unseen);
            $facts['count']            = array_sum($unseen);
            $facts['relation']         = 'ancestor';
            $facts['unseen']           = true;
        } elseif ($no_snmp !== []) {
            $facts['code']             = 'no_snmp';
            $facts['printer_entities'] = array_keys($no_snmp);
            $facts['count']            = array_sum($no_snmp);
        } else {
            $facts['code'] = 'no_printer';
        }
        return $facts;
    }

    /** Entités distinctes de plages de l'index, triées. */
    private static function entitiesOfRanges(array $range_ids, array $index): array {
        $entities = [];
        foreach ($range_ids as $range_id) {
            if (isset($index['ranges'][$range_id])) {
                $entities[$index['ranges'][$range_id]['entities_id']] = true;
            }
        }
        $entities = array_keys($entities);
        sort($entities);
        return $entities;
    }

    /** Texte de l'écran et version courte (journal de la sonde) d'une analyse de zeroReason(). */
    private static function describeZero(array $facts): array {
        $code             = (string) $facts['code'];
        $range_entities   = array_map('intval', (array) $facts['range_entities']);
        $printer_entities = array_map('intval', (array) $facts['printer_entities']);
        $count            = (int) $facts['count'];
        $names            = static function (array $entities): string {
            $labels = array_values(array_unique(array_map([self::class, 'entityLabel'], array_slice($entities, 0, 3))));
            return implode(', ', $labels) . (count($entities) > 3 ? '…' : '');
        };
        $numbers          = static fn(array $entities): string => implode(',', array_slice($entities, 0, 5)) . (count($entities) > 5 ? ',...' : '');
        $in               = static fn(array $entities): string => (count($entities) > 1 ? 'les entites ' : 'l entite ') . $numbers($entities);

        switch ($code) {
            case 'no_task':
                if ($range_entities === []) {
                    $text  = __('Aucune tâche d\'inventaire réseau active ne lui est confiée.', 'printgestion');
                    $short = 'aucune tache d inventaire reseau active';
                    break;
                }
                $text  = sprintf(
                    __('Ses plages IP (%s) ne sont dans aucune tâche d\'inventaire réseau active : la découverte seule ne relève pas les niveaux.', 'printgestion'),
                    $names($range_entities)
                );
                $short = sprintf('plages sans tache d inventaire reseau active (%s)', $in($range_entities));
                break;
            case 'other_entity':
                $relation = (string) ($facts['relation'] ?? '');
                if (!empty($facts['unseen'])) {
                    // Imprimantes d'une entité mère des plages, jamais vues par cette sonde (Entityscope::probeReaches()).
                    $text  = sprintf(
                        _n(
                            '%1$d imprimante de %2$s (%3$s) a son adresse dans ses plages, mais cette sonde ne l\'a jamais trouvée : elle ne lui est pas confiée.',
                            '%1$d imprimantes de %2$s (%3$s) ont leur adresse dans ses plages, mais cette sonde ne les a jamais trouvées : elles ne lui sont pas confiées.',
                            $count,
                            'printgestion'
                        ),
                        $count,
                        $names($printer_entities),
                        self::relationLabel('ancestor', count($printer_entities))
                    );
                    $short = sprintf(
                        '%d imprimante(s) jamais vue(s) par cette sonde : imprimantes dans %s (%s), plages dans %s',
                        $count,
                        $in($printer_entities),
                        self::relationAscii('ancestor', count($printer_entities)),
                        $in($range_entities)
                    );
                    break;
                }
                $text     = sprintf(
                    _n(
                        '%1$d imprimante vue dans ses plages est dans %2$s%3$s : depuis une plage de %4$s, GLPI Inventory ne relève que cette entité et ses entités mères.',
                        '%1$d imprimantes vues dans ses plages sont dans %2$s%3$s : depuis une plage de %4$s, GLPI Inventory ne relève que cette entité et ses entités mères.',
                        $count,
                        'printgestion'
                    ),
                    $count,
                    $names($printer_entities),
                    $relation !== '' ? ' (' . self::relationLabel($relation, count($printer_entities)) . ')' : '',
                    $names($range_entities)
                );
                $short    = sprintf(
                    '%d imprimante(s) hors de portee : imprimantes dans %s%s, plages dans %s',
                    $count,
                    $in($printer_entities),
                    $relation !== '' ? ' (' . self::relationAscii($relation, count($printer_entities)) . ')' : '',
                    $in($range_entities)
                );
                break;
            case 'no_snmp':
                $text  = sprintf(
                    _n(
                        '%d imprimante dans ses plages n\'a pas d\'identifiant SNMP sur sa fiche : GLPI Inventory ne la relève pas.',
                        '%d imprimantes dans ses plages n\'ont pas d\'identifiant SNMP sur leur fiche : GLPI Inventory ne les relève pas.',
                        $count,
                        'printgestion'
                    ),
                    $count
                );
                $short = sprintf('%d imprimante(s) sans identifiant SNMP (%s)', $count, $in($printer_entities));
                break;
            case 'no_printer':
                $text  = __('Aucune imprimante connue de GLPI dans ses plages IP : la découverte n\'a encore rien trouvé, ou les adresses ont changé.', 'printgestion');
                $short = sprintf('aucune imprimante connue dans ses plages (%s)', $in($range_entities));
                break;
            default:
                $code  = 'no_range';
                $text  = !empty($facts['missing_inventory'])
                    ? __('GLPI Inventory n\'est pas actif sur ce serveur : aucune plage IP n\'est confiée aux sondes.', 'printgestion')
                    : __('Aucune plage IP ni imprimante ne lui est confiée dans GLPI Inventory.', 'printgestion');
                $short = !empty($facts['missing_inventory']) ? 'GLPI Inventory inactif sur le serveur' : 'aucune plage IP confiee a cette sonde';
        }
        return [
            'code'             => $code,
            'text'             => $text,
            'short'            => $short,
            'range_entities'   => $range_entities,
            'printer_entities' => $printer_entities,
        ];
    }

    public static function cronInfo($name) {
        return ['description' => __('Print Gestion : contrôle de l\'entité des données techniques (relevés, historique des cartouches, seuils…)', 'printgestion')];
    }

    /**
     * Tâche quotidienne : recale les données techniques. Chaque écart corrigé est journalisé en erreur, car il
     * révèle un chemin d'écriture qui n'a pas posé l'entité, ou un changement d'entité non intercepté. Les
     * données commerciales ne sont pas lues. Les lignes orphelines sont signalées, jamais modifiées.
     */
    public static function cronPrintgestionEntityScope($task = null) {
        $fixed = self::reconcile();
        if (!empty($fixed)) {
            $detail = implode(', ', array_map(static fn($t, $n) => "{$t} : {$n}", array_keys($fixed), $fixed));
            PluginPrintgestionLogger::error('entityscope', 'Entité de lignes corrigée (écart avec l\'objet de rattachement) — ' . $detail);
            PluginPrintgestionAlertview::markStale();
        }
        $orphans = self::findOrphans();
        if (!empty($orphans)) {
            PluginPrintgestionLogger::warning('entityscope', 'Lignes orphelines à trancher (objet de rattachement purgé, entité indéterminée) — ' . self::describeOrphans($orphans));
        }
        if ($task instanceof CronTask) {
            $task->addVolume(array_sum($fixed));
            $task->log((empty($fixed) ? 'Aucun écart d\'entité.' : 'Écarts corrigés : ' . implode(', ', array_map(static fn($t, $n) => "{$t} : {$n}", array_keys($fixed), $fixed)))
                . (empty($orphans) ? '' : ' Lignes orphelines : ' . array_sum(array_column($orphans, 'count')) . ' (voir la configuration du plugin).'));
        }
        return empty($fixed) ? 0 : 1;
    }

    static function install(Migration $migration) {
        CronTask::Register(self::class, 'PrintgestionEntityScope', DAY_TIMESTAMP, ['state' => CronTask::STATE_WAITING]);
        return true;
    }

    static function uninstall(Migration $migration) {
        $task = new CronTask();
        if ($task->getFromDBbyName(self::class, 'PrintgestionEntityScope')) {
            $task->delete(['id' => $task->getID()]);
        }
        return true;
    }
}
