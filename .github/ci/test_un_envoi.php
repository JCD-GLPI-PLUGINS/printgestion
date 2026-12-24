<?php
/**
 * 1.0.6 — un seul envoi par imprimante, sur la base simulée (fakeglpi.php), avec les vraies classes Alert et Alertview :
 *
 *   - toner sous « Bientôt à commander sous (%) » sans jours restants fiables : « À surveiller » à l'écran, jamais dans le
 *     mail ni dans une demande automatique ; un seuil propre à l'imprimante passe avant ; ni tambour, ni veille ;
 *   - autres toners proposés : critères, jamais deux fois la même cartouche, jamais un autre client ;
 *   - commande : liste repassée côté serveur, un toner verrouillé entre-temps est retiré et le reste part, GLPI ne reçoit
 *     que les lignes cochées au départ ;
 *   - fenêtre « Commander… » et « Commande du jour » : cases décochées, toners d'une imprimante côte à côte, aperçu branché
 *     même quand le script du plugin n'est chargé qu'en pied de page.
 *
 * Usage : php test_un_envoi.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('INFO', 0);
define('ERROR', 1);
define('WARNING', 2);
define('FAKE_REAL_SNMP', true);
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
eval('namespace Glpi\DBAL; class QueryExpression extends \QueryExpression {}');

class CommonGLPI {}
class Printer extends CommonDBTM {}
class PluginPrintgestionNotify { static function repairTemplates(string $event = ''): void {} static function isActive(string $itemtype, string $event): bool { return false; } }
class PluginPrintgestionCartridgehistory { static function getTable() { return 'glpi_plugin_printgestion_cartridge_history'; } static function isStateCleared(...$args): bool { return false; } }
fake_load_plugin($inc);
foreach (['snmpmapping', 'snmprule', 'snmpadapter', 'tonerreading', 'tonerchart', 'toneroverride', 'compatimport', 'manualreading', 'ui', 'tonercell'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

/** Cartouche de chaque emplacement ; 0 : aucune connue. */
class TestRefs extends PluginPrintgestionSnmpmapping {
    public static array $refs = [];
    static function resolveCartridge(int $printers_id, string $property): array {
        $id = self::$refs[$printers_id . '|' . $property] ?? 0;
        return ['cartridgeitems_id' => $id, 'error' => $id > 0 ? null : self::REF_NOT_FOUND, 'message' => $id > 0 ? '' : 'Aucune cartouche liée'];
    }
    static function preloadResolutions(array $pairs): void {}
    static function getCartridgeLabelForProperty(int $printers_id, string $property): string { return 'Réf ' . (self::$refs[$printers_id . '|' . $property] ?? '?'); }
}
class TestDelivery extends PluginPrintgestionDeliverylocation { static function subLocations(int $id): array { return []; } }
class TestQuickLink {
    static function getMissingReferences(array $items): array { return []; }
    static function renderQuickLink(array $groups): string { return ''; }
}
class TestBulk { static function insertBulk(string $table, array $rows): void { global $DB; foreach ($rows as $row) { $DB->insert($table, $row); } } }
/** La commande partie : ce que createPurchaseOrder() a reçu. */
class TestOrder extends PluginPrintgestionExpedition {
    public static array $items = [];
    static function createPurchaseOrder(array $items, bool $send_planif = false, bool $send_courtesy = false): array {
        self::$items = array_map(static fn(array $i): string => $i['printers_id'] . '|' . $i['property'] . ' ' . json_encode($i['level']), $items);
        return ['ok' => true, 'created' => count($items), 'order_id' => 0, 'warnings' => []];
    }
}
// Les vraies classes, sous un autre nom (fakeglpi.php porte leurs doublures) et reliées entre elles.
foreach (['alert' => 'RealAlert', 'alertview' => 'RealAlertview', 'demande' => 'RealDemande'] as $file => $class) {
    eval('?>' . preg_replace(
        ['/\bPluginPrintgestionAlertview\b/', '/\bPluginPrintgestionAlert\b/', '/^class PluginPrintgestionDemande\b/m', '/\bPluginPrintgestionSnmpmapping\b/', '/\bPluginPrintgestionDeliverylocation\b/',
            '/\bPluginPrintgestionCartridgesnmp\b/', '/\bPluginPrintgestionSchema::insertBulk\b/', '/\bPluginPrintgestionExpedition::createPurchaseOrder\b/', '/self::renderOrderPreview\(\$items, \[\]\)/', '/self::rebuild\(/',
            '/self::getRecentlyCancelledSlots\(\$candidates\)/', '/\bMassiveAction::ACTION_/'],
        ['RealAlertview', 'RealAlert', 'class RealDemande', 'TestRefs', 'TestDelivery', 'TestQuickLink', 'TestBulk::insertBulk', 'TestOrder::createPurchaseOrder', 'test_preview($items)', 'count(', '[]', 'TestAction::ACTION_'],
        (string) file_get_contents($inc . '/' . $file . '.class.php')
    ));
}
/** L'aperçu affiché : les lignes qu'il contrôle. */
function test_preview(array $items): array {
    return ['html' => '<apercu>' . implode(',', array_map(static fn(array $i): string => $i['printers_id'] . '|' . $i['property'], $items)) . '</apercu>', 'blocked' => [], 'total' => count($items)];
}
/** Fenêtre des actions : comme GLPI, une ligne ou une liste, et rien d'autre que les lignes cochées. */
class TestAction extends MassiveAction {
    const ACTION_OK = 1;
    const ACTION_KO = 2;
    const ACTION_NORIGHT = 3;
    public array $calls = [];
    public function itemDone($itemtype, $id, $result) { $this->calls[] = [$result, (array) $id, count(Session::$messages)]; }
}

$FAILURES = 0;
$check    = fake_check();
$A        = 'RealAlert';
$V        = 'RealAlertview';
$T        = RealAlertview::getTable();

/** Une ligne d'Alertes toner. */
$view = static function (int $id, int $printers_id, string $property, int $level, ?int $days, string $status, array $extra = []) use ($T): void {
    $GLOBALS['DB']->tables[$T][] = $extra + [
        'id' => $id, 'printers_id' => $printers_id, 'entities_id' => $printers_id === 900 ? 99 : 1, 'toner_property' => $property,
        'toner_color' => PluginPrintgestionSnmpmapping::detectColor($property), 'level_percent' => $level, 'days_remaining' => $days, 'status' => $status,
        'cartridge_label' => null, 'has_expedition' => 0, 'is_snoozed' => 0, 'level_suspect' => 0, 'lock_reason' => null, 'ref_error' => null,
    ];
    TestRefs::$refs[$printers_id . '|' . $property] ??= $id;
};
$reset = static function () use ($T): void {
    fake_reset();
    $tables        = $GLOBALS['DB']->tables;
    $GLOBALS['DB'] = new class extends FakeDB { public function doQuery($sql) { return false; } };
    $printer       = static fn(int $id, string $name, int $entity = 1): array => ['id' => $id, 'name' => $name, 'entities_id' => $entity, 'is_recursive' => 0,
        'locations_id' => 11, 'printermodels_id' => 0, 'manufacturers_id' => 0, 'contact' => '', 'contact_num' => '', 'is_deleted' => 0, 'is_template' => 0, 'last_inventory_update' => date('Y-m-d H:i:s')];
    $GLOBALS['DB']->tables = array_merge($tables, [
        $T              => [],
        'glpi_entities' => [['id' => 1, 'completename' => 'CABINETDEMO']],
        'glpi_printers' => [$printer(100, 'IMP-ACCUEIL'), $printer(200, 'IMP-ETAGE'), $printer(300, 'IMP-ATELIER'), $printer(900, 'IMP-AUTRE', 99)],
        'glpi_printers_cartridgeinfos'                  => [],
        'glpi_plugin_printgestion_printer_thresholds'   => [],
        'glpi_plugin_printgestion_alert_snoozes'        => [],
        'glpi_plugin_printgestion_toner_overrides'      => [],
        'glpi_plugin_printgestion_snmp_mapping'         => [],
    ]);
    foreach (['raw', 'dates', 'loaded', 'manufacturers'] as $name) {
        (new ReflectionProperty('PluginPrintgestionSnmpadapter', $name))->setValue(null, []);
    }
    TestRefs::$refs   = [];
    TestOrder::$items = [];
};

echo "── « À surveiller » au pourcentage ──\n";
$fiable = ['level' => 17, 'days_remaining' => 90, 'rate_days' => 20, 'yield_source' => 'measured', 'level_suspect' => false, 'readings_age' => null];
$check('17 % sous 25 % : sans jours oui, jours estimés oui, jours fiables non, réglage à 0 non, 26 % non', [
    $A::isLowWithoutDays(['level' => 17, 'days_remaining' => null], 25), $A::isLowWithoutDays(['yield_source' => 'default'] + $fiable, 25),
    $A::isLowWithoutDays($fiable, 25), $A::isLowWithoutDays(['level' => 17, 'days_remaining' => null], 0), $A::isLowWithoutDays(['level' => 26, 'days_remaining' => null], 25),
], [true, true, false, false, false]);

/** Le vrai calcul sur des imprimantes sans relevé (sonde du jour) : « imprimante|toner » => [statut, watch_level]. */
$calculate = static function (array $levels) use ($A): array {
    foreach ($levels as $slot => $level) {
        [$printers_id, $property] = explode('|', $slot);
        $GLOBALS['DB']->tables['glpi_printers_cartridgeinfos'][] = ['printers_id' => (int) $printers_id, 'property' => $property, 'value' => (string) $level, 'date_mod' => date('Y-m-d H:i:s')];
    }
    return $A::listAll(null, false);
};
$statuses = static function (array $rows): array {
    $out = [];
    foreach ($rows as $row) {
        $out[$row['printers_id'] . '|' . $row['property']] = $row['status'] . ($row['watch_level'] ? ' (au %)' : '');
    }
    ksort($out);
    return $out;
};
$levels = ['100|tonerblack' => 13, '100|toneryellow' => 17, '100|tonercyan' => 60, '100|drumblack' => 20, '200|tonerblack' => 20, '300|tonerblack' => 22];
$reset();
PluginPrintgestionConfig::$values = ['install_resets' => 0, 'state_alerts' => 0];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_printer_thresholds'][] = ['printers_id' => 200, 'threshold_level' => 5, 'threshold_days' => null, 'threshold_days_critical' => null, 'pages_per_cartridge' => null];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_alert_snoozes'][]      = ['id' => 1, 'printers_id' => 300, 'toner_property' => 'tonerblack', 'snooze_until' => date('Y-m-d H:i:s', time() + 86400), 'date_creation' => date('Y-m-d H:i:s')];
$rows = $calculate($levels);
$check('jaune à 17 % : à surveiller ; tambour, seuil propre à 5 %, toner en veille : inchangés', $statuses($rows), [
    '100|drumblack' => 'ok', '100|tonerblack' => 'critical', '100|tonercyan' => 'ok', '100|toneryellow' => 'watch (au %)', '200|tonerblack' => 'ok', '300|tonerblack' => 'ok',
]);
$A::sendPendingAlerts($rows);
$check('mail « toner bas » : le noir seulement', array_column($GLOBALS['DB']->tables['glpi_plugin_printgestion_alerts'], 'toner_property'), ['tonerblack']);
TestRefs::$refs = ['100|tonerblack' => 1, '100|toneryellow' => 2];
RealDemande::proposeFromAlerts();
$check('demande automatique : le noir seulement', array_column($GLOBALS['DB']->tables['glpi_plugin_printgestion_demandelines'], 'toner_property'), ['tonerblack']);
$reset();
PluginPrintgestionConfig::$values = ['install_resets' => 0, 'state_alerts' => 0, 'companion_level' => 0];
$check('réglage à 0 : le jaune reste « Bon »', $statuses($calculate($levels))['100|toneryellow'], 'ok');

echo "── Autres toners proposés ──\n";
$scene = static function () use ($reset, $view): void {
    $reset();
    $view(1, 100, 'tonerblack', 13, null, 'critical', ['cartridge_label' => 'Toner noir']);
    $view(2, 100, 'toneryellow', 17, null, 'watch', ['cartridge_label' => 'Toner jaune']);
    $view(3, 100, 'tonercyan', 24, 45, 'ok');
    $view(4, 100, 'tonermagenta', 24, 61, 'ok');
    $view(5, 100, 'drumblack', 3, null, 'critical');
    $view(6, 200, 'tonerblack', 4, 2, 'critical');
    $view(7, 200, 'toneryellow', 26, null, 'ok');
    $view(8, 900, 'tonerblack', 5, 1, 'critical');
    $view(9, 900, 'toneryellow', 10, 1, 'critical');
};
$scene();
$check('noir coché : jaune à 17 %, cyan à 24 % et 45 jours ; ni 61 jours, ni tambour, ni autre imprimante', array_keys($V::getCompanions([1])), ['100|toneryellow', '100|tonercyan']);
$check('référence affichée aussi pour un toner encore « Bon »', array_column($V::getCompanions([1]), 'cartridge_label'), ['Toner jaune', 'Réf 3']);
$check('noir et jaune cochés : le cyan seul', array_keys($V::getCompanions([1, 2])), ['100|tonercyan']);
$check('26 % : rien ; imprimante d\'un autre client : rien, même en donnant sa ligne', [$V::getCompanions([6]), $V::getCompanions([8])], [[], []]);
foreach (['en veille' => ['is_snoozed' => 1], 'envoi en cours' => ['has_expedition' => 1], 'verrouillé' => ['lock_reason' => 'guard'], 'niveau figé suspect' => ['level_suspect' => 1]] as $why => $fields) {
    $scene();
    $GLOBALS['DB']->update($T, $fields, ['id' => 2]);
    $check("jaune $why : pas proposé", array_keys($V::getCompanions([1])), ['100|tonercyan']);
}
$scene();
$GLOBALS['DB']->update($T, ['lock_reason' => 'bypassed'], ['id' => 2]);
TestRefs::$refs['100|tonercyan'] = 0;
$check('verrou contourné : proposé ; cartouche inconnue : non', array_keys($V::getCompanions([1])), ['100|toneryellow']);
TestRefs::$refs['100|tonercyan'] = 2;
$check('même cartouche pour le jaune et le cyan : une seule proposition', array_keys($V::getCompanions([1])), ['100|toneryellow']);
TestRefs::$refs['100|toneryellow'] = TestRefs::$refs['100|tonercyan'] = 1;
$check('même cartouche que la ligne cochée : rien', $V::getCompanions([1]), []);
$scene();
PluginPrintgestionConfig::$values['companion_level'] = 0;
$check('réglage à 0 : aucune proposition', $V::getCompanions([1]), []);

echo "── Commande ──\n";
$order = static function (array $ids, array $input) use ($V): TestAction {
    $action = new TestAction('pg_order', $input);
    $V::processMassiveActionsForOneItemtype($action, new RealAlertview(), $ids);
    return $action;
};
$scene();
$done = $order([1], ['pg_also' => ['100|toneryellow']]);
$check('noir et jaune dans la même commande', TestOrder::$items, ['100|tonerblack 13', '100|toneryellow 17']);
$check('GLPI ne reçoit que la ligne cochée, après les messages', $done->calls, [[TestAction::ACTION_OK, [1], 1]]);
$check('commande partie : une information, jamais une « Erreur »', [Session::$levels, $done->messages], [[INFO], []]);
$scene();
PluginPrintgestionGuard::$manual['100|toneryellow'] = ['reason' => 'ticket', 'blocking' => true, 'message' => 'ticket ouvert à l\'instant'];
$done = $order([1], ['pg_also' => ['100|toneryellow', '100|tonercyan']]);
$check('jaune verrouillé entre-temps : retiré avec son motif, le noir et le cyan partent', [TestOrder::$items, html_entity_decode(Session::$messages[0], ENT_QUOTES)],
    [['100|tonerblack 13', '100|tonercyan 24'], 'glpi_printers#100 — Toner jaune retiré de la commande : ticket ouvert à l\'instant']);
$scene();
$done = $order([1], ['pg_also' => ['100|tonermagenta', '900|toneryellow', '200|toneryellow', ['x']]]);
$check('partie, mais un toner en moins : un avertissement', array_unique(Session::$levels), [WARNING]);
$check('clés jamais proposées (61 jours, autre client, autre imprimante) : écartées et dites', [TestOrder::$items, Session::$messages[0]],
    [['100|tonerblack 13'], '3 autres toners retirés de la commande : ils ne sont plus à commander (pris en charge, alerte coupée ou changés).']);
$scene();
$done = $order([1, 6], ['pg_also' => ['100|toneryellow'], 'pg_exclude' => ['200|tonerblack', '100|toneryellow']]);
$check('retirés à la confirmation (fichier Gesconso) : la ligne et l\'autre toner', [TestOrder::$items, $done->calls],
    [['100|tonerblack 13'], [[TestAction::ACTION_OK, [1], 2], [TestAction::ACTION_KO, [6], 2]]]);
$scene();
$order([3], []);
$check('« Commander » sur une ligne « Bon » cochée exprès : accepté, comme avant', TestOrder::$items, ['100|tonercyan 24']);
$scene();
Session::$can_update = false;
$order([1], ['pg_also' => ['100|toneryellow']]);
$check('sans le droit : rien', TestOrder::$items, []);

echo "── Écrans ──\n";
$html = static function (callable $show): string { ob_start(); $show(); return (string) ob_get_clean(); };
$scene();
$window = $html(static fn() => $V::renderOrderForm([1]));
preg_match_all("/<input type='checkbox'[^>]*name='pg_also\[\]' value='([^']+)'[^>]*>/", $window, $m);
$check('« Commander… » : deux cases, décochées', [$m[1], str_contains(implode('', $m[0]), 'checked')], [['100|toneryellow', '100|tonercyan'], false]);
$check('… pas comptées tant qu\'elles ne sont pas cochées', str_contains($window, '<apercu>100|tonerblack</apercu>'), true);
$view(10, 300, 'tonerblack', 1, 1, 'critical');
$view(11, 200, 'tonercyan', 14, 40, 'critical');
$GLOBALS['DB']->update($T, ['days_remaining' => 20], ['id' => 1]);
$check('« Commande du jour » : par imprimante, à la place du plus urgent', array_column($V::getReadyRows(), 'id'), [10, 6, 11, 1, 5]);
$page = $html(static fn() => $V::showOrderToday(false));
preg_match_all("/name='(ids|also)\[\]' value='([^']+)'[^>]*?( checked)?>/", $page, $m, PREG_SET_ORDER);
$check('… les autres toners sous les lignes de leur imprimante, décochés', array_map(static fn(array $x): string => $x[2] . (isset($x[3]) ? ' x' : ''), $m),
    ['10 x', '6 x', '11 x', '1 x', '5 x', '100|toneryellow', '100|tonercyan']);
$next = $html(static fn() => $V::showOrderTodayConfirm([1], ['100|toneryellow', '100|tonermagenta']));
$check('étape suivante : le jaune gardé et contrôlé, le toner écarté dit, rien proposé deux fois', [
    str_contains($next, "<input type='hidden' name='pg_also[]' value='100|toneryellow'>"), str_contains($next, '<apercu>100|tonerblack,100|toneryellow</apercu>'),
    str_contains($next, 'Commande du jour : 2 cartouches'), str_contains($next, '1 autre toner retiré de la commande'), str_contains($next, 'bientôt à commander'),
], [true, true, true, true, false]);

// L'appel à l'aperçu, joué par Node : page entière (script du plugin chargé après) et fenêtre des actions (déjà là).
preg_match('#<script>(.+)</script>#s', $next, $script);
$file = tempnam(sys_get_temp_dir(), 'pg') . '.js';
file_put_contents($file, "let ready = null, calls = 0; const window = {}, document = { addEventListener: (name, fn) => { ready = name === 'DOMContentLoaded' ? fn : null; } };\n"
    . "const play = () => { {$script[1]} };\nplay(); window.pgOrderPreview = (config) => { calls += config.ids.length; }; ready(); const page = calls; ready = null; play();\n"
    . "console.log(JSON.stringify([page, calls - page, ready === null]));");
$process = proc_open(['node', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out     = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
proc_close($process);
unlink($file);
$check('aperçu branché une fois, en page entière comme en fenêtre', json_decode($out, true) ?? $out, [1, 1, true]);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
