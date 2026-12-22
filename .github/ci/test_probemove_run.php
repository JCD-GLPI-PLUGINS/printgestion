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
 *   - coupé à n'importe quelle écriture : le TAG sur une seule entité, et la reprise va au bout ;
 *   - plusieurs sondes d'un même geste (1.0.5) : TAG et plage communs déplacés une fois, toutes contrôlées avant, la
 *     première erreur arrête tout, reprise et oubli du geste ; action massive, qui n'exécute et n'annonce rien ;
 *   - changer de TAG (1.0.5) : ce que la sonde envoie encore avec l'ancien va dans la cible, sans détourner les autres PC, et
 *     l'ancien se libère une fois le nouveau reçu ; TAG refusés, PC sans script ou muet, retour et déplacements de suite,
 *     arrêt, reprise, oubli, coupure à chaque écriture (jamais dans l'entité par défaut), écran du choix ;
 *   - écrans : résumé, étapes repliées, étape bloquée ou en erreur ouverte.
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
define('WARNING', 2);
$API = false;
function isAPI() { global $API; return $API; }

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
class Config {
    static function getTable() { return 'glpi_configs'; }
    static function getConfigurationValue($context, $name) { return '0'; }
}
class Printer extends CommonDBTM { public static $rightname = 'printer'; }
class Contract extends CommonDBTM {}
class Agent extends CommonDBTM {
    public static $rightname = 'agent';
    public $oldvalues = [];
    public function update(array $input) { trace('agent → ' . $input['entities_id']); return parent::update($input); }
}
class Computer extends CommonDBTM { public static $rightname = 'computer'; }
class Entity extends CommonDBTM {
    /** Entité dont l'écriture est refusée par GLPI (0 : aucune). */
    public static int $refuse = 0;
    /** Comme GLPI, le crochet item_update du plugin après l'écriture. */
    public static bool $hook = false;
    public $oldvalues = [];
    static function getTable($classname = null) { return 'glpi_entities'; }
    static function dropdown($options = []) { return "<select name='" . $options['name'] . "'></select>"; }
    static function getUsedConfig($fieldref, $entities_id, $fieldval = '', $default_value = -2) { return 0; }
    public function update(array $input) {
        trace('TAG de ' . $input['id'] . ' = ' . json_encode($input['tag']));
        $before = $this->getFromDB((int) $input['id']) ? $this->fields['tag'] : null;
        if ((int) $input['id'] === self::$refuse || !parent::update($input)) {
            return false;
        }
        if (self::$hook) {
            $this->oldvalues = $before !== $this->fields['tag'] ? ['tag' => $before] : [];
            PluginPrintgestionTagrename::onEntityUpdate($this);
        }
        return true;
    }
}
class Transfer extends CommonDBTM {
    public static $rightname = 'transfer';
    /** Panne simulée : 'silence' (le cœur annule et n'en dit rien), 'pc32' (seulement pour ce PC), 'exception', '' (réussi). */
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
        foreach (self::$panne === 'silence' ? [] : ($items['Computer'] ?? []) as $id) {
            if (self::$panne !== 'pc' . $id) {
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
class PluginGlpiinventoryTaskjobstate { const PREPARED = 0; const SERVER_HAS_SENT_DATA = 1; const AGENT_HAS_SENT_DATA = 2; }
class PluginGlpiinventoryIPRange extends CommonDBTM { static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_ipranges'; } }
class PluginPrintgestionCollectsetup {
    const METHODS     = ['networkdiscovery' => 'NETWORKDISCOVERY', 'networkinventory' => 'NETWORKINVENTORY'];
    const RANGE_TYPE  = 'PluginGlpiinventoryIPRange';
    const NAME_PREFIX = 'Print Gestion · ';
    static function isAvailable(): bool { return true; }
    static function getIds(?string $json): array { return array_values(array_filter(array_map('intval', importArrayFromDB((string) $json)))); }
    static function getTaskIds($racc, string $method): array { return self::getIds((string) $racc->fields[$method === 'networkdiscovery' ? 'discovery_tasks' : 'inventory_tasks']); }
    static function getNextContact($agent): array { return ['deadline' => '2026-11-07 12:00:00']; }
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
class PluginPrintgestionCollectview {
    static function rebuild(): void { trace('vues refaites'); }
    static function requestRebuild(): void { trace('vues demandées'); }
}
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
    public static int $files = 0;
    static function countActive(int $entities_id = 0): int { return self::$files; }
    static function readList(string $key): array { return ['raw' => json_encode(self::$list), 'list' => self::$list]; }
    static function writeList(string $key, array $state, array $list): bool { self::$list = $list; return true; }
}
class PluginPrintgestionProbe {
    const PROBES = [12, 13, 14, 15];
    static function isUsedByPrintgestion(int $agents_id): bool { return in_array($agents_id, self::PROBES, true); }
    static function getProbeAgentIds(array $coverage): array { return self::PROBES; }
}
class PluginPrintgestionDirecttarget {
    static function canEdit(): bool { return true; }
    static function getOwnJobs($racc): array { return []; }
    static function countEligible(int $raccordements_id): int { return 0; }
}
class PluginPrintgestionAgentsetting {
    static function getHostName(array $agent): string { global $DB; return (string) ($DB->row('glpi_computers', (int) $agent['items_id'])['name'] ?? ''); }
    static function getPageURL(?int $agents_id = null): string { return '/front/sondes.php' . ($agents_id !== null ? '?id=' . $agents_id : ''); }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['agentdeploy', 'entityscope', 'raccordement', 'printerexclusion', 'probekey', 'probeevent', 'probecommand', 'tagrename', 'ui', 'probemove'] as $name) {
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
    Entity::$hook      = false;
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

// ── Fichiers d'installation et liens encore valables à la source ──────────────
move_reset();
PluginPrintgestionAgenttoken::$files = 2;
$files = array_column($M::buildPlan(12, 9)['warnings'], 1);
PluginPrintgestionAgenttoken::$files = 0;
$check('fichiers déjà donnés : refusés à l\'ouverture, à refaire depuis la cible, jamais « arrivera dans »', [
    count(preg_grep('/^2 fichiers ou liens .*CABINETDEMO.* refusés à l\'ouverture : refaites-en depuis « MAIRIEEXEMPLE »\.$/u', $files)), preg_grep('/arrivera/u', $files),
], [1, []]);

// ── Sonde repartie plus loin : chaque entité quittée dit où elle est ──────────
move_reset();
$go();
$aged = static function (string $date) use ($M): void {
    $write = new ReflectionMethod($M, 'writeState');
    $write->setAccessible(true);
    $write->invoke(null, ['finished' => $date] + $M::readState(12));
};
$gone = static fn(int $id): ?array => ($d = $M::getDeparture($id)) === null ? null : [$d['target'], $d['tag'], $d['date']];
$aged('2026-11-01 08:00:00');
$first = $gone(5);
$DB->update('glpi_entities', ['tag' => null], ['id' => 7]);
$DB->delete('glpi_agents', ['id' => 13]);
$DB->update('glpi_printers', ['entities_id' => 7], ['entities_id' => 9]);
$DB->update('glpi_plugin_printgestion_raccordementips', ['items_entities_id' => 7, 'result' => 'wrong_entity'], []);
$plan   = $M::buildPlan(12, 7);
$result = $M::start(12, 7, $plan['signature']);
$aged('2026-11-02 08:00:00');
$check('A vers B puis B vers C : A garde son départ et mène à C, B aussi', [$first, $result['ok'], $gone(5), $gone(9), $gone(7)], [
    [9, 'CABINETDEMO', '2026-11-01 08:00:00'], true, [7, 'CABINETDEMO', '2026-11-02 08:00:00'], [7, 'CABINETDEMO', '2026-11-02 08:00:00'], null,
]);
$check('fichiers de la 1.0.4 faits avant : le TAG a quitté A et B', [
    $M::hasLeftSince(5, (int) strtotime('2026-10-31 08:00:00'), 'NOUVEAU'), $M::hasLeftSince(9, (int) strtotime('2026-10-31 08:00:00'), 'NOUVEAU'), $M::hasLeftSince(5, (int) strtotime('2026-11-03 08:00:00'), 'NOUVEAU'),
    $M::hasLeftSince(5, (int) strtotime('2026-10-31 08:00:00'), 'CABINETDEMO'),
], [true, true, false, false]);
// Troisième départ interrompu puis oublié : l'état de la sonde s'en va, pas les départs déjà faits.
$begin = new ReflectionMethod($M, 'writeStates');
$begin->setAccessible(true);
$begin->invoke(null, [12 => $M::buildPlan(12, 9)]);
$where_to = [[7, 'CABINETDEMO', '2026-11-02 08:00:00'], [7, 'CABINETDEMO', '2026-11-02 08:00:00']];
$check('départ suivant interrompu, puis oublié : rien de perdu', [[$gone(5), $gone(9)], $M::forget(12)['ok'], $M::readState(12), [$gone(5), $gone(9)]], [$where_to, true, null, $where_to]);

// ── Bloc 3 d'une entité sans sonde : le fichier du bloc 2 seulement s'il y en a un ──
$probes = static function (?string $tag): string {
    $entity         = new Entity();
    $entity->fields = ['id' => 5, 'tag' => $tag];
    $show           = new ReflectionMethod(PluginPrintgestionRaccordement::class, 'showEntityProbes');
    $show->setAccessible(true);
    ob_start();
    $show->invoke(null, $entity, true);
    return html_entity_decode((string) ob_get_clean(), ENT_QUOTES);
};
$check('aucune sonde : « lancer le fichier du bloc 2 » seulement si l\'entité a un TAG', [str_contains($probes('CABINETDEMO'), 'lancer le fichier du bloc 2'), str_contains($probes(null), 'Aucune pour l\'instant.<'), str_contains($probes(null), 'bloc 2')], [true, true, false]);

// ── Bloc « Déplacer une sonde » d'une entité : « La faire venir ici » ─────────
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

// ── Plusieurs sondes d'un même geste (1.0.5) ──────────────────────────────────
/**
 * Deux autres sondes de CABINETDEMO au même TAG : PC-ATELIER (agent 14, PC 32) et PC-STOCK (agent 15, PC 33), chacune avec
 * sa plage, ses deux tâches, son raccordement et sa clé. PC-ATELIER relève aussi la plage 3 de PC-ACCUEIL.
 */
function group_reset(int $entities_id = 5, string $tag = 'CABINETDEMO'): void {
    global $DB;

    move_reset();
    foreach ([14 => ['PC-ATELIER', '[{"PluginGlpiinventoryIPRange":"4"},{"PluginGlpiinventoryIPRange":"3"}]'], 15 => ['PC-STOCK', '[{"PluginGlpiinventoryIPRange":"5"}]']] as $id => [$pc, $targets]) {
        $e        = $id === 14 ? $entities_id : 5;
        $of_agent = ['agents_id' => $id, 'entities_id' => $e];
        $range    = $id - 10;
        $DB->tables['glpi_agents'][]                        = ['id' => $id, 'name' => $pc . '-2026', 'deviceid' => $pc . '-2026', 'entities_id' => $e, 'tag' => $id === 14 ? $tag : 'CABINETDEMO', 'itemtype' => 'Computer', 'items_id' => $id + 18];
        $DB->tables['glpi_computers'][]                     = ['id' => $id + 18, 'name' => $pc, 'entities_id' => $e, 'locations_id' => 0];
        $DB->tables['glpi_plugin_glpiinventory_ipranges'][] = ['id' => $range, 'name' => "Print Gestion · CABINETDEMO · 10.0.$range.1 – 10.0.$range.254", 'entities_id' => $e, 'ip_start' => "10.0.$range.1", 'ip_end' => "10.0.$range.254"];
        foreach (['networkdiscovery' => $id * 10 + 1, 'networkinventory' => $id * 10 + 2] as $method => $tasks_id) {
            $DB->tables['glpi_plugin_glpiinventory_tasks'][]    = ['id' => $tasks_id, 'name' => "Print Gestion · $method · CABINETDEMO · $pc", 'entities_id' => $e, 'is_active' => 1];
            $DB->tables['glpi_plugin_glpiinventory_taskjobs'][] = ['id' => $tasks_id, 'plugin_glpiinventory_tasks_id' => $tasks_id, 'entities_id' => $e, 'method' => $method, 'restrict_to_task_entity' => 1,
                'targets' => $targets, 'actors' => '[{"Agent":"' . $id . '"}]'];
        }
        $DB->tables['glpi_plugin_printgestion_raccordements'][] = $of_agent + ['id' => $id - 12, 'status' => 'closed', 'ipranges' => "[$range]", 'discovery_tasks' => "[{$id}1]", 'inventory_tasks' => "[{$id}2]", 'created_items' => '[]'];
        $DB->tables['glpi_plugin_printgestion_probekeys'][]     = $of_agent + ['id' => $id, 'computer' => $pc, 'last_contact' => '2026-11-07 09:37:00'];
    }
}
/** Où en est chaque sonde : entités (sans doublon) de son agent, son PC, ses plages, ses tâches, son raccordement et sa clé. */
$places = static function (array $ids): array {
    global $DB;
    $out = [];
    foreach ($ids as $id) {
        $own      = $id === 12 ? [30, [1, 2], [21, 22], 1, 2] : [$id + 18, [$id - 10], [$id * 10 + 1, $id * 10 + 2], $id - 12, $id];
        $out[$id] = array_values(array_unique(array_merge(
            [$DB->row('glpi_agents', $id)['entities_id'], $DB->row('glpi_computers', $own[0])['entities_id'], $DB->row('glpi_plugin_printgestion_raccordements', $own[3])['entities_id'], $DB->row('glpi_plugin_printgestion_probekeys', $own[4])['entities_id']],
            array_map(static fn(int $r) => $DB->row('glpi_plugin_glpiinventory_ipranges', $r)['entities_id'], $own[1]),
            array_map(static fn(int $t) => $DB->row('glpi_plugin_glpiinventory_tasks', $t)['entities_id'], $own[2])
        )));
    }
    return $out;
};
$tags     = static function (): array { global $DB; return array_column($DB->tables['glpi_entities'], 'tag', 'id'); };
$go_group = static fn(array $ids): array => $M::start($ids, 9, $M::buildGroup($ids, 9)['signature']);
$ALL      = [12, 14, 15];

group_reset();
$DB->tables['glpi_agents'][] = ['id' => 16, 'name' => 'PC-BUREAU', 'deviceid' => 'PC-BUREAU', 'entities_id' => 5, 'tag' => 'CABINETDEMO', 'itemtype' => 'Computer', 'items_id' => 0];
$plan = $M::buildPlan(12, 9);
$check('une sonde seule, deux autres au même TAG : bloqué, et on peut les ajouter ; un agent qui n\'est pas une sonde reste un blocage à part', [
    $plan['can_run'], $plan['add'], count($plan['steps'][1]['blockers']), str_contains($plan['steps'][1]['blockers'][0], '« PC-ATELIER », « PC-STOCK »'), str_contains($plan['steps'][1]['blockers'][1], '1 autre agent') && str_contains($plan['steps'][1]['blockers'][1], '(PC-BUREAU)'),
], [false, [14, 15], 2, true, true]);
$group = $M::buildGroup($ALL, 9);
$check('les trois ensemble : plus que l\'agent qui n\'est pas une sonde', [$group['can_run'], $group['plans'][12]['add'], count($group['plans'][12]['steps'][1]['blockers'])], [false, [], 1]);

group_reset();
$check('une seule des trois : la plage commune bloque aussi', [$M::buildPlan(14, 9)['steps'][3]['status'], $go_group([14])['ok'], $places($ALL)], ['blocked', false, [12 => [5], 14 => [5], 15 => [5]]]);
$group = $M::buildGroup($ALL, 9);
$check('trois sondes : possible, le TAG part une fois, avec la première', [$group['can_run'], array_keys($group['plans']), array_map(static fn(array $p): string => $p['steps'][1]['status'], $group['plans'])],
    [true, $ALL, [12 => 'todo', 14 => 'already', 15 => 'already']]);
$result = $M::start($ALL, 9, $group['signature']);
$check('trois sondes déplacées, TAG écrit une seule fois, plage commune déplacée une fois et renommée', [
    $result['ok'], str_starts_with($result['message'], '3 sondes déplacées'), $places($ALL), $tags(), count(preg_grep('/^TAG de/', $TRACE)), $DB->row('glpi_plugin_glpiinventory_ipranges', 3), PluginPrintgestionLogger::$errors, PluginPrintgestionLogger::$locks,
], [true, true, [12 => [9], 14 => [9], 15 => [9]], [0 => null, 5 => null, 7 => 'AUTRECLIENT', 9 => 'CABINETDEMO'], 2,
    ['id' => 3, 'name' => 'Print Gestion · MAIRIEEXEMPLE · 10.0.3.1 – 10.0.3.254', 'entities_id' => 9, 'ip_start' => '10.0.3.1', 'ip_end' => '10.0.3.254'], [], []]);
$check('l\'une après l\'autre, dans l\'ordre de l\'aperçu', array_values(array_map(static fn(string $t): string => explode(' (', $t)[0], preg_grep('/^agent|revérifié/', $TRACE))),
    ['agent → 9', 'raccordement 1 revérifié depuis 9', 'agent → 9', 'raccordement 2 revérifié depuis 9', 'agent → 9', 'raccordement 3 revérifié depuis 9']);

// Arrêt sur la deuxième : la première est faite, la troisième attend, la reprise va au bout.
group_reset();
Transfer::$panne = 'pc32';
$result = $go_group($ALL);
$steps  = static fn(): array => array_map(static fn(int $id): array => [($M::readState($id)['finished'] ?? null) !== null, $M::readState($id)['failed'] ?? null, $M::readState($id)['next'] ?? null], $ALL);
$check('la deuxième s\'arrête : le message la nomme, rien n\'est fait sur la troisième', [$result['ok'], str_starts_with($result['message'], '« PC-ATELIER » : '), $steps(), $places($ALL)[12], $places($ALL)[15], PluginPrintgestionLogger::$locks],
    [false, true, [[true, 0, 7], [false, 2, 2], [false, 0, 1]], [9], [5], []]);
$TRACE = [];
$check('reprise : ni la troisième avant la deuxième, ni la première déjà faite, ni une autre étape', [$M::resume(15, 1)['ok'], $M::resume(12, 7)['ok'], $M::resume(14, 3)['ok'], $go_group([15])['ok'], $TRACE], [false, false, false, false, []]);
PluginPrintgestionLogger::$foreign = ['probemove_15'];
$check('une sonde du geste occupée ailleurs : reprise et oubli refusés, aucun verrou gardé', [$M::resume(14, 2)['ok'], $M::forget(14)['ok'], PluginPrintgestionLogger::$locks], [false, false, []]);
PluginPrintgestionLogger::$foreign = [];
Transfer::$panne = '';
$check('cause levée : la reprise finit la deuxième, puis la troisième', [$M::resume(14, 2)['ok'], $places($ALL), $tags()[9], PluginPrintgestionLogger::$locks], [true, [12 => [9], 14 => [9], 15 => [9]], 'CABINETDEMO', []]);

// Oubli : la sonde arrêtée et celles qui attendaient, pas celle qui a fini.
group_reset();
Transfer::$panne = 'pc32';
$go_group($ALL);
Transfer::$panne = '';
$result = $M::forget(15);
$check('oublié : les deux qui n\'ont pas fini, et un nouvel aperçu les reprend ensemble', [$result['ok'], $result['url'], $M::readState(12) !== null, $M::readState(14), $M::readState(15), $go_group([14, 15])['ok'], $places($ALL)],
    [true, $M::getMoveUrl([14, 15]), true, null, null, true, [12 => [9], 14 => [9], 15 => [9]]]);

// Toutes les sondes contrôlées avant de toucher au TAG, à la reprise comprise.
group_reset();
$signature = $M::buildGroup($ALL, 9)['signature'];
$DB->insert('glpi_contract_items', ['itemtype' => 'Computer', 'items_id' => 33]);
$check('contrat lié au dernier PC après l\'aperçu : refusé, rien n\'est écrit', [$M::start($ALL, 9, $signature)['ok'], $go_group($ALL)['ok'], $places($ALL), $tags()[5], $DB->tables['glpi_configs'], $TRACE], [false, false, [12 => [5], 14 => [5], 15 => [5]], 'CABINETDEMO', [], []]);
$DB->delete('glpi_contract_items', ['items_id' => 33]);
Entity::$refuse = 9;
$go_group($ALL);
Entity::$refuse = 0;
$DB->insert('glpi_contract_items', ['itemtype' => 'Computer', 'items_id' => 33]);
$TRACE  = [];
$result = $M::resume(12, 1);
$check('reprise au TAG, le dernier PC ne pourrait plus suivre : arrêté avant d\'y toucher, et la sonde est nommée', [$result['ok'], str_contains($result['message'], '« PC-STOCK »'), $tags()[5], $TRACE], [false, true, 'CABINETDEMO', []]);

// Ce qui bloque l'ensemble.
group_reset(5, 'ATELIER');
$group = $M::buildGroup([12, 14], 9);
$check('deux TAG différents vers la même entité : bloqué, chaque sonde nommée avec le sien', [$group['can_run'], count($group['blockers']), str_contains($group['blockers'][0], '« PC-ATELIER » (TAG « ATELIER »)'), $go_group([12, 14])['ok'], $places([12, 14])],
    [false, 1, true, false, [12 => [5], 14 => [5]]]);
group_reset(9);
$group = $M::buildGroup($ALL, 9);
$check('une sonde déjà dans la cible : écartée et dite ; choisie avec les autres, son TAG ne les bloque plus', [$group['there'], array_keys($group['plans']), $group['can_run'], $M::buildGroup([12, 15], 9)['can_run'], $M::buildGroup([12, 15], 9)['plans'][12]['add']], [[14 => 'PC-ATELIER'], [12, 15], true, false, [14]]);
$check('lancées sans elle : elle ne bouge pas', [$go_group($ALL)['ok'], $places($ALL), $M::readState(14)], [true, [12 => [9], 14 => [9], 15 => [9]], null]);
$check('toutes déjà dans la cible : rien à lancer', [$M::buildGroup([14], 9)['plans'] !== [], $M::start([14], 9, $M::buildGroup([14], 9)['signature'])['ok']], [true, false]);
group_reset();
$DB->update('glpi_plugin_glpiinventory_ipranges', ['ip_start' => '10.0.1.1', 'ip_end' => '10.0.1.254'], ['id' => 5]);
$group = $M::buildGroup($ALL, 9);
$check('deux plages aux mêmes adresses, une par sonde : bloqué avant le départ', [$group['can_run'], count($group['blockers']), str_contains($group['blockers'][0], '10.0.1.1 – 10.0.1.254')], [false, 1, true]);
group_reset(7);
$DB->update('glpi_entities', ['tag' => 'NULL'], ['id' => 5]);
$DB->update('glpi_entities', ['tag' => 'CABINETDEMO'], ['id' => 7]);
$group = $M::buildGroup($ALL, 9);
$check('deux entités de départ : la sonde de celle qui porte le TAG part la première, et tout suit', [array_keys($group['plans']), $M::start($ALL, 9, $group['signature'])['ok'], $places($ALL), $tags()],
    [[14, 12, 15], true, [12 => [9], 14 => [9], 15 => [9]], [0 => null, 5 => null, 7 => null, 9 => 'CABINETDEMO']]);

// Refus, verrous, droits.
group_reset();
$signature = $M::buildGroup($ALL, 9)['signature'];
$DB->update('glpi_plugin_glpiinventory_ipranges', ['name' => 'Print Gestion · CABINETDEMO · renommée'], ['id' => 5]);
$check('la situation d\'une seule sonde a changé : tout est refusé', [$M::start($ALL, 9, $signature)['ok'], $DB->tables['glpi_configs'], $TRACE], [false, [], []]);
PluginPrintgestionLogger::$foreign = ['probemove_15'];
$check('une sonde occupée ailleurs : refusé, les verrous déjà pris sont rendus', [$go_group($ALL)['ok'], PluginPrintgestionLogger::$locks, $DB->tables['glpi_configs']], [false, [], []]);
PluginPrintgestionLogger::$foreign = [];
$DB->tables['glpi_entities'][] = ['id' => 99, 'entities_id' => 0, 'completename' => 'Hors des droits', 'tag' => null];
$DB->update('glpi_plugin_printgestion_raccordements', ['entities_id' => 99], ['id' => 3]);
$check('une sonde hors des droits : tout est refusé', [$go_group($ALL)['ok'], $DB->tables['glpi_configs'], $TRACE], [false, [], []]);
$check('plus de dix sondes : refusé', [$M::start(range(1, 11), 9, 'x')['ok'], $DB->tables['glpi_configs']], [false, []]);

// Coupé à chaque écriture : le TAG sur une seule entité, et la reprise va au bout.
foreach (['erreur' => 'erreur SQL', 'perdue' => 'connexion perdue'] as $mode => $label) {
    $wrong = [];
    for ($n = 1; $n < 500; $n++) {
        group_reset();
        $signature    = $M::buildGroup([12, 14, 15], 9)['signature'];
        $DB->writes   = 0;
        $DB->cut_mode = $mode;
        $DB->cut_at   = $n;
        $result       = $M::start($ALL, 9, $signature);
        if ($DB->writes < $n) {
            break;
        }
        $DB->revive();
        PluginPrintgestionLogger::$locks = [];
        $safe = count(array_keys($tags(), 'CABINETDEMO', true)) === 1;
        $left = array_values(array_filter($ALL, static fn(int $id): bool => ($M::readState($id)['finished'] ?? null) === null));
        if (!$result['ok']) {
            // Rien d'écrit : un nouveau lancement. Sinon les trois états sont là, et la première qui n'a pas fini reprend.
            $result = $DB->tables['glpi_configs'] === [] ? $go_group($ALL) : $M::resume($left[0], (int) $M::readState($left[0])['next']);
        }
        if (!$safe || !$result['ok'] || $places($ALL) !== [12 => [9], 14 => [9], 15 => [9]]) {
            $wrong[] = $n;
        }
    }
    $check("trois sondes, $label à chacune des écritures : TAG sur une seule entité, la reprise les amène toutes", [$wrong, $n > 60], [[], true]);
}

// Calcul des vues (tout le parc) : une fois pour le geste, avec la dernière sonde ; demandé après les autres, au cas où il s'arrêterait.
group_reset();
$go_group($ALL);
$check('vues recalculées une seule fois, à la fin ; demandées après les autres sondes', [array_values(array_map(static fn(string $t): string => explode(' (', $t)[0], preg_grep('/^vues/', $TRACE))), str_starts_with(end($TRACE), 'vues refaites')],
    [['vues demandées', 'vues demandées', 'vues refaites'], true]);

// Agent purgé pendant l'arrêt (nettoyage natif des agents anciens) : il ne retient pas les autres sondes du geste.
$purge = static function (int $id): void {
    global $DB;
    $DB->tables['glpi_agents'] = array_values(array_filter($DB->tables['glpi_agents'], static fn(array $a): bool => (int) $a['id'] !== $id));
};
group_reset();
Transfer::$panne = 'pc32';
$go_group($ALL);
Transfer::$panne = '';
$purge(14);
$check('la sonde arrêtée est purgée : la suivante reprend, et finit', [$M::resume(15, 1)['ok'], $places([15]), ($M::readState(15)['finished'] ?? null) !== null], [true, [15 => [9]], true]);
group_reset();
Entity::$refuse = 9;
$go_group($ALL);
Entity::$refuse = 0;
$purge(15);
$check('une sonde qui attendait est purgée : le TAG part quand même, les autres suivent', [$M::resume(12, 1)['ok'], $places([12, 14]), $tags()[9]], [true, [12 => [9], 14 => [9]], 'CABINETDEMO']);
group_reset();
Entity::$refuse = 9;
$go_group($ALL);
Entity::$refuse = 0;
$purge(12);
$check('la sonde qui portait le TAG est purgée avant qu\'il parte : la suivante l\'emporte', [$M::resume(14, 1)['ok'], $places([14, 15]), $tags()], [true, [14 => [9], 15 => [9]], [0 => null, 5 => null, 7 => 'AUTRECLIENT', 9 => 'CABINETDEMO']]);

// Droits : on n'oublie pas pour une sonde qu'on ne voit pas.
group_reset();
Transfer::$panne = 'pc32';
$go_group($ALL);
Transfer::$panne               = '';
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 5, 'is_recursive' => 0], ['id' => 9, 'is_recursive' => 0]]];
$DB->update('glpi_agents', ['entities_id' => 99], ['id' => 14]);
$check('une sonde du geste hors des droits : oubli refusé, aucun état effacé', [$M::forget(15)['ok'], $M::readState(14) !== null, $M::readState(15) !== null, PluginPrintgestionLogger::$locks], [false, true, true, []]);

// Une même sonde peut avoir deux plages aux mêmes adresses : seule, elle part ; avec d'autres, aussi.
group_reset();
$DB->update('glpi_plugin_glpiinventory_ipranges', ['ip_start' => '10.0.1.1', 'ip_end' => '10.0.1.254'], ['id' => 2]);
$check('deux plages aux mêmes adresses sur une seule sonde : ne bloque pas le geste', [$M::buildGroup($ALL, 9)['blockers'], $M::buildGroup($ALL, 9)['can_run']], [[], true]);

// ── Action massive « Déplacer vers… » ─────────────────────────────────────────
group_reset();
$check('proposée sur les agents et les sondes du module, avec les droits seulement, jamais par l\'API', [
    array_keys($M::getMassiveActions('Agent')), array_keys($M::getMassiveActions('PluginPrintgestionSonde')), $M::getMassiveActions('Computer'), ($API = true) ? $M::getMassiveActions('Agent') : null,
], [["$M:move"], ["$M:move"], [], []]);
$API             = false;
Session::$denied = ['plugin_printgestion_deploiement'];
$check('sans le droit Déploiement en modification : absente', $M::getMassiveActions('Agent'), []);
Session::$denied = ['rule_import'];
$subform = static function (array $ids) use ($M): string {
    $ma        = new MassiveAction('move', []);
    $ma->items = ['Agent' => array_combine($ids, $ids)];
    ob_start();
    $M::showMassiveActionsSubForm($ma);
    return (string) ob_get_clean();
};
$html = $subform([12, 14, 16]);
$check('fenêtre : la cible et un bouton ; un agent qui n\'est pas une sonde est dit', [str_contains($html, "name='target'"), str_contains($html, '<button>Voir ce qui sera fait'), str_contains($html, '1 agent laissé de côté')], [true, true, true]);
$html = $subform([16, 17]);
$check('aucune sonde choisie : pas de bouton, et ce qui manque est dit (la liste des sondes montre aussi des agents connus par leur seule couverture)', [str_contains($html, '<button>'), str_contains($html, 'de raccordement, de tâche ou de script de sonde Print Gestion')], [false, true]);
Session::$messages = [];
try {
    $M::processMassiveActionsForOneItemtype(new MassiveAction('move', ['target' => '9']), new Agent(), [12 => 12, 14 => 14, 16 => 16]);
    $url = 'aucune redirection';
} catch (FakeRedirect $e) {
    $url = $e->getMessage();
}
$check('lancée : mène à l\'aperçu des sondes choisies, sans rien écrire ni annoncer', [$url, Session::$messages, $TRACE, $DB->tables['glpi_configs']], [$M::getMoveUrl([12, 14], 9), [], [], []]);
$check('l\'adresse d\'une seule sonde ne change pas', [$M::getMoveUrl(12, 9), $M::getMoveUrl([12], 9), $M::getMoveUrl([12, 14])],
    ['/plugins/printgestion/front/probemove.php?agents_id=12&target=9', '/plugins/printgestion/front/probemove.php?agents_id=12&target=9', '/plugins/printgestion/front/probemove.php?agents_id%5B%5D=12&agents_id%5B%5D=14']);

// ── Écrans : résumé, lignes repliées, blocage ouvert ──────────────────────────
$page = static function ($ids, bool $followup = false, int $target = 9) use ($M): string {
    ob_start();
    $M::showPage($ids, $target, $followup);
    return (string) ob_get_clean();
};
$same  = static fn(string $html): string => preg_replace('/pg-info-[0-9a-f]+/', '', $html); // identifiant tiré au sort
$folds = static fn(string $html): array => [preg_match_all("/<details class='list-group-item pg-fold'>/", $html), preg_match_all("/<details class='list-group-item pg-fold' open>/", $html)];
move_reset();
foreach ([5 => 'CABINETDEMO', 9 => 'MAIRIEEXEMPLE'] as $id => $name) {
    $DB->update('glpi_entities', ['completename' => 'Racine > Support > ' . $name], ['id' => $id]);
}
$DB->update('glpi_computers', ['name' => 'PC-<b>ACCUEIL'], ['id' => 30]);
$html = $page(12);
$check('aperçu : résumé en une ligne, six étapes repliées, bouton avant les étapes', [str_contains($html, '1 ordinateur · 3 plages · 2 tâches · 3 imprimantes retrouvées'), $folds($html), strpos($html, "name='start'") < strpos($html, '1. TAG')], [true, [6, 0], true]);
$check('aperçu : noms courts, le chemin complet en bulle seulement ; noms échappés', [str_contains(strip_tags($html), 'Racine > Support') || str_contains(strip_tags($html), 'Racine &gt; Support &gt; MAIRIEEXEMPLE ·'), str_contains($html, "title='Racine &gt; Support &gt; MAIRIEEXEMPLE'"), str_contains($html, 'PC-<b>'), PluginPrintgestionLogger::$errors],
    [false, true, false, []]);
$DB->insert('glpi_contract_items', ['itemtype' => 'Computer', 'items_id' => 30]);
$html = $page(12);
$check('étape bloquée : ouverte d\'office, les autres repliées, bouton éteint', [$folds($html), str_contains($html, "name='start'"), str_contains($html, 'disabled')], [[5, 1], false, true]);
$DB->delete('glpi_contract_items', ['items_id' => 30]);
Transfer::$panne = 'silence';
$go();
$html = $page(12);
$check('suivi d\'un arrêt : étape en erreur ouverte, reprise et oubli en haut', [$folds($html), strpos($html, "name='resume'") < strpos($html, '1. TAG'), str_contains($html, "name='forget'")], [[1, 1], true, true]);
group_reset();
$html = $page(12);
$check('sonde au même TAG : bouton pour ajouter les autres, vers l\'aperçu commun', [str_contains($html, "href='" . str_replace('&', '&amp;', $M::getMoveUrl($ALL, 9)) . "'"), str_contains($html, 'Les ajouter')], [true, true]);
$html = $page($ALL);
$check('trois sondes : une ligne par sonde, repliée ; plage commune comptée une fois', [str_contains($html, '3 ordinateurs · 5 plages · 6 tâches'), $folds($html), str_contains($html, 'Déplacer les 3 sondes')], [true, [3 * 6 + 3, 0], true]);
Transfer::$panne = 'pc32';
$go_group($ALL);
$html = $page($ALL);
$check('suivi commun : la première faite, la deuxième ouverte sur son erreur, la troisième en attente', [str_contains($html, 'Déplacement de 3 sondes'), $folds($html)[1], str_contains($html, "PC-STOCK</span>"), $same($page(15)) === $same($html), substr_count($html, "name='resume'")], [true, 2, true, true, 1]);
$check('une sonde du geste interrompu, avec une autre : dit, avec le suivi, rien à lancer', [str_contains($page([13, 14]), 'déplacement interrompu'), str_contains($page([13, 14]), "name='start'")], [true, false]);
Transfer::$panne = '';
$M::resume(14, 2);
$html = $page(12, true);
$check('suivi terminé : ce qu\'il reste à attendre, sonde par sonde', [substr_count($html, 'Prochain contact de la sonde'), str_contains($html, 'Terminé le'), PluginPrintgestionLogger::$errors], [3, true, []]);

// « Inventaire immédiat » que le PC dit fait : seul un contact de l'agent, depuis, le prouve.
move_reset();
$go();
$contact = static function (int $sent, int $last) use ($page): array {
    global $DB;
    $at = static fn(int $ago): string => date('Y-m-d H:i:s', time() - $ago);
    $DB->update('glpi_plugin_printgestion_probecommands', ['status' => 'done', 'date_sent' => $at($sent), 'date_done' => $at($sent)], ['agents_id' => 12]);
    $DB->update('glpi_agents', ['last_contact' => $at($last)], ['id' => 12]);
    $html = $page(12, true);
    return [preg_match('/« Inventaire immédiat » : [^<]*/u', $html, $m) === 1 ? preg_replace('/\d{4}-\d\d-\d\d \d\d:\d\d:\d\d/', '@', html_entity_decode($m[0], ENT_QUOTES)) : '', preg_match("~href='/front/sondes\.php\?id=12'>Ouvrir la sonde<~", $html) === 1, str_contains($html, 'resté sur une tâche')];
};
$check('« Inventaire immédiat » : fait seulement si l\'agent a contacté GLPI ; sinon attendu, puis quoi envoyer et où', [$contact(1800, 60), $contact(120, 7200), $contact(1800, 7200)], [
    ['« Inventaire immédiat » : fait le @.', false, false],
    ['« Inventaire immédiat » : accepté le @, contact attendu.', false, false],
    ['« Inventaire immédiat » : accepté le @, aucun contact reçu depuis : envoyez « Relancer GLPI Agent ».', true, true],
]);

// Boutons du suivi : jamais vers une sonde que la page refuserait d'ouvrir.
$posted = static fn(string $html, string $button): array => preg_match_all('/name="agents_id" value="(\d+)"[^<]*(?:<input[^>]*>)?<button[^>]*name=\'' . $button . '\'/', $html, $m) ? array_map('intval', $m[1]) : [];
group_reset();
Transfer::$panne = 'pc32';
$go_group($ALL);
Transfer::$panne = '';
$html = $page(15);
$check('suivi arrêté : reprendre et oublier visent la sonde arrêtée', [$posted($html, 'resume'), $posted($html, 'forget')], [[14], [14]]);
$purge(14);
$html = $page(15);
$check('sonde arrêtée purgée : les boutons visent la suivante, dite « en attente »', [$posted($html, 'resume'), $posted($html, 'forget'), str_contains($html, 'PC-ATELIER')], [[15], [15], false]);
group_reset();
Transfer::$panne = 'pc32';
$go_group($ALL);
Transfer::$panne               = '';
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 5, 'is_recursive' => 0], ['id' => 9, 'is_recursive' => 0]]];
$DB->update('glpi_agents', ['entities_id' => 99], ['id' => 14]);
$html = $page(15);
$check('sonde arrêtée hors des droits : ni reprise ni oubli, et la page le dit', [$posted($html, 'resume'), $posted($html, 'forget'), str_contains($html, 'hors de vos droits')], [[], [], true]);

// Suivi terminé, une des sondes transférée depuis dans une entité que l'utilisateur ne voit pas.
group_reset();
$go_group($ALL);
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 5, 'is_recursive' => 0], ['id' => 9, 'is_recursive' => 0]]];
$DB->update('glpi_agents', ['entities_id' => 99], ['id' => 14]);
$html = $page(12, true);
$check('suivi terminé : ce qu\'attend une sonde hors des droits n\'est pas montré', substr_count($html, 'Prochain contact de la sonde'), 2);

// Un avertissement qui ne vaut que pour deux sondes sur trois les nomme.
$merge = new ReflectionMethod($M, 'groupWarnings');
$merge->setAccessible(true);
$one   = static fn(string $pc, array $warnings): array => ['computer_name' => $pc, 'agent_name' => $pc, 'warnings' => $warnings];
$check('avertissement : pour toutes, sans nom ; pour une partie, avec leurs noms', array_column($merge->invoke(null, ['plans' => [
    $one('A', [['warning', 'commun'], ['warning', 'partiel']]), $one('B', [['warning', 'commun'], ['warning', 'partiel']]), $one('C', [['warning', 'commun'], ['info', 'seul']]),
]]), 1), ['commun', '« A », « B » : partiel', '« C » : seul']);

// Déplacement interrompu en 1.0.4, repris après la mise à jour : état sans la liste des sondes du geste.
move_reset();
Transfer::$panne = 'silence';
$go();
Transfer::$panne = '';
$state = array_diff_key($M::readState(12), array_flip(['group', 'companions', 'following', 'printers']));
foreach ($state['ranges'] as $id => $range) {
    unset($state['ranges'][$id]['ips']);
}
$write->invoke(null, $state);
$html = $page(12);
$check('arrêté en 1.0.4 : le suivi s\'affiche, la reprise va au bout', [$posted($html, 'resume'), str_contains($html, '3 plages'), $M::resume(12, 2)['ok'], $where(), PluginPrintgestionLogger::$errors], [[12], true, true, $AFTER, []]);

// ── Changer de TAG (1.0.5) ────────────────────────────────────────────────────
/** Comme le jeu d'au-dessus (une sonde, ou trois au même TAG), avec la règle « entité d'après le TAG » et des scripts qui parlent. */
function change_reset(bool $three = false, ?string $target_tag = null, string $second = 'CABINETDEMO'): void {
    global $DB;

    $three ? group_reset(5, $second) : move_reset();
    Entity::$hook                         = true;
    $DB->tables['glpi_rules']             = [['id' => 1, 'sub_type' => 'RuleImportEntity', 'is_active' => 1, 'ranking' => 1, 'name' => 'TAG']];
    $DB->tables['glpi_rulecriterias']     = [['id' => 1, 'rules_id' => 1, 'criteria' => 'tag', 'condition' => 6, 'pattern' => '/(.+)/']];
    $DB->tables['glpi_ruleactions']       = [['id' => 1, 'rules_id' => 1, 'action_type' => 'regex_result', 'field' => '_affect_entity_by_tag', 'value' => '#0']];
    $DB->tables['glpi_plugin_printgestion_tagrenames'] = [];
    foreach (array_keys($DB->tables['glpi_plugin_printgestion_probekeys']) as $i) {
        $DB->tables['glpi_plugin_printgestion_probekeys'][$i] = ['last_contact' => date('Y-m-d H:i:s', time() - 600), 'sonde_version' => 5] + $DB->tables['glpi_plugin_printgestion_probekeys'][$i];
    }
    foreach ($DB->tables['glpi_plugin_glpiinventory_taskjobs'] as $i => $job) {
        // Chaque sonde a ses plages à elle : les plages communes ne sont pas le sujet.
        $DB->tables['glpi_plugin_glpiinventory_taskjobs'][$i]['targets'] = str_replace(',{"PluginGlpiinventoryIPRange":"3"}]', ']', $job['targets']);
    }
    $DB->tables['glpi_plugin_printgestion_raccordements'][0]['ipranges'] = '[1,2,3]';
    if ($target_tag !== null) {
        $DB->tables['glpi_entities'][3]['tag'] = $target_tag;
    }
}
$T      = 'PluginPrintgestionTagrename';
/** AUTRECLIENT (7) sans TAG ni sonde ; et aucune imprimante retrouvée, que la sonde perdrait en repartant. */
$free7  = static function (): void {
    global $DB;
    $DB->update('glpi_entities', ['tag' => null], ['id' => 7]);
    $DB->tables['glpi_agents'] = array_values(array_filter($DB->tables['glpi_agents'], static fn(array $a): bool => $a['id'] !== 13));
    $DB->tables['glpi_plugin_printgestion_raccordementips'] = [];
};
$change = static fn($ids, string $tag = '', int $to = 9): array => $M::start($ids, $to, $M::buildGroup((array) $ids, $to, $tag)['signature'], $tag);
/** Entité où GLPI range ce que ce PC envoie (inventaire, découverte, relevé : même règle, mêmes données). 0 : par défaut. */
$arrives = static function (int $id, ?string $tag = null) use ($T): int {
    global $DB;
    $agent = $DB->row('glpi_agents', $id);
    $sent  = $tag ?? (string) $agent['tag'];
    $sent  = $T::prepareRuleInput(['values' => ['input' => ['tag' => $sent, 'deviceid' => $agent['deviceid']]]])['tag'] ?? $sent;
    $owner = $sent === '' ? [] : $DB->request(['FROM' => 'glpi_entities', 'WHERE' => ['tag' => $sent]])->rows();
    return count($owner) === 1 ? (int) $owner[0]['id'] : 0;
};
/** GLPI Agent contacte GLPI avec ce TAG : GLPI met l'agent à jour, puis appelle le crochet du plugin. */
$contact = static function (int $id, string $tag) use ($T): void {
    global $DB;
    $before = $DB->row('glpi_agents', $id)['tag'];
    $DB->update('glpi_agents', ['tag' => $tag], ['id' => $id]);
    $item            = new Agent();
    $item->getFromDB($id);
    $item->oldvalues = $before !== $tag ? ['tag' => $before] : ['last_contact' => ''];
    $T::onAgentChange($item);
};
$pending = static function (): array {
    global $DB;
    return array_values(array_map(static fn(array $r): array => [$r['agents_id'], $r['entities_id'], $r['old_tag'], $r['new_tag']],
        array_filter($DB->tables['glpi_plugin_printgestion_tagrenames'], static fn(array $r): bool => ($r['agents_id'] ?? 0) > 0 && empty($r['date_end']))));
};
$order = static function (int $id) use ($T): ?array { global $DB; $a = $DB->row('glpi_agents', $id); return $T::getOrder((int) $a['entities_id'], (string) $a['tag'], $id); };
$give  = static fn(int $id, string $tag): bool => PluginPrintgestionAgentdeploy::createTag($id, $tag)['ok'];
$says  = static fn(array $plan): string => implode(' ', $plan['steps'][1]['lines']);
$stops = static fn(array $plan): string => implode(' ', $plan['steps'][1]['blockers']);

// Le cas réel : une sonde, une cible sans TAG, l'entité de départ libérée.
change_reset();
$group = $M::buildGroup([12], 9, '');
$plan  = $group['plans'][12];
$check('changer de TAG, cible sans TAG : le nom de la cible est proposé, possible', [$group['new_tag'], $group['can_run'], $plan['steps'][1]['status'], $plan['steps'][1]['blockers']], ['MAIRIEEXEMPLE', true, 'todo', []]);
$check('aperçu : ce qui est écrit dans GLPI et ce qui part au PC', [str_contains($says($plan), 'Poser le TAG « MAIRIEEXEMPLE » sur « MAIRIEEXEMPLE ».'), str_contains($says($plan), 'Retirer le TAG « CABINETDEMO » de « CABINETDEMO ».'),
    str_contains($says($plan), 'Envoyer le TAG « MAIRIEEXEMPLE » au PC, à la place de « CABINETDEMO »'), str_contains($says($plan), '30 minutes au plus')], [true, true, true, true]);
$check('aperçu : rien n\'est écrit', [$where(), $TRACE, $pending(), $DB->tables['glpi_configs']], [$BEFORE, [], [], []]);
$result = $M::start(12, 9, $group['signature'], 'MAIRIEEXEMPLE');
$check('déplacée, nouveau TAG sur la cible, entité de départ libérée', [$result['ok'], $where(), $pending(), PluginPrintgestionLogger::$errors, PluginPrintgestionLogger::$locks],
    [true, ['tag' => [null, 'MAIRIEEXEMPLE']] + $AFTER, [[12, 9, 'CABINETDEMO', 'MAIRIEEXEMPLE']], [], []]);
$check('la sonde reçoit le nouveau TAG, une fois dans la cible', $order(12), ['value' => 'MAIRIEEXEMPLE', 'from' => 'CABINETDEMO']);
$check('pas d\'« Inventaire immédiat » : il occuperait l\'agent au passage qui pose le TAG', $DB->tables['glpi_plugin_printgestion_probecommands'], []);
$DB->tables['glpi_agents'][] = ['id' => 40, 'name' => 'PC-NEUF', 'deviceid' => 'PC-NEUF', 'entities_id' => 7, 'tag' => 'AUTRECLIENT', 'itemtype' => 'Computer', 'items_id' => 0];
$check('avant la réception, l\'ancien TAG : cette sonde va dans la cible, un autre PC n\'y est pas mené', [$arrives(12), $arrives(40, 'CABINETDEMO')], [9, 0]);
$check('avant la réception : l\'ancien TAG ne se donne pas encore à une autre entité', [$give(7, 'CABINETDEMO'), $tags()[7]], [false, 'AUTRECLIENT']);
$DB->update('glpi_entities', ['tag' => 'CABINETDEMO'], ['id' => 7]);
$check('donné quand même sur la fiche native : la sonde va toujours dans la cible, les autres PC là où mène ce TAG', [$arrives(12), $arrives(40, 'CABINETDEMO')], [9, 7]);
$DB->update('glpi_entities', ['tag' => 'AUTRECLIENT'], ['id' => 7]);
$contact(12, 'CABINETDEMO');
$check('un contact avec l\'ancien TAG n\'est pas une réception', count($pending()), 1);
$contact(12, 'mairieexemple'); // la casse ne compte pas
$check('reçu : plus rien à envoyer ni à traduire', [$pending(), $order(12), $arrives(12)], [[], null, 9]);
$DB->update('glpi_entities', ['tag' => ''], ['id' => 7]); // « Créer le TAG » ne remplace pas un TAG déjà posé
$check('reçu : l\'ancien TAG se donne à une autre entité, et y mène, ce PC compris', [$give(7, 'CABINETDEMO'), $arrives(40, 'CABINETDEMO'), $arrives(12, 'CABINETDEMO'), $arrives(12)], [true, 7, 7, 9]);

// Configuration du PC remise comme avant (sauvegarde restaurée), l'ancien TAG n'étant à personne : rangé et renvoyé.
change_reset();
$change(12);
$contact(12, 'MAIRIEEXEMPLE');
$contact(12, 'CABINETDEMO');
$check('déjà reçu, puis ancien TAG revenu sur le PC : toujours dans la cible, et renvoyé', [$arrives(12), $order(12)], [9, ['value' => 'MAIRIEEXEMPLE', 'from' => 'CABINETDEMO']]);

// TAG saisi, TAG de la cible, TAG refusés.
change_reset();
$check('TAG saisi : c\'est lui, espaces ôtés', [$change(12, ' MAIRIE-2 ')['ok'], $tags()[9], $pending()], [true, 'MAIRIE-2', [[12, 9, 'CABINETDEMO', 'MAIRIE-2']]]);
change_reset(false, 'MAIRIE');
$group = $M::buildGroup([12], 9, 'SAISI');
$check('la cible a son TAG : c\'est le sien, sans le toucher', [$group['new_tag'], str_contains($says($group['plans'][12]), '« MAIRIEEXEMPLE » garde son TAG « MAIRIE ».'), $change(12)['ok'], $where()['tag'], $where()['pc'], $pending(), preg_grep('/^TAG de 9/', $TRACE)],
    ['MAIRIE', true, true, [null, 'MAIRIE'], 9, [[12, 9, 'CABINETDEMO', 'MAIRIE']], []]);
change_reset(false, 'cabinet demo');
$check('TAG de la cible invalide : bloqué, dit où le corriger', [str_contains($stops($M::buildGroup([12], 9, '')['plans'][12]), 'corrigez-le sur sa fiche'), $change(12)['ok'], $where()['pc']], [true, false, 5]);
change_reset(false, 'AUTRECLIENT');
$check('TAG de la cible porté aussi par une autre entité : bloqué', [str_contains($stops($M::buildGroup([12], 9, '')['plans'][12]), 'aussi porté par une autre entité'), $change(12)['ok']], [true, false]);
$refused = static function (string $tag, string $why) use ($M, $change, $stops, $where, $pending): array {
    global $DB, $TRACE;
    $plan = $M::buildGroup([12], 9, $tag)['plans'][12];
    return [$plan['can_run'], str_contains($stops($plan), $why), $change(12, $tag)['ok'], $where()['pc'], $pending(), $TRACE, $DB->tables['glpi_configs']];
};
$NO = [false, true, false, 5, [], [], []];
change_reset();
$check('TAG saisi invalide : bloqué', $refused('MAIRIE DEMO', 'invalide'), $NO);
$check('TAG déjà celui d\'une autre entité, casse différente : bloqué, elle est nommée', $refused('autreclient', 'déjà celui de « AUTRECLIENT »'), $NO);
$check('TAG de l\'entité de départ : bloqué, le garder est l\'autre choix', $refused('CABINETDEMO', 'déjà celui de « CABINETDEMO »'), $NO);
$DB->update('glpi_agents', ['tag' => 'RESTE'], ['id' => 13]);
$check('TAG encore envoyé par un PC d\'une autre entité : bloqué', $refused('RESTE', 'encore utilisé par 1 PC de « AUTRECLIENT »'), $NO);
$DB->update('glpi_agents', ['tag' => 'MAIRIEEXEMPLE'], ['id' => 13]);
$check('le nom de la cible est encore envoyé ailleurs : un autre TAG est proposé', [$M::buildGroup([12], 9, '')['new_tag'], $M::buildGroup([12], 9, '')['can_run']], ['MAIRIEEXEMPLE-2', true]);
$DB->update('glpi_agents', ['tag' => 'AUTRECLIENT'], ['id' => 13]);
$DB->update('glpi_entities', ['completename' => '???'], ['id' => 9]);
$check('nom de la cible sans lettre ni chiffre : à saisir', [$M::buildGroup([12], 9, '')['new_tag'], $refused('', 'Donnez le nouveau TAG')], ['', $NO]);

// Ce que le PC doit avoir : un script, qui parle ; et la règle de GLPI.
change_reset();
$DB->update('glpi_plugin_printgestion_probekeys', ['agents_id' => 999], ['agents_id' => 12]); // la clé d'une autre sonde
$check('PC sans script de sonde : bloqué, garder le TAG reste possible', [$refused('', 'Pas de script de sonde'), $M::buildPlan(12, 9)['can_run']], [$NO, true]);
change_reset();
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() - 25 * HOUR_TIMESTAMP)], ['agents_id' => 12]);
$check('script muet depuis plus de 24 heures : bloqué, garder le TAG reste possible', [$refused('', 'muet depuis plus de 24 heures'), $M::buildPlan(12, 9)['can_run']], [$NO, true]);
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() - 23 * HOUR_TIMESTAMP), 'sonde_version' => 4], ['agents_id' => 12]);
$check('script 4 entendu il y a 23 heures : possible, un ou deux passages de plus', [$M::buildGroup([12], 9, '')['can_run'], str_contains($says($M::buildGroup([12], 9, '')['plans'][12]), 'un ou deux passages de plus')], [true, true]);
$change(12);
$check('script 4 : l\'agent n\'est pas occupé par le TAG à ce passage, « Inventaire immédiat » demandé', [$arrives(12), array_column($DB->tables['glpi_plugin_printgestion_probecommands'], 'command')], [9, ['agent_now']]);
foreach (['désactivée' => 0, 'absente' => null] as $what => $active) {
    change_reset();
    $DB->tables['glpi_rules'] = $active === null ? [] : [['is_active' => 0] + $DB->tables['glpi_rules'][0]];
    $check("règle d'affectation par TAG $what : bloqué", $refused('', 'Règle d\'affectation par TAG'), $NO);
}
change_reset();
$DB->update('glpi_agents', ['tag' => 'CABINET DEMO'], ['id' => 12]);
$check('TAG du PC avec un caractère refusé : bloqué, le script ne saurait pas le remplacer', $refused('', 'ne se remplace pas à distance'), $NO);

// PC sans TAG : reconnu à l'identifiant de son agent.
change_reset();
$DB->update('glpi_agents', ['tag' => ''], ['id' => 12]);
$check('aucun TAG sur le PC : garder est bloqué et propose de changer ; changer est possible', [$M::buildGroup([12], 9)['can_run'], $M::buildGroup([12], 9)['offer'], $M::buildGroup([12], 9, '')['can_run']], [false, true, true]);
$check('aucun TAG sur le PC : dans la cible, reconnu à son agent ; l\'entité de départ garde le sien', [$change(12)['ok'], $where()['pc'], $arrives(12), $order(12), $tags()[5], $tags()[9]], [true, 9, 9, null, 'CABINETDEMO', 'MAIRIEEXEMPLE']);
$check('aucun TAG sur le PC : ce qu\'il reste à faire est dit', str_contains($T::getProbeLine(12)[1], 'relancez-y le fichier d\'installation'), true);

// Une sonde sur trois au même TAG : les deux autres ne changent pas.
change_reset(true);
$group = $M::buildGroup([12], 9);
$check('TAG partagé avec deux sondes non choisies : garder est bloqué, changer est proposé et possible', [$group['can_run'], $group['offer'], $M::buildGroup([12], 9, '')['can_run']], [false, true, true]);
$check('l\'aperçu dit qui garde le TAG', str_contains($says($M::buildGroup([12], 9, '')['plans'][12]), '« CABINETDEMO » garde son TAG « CABINETDEMO », encore utilisé par PC-ATELIER, PC-STOCK.'), true);
$result = $change(12);
$check('déplacée seule : l\'entité de départ garde son TAG', [$result['ok'], $places($ALL), $tags()], [true, [12 => [9], 14 => [5], 15 => [5]], [0 => null, 5 => 'CABINETDEMO', 7 => 'AUTRECLIENT', 9 => 'MAIRIEEXEMPLE']]);
$check('pendant la transition : elle seule va dans la cible, elle seule reçoit un TAG', [array_map($arrives, $ALL), array_map($order, $ALL)], [[9, 5, 5], [['value' => 'MAIRIEEXEMPLE', 'from' => 'CABINETDEMO'], null, null]]);
$free7();
$check('les deux autres partent en gardant leur TAG : la première, qui l\'envoie encore, ne les bloque pas', [$M::buildGroup([14, 15], 7)['plans'][14]['steps'][1]['blockers'] !== [], str_contains($stops($M::buildGroup([14, 15], 7)['plans'][14]), 'autre')], [false, false]);
$result = $M::start([14, 15], 7, $M::buildGroup([14, 15], 7)['signature']);
$check('… et le TAG part avec elles : chacune arrive où elle est rangée', [$result['ok'], $tags(), array_map($arrives, $ALL)], [true, [0 => null, 5 => null, 7 => 'CABINETDEMO', 9 => 'MAIRIEEXEMPLE'], [9, 7, 7]]);
$contact(12, 'MAIRIEEXEMPLE');
$check('reçu : rien ne change pour les deux autres', [array_map($arrives, $ALL), $pending()], [[9, 7, 7], []]);

// Deux sondes, dont une éteinte depuis le déplacement : chacune à son rythme.
change_reset(true);
$change([12, 14]);
$contact(12, 'MAIRIEEXEMPLE');
$check('deux sondes, une seule a reçu : l\'autre est toujours suivie, la troisième n\'a pas bougé', [$pending(), array_map($arrives, $ALL), $tags()[5]], [[[14, 9, 'CABINETDEMO', 'MAIRIEEXEMPLE']], [9, 9, 5], 'CABINETDEMO']);

// Trois sondes ; deux TAG différents ; cible qui en a un.
foreach (['' => 'sans TAG', 'MAIRIE' => 'avec son TAG'] as $target_tag => $what) {
    change_reset(true, $target_tag === '' ? null : $target_tag);
    $group  = $M::buildGroup($ALL, 9, '');
    $new    = $target_tag === '' ? 'MAIRIEEXEMPLE' : 'MAIRIE';
    $result = $change($ALL);
    $check("trois sondes, cible $what : posé une fois au plus, retiré avec la dernière", [$group['can_run'], array_column(array_column($group['plans'], 'tag'), 'set_target'), array_column(array_column($group['plans'], 'tag'), 'clear_source'),
        $result['ok'], $places($ALL), [$tags()[5], $tags()[9]], array_map($arrives, $ALL), count($pending()), array_values(array_map(static fn(string $t): string => explode(' (', $t)[0], preg_grep('/^TAG de/', $TRACE)))],
        [true, [$target_tag === '', false, false], [false, false, true], true, [12 => [9], 14 => [9], 15 => [9]], [null, $new], [9, 9, 9], 3,
            $target_tag === '' ? ['TAG de 9 = "MAIRIEEXEMPLE"', 'TAG de 5 = "NULL"'] : ['TAG de 5 = "NULL"']]);
}
change_reset(true, null, 'ATELIER');
$group = $M::buildGroup([12, 14], 9);
$check('deux TAG différents : garder est bloqué et propose de changer ; changer les amène toutes les deux', [$group['can_run'], $group['offer'], $change([12, 14])['ok'], $places([12, 14]), $order(12), $order(14), [$arrives(12), $arrives(14), $arrives(15)]],
    [false, true, true, [12 => [9], 14 => [9]], ['value' => 'MAIRIEEXEMPLE', 'from' => 'CABINETDEMO'], ['value' => 'MAIRIEEXEMPLE', 'from' => 'ATELIER'], [9, 9, 5]]);
change_reset(true);
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() - 30 * HOUR_TIMESTAMP)], ['agents_id' => 15]);
$check('une des trois a un script muet : tout est refusé, rien n\'est écrit', [$change($ALL)['ok'], $places($ALL), $tags()[9], $pending(), $TRACE], [false, [12 => [5], 14 => [5], 15 => [5]], null, [], []]);

// Un PC installé avec le TAG de départ, pas encore inventorié : le TAG reste.
change_reset();
$DB->insert('glpi_plugin_printgestion_probekeys', ['agents_id' => 0, 'entities_id' => 5, 'computer' => 'PC-COMPTOIR', 'last_contact' => date('Y-m-d H:i:s', time() - 300)]);
$check('PC en cours d\'installation dans l\'entité de départ : elle garde son TAG', [str_contains($says($M::buildGroup([12], 9, '')['plans'][12]), 'encore utilisé par PC-COMPTOIR'), $change(12)['ok'], $tags()[5]], [true, true, 'CABINETDEMO']);

// Déplacée de nouveau avant d'avoir reçu son TAG.
change_reset();
$change(12);
$free7();
$plan = $M::buildPlan(12, 7);
$check('nouveau TAG en route : garder est bloqué (elle reviendrait en arrière), changer est proposé', [$plan['can_run'], str_contains($stops($plan), 'est en route vers ce PC'), $plan['offer'], $M::buildGroup([12], 7, '')['can_run']], [false, true, true, true]);
$check('A → B → C : tout ce que le PC peut encore envoyer mène à C, B est libérée', [$change(12, '', 7)['ok'], $tags(), $arrives(12), $arrives(12, 'MAIRIEEXEMPLE'), $order(12)],
    [true, [0 => null, 5 => null, 7 => 'AUTRECLIENT', 9 => null], 7, 7, ['value' => 'AUTRECLIENT', 'from' => 'CABINETDEMO']]);
$contact(12, 'MAIRIEEXEMPLE');
$check('A → B → C : le script avait déjà posé B ; C est envoyé à sa place', [$arrives(12), $order(12)], [7, ['value' => 'AUTRECLIENT', 'from' => 'MAIRIEEXEMPLE']]);
$contact(12, 'AUTRECLIENT');
$check('A → B → C : reçu', [$pending(), $order(12), $arrives(12)], [[], null, 7]);
foreach (['avant' => false, 'après' => true] as $when => $received) {
    change_reset();
    $change(12);
    $free7();
    if ($received) {
        $contact(12, 'MAIRIEEXEMPLE');
    }
    $result = $change(12, 'CABINETDEMO', 5);
    $check("retour dans l'entité de départ, $when la réception : son TAG lui est rendu, la cible libérée", [$result['ok'], $where()['tag'], $where()['pc'], $arrives(12, 'CABINETDEMO'), $arrives(12, 'MAIRIEEXEMPLE'), $order(12)],
        [true, ['CABINETDEMO', null], 5, 5, 5, $received ? ['value' => 'CABINETDEMO', 'from' => 'MAIRIEEXEMPLE'] : null]);
}
change_reset();
$change(12);
$free7();
$change(12, 'CABINETDEMO', 5);
$contact(12, 'CABINETDEMO');
$early = count($pending());
$DB->tables['glpi_plugin_printgestion_tagrenames'][0]['date_creation'] = date('Y-m-d H:i:s', time() - 2 * DAY_TIMESTAMP);
$contact(12, 'CABINETDEMO');
$DB->update('glpi_entities', ['tag' => 'MAIRIEEXEMPLE'], ['id' => 9]);
$check('retour avant réception : un jour plus tard, le PC envoie toujours le bon : plus rien n\'est retenu, réinstallé pour la cible il y va', [$early, $pending(), $arrives(12, 'MAIRIEEXEMPLE')], [1, [], 9]);
change_reset();
$change(12);
$contact(12, 'MAIRIEEXEMPLE');
$free7();
$plan = $M::buildPlan(12, 5);
$check('nouveau TAG reçu : garder est de nouveau possible', [$plan['can_run'], $plan['steps'][1]['status'], $M::start(12, 5, $plan['signature'])['ok'], $where()['tag'], $arrives(12)], [true, 'todo', true, ['MAIRIEEXEMPLE', null], 5]);

// TAG de la cible changé, vidé ou repris pendant la transition.
change_reset();
$change(12);
(new Entity())->update(['id' => 9, 'tag' => 'MAIRIE-2']);
$check('cible renommée pendant la transition : la sonde reçoit le TAG actuel', [$order(12), $arrives(12), $arrives(12, 'MAIRIEEXEMPLE')], [['value' => 'MAIRIE-2', 'from' => 'CABINETDEMO'], 9, 9]);
$contact(12, 'MAIRIE-2');
$check('cible renommée : reçu', $pending(), []);
change_reset();
$change(12);
(new Entity())->update(['id' => 9, 'tag' => 'NULL']);
$check('TAG de la cible vidé pendant la transition : rien n\'est envoyé', $order(12), null);

// Entité de départ renommée, la sonde n'ayant pas encore pris ce TAG-là, puis déplacée.
change_reset(true);
(new Entity())->update(['id' => 5, 'tag' => 'CABINET-2']);
$check('entité de départ renommée, TAG pas encore reçu : garder est bloqué, changer est possible', [$M::buildPlan(12, 9)['can_run'], str_contains($stops($M::buildPlan(12, 9)), '« CABINET-2 » est en route'), $M::buildGroup([12], 9, '')['can_run']], [false, true, true]);
$change(12);
$check('… changée : les deux anciens TAG mènent à la cible pour elle, les autres suivent leur entité', [$arrives(12), $arrives(12, 'CABINET-2'), $arrives(14), $order(14), $tags()[5]], [9, 9, 5, ['value' => 'CABINET-2', 'from' => 'CABINETDEMO'], 'CABINET-2']);

// Remise à la main (transfert natif) dans l'entité qui porte toujours l'ancien TAG.
change_reset(true);
$change(12);
$DB->update('glpi_agents', ['entities_id' => 5], ['id' => 12]);
$check('remise à la main dans son entité de départ, qui porte toujours ce TAG : elle y reste', [$arrives(12), $order(12)], [5, null]);

// Empreinte : le choix et le TAG.
change_reset();
$keep = $M::buildGroup([12], 9)['signature'];
$one  = $M::buildGroup([12], 9, 'MAIRIE-1')['signature'];
$check('empreinte : garder, changer, autre TAG : trois aperçus différents, aucun ne vaut pour l\'autre', [count(array_unique([$keep, $one, $M::buildGroup([12], 9, 'MAIRIE-2')['signature']])),
    $M::start(12, 9, $keep, 'MAIRIE-1')['ok'], $M::start(12, 9, $one)['ok'], $M::start(12, 9, $one, 'MAIRIE-2')['ok'], $where(), $TRACE, $DB->tables['glpi_configs']], [3, false, false, false, $BEFORE, [], []]);
$result = $M::start(12, 9, 'x', 'MAIRIE-1');
$check('refusé : l\'adresse de retour garde le choix', $result['url'], $M::getMoveUrl(12, 9, 'MAIRIE-1'));
$DB->insert('glpi_agents', ['id' => 41, 'name' => 'PC-RETARD', 'deviceid' => 'PC-RETARD', 'entities_id' => 5, 'tag' => 'CABINETDEMO', 'itemtype' => 'Computer', 'items_id' => 0]);
$check('un autre PC arrive avec le TAG de départ depuis l\'aperçu : à relire (elle le garderait)', [$M::start(12, 9, $one, 'MAIRIE-1')['ok'], $TRACE], [false, []]);

// Droits : les mêmes que pour garder.
foreach (['entity', 'transfer', 'computer', 'agent', 'plugin_glpiinventory_iprange', 'plugin_glpiinventory_task', 'plugin_printgestion_deploiement'] as $right) {
    change_reset();
    Session::$denied[] = $right;
    $check("changer de TAG, droit « $right » manquant : refusé, rien n'est écrit", [$change(12)['ok'], $where(), $pending(), $TRACE], [false, $BEFORE, [], []]);
}
change_reset();
$DB->tables['glpi_entities'][] = ['id' => 99, 'entities_id' => 0, 'completename' => 'Ailleurs', 'tag' => null];
$result = $change(12, 'AILLEURS', 99);
$check('changer de TAG, cible hors de l\'entité active : refusé, rien n\'est écrit', [$result['ok'], str_contains($result['message'], 'entité active'), $where(), $pending(), $TRACE], [false, true, $BEFORE, [], []]);
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 5, 'is_recursive' => 0]]];
$result = $change(12, 'AILLEURS', 99);
$check('changer de TAG, cible hors des droits : refusé, rien n\'est écrit', [$result['ok'], str_contains($result['message'], 'hors de vos droits'), $where(), $pending(), $TRACE], [false, true, $BEFORE, [], []]);

// Étape 1 en erreur, puis arrêt à l'étape 2 ; reprise ; oubli.
change_reset();
Entity::$refuse = 9;
$result         = $change(12);
$check('GLPI refuse le TAG de la cible : transaction annulée, rien n\'est retenu pour la sonde', [$result['ok'], $where(), $pending(), $arrives(12), $M::readState(12)['next']], [false, $BEFORE, [], 5, 1]);
Entity::$refuse = 0;
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() - 25 * HOUR_TIMESTAMP)], ['agents_id' => 12]);
$check('script muet depuis l\'arrêt : la reprise refuse avant d\'écrire', [$M::resume(12, 1)['ok'], $where(), $pending()], [false, $BEFORE, []]);
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s')], ['agents_id' => 12]);
$DB->update('glpi_entities', ['tag' => 'MAIRIE'], ['id' => 9]);
$check('la cible a reçu un autre TAG depuis l\'aperçu : la reprise refuse', [$M::resume(12, 1)['ok'], $pending()], [false, []]);
$DB->update('glpi_entities', ['tag' => null], ['id' => 9]);
$check('cause levée : la reprise va au bout', [$M::resume(12, 1)['ok'], $where()['tag'], $where()['pc'], $arrives(12)], [true, [null, 'MAIRIEEXEMPLE'], 9, 9]);
foreach ([false => 'TAG retiré de la source', true => 'TAG gardé par la source'] as $three => $what) {
    change_reset((bool) $three);
    Transfer::$panne = 'silence';
    $result          = $change(12);
    $check("arrêtée à l'étape 2, $what : la sonde est déjà menée à la cible", [$result['ok'], $M::readState(12)['next'], $where()['pc'], $arrives(12)], [false, 2, 5, 9]);
    $check("arrêtée à l'étape 2, $what : un nouveau lancement est refusé", [$change(12)['ok'], count($pending())], [false, 1]);
    Transfer::$panne = '';
    $state           = $M::readState(12);
    $check("arrêtée à l'étape 2, $what : la reprise va au bout", [$M::resume(12, 2)['ok'], $where()['pc'], $arrives(12), count($pending())], [true, 9, 9, 1]);
    change_reset((bool) $three);
    Transfer::$panne = 'silence';
    $change(12);
    Transfer::$panne = '';
    // Oublié : tout redevient comme avant si l'entité de départ a gardé son TAG ; sinon le PC est toujours mené à la cible.
    $check("oubliée à l'étape 2, $what", [$M::forget(12)['ok'], count($pending()), $arrives(12), $M::readState(12)], [true, $three ? 0 : 1, $three ? 5 : 9, null]);
    $group = $M::buildGroup([12], 9, '');
    $check("oubliée à l'étape 2, $what : relancée, elle va au bout", [$group['can_run'], $change(12)['ok'], $where()['pc'], $arrives(12), count($pending())], [true, true, 9, 9, 1]);
}
change_reset(true);
Transfer::$panne = 'pc32';
$result          = $change($ALL);
$check('la deuxième des trois s\'arrête : la troisième n\'a pas changé, l\'entité de départ garde son TAG pour elle', [$result['ok'], $steps(), array_map($arrives, $ALL), $tags()[5]], [false, [[true, 0, 7], [false, 2, 2], [false, 0, 1]], [9, 9, 5], 'CABINETDEMO']);
Transfer::$panne = '';
$check('reprise : les trois arrivent, le TAG de départ est retiré avec la dernière', [$M::resume(14, 2)['ok'], $places($ALL), array_map($arrives, $ALL), $tags()[5]], [true, [12 => [9], 14 => [9], 15 => [9]], [9, 9, 9], null]);

// Garder son TAG pendant que d'autres sondes attendent encore le leur : ce TAG ne doit pas partir sans elles.
$rename = static fn(int $id, string $tag): bool => (new Entity())->update(['id' => $id, 'tag' => $tag]);
change_reset(true);
$free7();
$rename(5, 'CABINET-2');
$contact(14, 'CABINET-2');
$contact(15, 'CABINET-2');
$group = $M::buildGroup([14, 15], 7);
$check('entité renommée, un PC éteint attend le nouveau TAG : les autres ne l\'emportent pas, changer est proposé', [$group['can_run'], $group['offer'], str_contains($stops($group['plans'][14]), 'n\'a pas encore pris le TAG « CABINET-2 »'), $M::start([14, 15], 7, $group['signature'])['ok'], $tags()[5], $arrives(12)],
    [false, true, true, false, 'CABINET-2', 5]);
$contact(12, 'CABINET-2');
$DB->update('glpi_agents', ['entities_id' => 9], ['id' => 12]);
$DB->update('glpi_agents', ['tag' => 'AUTRE'], ['id' => 12]);
$check('… plus personne ne l\'attend : il part avec les deux dernières', [$M::start([14, 15], 7, $M::buildGroup([14, 15], 7)['signature'])['ok'], $tags()[5], $tags()[7]], [true, null, 'CABINET-2']);
change_reset(true);
$free7();
$change([12, 14]);
$contact(14, 'MAIRIEEXEMPLE');
$group = $M::buildGroup([14], 7);
$check('une sonde en transition attend le TAG de la cible : une autre ne l\'emporte pas ailleurs', [$group['can_run'], $M::start([14], 7, $group['signature'])['ok'], $tags()[9], $arrives(12)], [false, false, 'MAIRIEEXEMPLE', 9]);
change_reset(true);
$change(12);
$group = $M::buildGroup([14, 15], 9);
$check('une sonde en transition attend le TAG de la cible : il ne se remplace pas', [$group['can_run'], $group['offer'], str_contains($stops($group['plans'][14]), 'envoyé ou attendu par 1 agent (PC-ACCUEIL'), $M::start([14, 15], 9, $group['signature'])['ok'], $tags()[9], $arrives(12, 'MAIRIEEXEMPLE')],
    [false, true, true, false, 'MAIRIEEXEMPLE', 9]);
change_reset(true);
$free7();
$signature = $M::buildGroup($ALL, 7)['signature'];
$check('aperçu d\'avant le renommage : refusé au lancement, rien n\'est écrit', [$rename(5, 'CABINET-2'), $M::start($ALL, 7, $signature)['ok'], $tags()[5], array_map($arrives, $ALL)], [true, false, 'CABINET-2', [5, 5, 5]]);

change_reset();
$signature    = $M::buildGroup([12], 9)['signature'];
$DB->writes   = 0;
$DB->cut_mode = 'erreur';
$DB->cut_at   = 3;
$result       = $M::start(12, 9, $signature);
$DB->revive();
PluginPrintgestionLogger::$locks = [];
$DB->insert('glpi_plugin_printgestion_probekeys', ['agents_id' => 13, 'last_contact' => date('Y-m-d H:i:s', time() - 600), 'sonde_version' => 5, 'computer' => 'PC13']);
$check('garder arrêté à l\'étape 1, la cible prend entre-temps le TAG d\'une autre sonde : la reprise ne le remplace pas', [$result['ok'], $M::readState(12)['next'], $change(13)['ok'], $M::resume(12, 1)['ok'], $tags()[9], $arrives(13, 'MAIRIEEXEMPLE'), $where()['pc']],
    [false, 1, true, false, 'MAIRIEEXEMPLE', 9, 5]);

// Déplacement permis : ni avertissement, ni renommage retenu à tort.
foreach (['sans TAG' => null, 'avec un TAG que personne n\'envoie' => 'VIEUX'] as $what => $tag) {
    change_reset(true);
    $change(12);
    $free7();
    $DB->update('glpi_entities', ['tag' => $tag], ['id' => 7]);
    Session::$messages = [];
    $result            = $M::start([14, 15], 7, $M::buildGroup([14, 15], 7)['signature']);
    $check("les deux autres gardent leur TAG, cible $what : aucun avertissement, aucun renommage retenu", [$result['ok'], Session::$messages, array_column($DB->tables['glpi_plugin_printgestion_tagrenames'], 'agents_id'), PluginPrintgestionLogger::$errors], [true, [], [12], []]);
}

// Sonde rangée ailleurs avant d'avoir reçu son TAG : l'entité où elle est l'emporte, même renommée depuis.
change_reset(true);
$change(12);
$DB->update('glpi_agents', ['entities_id' => 5], ['id' => 12]);
$rename(5, 'CABINET-2');
$check('remise à la main dans son ancienne entité, renommée ensuite : elle y reste et prend son nouveau TAG', [$arrives(12), $order(12)], [5, ['value' => 'CABINET-2', 'from' => 'CABINETDEMO']]);
$check('… et elle ne retient plus le TAG de l\'autre', $T::getDependents(9, 'MAIRIEEXEMPLE', []), []);
change_reset();
Transfer::$panne = 'silence';
$change(12);
Transfer::$panne = '';
$M::forget(12);
$free7();
$result = $M::start(12, 7, $M::buildGroup([12], 7)['signature']);
$rename(7, 'CLIENT-7');
$check('oublié, déplacée vers une autre en gardant son TAG, renommée ensuite : elle y reste', [$result['ok'], $arrives(12), $order(12)], [true, 7, ['value' => 'CLIENT-7', 'from' => 'CABINETDEMO']]);
change_reset(true);
$rename(5, 'CABINET-2');
Transfer::$panne = 'silence';
$result          = $change(12);
Transfer::$panne = '';
$check('entité renommée, TAG pas encore reçu, changement arrêté puis oublié : tout est comme avant', [$result['ok'], $M::forget(12)['ok'], $pending(), $arrives(12), $order(12)], [false, true, [], 5, ['value' => 'CABINET-2', 'from' => 'CABINETDEMO']]);
change_reset(true);
$rename(5, 'CABINET-2');
$rename(5, 'CABINET-3');
$result = $change(12);
$contact(12, 'CABINET-2');
$check('entité renommée deux fois, le PC n\'a pris que le premier TAG, puis changée : dans la cible', [$result['ok'], $arrives(12), $order(12)], [true, 9, ['value' => 'MAIRIEEXEMPLE', 'from' => 'CABINET-2']]);

// Ce que l'aperçu annonce est ce qui sera fait.
change_reset(true);
$group = $M::buildGroup($ALL, 9, '');
$check('trois sondes : le TAG de départ reste jusqu\'à la dernière, sans nommer celles qui partent aussi', [str_contains($says($group['plans'][12]), 'jusqu\'à la dernière sonde de ce déplacement'), str_contains($says($group['plans'][12]), 'encore utilisé par'), str_contains($says($group['plans'][15]), 'Retirer le TAG « CABINETDEMO »')], [true, false, true]);
$last = static fn(array $plan): string => implode(' ', $plan['steps'][6]['lines']);
$check('la sonde contacte GLPI en prenant son TAG : l\'aperçu n\'annonce pas d\'« Inventaire immédiat »', [str_contains($last($group['plans'][12]), 'Pas d\'« Inventaire immédiat »'), str_contains($last($group['plans'][12]), 'Demander un')], [true, false]);
$check('garder : l\'« Inventaire immédiat » est toujours annoncé', str_contains($last($M::buildGroup($ALL, 9)['plans'][12]), 'Demander un « Inventaire immédiat »'), true);
change_reset();
$rename(5, 'CABINET-2');
$check('nouveau TAG en route : attendre le prochain passage du script', [$M::buildGroup([12], 9)['can_run'], str_contains($stops($M::buildGroup([12], 9)['plans'][12]), '30 minutes au plus')], [false, true]);
$DB->tables['glpi_plugin_printgestion_probekeys'] = [];
$check('nouveau TAG en route, sans script : attendre ne servirait à rien, ce qui manque est dit', [$M::buildGroup([12], 9)['can_run'], str_contains($stops($M::buildGroup([12], 9)['plans'][12]), '30 minutes au plus'), str_contains($stops($M::buildGroup([12], 9)['plans'][12]), 'Pas de script de sonde')], [false, false, true]);

// Entité hors des droits : jamais nommée.
change_reset();
$DB->tables['glpi_entities'][] = ['id' => 99, 'entities_id' => 0, 'completename' => 'CLIENT SECRET', 'tag' => null];
$DB->insert('glpi_agents', ['id' => 41, 'name' => 'PC-SECRET', 'deviceid' => 'PC-SECRET', 'entities_id' => 99, 'tag' => 'ANCIEN', 'itemtype' => 'Computer', 'items_id' => 0]);
$profile                       = $_SESSION['glpiactiveprofile'] ?? null;
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 5, 'is_recursive' => 0], ['id' => 9, 'is_recursive' => 0]]];
$text                          = $stops($M::buildGroup([12], 9, 'ANCIEN')['plans'][12]);
$check('TAG encore envoyé par un PC d\'une entité hors des droits : bloqué, sans la nommer', [str_contains($text, 'encore utilisé par 1 PC de « une entité hors de vos droits »'), str_contains($text, 'SECRET')], [true, false]);
$_SESSION['glpiactiveprofile'] = $profile;

// Coupé à chaque écriture : aucune sonde envoyée ailleurs que dans la source ou la cible, et la reprise va au bout.
foreach ([false => [12], true => $ALL] as $three => $ids) {
    foreach (['erreur' => 'erreur SQL', 'perdue' => 'connexion perdue'] as $mode => $label) {
        $wrong = [];
        for ($n = 1; $n < 500; $n++) {
            change_reset((bool) $three);
            $signature    = $M::buildGroup($ids, 9, '')['signature'];
            $DB->writes   = 0;
            $DB->cut_mode = $mode;
            $DB->cut_at   = $n;
            $result       = $M::start($ids, 9, $signature, 'MAIRIEEXEMPLE');
            if ($DB->writes < $n) {
                break;
            }
            $DB->revive();
            PluginPrintgestionLogger::$locks = [];
            // Un PC déjà dans la cible y est toujours mené ; un PC resté en arrière n'est jamais mené dans l'entité par défaut.
            $safe = true;
            foreach ($ids as $id) {
                $safe = $safe && ($arrives($id) === 9 || ($arrives($id) === 5 && (int) $DB->row('glpi_computers', $id === 12 ? 30 : $id + 18)['entities_id'] === 5));
            }
            if (!$result['ok']) {
                $left   = array_values(array_filter($ids, static fn(int $id): bool => ($M::readState($id)['finished'] ?? null) === null));
                $result = $DB->tables['glpi_configs'] === [] ? $change($ids, 'MAIRIEEXEMPLE') : $M::resume($left[0], (int) $M::readState($left[0])['next']);
            }
            if (!$safe || !$result['ok'] || $places($ids) !== array_fill_keys($ids, [9]) || [$tags()[5], $tags()[9]] !== [null, 'MAIRIEEXEMPLE'] || array_map($arrives, $ids) !== array_fill(0, count($ids), 9)
                || $pending() !== array_map(static fn(int $id): array => [$id, 9, 'CABINETDEMO', 'MAIRIEEXEMPLE'], $ids)) {
                $wrong[] = $n;
            }
        }
        $check(count($ids) . " sonde(s), changer de TAG, $label à chacune des écritures : jamais dans l'entité par défaut, la reprise va au bout", [$wrong, $n > 20], [[], true]);
    }
}

// Écran.
$screen = static function ($ids, ?string $tag = null, bool $followup = false) use ($M): string {
    ob_start();
    $M::showPage($ids, 9, $followup, 0, $tag);
    return (string) ob_get_clean();
};
$radio = static fn(string $html, string $value): string => preg_match("/<input[^>]*id='pg-tag-$value'[^>]*>/", $html, $m) ? trim(implode(' ', array_filter([str_contains($m[0], ' checked') ? 'choisi' : '', str_contains($m[0], ' disabled') ? 'fermé' : '']))) : 'absent';
change_reset();
$html = $screen(12);
$check('écran : garder d\'office, changer possible ; pas de champ, pas de TAG envoyé au lancement', [$radio($html, 'keep'), $radio($html, 'change'), str_contains($html, "name='new_tag'"), str_contains($html, 'name="tag_choice"'), str_contains($html, 'Changer plutôt'), str_contains(strip_tags($html), 'Garder le TAG « CABINETDEMO »')],
    ['choisi', '', false, false, false, true]);
$html = $screen(12, '');
$check('écran : changer choisi, champ pré-rempli, le lancement porte le choix et le TAG', [$radio($html, 'keep'), $radio($html, 'change'), str_contains($html, "name='new_tag'") && str_contains($html, "value='MAIRIEEXEMPLE'"), str_contains($html, 'name="tag_choice" value="change"'), str_contains($html, 'name="new_tag" value="MAIRIEEXEMPLE"'), str_contains($html, "id='pg-move-launch'")],
    ['', 'choisi', true, true, true, true]);
$check('écran : choix ou TAG modifié : le lancement de l\'ancien aperçu se ferme ; rien de repris au retour sur la page', [preg_match_all("/id='pg-tag-(?:keep|change)'[^>]*onchange=\"[^\"]*pg-move-launch[^\"]*disabled=true[^\"]*submit/", $html), str_contains($html, "autocomplete='off'")], [2, true]);
$html = $screen(12, 'a"\'><b>');
$check('écran : TAG refusé, échappé, rien à lancer', [str_contains($html, '><b>'), str_contains($html, "name='start'"), str_contains($html, "name='new_tag'")], [false, false, true]);
change_reset(false, 'MAIRIE');
$html = $screen(12, '');
$check('écran : la cible a son TAG : pas de champ', [str_contains(strip_tags($html), 'Prendre le TAG de la cible « MAIRIE »'), str_contains($html, "name='new_tag'")], [true, false]);
change_reset(true);
$html = $screen(12);
$check('écran : TAG partagé : ajouter les autres, ou changer de TAG', [str_contains($html, 'Les ajouter'), str_contains($html, 'Changer plutôt de TAG'), str_contains($html, "href='" . str_replace('&', '&amp;', $M::getMoveUrl(12, 9, '')) . "'"), str_contains($html, "name='start'")], [true, true, true, false]);
change_reset(true, 'MAIRIE');
$DB->insert('glpi_agents', ['id' => 41, 'name' => 'PC-MAIRIE', 'deviceid' => 'PC-MAIRIE', 'entities_id' => 9, 'tag' => 'MAIRIE', 'itemtype' => 'Computer', 'items_id' => 0]);
$html = $screen($ALL);
$check('écran : la cible a déjà un TAG utilisé : le prendre est proposé, une seule fois par sonde bloquée', [str_contains($html, 'Prendre plutôt le TAG « MAIRIE » de la cible'), str_contains($screen($ALL, ''), "name='start'")], [true, true]);
change_reset(true, null, 'ATELIER');
$check('écran : deux TAG différents : changer est proposé sous le blocage du geste', substr_count($screen([12, 14]), 'Changer plutôt de TAG') >= 1, true);
change_reset();
$DB->tables['glpi_plugin_printgestion_probekeys'] = [];
$html = $screen(12);
$check('écran : sans script de sonde : changer fermé avec sa raison, garder se lance', [$radio($html, 'change'), str_contains($html, 'Pas de script de sonde'), str_contains($html, "name='start'")], ['fermé', true, true]);
change_reset();
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() - 25 * HOUR_TIMESTAMP)], ['agents_id' => 12]);
$html = $screen(12);
$check('écran : script muet : changer fermé, le dernier passage est dit', [$radio($html, 'change'), str_contains($html, 'muet depuis plus de 24 heures'), str_contains($html, PluginPrintgestionProbekey::lastPassText(PluginPrintgestionProbekey::getForAgent(12)))], ['fermé', true, true]);
$html = $screen(12, '');
$check('écran : script muet, choix demandé par l\'adresse : bloqué, revenir à garder reste possible', [str_contains($html, "name='start'"), $radio($html, 'keep')], [false, '']);
change_reset();
$change(12);
$html = $screen(12, null, true);
$check('suivi : envoyé au prochain passage', str_contains($html, 'Nouveau TAG « MAIRIEEXEMPLE » : envoyé au prochain passage (30 minutes au plus)'), true);
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() + 5)], ['agents_id' => 12]);
$check('suivi : le script est passé, l\'agent pas encore', str_contains($screen(12, null, true), 'envoyé, attendu au prochain contact de GLPI Agent'), true);
$contact(12, 'MAIRIEEXEMPLE');
$check('suivi : reçu, avec sa date', [str_contains($screen(12, null, true), 'Nouveau TAG « MAIRIEEXEMPLE » : reçu le '), PluginPrintgestionLogger::$errors], [true, []]);

// Entité quittée supprimée depuis : GLPI ne la compte plus dans aucun droit, même pour un administrateur.
$deleted = static function (): void {
    global $DB;
    $DB->delete('glpi_entities', ['id' => 5]);
    Session::$inactive = [5];
};
change_reset(true);
$M::start($ALL, 9, $M::buildGroup($ALL, 9)['signature']);
$deleted();
$text = html_entity_decode(strip_tags($screen(12, null, true)), ENT_QUOTES);
$check('suivi, entité quittée supprimée depuis : dite, les sondes gardent leur nom', [str_contains($text, 'une entité supprimée depuis'), str_contains($text, 'hors de vos droits'), str_contains($text, 'PC-ATELIER')], [true, false, true]);
Session::$inactive = [];
// Déplacement interrompu, puis source supprimée (GLPI a rangé le PC et l'agent dans la cible) : rien à reprendre, tout à oublier.
change_reset();
Transfer::$panne = 'silence';
$go();
Transfer::$panne = '';
$deleted();
$DB->update('glpi_agents', ['entities_id' => 9], ['id' => 12]);
$html = $screen(12, null, true);
$check('interrompu, source supprimée : le bouton de la sonde y mène, la page ne propose que l\'oubli', [str_contains($M::getButtonHtml(12), 'Déplacement interrompu'), str_contains($html, "name='resume'"), str_contains($html, "name='forget'"), str_contains($html, 'a été supprimée. Oubliez-le')], [true, false, true, true]);
$check('… la reprise est refusée pour la bonne raison, puis la sonde se déplace de nouveau', [str_contains($M::resume(12, 2)['message'], 'a été supprimée'), $M::forget(12)['ok'], $M::canMove(12)], [true, true, true]);
Session::$inactive = [];
change_reset(true);
$M::start($ALL, 9, $M::buildGroup($ALL, 9)['signature']);
$_SESSION['glpiactiveprofile'] = ['entities' => [['id' => 9, 'is_recursive' => 0]]];
Session::$inactive = [5];
$text = html_entity_decode(strip_tags($screen(12, null, true)), ENT_QUOTES);
$check('suivi, entité quittée hors des droits, toujours là : ni son nom, ni celui des sondes', [str_contains($text, 'une entité hors de vos droits'), str_contains($text, 'Sonde hors de vos droits'), str_contains($text, 'supprimée depuis')], [true, true, false]);
Session::$inactive = [];

// Source renommée, son PC pas encore au courant, puis changement de TAG : celui qui quitte l'entité est le nouveau.
change_reset();
$DB->update('glpi_entities', ['tag' => 'NEUF'], ['id' => 5]);
$DB->insert('glpi_plugin_printgestion_tagrenames', ['entities_id' => 5, 'agents_id' => 0, 'old_tag' => 'CABINETDEMO', 'new_tag' => 'NEUF', 'date_creation' => date('Y-m-d H:i:s'), 'date_end' => null]);
$done = $change(12);
$left = $M::getDeparture(5)['tag'] ?? null;
$check('le TAG parti de l\'entité est le sien, pas celui que le PC envoyait : il n\'est jamais reproposé', [$done['ok'], $DB->row('glpi_entities', 5)['tag'] ?? '', $left, PluginPrintgestionAgentdeploy::proposeTag('Neuf', 5, (string) $left)], [true, '', 'NEUF', 'NEUF-2']);

// Aperçu périmé à l'étape 1 : reprendre ne servirait à rien, le message ne le conseille pas.
change_reset();
Entity::$refuse = 9;
$stopped = $go()['message'];
Entity::$refuse = 0;
$DB->update('glpi_agents', ['tag' => 'AUTRE'], ['id' => 12]);
$stale = $M::resume(12, 1)['message'];
$check('arrêt : reprendre, ou oublier, jamais les deux', [str_contains($stopped, 'reprenez à cette étape'), str_contains($stale, 'oubliez ce déplacement'), str_contains($stale, 'reprenez à cette étape')], [true, true, false]);

// TAG de la cible déjà envoyé par la sonde (déplacement fini à la main) : aucun choix à faire.
change_reset();
$DB->update('glpi_entities', ['tag' => null], ['id' => 5]);
$DB->update('glpi_entities', ['tag' => 'CABINETDEMO'], ['id' => 9]);
$check('la sonde envoie déjà le TAG de la cible : pas de choix affiché, garder se lance', [$radio($screen(12), 'keep'), str_contains($screen(12), "name='start'"), $M::buildPlan(12, 9)['steps'][1]['status']], ['absent', true, 'already']);
$check('… et changer, demandé par l\'adresse, n\'envoie rien', [$change(12)['ok'], $pending(), $where()['pc']], [true, [], 9]);
Entity::$hook = false;

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
