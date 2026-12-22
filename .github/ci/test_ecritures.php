<?php
/**
 * Écritures délicates jouées sur la base simulée (fakeglpi.php) — les règles pures ont leurs propres tests :
 *   - « Ramener ici » / « Restaurer » (Raccordement::adoptPrinter()) : un refus ne touche à rien, même demandé par un
 *     formulaire fabriqué ; jamais une imprimante que ce raccordement n'a pas trouvée ; contrat d'une entité mère non
 *     récursive = hors de vue ; entité relue après le transfert ;
 *   - purges par paquets (Purge) : seulement les lignes trop anciennes, jamais une ligne passée hors critère entre la
 *     lecture et l'écriture, chaque écriture bornée aux identifiants lus.
 *
 * Usage : php test_ecritures.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('MINUTE_TIMESTAMP', 60);
define('DELETE', 4);

function getAncestorsOf($table, $id) { return array_combine($a = PluginPrintgestionEntityscope::getAncestors((int) $id), $a); }

class CommonGLPI {}
class Entity extends CommonDBTM { static function getTable($classname = null) { return 'glpi_entities'; } }
class Cartridge extends CommonDBTM {}
class Agent extends CommonDBTM {}
class Printer extends CommonDBTM {
    public function restore(array $input): bool { global $DB; return $DB->update('glpi_printers', ['is_deleted' => 0], ['id' => $input['id']]); }
}
class Transfer extends CommonDBTM {
    public static $rightname = 'transfer';
    /** Transfert annulé en silence par le cœur. */
    public static bool $panne = false;
    public static int $calls  = 0;
    public function moveItems(array $items, int $to, array $options): void {
        global $DB;
        self::$calls++;
        if (!self::$panne) {
            $DB->update('glpi_printers', ['entities_id' => $to], ['id' => $items['Printer']]);
        }
    }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['printerexclusion', 'entityscope', 'raccordement', 'purge'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$FAILURES = 0;
$check    = fake_check();
$R        = 'PluginPrintgestionRaccordement';
$P        = 'PluginPrintgestionPurge';

// ── « Ramener ici » ───────────────────────────────────────────────────────────
// Raccordement 1 dans CABINETDEMO (5) ; MAIRIEEXEMPLE (9) est sa sœur, 6 sa fille, 0 sa mère. Raccordement configuré le 10/11.
$reset = static function (): void {
    global $DB;

    fake_reset();
    Transfer::$panne = false;
    Transfer::$calls = 0;
    Session::$denied = [];
    PluginPrintgestionEntityscope::resetInventoryCache();
    $printer = static fn(int $id, int $entity, string $created, int $deleted = 0): array => ['id' => $id, 'name' => 'IMP-' . $id, 'serial' => 'SERIE-' . $id, 'entities_id' => $entity,
        'is_deleted' => $deleted, 'is_template' => 0, 'date_creation' => $created, 'locations_id' => 0];
    $DB->tables = array_merge($DB->tables, [
        'glpi_entities'   => [['id' => 0, 'entities_id' => null], ['id' => 5, 'entities_id' => 0], ['id' => 6, 'entities_id' => 5], ['id' => 9, 'entities_id' => 0]],
        'glpi_printers'   => [
            $printer(201, 9, '2026-11-12 08:00:00'), // entité sœur
            $printer(202, 6, '2026-11-12 08:00:00'), // entité fille, arrivée avec le raccordement
            $printer(203, 6, '2026-01-02 08:00:00'), // entité fille, fiche d'avant
            $printer(204, 6, '2026-11-12 08:00:00'), // jamais trouvée par ce raccordement
            $printer(205, 5, '2026-01-02 08:00:00', 1), // à la corbeille de l'entité
        ],
        'glpi_contracts'  => [],
        'glpi_contracts_items' => [],
        'glpi_cartridges' => [],
        'glpi_locations'  => [],
        'glpi_plugin_printgestion_raccordements'   => [['id' => 1, 'entities_id' => 5, 'agents_id' => 12, 'status' => 'triggered', 'date_configured' => '2026-11-10 08:00:00']],
        'glpi_plugin_printgestion_raccordementips' => array_map(static fn(int $id): array => ['id' => $id, 'plugin_printgestion_raccordements_id' => 1, 'itemtype' => 'Printer', 'items_id' => $id, 'result' => 'wrong_entity'], [201, 202, 203, 205]),
    ]);
};
$adopt = static function (int $id): bool {
    $racc = new PluginPrintgestionRaccordement();
    $racc->getFromDB(1);
    return (new ReflectionMethod('PluginPrintgestionRaccordement', 'adoptPrinter'))->invoke($racc, $id)['ok'];
};
/** Entité, corbeille, transferts lancés. */
$state = static function (int $id): array {
    global $DB;
    $row = $DB->row('glpi_printers', $id);
    return [$row['entities_id'], $row['is_deleted'], Transfer::$calls];
};

$reset();
$check('entité sœur, demandée par un formulaire fabriqué : refusée, aucun transfert', [$adopt(201), $state(201)], [false, [9, 0, 0]]);
$check('fiche d\'avant le raccordement, dans une entité fille : refusée, aucun transfert', [$adopt(203), $state(203)], [false, [6, 0, 0]]);
$check('imprimante jamais trouvée par ce raccordement : refusée, aucun transfert', [$adopt(204), $state(204)], [false, [6, 0, 0]]);
Session::$denied = ['transfer'];
$check('sans le droit « Transfert » : refusée', [$adopt(202), $state(202)], [false, [6, 0, 0]]);
Session::$denied = [];
Transfer::$panne = true;
$check('transfert annulé en silence par GLPI : dit en échec, la fiche n\'a pas bougé', [$adopt(202), $state(202)], [false, [6, 0, 1]]);
Transfer::$panne = false;
$check('arrivée avec le raccordement, dans une entité fille : ramenée', [$adopt(202), $state(202)], [true, [5, 0, 2]]);
$check('à la corbeille de l\'entité : restaurée sur place, sans transfert', [$adopt(205), $state(205)], [true, [5, 0, 2]]);
foreach ([[6, 0, false, 'de son entité'], [0, 0, false, 'd\'une entité mère, non récursif'], [0, 1, true, 'd\'une entité mère, récursif'], [5, 0, true, 'de l\'entité du raccordement']] as [$entity, $recursive, $ok, $label]) {
    $reset();
    $DB->tables['glpi_contracts']       = [['id' => 1, 'entities_id' => $entity, 'is_recursive' => $recursive]];
    $DB->tables['glpi_contracts_items'] = [['id' => 1, 'contracts_id' => 1, 'itemtype' => 'Printer', 'items_id' => 202]];
    $check("contrat $label : " . ($ok ? 'ramenée' : 'refusée, aucun transfert'), [$adopt(202), $state(202)], [$ok, $ok ? [5, 0, 1] : [6, 0, 0]]);
}

// ── Purges ────────────────────────────────────────────────────────────────────
$logs = 'glpi_plugin_printgestion_raccordementlogs';
fake_reset();
$DB->tables[$logs] = array_map(static fn(int $id, int $days): array => ['id' => $id, 'date' => date('Y-m-d H:i:s', time() - $days * DAY_TIMESTAMP)],
    [1, 2, 3, 4], [$P::RACCORDEMENT_LOG_DAYS + 30, $P::RACCORDEMENT_LOG_DAYS + 1, $P::RACCORDEMENT_LOG_DAYS - 1, 0]);
$check('journal des raccordements : seules les lignes trop anciennes partent', [$P::purgeRaccordementLogs(), array_column($DB->tables[$logs], 'id')], [2, [3, 4]]);
$DB->tables[$logs] = array_map(static fn(int $id): array => ['id' => $id, 'date' => $id === 5 ? '2026-11-01 00:00:00' : '2020-01-01 00:00:00'], range(1, 5));
$check('plus de lignes qu\'un paquet : toutes les anciennes partent, la récente reste', [$P::deleteInBatches($logs, ['date' => ['<', '2025-01-01 00:00:00']], 'test', 2), array_column($DB->tables[$logs], 'id')], [4, [5]]);

/** Base qui note les écritures, et change une ligne juste après sa lecture (autre requête, au même moment). */
$real = $DB;
$DB   = new class {
    public array $reads  = [];
    public array $writes = [];
    public function tableExists($t) { return true; }
    public function request($c) { $this->reads[] = $c; return count($this->reads) === 1 ? [['id' => 1], ['id' => 2]] : []; }
    public function delete($t, $w) { $this->writes[] = $w; return true; }
    public function getAffectedRows() { return 1; }
    /** GLPI 11 : même chose, sous son ancien nom. */
    public function affectedRows() { return 1; }
};
$old = ['date' => ['<', '2025-01-01 00:00:00']];
$P::deleteInBatches('t', $old, 'test', 2);
$check('chaque écriture : les identifiants lus ET le critère (une ligne changée entre-temps est gardée)', $DB->writes, [[['id' => [1, 2]], $old]]);
$DB = $real;

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
