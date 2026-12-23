<?php
/**
 * Tests de la ligne de temps du graphique des cartouches (PluginPrintgestionTonerchart::timeline()), sans base ni GLPI.
 *
 * Cas de référence (imprimante iR-ADV C5550, 06/11/2026) : la tâche quotidienne n'enregistre un relevé que quand un
 * niveau change. Le 08/10, seuls le noir et le jaune ont bougé : le graphique doit quand même donner, ce jour-là, le
 * niveau de TOUS les toners, et prolonger chaque toner jusqu'au dernier inventaire.
 *
 * Et le niveau actuel de l'inventaire, ajouté comme dernier point (withCurrent()) : règles sans base, puis le graphique
 * entier (getData()) sur une base simulée, quand l'extension intl est là (dates des libellés).
 *
 * Usage : php test_tonerchart.php <chemin de inc/tonerchart.class.php> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
$file = $argv[1] ?? __DIR__ . '/../../inc/tonerchart.class.php';
require $file;
require dirname($file) . '/snmpadapter.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$at = static function (array $points, string $date): ?int {
    foreach ($points as [$d, $level]) {
        if ($d === $date) {
            return $level;
        }
    }
    return null;
};

$readings = [
    'tonerblack'   => [['2026-10-06 00:00:00', 86], ['2026-10-08 00:00:00', 85]],
    'tonercyan'    => [['2026-10-06 00:00:00', 22], ['2026-10-20 00:00:00', 21]],
    'tonermagenta' => [['2026-10-06 00:00:00', 26], ['2026-10-13 00:00:00', 25]],
    'toneryellow'  => [['2026-10-06 00:00:00', 5], ['2026-10-08 00:00:00', 21]],
];
$t = PluginPrintgestionTonerchart::timeline($readings, null, '2026-11-05 00:00:00', 20);

echo "── Tous les toners à chaque date ──\n";
$check('le 08/10, les quatre toners ont un niveau', array_map(static fn($s) => $at($s['points'], '2026-10-08 00:00:00'), $t['series']),
    ['tonerblack' => 85, 'tonercyan' => 22, 'tonermagenta' => 26, 'toneryellow' => 21]);
$check('prolongés jusqu\'au dernier inventaire (05/11)', array_map(static fn($s) => end($s['points']), $t['series']), [
    'tonerblack' => ['2026-11-05 00:00:00', 85], 'tonercyan' => ['2026-11-05 00:00:00', 21],
    'tonermagenta' => ['2026-11-05 00:00:00', 25], 'toneryellow' => ['2026-11-05 00:00:00', 21],
]);
$check('même nombre de points pour chaque toner', array_values(array_unique(array_map(static fn($s) => count($s['points']), $t['series']))), [5]);
$check('jours relevés comptés (4, pas 8 niveaux), bornes', [$t['count'], $t['from'], $t['to']], [4, '2026-10-06 00:00:00', '2026-11-05 00:00:00']);
$check('+16 points (jaune 5 → 21) sous le seuil de 20 : pas un changement', $t['series']['toneryellow']['changes'], []);

echo "── Changement de cartouche ──\n";
$t = PluginPrintgestionTonerchart::timeline(['tonerblack' => [['2026-10-01 00:00:00', 30], ['2026-10-05 00:00:00', 4], ['2026-10-06 00:00:00', 100]]], null, null, 20);
$check('4 % → 100 % : changement daté', $t['series']['tonerblack']['changes'], [['date' => '2026-10-06 00:00:00', 'from' => 4, 'to' => 100]]);

echo "── Période commencée en cours de route ──\n";
$t = PluginPrintgestionTonerchart::timeline($readings, '2026-10-10 00:00:00', '2026-11-05 00:00:00', 20);
$check('niveau au début de la période = dernier relevé d\'avant', array_map(static fn($s) => $s['points'][0], $t['series']), [
    'tonerblack' => ['2026-10-10 00:00:00', 85], 'tonercyan' => ['2026-10-10 00:00:00', 22],
    'tonermagenta' => ['2026-10-10 00:00:00', 26], 'toneryellow' => ['2026-10-10 00:00:00', 21],
]);
$check('seuls les jours relevés de la période sont comptés', $t['count'], 2);

echo "── Période plus longue que l'historique ──\n";
$t = PluginPrintgestionTonerchart::timeline($readings, '2025-11-06 00:00:00', '2026-11-05 00:00:00', 20);
$check('l\'axe commence au premier relevé, pas au début de la période (pas de vide)', $t['from'], '2026-10-06 00:00:00');

echo "── Imprimante sans relevé ──\n";
$check('aucune série', PluginPrintgestionTonerchart::timeline([], null, '2026-11-05 00:00:00', 20)['series'], []);

echo "── Niveau à une date (levelsAt) ──\n";
$check('dernier relevé connu à chaque date, null avant le premier', PluginPrintgestionTonerchart::levelsAt(
    [['2026-10-06 00:00:00', 22], ['2026-10-20 00:00:00', 21]],
    ['2026-10-01 23:59:59', '2026-10-06 23:59:59', '2026-10-19 23:59:59', '2026-10-20 23:59:59', '2026-11-05 23:59:59']
), [null, 22, 22, 21, 21]);

echo "── Distributions (bucketDates) ──\n";
$check('journalière : fin de chaque jour', PluginPrintgestionTonerchart::bucketDates('2026-10-06 00:00:00', '2026-10-08 00:00:00', 'daily'),
    ['2026-10-06 23:59:59', '2026-10-07 23:59:59', '2026-10-08 23:59:59']);
$check('hebdomadaire : dimanche de chaque semaine, la dernière ramenée à la fin', PluginPrintgestionTonerchart::bucketDates('2026-10-06 00:00:00', '2026-10-21 00:00:00', 'weekly'),
    ['2026-10-11 23:59:59', '2026-10-18 23:59:59', '2026-10-21 23:59:59']);
$check('mensuelle : dernier jour de chaque mois', PluginPrintgestionTonerchart::bucketDates('2026-09-20 00:00:00', '2026-11-05 00:00:00', 'monthly'),
    ['2026-09-30 23:59:59', '2026-10-31 23:59:59', '2026-11-05 23:59:59']);

echo "── Envois déclenchés sur l'axe (placeOrders) ──\n";
$orders = [['date' => '2026-10-01 10:00:00'], ['date' => '2026-10-07 09:30:00'], ['date' => '2026-10-20 08:00:00'], ['date' => '2026-11-09 10:00:00']];
$check('date exacte (dynamique) ou première date qui la contient ; après la fin de l\'axe : pas placée', array_map(
    static fn(array $p) => [$p[0], $p[1]['date']],
    PluginPrintgestionTonerchart::placeOrders($orders, ['2026-10-01 10:00:00', '2026-10-06 23:59:59', '2026-10-07 23:59:59', '2026-10-20 08:00:00', '2026-11-05 23:59:59'])
), [[0, '2026-10-01 10:00:00'], [2, '2026-10-07 09:30:00'], [3, '2026-10-20 08:00:00']]);
$check('aucune date : rien de placé', PluginPrintgestionTonerchart::placeOrders($orders, []), []);

echo "── Niveau actuel ajouté comme dernier point (withCurrent) ──\n";
$percent = static fn(int $value): array => ['type' => 'percent', 'value' => $value, 'usable' => true, 'source' => 'percent'];
/** Relevés d'un toner noir après ajout du niveau $value, changé le $date ; dates sans l'heure, à minuit. */
$with = static function (array $points, int $value, ?string $date) use ($percent): array {
    $points = array_map(static fn(array $p): array => [$p[0] . ' 00:00:00', $p[1]], $points);
    $out    = PluginPrintgestionTonerchart::withCurrent($points === [] ? [] : ['tonerblack' => $points], ['tonerblack' => $percent($value)], ['tonerblack' => $date]);
    return array_map(static fn(array $p): array => [str_ends_with($p[0], ' 00:00:00') ? substr($p[0], 0, 10) : $p[0], $p[1]], $out['tonerblack'] ?? []);
};
$check('imprimante du jour, aucun relevé gardé : un point, au jour du niveau', $with([], 80, '2026-12-22 16:40:00'), [['2026-12-22', 80]]);
$check('même à 0 %', $with([], 0, '2026-12-22 16:40:00'), [['2026-12-22', 0]]);
$check('lendemain du premier jour : le relevé de la nuit est ramené au vrai jour', $with([['2026-12-23', 80]], 80, '2026-12-22 16:40:00'), [['2026-12-22', 80]]);
$check('niveau changé depuis : ajouté', $with([['2026-12-20', 80]], 74, '2026-12-23 09:00:00'), [['2026-12-20', 80], ['2026-12-23', 74]]);
$check('même jour que le dernier relevé : il le remplace', $with([['2026-12-20', 80], ['2026-12-23', 75]], 74, '2026-12-23 09:00:00'), [['2026-12-20', 80], ['2026-12-23', 74]]);
$check('plus ancien que le dernier relevé : ignoré', $with([['2026-12-10', 80], ['2026-12-20', 60]], 70, '2026-12-15 09:00:00'), [['2026-12-10', 80], ['2026-12-20', 60]]);
$check('même niveau, changé entre les deux derniers relevés : daté du vrai jour', $with([['2026-12-10', 80], ['2026-12-20', 60]], 60, '2026-12-19 17:00:00'), [['2026-12-10', 80], ['2026-12-19', 60]]);
$check('même niveau, changé le jour de l\'avant-dernier relevé ou avant : rien', [$with([['2026-12-10', 80], ['2026-12-20', 60]], 60, '2026-12-10 17:00:00'), $with([['2026-12-10', 80], ['2026-12-20', 60]], 60, '2026-11-01 17:00:00')], array_fill(0, 2, [['2026-12-10', 80], ['2026-12-20', 60]]));
$check('relevé saisi antidaté : le niveau, écrit dans GLPI le jour de la saisie, reste au jour lu par le client', $with([['2026-12-01', 80], ['2026-12-12', 55]], 55, '2026-12-23 10:00:00'), [['2026-12-01', 80], ['2026-12-12', 55]]);
$check('deux relevés saisis au même niveau, le premier saisi quatre jours après sa lecture : rien ne bouge', $with([['2026-12-01', 80], ['2026-12-20', 80]], 80, '2026-12-05 10:00:00'), [['2026-12-01', 80], ['2026-12-20', 80]]);
$check('date inconnue : ignoré', $with([['2026-12-20', 80]], 74, null), [['2026-12-20', 80]]);
$check('ni sentinelle, ni « OK », ni « WARNING » : aucun point', PluginPrintgestionTonerchart::withCurrent([], array_map([PluginPrintgestionSnmpadapter::class, 'parseRaw'], ['tonerblack' => '-3', 'tonercyan' => 'OK', 'toneryellow' => 'WARNING']), array_fill_keys(['tonerblack', 'tonercyan', 'toneryellow'], '2026-12-22 16:40:00')), []);
$check('niveau recalculé (restant / max) : la plus récente de ses lignes d\'état', PluginPrintgestionTonerchart::withCurrent(
    ['tonerblack' => [['2026-12-01 00:00:00', 60]]],
    ['tonerblack' => ['type' => 'percent', 'value' => 40, 'usable' => true, 'source' => 'computed']],
    // La ligne de l'emplacement (sentinelle) et celle d'un autre toner n'y sont pour rien.
    ['tonerblack' => '2026-12-23 08:00:00', 'tonerblackmax' => '2026-01-05 08:00:00', 'tonerblackremaining' => '2026-12-18 08:00:00', 'tonercyanremaining' => '2026-12-22 08:00:00']
), ['tonerblack' => [['2026-12-01 00:00:00', 60], ['2026-12-18 00:00:00', 40]]]);
$check('un toner nouveau s\'ajoute, les autres ne bougent pas', PluginPrintgestionTonerchart::withCurrent(['tonerblack' => [['2026-12-01 00:00:00', 60]]], ['tonercyan' => $percent(90)], ['tonercyan' => '2026-12-22 16:40:00']), [
    'tonerblack' => [['2026-12-01 00:00:00', 60]], 'tonercyan' => [['2026-12-22 00:00:00', 90]],
]);
$t = PluginPrintgestionTonerchart::timeline(['tonerblack' => [['2026-12-20 00:00:00', 3], ['2026-12-23 00:00:00', 100]]], null, '2026-12-23 00:00:00', 20);
$check('cartouche changée aujourd\'hui : visible sans attendre la nuit', $t['series']['tonerblack']['changes'], [['date' => '2026-12-23 00:00:00', 'from' => 3, 'to' => 100]]);

echo "── Graphique entier (getData), base simulée ──\n";
if (extension_loaded('intl')) {
    require __DIR__ . '/faketonerchart.php';
    class PluginPrintgestionAlert { public static function isToner(string $property): bool { return str_starts_with($property, 'toner'); } }
    require dirname($file) . '/manualreading.class.php';
    $chart = static function (array $readings, array $inventory, string $last = '') use ($file): array {
        ChartDB::reset($readings, $inventory);
        return PluginPrintgestionTonerchart::getData(new Printer($last), 'P1Y', 'dynamic');
    };
    $day  = static fn(int $ago): string => date('Y-m-d', strtotime("-$ago days"));
    $long = static fn(int $ago): string => (string) (new IntlDateFormatter('fr_FR', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE))->format(new DateTime($day($ago)));
    $data = $chart([], ['tonerblack' => ['0', $day(0) . ' 09:00:00'], 'tonercyan' => ['55', $day(0) . ' 09:00:00']], $day(0) . ' 09:00:00');
    $check('premier jour, tâche pas encore passée : un point par toner, une phrase courte', [array_column(ChartDB::$drawn, 'data'), $data['count'], $data['single']], [[[0], [55]], 1, $long(0)]);
    $data = $chart([['tonerblack', 80, $day(1)]], ['tonerblack' => ['80', $day(2) . ' 16:00:00']], $day(0) . ' 09:00:00');
    $check('lendemain : daté du vrai jour, prolongé jusqu\'au dernier inventaire, toujours un seul relevé', [array_column(ChartDB::$drawn, 'data'), $data['single'], $data['from'], $data['to']], [[[80, 80]], $long(2), $long(2), $long(0)]);
    $data = $chart([['tonerblack', 80, $day(9)], ['tonercyan', 70, $day(9)]], ['tonerblack' => ['74', $day(1) . ' 16:00:00'], 'tonercyan' => ['70', $day(9) . ' 16:00:00']], $day(0) . ' 09:00:00');
    $check('deux jours de relevés pour deux toners : « 2 relevés »', [array_column(ChartDB::$drawn, 'data'), $data['count'], $data['single']], [[[80, 74, 74], [70, 70, 70]], 2, null]);
    $data = $chart([['tonerblack', 80, $day(22)], ['tonercyan', 90, $day(22)], ['tonerblack', 40, $day(3)], ['tonercyan', 90, $day(3)]], ['tonerblack' => ['40', $day(3) . ' 10:00:00'], 'tonercyan' => ['90', $day(18) . ' 10:00:00']]);
    $check('copieur relevé à la main, seul le noir a baissé : deux relevés, aucun au jour de la saisie', [array_column(ChartDB::$drawn, 'data'), $data['count'], $data['from'], $data['to']], [[[80, 40], [90, 90]], 2, $long(22), $long(3)]);
    $data = $chart([], ['tonerblack' => ['OK', $day(0) . ' 09:00:00'], 'tonercyan' => ['-3', $day(0) . ' 09:00:00']]);
    $check('imprimante sans pourcentage : pas de courbe, et c\'est dit', [$data['html'], $data['no_percent']], ['', true]);
    $data = $chart([], []);
    $check('imprimante jamais relevée : pas de courbe, l\'autre phrase', [$data['html'], $data['no_percent']], ['', false]);

    echo "── Début de l'historique, tambours ──\n";
    $new = $chart([['tonerblack', 80, $day(2)], ['tonerblack', 60, $day(1)]], []);
    $old = $chart([['tonerblack', 80, $day(380)], ['tonerblack', 60, $day(1)]], []);
    $check('sonde posée il y a deux jours : l\'historique commence là, et c\'est dit ; relevés d\'avant la période : rien à dire', [$new['since'], $old['since']], [$long(2), null]);
    $check('aucun changement, mais la liste est là', $new['changes'], []);
    $data = $chart([['drumblack', 40, $day(3)], ['fuserkit', 50, $day(3)], ['tonercyan', 70, $day(3)], ['tonerblack', 80, $day(3)]], []);
    $check('toners d\'abord ; tambour et kit en pointillé, le tambour noir de la couleur du toner noir',
        array_map(static fn(array $s): array => [$s['property'], $s['dashed'], $s['color'] === PluginPrintgestionTonerchart::COLORS['black']], $data['series']),
        [['tonerblack', false, true], ['tonercyan', false, false], ['drumblack', true, true], ['fuserkit', true, false]]);
    $check('rien n\'est écrit', ChartDB::$writes, 0);
} else {
    echo "sauté : extension intl absente.\n";
}

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
