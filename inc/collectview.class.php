<?php
/**
 * État de la collecte de chaque imprimante, matérialisé pour le moteur de recherche natif de GLPI.
 *
 * Collect::analyze() calcule l'état de chaque imprimante (jamais inventoriée, muette, sans niveau lisible, collecte
 * normale), sa dernière date d'inventaire SNMP, sa dernière découverte et la sonde qui l'a relevée — un calcul trop
 * lourd pour être rejoué à chaque tri de tableau. Il est rangé ici, une ligne par imprimante, toutes entités
 * confondues : la lecture passe toujours par la restriction d'entité native (entities_id, is_recursive de
 * l'imprimante), et ces colonnes s'ajoutent aux listes natives des imprimantes (hook getAddSearchOptionsNew) comme
 * à celle du module (PluginPrintgestionPrintercollect).
 *
 * Rafraîchie par la tâche horaire des alertes et sur demande (« Recalculer maintenant »), jamais dans une page : les
 * écrans « Sondes » et « Imprimantes collectées » montrent le dernier calcul ; une demande (bouton, ou vue plus vieille
 * que STALE_SECONDS) est servie par la tâche minute PrintgestionRebuildAlerts, et l'écran se recharge seul quand elle
 * est faite. rebuild() recalcule aussi la vue des sondes, qui en dérive : un seul calcul à la fois (verrou), les deux
 * vues remplacées dans une seule transaction — jamais une vue vide ou à moitié remplie à l'écran.
 */
class PluginPrintgestionCollectview extends CommonDBTM {

    /**
     * Âge au-delà duquel l'écran demande un recalcul (secondes). La tâche horaire PrintgestionCheckAlerts le refait
     * toutes les heures : une heure et quart, c'est qu'elle ne l'a pas fait (module des alertes coupé, tâche arrêtée).
     */
    const STALE_SECONDS = 4500;

    /** Demande pas encore prise par la tâche minute au bout de ce délai (secondes) : l'écran lance le calcul (relais). */
    const RELAY_AFTER_SECONDS = 90;

    /** Demande en attente depuis plus longtemps (secondes) : la tâche ne passe pas, l'écran le dit. */
    const REQUEST_LATE_SECONDS = 300;

    /** Verrou du calcul (Logger::lock()) : tâche horaire, tâche minute ou relais, jamais deux calculs en même temps. */
    const LOCK_NAME = 'collectview';

    /** Cache GLPI : date de la demande de recalcul en attente (la première, gardée jusqu'au calcul qui la sert). */
    const REQUEST_KEY = 'plugin_printgestion_collectview_request';

    /** Cache GLPI : date de la demande prise par la tâche, le temps du calcul (l'écran attend sa fin). */
    const RUNNING_KEY = 'plugin_printgestion_collectview_running';

    /** Cache GLPI : date du dernier calcul abouti, posée même quand il n'a rangé aucune ligne (parc vide). */
    const COMPUTED_KEY = 'plugin_printgestion_collectview_computed';

    /** Cache GLPI : durée (s), imprimantes et agents du dernier calcul abouti (bulle sur la date de l'écran). */
    const LAST_RUN_KEY = 'plugin_printgestion_collectview_lastrun';

    /** Cache GLPI : date du dernier calcul en échec, effacée au calcul abouti suivant (l'écran le signale). */
    const FAILED_KEY = 'plugin_printgestion_collectview_failed';

    /** Options de recherche ajoutées aux imprimantes : plage réservée au plugin, jamais réutilisée ailleurs. */
    const OPTION_STATE     = 74011;
    const OPTION_INVENTORY = 74012;
    const OPTION_DISCOVERY = 74013;
    const OPTION_AGENT     = 74014;
    const OPTION_MANUAL    = 74015;

    static string $rightname = 'plugin_printgestion_deploiement';

    private static bool $table_checked = false;

    public static function getTable($classname = null) {
        return 'glpi_plugin_printgestion_collectviews';
    }

    static function getTypeName($nb = 0) {
        return __('État de la collecte', 'printgestion');
    }

    // ── Calcul ─────────────────────────────────────────────────────────────

    /**
     * La table existe — créée si elle manque : installation antérieure à cette vue, sans « Mettre à jour ». Contrôle
     * gardé un jour dans le cache GLPI (clé propre à la base) : la colonne se vérifiait par un SHOW COLUMNS à chaque
     * page qui construit les options de recherche des imprimantes (listes, actions de masse, historique).
     */
    public static function ensureTable(): void {
        global $DB, $GLPI_CACHE;

        if (self::$table_checked) {
            return;
        }
        self::$table_checked = true;
        $key = 'printgestion_collectview_schema_' . md5((string) ($DB->dbdefault ?? '') . '|is_manual');
        try {
            if (isset($GLPI_CACHE) && $GLPI_CACHE->get($key) === 1) {
                return;
            }
        } catch (Throwable $e) {
            // Cache indisponible : vérifié dans la base.
        }
        PluginPrintgestionSchema::createIfMissing(self::getTable());
        // Colonne arrivée après la création de la vue : ajoutée si elle manque.
        PluginPrintgestionSchema::ensureColumn(self::getTable(), 'is_manual', 'tinyint NOT NULL DEFAULT 0');
        try {
            if (isset($GLPI_CACHE)) {
                $GLPI_CACHE->set($key, 1, DAY_TIMESTAMP);
            }
        } catch (Throwable $e) {
            // Sans cache : revérifié à la requête suivante.
        }
    }

    /** Dernier appel de rebuild() sauté : un autre calcul tenait déjà le verrou. */
    private static bool $last_skipped = false;

    /**
     * Recalcule la vue des imprimantes et celle des sondes, et les remplace ensemble. Un seul calcul à la fois
     * (verrou LOCK_NAME, sans attente) : si un autre tourne déjà, rien n'est fait (0) — les écrans gardent le
     * calcul en cours d'écriture, et une demande reste posée pour la tâche minute (processRequest()).
     *
     * Calcul lourd (toutes les imprimantes, couverture des sondes) : jamais depuis une page. Tâche horaire, tâche
     * minute sur demande, relais de l'écran quand la tâche ne passe pas.
     *
     * @param ?array $analysis résultat de Collect::analyze(false) déjà fait par l'appelant, ou null
     * @return int imprimantes rangées ; 0 si le calcul a été sauté
     */
    public static function rebuild(?array $analysis = null): int {
        global $GLPI_CACHE;

        self::$last_skipped = !PluginPrintgestionLogger::lock(self::LOCK_NAME);
        if (self::$last_skipped) {
            PluginPrintgestionLogger::info('collectview', 'Recalcul des vues Sondes et Imprimantes collectées sauté : un autre est déjà en cours.');
            return 0;
        }
        $started = microtime(true);
        try {
            [$printers, $agents] = self::doRebuild($analysis);
        } catch (Throwable $e) {
            // Erreur déjà au journal (doRebuild) : l'écran dit que l'état affiché est le précédent.
            if (isset($GLPI_CACHE)) {
                $GLPI_CACHE->set(self::FAILED_KEY, date('Y-m-d H:i:s'), DAY_TIMESTAMP);
            }
            throw $e;
        } finally {
            PluginPrintgestionLogger::releaseLock(self::LOCK_NAME);
        }
        $seconds = microtime(true) - $started;
        if (isset($GLPI_CACHE)) {
            $GLPI_CACHE->delete(self::FAILED_KEY);
            $GLPI_CACHE->set(self::COMPUTED_KEY, date('Y-m-d H:i:s'));
            $GLPI_CACHE->set(self::LAST_RUN_KEY, ['seconds' => round($seconds, 1), 'printers' => $printers, 'agents' => $agents]);
            // Une demande faite avant le début de ce calcul est servie par lui ; une demande faite pendant attend la
            // tâche minute (le calcul a pu lire l'état d'avant).
            $requested = self::getRequestedAt();
            if ($requested !== null && strtotime($requested) < (int) floor($started)) {
                $GLPI_CACHE->delete(self::REQUEST_KEY);
            }
        }
        // Seul un calcul lent se note : c'est lui qu'on cherche quand GLPI rame. La durée du dernier est à l'écran.
        if ($seconds >= PluginPrintgestionLogger::SLOW_SECONDS) {
            PluginPrintgestionLogger::duration('collectview', 'Recalcul des vues Sondes et Imprimantes collectées', $started, sprintf('%d imprimante(s), %d agent(s)', $printers, $agents));
        }
        return $printers;
    }

    /**
     * Le calcul, puis le remplacement des deux vues dans une seule transaction : DELETE (jamais TRUNCATE, qui valide
     * la transaction en cours) puis insertion par paquets. Pendant le calcul et jusqu'à la validation, les écrans
     * lisent l'état précédent ; un échec annule tout et le garde.
     *
     * @return int[] [imprimantes rangées, agents rangés]
     */
    private static function doRebuild(?array $analysis): array {
        global $DB;

        // Schéma d'abord, hors transaction : une création de table ou de colonne y validerait tout d'un coup.
        self::ensureTable();
        PluginPrintgestionAgentview::ensureTable();
        // Calcul lourd, TOUTES entités : la table est lue ensuite avec la restriction d'entité native.
        $analysis ??= PluginPrintgestionCollect::analyze(false);
        $agents   = PluginPrintgestionAgentview::prepare($analysis);
        $now      = date('Y-m-d H:i:s');
        $records  = [];
        foreach ($analysis['printers'] as $printer) {
            $records[] = [
                'printers_id'    => (int) $printer['id'],
                'entities_id'    => (int) ($printer['entities_id'] ?? 0),
                'is_recursive'   => (int) ($printer['is_recursive'] ?? 0),
                'state'          => (string) $printer['state'],
                'last_inventory' => $printer['last_inventory'],
                'last_discovery' => $printer['last_discovery'],
                'agents_id'      => (int) ($printer['agents_id'] ?? 0),
                'is_manual'      => (int) ($printer['is_manual'] ?? 0),
                'date_compute'   => $now,
            ];
        }
        $DB->beginTransaction();
        try {
            // Toutes les lignes : depuis GLPI 12, un critère doit être un tableau ou une expression (plus « [1] »).
            $DB->delete(self::getTable(), [new \Glpi\DBAL\QueryExpression('true')]);
            // Par paquets de 500 : 2 500 imprimantes en 5 requêtes.
            PluginPrintgestionSchema::insertBulk(self::getTable(), $records);
            PluginPrintgestionAgentview::replaceRows($agents['records'], $now);
            $DB->commit();
        } catch (Throwable $e) {
            try {
                $DB->rollBack();
            } catch (Throwable $ignored) {
                // Transaction déjà close par l'échec : rien à annuler de plus.
            }
            PluginPrintgestionLogger::error('collectview', 'Recalcul des vues Sondes et Imprimantes collectées annulé : les écrans gardent le calcul précédent.', $e);
            throw $e;
        }
        PluginPrintgestionAgentview::trackVersions($agents['versions']);
        return [count($records), count($agents['records'])];
    }

    /**
     * Date du dernier calcul : celle des lignes, sinon celle du dernier calcul abouti sans aucune ligne (parc sans
     * imprimante) ; null si aucun calcul n'a encore abouti.
     */
    public static function getComputedAt(): ?string {
        global $DB, $GLPI_CACHE;

        self::ensureTable();
        $row = $DB->request(['SELECT' => [new \Glpi\DBAL\QueryExpression('MAX(`date_compute`) AS `last`')], 'FROM' => self::getTable()])->current();
        if (isset($row['last']) && $row['last'] !== null) {
            return (string) $row['last'];
        }
        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::COMPUTED_KEY) : null;
        return (is_string($value) && $value !== '') ? $value : null;
    }

    /** Durée et volume du dernier calcul abouti (['seconds', 'printers', 'agents']), sinon null. */
    public static function getLastRun(): ?array {
        global $GLPI_CACHE;

        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::LAST_RUN_KEY) : null;
        return (is_array($value) && isset($value['seconds'], $value['printers'], $value['agents'])) ? $value : null;
    }

    /** Date du dernier calcul en échec (journal printgestion), sinon null. */
    public static function getFailedAt(): ?string {
        global $GLPI_CACHE;

        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::FAILED_KEY) : null;
        return (is_string($value) && $value !== '') ? $value : null;
    }

    // ── Recalcul demandé, fait hors de la page ─────────────────────────────

    /**
     * La vue est-elle à recalculer ? Jamais calculée, ou calculée il y a plus de STALE_SECONDS. Sans base : testée
     * par la CI.
     */
    public static function isStale(?string $computed, int $now): bool {
        if ($computed === null) {
            return true;
        }
        $stamp = strtotime($computed);
        return $stamp === false || $stamp < $now - self::STALE_SECONDS;
    }

    /**
     * L'écran doit-il lancer le calcul lui-même (relais) ? Oui pour une demande que la tâche minute n'a pas prise
     * (aucun calcul en cours) depuis RELAY_AFTER_SECONDS : la tâche ne passe pas (cron système absent). Sans base.
     */
    public static function isRelayDue(?string $requested, ?string $running, int $now): bool {
        if ($requested === null || $running !== null) {
            return false;
        }
        $stamp = strtotime($requested);
        return $stamp !== false && $stamp <= $now - self::RELAY_AFTER_SECONDS;
    }

    /**
     * Demande un recalcul, fait hors de la page par la tâche minute PrintgestionRebuildAlerts. Une demande déjà en
     * attente garde sa date. La tâche est enregistrée si elle manque (plugin mis à jour par copie).
     */
    public static function requestRebuild(): void {
        global $GLPI_CACHE;

        if (!isset($GLPI_CACHE)) {
            return;
        }
        if (self::getRequestedAt() === null) {
            $GLPI_CACHE->set(self::REQUEST_KEY, date('Y-m-d H:i:s'), DAY_TIMESTAMP);
        }
        $task = new CronTask();
        if (!$task->getFromDBbyName(PluginPrintgestionReminder::class, 'PrintgestionRebuildAlerts')) {
            foreach (PluginPrintgestionReminder::getCronTaskDefinitions() as $definition) {
                if ($definition['name'] === 'PrintgestionRebuildAlerts') {
                    CronTask::register($definition['itemtype'], $definition['name'], $definition['frequency'], $definition['options']);
                }
            }
        }
    }

    /** Écran : vue jamais calculée ou plus vieille que STALE_SECONDS → recalcul demandé, jamais fait dans la page. */
    public static function requestIfStale(): void {
        if (self::getPendingRequest() === null && self::isStale(self::getComputedAt(), time())) {
            self::requestRebuild();
        }
    }

    /** Date de la demande pas encore prise par la tâche, sinon null. */
    public static function getRequestedAt(): ?string {
        global $GLPI_CACHE;

        $value = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::REQUEST_KEY) : null;
        return (is_string($value) && $value !== '') ? $value : null;
    }

    /** Date de la demande en attente ou en cours de calcul, sinon null (affichage, état AJAX). */
    public static function getPendingRequest(): ?string {
        global $GLPI_CACHE;

        $requested = self::getRequestedAt();
        if ($requested !== null || !isset($GLPI_CACHE)) {
            return $requested;
        }
        $value = $GLPI_CACHE->get(self::RUNNING_KEY);
        return (is_string($value) && $value !== '') ? $value : null;
    }

    /** Relais dû maintenant (isRelayDue() sur l'état du cache). */
    public static function needsRelay(): bool {
        global $GLPI_CACHE;

        $running = isset($GLPI_CACHE) ? $GLPI_CACHE->get(self::RUNNING_KEY) : null;
        return self::isRelayDue(self::getRequestedAt(), (is_string($running) && $running !== '') ? $running : null, time());
    }

    /**
     * Tâche minute (et relais de l'écran) : traite la demande en attente. Elle est retirée avant le calcul — une
     * demande posée pendant le calcul attend le passage suivant ; un calcul sauté (verrou pris) la remet, avec sa
     * date d'origine. Un calcul en échec ne la remet pas : l'erreur est au journal, l'écran garde l'état précédent,
     * et la tâche ne rejoue pas le même échec chaque minute.
     *
     * @return ?int imprimantes rangées, null s'il n'y avait rien à faire (ou si un autre calcul tournait déjà)
     */
    public static function processRequest(): ?int {
        global $GLPI_CACHE;

        $requested = self::getRequestedAt();
        if ($requested === null || !isset($GLPI_CACHE)) {
            return null;
        }
        $GLPI_CACHE->set(self::RUNNING_KEY, $requested, HOUR_TIMESTAMP);
        $GLPI_CACHE->delete(self::REQUEST_KEY);
        try {
            $count = self::rebuild();
        } finally {
            $GLPI_CACHE->delete(self::RUNNING_KEY);
        }
        if (self::$last_skipped) {
            // Un autre calcul tenait le verrou : la demande attend le passage suivant (ou ce calcul-là la sert).
            if (self::getRequestedAt() === null) {
                $GLPI_CACHE->set(self::REQUEST_KEY, $requested, DAY_TIMESTAMP);
            }
            return null;
        }
        return $count;
    }

    /** Restriction aux entités de l'utilisateur : celle de l'imprimante, récursivité comprise. */
    private static function getRestriction(): array {
        return getEntitiesRestrictCriteria(self::getTable(), '', '', true);
    }

    /** Nombre d'imprimantes par état, dans les entités de l'utilisateur. */
    public static function getCounts(): array {
        global $DB;

        self::ensureTable();
        $counts = array_fill_keys(array_keys(PluginPrintgestionCollect::getStateLabels()), 0);
        foreach ($DB->request([
            'SELECT'  => ['state', 'COUNT' => 'id AS n'],
            'FROM'    => self::getTable(),
            'WHERE'   => self::getRestriction(),
            'GROUPBY' => ['state'],
        ]) as $row) {
            $counts[(string) $row['state']] = (int) $row['n'];
        }
        return $counts;
    }

    /** Imprimantes de la vue dans les entités de l'utilisateur (analyses de réglage de l'administrateur). */
    public static function getPrinterIds(): array {
        global $DB;

        self::ensureTable();
        $ids = [];
        foreach ($DB->request(['SELECT' => ['printers_id'], 'FROM' => self::getTable(), 'WHERE' => self::getRestriction()]) as $row) {
            $ids[] = (int) $row['printers_id'];
        }
        return $ids;
    }

    /** Prérequis de la collecte lus dans les vues : mêmes clés que Collect::getPrerequisites(). */
    public static function getPrerequisites(): array {
        global $DB;

        self::ensureTable();
        $plugin = new Plugin();
        $day    = date('Y-m-d H:i:s', time() - DAY_TIMESTAMP);
        $week   = date('Y-m-d H:i:s', time() - 7 * DAY_TIMESTAMP);
        $row    = $DB->request([
            'SELECT' => [
                new \Glpi\DBAL\QueryExpression('COUNT(*) AS `printers`'),
                new \Glpi\DBAL\QueryExpression('MAX(`last_inventory`) AS `last`'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`last_inventory` >= ' . $DB::quoteValue($day) . '), 0) AS `d1`'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`last_inventory` >= ' . $DB::quoteValue($week) . '), 0) AS `d7`'),
            ],
            'FROM'   => self::getTable(),
            'WHERE'  => self::getRestriction(),
        ])->current();
        $agents = PluginPrintgestionAgentview::getPrerequisiteCounts();

        return [
            'inventory_enabled'       => (bool) Config::getConfigurationValue('inventory', 'enabled_inventory'),
            'glpiinventory_installed' => $plugin->isInstalled('glpiinventory'),
            'glpiinventory_active'    => $plugin->isActivated('glpiinventory'),
            'printers'                => (int) ($row['printers'] ?? 0),
            'inventoried_24h'         => (int) ($row['d1'] ?? 0),
            'inventoried_7d'          => (int) ($row['d7'] ?? 0),
            'last_inventory'          => isset($row['last']) && $row['last'] !== null ? (string) $row['last'] : null,
            'agents'                  => $agents['agents'],
            'agents_silent'           => $agents['silent'],
            'agents_old'              => $agents['old'],
            'agents_update'           => $agents['update'],
        ];
    }

    // ── Options de recherche des imprimantes ───────────────────────────────

    /** Couleur (Tabler) de chaque état, pour les pastilles et les tuiles. */
    public static function getStateColors(): array {
        return [
            PluginPrintgestionCollect::STATE_NO_INVENTORY => 'secondary',
            PluginPrintgestionCollect::STATE_STALE        => 'red',
            PluginPrintgestionCollect::STATE_NO_LEVEL     => 'orange',
            PluginPrintgestionCollect::STATE_OK           => 'green',
        ];
    }

    /**
     * Colonnes ajoutées aux imprimantes : jointure sur la vue par printers_id.
     *
     * Dans la liste native de GLPI (hook), sous un groupe « Print Gestion » : le moteur préfixe alors chaque en-tête
     * du nom du groupe, comme pour « Composants - Processeur ». Dans la liste du module (rawSearchOptions du type
     * dédié), sans groupe : les options prennent place sous « Caractéristiques » et l'en-tête reste nu.
     * `searchequalsonfield` : sans lui, « égal » sur une table jointe compare son `id`, pas la colonne.
     */
    public static function getOptionsForPrinters(bool $with_group = true): array {
        self::ensureTable();
        $table   = self::getTable();
        $join    = ['jointype' => 'child'];
        $options = [
            ['id' => self::OPTION_STATE, 'table' => $table, 'field' => 'state', 'name' => __('État de la collecte', 'printgestion'),
             'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_INVENTORY, 'table' => $table, 'field' => 'last_inventory', 'name' => __('Dernier inventaire SNMP', 'printgestion'),
             'datatype' => 'datetime', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_DISCOVERY, 'table' => $table, 'field' => 'last_discovery', 'name' => __('Dernière découverte réseau', 'printgestion'),
             'datatype' => 'datetime', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
            ['id' => self::OPTION_AGENT, 'table' => Agent::getTable(), 'field' => 'name', 'name' => __('Sonde', 'printgestion'),
             'datatype' => 'dropdown', 'massiveaction' => false,
             'joinparams' => ['beforejoin' => ['table' => $table, 'joinparams' => $join]]],
            ['id' => self::OPTION_MANUAL, 'table' => $table, 'field' => 'is_manual', 'name' => __('Relevé manuel', 'printgestion'),
             'datatype' => 'bool', 'searchequalsonfield' => true, 'joinparams' => $join, 'massiveaction' => false],
        ];
        return $with_group ? array_merge([['id' => 'printgestion', 'name' => 'Print Gestion']], $options) : $options;
    }

    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'state') {
            $state = (string) ($values[$field] ?? '');
            if ($state === '') {
                // Imprimante absente de la vue : pas encore calculée.
                return "<span class='text-muted'>—</span>";
            }
            $labels = PluginPrintgestionCollect::getStateLabels();
            $colors = self::getStateColors();
            return "<span class='badge bg-" . ($colors[$state] ?? 'secondary') . "-lt'>"
                . htmlspecialchars($labels[$state] ?? $state, ENT_QUOTES, 'UTF-8') . "</span>";
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'state') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray($name, PluginPrintgestionCollect::getStateLabels(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** Liste des imprimantes collectées filtrée sur un état (tuiles, liens). */
    public static function getStateURL(string $state): string {
        return PluginPrintgestionPrintercollect::getSearchURL() . '?' . http_build_query([
            'criteria' => [['field' => self::OPTION_STATE, 'searchtype' => 'equals', 'value' => $state]],
            'reset'    => 'reset',
        ]);
    }

    // ── Onglets « Sondes » et « Imprimantes collectées » ────────────────────

    /**
     * POST « Recalculer maintenant » : droit Déploiement en modification. Le recalcul des deux vues est demandé, pas
     * fait dans la page : la tâche minute le fait, l'écran l'annonce et se recharge seul quand il est fini.
     */
    public static function processRecompute(string $back): void {
        // Jeton CSRF déjà validé par CheckCsrfListener avant le fichier appelant.
        Session::checkRight(self::$rightname, UPDATE);
        if (!isset($_POST['recompute_views'])) {
            throw new \Glpi\Exception\Http\NotFoundHttpException();
        }
        self::requestRebuild();
        PluginPrintgestionLogger::info('collectview', sprintf('Recalcul des vues Sondes et Imprimantes collectées demandé par %s.', getUserName((int) Session::getLoginUserID())));
        Session::addMessageAfterRedirect(
            htmlspecialchars(__('Recalcul demandé : il tourne en arrière-plan, l\'écran se met à jour tout seul quand il est fini.', 'printgestion'), ENT_QUOTES, 'UTF-8'),
            false,
            INFO
        );
        Html::redirect($back);
    }

    /** Adresse d'une partie de la page « Imprimantes collectées » ou « Sondes » ; vide : la liste. */
    private static function getPartURL(string $vue, string $part = ''): string {
        $page = $vue === 'imprimantes' ? PluginPrintgestionPrintercollect::getSearchURL() : PluginPrintgestionSonde::getSearchURL();
        return $page . ($part !== '' ? '?onglet=' . $part : '');
    }

    /** Retour du bouton « Recalculer maintenant » : la partie « Recalcul » de la même page. */
    public static function getRecomputeURL(string $vue): string {
        return self::getPartURL($vue, 'recalcul');
    }

    /**
     * Menu des pages « Imprimantes collectées » et « Sondes ». Libellés courts : le menu ne prend au tableau que la
     * largeur qu'il lui faut. « Santé » : administrateur ; « Recalcul » : droit Déploiement en modification.
     */
    private static function getSideItems(string $vue): array {
        $fresh = self::getFreshness();
        $items = ['liste' => ['label' => __('Liste', 'printgestion'), 'icon' => 'ti ti-list', 'url' => self::getPartURL($vue)]];
        if ($vue === 'imprimantes') {
            $items['modeles'] = ['label' => __('Par modèle', 'printgestion'), 'icon' => 'ti ti-table', 'url' => PLUGIN_PRINTGESTION_WEBDIR . '/front/collect.php?report=models', 'title' => __('Ce que remonte chaque modèle', 'printgestion')];
            $items['exclues'] = ['label' => __('Exclues', 'printgestion'), 'icon' => 'ti ti-eye-off', 'url' => PluginPrintgestionPrinterexclusion::getPageURL(), 'title' => __('Imprimantes exclues', 'printgestion'), 'count' => PluginPrintgestionPrinterexclusion::countForSession()];
            if (PluginPrintgestionUi::isAdmin()) {
                [$level]        = PluginPrintgestionCollect::getPrerequisitesState(self::getPrerequisites());
                $items['sante'] = ['label' => __('Santé', 'printgestion'), 'icon' => 'ti ti-heartbeat', 'url' => self::getPartURL($vue, 'sante'), 'title' => __('Prérequis et contrôles de la collecte', 'printgestion'), 'level' => $level === 'ok' ? '' : $level];
            }
        }
        if (Session::haveRight(self::$rightname, UPDATE)) {
            $items['recalcul'] = ['label' => __('Recalcul', 'printgestion'), 'icon' => 'ti ti-refresh', 'url' => self::getPartURL($vue, 'recalcul'), 'title' => __('Date de l\'état affiché, recalcul', 'printgestion'), 'level' => $fresh['level'] === 'warning' ? 'warning' : ''];
        }
        return $items;
    }

    /** Une partie servie par une autre page (modèles, exclues) : son contenu dans le menu des imprimantes collectées. */
    public static function showInPrintersMenu(string $active, callable $content): void {
        PluginPrintgestionUi::sideStart(self::getSideItems('imprimantes'), $active);
        $content();
        PluginPrintgestionUi::sideEnd();
    }

    /**
     * L'un des deux onglets du module : « sondes » (Agents de GLPI, colonnes du plugin) ou « imprimantes » (état de la
     * collecte), et la partie demandée : la liste (tuiles, liste native), la santé (prérequis, analyses) ou le recalcul.
     * Une liste native par page — c'est ce que le moteur de recherche sait faire.
     */
    public static function showPage(string $vue, string $part = ''): void {
        $items = self::getSideItems($vue);
        $part  = in_array($part, ['sante', 'recalcul'], true) && isset($items[$part]) ? $part : 'liste';
        PluginPrintgestionUi::sideStart($items, $part);
        match ($part) {
            'sante'    => self::showHealth(),
            'recalcul' => self::showRecompute($vue),
            default    => self::showListPart($vue),
        };
        PluginPrintgestionUi::sideEnd();
        if (self::getPendingRequest() !== null) {
            self::renderPendingScript();
        }
    }

    /** Partie « Santé » : les prérequis de la collecte et les analyses de réglage de l'administrateur. */
    private static function showHealth(): void {
        PluginPrintgestionCollect::showPrerequisitesLine(self::getPrerequisites());
        echo "<div class='px-3 pb-2'>";
        PluginPrintgestionCollect::showAdminAnalyses(self::getPrinterIds());
        echo "</div>";
    }

    /**
     * Où en est le calcul des deux vues (elles sont calculées ensemble, hors de la page) : 'level' ok|busy|warning,
     * 'text' la phrase à montrer, 'failed' le dernier échec s'il est plus récent que le dernier calcul.
     */
    private static function getFreshness(): array {
        $computed = self::getComputedAt();
        $pending  = self::getPendingRequest();
        $waiting  = self::getRequestedAt(); // pas encore pris (ni tâche ni relais)
        $late     = $waiting !== null && strtotime($waiting) < time() - self::REQUEST_LATE_SECONDS;
        $failed   = self::getFailedAt();
        $failed   = $failed !== null && ($computed === null || strtotime($failed) > strtotime($computed))
            ? sprintf(__('Dernier recalcul en échec le %s : l\'état précédent reste affiché (journal printgestion).', 'printgestion'), Html::convDateTime($failed)) : '';
        if ($pending === null) {
            $text = $computed !== null ? sprintf(__('État calculé le %s', 'printgestion'), Html::convDateTime($computed)) : __('État pas encore calculé', 'printgestion');
        } elseif ($late) {
            $text = sprintf(__('Recalcul demandé le %s, toujours en attente : la tâche « PrintgestionRebuildAlerts » ne passe pas (Configuration → Actions automatiques).', 'printgestion'), Html::convDateTime($pending));
        } elseif ($computed === null) {
            $text = sprintf(__('Premier calcul en cours (demandé le %s)…', 'printgestion'), Html::convDateTime($pending));
        } else {
            $text = sprintf(__('Recalcul en cours (demandé le %1$s)… État du %2$s affiché.', 'printgestion'), Html::convDateTime($pending), Html::convDateTime($computed));
        }
        // Orange et non rouge : l'écran reste juste, il montre seulement un état plus ancien.
        return ['level' => $late || ($pending === null && $failed !== '') ? 'warning' : ($pending !== null ? 'busy' : 'ok'), 'text' => $text, 'failed' => $failed];
    }

    /** Le coin de la liste : une horloge discrète, un rond qui tourne pendant un recalcul ; le détail est dans la bulle. */
    private static function freshnessMark(string $vue): string {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $fresh = self::getFreshness();
        $title = $esc(trim($fresh['text'] . ' ' . $fresh['failed']));
        $icon  = match ($fresh['level']) {
            'busy'    => "<span class='spinner-border spinner-border-sm text-primary' role='status'></span>",
            'warning' => "<i class='ti ti-alert-triangle text-warning'></i>",
            default   => "<i class='ti ti-clock text-muted'></i>",
        };
        $attrs = " id='pg-collect-fresh' data-bs-toggle='tooltip' title='{$title}' aria-label='{$title}'";
        return Session::haveRight(self::$rightname, UPDATE)
            ? "<a class='btn btn-sm btn-ghost-secondary btn-icon' href='" . $esc(self::getRecomputeURL($vue)) . "'{$attrs}>{$icon}</a>"
            : "<span{$attrs}>{$icon}</span>";
    }

    /** Partie « Recalcul » : la date de l'état affiché, le dernier calcul, et « Recalculer maintenant ». */
    private static function showRecompute(string $vue): void {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $fresh    = self::getFreshness();
        $last_run = self::getLastRun();
        $busy     = self::getPendingRequest() !== null;
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Recalcul', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<p class='mb-2'>" . match ($fresh['level']) {
            'busy'    => "<span class='spinner-border spinner-border-sm text-primary me-2'></span>",
            'warning' => "<i class='ti ti-alert-triangle text-warning me-2'></i>",
            default   => "<i class='ti ti-circle-check text-success me-2'></i>",
        } . $esc($fresh['text']) . "</p>";
        if ($fresh['failed'] !== '') {
            echo "<p class='mb-2'><i class='ti ti-alert-triangle text-warning me-2'></i>" . $esc($fresh['failed']) . "</p>";
        }
        if (!$busy && $last_run !== null) {
            echo "<p class='text-muted small mb-2'>" . $esc(sprintf(
                __('Dernier calcul : %1$s s pour %2$d imprimante(s) et %3$d agent(s).', 'printgestion'),
                Html::formatNumber((float) $last_run['seconds'], false, 1),
                (int) $last_run['printers'],
                (int) $last_run['agents']
            )) . PluginPrintgestionUi::hint(__('Détail : journal printgestion et journaux des actions automatiques PrintgestionCheckAlerts et PrintgestionRebuildAlerts.', 'printgestion')) . "</p>";
        }
        echo "<p class='text-muted small'>" . $esc(__('Les sondes et les imprimantes sont recalculées ensemble, toutes les heures. Ce bouton le fait tout de suite, en arrière-plan : la page se met à jour toute seule.', 'printgestion')) . "</p>";
        echo "<form method='post' action='" . $esc(self::getPartURL($vue)) . "'><button type='submit' name='recompute_views' value='1' class='btn btn-primary'" . ($busy ? ' disabled' : '') . ">"
            . "<i class='ti ti-refresh me-1'></i>" . $esc(__('Recalculer maintenant', 'printgestion')) . "</button>";
        Html::closeForm();
        echo "</div></div>";
    }

    /** Partie « Liste » : les tuiles (chacune ouvre la liste filtrée) et la liste native. */
    private static function showListPart(string $vue): void {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $admin    = PluginPrintgestionUi::isAdmin();
        $silent   = PluginPrintgestionCollect::getSilentDays();
        $printers = $vue === 'imprimantes';
        $corner   = self::freshnessMark($vue) . PluginPrintgestionUi::infoButton($printers ? __('Imprimantes collectées', 'printgestion') : __('Sondes', 'printgestion'), $admin
            ? "<p>" . $esc(__('Sonde : agent qui porte le script de sonde, qui collecte au moins une imprimante, ou qu\'un raccordement utilise. Imprimante collectée : ce que l\'inventaire GLPI reçoit réellement, avant tout calcul d\'alerte.', 'printgestion')) . "</p>"
                . "<p>" . $esc(sprintf(__('Date de référence : dernier inventaire réseau (SNMP) du journal d\'import GLPI ; une simple découverte réseau ne compte pas. Muette : aucun inventaire depuis plus de %d jour(s) (Configuration → Print Gestion). L\'état est recalculé toutes les heures et sur demande, en arrière-plan : l\'écran montre le dernier calcul et se met à jour tout seul.', 'printgestion'), $silent)) . "</p>"
                . "<p class='mb-0'>" . $esc(__('Les mêmes colonnes existent dans Administration → Agents et Parc → Imprimantes : c\'est là que se font les actions massives natives sur ces objets, avec leurs droits.', 'printgestion')) . "</p>"
            : '');

        // ── Tuiles : chacune ouvre la liste filtrée ──
        if ($printers) {
            $counts = self::getCounts();
            $colors = self::getStateColors();
            $icons  = [
                PluginPrintgestionCollect::STATE_NO_INVENTORY => 'ti ti-help-circle',
                PluginPrintgestionCollect::STATE_STALE        => 'ti ti-wifi-off',
                PluginPrintgestionCollect::STATE_NO_LEVEL     => 'ti ti-droplet-off',
                PluginPrintgestionCollect::STATE_OK           => 'ti ti-check',
            ];
            $tiles = [];
            foreach (PluginPrintgestionCollect::getStateLabels() as $state => $label) {
                $tiles[] = [
                    'count' => $counts[$state],
                    'label' => $label,
                    'icon'  => $icons[$state],
                    'color' => $colors[$state],
                    'url'   => self::getStateURL($state),
                ];
            }
            PluginPrintgestionUi::statsBar($tiles, 'printgestionCollectStatsBar', $corner);
            // Prérequis : ici, seulement quand quelque chose manque ; le reste est dans « Santé ».
            if (PluginPrintgestionCollect::getPrerequisitesState(self::getPrerequisites())[0] !== 'ok') {
                PluginPrintgestionCollect::showPrerequisitesLine(self::getPrerequisites());
            }
        } else {
            $agents = PluginPrintgestionAgentview::getCounts();
            $tiles  = [
                // 1.0.3 : sondes en erreur (installation, script, agent, mise à jour, relevé), en premier.
                [
                    'count'   => $agents['errors'],
                    'label'   => __('Erreur rencontrée', 'printgestion'),
                    'tooltip' => __('Sondes dont l\'installation, le script, GLPI Agent, la mise à jour ou le relevé d\'état a rencontré une erreur', 'printgestion'),
                    'icon'    => 'ti ti-alert-octagon',
                    'color'   => $agents['errors'] > 0 ? 'red' : 'green',
                    'url'     => PluginPrintgestionAgentview::getListURL([PluginPrintgestionAgentview::OPTION_ERRORS => 1]),
                ],
                [
                    'count'   => $agents['silent'],
                    'label'   => __('Sondes sans contact', 'printgestion'),
                    'tooltip' => sprintf(__('Sondes sans contact depuis plus de %d jours', 'printgestion'), $silent),
                    'icon'    => 'ti ti-wifi-off',
                    'color'   => $agents['silent'] > 0 ? 'red' : 'green',
                    'url'     => PluginPrintgestionAgentview::getListURL([PluginPrintgestionAgentview::OPTION_SILENT => 1]),
                ],
                [
                    'count' => $agents['update'],
                    'label' => __('À mettre à jour', 'printgestion'),
                    'icon'  => 'ti ti-refresh',
                    'color' => $agents['update'] > 0 ? 'orange' : 'green',
                    'url'   => PluginPrintgestionAgentview::getListURL([PluginPrintgestionAgentview::OPTION_COMPLIANCE => 'update']),
                ],
            ];
            if ($admin && $agents['ahead'] > 0) {
                // Plus récentes que ce que le serveur distribue : après un retour arrière de la version du parc.
                $tiles[] = [
                    'count' => $agents['ahead'],
                    'label' => __('Plus récentes que le parc', 'printgestion'),
                    'icon'  => 'ti ti-arrow-up',
                    'color' => 'blue',
                    'url'   => PluginPrintgestionAgentview::getListURL([PluginPrintgestionAgentview::OPTION_COMPLIANCE => 'ahead']),
                ];
            }
            if ($admin) {
                $latest  = PluginPrintgestionAgentsetting::getLatestVersion();
                $tiles[] = [
                    'count'   => $latest['version'],
                    'label'   => __('Dernière version connue', 'printgestion'),
                    'tooltip' => sprintf(__('Dernière version connue de GLPI Agent (%s)', 'printgestion'), PluginPrintgestionAgentsetting::getLatestSourceLabel($latest)),
                    'icon'    => 'ti ti-package',
                    'color'   => 'secondary',
                ];
            }
            PluginPrintgestionUi::statsBar($tiles, 'printgestionSondesStatsBar', $corner);
        }

        if ($printers) {
            self::showPrintersList($admin);
        } else {
            self::showProbesList($admin);
        }
    }

    /**
     * Recalcul en arrière-plan : l'écran interroge son état toutes les 15 s et se recharge quand il est fini — sauf
     * fenêtre ouverte (rechargement à sa fermeture). Relais : si la tâche minute n'a pas pris la demande au bout de
     * RELAY_AFTER_SECONDS (cron système absent), l'écran lance le calcul une fois, dans une requête à part, sans
     * attendre sa réponse ; le verrou du serveur empêche deux calculs.
     */
    private static function renderPendingScript(): void {
        echo "<script>(function () {
  var statusUrl = " . json_encode(PLUGIN_PRINTGESTION_WEBDIR . '/ajax/collect_status.php', JSON_UNESCAPED_SLASHES) . ";
  var relayUrl = " . json_encode(PLUGIN_PRINTGESTION_WEBDIR . '/ajax/collect_rebuild.php', JSON_UNESCAPED_SLASHES) . ";
  var relayed = false;
  var reloadWhenFree = function () {
    if (document.querySelector('.modal.show')) {
      document.addEventListener('hidden.bs.modal', function () { window.location.reload(); }, { once: true });
      return;
    }
    window.location.reload();
  };
  var poll = function () {
    fetch(statusUrl, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (!data || data.ok !== true) { return; }
        if (data.pending === null) { clearInterval(timer); reloadWhenFree(); return; }
        if (data.relay === true && !relayed) {
          relayed = true;
          fetch(relayUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .catch(function () { /* la tâche minute reste le chemin normal */ });
        }
      })
      .catch(function () { /* état indisponible : nouvel essai au tour suivant */ });
  };
  var timer = setInterval(poll, 15000);
  poll();
})();</script>";
    }

    /** Sondes : liste native des Agents (type dédié PluginPrintgestionSonde), colonnes du plugin, clic droit. */
    private static function showProbesList(bool $admin): void {
        $itemtype = PluginPrintgestionSonde::class;
        $params   = Search::manageParams($itemtype, $_GET);
        $params['target'] = PluginPrintgestionSonde::getSearchURL();
        // Nom, entité, dernier contact, sans contact, imprimantes collectées, dernier inventaire réseau ; les
        // versions et la mise à jour déclarée pour l'administrateur (absentes, pas cachées).
        // 1.0.3 : « Dernière vérification » (le compte rendu du script de sonde) remplace « Mise à jour automatique
        // déclarée », qui disait seulement ce que l'installation avait posé ce jour-là.
        // 1.0.3 : « Erreurs de la sonde » à côté, distincte de la conformité de version.
        // 1.0.5 : « Script de sonde », celui du PC est-il celui du serveur ?
        $forced = [1, 2, 4, PluginPrintgestionAgentview::OPTION_SILENT, PluginPrintgestionAgentview::OPTION_PRINTERS, PluginPrintgestionAgentview::OPTION_INVENTORY, PluginPrintgestionAgentview::OPTION_CHECK, PluginPrintgestionAgentview::OPTION_SCRIPT, PluginPrintgestionAgentview::OPTION_ERRORS];
        if ($admin) {
            $forced = array_merge($forced, [8, PluginPrintgestionAgentview::OPTION_COMPLIANCE]);
        }
        echo "<div class='search_page row'><div class='col search-container' data-glpi-search-container>";
        // forcetoview (et non forcedisplay) : GLPI le garde quand le tableau se recharge (tri, filtre, page).
        $params['forcetoview'] = $forced;
        Search::showList($itemtype, $params);
        echo "</div></div>";
        PluginPrintgestionContextmenu::render($itemtype);
    }

    /** Imprimantes : liste native des Imprimantes (type dédié PluginPrintgestionPrintercollect), état de la collecte. */
    private static function showPrintersList(bool $admin): void {
        $itemtype = PluginPrintgestionPrintercollect::class;
        $params   = Search::manageParams($itemtype, $_GET);
        $params['target']             = PluginPrintgestionPrintercollect::getSearchURL();
        $params['showmassiveactions'] = false;
        // Nom, entité, état, dernier inventaire SNMP ; découverte et sonde pour l'administrateur.
        $forced = [1, 80, self::OPTION_STATE, self::OPTION_INVENTORY, self::OPTION_MANUAL];
        if ($admin) {
            $forced = array_merge($forced, [self::OPTION_DISCOVERY, self::OPTION_AGENT]);
        }
        echo "<div class='search_page row'><div class='col search-container' data-glpi-search-container>";
        // forcetoview (et non forcedisplay) : GLPI le garde quand le tableau se recharge (tri, filtre, page).
        $params['forcetoview'] = $forced;
        Search::showList($itemtype, $params);
        echo "</div></div>";
        PluginPrintgestionContextmenu::render($itemtype);
    }
}
