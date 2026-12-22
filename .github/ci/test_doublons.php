<?php
/**
 * Doublons de numéro de série et sonde déjà en place, joués sur la base simulée (fakeglpi.php) — les règles pures sont
 * dans test_textes.php :
 *   - « Remonter à nouveau » sur un doublon : la règle part, la fiche reste à la corbeille ; sinon elle en sort ;
 *   - restauration native d'une imprimante exclue en doublon : annulée, sa règle gardée ; les autres imprimantes jamais ;
 *   - « Restaurer » du raccordement sur un doublon : refusé ;
 *   - countLostByMove() : ce que la sonde relève déjà, lu dans ses raccordements ;
 *   - recherche d'une fiche par l'inventaire (hook.php) : la fiche active avant celle de la corbeille.
 *
 * Usage : php test_doublons.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('MINUTE_TIMESTAMP', 60);
define('DELETE', 4);
defined('ERROR') || define('ERROR', 1);

function getAncestorsOf($table, $id) { return array_combine($a = PluginPrintgestionEntityscope::getAncestors((int) $id), $a); }

class CommonGLPI {}
class Entity extends CommonDBTM { static function getTable($classname = null) { return 'glpi_entities'; } }
class Cartridge extends CommonDBTM {}
class Agent extends CommonDBTM {}
class Transfer extends CommonDBTM { public static $rightname = 'transfer'; }
class Log { const HISTORY_LOG_SIMPLE_MESSAGE = 12; static function history($items_id, $itemtype, $changes, $itemtype_link = '', $linked_action = 0) {} }
class RefusedEquipment extends CommonDBTM {}
class RuleImportAsset extends CommonDBTM {
    static function getTable($classname = null) { return 'glpi_rules'; }
    public function delete(array $input, $force = false): bool { global $DB; return $DB->delete('glpi_rules', ['id' => $input['id']]); }
}
class PluginPrintgestionBilling { static function invalidateCache(): void {} }
class PluginPrintgestionAgentalert { static function invalidateCoverageCache(): void {} }
class PluginPrintgestionProbeevent { static function ensureSchema(): bool { return true; } }
class PluginPrintgestionProbefilter { public static bool $on = true; static function isSettingOn(): bool { return self::$on; } }
class Printer extends CommonDBTM {
    public $input;
    /** Comme CommonDBTM::restore() : crochet pre_item_restore (input vidé = annulé), écriture, crochet item_restore. */
    public function restore(array $input): bool {
        global $DB;
        $this->getFromDB($input['id']);
        $this->input = $input;
        PluginPrintgestionPrinterexclusion::onPrinterPreRestore($this);
        if (!is_array($this->input)) {
            return false;
        }
        $DB->update('glpi_printers', ['is_deleted' => 0], ['id' => $input['id']]);
        PluginPrintgestionPrinterexclusion::onPrinterRestore($this);
        return true;
    }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['printerexclusion', 'entityscope', 'raccordement'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$FAILURES = 0;
$check    = fake_check();
$R        = 'PluginPrintgestionRaccordement';
$X        = 'PluginPrintgestionPrinterexclusion';

// Imprimante 301 exclue (règle 70) et à la corbeille ; 302 porte le même numéro de série, ailleurs ($twin : hors corbeille).
$reset = static function (bool $twin): void {
    global $DB;

    fake_reset();
    Session::$denied = [];
    PluginPrintgestionEntityscope::resetInventoryCache();
    $printer = static fn(int $id, string $serial, int $entity, int $deleted, string $created = '2026-01-02 08:00:00'): array => ['id' => $id, 'name' => 'IMP-' . $id, 'serial' => $serial,
        'entities_id' => $entity, 'is_deleted' => $deleted, 'is_template' => 0, 'date_creation' => $created, 'locations_id' => 0];
    $DB->tables = array_merge($DB->tables, [
        'glpi_entities'      => [['id' => 0, 'entities_id' => null], ['id' => 5, 'entities_id' => 0], ['id' => 6, 'entities_id' => 5], ['id' => 9, 'entities_id' => 0]],
        'glpi_printers'      => [$printer(301, 'SERIE-A1', 5, 1), $printer(302, 'SERIE-A1', 9, $twin ? 0 : 1), $printer(303, 'SERIE-B2', 5, 1)],
        'glpi_rules'         => [['id' => 70], ['id' => 71]],
        'glpi_refusedequipments' => [],
        'glpi_contracts'     => [],
        'glpi_contracts_items' => [],
        'glpi_cartridges'    => [],
        'glpi_locations'     => [],
        'glpi_plugin_printgestion_printerexclusions' => [['id' => 1, 'printers_id' => 301, 'rules_id' => 70, 'name' => 'IMP-301', 'entities_id' => 5, 'is_recursive' => 0]],
        'glpi_plugin_printgestion_raccordements'     => [['id' => 1, 'entities_id' => 5, 'agents_id' => 12, 'status' => 'closed', 'date_configured' => '2026-11-10 08:00:00', 'date_triggered' => null, 'date_creation' => null]],
        'glpi_plugin_printgestion_raccordementips'   => array_map(static fn(int $id): array => ['id' => $id, 'plugin_printgestion_raccordements_id' => 1, 'itemtype' => 'Printer', 'items_id' => $id, 'result' => 'wrong_entity'], [301, 303]),
    ]);
};
/** Corbeille, règles restantes, exclusions restantes. */
$state = static function (int $id): array {
    global $DB;
    return [$DB->row('glpi_printers', $id)['is_deleted'], array_column($DB->tables['glpi_rules'], 'id'), count($DB->tables['glpi_plugin_printgestion_printerexclusions'])];
};
$adopt = static function (int $id): bool {
    $racc = new PluginPrintgestionRaccordement();
    $racc->getFromDB(1);
    return (new ReflectionMethod('PluginPrintgestionRaccordement', 'adoptPrinter'))->invoke($racc, $id)['ok'];
};

$reset(true);
$check('« Remonter à nouveau », doublon hors corbeille : la règle part, la fiche reste à la corbeille', [$X::readmit(1)['ok'], $state(301)], [true, [1, [71], 0]]);
$reset(true);
PluginPrintgestionProbefilter::$on = false;
$check('même cas, filtre des découvertes coupé (l\'inventaire pourrait ressortir la fiche) : refusé, rien changé', [$X::readmit(1)['ok'], $state(301)], [false, [1, [70, 71], 1]]);
PluginPrintgestionProbefilter::$on = true;
$reset(false);
$check('« Remonter à nouveau », pas de doublon (l\'autre est à la corbeille) : règle retirée, fiche restaurée', [$X::readmit(1)['ok'], $state(301)], [true, [0, [71], 0]]);
$reset(true);
$check('restauration native d\'une imprimante exclue en doublon : annulée, règle et exclusion gardées', [(new Printer())->restore(['id' => 301]), $state(301)], [false, [1, [70, 71], 1]]);
$check('restauration native d\'une imprimante jamais exclue : laissée à GLPI', [(new Printer())->restore(['id' => 303]), $state(303)], [true, [0, [70, 71], 1]]);
$reset(false);
$check('restauration native d\'une imprimante exclue sans doublon : faite, sa règle s\'en va', [(new Printer())->restore(['id' => 301]), $state(301)], [true, [0, [71], 0]]);
$reset(true);
$check('« Restaurer » du raccordement : refusé sur un doublon, fait sur les autres', [$adopt(301), $state(301)[0], $adopt(303), $state(303)[0]], [false, 1, true, 0]);

// ── Ce que la sonde perdrait ──────────────────────────────────────────────────
// Raccordement de l'entité 5 ; une fiche de l'entité 5, d'avant le raccordement, avec chaque résultat.
$lost = static function (array $printer = [], string $result = 'found', string $status = 'closed', int $agents_id = 12, int $target = 9): int {
    global $DB, $reset;
    $reset(false);
    $DB->update('glpi_printers', $printer + ['is_deleted' => 0], ['id' => 303]);
    $DB->update('glpi_plugin_printgestion_raccordementips', ['result' => $result], ['items_id' => 303]);
    $DB->update('glpi_plugin_printgestion_raccordements', ['status' => $status], ['id' => 1]);
    return PluginPrintgestionRaccordement::countLostByMove($agents_id, $target);
};
$check('déjà relevée (trouvée, sans niveaux, en attente) : perdue vers une entité sœur', [$lost(), $lost([], 'no_levels'), $lost([], 'waiting_inventory'), $lost([], 'found', 'triggered')], [1, 1, 1, 1]);
$check('pas relevée (autre entité, muette) ou raccordement pas lancé : rien à perdre', [$lost([], 'wrong_entity'), $lost([], 'no_snmp'), $lost([], 'found', 'draft')], [0, 0, 0]);
$check('à la corbeille, ou relevée par une autre sonde : pas comptée', [$lost(['is_deleted' => 1]), $lost([], 'found', 'closed', 13)], [0, 0]);
$check('créée par le raccordement, seule : la sonde ne gagnerait rien à partir', $lost(['date_creation' => '2026-11-12 08:00:00']), 1);
$check('cible fille : l\'entité mère reste à portée ; fiche déjà hors des plages : pas comptée', [$lost([], 'found', 'closed', 12, 6), $lost(['entities_id' => 9])], [0, 0]);

// Deux fiches à relever dans la cible (302 et 304), une seule créée ici par le raccordement : elle ne retient pas la sonde.
$reset(true);
$DB->update('glpi_printers', ['is_deleted' => 0, 'date_creation' => '2026-11-12 08:00:00'], ['id' => 303]);
$DB->update('glpi_plugin_printgestion_raccordementips', ['result' => 'found'], ['items_id' => 303]);
$DB->tables['glpi_printers'][] = ['id' => 304, 'serial' => 'SERIE-C3', 'name' => 'IMP-304'] + $DB->row('glpi_printers', 302);
foreach ([302, 304] as $id) {
    $DB->tables['glpi_plugin_printgestion_raccordementips'][] = ['id' => $id, 'plugin_printgestion_raccordements_id' => 1, 'itemtype' => 'Printer', 'items_id' => $id, 'result' => 'wrong_entity'];
}
$check('deux gagnées pour une perdue, créée par le raccordement : la sonde peut partir', [$R::getMoveBalance(12, 9), $R::countLostByMove(12, 9)], [['lost' => 1, 'before' => 0, 'gained' => 2], 0]);

// ── L'inventaire cherche une fiche : l'active avant celle de la corbeille ─────
require_once $inc . '/../hook.php';
$sql = static fn(array $p): array => plugin_printgestion_ruleImportAsset_getSqlRestriction($p);
$check('imprimantes : ordre posé, aucune restriction ajoutée', $sql(['itemtype' => 'Printer', 'sql_criteria' => ['SELECT' => ['glpi_printers.id'], 'FROM' => 'glpi_printers', 'WHERE' => []]]),
    ['ORDER' => ['glpi_printers.is_deleted ASC', 'glpi_printers.id ASC']]);
$check('autres équipements, ou ordre déjà posé par un autre plugin : rien', [$sql(['itemtype' => 'Computer']), $sql(['itemtype' => 'Printer', 'sql_criteria' => ['ORDER' => ['x']]]), $sql([])], [[], [], []]);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
