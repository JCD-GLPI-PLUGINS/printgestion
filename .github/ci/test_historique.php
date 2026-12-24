<?php
/**
 * Historique des cartouches (1.0.6), sans base ni GLPI :
 *
 *   - liste des changements : hausses de niveau, poses détectées et envois marqués « Posée », une seule ligne par
 *     cartouche, même sans aucune courbe (PluginPrintgestionTonerchart::mergeChanges(), getData()) ;
 *   - cloisonnement : envois et poses des entités de l'utilisateur seulement (imprimante transférée d'un client à un autre) ;
 *   - colonne « Changé le » : remplie même si « Une pose remet le toner à zéro » est éteint, donnée au calcul des jours
 *     seulement s'il est allumé (PluginPrintgestionAlert::listAll()), et rangée sans l'heure (Alertview).
 *
 * Usage : php test_historique.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('DAY_TIMESTAMP', 86400);
define('HOUR_TIMESTAMP', 3600);
eval('namespace Glpi\Search; interface DefaultSearchRequestInterface {}');
require __DIR__ . '/faketonerchart.php';
class CommonGLPI {}
class PluginPrintgestionToneroverride { static function getAll($ids = null) { return []; } }
class PluginPrintgestionCompatimport { static function capacitiesFor(array $models) { return []; } }
class PluginPrintgestionCollect { const MANUAL_SILENT_DAYS = 90; }
class PluginPrintgestionGuard { static function evaluate(array $slots) { return []; } }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['tonerchart', 'snmpadapter', 'manualreading', 'printerstatus', 'alert', 'alertview', 'tonercell'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$day = static fn(int $ago): string => date('Y-m-d', strtotime("-$ago days"));

echo "── Une seule ligne par cartouche (mergeChanges) ──\n";
$rise    = ['date' => '2026-12-12 00:00:00', 'from' => 4, 'to' => 100];
$install = static fn(string $date, bool $confirmed = false, string $property = 'tonerblack', ?int $level = null): array => ['date' => $date, 'property' => $property, 'level' => $level, 'confirmed' => $confirmed];
$merge   = static fn(array $installs, array $rises = []): array => array_map(
    static fn(array $list): array => array_map(static fn(array $c): string => substr($c['date'], 0, 10) . ($c['from'] !== null ? ' hausse' : ($c['confirmed'] ? ' confirmée' : ' détectée')), $list),
    PluginPrintgestionTonerchart::mergeChanges($rises, $installs)
);
$check('hausse, pose détectée et « Marquer posée » du même jour : la hausse seule', $merge([$install('2026-12-12 00:00:00'), $install('2026-12-12 15:00:00', true)], ['tonerblack' => [$rise]]), ['tonerblack' => ['2026-12-12 hausse']]);
$check('« Marquer posée » la veille de la hausse (la tâche passe la nuit) : la même cartouche', $merge([$install('2026-12-11 09:00:00', true)], ['tonerblack' => [$rise]]), ['tonerblack' => ['2026-12-12 hausse']]);
$check('deux jours d\'écart, ou un autre toner : une ligne de plus', $merge([$install('2026-12-14 09:00:00', true), $install('2026-12-12 00:00:00', false, 'tonercyan')], ['tonerblack' => [$rise]]),
    ['tonerblack' => ['2026-12-12 hausse', '2026-12-14 confirmée'], 'tonercyan' => ['2026-12-12 détectée']]);
$check('sans hausse : pose détectée et « Marquer posée » du même jour, une ligne', $merge([$install('2026-12-12 08:00:00'), $install('2026-12-12 15:00:00', true)]), ['tonerblack' => ['2026-12-12 détectée']]);
$check('passage à l\'heure d\'hiver (25 h entre deux minuits) : toujours un jour', $merge([$install('2026-10-25 00:00:00'), $install('2026-10-26 10:00:00', true)]), ['tonerblack' => ['2026-10-25 détectée']]);

echo "── Fenêtre entière (getData), base simulée ──\n";
if (extension_loaded('intl')) {
    $chart = static function (array $readings, array $inventory, array $installs, array $orders, string $period = 'P1Y'): array {
        ChartDB::reset($readings, $inventory, $installs, $orders);
        return PluginPrintgestionTonerchart::getData(new Printer(date('Y-m-d H:i:s')), $period, 'dynamic');
    };
    $long = static fn(int $ago): string => (string) (new IntlDateFormatter('fr_FR', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE))->format(new DateTime($day($ago)));
    $list = static fn(array $data): array => array_map(static fn(array $c): array => [$c['date'], $c['property'], $c['text']], $data['changes']);

    $data = $chart([], ['tonerblack' => ['OK', $day(0) . ' 09:00:00']], [['tonerblack', $day(6) . ' 02:00:00', null], ['tonerblack', $day(40) . ' 02:00:00', 98]], [['date_installed' => $day(20) . ' 10:00:00']]);
    $check('toner sans pourcentage : pas de courbe, mais ses changements, du plus récent au plus ancien', [$data['html'], $list($data)], ['', [
        [$long(6), 'tonerblack', 'Pose détectée'], [$long(20), 'tonerblack', 'Envoi marqué « Posée »'], [$long(40), 'tonerblack', 'Pose détectée (98 %)'],
    ]]);
    $data = $chart([['tonerblack', 4, $day(9)], ['tonerblack', 100, $day(2)]], ['tonerblack' => ['100', $day(5) . ' 10:00:00']], [['tonerblack', $day(2) . ' 00:00:00', 100]], []);
    $check('hausse ramenée au vrai jour du changement, trois jours avant la tâche : pas de seconde ligne pour sa pose', $list($data), [[$long(5), 'tonerblack', '4 % → 100 %']]);
    $data = $chart([['tonerblack', 60, $day(30)], ['tonerblack', 40, $day(3)]], [], [], [['date_installed' => $day(10) . ' 10:00:00'], ['date_installed' => $day(50) . ' 10:00:00']]);
    $check('pose confirmée sans hausse (puce figée) : marquée sur la courbe à son niveau, jamais avant le début de l\'axe', [$data['series'][0]['marks'], count($data['changes'])], [[[1, 60, $long(10)]], 2]);
    $data = $chart([['tonercyan', 60, $day(30)], ['tonerblack', 60, $day(3)]], [], [], [['date_installed' => $day(10) . ' 10:00:00']]);
    $check('pose avant le premier relevé de ce toner : dans la liste, aucun repère sans niveau', [array_column($data['series'], 'marks'), count($data['changes'])], [[[], []], 1]);
    $check('période de 30 jours : la pose d\'il y a 50 jours n\'y est pas', count($chart([], [], [], [['date_installed' => $day(50) . ' 10:00:00']], 'P1M')['changes']), 0);

    // Imprimante transférée du client 2 au client 1 : ses envois restent au client 2.
    $before = [['date_alert' => $day(8) . ' 10:00:00', 'date_installed' => $day(6) . ' 10:00:00', 'entities_id' => 2], ['date_alert' => $day(4) . ' 10:00:00', 'statut' => 'shipped']];
    $data   = $chart([['tonerblack', 60, $day(9)], ['tonerblack', 40, $day(1)]], [], [['tonercyan', $day(7) . ' 00:00:00', null, 2]], $before);
    $check('envois et poses d\'une autre entité : ni repère, ni ligne', [array_column($data['series'][0]['orders'], 2), $data['changes']], [[$long(4)], []]);
    ChartDB::$entities = [1, 2];
    $data = $chart([['tonerblack', 60, $day(9)], ['tonerblack', 40, $day(1)]], [], [['tonercyan', $day(7) . ' 00:00:00', null, 2]], $before);
    $check('les deux entités : tout y est', [array_column($data['series'][0]['orders'], 2), count($data['changes'])], [[$long(8), $long(4)], 2]);
    ChartDB::$entities = [1];
    $check('rien n\'est écrit', ChartDB::$writes, 0);
} else {
    echo "sauté : extension intl absente.\n";
}

echo "── Colonne « Changé le » ──\n";
$alerts = static function (int $install_resets) use ($day): array {
    PluginPrintgestionConfig::$toner = ['install_resets' => $install_resets, 'default_color_pages_per_cartridge' => 0, 'model_yield_min_cycles' => 0, 'readings_stale_days' => 7];
    // Puce figée à 80 % : 10 000 pages en 60 jours, cartouche changée il y a 3 jours (« Marquer posée », aucune hausse).
    ChartDB::reset([], ['tonerblack' => ['80', $day(60) . ' 09:00:00'], 'tonercyan' => ['50', $day(60) . ' 09:00:00']], [['tonercyan', $day(30) . ' 02:00:00', null]], [['date_installed' => $day(3) . ' 10:30:00']]);
    global $DB;
    $DB->tables['glpi_printers'] = [['id' => 1, 'printers_id' => 1, 'printer_name' => 'IMP-ACCUEIL', 'entities_id' => 1, 'last_inventory_update' => date('Y-m-d H:i:s'), 'printermodels_id' => 0, 'manufacturers_id' => 0]];
    $readings = [];
    foreach ([[60, 1000], [30, 6000], [2, 11000]] as [$ago, $pages]) {
        $readings[] = ['printers_id' => 1, 'property_name' => 'tonerblack', 'level_percent' => 80, 'reading_date' => $day($ago) . ' 00:00:00', 'total_pages' => $pages, 'bw_pages' => $pages, 'color_pages' => 0, 'is_suspect' => (int) ($ago < 60)];
    }
    $DB->tables['glpi_plugin_printgestion_toner_readings'] = $readings;
    // Pages par cartouche saisies sur l'imprimante : le rendement par défaut ne donne jamais de jours restants.
    $DB->tables['glpi_plugin_printgestion_printer_thresholds'] = [['printers_id' => 1, 'threshold_level' => null, 'threshold_days' => null, 'threshold_days_critical' => null, 'pages_per_cartridge' => 5000]];
    return array_column(PluginPrintgestionAlert::listAll(null, false), null, 'property');
};
$on  = $alerts(1);
$off = $alerts(0);
$check('réglage allumé ou éteint : la date y est, pose détectée comme pose confirmée',
    [$on['tonerblack']['last_install'], $on['tonercyan']['last_install'], $off['tonerblack']['last_install'], $off['tonercyan']['last_install']],
    [$day(3) . ' 10:30:00', $day(30) . ' 02:00:00', $day(3) . ' 10:30:00', $day(30) . ' 02:00:00']);
$check('jours restants : le cycle ne repart de la pose que si le réglage est allumé', $on['tonerblack']['days_remaining'] > $off['tonerblack']['days_remaining'], true);

$build = new ReflectionMethod(PluginPrintgestionAlertview::class, 'buildRecords');
$DB->tables['glpi_plugin_printgestion_alertview'] = [];
$records = $build->invoke(null, [['status' => 'ok', 'printers_id' => 1, 'entities_id' => 1, 'level' => 80, 'days_remaining' => null] + $on['tonerblack'], ['last_install' => null, 'status' => 'ok'] + $on['tonercyan']], '2026-12-23 10:00:00');
$check('rangée au jour, sans l\'heure (filtre natif « est ») ; jamais changé : vide', array_column($records, 'last_install'), [$day(3) . ' 00:00:00', null]);
unset($DB->tables['glpi_plugin_printgestion_alertview']);
$check('colonne pas encore posée : rien n\'est écrit dedans', array_key_exists('last_install', $build->invoke(null, [['status' => 'ok'] + $on['tonerblack']], '2026-12-23 10:00:00')[0]), false);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
