<?php
/**
 * Jours restants et « niveau figé » : 60 jours d'imprimantes fictives, un relevé par jour comme la tâche les garde, dans
 * le vrai calcul (computeRemainingPagesBased(), onlyMeasuredDays(), classify()), sans base ni GLPI :
 *   - aucun jour restant avant 14 jours de relevés, ni sans rendement connu ; le pourcentage décide seul ;
 *   - développeur, kit, tambour, bac : jamais jugés sur le rendement par défaut des cartouches, jamais « figés » ;
 *   - « figé » : 7 jours sans bouger au moins, paliers de 10 et 20 % finis, cartouche presque vide jamais ;
 *   - puce bloquée : vue ; toner qui finit : toujours critique dans ses trois derniers jours.
 *
 * Usage : php test_premiers_jours.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('DAY_TIMESTAMP', 86400);
define('HOUR_TIMESTAMP', 3600);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
eval('namespace Glpi\Search; interface DefaultSearchRequestInterface {}');
class CommonDBTM {}
class CommonGLPI {}
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['tonerreading', 'snmpmapping', 'alert'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$A = 'PluginPrintgestionAlert';

/**
 * Rejoue une imprimante. $capacity : vraie capacité ; $step : palier affiché ; $known : capacité connue du plugin ;
 * $stuck : puce bloquée. Rend les jours (1 à 60) : faux critique, figé, fin ratée, premier jour chiffré.
 */
$play = static function (string $property, int $capacity, int $per_day, float $start, int $step = 1, ?int $known = null, bool $stuck = false) use ($A): array {
    $first    = strtotime('2026-10-01 00:00:00');
    $readings = [];
    $out      = ['faux' => [], 'fige' => [], 'rate' => [], 'chiffre' => null];
    $toner    = $A::isToner($property);
    $color    = str_contains($property, 'cyan') ? 'cyan' : ($toner ? 'black' : 'other');
    for ($d = 0; $d < 60; $d++) {
        $pages = 100000 + $per_day * $d;
        $real  = max(0.0, $start - $per_day * $d * 100 / $capacity);
        $level = $stuck ? (int) $start : ($step > 1 ? min(100, (int) ceil($real / $step) * $step) : (int) floor($real));
        $last  = end($readings);
        $same  = $last !== false && $last['level_percent'] === $level;
        $count = ['total_pages' => $pages, 'bw_pages' => $color === 'cyan' ? 0 : $pages, 'color_pages' => $color === 'cyan' ? $pages : 0];
        // Comme snapshotAllPrinters() : gardé si le niveau change, ou marqué si l'imprimante a imprimé 150 pages.
        if (!$same || $pages - $last['total_pages'] >= 150) {
            $readings[] = ['reading_date' => date('Y-m-d 00:00:00', $first + $d * 86400), 'level_percent' => $level, 'is_suspect' => $same ? 1 : 0] + $count;
        }
        $now      = $first + $d * 86400 + 43200;
        $computed = $A::onlyMeasuredDays($A::computeRemainingPagesBased($level, $readings, $color, 5000, null, $known, [
            'now' => $now, 'seen_at' => date('Y-m-d H:i:s', $now - 3600), 'stale_days' => 7, 'is_toner' => $toner, 'live_counters' => $count,
        ]));
        $status = $A::classify($computed, $A::levelThreshold($computed, 15), 30, 7);
        $left   = $real * $capacity / 100 / $per_day;
        if ($status === 'critical' && $level > 15 && $left > 14) { $out['faux'][] = $d + 1; }
        if ($computed['level_suspect'])                          { $out['fige'][] = $d + 1; }
        if ($status !== 'critical' && $left > 0 && $left <= 3)   { $out['rate'][] = $d + 1; }
        if ($computed['days_remaining'] !== null)                { $out['chiffre'] ??= $d + 1; }
    }
    return $out;
};
$quiet = ['faux' => [], 'fige' => [], 'rate' => []];

echo "── Développeur, kit, tambour, bac ──\n";
foreach ([
    'développeur à 91 %, 1 000 pages par jour' => ['developercyan', 600000, 1000, 91.5],
    'kit à 81 %, 600 pages par jour'           => ['maintenancekit', 225000, 600, 81.5],
    'kit à 32 %, 250 pages par jour'           => ['maintenancekit', 225000, 250, 32.5],
    'kit en fin de vie (22 %)'                 => ['maintenancekit', 225000, 1000, 22.5],
    'tambour, petite imprimante'               => ['drumblack', 12000, 60, 70.5],
    'bac de récupération'                      => ['wastetoner', 100000, 800, 60.5],
] as $what => $case) {
    $got = $play(...$case);
    $check("$what : ni faux critique, ni figé", array_intersect_key($got, $quiet), $quiet);
    $check('… et aucun jour avant deux semaines', $got['chiffre'] === null || $got['chiffre'] >= 15, true);
}

echo "── Toner ──\n";
foreach ([
    'cartouche inconnue'                      => ['tonerblack', 29000, 400, 80.5],
    'capacité connue'                         => ['tonerblack', 29000, 400, 80.5, 1, 29000],
    'vidée en deux semaines'                  => ['tonerblack', 29000, 1500, 70.5],
    '30 pages par jour, cartouche inconnue'   => ['tonerblack', 29000, 30, 60.5],
    '30 pages par jour, capacité connue'      => ['tonerblack', 29000, 30, 60.5, 1, 29000],
    'petite cartouche'                        => ['tonerblack', 2000, 40, 90.5],
    'paliers de 10 %'                         => ['tonerblack', 10000, 100, 88.0, 10, 10000],
    'paliers de 10 %, cartouche inconnue'     => ['tonerblack', 10000, 100, 88.0, 10],
    'paliers de 20 %'                         => ['tonerblack', 20000, 150, 95.0, 20, 20000],
    'pages peu couvertes (2,5 fois la capacité)' => ['tonerblack', 25000, 80, 70.5, 1, 10000],
] as $what => $case) {
    $got = $play(...$case);
    $check("$what : ni faux critique, ni figé, fin toujours vue", array_intersect_key($got, $quiet), $quiet);
    $check('… et aucun jour avant deux semaines', $got['chiffre'] === null || $got['chiffre'] >= 15, true);
}

echo "── Puce bloquée ──\n";
foreach ([
    '80 %, capacité connue'     => [['tonerblack', 29000, 500, 80.5, 1, 29000, true], 12],
    '63 %, cartouche inconnue'  => [['tonerblack', 29000, 500, 63.5, 1, null, true], 9],
    '100 %, capacité connue'    => [['tonerblack', 10000, 150, 100.0, 1, 10000, true], 14],
] as $what => [$case, $before]) {
    $got = $play(...$case);
    $check("$what : dite figée après 7 jours, au plus tard au jour $before, et jusqu'au bout", [$got['fige'][0] >= 8, $got['fige'][0] <= $before, end($got['fige'])], [true, true, 60]);
}

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
