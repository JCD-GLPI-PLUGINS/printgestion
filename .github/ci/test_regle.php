<?php
/**
 * Règle d'entité unique sur la base simulée (fakeglpi.php), 1.0.4 : couverture des sondes alignée sur GLPI Inventory
 * (entité de la plage et ses entités mères, tâches d'inventaire réseau actives, identifiant SNMP, cibles directes),
 * raison d'une sonde sans imprimante à relever (zeroReason), et « Relever quand même » : garde-fous, ajout, retrait,
 * avertissement du raccordement, page d'aperçu.
 *
 * Cas reproduit avec des noms fictifs : sonde et plages dans MAIRIEEXEMPLE, imprimantes rangées dans l'entité sœur
 * CABINETDEMO, sous un même revendeur.
 *
 * Usage : php test_regle.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';

define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');

function importArrayFromDB($value) { $decoded = json_decode((string) $value, true); return is_array($decoded) ? $decoded : []; }
function exportArrayToDB($value) { return json_encode($value); }

class FakeCache {
    private array $data = [];
    public function get($key) { return $this->data[$key] ?? null; }
    public function set($key, $value, $ttl = null) { $this->data[$key] = $value; return true; }
    public function delete($key) { unset($this->data[$key]); return true; }
}
class Log {
    const HISTORY_LOG_SIMPLE_MESSAGE = 12;
    public static array $entries = [];
    static function history($items_id, $itemtype, $changes, $itemtype_link = '', $linked_action = 0) { self::$entries[] = [$itemtype, (int) $items_id, $changes[2]]; }
}
class Printer extends CommonDBTM {
    public static $rightname = 'printer';
    static function getFormURLWithID($id) { return '/front/printer.form.php?id=' . $id; }
}
class Agent extends CommonDBTM {
    static function canView() { return true; }
    static function getFormURLWithID($id) { return '/front/agent.form.php?id=' . $id; }
}
class Computer extends CommonDBTM {}
class SNMPCredential extends CommonDBTM {}
class Transfer extends CommonDBTM {}
class Entity extends CommonDBTM {
    public static array $transfers = [];
    static function getTable($classname = null) { return 'glpi_entities'; }
    static function getUsedConfig($fieldref, $entities_id, $fieldval = '', $default_value = -2) { return self::$transfers[(int) $entities_id] ?? 0; }
}
class PluginGlpiinventoryTask extends CommonDBTM {
    public static array $forced = [];
    static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_tasks'; }
    public function forceRunning(): void { self::$forced[] = $this->getID(); }
}
class PluginGlpiinventoryTaskjob extends CommonDBTM {
    static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_taskjobs'; }
}
class PluginGlpiinventoryTaskjobstate extends CommonDBTM {
    const PREPARED = 0;
    const SERVER_HAS_SENT_DATA = 1;
    const AGENT_HAS_SENT_DATA = 2;
    const FINISHED = 3;
    static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_taskjobstates'; }
    public function cancel(string $reason = ''): void { global $DB; $DB->update(self::getTable(), ['state' => self::FINISHED, 'comment' => $reason], ['id' => $this->getID()]); }
}
class PluginGlpiinventoryIPRange extends CommonDBTM {
    static function getTable($classname = null) { return 'glpi_plugin_glpiinventory_ipranges'; }
}
// Ce que la règle lit des autres classes du plugin, réduit à l'essentiel.
class PluginPrintgestionCollectsetup {
    const METHODS     = ['networkdiscovery' => 'NETWORKDISCOVERY', 'networkinventory' => 'NETWORKINVENTORY'];
    const RANGE_TYPE  = 'PluginGlpiinventoryIPRange';
    const NAME_PREFIX = 'Print Gestion · ';
    static function isAvailable(): bool { return true; }
    static function getTaskIds($racc, string $method): array {
        return array_map('intval', importArrayFromDB($racc->fields[$method === 'networkdiscovery' ? 'discovery_tasks' : 'inventory_tasks'] ?? '[]'));
    }
    static function getMethodLabel(string $method): string { return $method === 'networkdiscovery' ? 'Découverte réseau' : 'Inventaire réseau (SNMP)'; }
    /** Vérifications demandées (raccordement) : une ligne d'information et un avertissement rendus. */
    public static array $verified = [];
    static function verify($racc): array {
        self::$verified[] = (int) $racc->getID();
        return ['events' => [['info', 'Point sans nouvelle'], ['warning', 'Avertissement de la vérification']]];
    }
}
class PluginPrintgestionRaccordement extends CommonDBTM {
    const IPS_TABLE        = 'glpi_plugin_printgestion_raccordementips';
    const STATUS_TRIGGERED = 'triggered';
    const STATUS_CLOSED    = 'closed';
    const STATUS_ABANDONED = 'abandoned';
    public static array $logs = [];
    public static int $lost = 0;
    static function countLostByMove(int $agents_id, int $target): int { return self::$lost; }
    static function getTable($classname = null) { return 'glpi_plugin_printgestion_raccordements'; }
    static function getPageURL(?int $id = null, ?int $entities_id = null, int $step = 0): string { return '/front/raccordement.php?id=' . $id; }
    public function addLog(int $step, string $level, string $message): void { self::$logs[] = [$step, $level, $message]; }
}
class PluginPrintgestionAgentalert {
    public static array $coverage = [];
    public static int $invalidated = 0;
    static function getCachedCoverage(): array { return self::$coverage; }
    static function invalidateCoverageCache(): void { self::$invalidated++; }
}
class PluginPrintgestionCollect {
    /** Imports posés par le test : printers_id => ['snmp', 'discovery', 'agents_id']. */
    public static array $dates = [];
    static function getImportDates(array $printer_ids): array { return array_intersect_key(self::$dates, array_flip(array_map('intval', $printer_ids))); }
    static function getSilentDays(): int { return 3; }
}
class PluginPrintgestionCollectfrequency {
    public static array $released = [];
    static function releaseTasks(array $tasks_ids): void { self::$released = array_merge(self::$released, $tasks_ids); }
    static function getSilentDaysForEntity(int $entities_id): int { return 3; }
}
class PluginPrintgestionProbeevent { static function ensureSchema(): bool { return false; } }
class NetworkPort extends CommonDBTM {}
define('DELETE', 4);
class PluginPrintgestionProbemove {
    public static bool $can = true;
    static function canMove(int $agents_id, int $target_entities_id = 0): bool { return self::$can; }
    static function getMoveUrl(int $agents_id, int $target_entities_id = 0): string { return '/front/probemove.php?agents_id=' . $agents_id . '&entities_id=' . $target_entities_id; }
}
class PluginPrintgestionProbekey { static function getForAgent(int $agents_id): ?array { return null; } }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['entityscope', 'agentsetting', 'directtarget', 'printerexclusion', 'ui', 'printeragent'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$FAILURES = 0;
$check    = fake_check();
$E        = 'PluginPrintgestionEntityscope';
$D        = 'PluginPrintgestionDirecttarget';

/**
 * Arbre : racine (0) > REVENDEUR (1) > MAIRIEEXEMPLE (2) > ANNEXE (4) ; REVENDEUR > CABINETDEMO (3), AUTRESITE (6,
 * transfert d'office) ; entité 99 hors des droits de l'utilisateur.
 * Sonde 50 (raccordement 7, MAIRIEEXEMPLE) : plage 1 192.0.2.0/24 dans MAIRIEEXEMPLE, tâche d'inventaire 10 (job 20)
 * et de découverte 11 (job 21), restreintes à l'entité de la tâche.
 */
function regle_reset(): void {
    global $DB, $GLPI_CACHE;

    fake_reset();
    $GLPI_CACHE = new FakeCache();
    PluginPrintgestionEntityscope::resetInventoryCache();
    PluginPrintgestionAgentalert::$coverage      = [];
    PluginPrintgestionAgentalert::$invalidated   = 0;
    PluginPrintgestionCollectfrequency::$released = [];
    PluginGlpiinventoryTask::$forced             = [];
    PluginPrintgestionRaccordement::$logs        = [];
    PluginPrintgestionCollectsetup::$verified    = [];
    PluginPrintgestionCollect::$dates            = [];
    Log::$entries                                = [];
    Entity::$transfers                           = [6 => 3];
    $printer = static fn(int $id, int $entity, string $serial, int $snmp, int $deleted = 0): array => [
        'id' => $id, 'name' => 'IMP-' . $id, 'serial' => $serial, 'entities_id' => $entity, 'is_deleted' => $deleted,
        'is_template' => 0, 'snmpcredentials_id' => $snmp,
    ];
    $ip = static fn(int $printers_id, string $address): array => [
        'id' => $printers_id, 'name' => $address, 'mainitemtype' => 'Printer', 'mainitems_id' => $printers_id, 'version' => 4, 'is_deleted' => 0,
    ];
    $job = static fn(int $id, int $tasks_id, string $method, array $ranges, int $agents_id, array $printers = []): array => [
        'id' => $id, 'plugin_glpiinventory_tasks_id' => $tasks_id, 'method' => $method, 'restrict_to_task_entity' => 1,
        'targets' => json_encode(array_merge(
            array_map(static fn(int $r): array => ['PluginGlpiinventoryIPRange' => (string) $r], $ranges),
            array_map(static fn(int $p): array => ['Printer' => (string) $p], $printers)
        )),
        'actors'  => json_encode([['Agent' => (string) $agents_id]]),
    ];
    $DB->tables += [
        'glpi_entities'        => [
            ['id' => 0, 'entities_id' => null], ['id' => 1, 'entities_id' => 0], ['id' => 2, 'entities_id' => 1],
            ['id' => 3, 'entities_id' => 1], ['id' => 4, 'entities_id' => 2], ['id' => 6, 'entities_id' => 1], ['id' => 99, 'entities_id' => 0],
        ],
        'glpi_snmpcredentials' => [['id' => 5, 'is_deleted' => 0]],
        'glpi_transfers'       => [['id' => 3]],
        'glpi_agents'          => array_map(static fn(int $id): array => ['id' => $id, 'name' => 'PCSONDE-' . $id, 'entities_id' => 2, 'version' => '{"glpi-agent":"1.11"}', 'last_contact' => '2026-11-07 09:00:00', 'itemtype' => 'Computer', 'items_id' => 0], [50, 51, 52, 53, 54, 55, 56, 57]),
        'glpi_plugin_glpiinventory_ipranges' => [
            ['id' => 1, 'name' => 'Print Gestion · MAIRIEEXEMPLE', 'entities_id' => 2, 'ip_start' => '192.0.2.1', 'ip_end' => '192.0.2.254'],
            ['id' => 2, 'name' => 'Plage 2', 'entities_id' => 2, 'ip_start' => '198.51.100.1', 'ip_end' => '198.51.100.254'],
            ['id' => 3, 'name' => 'Plage 3', 'entities_id' => 2, 'ip_start' => '203.0.113.1', 'ip_end' => '203.0.113.254'],
            ['id' => 4, 'name' => 'Plage 4', 'entities_id' => 2, 'ip_start' => '10.99.0.1', 'ip_end' => '10.99.0.254'],
            ['id' => 5, 'name' => 'Plage du revendeur', 'entities_id' => 1, 'ip_start' => '172.16.5.1', 'ip_end' => '172.16.5.254'],
            ['id' => 6, 'name' => 'Plage 6', 'entities_id' => 2, 'ip_start' => '10.20.0.1', 'ip_end' => '10.20.0.254'],
        ],
        'glpi_plugin_glpiinventory_tasks' => [
            ['id' => 10, 'name' => 'Print Gestion · MAIRIEEXEMPLE · relevé', 'entities_id' => 2, 'is_active' => 1],
            ['id' => 11, 'name' => 'Print Gestion · MAIRIEEXEMPLE · découverte', 'entities_id' => 2, 'is_active' => 1],
            ['id' => 12, 'name' => 'Relevé 51', 'entities_id' => 2, 'is_active' => 1],
            ['id' => 13, 'name' => 'Découverte 53', 'entities_id' => 2, 'is_active' => 1],
            ['id' => 14, 'name' => 'Relevé 54', 'entities_id' => 2, 'is_active' => 1],
            ['id' => 15, 'name' => 'Relevé 55', 'entities_id' => 2, 'is_active' => 1],
            ['id' => 16, 'name' => 'Relevé 56', 'entities_id' => 1, 'is_active' => 1],
            ['id' => 17, 'name' => 'Relevé 57', 'entities_id' => 2, 'is_active' => 1],
        ],
        'glpi_plugin_glpiinventory_taskjobs' => [
            $job(20, 10, 'networkinventory', [1], 50),
            $job(21, 11, 'networkdiscovery', [1], 50),
            $job(22, 12, 'networkinventory', [2], 51),
            $job(23, 13, 'networkdiscovery', [2], 53),
            $job(24, 14, 'networkinventory', [3], 54),
            $job(25, 15, 'networkinventory', [4], 55),
            $job(26, 16, 'networkinventory', [5], 56),
            $job(27, 17, 'networkinventory', [6], 57),
        ],
        'glpi_plugin_glpiinventory_taskjobstates' => [
            ['id' => 900, 'plugin_glpiinventory_taskjobs_id' => 20, 'itemtype' => 'Printer', 'items_id' => 101, 'state' => 0, 'agents_id' => 50],
            ['id' => 901, 'plugin_glpiinventory_taskjobs_id' => 20, 'itemtype' => 'Printer', 'items_id' => 101, 'state' => 1, 'agents_id' => 50],
        ],
        'glpi_plugin_printgestion_raccordements' => [
            ['id' => 7, 'entities_id' => 2, 'agents_id' => 50, 'status' => 'triggered', 'inventory_tasks' => '[10]', 'discovery_tasks' => '[11]'],
        ],
        'glpi_plugin_printgestion_raccordementips' => array_map(
            static fn(int $id): array => ['id' => $id, 'plugin_printgestion_raccordements_id' => 7, 'ip' => '192.0.2.' . ($id - 100), 'ip_num' => $id, 'itemtype' => 'Printer', 'items_id' => $id, 'result' => 'wrong_entity'],
            [101, 102, 104, 105, 111, 112, 113]
        ),
    ];
    // MAIRIEEXEMPLE (2) : 105 ; REVENDEUR (1) : 106, 115 ; CABINETDEMO (3, sœur) : 101 à 104, 108, 111 ; ANNEXE (4, fille) :
    // 107, 110 ; AUTRESITE (6, transfert d'office) : 112 ; hors des droits (99) : 113. Sonde 57 : plage 6 dans
    // MAIRIEEXEMPLE, où seule 115, rangée chez le revendeur, a son adresse.
    $DB->tables['glpi_printers'] = [
        $printer(101, 3, 'CNB1A00001', 5),
        $printer(102, 3, 'CNB1A00002', 5),
        $printer(103, 4, 'CNB1A00002', 5, 1),
        $printer(104, 3, 'CNB1A00004', 0),
        $printer(105, 2, 'CNB1A00005', 5),
        $printer(106, 1, 'CNB1A00006', 5),
        $printer(107, 4, 'CNB1A00007', 5),
        $printer(108, 3, 'CNB1A00008', 5),
        $printer(109, 2, 'CNB1A00009', 0),
        $printer(110, 2, 'CNB1A00010', 5),
        $printer(111, 3, '00000', 5),
        $printer(112, 6, 'CNB1A00012', 5),
        $printer(113, 99, 'CNB1A00013', 5),
        $printer(115, 1, 'CNB1A00015', 5),
    ];
    $DB->tables['glpi_ipaddresses'] = [
        $ip(101, '192.0.2.1'), $ip(102, '192.0.2.2'), $ip(104, '192.0.2.4'), $ip(105, '192.0.2.5'), $ip(106, '192.0.2.6'),
        $ip(107, '192.0.2.7'), $ip(108, '198.51.100.8'), $ip(109, '203.0.113.9'), $ip(110, '172.16.5.10'), $ip(111, '192.0.2.11'),
        $ip(112, '192.0.2.12'), $ip(113, '192.0.2.13'), $ip(115, '10.20.0.15'),
    ];
}

$coverage_of = static fn(int $agents_id): array => (static function (array $ids): array { sort($ids); return $ids; })(array_keys(PluginPrintgestionAgentsetting::computeCoverage()[$agents_id] ?? []));

// ── Couverture : la règle de GLPI Inventory ───────────────────────────────────
regle_reset();
$check('sonde de MAIRIEEXEMPLE : son entité seulement (sœur, fille, sans SNMP exclues ; entité mère jamais vue)', $coverage_of(50), [105]);
$check('plage du revendeur : l\'imprimante de l\'entité fille n\'est plus comptée', $coverage_of(56), []);

// Imprimante du revendeur (entité mère) dans la plage d'un client : seulement sur preuve que la sonde la voit — sinon
// une imprimante de la racine à adresse privée serait confiée aux sondes de tous les clients.
$sighting = static function (int $agents_id, int $printers_id, string $result, string $status = 'triggered'): void {
    global $DB;
    static $next = 500;
    $next++;
    $DB->tables['glpi_plugin_printgestion_raccordements'][]   = ['id' => $next, 'entities_id' => 2, 'agents_id' => $agents_id, 'status' => $status, 'inventory_tasks' => '[]', 'discovery_tasks' => '[]'];
    $DB->tables['glpi_plugin_printgestion_raccordementips'][] = ['id' => $next, 'plugin_printgestion_raccordements_id' => $next, 'ip' => '10.20.0.' . $printers_id, 'ip_num' => $next, 'itemtype' => 'Printer', 'items_id' => $printers_id, 'result' => $result];
};
$check('entité mère jamais vue : pas confiée', $coverage_of(57), []);
$sighting(57, 115, 'wrong_entity');
$sighting(57, 115, 'found', 'abandoned');
$sighting(51, 115, 'found');
$check('vue seulement « autre entité », par un raccordement abandonné ou par une autre sonde : toujours pas', $coverage_of(57), []);
$sighting(57, 115, 'waiting_inventory');
$check('trouvée par la découverte d\'un raccordement de la sonde : confiée', $coverage_of(57), [115]);
regle_reset();
PluginPrintgestionCollect::$dates = [115 => ['snmp' => null, 'discovery' => '2026-11-06 08:00:00', 'agents_id' => 57]];
$check('importée par la sonde (découverte) : confiée', $coverage_of(57), [115]);
PluginPrintgestionCollect::$dates = [106 => ['snmp' => '2026-11-06 08:00:00', 'discovery' => null, 'agents_id' => 50]];
$check('dernier inventaire réseau par la sonde : confiée (et comptée une fois)', $coverage_of(50), [105, 106]);
regle_reset();
$check('découverte seule : rien à relever', $coverage_of(53), []);

$DB->tables['glpi_plugin_glpiinventory_taskjobs'][0]['restrict_to_task_entity'] = 0;
$check('job non restreint à l\'entité de la tâche : toute la plage, sans preuve', $coverage_of(50), [101, 102, 105, 106, 107, 111, 112, 113]);

regle_reset();
$DB->tables['glpi_plugin_glpiinventory_tasks'][0]['is_active'] = 0;
$check('tâche d\'inventaire désactivée : rien', $coverage_of(50), []);

// ── Entités filles : hors de GLPI Inventory, mais lues par le script de la sonde ─
regle_reset();
$below_of = static function (): array {
    $below = null;
    PluginPrintgestionAgentsetting::computeCoverage($below);
    return $below;
};
$check('entité fille, à une adresse de la plage : donnée au script de la sonde, sans entrer dans la couverture', $below_of(), [50 => [107 => true], 56 => [110 => true]]);
PluginPrintgestionCollect::$dates = [107 => ['snmp' => '2026-11-06 08:00:00', 'discovery' => null, 'agents_id' => 51]];
$check('déjà relevée par une autre sonde : pas donnée en plus', $below_of(), [56 => [110 => true]]);
regle_reset();
$DB->tables['glpi_plugin_glpiinventory_tasks'][0]['is_active'] = 0;
$check('tâche désactivée : rien', $below_of(), [56 => [110 => true]]);

// ── Pourquoi une sonde n'a rien à relever ─────────────────────────────────────
regle_reset();
PluginPrintgestionAgentalert::$coverage = PluginPrintgestionAgentsetting::computeCoverage();
$check('sonde qui relève : pas de raison', $E::zeroReason(50), null);
$reason = $E::zeroReason(51);
$check('plages dans MAIRIEEXEMPLE, imprimante dans la sœur : other_entity', [$reason['code'], $reason['range_entities'], $reason['printer_entities']], ['other_entity', [2], [3]]);
$check('texte de l\'écran : relation dite', str_contains($reason['text'], 'entité sœur'), true);
$check('version courte : ASCII, numéros d\'entité', [preg_match('/^[\x20-\x7e]*$/', $reason['short']), str_contains($reason['short'], 'entite 3 (entite soeur)')], [1, true]);
$check('aucune plage confiée : no_range', $E::zeroReason(52)['code'], 'no_range');
$check('découverte seule : no_task', $E::zeroReason(53)['code'], 'no_task');
$check('imprimante à portée sans identifiant SNMP : no_snmp', $E::zeroReason(54)['code'], 'no_snmp');
$check('aucune imprimante dans la plage : no_printer', $E::zeroReason(55)['code'], 'no_printer');
$reason = $E::zeroReason(56);
$check('plage de l\'entité mère, imprimante dans l\'entité fille : expliqué', [$reason['code'], str_contains($reason['text'], 'entité fille')], ['other_entity', true]);
// Une deuxième entité fille du revendeur dans la même plage : « entités filles », au pluriel.
$DB->tables['glpi_printers'][]    = ['id' => 114, 'name' => 'IMP-114', 'serial' => 'CNB1A00014', 'entities_id' => 3, 'is_deleted' => 0, 'is_template' => 0, 'snmpcredentials_id' => 5];
$DB->tables['glpi_ipaddresses'][] = ['id' => 114, 'name' => '172.16.5.14', 'mainitemtype' => 'Printer', 'mainitems_id' => 114, 'version' => 4, 'is_deleted' => 0];
$E::forgetZeroReason(56);
$reason = $E::zeroReason(56);
$check('deux entités filles citées : au pluriel, dans le texte et la version courte', [$reason['printer_entities'], str_contains($reason['text'], '(entités filles)'), str_contains($reason['short'], '(entites filles)')], [[2, 3], true, true]);
// Plages ou tâches changées : la raison de l'écran et celle du journal du PC (Probekey, une heure) sont oubliées
// ensemble, celles des autres sondes restent.
$GLPI_CACHE->set($E::PROBE_ZERO_CACHE_PREFIX . 56, ['code' => 'other_entity', 'short' => 'ancienne raison']);
$GLPI_CACHE->set($E::PROBE_ZERO_CACHE_PREFIX . 52, ['code' => 'no_range', 'short' => 'autre sonde']);
$E::forgetZeroReason(56);
$check('raison oubliée : écran et journal du PC, pas les autres sondes', [
    $GLPI_CACHE->get($E::ZERO_CACHE_PREFIX . 56),
    $GLPI_CACHE->get($E::PROBE_ZERO_CACHE_PREFIX . 56),
    $GLPI_CACHE->get($E::PROBE_ZERO_CACHE_PREFIX . 52)['short'] ?? null,
    $GLPI_CACHE->get($E::ZERO_CACHE_PREFIX . 52) !== null,
], [null, null, 'autre sonde', true]);
$probekey = (string) @file_get_contents($inc . '/probekey.class.php');
$check('clé du journal du PC : la même que celle de Probekey', str_contains($probekey, "'" . $E::PROBE_ZERO_CACHE_PREFIX . "' . \$agents_id") || str_contains($probekey, 'PROBE_ZERO_CACHE_PREFIX . $agents_id'), true);
$reason = $E::zeroReason(57);
$check('seule imprimante dans ses plages : du revendeur, jamais vue — dit comme tel', [
    $reason['code'],
    $reason['printer_entities'],
    str_contains($reason['text'], 'jamais trouvée'),
    str_contains($reason['text'], '(entité mère)'),
    str_contains($reason['text'], 'ne relève que'),
    str_contains($reason['short'], 'jamais vue(s) par cette sonde : imprimantes dans l entite 1 (entite mere)'),
], ['other_entity', [1], true, true, false, true]);
$check('nom d\'une entité hors des droits : masqué', $E::entityLabel(99), 'une entité hors de vos droits');

// ── Carte « Sonde responsable » ───────────────────────────────────────────────
$card = static function (int $printers_id): string {
    $printer = new Printer();
    $printer->getFromDB($printers_id);
    ob_start();
    (new ReflectionMethod('PluginPrintgestionPrinteragent', 'render'))->invoke(null, $printer, false);
    return (string) ob_get_clean();
};
$html = $card(101);
$check('imprimante de la sœur vue par la découverte : sonde trouvée, « pas relevée », relation et raison dites', [
    str_contains($html, 'PCSONDE-50'),
    str_contains($html, 'pas relevée'),
    str_contains($html, 'entité sœur'),
    str_contains($html, 'Aucune sonde'),
], [true, true, true, false]);
$check('la découverte (jamais filtrée par entité) n\'est pas dite « hors de portée », l\'inventaire réseau si', [
    str_contains($html, 'Découverte réseau : tâche « Print Gestion · MAIRIEEXEMPLE · découverte », plage « Print Gestion · MAIRIEEXEMPLE »'),
    str_contains($html, 'découverte », plage « Print Gestion · MAIRIEEXEMPLE » — hors'),
    substr_count($html, 'hors de portée'),
], [true, false, 1]);
$check('d\'abord déplacer la sonde vers son entité, puis « Relever quand même »', [
    str_contains($html, 'probemove.php?agents_id=50&amp;entities_id=3'),
    strpos($html, 'Déplacer la sonde') !== false && strpos($html, 'Déplacer la sonde') < (int) strpos($html, 'Relever quand même'),
], [true, true]);
PluginPrintgestionRaccordement::$lost = 12;
$html = $card(101);
$check('la sonde y perdrait des imprimantes déjà relevées : « Déplacer la sonde » pas proposé, « Relever quand même » si', [str_contains($html, 'Déplacer la sonde'), str_contains($html, 'Relever quand même')], [false, true]);
PluginPrintgestionRaccordement::$lost = 0;
$html = $card(105);
$check('imprimante de l\'entité de la sonde : relevée, aucune ligne d\'état', [str_contains($html, 'PCSONDE-50'), str_contains($html, 'pas relevée'), str_contains($html, 'hors de son entité')], [true, false, false]);
$html = $card(108);
$check('plage d\'une autre entité sans autre preuve : sonde non montrée, vraie raison', [
    str_contains($html, 'PCSONDE-51'),
    str_contains($html, 'Aucune sonde ne la relève'),
    str_contains($html, 'ne contient son adresse 198.51.100.8'),
], [false, true, true]);
$html = $card(109);
$check('imprimante à portée sans identifiant SNMP : « pas relevée », raison SNMP', [str_contains($html, 'PCSONDE-54'), str_contains($html, 'identifiant SNMP')], [true, true]);
$html = $card(115);
$check('imprimante du revendeur jamais vue par la sonde du client : pas de sonde, la vraie raison', [
    str_contains($html, 'PCSONDE-57'),
    str_contains($html, 'Aucune sonde ne la relève'),
    str_contains($html, 'aucune de ses sondes ne l&#039;a trouvée'),
], [false, true, true]);
PluginPrintgestionCollect::$dates = [115 => ['snmp' => '2026-11-06 08:00:00', 'discovery' => null, 'agents_id' => 57]];
$html = $card(115);
$check('relevée par cette sonde : montrée, relevée, entité mère dite', [str_contains($html, 'PCSONDE-57'), str_contains($html, 'pas relevée'), str_contains($html, 'entité fille')], [true, false, true]);
PluginPrintgestionCollect::$dates = [];

// ── Relever quand même : garde-fous ───────────────────────────────────────────
$racc = new PluginPrintgestionRaccordement();
$racc->getFromDB(7);
$candidates = $D::getCandidates($racc);
$states     = array_map(static fn(array $c): string => $c['state'], $candidates);
ksort($states);
$check('imprimantes proposées : hors de portée seulement (105, dans l\'entité, absente)', array_keys($states), [101, 102, 104, 111, 112, 113]);
$check('seule 101 passe les garde-fous', array_keys(array_filter($states, static fn(string $s): bool => $s === $D::ELIGIBLE)), [101]);
$check('numéro de série porté aussi par une fiche à la corbeille : écartée', str_contains($candidates[102]['reason'], '2 fiches'), true);
$check('sans identifiant SNMP : écartée', str_contains($candidates[104]['reason'], 'identifiant SNMP'), true);
$check('numéro de série générique : écartée', str_contains($candidates[111]['reason'], 'générique'), true);
$check('entité à transfert d\'office : écartée', str_contains($candidates[112]['reason'], 'transfère'), true);
$check('entité hors des droits : écartée', str_contains($candidates[113]['reason'], 'hors de vos droits'), true);
$check('relation affichée : entité sœur', $candidates[101]['relation'], 'sister');
// Une autre sonde relève déjà 101 : pas de cible en double ; muette, elle ne compte pas ; nom masqué hors des droits.
$DB->update('glpi_agents', ['last_contact' => date('Y-m-d H:i:s')], ['id' => 51]);
PluginPrintgestionAgentalert::$coverage = [51 => [101 => true], 50 => [105 => true]];
$check('déjà relevée par une autre sonde : écartée, la sonde nommée', [$D::getCandidates($racc, true)[101]['state'], $D::getCandidates($racc)[101]['reason']], [$D::REFUSED, 'Déjà relevée par la sonde « PCSONDE-51 ».']);
$DB->update('glpi_agents', ['entities_id' => 99], ['id' => 51]);
$check('sonde d\'une entité hors des droits : nom masqué', $D::getCandidates($racc, true)[101]['reason'], 'Déjà relevée par une sonde d\'une entité hors de vos droits.');
$DB->update('glpi_agents', ['entities_id' => 2, 'last_contact' => '2026-01-01 08:00:00'], ['id' => 51]);
$check('l\'autre sonde est muette : de nouveau proposée', $D::getCandidates($racc, true)[101]['state'], $D::ELIGIBLE);
PluginPrintgestionAgentalert::$coverage = [];
$D::getCandidates($racc, true);
$check('countEligible', $D::countEligible(7), 1);
Session::$can_update = false;
$check('sans droit de modification : rien à proposer', $D::countEligible(7), 0);
$check('sans droit de modification : ajout refusé', $D::add($racc, [101])['ok'], false);
Session::$can_update = true;

// ── Ajout ─────────────────────────────────────────────────────────────────────
$result = $D::add($racc, [101, 102]);
$check('ajout : accepté pour 101, 102 dite écartée', [$result['ok'], str_contains($result['message'], 'IMP-102')], [true, true]);
$targets = json_decode($DB->row('glpi_plugin_glpiinventory_taskjobs', 20)['targets'], true);
$check('cible directe écrite dans le job d\'inventaire de la sonde', $targets, [['PluginGlpiinventoryIPRange' => '1'], ['Printer' => '101']]);
$check('tâche relancée, couverture invalidée', [PluginPrintgestionCollectfrequency::$released, PluginGlpiinventoryTask::$forced, PluginPrintgestionAgentalert::$invalidated], [[10], [10], 1]);
$check('raccordement revérifié tout de suite, sans les lignes d\'information', [PluginPrintgestionCollectsetup::$verified, array_column(PluginPrintgestionRaccordement::$logs, 2)], [[7], ['Avertissement de la vérification', 'Relevée dans son entité actuelle (cible directe de la tâche « Print Gestion · MAIRIEEXEMPLE · relevé ») : IMP-101 (n° 101).']]);
$check('journal du raccordement et historique de l\'imprimante et de la sonde', [count(PluginPrintgestionRaccordement::$logs), array_column(Log::$entries, 0)], [2, ['Printer', 'Agent']]);
$check('la couverture de la sonde l\'inclut (lecture d\'état par le script)', $coverage_of(50), [101, 105]);
$E::resetInventoryCache();
$check('cible directe reconnue (résultat du raccordement)', [$E::isDirectTarget(101, 2), $E::isDirectTarget(102, 2), $E::isDirectTarget(101, 3)], [true, false, false]);
// Deux sondes dans MAIRIEEXEMPLE : la cible posée pour la sonde 50 ne fait pas relever 101 par la sonde 51.
$check('cible directe : seulement pour la sonde qui la porte', [$E::isDirectTarget(101, 2, 50), $E::isDirectTarget(101, 2, 51)], [true, false]);
$check('déjà ciblée : plus proposée, listée comme relevée', [$D::getCandidates($racc, true)[101]['state'], $D::countEligible(7)], [$D::TARGETED, 0]);
$DB->update('glpi_agents', ['last_contact' => date('Y-m-d H:i:s')], ['id' => 51]);
PluginPrintgestionAgentalert::$coverage = [51 => [101 => true]];
$check('cible posée, relevée aussi par une autre sonde : dite inutile', $D::getCandidates($racc, true)[101]['reason'], 'Relevée aussi par la sonde « PCSONDE-51 » : la cible n\'est plus utile.');
PluginPrintgestionAgentalert::$coverage = [];
$D::getCandidates($racc, true);
$check('avertissement du raccordement', str_contains($D::renderRaccordementNotice($racc), '1 imprimante relevée hors de son entité'), true);
$html = $card(101);
$check('carte : « relevée hors de son entité par la sonde », lien pour gérer', [
    str_contains($html, 'Relevée hors de son entité par la sonde « PCSONDE-50 »'),
    str_contains($html, 'directtarget.php?id=7'),
    str_contains($html, 'pas relevée'),
], [true, true, false]);
$again = $D::add($racc, [101]);
$check('ajout répété : rien en double', [$again['ok'], count(json_decode($DB->row('glpi_plugin_glpiinventory_taskjobs', 20)['targets'], true))], [false, 2]);

$render = static function () use ($racc, $D): string {
    ob_start();
    $D::showPage($racc);
    return (string) ob_get_clean();
};
$page = $render();
$check('page : relevées avec « Retirer », écartées dites ; imprimantes dans trois entités, pas de déplacement proposé', [
    str_contains($page, 'Retirer'),
    str_contains($page, 'écartées'),
    str_contains($page, 'Déplacer la sonde'),
], [true, true, false]);
// Toutes les imprimantes hors de portée dans CABINETDEMO : déplacer la sonde est proposé, avant le reste.
$DB->tables['glpi_plugin_printgestion_raccordementips'] = array_values(array_filter(
    $DB->tables['glpi_plugin_printgestion_raccordementips'],
    static fn(array $row): bool => !in_array((int) $row['items_id'], [112, 113], true)
));
$D::getCandidates($racc, true);
$page = $render();
$check('page : déplacement de la sonde proposé d\'abord, vers CABINETDEMO', [
    str_contains($page, 'entities_id=3'),
    strpos($page, 'Déplacer la sonde') !== false && strpos($page, 'Déplacer la sonde') < strpos($page, 'relevée hors de son entité'),
], [true, true]);
PluginPrintgestionProbemove::$can = false;
$check('déplacement non permis : pas proposé', str_contains($render(), 'Déplacer la sonde'), false);
PluginPrintgestionProbemove::$can = true;
PluginPrintgestionRaccordement::$lost = 12;
$check('la sonde perdrait des imprimantes déjà relevées : déplacement pas proposé sur la page', str_contains($render(), 'Déplacer la sonde'), false);
PluginPrintgestionRaccordement::$lost = 0;

// ── Retrait ───────────────────────────────────────────────────────────────────
$result = $D::remove($racc, 101);
$check('retrait : accepté, raccordement revérifié', [$result['ok'], array_count_values(PluginPrintgestionCollectsetup::$verified)[7] ?? 0], [true, 2]);
$check('cible retirée du job', json_decode($DB->row('glpi_plugin_glpiinventory_taskjobs', 20)['targets'], true), [['PluginGlpiinventoryIPRange' => '1']]);
$check('travail préparé annulé, travail déjà remis laissé', [$DB->row('glpi_plugin_glpiinventory_taskjobstates', 900)['state'], $DB->row('glpi_plugin_glpiinventory_taskjobstates', 901)['state']], [3, 1]);
$check('retrait d\'une imprimante non ciblée : refusé', $D::remove($racc, 105)['ok'], false);
$check('de nouveau proposée', $D::countEligible(7), 1);

// ── Tâche désactivée ──────────────────────────────────────────────────────────
regle_reset();
$DB->tables['glpi_plugin_glpiinventory_tasks'][0]['is_active'] = 0;
$racc = new PluginPrintgestionRaccordement();
$racc->getFromDB(7);
// Nouvelle base dans la même requête : relecture, sans le résultat gardé pour la requête.
$D::getCandidates($racc, true);
$check('tâche d\'inventaire de la sonde désactivée : écartée, rien écrit', [$D::countEligible(7), $D::add($racc, [101])['ok'], $DB->row('glpi_plugin_glpiinventory_taskjobs', 20)['targets']], [0, false, '[{"PluginGlpiinventoryIPRange":"1"}]']);

// ── Revérifié au moment d'écrire, et jamais plus que demandé ──────────────────
regle_reset();
$racc = new PluginPrintgestionRaccordement();
$racc->getFromDB(7);
$range_only = '[{"PluginGlpiinventoryIPRange":"1"}]';
$was        = $D::getCandidates($racc, true)[101]['state'];
$DB->insert('glpi_printers', ['serial' => $DB->row('glpi_printers', 101)['serial'], 'is_deleted' => 0] + $DB->row('glpi_printers', 101));
$DB->tables['glpi_printers'][array_key_last($DB->tables['glpi_printers'])]['id'] = 1101;
$check('doublon de numéro de série apparu depuis l\'affichage : ajout refusé, rien écrit', [$was, $D::add($racc, [101])['ok'], $DB->row('glpi_plugin_glpiinventory_taskjobs', 20)['targets']], [$D::ELIGIBLE, false, $range_only]);

regle_reset();
$DB->update('glpi_plugin_glpiinventory_taskjobs', ['targets' => '[{"PluginGlpiinventoryIPRange":"1"},{"Printer":"101"},{"Printer":"104"}]'], ['id' => 20]);
$D::getCandidates($racc, true);
$check('retrait d\'une cible : la plage et l\'autre cible restent', [$D::remove($racc, 101)['ok'], json_decode($DB->row('glpi_plugin_glpiinventory_taskjobs', 20)['targets'], true)],
    [true, [['PluginGlpiinventoryIPRange' => '1'], ['Printer' => '104']]]);
$E::resetInventoryCache();
$active = $E::isDirectTarget(104, 2);
$DB->tables['glpi_plugin_glpiinventory_tasks'][0]['is_active'] = 0;
$E::resetInventoryCache();
$check('cible directe d\'une tâche désactivée : ne compte pas comme relevée', [$active, $E::isDirectTarget(104, 2)], [true, false]);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
