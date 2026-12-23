<?php
/**
 * PluginPrintgestionAgentalert — alertes « sonde muette » (module Collecte SNMP / Déploiement Agent, phase 5).
 *
 * Deux cas, qui n'ont pas la même cause :
 *   - agent_silent   : la sonde ne contacte plus GLPI (glpi_agents.last_contact plus ancien que silent_days jours) ;
 *   - printer_silent : l'imprimante ne remonte plus alors qu'une sonde qui la collecte contacte GLPI : aucun
 *                      inventaire réseau depuis silent_days jours, jamais inventoriée (connue depuis plus de
 *                      silent_days jours) ou inventaire à jour sans niveau lisible. Tant que toutes ses sondes
 *                      sont muettes, l'alerte de sonde suffit : l'alerte d'imprimante n'est ni ouverte ni fermée.
 * Date de référence d'une imprimante : dernier inventaire réseau du journal d'import GLPI et des tâches GLPI
 * Inventory (PluginPrintgestionCollect::getImportDates()), jamais last_inventory_update, qu'une découverte fait
 * avancer sans relire les niveaux. Les lignes de niveaux (glpi_printers_cartridgeinfos) ne changent de date que
 * si leur valeur change : elles ne prouvent pas une lecture récente.
 * Sonde : agent qui gère l'inventaire réseau (installé avec feat_NETINV) ou qui collecte au moins une
 * imprimante. Les agents des postes de travail ne sont jamais signalés.
 *
 * Délai : silent_days de la configuration du plugin, pas le délai natif « Agent cleanup », partagé avec les
 * actions natives destructrices (l'action par défaut supprime l'agent, et donc l'acteur de ses tâches).
 * 1.0.3 : probe_error — une sonde en « Erreur rencontrée » (PluginPrintgestionProbeevent) depuis plus de N heures
 * (réglage, deux par défaut), une alerte par sonde : son agent, ou sa clé quand GLPI ne l'a pas encore rattachée à un
 * agent (printers_id porte alors l'identifiant de la clé). Ouverte et fermée par la tâche des raccordements (toutes les
 * dix minutes), pas par la tâche quotidienne : une sonde en panne se dit le jour même.
 * Une alerte ouverte par épisode (index unique sur les alertes ouvertes), notifiée une fois, fermée au retour ;
 * jamais supprimée. Tâche automatique quotidienne PrintgestionSilentProbes. Notifications natives
 * (NotificationTarget, file d'attente) : réglages dans Configuration > Inventaire > Agent cleanup (hook
 * STALE_AGENT_CONFIG), modèles et destinataires dans Configuration > Notifications.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionAgentalert extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    const TYPE_AGENT   = 'agent_silent';
    const TYPE_PRINTER = 'printer_silent';
    const TYPE_PROBE   = 'probe_error';

    const REASON_NO_CONTACT = 'no_contact';

    /** Réglages ajoutés à Configuration > Inventaire > Agent cleanup (préfixe « _ » : enregistrés par le cœur). */
    const CONF_NOTIFY_AGENTS   = '_printgestion_notify_silent_agents';
    const CONF_NOTIFY_PRINTERS = '_printgestion_notify_silent_printers';
    const CONF_NOTIFY_PROBES   = '_printgestion_notify_probe_errors';
    const CONF_PROBE_HOURS     = '_printgestion_probe_error_hours';

    /** Délai par défaut avant de prévenir d'une sonde en erreur (heures) : une coupure passagère se referme seule. */
    const DEFAULT_PROBE_HOURS = 2;

    /** Délais proposés (heures). */
    const PROBE_HOURS_CHOICES = [0, 1, 2, 4, 8, 24];

    /**
     * Couverture des sondes : calculée par la tâche planifiée (préchauffage, preheatCoverage()), jamais pendant la
     * vague des sondes. La dernière copie est gardée longtemps et servie à tous, même pendant un calcul.
     * COVERAGE_CACHE_TTL : âge auquel la tâche la recalcule (secondes).
     */
    const COVERAGE_CACHE_KEY = 'printgestion_probe_coverage';
    const COVERAGE_CACHE_TTL = 600;

    /** Durée de conservation de la dernière copie dans le cache GLPI (7 jours) : elle sert de secours. */
    const COVERAGE_KEEP = 604800;

    /**
     * Au-delà de cet âge (20 min, deux passages manqués de la tâche), la copie reste servie, mais une requête la
     * recalcule si personne d'autre ne le fait (verrou libre) : filet de sécurité quand la tâche ne tourne pas. Pas plus
     * long : une plage ou une tâche modifiée dans les écrans de GLPI Inventory n'invalide pas la couverture.
     */
    const COVERAGE_MAX_AGE = 1200;

    /**
     * Génération du cache : changée par invalidateCoverageCache(). Une copie d'une autre génération est périmée : la
     * tâche de chaque minute la recalcule, et l'écran d'un technicien la recalcule tout de suite (verrou libre).
     */
    const COVERAGE_GENERATION_KEY = 'printgestion_probe_coverage_generation';

    /** Verrou du calcul (Logger::lock()), et attente maximale quand aucune copie n'existe encore (secondes). */
    const COVERAGE_LOCK      = 'probe_coverage';
    const COVERAGE_LOCK_WAIT = 20;

    /** Que faire d'une copie (coverageDecision()). */
    const COVERAGE_SERVE   = 'serve';
    const COVERAGE_REFRESH = 'refresh';
    const COVERAGE_COMPUTE = 'compute';

    /** Couverture calculée une fois par requête (la tâche native appelle l'action pour chaque agent). */
    private static ?array $coverage = null;

    /** Avec $coverage : imprimantes des entités filles, lues par le script seulement (Agentsetting::computeCoverage()). */
    private static array $below = [];

    /** Vrai si $coverage est vide faute de calcul (en cours ailleurs, aucune copie) : « inconnue », pas « aucune ». */
    private static bool $unknown = false;

    static function getTypeName($nb = 0) {
        return _n('Alerte de sonde', 'Alertes de sondes', $nb, 'printgestion');
    }

    public static function getReasonLabels(): array {
        return [
            self::REASON_NO_CONTACT                       => __('Sonde sans contact', 'printgestion'),
            self::TYPE_PROBE                              => __('Erreur rencontrée sur la sonde', 'printgestion'),
            PluginPrintgestionCollect::STATE_STALE        => __('Aucun inventaire réseau récent', 'printgestion'),
            PluginPrintgestionCollect::STATE_NO_INVENTORY => __('Jamais inventoriée en SNMP', 'printgestion'),
            PluginPrintgestionCollect::STATE_NO_LEVEL     => __('Aucun niveau de consommable lisible', 'printgestion'),
        ];
    }

    private static function now(): string {
        return $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
    }

    private static function getCutoff(): string {
        return date('Y-m-d H:i:s', time() - PluginPrintgestionCollect::getSilentDays() * DAY_TIMESTAMP);
    }

    /** @param bool $use_cache true : dernière copie calculée (écrans, cartes, sondes) ; false : calcul à jour. */
    private static function getCoverage(bool $use_cache = false): array {
        if (self::$coverage !== null) {
            return self::$coverage;
        }
        if ($use_cache) {
            return self::$coverage = self::serveCoverage();
        }
        return self::$coverage = self::computeAndStoreCoverage();
    }

    /**
     * Couverture des sondes (PluginPrintgestionAgentsetting::getCoverage()) : la dernière copie calculée, tenue à jour
     * par la tâche de chaque minute (preheatCoverage(), toutes les COVERAGE_CACHE_TTL secondes). Une requête ne la
     * calcule que si aucune copie n'existe, ou si elle a plus de COVERAGE_MAX_AGE secondes ; l'écran d'un technicien
     * aussi après un changement (invalidateCoverageCache()). Un seul calcul à la fois : les autres servent la copie.
     *
     * @return array agents_id => [printers_id => true]
     */
    public static function getCachedCoverage(): array {
        return self::getCoverage(true);
    }

    /**
     * Imprimantes que le script de cette sonde lit lui-même (état, erreurs, consommables, tests à distance) : celles de
     * sa couverture, et celles des entités filles de ses plages que personne ne relève. GLPI Inventory n'inventorie pas
     * ces dernières ; le script, lui, n'a besoin que de leur adresse.
     *
     * @return array printers_id => true
     */
    public static function getScriptPrinters(int $agents_id): array {
        $coverage = self::getCachedCoverage();
        return ($coverage[$agents_id] ?? []) + (self::$below[$agents_id] ?? []);
    }

    /** La couverture servie à cette requête est-elle inconnue (calcul en cours ailleurs, aucune copie), et non vide ? */
    public static function isCoverageUnknown(): bool {
        self::getCachedCoverage();
        return self::$unknown;
    }

    /** Couverture et imprimantes des entités filles réunies : ce que surveillent les alertes « imprimante muette ». */
    private static function withBelow(array $coverage): array {
        foreach (self::$below as $agents_id => $printers) {
            $coverage[$agents_id] = ($coverage[$agents_id] ?? []) + $printers;
        }
        return $coverage;
    }

    /** Copie gardée servie à cette requête, avec ses imprimantes des entités filles. */
    private static function take(array $entry): array {
        self::$below   = $entry['below'];
        self::$unknown = false;
        return $entry['coverage'];
    }

    /**
     * Calcul à jour, qui remplace la copie gardée — sauf par une copie plus récente, ou d'une génération dépassée par une
     * de la génération courante. Pour ce qui décide (tâche quotidienne des alertes) : jamais d'attente, un calcul déjà en
     * cours n'empêche pas celui-ci.
     *
     * @return array agents_id => [printers_id => true]
     */
    public static function computeAndStoreCoverage(): array {
        $locked = PluginPrintgestionLogger::lock(self::COVERAGE_LOCK);
        try {
            return self::computeLocked();
        } finally {
            if ($locked) {
                PluginPrintgestionLogger::releaseLock(self::COVERAGE_LOCK);
            }
        }
    }

    /**
     * Après un changement de ce qui fait la couverture (plages IP, jobs GLPI Inventory, imprimante rattachée à une autre
     * entité) : la copie gardée devient périmée. Elle reste servie aux sondes jusqu'au calcul suivant (tâche de chaque
     * minute) ; l'écran suivant d'un technicien la recalcule.
     */
    public static function invalidateCoverageCache(): void {
        global $GLPI_CACHE;

        self::$coverage = null;
        $GLPI_CACHE->set(self::COVERAGE_GENERATION_KEY, bin2hex(random_bytes(8)));
    }

    /**
     * Préchauffage, par la tâche de chaque minute (PrintgestionRebuildAlerts) : recalcule la couverture quand la copie a
     * COVERAGE_CACHE_TTL secondes ou plus, qu'elle a été invalidée, ou qu'elle manque. Rien si un calcul est déjà en
     * cours ailleurs.
     *
     * @return ?int nombre de sondes de la couverture recalculée ; null si rien n'était à faire
     */
    public static function preheatCoverage(): ?int {
        $entry = self::readCoverageEntry();
        if ($entry !== null && $entry['generation'] === self::getCoverageGeneration()
            && time() - $entry['computed_at'] < self::COVERAGE_CACHE_TTL && time() >= $entry['computed_at']) {
            return null;
        }
        if (!PluginPrintgestionLogger::lock(self::COVERAGE_LOCK)) {
            return null;
        }
        try {
            $coverage = self::computeLocked();
        } finally {
            PluginPrintgestionLogger::releaseLock(self::COVERAGE_LOCK);
        }
        self::$coverage = null;
        return count($coverage);
    }

    /**
     * Ce qu'une requête fait de la copie gardée, sans cache ni base : la servir, la recalculer d'abord si personne ne le
     * fait déjà (trop vieille, ou invalidée et demandée par un technicien), ou la calculer (aucune copie).
     *
     * @param ?array $entry       copie gardée (readCoverageEntry()) ou null
     * @param bool   $interactive requête d'un utilisateur connecté (écran) ; faux pour une sonde (sans session)
     */
    public static function coverageDecision(?array $entry, string $generation, int $now, bool $interactive): string {
        if ($entry === null) {
            return self::COVERAGE_COMPUTE;
        }
        $age = $now - (int) $entry['computed_at'];
        if ($age >= self::COVERAGE_MAX_AGE || $age < -self::COVERAGE_CACHE_TTL) {
            return self::COVERAGE_REFRESH;
        }
        if ($interactive && (string) $entry['generation'] !== $generation) {
            return self::COVERAGE_REFRESH;
        }
        return self::COVERAGE_SERVE;
    }

    /**
     * Une copie calculée peut-elle remplacer celle qui est gardée ? Jamais par un calcul commencé avant elle, ni par un
     * calcul d'une génération dépassée quand la copie gardée est de la génération courante. Un calcul invalidé pendant
     * qu'il tournait est gardé quand même (comme copie périmée) s'il est plus récent : mieux que rien pour les sondes.
     */
    public static function shouldStoreCoverage(?array $current, string $current_generation, string $computed_generation, int $started): bool {
        if ($current === null) {
            return true;
        }
        if ((int) $current['computed_at'] > $started) {
            return false;
        }
        return !($computed_generation !== $current_generation && (string) $current['generation'] === $current_generation);
    }

    private static function getCoverageGeneration(): string {
        global $GLPI_CACHE;

        return (string) ($GLPI_CACHE->get(self::COVERAGE_GENERATION_KEY) ?? '');
    }

    /**
     * Copie gardée : ['generation' => string, 'coverage' => array, 'below' => array, 'computed_at' => int (début du
     * calcul)], null si absente ou illisible. Une copie de l'ancien format (sans date) compte comme très ancienne.
     */
    private static function readCoverageEntry(): ?array {
        global $GLPI_CACHE;

        try {
            $cached = $GLPI_CACHE->get(self::COVERAGE_CACHE_KEY);
        } catch (Throwable $e) {
            return null;
        }
        if (!is_array($cached) || !isset($cached['coverage']) || !is_array($cached['coverage'])) {
            return null;
        }
        return [
            'generation'  => (string) ($cached['generation'] ?? ''),
            'coverage'    => $cached['coverage'],
            'below'       => is_array($cached['below'] ?? null) ? $cached['below'] : [],
            'computed_at' => (int) ($cached['computed_at'] ?? 0),
        ];
    }

    /** Calcul sous le verrou déjà pris (ou sans verrou : computeAndStoreCoverage()), puis copie gardée si elle le mérite. */
    private static function computeLocked(): array {
        global $GLPI_CACHE;

        $generation = self::getCoverageGeneration();
        $started    = time();
        $below      = [];
        $coverage   = PluginPrintgestionAgentsetting::computeCoverage($below);
        self::$below   = $below;
        self::$unknown = false;
        try {
            if (self::shouldStoreCoverage(self::readCoverageEntry(), self::getCoverageGeneration(), $generation, $started)) {
                $GLPI_CACHE->set(self::COVERAGE_CACHE_KEY, ['generation' => $generation, 'coverage' => $coverage, 'below' => $below, 'computed_at' => $started], self::COVERAGE_KEEP);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::warning('agentalert', 'Couverture des sondes calculée mais non gardée (cache GLPI).', $e);
        }
        return $coverage;
    }

    /** Copie à servir à cette requête (getCachedCoverage()). */
    private static function serveCoverage(): array {
        $entry       = self::readCoverageEntry();
        // Écran d'un utilisateur connecté ; ni une sonde (sans session), ni un inventaire d'agent, ni une tâche planifiée.
        $interactive = !Session::isInventory() && !Session::isCron() && Session::getLoginUserID() !== false;
        $decision    = self::coverageDecision($entry, self::getCoverageGeneration(), time(), $interactive);
        if ($decision === self::COVERAGE_SERVE) {
            return self::take($entry);
        }
        if ($decision === self::COVERAGE_REFRESH) {
            // Un seul recalcul à la fois ; les autres servent la copie telle quelle, sans attendre.
            if (!PluginPrintgestionLogger::lock(self::COVERAGE_LOCK)) {
                return self::take($entry);
            }
            try {
                $again = self::readCoverageEntry();
                if ($again !== null && self::coverageDecision($again, self::getCoverageGeneration(), time(), $interactive) === self::COVERAGE_SERVE) {
                    return self::take($again);
                }
                // Copie invalidée et demandée par un écran : recalcul attendu, sans ligne. Copie trop vieille : la tâche
                // qui la tient à jour ne tourne pas, c'est à dire.
                if (time() - $entry['computed_at'] >= self::COVERAGE_MAX_AGE) {
                    PluginPrintgestionLogger::throttled('warning', 'agentalert', 'coverage-stale', sprintf(
                        'Couverture des sondes de plus de %d min recalculée pendant %s : la tâche « PrintgestionRebuildAlerts » ne la tient plus à jour (cron arrêté, tâche désactivée ?).',
                        intdiv(self::COVERAGE_MAX_AGE, 60),
                        $interactive ? 'un écran' : 'un appel de sonde'
                    ), 3600);
                }
                return self::computeLocked();
            } finally {
                PluginPrintgestionLogger::releaseLock(self::COVERAGE_LOCK);
            }
        }
        return self::computeCoverageOnce();
    }

    /**
     * Aucune copie (cache vidé, première fois) : un seul calcul à la fois (verrou). Une requête qui trouve le calcul en
     * cours attend son résultat, au plus COVERAGE_LOCK_WAIT secondes, ou reprend le verrou s'il se libère sans résultat.
     * Passé ce délai : couverture vide pour cette requête, et dite inconnue (isCoverageUnknown() : une sonde ne reçoit
     * rien à relever à ce passage, sans que ses erreurs se referment), jamais un calcul de plus en parallèle — c'est ce
     * qui saturait le serveur pendant une vague.
     */
    private static function computeCoverageOnce(): array {
        $deadline = microtime(true) + self::COVERAGE_LOCK_WAIT;
        while (true) {
            if (PluginPrintgestionLogger::lock(self::COVERAGE_LOCK)) {
                try {
                    // Écrite par une autre requête entre la lecture et la prise du verrou.
                    $entry = self::readCoverageEntry();
                    if ($entry !== null) {
                        return self::take($entry);
                    }
                    return self::computeLocked();
                } finally {
                    PluginPrintgestionLogger::releaseLock(self::COVERAGE_LOCK);
                }
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(250000);
            $entry = self::readCoverageEntry();
            if ($entry !== null) {
                return self::take($entry);
            }
        }
        PluginPrintgestionLogger::throttled('warning', 'agentalert', 'coverage-wait', sprintf('Couverture des sondes : calcul en cours ailleurs depuis plus de %d s, aucune copie encore ; requête servie sans imprimante, sans calcul de plus.', self::COVERAGE_LOCK_WAIT), 600);
        self::$below   = [];
        self::$unknown = true;
        return [];
    }

    /**
     * Sondes : définition unique de PluginPrintgestionProbe::getProbeAgentIds() — clé de sonde, couverture, ou agent
     * utilisé par un raccordement (1.0.4 : plus le simple module « inventaire réseau »).
     *
     * @param bool  $restrict_to_session true : entités de l'utilisateur ; false : toutes (tâche automatique)
     * @param array $coverage            PluginPrintgestionAgentsetting::getCoverage()
     * @return array agents_id => ligne glpi_agents + 'entity', 'is_silent', 'printers' (nombre d'imprimantes collectées)
     */
    public static function getProbes(bool $restrict_to_session, array $coverage): array {
        global $DB;

        $ids = PluginPrintgestionProbe::getProbeAgentIds($coverage);
        if ($ids === []) {
            return [];
        }
        $where = [['a.id' => $ids]];
        if ($restrict_to_session) {
            $where[] = getEntitiesRestrictCriteria('a', '', '', true);
        }
        $cutoff = self::getCutoff();
        $probes = [];
        foreach ($DB->request([
            'SELECT'    => ['a.id', 'a.name', 'a.version', 'a.last_contact', 'a.entities_id', 'a.itemtype', 'a.items_id', 'e.completename AS entity'],
            'FROM'      => 'glpi_agents AS a',
            'LEFT JOIN' => ['glpi_entities AS e' => ['ON' => ['a' => 'entities_id', 'e' => 'id']]],
            'WHERE'     => $where,
            'ORDER'     => ['e.completename', 'a.name'],
        ]) as $row) {
            $agents_id          = (int) $row['id'];
            $probes[$agents_id] = $row + [
                'is_silent' => empty($row['last_contact']) || (string) $row['last_contact'] < $cutoff,
                'printers'  => count($coverage[$agents_id] ?? []),
            ];
        }
        return $probes;
    }

    /** Alertes ouvertes : type => [agents_id (sonde) ou printers_id (imprimante) => ligne]. */
    private static function getOpenAlerts(): array {
        global $DB;

        $out = [self::TYPE_AGENT => [], self::TYPE_PRINTER => [], self::TYPE_PROBE => []];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['date_end' => null]]) as $row) {
            $type = (string) $row['type'];
            $key  = match ($type) {
                self::TYPE_AGENT => (int) $row['agents_id'],
                self::TYPE_PROBE => (int) $row['agents_id'] . '|' . (int) $row['printers_id'],
                default          => (int) $row['printers_id'],
            };
            $out[$type][$key] = $row;
        }
        return $out;
    }

    /**
     * Imprimantes collectées par une sonde qui contacte GLPI et qui ne remontent plus.
     * Fondé sur les journaux d'inventaire réseau. Passage aux relevés toner : dépendance notée dans
     * Tonerreading::snapshotAllPrinters() (correction 3), à traiter avec le moteur d'alertes.
     *
     * Panne du cron système ($outage, getCronOutage()) : le temps de la panne ne compte pas dans le délai, aucun relevé
     * n'ayant pu être préparé pendant ce temps (shiftCutoff()).
     *
     * @return array ['problems' => [printers_id => ['entities_id', 'agents_id', 'reason', 'since']],
     *                'skipped'  => [printers_id => true] (toutes leurs sondes sont muettes)]
     */
    private static function findSilentPrinters(array $coverage, array $probes, ?array $outage = null): array {
        global $DB;

        $result            = ['problems' => [], 'skipped' => []];
        $agents_by_printer = [];
        foreach ($coverage as $agents_id => $printers) {
            foreach (array_keys($printers) as $printers_id) {
                $agents_by_printer[(int) $printers_id][] = (int) $agents_id;
            }
        }
        if (empty($agents_by_printer)) {
            return $result;
        }

        $rows = [];
        foreach (array_chunk(array_keys($agents_by_printer), 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'entities_id', 'date_creation'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }
        $dates  = PluginPrintgestionCollect::getImportDates(array_keys($rows));
        $levels = PluginPrintgestionSnmpadapter::getLevels(array_keys($rows));
        foreach ($rows as $printers_id => $row) {
            $active = array_values(array_filter(
                $agents_by_printer[$printers_id],
                static fn(int $agents_id): bool => isset($probes[$agents_id]) && !$probes[$agents_id]['is_silent']
            ));
            if (empty($active)) {
                $result['skipped'][$printers_id] = true;
                continue;
            }
            // Seuil de l'entité de l'imprimante : une entité relevée moins souvent n'est pas muette plus tôt.
            $now            = time();
            $printer_cutoff = date('Y-m-d H:i:s', self::shiftCutoff($now - PluginPrintgestionCollectfrequency::getSilentDaysForEntity((int) $row['entities_id']) * DAY_TIMESTAMP, $outage, $now));
            $snmp  = $dates[$printers_id]['snmp'] ?? null;
            $state = PluginPrintgestionCollect::getState($snmp, PluginPrintgestionCollect::hasReadableLevel($levels[$printers_id] ?? []), $printer_cutoff);
            if ($state === PluginPrintgestionCollect::STATE_OK
                || ($state === PluginPrintgestionCollect::STATE_NO_INVENTORY && (string) $row['date_creation'] >= $printer_cutoff)) {
                continue;
            }
            // Sonde de l'alerte : celle du dernier inventaire réseau si elle contacte GLPI, sinon la première active.
            $last_agent = (int) ($dates[$printers_id]['agents_id'] ?? 0);
            $result['problems'][$printers_id] = [
                'entities_id' => (int) $row['entities_id'],
                'agents_id'   => in_array($last_agent, $active, true) ? $last_agent : $active[0],
                'reason'      => $state,
                'since'       => $snmp ?? $row['date_creation'],
            ];
        }
        return $result;
    }

    private static function open(string $type, int $entities_id, int $agents_id, int $printers_id, string $reason, ?string $since, array &$stats): int {
        try {
            $alert = new self();
            if ($alert->add([
                'type'        => $type,
                'entities_id' => $entities_id,
                'agents_id'   => $agents_id,
                'printers_id' => $printers_id,
                'reason'      => $reason,
                'date_begin'  => $since,
            ]) > 0) {
                return 1;
            }
            PluginPrintgestionLogger::error('agentalert', sprintf('Alerte %s non ouverte (agent #%d, imprimante #%d).', $type, $agents_id, $printers_id));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('agentalert', sprintf('Alerte %s non ouverte (agent #%d, imprimante #%d).', $type, $agents_id, $printers_id), $e);
        }
        $stats['errors']++;
        return 0;
    }

    private static function close(array $row, array &$stats): int {
        try {
            if ((new self())->update(['id' => (int) $row['id'], 'date_end' => self::now()])) {
                return 1;
            }
            PluginPrintgestionLogger::error('agentalert', sprintf('Alerte #%d non fermée.', (int) $row['id']));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('agentalert', sprintf('Alerte #%d non fermée.', (int) $row['id']), $e);
        }
        $stats['errors']++;
        return 0;
    }

    /**
     * Ouvre et ferme les alertes d'après l'état courant, puis notifie les alertes ouvertes pas encore notifiées
     * dont la notification est activée.
     *
     * Après une panne du cron système, aucune nouvelle alerte d'imprimante muette pendant le délai de grâce
     * (getCronGraceUntil()) : les alertes déjà ouvertes se ferment et se mettent à jour comme d'habitude.
     *
     * @param ?int $agents_id seulement l'alerte de cette sonde (action native « Agent cleanup ») ; null : tout
     * @param bool $notify    false : alertes ouvertes et fermées seulement, notifiées par le passage suivant de la tâche
     *                        des raccordements (toutes les dix minutes), groupées par entité
     * @return array ['agents', 'printers' (ouvertes), 'closed', 'notified', 'errors', 'grace' (non ouvertes : délai de
     *               grâce), 'grace_until' (horodatage, 0 sans délai)]
     */
    public static function refresh(?int $agents_id = null, bool $notify = true): array {
        $stats    = ['agents' => 0, 'printers' => 0, 'closed' => 0, 'notified' => 0, 'errors' => 0, 'grace' => 0, 'grace_until' => 0];
        $outage   = self::getCronOutage();
        $grace    = self::getCronGraceUntil($outage);
        $stats['grace_until'] = $grace > time() ? $grace : 0;
        // Avec les imprimantes des entités filles : jamais inventoriées, leur alerte reste ouverte.
        $coverage = self::withBelow(self::getCoverage());
        $probes   = self::getProbes(false, $coverage);
        $open     = self::getOpenAlerts();

        foreach ($probes as $id => $probe) {
            if (($agents_id === null || $id === $agents_id) && $probe['is_silent'] && !isset($open[self::TYPE_AGENT][$id])) {
                $stats['agents'] += self::open(self::TYPE_AGENT, (int) $probe['entities_id'], $id, 0, self::REASON_NO_CONTACT, $probe['last_contact'], $stats);
            }
        }
        if ($agents_id === null) {
            foreach ($open[self::TYPE_AGENT] as $id => $row) {
                if (!isset($probes[$id]) || !$probes[$id]['is_silent']) {
                    $stats['closed'] += self::close($row, $stats);
                }
            }

            $silent = self::findSilentPrinters($coverage, $probes, $outage);
            foreach ($silent['problems'] as $printers_id => $problem) {
                $row = $open[self::TYPE_PRINTER][$printers_id] ?? null;
                if ($row === null && $stats['grace_until'] > 0) {
                    // Reprise du cron : les relevés n'ont pas encore pu repartir, l'alerte serait fausse.
                    $stats['grace']++;
                } elseif ($row === null) {
                    $stats['printers'] += self::open(self::TYPE_PRINTER, $problem['entities_id'], $problem['agents_id'], $printers_id, $problem['reason'], $problem['since'], $stats);
                } elseif ((string) $row['reason'] !== $problem['reason'] || (int) $row['agents_id'] !== $problem['agents_id'] || (int) $row['entities_id'] !== $problem['entities_id']) {
                    // Même épisode : motif, sonde ou entité mis à jour, sans nouvelle notification.
                    if (!(new self())->update(['id' => (int) $row['id'], 'reason' => $problem['reason'], 'agents_id' => $problem['agents_id'], 'entities_id' => $problem['entities_id']])) {
                        PluginPrintgestionLogger::error('agentalert', sprintf('Alerte #%d non mise à jour.', (int) $row['id']));
                        $stats['errors']++;
                    }
                }
            }
            foreach ($open[self::TYPE_PRINTER] as $printers_id => $row) {
                if (!isset($silent['problems'][$printers_id]) && !isset($silent['skipped'][$printers_id])) {
                    $stats['closed'] += self::close($row, $stats);
                }
            }
        }

        if ($notify) {
            self::notifyPending($stats);
        }
        return $stats;
    }

    /** Délai avant de prévenir d'une sonde en erreur, en heures (réglage de l'écran « Agent cleanup »). */
    public static function getProbeErrorHours(): int {
        $value = Config::getConfigurationValue('inventory', self::CONF_PROBE_HOURS);
        return $value === null || $value === '' || !in_array((int) $value, self::PROBE_HOURS_CHOICES, true) ? self::DEFAULT_PROBE_HOURS : (int) $value;
    }

    /**
     * Sondes en « Erreur rencontrée » depuis plus du délai réglé : une alerte par sonde, ouverte, puis fermée quand
     * toutes ses erreurs sont refermées ; notifiée si le réglage est allumé. Appelée par la tâche des raccordements.
     *
     * @return array ['opened', 'closed', 'notified', 'errors']
     */
    public static function refreshProbeErrors(): array {
        global $DB;

        $stats = ['agents' => 0, 'printers' => 0, 'opened' => 0, 'closed' => 0, 'notified' => 0, 'errors' => 0];
        if (!PluginPrintgestionSchema::ensureLate() || !$DB->tableExists(PluginPrintgestionProbeevent::TABLE)) {
            return $stats;
        }
        $cutoff   = date('Y-m-d H:i:s', time() - self::getProbeErrorHours() * HOUR_TIMESTAMP);
        $problems = [];
        foreach ($DB->request([
            'SELECT'  => ['agents_id', 'probekeys_id', 'entities_id', 'MIN' => 'date_begin AS since'],
            'FROM'    => PluginPrintgestionProbeevent::TABLE,
            'WHERE'   => ['date_end' => null],
            'GROUPBY' => ['agents_id', 'probekeys_id', 'entities_id'],
        ]) as $row) {
            $agents_id = (int) $row['agents_id'];
            $key_id    = $agents_id > 0 ? 0 : (int) $row['probekeys_id'];
            if (($agents_id <= 0 && $key_id <= 0) || (string) $row['since'] > $cutoff) {
                continue;
            }
            $id = $agents_id . '|' . $key_id;
            if (!isset($problems[$id]) || (string) $row['since'] < $problems[$id]['since']) {
                $problems[$id] = ['agents_id' => $agents_id, 'key_id' => $key_id, 'entities_id' => (int) $row['entities_id'], 'since' => (string) $row['since']];
            }
        }
        $open = self::getOpenAlerts()[self::TYPE_PROBE];
        foreach ($problems as $id => $problem) {
            if (!isset($open[$id])) {
                $stats['opened'] += self::open(self::TYPE_PROBE, $problem['entities_id'], $problem['agents_id'], $problem['key_id'], self::TYPE_PROBE, $problem['since'], $stats);
            }
        }
        foreach ($open as $id => $row) {
            if (!isset($problems[$id])) {
                // Une sonde dont les erreurs datent de moins que le délai (refermées puis rouvertes) reste close.
                $stats['closed'] += self::close($row, $stats);
            }
        }
        // Notification et gabarit : posés une fois par la reprise de la 1.0.3 (PluginPrintgestionSchema::lateData()) ;
        // supprimés par l'administrateur, ils ne reviennent pas ici.
        self::notifyPending($stats);
        return $stats;
    }

    /** Au-delà de ce nombre d'entités à prévenir pour un même événement dans un passage : un seul mail de résumé. */
    const NOTIFY_SUMMARY_OVER = 10;

    /** Lignes au plus dans les listes d'un mail (sondes, imprimantes, erreurs) : le reste est compté. */
    const NOTIFY_LIST_MAX = 200;

    /**
     * Notifications natives des alertes ouvertes pas encore notifiées, groupées par entité et par événement : une pour
     * les sondes muettes d'une entité, une pour ses sondes en erreur, une pour ses imprimantes. Au-delà de
     * NOTIFY_SUMMARY_OVER entités pour un même événement dans le même passage (cause commune : fermeture de fin
     * d'année, reprise après une panne, version refusée partout), un seul mail de résumé, adressé à l'entité commune
     * — seulement si une notification active de cet événement la couvre (posée sur elle ou un parent, récursive) :
     * GLPI ne cherche jamais dans les sous-entités, et dirait « envoyé » sans rien envoyer. Sinon, un mail par entité,
     * comme sous le seuil. Rien si le réglage correspondant est désactivé ; l'alerte reste à notifier.
     */
    private static function notifyPending(array &$stats): void {
        global $DB;

        $config = Config::getConfigurationValues('inventory', [self::CONF_NOTIFY_AGENTS, self::CONF_NOTIFY_PRINTERS, self::CONF_NOTIFY_PROBES]);
        $types  = [];
        if (!empty($config[self::CONF_NOTIFY_AGENTS])) {
            $types[] = self::TYPE_AGENT;
        }
        if (!empty($config[self::CONF_NOTIFY_PRINTERS])) {
            $types[] = self::TYPE_PRINTER;
        }
        if (!empty($config[self::CONF_NOTIFY_PROBES])) {
            $types[] = self::TYPE_PROBE;
        }
        if (empty($types)) {
            return;
        }

        $pending = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'type', 'entities_id'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['type' => $types, 'date_end' => null, 'date_notified' => null],
            'ORDER'  => ['entities_id', 'id'],
        ]) as $row) {
            $pending[(string) $row['type']][(int) $row['entities_id']][] = (int) $row['id'];
        }
        $labels = [
            self::TYPE_AGENT   => 'sondes sans contact',
            self::TYPE_PRINTER => 'imprimantes qui ne remontent plus',
            self::TYPE_PROBE   => 'sondes en erreur',
        ];
        $summary_entity = static function (string $type, array $entities) use ($labels): ?int {
            $common = self::getCommonEntity($entities);
            if (self::hasNotification($type, $common)) {
                return $common;
            }
            PluginPrintgestionLogger::throttled('info', 'notifications', 'summary-uncovered-' . $type, sprintf(
                'Alertes %1$s dans %2$d entités : aucune notification active pour leur entité commune (%3$d), un mail par entité au lieu du résumé.',
                $labels[$type] ?? $type,
                count($entities),
                $common
            ), 3600);
            return null;
        };
        foreach (self::planNotifications($pending, self::NOTIFY_SUMMARY_OVER, $summary_entity) as $group) {
            $ids   = $group['ids'];
            $alert = new self();
            if (!$alert->getFromDB($ids[0])) {
                continue;
            }
            $options = ['alerts_ids' => $ids];
            if ($group['summary']) {
                // Destinataires : ceux de l'entité commune (notifications posées sur elle ou un parent, récursives).
                $options['entities_id']      = (int) $group['entities_id'];
                $options['summary_entities'] = count($group['entities']);
            }
            try {
                PluginPrintgestionNotify::repairTemplates($group['type']);
                $raised = NotificationEvent::raiseEvent($group['type'], $alert, $options);
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('notifications', sprintf('Notification %s des alertes %s non émise.', $group['type'], implode(', ', array_slice($ids, 0, 50))), $e);
                $stats['errors']++;
                continue;
            }
            if ($raised) {
                foreach (array_chunk($ids, 1000) as $chunk) {
                    $DB->update(self::getTable(), ['date_notified' => self::now(), 'date_mod' => self::now()], ['id' => $chunk]);
                }
                $stats['notified'] += count($ids);
                if ($group['summary']) {
                    PluginPrintgestionLogger::info('notifications', sprintf(
                        'Un seul mail de résumé pour %1$d alerte(s) %2$s dans %3$d entités (plus de %4$d entités dans le même passage).',
                        count($ids),
                        $labels[$group['type']] ?? $group['type'],
                        count($group['entities']),
                        self::NOTIFY_SUMMARY_OVER
                    ));
                }
            }
        }
    }

    /**
     * Mails à émettre, sans base : un par événement et par entité, ou un seul résumé par événement au-delà de $over
     * entités, adressé à l'entité que donne $summary_entity — qui répond null quand aucune notification ne la couvre :
     * alors un mail par entité, comme sous le seuil.
     *
     * @param array     $pending        type => entities_id => [alerts_id, …]
     * @param ?callable $summary_entity fn(string $type, int[] $entities): ?int ; null : résumé sans entité désignée
     * @return array[] ['type' => string, 'ids' => int[], 'entities' => int[], 'summary' => bool] ; un résumé porte en
     *                 plus 'entities_id' (?int)
     */
    public static function planNotifications(array $pending, int $over, ?callable $summary_entity = null): array {
        $out = [];
        foreach ($pending as $type => $by_entity) {
            $by_entity = array_filter($by_entity, static fn($ids) => !empty($ids));
            if (empty($by_entity)) {
                continue;
            }
            if (count($by_entity) > $over) {
                $entities = array_map('intval', array_keys($by_entity));
                $target   = $summary_entity !== null ? $summary_entity((string) $type, $entities) : null;
                if ($summary_entity === null || $target !== null) {
                    $out[] = [
                        'type'        => (string) $type,
                        'ids'         => array_values(array_map('intval', array_merge(...array_values($by_entity)))),
                        'entities'    => $entities,
                        'summary'     => true,
                        'entities_id' => $target !== null ? (int) $target : null,
                    ];
                    continue;
                }
            }
            foreach ($by_entity as $entities_id => $ids) {
                $out[] = ['type' => (string) $type, 'ids' => array_values(array_map('intval', $ids)), 'entities' => [(int) $entities_id], 'summary' => false];
            }
        }
        return $out;
    }

    /**
     * Entité commune la plus basse d'un groupe d'entités, sans base : $chains donne, pour chaque entité, elle-même et
     * ses parents ; $levels le niveau de chaque entité (glpi_entities.level). La racine (0) à défaut.
     */
    public static function commonEntity(array $chains, array $levels): int {
        $chains = array_values(array_filter($chains, 'is_array'));
        if (empty($chains)) {
            return 0;
        }
        $common = array_map('intval', $chains[0]);
        foreach (array_slice($chains, 1) as $chain) {
            $common = array_values(array_intersect($common, array_map('intval', $chain)));
        }
        $best = 0;
        $best_level = -1;
        foreach ($common as $id) {
            $level = (int) ($levels[$id] ?? 0);
            if ($level > $best_level) {
                $best       = $id;
                $best_level = $level;
            }
        }
        return $best;
    }

    /**
     * Une notification active de cet événement couvre-t-elle l'entité (posée sur elle, ou sur un parent en récursif) ?
     * Même recherche que GLPI à l'envoi. En cas d'erreur : non (un mail par entité, rien de perdu).
     */
    private static function hasNotification(string $event, int $entities_id): bool {
        try {
            return count(Notification::getNotificationsByEventAndType($event, self::class, $entities_id)) > 0;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('notifications', sprintf('Notifications de l\'événement %s non lues pour l\'entité %d.', $event, $entities_id), $e);
            return false;
        }
    }

    /** Entité commune la plus basse (commonEntity()) d'après glpi_entities. */
    private static function getCommonEntity(array $entities_ids): int {
        global $DB;

        $chains = [];
        $all    = [];
        foreach (array_unique(array_map('intval', $entities_ids)) as $id) {
            $chain       = array_merge(array_map('intval', array_values(getAncestorsOf('glpi_entities', $id))), [$id]);
            $chains[$id] = $chain;
            $all         = array_merge($all, $chain);
        }
        $levels = [];
        if (!empty($all)) {
            foreach ($DB->request(['SELECT' => ['id', 'level'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => array_values(array_unique($all))]]) as $row) {
                $levels[(int) $row['id']] = (int) $row['level'];
            }
        }
        return self::commonEntity($chains, $levels);
    }

    // ── Panne du cron système : délai de grâce des imprimantes muettes ─────────

    /** Dernière panne du cron (configuration du plugin, JSON) et battement du témoin du cron (cache GLPI). */
    const CRON_OUTAGE_KEY    = 'cron_outage';
    const CRON_HEARTBEAT_KEY = 'printgestion_cron_heartbeat';

    /** Trou entre deux passages du témoin au-delà duquel le cron est dit en panne (secondes). */
    const CRON_GAP = 3600;

    /** Après la reprise, au moins 24 h sans nouvelle alerte d'imprimante muette : le temps que les relevés repartent. */
    const CRON_GRACE = 86400;

    /** Arrêt plus court (sauvegarde de la nuit, maintenance) : pas de délai de grâce, ce temps est seulement décompté. */
    const CRON_GRACE_MIN = 21600;

    /**
     * Arrêts qui se répètent (cron coupé chaque nuit) : plus de délai de grâce au-delà de trois jours après la première
     * reprise, ou d'un délai entier s'il est plus long. Sans cette limite, plus aucune alerte ne s'ouvrirait jamais.
     */
    const CRON_GRACE_MAX = 259200;

    /**
     * Témoin du cron système (PrintgestionTemoinCron : chaque minute, CLI seulement) : note son passage. Un trou de plus
     * de CRON_GAP depuis le précédent est une panne du cron : gardée dans la configuration du plugin (historique natif
     * de la configuration) et journalisée. Battement en heure du serveur PHP, jamais comparé à une date de la base (le
     * fuseau de la base peut différer). Sans cache (vidé pendant la panne) : rien de détecté, comme avant.
     *
     * @return ?array la panne notée ['start', 'end', 'lost', 'first'] (secondes), null sinon
     */
    public static function noteCronHeartbeat(): ?array {
        global $GLPI_CACHE;

        if (!isset($GLPI_CACHE)) {
            return null;
        }
        $now = time();
        try {
            $previous = (int) ($GLPI_CACHE->get(self::CRON_HEARTBEAT_KEY) ?? 0);
            $GLPI_CACHE->set(self::CRON_HEARTBEAT_KEY, $now, 60 * DAY_TIMESTAMP);
        } catch (Throwable $e) {
            return null;
        }
        if ($previous <= 0 || $now - $previous < self::CRON_GAP) {
            return null;
        }
        $outage = self::mergeOutage(self::getCronOutage(), $previous, $now, self::CRON_GRACE);
        Config::setConfigurationValues(PluginPrintgestionSchema::CONFIG_CONTEXT, [self::CRON_OUTAGE_KEY => json_encode($outage)]);
        $until = self::getCronGraceUntil($outage);
        PluginPrintgestionLogger::warning('cron', sprintf(
            'Cron système sans passage du %1$s au %2$s (%3$s) : aucun relevé GLPI Inventory préparé pendant ce temps. %4$s',
            date('Y-m-d H:i', $previous),
            date('Y-m-d H:i', $now),
            self::formatDuration($now - $previous),
            $until > $now
                ? sprintf('Aucune nouvelle alerte « imprimante muette » avant le %s, et ce temps ne compte pas dans le délai.', date('Y-m-d H:i', $until))
                : 'Ce temps ne compte pas dans le délai des alertes « imprimante muette ».'
        ));
        return $outage;
    }

    /** Dernière panne du cron notée : ['start', 'end', 'lost', 'first'] (secondes), null sans panne. */
    public static function getCronOutage(): ?array {
        $raw = Config::getConfigurationValue(PluginPrintgestionSchema::CONFIG_CONTEXT, self::CRON_OUTAGE_KEY);
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data) || (int) ($data['end'] ?? 0) <= 0 || (int) ($data['start'] ?? 0) <= 0) {
            return null;
        }
        return [
            'start' => (int) $data['start'],
            'end'   => (int) $data['end'],
            'lost'  => max(0, (int) ($data['lost'] ?? ((int) $data['end'] - (int) $data['start']))),
            'first' => (int) ($data['first'] ?? $data['end']),
        ];
    }

    /** Fin du délai de grâce après une panne (graceUntil()), 0 sans panne. */
    public static function getCronGraceUntil(?array $outage): int {
        if ($outage === null) {
            return 0;
        }
        return self::graceUntil($outage, PluginPrintgestionCollectfrequency::getContactHours());
    }

    /**
     * Fin du délai de grâce, sans base : les agents prennent leurs travaux à leur contact suivant (+ 2 h), 24 h au moins.
     * Aucun délai (la reprise elle-même) pour moins de CRON_GRACE_MIN d'arrêt ; jamais au-delà de CRON_GRACE_MAX après
     * la première reprise d'arrêts qui se répètent.
     */
    public static function graceUntil(array $outage, int $contact_hours): int {
        $end = (int) $outage['end'];
        if ((int) $outage['lost'] < self::CRON_GRACE_MIN) {
            return $end;
        }
        $grace = max(self::CRON_GRACE, max(0, $contact_hours) * HOUR_TIMESTAMP + 2 * HOUR_TIMESTAMP);
        return max($end, min($end + $grace, (int) ($outage['first'] ?? $end) + max($grace, self::CRON_GRACE_MAX)));
    }

    /**
     * Panne notée, sans base : une panne qui reprend moins de $grace après la précédente s'y ajoute (même épisode, temps
     * perdu additionné) ; sinon elle la remplace. Épisode de plus de CRON_GRACE_MAX (arrêts qui se répètent) : seul le
     * dernier arrêt est décompté, sans nouveau délai de grâce — sauf une vraie panne, d'un jour ou plus.
     */
    public static function mergeOutage(?array $current, int $start, int $end, int $grace): array {
        $new = ['start' => $start, 'end' => $end, 'lost' => max(0, $end - $start), 'first' => $end];
        if ($current === null || $start > (int) $current['end'] + $grace || $start < (int) $current['start']) {
            return $new;
        }
        $first = (int) ($current['first'] ?? $current['end']);
        if ($start - $first > self::CRON_GRACE_MAX) {
            return $new['lost'] >= DAY_TIMESTAMP ? $new : array_replace($new, ['first' => $first]);
        }
        return ['start' => (int) $current['start'], 'end' => max($end, (int) $current['end']), 'lost' => (int) $current['lost'] + $new['lost'], 'first' => $first];
    }

    /**
     * Seuil « muette » décalé du temps de panne du cron, sans base : la part de la panne comprise entre le seuil et
     * maintenant ne compte pas (au plus le temps réellement perdu).
     */
    public static function shiftCutoff(int $cutoff, ?array $outage, int $now): int {
        if ($outage === null) {
            return $cutoff;
        }
        $overlap = min((int) $outage['end'], $now) - max((int) $outage['start'], $cutoff);
        if ($overlap <= 0) {
            return $cutoff;
        }
        return $cutoff - min($overlap, (int) $outage['lost']);
    }

    /** Durée lisible : « 3 j 4 h », « 5 h 12 min ». */
    private static function formatDuration(int $seconds): string {
        $days    = intdiv($seconds, DAY_TIMESTAMP);
        $hours   = intdiv($seconds % DAY_TIMESTAMP, HOUR_TIMESTAMP);
        $minutes = intdiv($seconds % HOUR_TIMESTAMP, MINUTE_TIMESTAMP);
        return $days > 0 ? sprintf('%d j %d h', $days, $hours) : sprintf('%d h %d min', $hours, $minutes);
    }

    public static function cronInfo($name) {
        return ['description' => __('Print Gestion : sondes GLPI Agent sans contact et imprimantes qui ne remontent plus', 'printgestion')];
    }

    /** Tâche automatique quotidienne : alertes de sondes et d'imprimantes, notifications. */
    public static function cronPrintgestionSilentProbes($task = null) {
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            return 0;
        }
        $stats = self::refresh();
        // 1.0.3 : historique des erreurs des imprimantes au-delà de douze mois, lignes que l'imprimante ne confirme
        // plus depuis une semaine.
        $events = 0;
        try {
            $events = PluginPrintgestionPrinterstatus::purge();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('printerstatus', 'Entretien de l\'historique des erreurs des imprimantes non fait.', $e);
        }
        if ($task instanceof CronTask) {
            $task->addVolume($stats['agents'] + $stats['printers'] + $stats['closed']);
            $task->log(sprintf(
                'Alertes ouvertes : sondes %d, imprimantes %d — fermées : %d — notifiées : %d — erreurs : %d — historique des erreurs d\'imprimantes : %d ligne(s) fermée(s) ou effacée(s)',
                $stats['agents'],
                $stats['printers'],
                $stats['closed'],
                $stats['notified'],
                $stats['errors'],
                $events
            ) . ($stats['grace_until'] > 0 ? sprintf(
                ' — reprise du cron : %d alerte(s) d\'imprimantes retenue(s) jusqu\'au %s',
                $stats['grace'],
                date('Y-m-d H:i', $stats['grace_until'])
            ) : ''));
        }
        return $stats['errors'] > 0 ? -1 : ($stats['agents'] + $stats['printers'] + $stats['closed'] > 0 ? 1 : 0);
    }

    // ── Configuration > Inventaire > Agent cleanup (hook STALE_AGENT_CONFIG) ──

    /** Entrée du hook natif : réglages Print Gestion et action jouée par la tâche native pour chaque agent muet. */
    public static function getStaleAgentHook(): array {
        return [[
            'label'           => __('Print Gestion : notifications des sondes', 'printgestion'),
            'item_action'     => false,
            'render_callback' => [self::class, 'renderStaleAgentSettings'],
            'action_callback' => [self::class, 'staleAgentAction'],
        ]];
    }

    /**
     * Champs ajoutés à l'écran natif ; valeurs enregistrées par le cœur dans la configuration « inventory ».
     * Avertissement sur l'action native « Nettoyer les agents » (STALE_AGENT_ACTION_CLEAN, action par défaut) : elle
     * supprime l'agent et son historique. En rouge quand le réglage enregistré, puis celui choisi à l'écran, l'applique
     * avec un délai.
     * GLPI 12 range l'écran en cartes et ne laisse au plugin qu'une demi-colonne de la carte « Nettoyage de l'agent » :
     * les réglages partent donc dans une carte Print Gestion placée à sa suite (mêmes classes, même largeur), et
     * l'avertissement en pleine largeur sous la ligne native du délai et de l'action. Les champs restent dans le
     * formulaire natif, qui les enregistre. Sans JavaScript, le tout reste dans la cellule du plugin.
     */
    public static function renderStaleAgentSettings($config): string {
        $config  = is_array($config) ? $config : [];
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $delay   = (int) ($config['stale_agents_delay'] ?? 0);
        // Sans valeur enregistrée, le cœur applique son défaut : [STALE_AGENT_ACTION_CLEAN].
        $actions = importArrayFromDB((string) ($config['stale_agents_action'] ?? exportArrayToDB([\Glpi\Inventory\Conf::STALE_AGENT_ACTION_CLEAN])));
        $clean   = is_array($actions) && in_array((string) \Glpi\Inventory\Conf::STALE_AGENT_ACTION_CLEAN, array_map('strval', $actions), true);
        $danger  = __('les agents sans contact depuis %d jours seront supprimés au prochain passage de la tâche automatique « Cleanoldagents ».', 'printgestion');

        // Les alertes de GLPI 12 sont des conteneurs « flex » : leur contenu tient dans un seul bloc.
        $warning = "<div id='pg-stale-agents-warning' class='alert alert-warning mt-2 mb-0'><div class='w-100'>"
            . "<div class='fw-bold'><i class='ti ti-alert-triangle me-1'></i>" . $esc(sprintf(__('Action « %s » : elle supprime les agents', 'printgestion'), __('Clean agents'))) . "</div>"
            . "<ul class='mb-1 ps-3'>"
            . "<li>" . $esc(__('Supprimer un agent fait perdre son historique : l\'agent est effacé de GLPI, et son historique avec lui.', 'printgestion')) . "</li>"
            . "<li>" . $esc(__('À son contact suivant, le PC revient comme un nouvel agent : il ne figure plus dans les tâches GLPI Inventory de ses raccordements (découverte et relevés de ses imprimantes arrêtés) et ses réglages Print Gestion (mise à jour automatique, version cible) sont perdus.', 'printgestion')) . "</li>"
            . "<li>" . $esc(__('Avec un délai court, cette action efface des sondes saines, simplement éteintes pendant des congés ou une fermeture annuelle.', 'printgestion')) . "</li>"
            . "</ul>"
            . "<div class='small'>" . $esc(__('Pour être prévenu des sondes muettes, les notifications Print Gestion suffisent. Ne choisir cette action qu\'avec un délai plus long que la plus longue fermeture d\'un client.', 'printgestion')) . "</div>"
            . "<div id='pg-stale-agents-danger' class='alert alert-danger mt-2 mb-0'" . ($delay > 0 && $clean ? '' : ' hidden') . ">"
            . "<div><strong>" . $esc(__('Réglage dangereux :', 'printgestion')) . "</strong> "
            . "<span data-pg-template='" . $esc($danger) . "'>" . $esc(sprintf($danger, $delay)) . "</span></div>"
            . "</div></div></div>";

        $script = Html::scriptBlock(<<<'JS'
            $(function () {
                var settings = document.getElementById('pg-stale-agents-settings');
                var warning  = document.getElementById('pg-stale-agents-warning');
                var danger   = document.getElementById('pg-stale-agents-danger');
                var action   = $('select[name="stale_agents_action[]"]');
                var delay    = $('select[name="stale_agents_delay"]');
                if (!settings || !warning || !danger || !action.length || !delay.length) {
                    return;
                }
                // Carte Print Gestion à la suite de la carte native « Nettoyage de l'agent », dont elle reprend les classes.
                var cell      = $(settings).closest('.form-field');
                var nativeCol = $(settings).closest('.card').parent();
                var nativeRow = action.closest('.form-field').parent();
                if (cell.length && nativeCol.length && nativeRow.length) {
                    var card = $('<div><div class="card"><div class="card-header d-flex align-items-center gap-2">'
                        + '<i class="ti ti-bell-ringing" aria-hidden="true"></i>'
                        + '<h3 class="card-title mb-0 fw-bold fs-1"></h3></div><div class="card-body"></div></div></div>');
                    card.attr('class', nativeCol.attr('class'));
                    card.find('h3').text(settings.getAttribute('data-pg-title'));
                    card.find('.card-body').append(settings);
                    card.insertAfter(nativeCol);
                    // Avertissement en pleine largeur, sous la ligne native du délai et de l'action.
                    $('<div class="row"><div class="col-12 mb-3"></div></div>').insertAfter(nativeRow).children().append(warning);
                    $(warning).removeClass('mt-2');
                    cell.addClass('d-none');
                }
                var text = danger.querySelector('[data-pg-template]');
                var refresh = function () {
                    var days = parseInt(delay.val(), 10) || 0;
                    var on = days > 0 && (action.val() || []).map(String).indexOf('0') !== -1;
                    danger.hidden = !on;
                    if (on) {
                        text.textContent = text.getAttribute('data-pg-template').replace('%d', String(days));
                    }
                };
                action.on('change', refresh);
                delay.on('change', refresh);
                refresh();
            });
            JS);

        // Un réglage Oui/Non présenté comme les champs natifs de l'écran (libellé à gauche, liste à droite).
        $field = static function (string $name, string $label) use ($config, $esc): string {
            $rand = mt_rand();
            return "<div class='form-field row align-items-center col-12 col-sm-6 mb-2'>"
                . "<label class='col-form-label col-xxl-6 d-flex justify-content-start text-xxl-start' for='" . $esc(Html::cleanId('dropdown_' . $name . $rand)) . "'>" . $esc($label) . "</label>"
                . "<div class='col-xxl-6 d-flex justify-content-end field-container'>"
                . Dropdown::showYesNo($name, (int) ($config[$name] ?? 0), -1, ['display' => false, 'rand' => $rand])
                . "</div></div>";
        };

        // Délai avant de prévenir d'une sonde en erreur : une coupure de quelques minutes se referme seule.
        // Liste native, comme les Oui/Non voisins : sa largeur suit le texte (« après 24 heures » jamais tronqué).
        $hours_rand  = mt_rand();
        $hours_field = "<div class='form-field row align-items-center col-12 col-sm-6 mb-2'>"
            . "<label class='col-form-label col-xxl-6 d-flex justify-content-start text-xxl-start' for='" . $esc(Html::cleanId('dropdown_' . self::CONF_PROBE_HOURS . $hours_rand)) . "'>" . $esc(__('Prévenir d\'une sonde en erreur', 'printgestion')) . "</label>"
            . "<div class='col-xxl-6 d-flex justify-content-end field-container'>"
            . Dropdown::showFromArray(self::CONF_PROBE_HOURS, self::getProbeHoursChoices(), ['value' => self::getProbeErrorHours(), 'display' => false, 'rand' => $hours_rand])
            . "</div></div>";

        return "<div class='w-100'>"
            . "<div id='pg-stale-agents-settings' data-pg-title='" . $esc(__('Print Gestion : notifications des sondes', 'printgestion')) . "'>"
            . "<div class='row'>"
            . $field(self::CONF_NOTIFY_AGENTS, sprintf(__('Sondes sans contact depuis %d jours', 'printgestion'), PluginPrintgestionCollect::getSilentDays()))
            . $field(self::CONF_NOTIFY_PRINTERS, __('Imprimantes qui ne remontent plus alors que leur sonde contacte GLPI', 'printgestion'))
            . $field(self::CONF_NOTIFY_PROBES, __('Sondes en « Erreur rencontrée » (script, agent, mise à jour, relevé…)', 'printgestion'))
            . $hours_field
            . "</div>"
            . "<div class='text-muted small'>" . $esc(__('Sondes et imprimantes muettes : contrôle quotidien du plugin ; délai « Imprimante muette après (jours) » de Configuration > Print Gestion, indépendant du délai et des actions de la carte « Nettoyage de l\'agent ». Sondes en erreur : contrôle toutes les dix minutes. Un mail par entité, un seul résumé au-delà de dix entités. Modèles et destinataires : Configuration > Notifications.', 'printgestion')) . "</div>"
            . "</div>"
            . $warning
            . "</div>"
            . $script;
    }

    /** Délais proposés avant de prévenir d\'une sonde en erreur : heures => libellé. */
    public static function getProbeHoursChoices(): array {
        $out = [];
        foreach (self::PROBE_HOURS_CHOICES as $hours) {
            $out[$hours] = $hours === 0
                ? __('tout de suite', 'printgestion')
                : sprintf(_n('après %d heure', 'après %d heures', $hours, 'printgestion'), $hours);
        }
        return $out;
    }

    /**
     * Action jouée par la tâche native Cleanoldagents pour chaque agent sans contact depuis le délai natif, après
     * les actions natives : ouvre et notifie son alerte s'il est une sonde muette. Vrai si rien n'a échoué.
     */
    public static function staleAgentAction($agent, $config, $item = null): bool {
        if (!$agent instanceof Agent || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            return true;
        }
        try {
            // Agent supprimé juste avant par l'action native « Supprimer » : rien à signaler.
            if (countElementsInTable(Agent::getTable(), ['id' => (int) $agent->getID()]) === 0) {
                return true;
            }
            // Notification laissée au passage suivant de la tâche des raccordements (dix minutes) : les sondes muettes
            // trouvées par la tâche native partent alors groupées par entité, pas une par une.
            return self::refresh((int) $agent->getID(), false)['errors'] === 0;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('agentalert', sprintf('Alerte de la sonde #%d non traitée par la tâche native.', (int) $agent->getID()), $e);
            return false;
        }
    }

    // ── Tableau de bord natif (hook DASHBOARD_CARDS) ──────────────────────────

    /** Cartes du tableau de bord GLPI ; droits vérifiés par chaque fournisseur (liste de cartes mise en cache par GLPI). */
    public static function getDashboardCards($cards = null): array {
        $cards = is_array($cards) ? $cards : [];
        $group = __('Print Gestion — Sondes', 'printgestion');
        $cards['plugin_printgestion_probes_silent'] = [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Sondes GLPI Agent sans contact', 'printgestion'),
            'provider'   => self::class . '::cardSilentProbes',
        ];
        $cards['plugin_printgestion_probes_silent_entities'] = [
            'widgettype' => ['summaryNumbers', 'multipleNumber', 'hbar', 'bar', 'pie', 'donut'],
            'group'      => $group,
            'label'      => __('Sondes GLPI Agent sans contact, par entité', 'printgestion'),
            'provider'   => self::class . '::cardSilentProbesByEntity',
        ];
        $cards['plugin_printgestion_probes_update'] = [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Sondes GLPI Agent à mettre à jour', 'printgestion'),
            'provider'   => self::class . '::cardProbesToUpdate',
        ];
        $cards['plugin_printgestion_printers_silent'] = [
            'widgettype' => ['bigNumber'],
            'group'      => $group,
            'label'      => __('Imprimantes qui ne remontent plus (sonde active)', 'printgestion'),
            'provider'   => self::class . '::cardSilentPrinters',
        ];
        return $cards;
    }

    private static function canViewCards(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('deploiement') && Session::haveRight(self::$rightname, READ);
    }

    private static function deniedNumber(): array {
        return ['number' => 0, 'url' => '', 'label' => __('Module Déploiement Agent non accessible', 'printgestion'), 'icon' => 'ti ti-lock'];
    }

    public static function cardSilentProbes(array $params = []): array {
        if (!self::canViewCards()) {
            return self::deniedNumber();
        }
        $probes = self::getProbes(true, self::getCoverage(true));
        return [
            'number' => count(array_filter($probes, static fn(array $probe): bool => $probe['is_silent'])),
            'url'    => PluginPrintgestionAgentsetting::getPageURL(),
            'label'  => sprintf(__('Sondes sans contact depuis plus de %d jours', 'printgestion'), PluginPrintgestionCollect::getSilentDays()),
            'icon'   => 'ti ti-wifi-off',
        ];
    }

    public static function cardSilentProbesByEntity(array $params = []): array {
        $label = sprintf(__('Sondes sans contact depuis plus de %d jours, par entité', 'printgestion'), PluginPrintgestionCollect::getSilentDays());
        if (!self::canViewCards()) {
            return ['data' => [], 'label' => $label, 'icon' => 'ti ti-lock'];
        }
        $data = [];
        foreach (self::getProbes(true, self::getCoverage(true)) as $probe) {
            if (!$probe['is_silent']) {
                continue;
            }
            $key          = (int) $probe['entities_id'];
            $data[$key] ??= ['number' => 0, 'label' => (string) ($probe['entity'] ?? ''), 'url' => PluginPrintgestionAgentsetting::getPageURL()];
            $data[$key]['number']++;
        }
        return ['data' => array_values($data), 'label' => $label, 'icon' => 'ti ti-wifi-off'];
    }

    public static function cardProbesToUpdate(array $params = []): array {
        if (!self::canViewCards()) {
            return self::deniedNumber();
        }
        $probes   = self::getProbes(true, self::getCoverage(true));
        $settings = PluginPrintgestionAgentsetting::getSettingsFor(array_keys($probes));
        $latest   = PluginPrintgestionAgentsetting::getLatestVersion();
        $count    = 0;
        foreach ($probes as $agents_id => $probe) {
            if (PluginPrintgestionAgentsetting::getCompliance(PluginPrintgestionAgentsetting::getAgentVersion($probe), $settings[$agents_id], $latest)['state'] === 'update') {
                $count++;
            }
        }
        return [
            'number' => $count,
            'url'    => PluginPrintgestionAgentsetting::getPageURL(),
            'label'  => sprintf(__('Sondes à mettre à jour (dernière version connue : %s)', 'printgestion'), $latest['version'] ?? '—'),
            'icon'   => 'ti ti-arrow-up-circle',
        ];
    }

    public static function cardSilentPrinters(array $params = []): array {
        global $DB;

        if (!self::canViewCards()) {
            return self::deniedNumber();
        }
        // Alertes ouvertes dont la sonde contacte GLPI : celles d'une sonde devenue muette restent ouvertes
        // (pas de nouvelle notification à son retour) mais relèvent alors de l'alerte de sonde.
        $table = self::getTable();
        $count = $DB->request([
            'COUNT'      => 'cpt',
            'FROM'       => $table,
            'INNER JOIN' => ['glpi_agents' => ['ON' => [$table => 'agents_id', 'glpi_agents' => 'id']]],
            'WHERE'      => [
                "$table.type"               => self::TYPE_PRINTER,
                "$table.date_end"           => null,
                'glpi_agents.last_contact'  => ['>=', self::getCutoff()],
            ] + getEntitiesRestrictCriteria($table),
        ])->current();
        return [
            'number' => (int) ($count['cpt'] ?? 0),
            'url'    => PLUGIN_PRINTGESTION_WEBDIR . '/front/collect.php',
            'label'  => __('Imprimantes qui ne remontent plus alors que leur sonde contacte GLPI (contrôle quotidien)', 'printgestion'),
            'icon'   => 'ti ti-printer-off',
        ];
    }

    static function uninstall(Migration $migration) {
        global $DB;

        $task = new CronTask();
        if ($task->getFromDBbyName(self::class, 'PrintgestionSilentProbes')) {
            $task->delete(['id' => (int) $task->getID()]);
        }
        $DB->dropTable(self::getTable(), true);
        return true;
    }
}
