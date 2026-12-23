<?php
/**
 * « Ne plus alerter jusqu'au remplacement », sur la base simulée (fakeglpi.php) avec les vraies classes des alertes, de
 * leur vue et des verrous :
 *
 *   - fin sûre : hausse mesurée pour un toner en pourcentage ; plus vide ni presque vide depuis deux jours, par une
 *     lecture récente, sinon ; pose détectée ou confirmée, réglage install_resets éteint compris ;
 *   - une veille datée oubliée sur un toner sans pourcentage tombe aussi au changement de cartouche ;
 *   - date limite : l'alerte revient, et l'écran dit pourquoi ;
 *   - commande et mise en demande refusées pendant l'attente, jamais pour une veille datée ;
 *   - action groupée : refusée si un envoi ou une demande est en cours, rendue à GLPI en une fois.
 *
 * Usage : php test_remplacement.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('FAKE_REAL_SNMP', true);
define('FAKE_REAL_ALERTS', true);
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
eval('namespace Glpi\DBAL; class QueryExpression extends \QueryExpression {}');
function formatUserName($id, $login, $realname, $firstname) { return trim("$firstname $realname"); }
class CommonGLPI {}
class Printer extends CommonDBTM { static function canView() { return true; } static function getFormURLWithID($id) { return "printer?id=$id"; } }
class CartridgeItem { static function canView() { return false; } }
class Ticket { static function getNotSolvedStatusArray() { return [1, 2]; } }
/** Références et libellés des toners : hors du sujet testé. */
class PluginPrintgestionSnmpmapping {
    static function resolveCartridge(int $pid, string $prop): array { return ['cartridgeitems_id' => 900, 'message' => '']; }
    static function preloadResolutions(array $pairs): void {}
    static function detectColor(string $prop): string { return preg_match('/(black|cyan|magenta|yellow)$/', $prop, $m) ? $m[1] : 'other'; }
    static function getCartridgeLabelForProperty(int $pid, string $prop): string { return $prop; }
}
class PluginPrintgestionManualreading {
    const SOURCE_MANUAL = 'manual';
    static function labelFor(string $property): string { return $property; }
    static function supersedeByInventory(): void {}
}
class PluginPrintgestionTonerreading { static function latestCounters(?array $ids = null): array { return []; } }
class PluginPrintgestionCompatimport { static function capacitiesFor(array $models): array { return []; } }
class PluginPrintgestionCollect { const MANUAL_SILENT_DAYS = 45; }
class PluginPrintgestionAutoticket { static function getSettings(): array { return ['blocks_orders' => true]; } }
class PluginPrintgestionUserpref { static function isShown(string $what): bool { return true; } }
class PluginPrintgestionTonerchart { static function canView($printer = null): bool { return false; } }
class PluginPrintgestionTonercell { static function collect(array $rows, array $live): array { return []; } }
class PluginPrintgestionPrinternote { const ACTION = 'pg_note'; static function canRead(): bool { return false; } static function canWrite(): bool { return false; } static function getTabURL(int $id): string { return ''; } static function getMenuItem(string $itemtype): ?array { return null; } }
foreach (['alert', 'alertview', 'guard', 'snmprule', 'snmpadapter', 'cartridgehistory', 'printerstatus', 'toneroverride', 'contextmenu', 'ui', 'menu'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}
fake_load_plugin($inc);

/** GLPI recharge la page au premier itemDone() passé 5 secondes : le nombre d'appels compte. */
class CountingAction extends MassiveAction {
    public array $calls = [];
    public function itemDone($itemtype, $id, $result) { $this->calls[] = [$result, count((array) $id)]; parent::itemDone($itemtype, $id, $result); }
}

$FAILURES = 0;
$check    = fake_check();
$A        = 'PluginPrintgestionAlert';
$V        = 'PluginPrintgestionAlertview';
$G        = 'PluginPrintgestionGuard';
$SNOOZES  = $A::SNOOZES;
$ago      = static fn(int $days, int $hours = 0): string => date('Y-m-d H:i:s', time() - $days * 86400 - $hours * 3600);

/** Imprimantes 1 (cliente), 2 (envoi en cours possible), 9 (entité hors périmètre) ; toners : noir à 13 %, cyan sans % presque vide. */
$reset = static function () use ($ago): void {
    fake_reset();
    global $DB;
    $printer = static fn(int $id, int $entity = 1): array => [
        'id' => $id, 'name' => "IMP-$id", 'entities_id' => $entity, 'is_recursive' => 0, 'is_deleted' => 0, 'is_template' => 0, 'printermodels_id' => 0,
        'manufacturers_id' => 0, 'last_inventory_update' => $ago(0, 1), 'serial' => "S$id", 'locations_id' => 0, 'contact' => '', 'contact_num' => '',
    ];
    $level = static fn(int $id, string $property, string $value): array => ['id' => $id * 10 + strlen($property), 'printers_id' => $id, 'property' => $property, 'value' => $value, 'date_mod' => $ago(0, 1)];
    $DB->tables = [
        'glpi_printers'                => [$printer(1), $printer(2), $printer(9, 99)],
        'glpi_entities'                => [['id' => 1, 'completename' => 'CABINETDEMO'], ['id' => 99, 'completename' => 'MAIRIEEXEMPLE']],
        'glpi_users'                   => [['id' => 7, 'name' => 'adupont', 'realname' => 'Dupont', 'firstname' => 'Alice']],
        'glpi_printers_cartridgeinfos' => [$level(1, 'tonerblack', '13'), $level(1, 'tonercyan', 'WARNING'), $level(2, 'tonerblack', '4'), $level(9, 'tonerblack', '3')],
        'glpi_items_tickets'           => [],
        'glpi_plugin_printgestion_toner_readings'    => [],
        'glpi_plugin_printgestion_snmp_mapping'      => [],
        'glpi_plugin_printgestion_cartridge_history' => [],
        'glpi_plugin_printgestion_toner_overrides'   => [],
        'glpi_plugin_printgestion_alertview'         => [],
        'glpi_plugin_printgestion_alert_snoozes'     => [],
    ] + $DB->tables;
    PluginPrintgestionSnmpadapter::resetCache();
    PluginPrintgestionAlertview::rebuild([1, 2, 9]);
};
$set = static function (int $printers_id, string $property, string $value): void {
    $GLOBALS['DB']->update('glpi_printers_cartridgeinfos', ['value' => $value], ['printers_id' => $printers_id, 'property' => $property]);
    PluginPrintgestionSnmpadapter::resetCache();
};
$row = static fn(int $printers_id, string $property): ?array => $GLOBALS['DB']->request(['FROM' => $V::getTable(), 'WHERE' => ['printers_id' => $printers_id, 'toner_property' => $property]])->current();
$run = static function (string $action, array $ids, array $input = []) use ($V): CountingAction {
    $ma = new CountingAction($action, $input);
    $V::processMassiveActionsForOneItemtype($ma, new $V(), $ids);
    return $ma;
};
/** Nouvel affichage de la page : la mise en veille des lignes est relue. */
$status = static function (array $line) use ($V): string {
    (new ReflectionProperty($V, 'snoozed_rows'))->setValue(null, null);
    $html = $V::getSpecificValueToDisplay('status', ['status' => $line['status']], ['raw_data' => ['id' => $line['id']]]);
    preg_match("/title='([^']*)'/", $html, $m);
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES)) . (isset($m[1]) ? ' [' . html_entity_decode($m[1], ENT_QUOTES) . ']' : '');
};
$snoozes = static fn(): array => $GLOBALS['DB']->tables[$SNOOZES];
$today   = date('d/m/Y');
$limit   = date('d/m/Y', strtotime('+90 days'));

echo "── Mettre en attente, plusieurs lignes ──\n";
$reset();
fake_expedition(['printers_id' => 2, 'statut' => 'shipped', 'active_lock' => 1]);
$ids = [$row(1, 'tonerblack')['id'], $row(1, 'tonercyan')['id'], $row(2, 'tonerblack')['id'], $row(9, 'tonerblack')['id'], 777];
$ma  = $run('pg_snooze_replaced', $ids);
$check('deux toners en attente ; envoi en cours refusé ; autre client et ligne disparue écartés',
    array_map(static fn(int $id): string => $ma->done[$id], $ids), ['ok', 'ok', 'ko', 'noright', 'ko']);
$check('rendu à GLPI en une fois par résultat, les lignes faites d\'abord', $ma->calls, [['ok', 2], ['noright', 1], ['ko', 2]]);
$check('le refus dit pourquoi', [count($ma->messages), str_contains($ma->messages[0], 'Envoi #1 en cours')], [1, true]);
$check('niveau de départ relu dans l\'inventaire (aucun sans pourcentage), 90 jours au plus',
    array_map(static fn(array $s) => [$s['toner_property'], $s['until_replaced'], $s['level_ref'], substr($s['snooze_until'], 0, 10), $s['entities_id']], $snoozes()),
    [['tonerblack', 1, 13, date('Y-m-d', strtotime('+90 days')), 1], ['tonercyan', 1, null, date('Y-m-d', strtotime('+90 days')), 1]]);
$black = $row(1, 'tonerblack');
$check('lignes recalculées aussitôt : plus en alerte, « en attente »', [$black['status'], $black['is_snoozed'], $black['lock_reason']], ['ok', 1, 'snoozed']);
$check('pastille et bulle', $status($black), "En attente de remplacement [Depuis le $today par Alice Dupont, au plus tard le $limit]");
$context = PluginPrintgestionContextmenu::getContext($V, [$black['id'], $row(2, 'tonerblack')['id']]);
$check('clic droit : ni commande, ni demande, ni seconde attente ; « Réactiver » proposé',
    array_intersect_key($context[$black['id']], array_flip(['can_order', 'can_to_demande', 'can_snooze_replaced', 'can_unsnooze'])),
    ['can_order' => false, 'can_to_demande' => false, 'can_snooze_replaced' => false, 'can_unsnooze' => true]);
$check('clic droit, envoi en cours : l\'attente n\'est pas proposée', $context[$row(2, 'tonerblack')['id']]['can_snooze_replaced'], false);
$items = array_column(PluginPrintgestionContextmenu::getItems($V), 'group', 'key');
$check('première entrée du sous-menu Alerte', array_search('alert', $items, true), 'snooze-replaced');

echo "── Commande et demande bloquées ──\n";
$slot   = ['printers_id' => 1, 'property' => 'tonerblack', 'level' => 0];
$reason = "Déjà traitée le $today par Alice Dupont : pas de nouvelle commande avant le remplacement. Pour commander : Réactiver les alertes.";
$lock   = $G::evaluateLive([$slot])['1|tonerblack'];
$check('verrou non contournable, avec le motif', [$lock['reason'], $lock['blocking'], $lock['message']], ['snoozed', true, $reason]);
$order  = PluginPrintgestionExpedition::createPurchaseOrder([$slot]);
$check('« Commander » : refusé, rien d\'enregistré', [$order['ok'], str_contains($order['error'], $reason), count($DB->tables['glpi_plugin_printgestion_expeditions'])], [false, true, 1]);
$check('« Mettre en demande » : refusé', PluginPrintgestionDemande::addLines([$slot]), ['added' => [], 'refused' => ['1|tonerblack' => $reason], 'created' => []]);
$run('pg_snooze', [$row(1, 'tonerblack')['id']], ['days' => 10]);
$check('passée à « pendant… » : datée, ne bloque plus', [count($snoozes()), end($DB->tables[$SNOOZES])['until_replaced'], $G::evaluateLive([$slot])['1|tonerblack']], [2, 0, null]);
$check('pastille et bulle d\'une veille datée', $status($row(1, 'tonerblack')), 'Verrouillé [Jusqu\'au ' . date('d/m/Y', strtotime('+10 days')) . ' par Alice Dupont]');
$run('pg_unsnooze', [$row(1, 'tonerblack')['id'], $row(1, 'tonercyan')['id']]);
$check('réactivées ensemble', [$snoozes(), $row(1, 'tonerblack')['status'], $row(1, 'tonercyan')['lock_reason']], [[], 'critical', null]);
$reset();
Session::$denied = ['plugin_printgestion_dashboard'];
$check('sans le droit : rien', [array_values($run('pg_snooze_replaced', [$row(1, 'tonerblack')['id']])->done), $snoozes()], [['noright'], []]);
Session::$denied = [];
$DB->tables['glpi_plugin_printgestion_demandelines'][] = ['id' => 1, 'printers_id' => 1, 'toner_property' => 'tonerblack', 'statut' => 'validated', 'plugin_printgestion_demandes_id' => 5];
$check('demande en cours sur ce toner : attente refusée, la demande n\'est jamais gênée',
    [array_values($run('pg_snooze_replaced', [$row(1, 'tonerblack')['id']])->done), $snoozes(), $G::evaluateLive([$slot], ['exclude_demandes_id' => 5])['1|tonerblack']], [['ko'], [], null]);

$reset();
$DB->update('glpi_printers', ['serial' => 'S1'], ['id' => 2]);
$run('pg_snooze_replaced', [$row(1, 'tonerblack')['id']]);
$twin = $G::evaluateLive([['printers_id' => 2, 'property' => 'tonerblack'] + $slot])['2|tonerblack'];
$check('deux fiches pour la même machine : l\'autre est bloquée aussi, et dit laquelle', [$twin['reason'] ?? null, str_contains((string) ($twin['message'] ?? ''), 'n° 1')], ['snoozed', true]);

echo "── Fin : toner en pourcentage ──\n";
$snooze = static fn(array $fields = []): array => $fields + ['date_creation' => '2026-12-01 10:00:00', 'level_ref' => 13, 'until_replaced' => true, 'cleared_since' => null];
$read   = static fn(string $day, int $level): array => ['reading_date' => $day . ' 00:00:00', 'level_percent' => $level];
$check('hausse de 87 points : remplacée', $A::isReplaced($snooze(), 100, [], false, 20), true);
$check('tombé à 0 % : toujours en attente', $A::isReplaced($snooze(), 0, [$read('2026-12-05', 0)], true, 20), false);
$check('redevenu « Bon » sans hausse (jours restants variables) : toujours en attente', $A::isReplaced($snooze(), 14, [], false, 20), false);
$check('cartouche entamée : 12 points de mieux et plus en alerte, remplacée ; encore en alerte, non',
    [$A::isReplaced($snooze(), 25, [], false, 20), $A::isReplaced($snooze(), 25, [], true, 20)], [true, false]);
$check('la hausse se compte du plus bas vu depuis (2 %), pas des relevés d\'avant (0 %)',
    [$A::isReplaced($snooze(), 24, [$read('2026-11-20', 0), $read('2026-12-10', 2)], true, 20), $A::isReplaced($snooze(), 24, [$read('2026-11-20', 0)], true, 20)], [true, false]);
$check('sans pourcentage à la mise en veille, chiffré depuis : 50 % et plus',
    [$A::isReplaced($snooze(['level_ref' => null]), 95, [], false, 20), $A::isReplaced($snooze(['level_ref' => null]), 30, [], false, 20)], [true, false]);
$check('veille datée d\'un toner en pourcentage : inchangée (avec niveau noté, ou d\'avant la mise à jour)',
    [$A::isReplaced($snooze(['until_replaced' => false]), 100, [], false, 20), $A::isReplaced($snooze(['until_replaced' => false, 'level_ref' => null]), 100, [$read('2026-11-20', 9)], false, 20)], [false, false]);
$reset();
$run('pg_snooze_replaced', [$row(1, 'tonerblack')['id']]);
$set(1, 'tonerblack', '0');
$V::rebuild([1]);
$check('vide mais pas remplacée : l\'alerte se tait toujours', [count($snoozes()), $row(1, 'tonerblack')['status']], [1, 'ok']);
$set(1, 'tonerblack', '98');
$V::rebuild([1]);
$check('nouvelle cartouche : veille levée dans le même calcul, plus de verrou', [$snoozes(), $row(1, 'tonerblack')['is_snoozed'], $row(1, 'tonerblack')['lock_reason']], [[], 0, null]);

echo "── Fin : toner sans pourcentage ──\n";
$age = static function (array $fields) use ($SNOOZES): void { $GLOBALS['DB']->update($SNOOZES, $fields, ['toner_property' => 'tonercyan']); };
foreach (['pg_snooze_replaced' => 'jusqu\'au remplacement', 'pg_snooze' => 'datée (veille oubliée d\'avant)'] as $action => $name) {
    $reset();
    $run($action, [$row(1, 'tonercyan')['id']], ['days' => 300]);
    $age(['date_creation' => $ago(10)]);
    $set(1, 'tonercyan', 'OK');
    $V::rebuild([1]);
    $since = $snoozes()[0]['cleared_since'];
    $check("$name : dit OK, le décompte commence, rien n'est levé", [$row(1, 'tonercyan'), $since !== null], [null, true]);
    $set(1, 'tonercyan', 'WARNING');
    $V::rebuild([1]);
    $check("$name : de nouveau presque vide (cartouche secouée), décompte remis à zéro", [$snoozes()[0]['cleared_since'], $row(1, 'tonercyan')['status']], [null, 'ok']);
    $set(1, 'tonercyan', 'OK');
    $age(['cleared_since' => $ago(3)]);
    $GLOBALS['DB']->update('glpi_printers', ['last_inventory_update' => $ago(4)], ['id' => 1]);
    $V::rebuild([1]);
    $check("$name : imprimante muette, rien de prouvé", count($snoozes()), 1);
    $GLOBALS['DB']->update('glpi_printers', ['last_inventory_update' => $ago(0, 1)], ['id' => 1]);
    $V::rebuild([1]);
    $check("$name : dite OK depuis trois jours, remplacée", $snoozes(), []);
    $set(1, 'tonercyan', 'WARNING');
    $V::rebuild([1]);
    $check("$name : la cartouche suivante alerte", [$row(1, 'tonercyan')['status'], $row(1, 'tonercyan')['is_snoozed']], ['watch', 0]);
}
$check('lecture d\'avant la mise en veille : ne prouve rien', $A::judgeState($snooze(['cleared_since' => null]), '2026-12-01 09:00:00', null, null, '2026-12-01 11:00:00'), [false, null]);
$reset();
$run('pg_snooze_replaced', [$row(1, 'tonercyan')['id']]);
$age(['date_creation' => $ago(10), 'cleared_since' => $ago(3)]);
$DB->delete('glpi_printers_cartridgeinfos', ['property' => 'tonercyan']);
PluginPrintgestionSnmpadapter::resetCache();
$V::rebuild([1]);
$check('toner absent de l\'inventaire (seule l\'imprimante en parlait), plus signalé depuis trois jours : remplacé', $snoozes(), []);

echo "── Pose, date limite ──\n";
$reset();
PluginPrintgestionConfig::$values['install_resets'] = 0;
$run('pg_snooze_replaced', [$row(1, 'tonerblack')['id']]);
$run('pg_snooze', [$row(1, 'tonercyan')['id']]);
$A::onInstall(1, 'tonerblack');
$A::onInstall(1, 'tonercyan');
$check('« Une pose remet le toner à zéro » éteint : la pose lève l\'attente, pas la veille datée', array_column($snoozes(), 'toner_property'), ['tonercyan']);
$reset();
PluginPrintgestionConfig::$values['snooze_replaced_max_days'] = 30;
$run('pg_snooze_replaced', [$row(1, 'tonerblack')['id']]);
$check('délai réglé à 30 jours', substr($snoozes()[0]['snooze_until'], 0, 10), date('Y-m-d', strtotime('+30 days')));
$DB->update($SNOOZES, ['date_creation' => $ago(31), 'snooze_until' => $ago(1)], ['printers_id' => 1]);
$V::rebuild([1]);
$line = $row(1, 'tonerblack');
$check('date limite passée : l\'alerte revient, commandable, et dit pourquoi', [$line['status'], $line['lock_reason'], $status($line)],
    ['critical', null, 'Critique [Remplacement jamais constaté depuis le ' . date('d/m/Y', strtotime($ago(31))) . ' (demandé par Alice Dupont). Vérifiez chez le client, puis commandez ou relancez « Ne plus alerter jusqu\'au remplacement ».]']);
$set(1, 'tonerblack', '100');
$V::rebuild([1]);
$check('remplacée après coup : plus rien à dire', $snoozes(), []);

echo $FAILURES === 0 ? "\nTout passe.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
