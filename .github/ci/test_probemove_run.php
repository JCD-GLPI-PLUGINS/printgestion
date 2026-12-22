<?php
/**
 * « Déplacer la sonde » joué de bout en bout sur la base simulée (fakeglpi.php) : aperçu, lancement, arrêt, reprise,
 * oubli. test_probemove.php contrôle les règles pures ; ici, ce que le geste écrit, dans quel ordre, et ce qu'il refuse :
 *   - ordre : TAG d'abord (retiré de la source, posé sur la cible), puis le PC et l'agent, les plages, les tâches, les
 *     données, la relance ; état et verrou en place avant chaque étape (arrêt net : la reprise sait où) ;
 *   - transfert natif lancé avec tous les réglages de TRANSFER_OPTIONS (les défauts du cœur suppriment les liens) ;
 *   - première erreur : tout s'arrête, rien n'est fait après, l'étape en erreur seule se reprend ;
 *   - refus : empreinte différente, blocage, déplacement interrompu, verrou d'un autre, droits, entité hors des droits ;
 *   - étape 1 : rien n'est touché si l'étape 2 serait bloquée ; plage partagée avec une autre sonde : jamais déplacée ;
 *   - imprimantes que la sonde relève aujourd'hui et perdrait : annoncées ;
 *   - coupé à n'importe quelle écriture : le TAG sur une seule entité, et la reprise va au bout.
 *
 * Cas fictif : sonde PC-ACCUEIL installée depuis CABINETDEMO (5, porte le TAG), imprimantes dans l'entité sœur
 * MAIRIEEXEMPLE (9, sans TAG).
 *
 * Usage : php test_probemove_run.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
eval('namespace Glpi\\Asset; class Asset_PeripheralAsset { static function getTable() { return "glpi_assets_assets_peripheralassets"; } }');
require __DIR__ . '/fakeglpi.php';
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('PLUGIN_PRINTGESTION_DIR', dirname(rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\')));
define('MINUTE_TIMESTAMP', 60);
define('DELETE', 4);

function importArrayFromDB($value) { $decoded = json_decode((string) $value, true); return is_array($decoded) ? $decoded : []; }
function exportArrayToDB($value) { return json_encode($value); }
function getAncestorsOf($table, $id) {
    global $DB;
    $out = [];
    while (($row = $DB->row($table, (int) $id)) !== null && $row['entities_id'] !== null) {
        $id       = (int) $row['entities_id'];
        $out[$id] = $id;
    }
    return $out;
}

/** Ce qui s'est passé, dans l'ordre, avec l'étape notée en base et le verrou à cet instant. */
$TRACE = [];
function trace(string $what): void {
    global $TRACE;
    $state   = PluginPrintgestionProbemove::readState(12);
    $TRACE[] = $what . ' (étape ' . ($state['next'] ?? '?') . ', verrou ' . (isset(PluginPrintgestionLogger::$locks['probemove_12']) ? 'tenu' : 'ABSENT') . ')';
}

class Log {
    const HISTORY_LOG_SIMPLE_MESSAGE = 12;
    static function history($items_id, $itemtype, $changes, $itemtype_link = '', $linked_action = 0) {}
}
class CommonGLPI {}
class Config { static function getTable() { return 'glpi_configs'; } }
class Printer extends CommonDBTM { public static $rightname = 'printer'; }
class Contract extends CommonDBTM {}
class Agent extends CommonDBTM {
    public static $rightname = 'agent';
    public function update(array $input) { trace('agent → ' . $input['entities_id']); return parent::update($input); }
}
class Computer extends CommonDBTM { public static $rightname = 'computer'; }
class Entity extends CommonDBTM {
    /** Entité dont l'écriture est refusée par GLPI (0 : aucune). */
    public static int $refuse = 0;
    static function getTable($classname = null) { return 'glpi_entities'; }
    static function getUsedConfig($fieldref, $entities_id, $fieldval = '', $default_value = -2) { return 0; }
    public function update(array $input) {
        trace('TAG de ' . $input['id'] . ' = ' . json_encode($input['tag']));
        return (int) $input['id'] !== self::$refuse && parent::update($input);
    }
}
class Transfer extends CommonDBTM {
    public static $rightname = 'transfer';
    /** Panne simulée : 'silence' (le cœur annule et n'en dit rien), 'exception', '' (réussi). */
    public static string $panne = '';
    public static array $options = [];
    public function moveItems(array $items, int $to, array $options): void {
        global $DB;
        $owners = array_column($DB->request(['FROM' => 'glpi_entities', 'WHERE' => ['tag' => 'CABINETDEMO']])->rows(), 'id');
        trace('transfert du PC vers ' . $to . ', TAG sur ' . json_encode($owners));
        self::$options = $options;
        if (self::$panne === 'exception') {
            throw new RuntimeException('panne du transfert');
        }
        if (self::$panne === '') {
            foreach ($items['Computer'] ?? [] as $id) {
                $DB->update('glpi_computers', ['entities_id' => $to], ['id' => $id]);
            }
        }
    }
}
class Item_Devices { static function getItemAffinities($itemtype) { return []; } }
foreach (['Item_Ticket', 'Contract_Item', 'Document_Item', 'Certificate_Item', 'Item_SoftwareVersion', 'Item_SoftwareLicense', 'Item_Disk',
    'NetworkPort', 'Item_OperatingSystem', 'Infocom', 'ReservationItem'] as $class) {
    eval("class $class extends CommonDBTM {}");
}

// GLPI Inventory et les classes du plugin hors du sujet, réduites à ce que le déplacement en lit.
class PluginGlpiinventoryTask extends CommonDBTM {
    static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_tasks'; }
    public function forceRunning(): void { trace('relevé relancé, tâche ' . $this->getID()); }
}
class PluginGlpiinventoryTaskjob extends CommonDBTM { static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_taskjobs'; } }
class PluginGlpiinventoryIPRange extends CommonDBTM { static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_ipranges'; } }
class PluginPrintgestionCollectsetup {
    const METHODS     = ['networkdiscovery' => 'NETWORKDISCOVERY', 'networkinventory' => 'NETWORKINVENTORY'];
    const RANGE_TYPE  = 'PluginGlpiinventoryIPRange';
    const NAME_PREFIX = 'Print Gestion · ';
    static function isAvailable(): bool { return true; }
    static function getIds(?string $json): array { return array_values(array_filter(array_map('intval', importArrayFromDB((string) $json)))); }
    static function getTaskIds($racc, string $method): array { return self::getIds((string) $racc->fields[$method === 'networkdiscovery' ? 'discovery_tasks' : 'inventory_tasks']); }
    static function getProgress($racc): array { return ['discovery_finished' => true, 'discovery_failed' => false]; }
    static function verify($racc): array {
        // Depuis la cible, les imprimantes « Dans une autre entité » attendent de nouveau la sonde.
        global $DB;
        trace('raccordement ' . $racc->getID() . ' revérifié depuis ' . $racc->fields['entities_id']);
        $DB->update('glpi_plugin_printgestion_raccordementips', ['result' => 'waiting_inventory'], ['result' => 'wrong_entity', 'items_entities_id' => (int) $racc->fields['entities_id']]);
        return ['events' => []];
    }
}
class PluginPrintgestionCollectfrequency {
    static function releaseTasks(array $ids): void {}
    static function getForEntity(int $id): array { return ['frequency' => 'daily', 'modifier' => 1]; }
    static function getErrorHoursForEntity(int $id): int { return 1; }
}
class PluginPrintgestionCollectview { static function rebuild(): void { trace('vues refaites'); } }
class PluginPrintgestionAgentalert {
    public static array $coverage = [];
    static function getTable() { return 'glpi_plugin_printgestion_agentalerts'; }
    static function getCachedCoverage(): array { return self::$coverage; }
    static function invalidateCoverageCache(): void {}
}
class PluginPrintgestionProbefilter { public static bool $on = true; static function isSettingOn(): bool { return self::$on; } }
class PluginPrintgestionAgentview { static function getTable() { return 'glpi_plugin_printgestion_agentviews'; } }
class PluginPrintgestionAutoticket {
    const TABLE = 'glpi_plugin_printgestion_autotickets';
    static function getOwnTicketIds(array $ids): array { return []; }
}
class PluginPrintgestionAgentreport {
    const KEY = 'agent_install_reports';
    static function key(int $entities_id, string $pc): string { return $entities_id . '|' . mb_strtolower(trim($pc)); }
}
class PluginPrintgestionAgenttoken {
    public static array $list = [];
    static function countActive(int $entities_id = 0): int { return 0; }
    static function readList(string $key): array { return ['raw' => json_encode(self::$list), 'list' => self::$list]; }
    static function writeList(string $key, array $state, array $list): bool { self::$list = $list; return true; }
}
class PluginPrintgestionProbe { static function isUsedByPrintgestion(int $agents_id): bool { return in_array($agents_id, [12, 13], true); } }
class PluginPrintgestionDirecttarget {
    static function canEdit(): bool { return true; }
    static function getOwnJobs($racc): array { return []; }
    static function countEligible(int $raccordements_id): int { return 0; }
}
class PluginPrintgestionAgentsetting { static function getHostName(array $agent): string { return 'PC-ACCUEIL'; } }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['agentdeploy', 'entityscope', 'raccordement', 'printerexclusion', 'probekey', 'probeevent', 'probecommand', 'probemove'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$FAILURES = 0;
$check    = fake_check();
$M        = 'PluginPrintgestionProbemove';

function move_reset(): void {
    global $DB, $TRACE, $GLPI_CACHE;

    fake_reset();
    $TRACE             = [];
    $GLPI_CACHE        = new class { public function get($k) { return null; } public function set($k, $v, $t = null) { return true; } public function delete($k) { return true; } };
    Entity::$refuse    = 0;
    Transfer::$panne   = '';
    Transfer::$options = [];
    PluginPrintgestionEntityscope::resetInventoryCache();
    PluginPrintgestionAgentalert::$coverage = [];
    PluginPrintgestionAgenttoken::$list     = [
        ['entities_id' => 5, 'pc' => 'PC-ACCUEIL', 'at' => 100], ['entities_id' => 5, 'pc' => 'PC-COMPTA', 'at' => 90],
    ];
    Session::$denied                = ['rule_import']; // la règle d'affectation par TAG n'est pas le sujet
    $_SESSION['glpiactiveentities'] = [0, 5, 7, 9];
    $_SESSION['glpiactiveprofile']  = ['entities' => [['id' => 0, 'is_recursive' => 1]]];
    $range = static fn(int $id, string $net): array => ['id' => $id, 'name' => "Print Gestion · CABINETDEMO · $net.1 – $net.254", 'entities_id' => 5, 'ip_start' => "$net.1", 'ip_end' => "$net.254"];
    $job   = static fn(int $id, int $tasks_id, string $method): array => [
        'id' => $id, 'plugin_glpiinventory_tasks_id' => $tasks_id, 'entities_id' => 5, 'method' => $method, 'restrict_to_task_entity' => 1,
        'targets' => '[{"PluginGlpiinventoryIPRange":"1"},{"PluginGlpiinventoryIPRange":"2"},{"PluginGlpiinventoryIPRange":"3"}]',
        'actors'  => '[{"Agent":"12"}]',
    ];
    $DB->tables = array_merge($DB->tables, array_fill_keys([
        'glpi_configs', 'glpi_rules', 'glpi_ruleactions', 'glpi_assets_assets_peripheralassets', 'glpi_item_tickets', 'glpi_contract_items', 'glpi_document_items',
        'glpi_certificate_items', 'glpi_item_softwareversions', 'glpi_item_softwarelicenses', 'glpi_item_disks', 'glpi_networkports', 'glpi_item_operatingsystems',
        'glpi_infocoms', 'glpi_reservationitems', 'glpi_plugin_printgestion_probeevents', 'glpi_plugin_printgestion_probecommands',
        'glpi_plugin_printgestion_agentalerts', 'glpi_plugin_printgestion_autotickets', 'glpi_plugin_printgestion_raccordementlogs', 'glpi_transfers',
    ], []), [
        'glpi_entities'  => [
            ['id' => 0, 'entities_id' => null, 'completename' => 'Racine', 'tag' => null], ['id' => 5, 'entities_id' => 0, 'completename' => 'CABINETDEMO', 'tag' => 'CABINETDEMO'],
            ['id' => 7, 'entities_id' => 0, 'completename' => 'AUTRECLIENT', 'tag' => 'AUTRECLIENT'], ['id' => 9, 'entities_id' => 0, 'completename' => 'MAIRIEEXEMPLE', 'tag' => null],
        ],
        'glpi_agents'    => [
            ['id' => 12, 'name' => 'PC-ACCUEIL-2026-01-05-08-00-00', 'deviceid' => 'PC-ACCUEIL-2026-01-05-08-00-00', 'entities_id' => 5, 'tag' => 'CABINETDEMO', 'itemtype' => 'Computer', 'items_id' => 30],
            ['id' => 13, 'name' => 'PC-AUTRE', 'deviceid' => 'PC-AUTRE-2026-01-05-08-00-00', 'entities_id' => 7, 'tag' => 'AUTRECLIENT', 'itemtype' => 'Computer', 'items_id' => 31],
        ],
        'glpi_computers' => [['id' => 30, 'name' => 'PC-ACCUEIL', 'entities_id' => 5, 'locations_id' => 0], ['id' => 31, 'name' => 'PC-AUTRE', 'entities_id' => 7, 'locations_id' => 0]],
        'glpi_plugin_glpiinventory_ipranges' => [$range(1, '10.0.1'), $range(2, '10.0.2'), $range(3, '10.0.3')],
        'glpi_plugin_glpiinventory_tasks'    => [
            ['id' => 21, 'name' => 'Print Gestion · Découverte réseau · CABINETDEMO · PC-ACCUEIL', 'entities_id' => 5, 'is_active' => 1],
            ['id' => 22, 'name' => 'Print Gestion · Relevé des niveaux · CABINETDEMO · PC-ACCUEIL', 'entities_id' => 5, 'is_active' => 1],
        ],
        'glpi_plugin_glpiinventory_taskjobs'       => [$job(31, 21, 'networkdiscovery'), $job(32, 22, 'networkinventory')],
        'glpi_plugin_glpiinventory_taskjobstates'  => [['id' => 700, 'state' => 0]],
        'glpi_plugin_printgestion_raccordements'   => [['id' => 1, 'entities_id' => 5, 'agents_id' => 12, 'status' => 'closed', 'ipranges' => '[1,2,3]', 'discovery_tasks' => '[21]', 'inventory_tasks' => '[22]', 'created_items' => '[]']],
        'glpi_plugin_printgestion_raccordementips' => array_map(static fn(int $id): array => ['id' => $id, 'plugin_printgestion_raccordements_id' => 1, 'itemtype' => 'Printer', 'items_id' => $id,
            'items_entities_id' => 9, 'result' => 'wrong_entity', 'locations_id' => 0, 'contracts_id' => 0, 'date_applied' => null], [101, 102, 103]),
        'glpi_plugin_printgestion_probekeys'       => [['id' => 2, 'agents_id' => 12, 'entities_id' => 5, 'computer' => 'PC-ACCUEIL', 'last_contact' => '2026-11-07 09:37:00']],
        'glpi_plugin_printgestion_agentviews'      => [['id' => 4, 'agents_id' => 12, 'entities_id' => 5]],
        'glpi_printers' => array_map(static fn(int $id): array => ['id' => $id, 'name' => 'IMP-' . $id, 'entities_id' => $id === 110 ? 5 : 9, 'is_deleted' => 0, 'is_template' => 0], [101, 102, 103, 110]),
    ]);
}
/** Entité de chaque objet de la sonde, et TAG des deux entités. */
$where = static function (): array {
    global $DB;
    $col = static fn(string $t, array $ids, string $f = 'entities_id'): array => array_map(static fn(int $id) => $DB->row($t, $id)[$f], $ids);
    return [
        'tag'    => $col('glpi_entities', [5, 9], 'tag'),
        'pc'     => $col('glpi_computers', [30])[0],
        'agent'  => $col('glpi_agents', [12])[0],
        'plages' => $col('glpi_plugin_glpiinventory_ipranges', [1, 2, 3]),
        'taches' => $col('glpi_plugin_glpiinventory_tasks', [21, 22]),
        'jobs'   => $col('glpi_plugin_glpiinventory_taskjobs', [31, 32]),
        'racc'   => $col('glpi_plugin_printgestion_raccordements', [1])[0],
        'cle'    => $col('glpi_plugin_printgestion_probekeys', [2])[0],
        'vue'    => $col('glpi_plugin_printgestion_agentviews', [4])[0],
    ];
};
$at     = static fn(int $e, array $tag): array => ['tag' => $tag, 'pc' => $e, 'agent' => $e, 'plages' => [$e, $e, $e], 'taches' => [$e, $e], 'jobs' => [$e, $e], 'racc' => $e, 'cle' => $e, 'vue' => $e];
$BEFORE = $at(5, ['CABINETDEMO', null]);
$AFTER  = $at(9, [null, 'CABINETDEMO']);
$go     = static fn(): array => $M::start(12, 9, $M::buildPlan(12, 9)['signature']);
$source = static function (): int {
    $agent = new Agent();
    $agent->getFromDB(12);
    return (new ReflectionMethod('PluginPrintgestionProbemove', 'detectSource'))->invoke(null, $agent);
};
/** Une autre sonde (agent 13) se met à relever la plage 2. */
$other_probe = static function (): void {
    global $DB;
    $DB->tables['glpi_plugin_glpiinventory_tasks'][]    = ['id' => 29, 'name' => 'Relevé de l\'autre sonde', 'entities_id' => 7, 'is_active' => 1];
    $DB->tables['glpi_plugin_glpiinventory_taskjobs'][] = ['id' => 39, 'plugin_glpiinventory_tasks_id' => 29, 'entities_id' => 7, 'method' => 'networkinventory', 'restrict_to_task_entity' => 1,
        'targets' => '[{"PluginGlpiinventoryIPRange":"2"}]', 'actors' => '[{"Agent":"13"}]'];
};

// ── Déplacement complet ───────────────────────────────────────────────────────
move_reset();
$plan = $M::buildPlan(12, 9);
$check('aperçu : possible, rien de bloqué, aucun droit manquant', [$plan['can_run'], array_column($plan['steps'], 'status'), $plan['rights']], [true, array_fill(0, 6, 'todo'), []]);
$check('aperçu : rien n\'est écrit', [$where(), $TRACE, $DB->tables['glpi_configs']], [$BEFORE, [], []]);
$result = $M::start(12, 9, $plan['signature']);
$check('lancé : terminé', [$result['ok'], PluginPrintgestionLogger::$errors], [true, []]);
$check('tout est dans la cible ; TAG retiré de la source (« aucun TAG », pas une chaîne vide)', $where(), $AFTER);
$check('ordre : TAG (source puis cible), PC, agent, puis le reste ; état noté et verrou tenu à chaque geste', $TRACE, [
    'TAG de 5 = "NULL" (étape 1, verrou tenu)',
    'TAG de 9 = "CABINETDEMO" (étape 1, verrou tenu)',
    'transfert du PC vers 9, TAG sur [9] (étape 2, verrou tenu)',
    'agent → 9 (étape 2, verrou tenu)',
    'relevé relancé, tâche 22 (étape 6, verrou tenu)',
    'raccordement 1 revérifié depuis 9 (étape 6, verrou tenu)',
    'vues refaites (étape 6, verrou tenu)',
]);
$check('transfert natif : tous les réglages de Print Gestion, jamais les défauts du cœur', Transfer::$options, $M::TRANSFER_OPTIONS);
$check('plage et tâche renommées pour la cible', [
    $DB->row('glpi_plugin_glpiinventory_ipranges', 1)['name'], $DB->row('glpi_plugin_glpiinventory_tasks', 22)['name'],
], ['Print Gestion · MAIRIEEXEMPLE · 10.0.1.1 – 10.0.1.254', 'Print Gestion · Relevé des niveaux · MAIRIEEXEMPLE · PC-ACCUEIL']);
$check('« Restreindre à l\'entité de la tâche » et tâches actives : inchangés', [
    array_column($DB->tables['glpi_plugin_glpiinventory_taskjobs'], 'restrict_to_task_entity'), array_column($DB->tables['glpi_plugin_glpiinventory_tasks'], 'is_active'),
], [[1, 1], [1, 1]]);
$check('raccordement terminé rouvert : ses imprimantes attendent de nouveau la sonde', $DB->row('glpi_plugin_printgestion_raccordements', 1)['status'], 'triggered');
$check('compte rendu d\'installation du PC rangé dans la cible, celui de l\'autre PC laissé', array_column(PluginPrintgestionAgenttoken::$list, 'entities_id', 'pc'), ['PC-ACCUEIL' => 9, 'PC-COMPTA' => 5]);
$check('« Inventaire immédiat » demandé une fois, dans la cible', array_map(static fn(array $c): array => [$c['command'], $c['status'], $c['entities_id']], $DB->tables['glpi_plugin_printgestion_probecommands']), [['agent_now', 'pending', 9]]);
$state = $M::readState(12);
$check('suivi : terminé, six étapes faites, verrou rendu', [$state['finished'] !== null, $state['failed'], array_column($state['steps'], 'status'), PluginPrintgestionLogger::$locks], [true, 0, array_fill(0, 6, 'done'), []]);
$check('terminé : plus rien à reprendre ni à oublier', [$M::resume(12, 6)['ok'], $M::resume(12, 7)['ok'], $M::forget(12)['ok']], [false, false, false]);
$check('l\'autre sonde et son entité : intactes', [$DB->row('glpi_agents', 13)['entities_id'], $DB->row('glpi_computers', 31)['entities_id'], $DB->row('glpi_entities', 7)['tag']], [7, 7, 'AUTRECLIENT']);

// ── Refus au lancement : rien n'est écrit ─────────────────────────────────────
$untouched = static function () use ($where): array { global $DB, $TRACE; return [$where(), $DB->tables['glpi_configs'], $TRACE, PluginPrintgestionLogger::$locks]; };
$NOTHING   = [$BEFORE, [], [], []];
move_reset();
$signature = $M::buildPlan(12, 9)['signature'];
$DB->update('glpi_plugin_glpiinventory_ipranges', ['name' => 'Print Gestion · CABINETDEMO · renommée'], ['id' => 1]);
$check('situation changée depuis l\'aperçu (empreinte différente) : refusé, rien n\'est écrit', [$M::start(12, 9, $signature)['ok'], $untouched()], [false, $NOTHING]);
move_reset();
$DB->insert('glpi_contract_items', ['itemtype' => 'Computer', 'items_id' => 30]);
$check('contrat lié au PC : aperçu bloqué, lancement refusé même avec la bonne empreinte', [$M::buildPlan(12, 9)['can_run'], $go()['ok'], $untouched()], [false, false, $NOTHING]);
move_reset();
$other_probe();
$check('plage visée aussi par la tâche d\'une autre sonde : bloqué, rien n\'est écrit', [$M::buildPlan(12, 9)['steps'][3]['status'], $go()['ok'], $untouched()], ['blocked', false, $NOTHING]);
move_reset();
$DB->insert('glpi_plugin_glpiinventory_ipranges', ['name' => 'Doublon', 'entities_id' => 9, 'ip_start' => '10.0.3.1', 'ip_end' => '10.0.3.254']);
$check('la cible a déjà une plage pour les mêmes adresses : bloqué, rien n\'est écrit', [$M::buildPlan(12, 9)['steps'][3]['status'], $go()['ok'], $untouched()], ['blocked', false, $NOTHING]);
move_reset();
PluginPrintgestionLogger::$foreign = ['probemove_12'];
$check('déplacement en cours ailleurs (verrou) : lancer, reprendre et oublier refusés', [$go()['ok'], $M::resume(12, 1)['ok'], $M::forget(12)['ok'], $untouched()], [false, false, false, $NOTHING]);
foreach (['entity', 'transfer', 'computer', 'agent', 'plugin_glpiinventory_iprange', 'plugin_glpiinventory_task', 'plugin_printgestion_deploiement'] as $right) {
    move_reset();
    Session::$denied[] = $right;
    $check("droit « $right » manquant : refusé, rien n'est écrit", [$go()['ok'], $untouched()], [false, $NOTHING]);
}
move_reset();
$DB->tables['glpi_entities'][] = ['id' => 99, 'entities_id' => 0, 'completename' => 'Hors des droits', 'tag' => null];
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 5, 'is_recursive' => 0]]];
$check('cible hors des droits, ou la source elle-même : refusé', [$M::start(12, 99, $M::buildPlan(12, 99)['signature'])['ok'], $M::start(12, 5, $M::buildPlan(12, 5)['signature'])['ok'], $untouched()], [false, false, $NOTHING]);

// ── Arrêt à l'étape 2 : rien après, reprise seulement là ──────────────────────
foreach (['exception' => 'exception du transfert', 'silence' => 'transfert natif annulé en silence'] as $panne => $label) {
    move_reset();
    Transfer::$panne = $panne;
    $result = $go();
    $state  = $M::readState(12);
    $check("$label : arrêté à l'étape 2, TAG déplacé, rien n'est fait après", [$result['ok'], $where(), $state['failed'], $state['next'], $state['finished'], array_column($state['steps'], 'status')],
        [false, ['tag' => [null, 'CABINETDEMO']] + $BEFORE, 2, 2, null, ['done', 'error', 'pending', 'pending', 'pending', 'pending']]);
    $check("$label : aucun relevé relancé, aucune commande, verrou rendu", [preg_grep('/relancé|revérifié/', $TRACE), $DB->tables['glpi_plugin_printgestion_probecommands'], PluginPrintgestionLogger::$locks], [[], [], []]);
}
$TRACE = [];
$check('déplacement interrompu : un nouveau lancement est refusé, son état gardé', [$go()['ok'], $M::readState(12)['next'], $TRACE], [false, 2, []]);
$check('reprise à une autre étape (3, ou 1) : refusée', [$M::resume(12, 3)['ok'], $M::resume(12, 1)['ok'], $TRACE], [false, false, []]);
Session::$denied[] = 'transfer';
$check('reprise sans les droits natifs : refusée', [$M::resume(12, 2)['ok'], $TRACE], [false, []]);
Session::$denied = ['rule_import'];
Transfer::$panne = '';
$check('cause levée, reprise à l\'étape 2 : va au bout, le TAG n\'est pas réécrit', [$M::resume(12, 2)['ok'], $where(), preg_grep('/^TAG de/', $TRACE)], [true, $AFTER, []]);

// Un blocage apparu entre l'arrêt et la reprise est revérifié à l'étape elle-même.
move_reset();
Transfer::$panne = 'silence';
$go();
Transfer::$panne = '';
$TRACE = [];
$DB->insert('glpi_document_items', ['itemtype' => 'Computer', 'items_id' => 30]);
$check('document lié au PC depuis l\'arrêt : reprise bloquée, aucun transfert', [$M::resume(12, 2)['ok'], $where()['pc'], preg_grep('/transfert/', $TRACE)], [false, 5, []]);

// ── Étape 1 : le TAG ne bouge pas si le PC ne peut pas suivre ─────────────────
move_reset();
Entity::$refuse = 9;
$result = $go();
$check('GLPI refuse le TAG de la cible : transaction annulée, le TAG reste sur la source', [$result['ok'], $where(), $M::readState(12)['next']], [false, $BEFORE, 1]);
Entity::$refuse = 0;
$DB->insert('glpi_contract_items', ['itemtype' => 'Computer', 'items_id' => 30]);
$TRACE = [];
$check('contrat lié au PC depuis l\'arrêt : l\'étape 1 refuse avant de toucher au TAG', [$M::resume(12, 1)['ok'], $where(), $TRACE], [false, $BEFORE, []]);
$DB->delete('glpi_contract_items', ['items_id' => 30]);
$check('contrat délié : reprise à l\'étape 1, tout va au bout', [$M::resume(12, 1)['ok'], $where()], [true, $AFTER]);

// ── Une autre sonde prend une plage pendant l'arrêt ───────────────────────────
move_reset();
Transfer::$panne = 'silence';
$go();
Transfer::$panne = '';
$other_probe();
$check('reprise : arrêtée à l\'étape 3, aucune plage déplacée (même les deux autres)', [$M::resume(12, 2)['ok'], $M::readState(12)['failed'], $where()['plages'], $where()['taches']], [false, 3, [5, 5, 5], [5, 5]]);

// ── Source d'un déplacement interrompu, oubli ─────────────────────────────────
$check('interrompu : la source reste celle du départ, même agent et PC déjà dans la cible', $source(), 5);
$DB->update('glpi_plugin_printgestion_raccordements', ['entities_id' => 9], ['id' => 1]);
$check('interrompu, raccordement déjà dans la cible (arrêt à l\'étape 6) : la source reste celle du départ', $source(), 5);
$DB->update('glpi_plugin_printgestion_raccordements', ['entities_id' => 5], ['id' => 1]);
$DB->delete('glpi_plugin_glpiinventory_taskjobs', ['id' => 39]);
$check('oublié : rien n\'est défait, l\'état s\'en va', [$M::forget(12)['ok'], $where()['pc'], $where()['plages'], $M::readState(12)], [true, 9, [5, 5, 5], null]);
$check('nouvel aperçu : TAG et PC reconnus faits, le reste à faire', array_column($M::buildPlan(12, 9)['steps'], 'status'), ['already', 'already', 'todo', 'todo', 'todo', 'todo']);
$check('relancé : va au bout', [$go()['ok'], $where()], [true, $AFTER]);
$state = $M::readState(12);
$write = new ReflectionMethod($M, 'writeState');
$write->setAccessible(true);
$write->invoke(null, ['finished' => null, 'next' => 6, 'failed' => 6] + $state);
$result = $M::forget(12);
$check('oublié alors qu\'il ne manque que la relance : le message dit d\'aller vérifier le raccordement', [$result['ok'], str_contains($result['message'], '« Vérifier le raccordement »'), $where()['pc'], $M::readState(12)], [true, true, 9, null]);

// ── Imprimantes que la sonde perdrait ─────────────────────────────────────────
move_reset();
$lost = static fn(): array => array_values(array_filter(array_column($M::buildPlan(12, 9)['warnings'], 1), static fn(string $t): bool => str_contains($t, 'ne le sera plus depuis la cible')));
$check('rien de relevé aujourd\'hui : rien à perdre', $lost(), []);
PluginPrintgestionAgentalert::$coverage = [12 => [110 => true]];
$check('imprimante de la source relevée aujourd\'hui : l\'aperçu dit qu\'elle ne le sera plus, et laquelle', [count($lost()), str_contains($lost()[0] ?? '', 'IMP-110')], [1, true]);

// ── Déplacement qui ferait perdre plus qu'il ne rapporte : bloqué, même demandé à la main ──
move_reset();
$DB->update('glpi_plugin_printgestion_raccordements', ['date_configured' => '2026-11-10 08:00:00'], ['id' => 1]);
$DB->update('glpi_printers', ['date_creation' => '2026-01-02 08:00:00'], ['id' => 110]);
$relevee = static function (int $id) use ($DB): void {
    $DB->insert('glpi_plugin_printgestion_raccordementips', ['plugin_printgestion_raccordements_id' => 1, 'itemtype' => 'Printer', 'items_id' => $id, 'items_entities_id' => 5, 'result' => 'found']);
};
foreach ([110, 111, 112] as $id) {
    if ($id !== 110) {
        $DB->tables['glpi_printers'][] = ['id' => $id, 'name' => 'IMP-' . $id] + $DB->row('glpi_printers', 110);
    }
    $relevee($id);
}
$plan   = $M::buildPlan(12, 9);
$result = $M::start(12, 9, $plan['signature']);
$check('trois perdues pour trois gagnées : l\'aperçu bloque, le lancement est refusé, rien n\'est écrit', [$plan['can_run'], $plan['steps'][1]['status'], str_contains(implode(' ', $plan['steps'][1]['blockers']), 'transférez-les d\'abord'), $result['ok'], $where()],
    [false, 'blocked', true, false, $BEFORE]);
$DB->tables['glpi_printers'] = array_values(array_filter($DB->tables['glpi_printers'], static fn(array $p): bool => (int) $p['id'] !== 112));
$check('deux perdues pour trois gagnées : possible', $M::buildPlan(12, 9)['can_run'], true);
$DB->update('glpi_plugin_printgestion_raccordementips', ['result' => 'no_snmp'], ['result' => 'wrong_entity']);
$check('plus rien à gagner : bloqué', $M::buildPlan(12, 9)['can_run'], false);
$DB->update('glpi_plugin_printgestion_raccordements', ['date_configured' => '2025-11-10 08:00:00'], ['id' => 1]);
$check('fiches créées par le raccordement seulement (mauvaise entité, cible encore vide) : possible à la main', $M::buildPlan(12, 9)['can_run'], true);

// ── Ancienne fiche à la corbeille, même numéro de série : dit seulement si le filtre des découvertes est coupé ──
move_reset();
$old = static fn(): array => array_values(array_filter(array_column($M::buildPlan(12, 9)['warnings'], 1), static fn(string $t): bool => str_contains($t, 'ancienne fiche à la corbeille')));
$DB->update('glpi_printers', ['serial' => 'SERIE-D4'], ['id' => 101]);
$DB->tables['glpi_printers'][] = ['id' => 90, 'is_deleted' => 1] + $DB->row('glpi_printers', 101);
$with = $old();
PluginPrintgestionProbefilter::$on = false;
$check('ancienne fiche à la corbeille : signalée quand l\'inventaire pourrait la prendre', [$with, count($old())], [[], 1]);
PluginPrintgestionProbefilter::$on = true;

// ── Coupé à chaque écriture, l'une après l'autre : la reprise va toujours au bout ──
foreach (['erreur' => 'erreur SQL', 'perdue' => 'connexion perdue'] as $mode => $label) {
    $wrong = [];
    for ($n = 1; $n < 500; $n++) {
        move_reset();
        $signature    = $M::buildPlan(12, 9)['signature'];
        $DB->writes   = 0;
        $DB->cut_mode = $mode;
        $DB->cut_at   = $n;
        $result       = $M::start(12, 9, $signature);
        if ($DB->writes < $n) {
            break; // plus d'écriture à couper
        }
        $DB->revive();
        PluginPrintgestionLogger::$locks = [];
        $state = $M::readState(12);
        $now   = $where();
        // Le TAG sur une entité et une seule, le PC jamais parti avant lui ; puis un nouveau lancement ou la reprise.
        $safe = count(array_filter($now['tag'])) === 1 && ($now['pc'] === 5 || $now['tag'] === [null, 'CABINETDEMO']);
        $end  = $result['ok'] ? $result : ($state === null ? $go() : $M::resume(12, (int) $state['next']));
        if (!$safe || !$end['ok'] || $where() !== $AFTER || count($DB->tables['glpi_plugin_printgestion_probecommands']) !== 1
            || $DB->row('glpi_plugin_printgestion_raccordements', 1)['status'] !== 'triggered') {
            $wrong[] = $n;
        }
    }
    $check("$label à chacune des écritures : TAG sur une seule entité, PC jamais avant le TAG, reprise jusqu'au bout", [$wrong, $n > 20], [[], true]);
}

// ── Bloc « Déplacer une sonde » d'une entité : « La faire venir ici » ─────────
if (!class_exists('PluginPrintgestionUi')) {
    eval('class PluginPrintgestionUi { static function statusRow($level, $text, $action = "") { return $text . $action; } static function hint($text) { return ""; } }');
}
$block = static function (int $entities_id) use ($M): string {
    $entity = new Entity();
    $entity->getFromDB($entities_id);
    ob_start();
    $M::showForEntity($entity);
    return (string) ob_get_clean();
};
move_reset();
$check('entité des imprimantes : « La faire venir ici », vers elle ; entité de la sonde : pas ce bouton', [
    str_contains($block(9), 'La faire venir ici') && str_contains($block(9), str_replace('&', '&amp;', $M::getMoveUrl(12, 9))), str_contains($block(5), 'La faire venir ici'), PluginPrintgestionLogger::$errors,
], [true, false, []]);
// La sonde relève déjà, là où elle est, une imprimante d'avant le raccordement : la faire venir la perdrait.
$DB->update('glpi_plugin_printgestion_raccordements', ['date_configured' => '2026-11-10 08:00:00'], ['id' => 1]);
$DB->update('glpi_printers', ['date_creation' => '2026-01-02 08:00:00'], ['id' => 110]);
$DB->insert('glpi_plugin_printgestion_raccordementips', ['plugin_printgestion_raccordements_id' => 1, 'itemtype' => 'Printer', 'items_id' => 110, 'items_entities_id' => 5, 'result' => 'found']);
$check('la sonde relève déjà une imprimante là où elle est : jamais « La faire venir ici »', [str_contains($block(9), 'La faire venir ici'), str_contains($block(9), 'PC-ACCUEIL'), PluginPrintgestionLogger::$errors], [false, true, []]);

// ── Écriture refusée après l'étape 1 : jamais « Rien n'a été fait » après le TAG ───
move_reset();
$signature    = $M::buildPlan(12, 9)['signature'];
$DB->writes   = 0;
$DB->cut_mode = 'erreur';
$DB->cut_at   = 5; // le journal du raccordement, juste après l'étape 1 : le TAG est déjà passé
$result       = $M::start(12, 9, $signature);
$DB->revive();
$check('erreur juste après l\'étape 1 : le message ne dit pas « Rien n\'a été fait », et mène au suivi',
    [$result['ok'], $where()['tag'], str_contains($result['message'], 'Rien n\'a été fait.'), str_contains($result['url'], 'suivi=1')], [false, [null, 'CABINETDEMO'], false, true]);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
