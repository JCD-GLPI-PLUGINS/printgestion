<?php
/**
 * Tests du classement des alertes toner et du « niveau figé suspect » (PluginPrintgestionAlert), sans base ni GLPI.
 *
 *   - classement : Critique sous X % OU sous X jours restants, À surveiller sous X jours ;
 *   - jours restants fiables : ils décident, le pourcentage général n'est plus qu'un filet à 5 % ; celui saisi sur
 *     l'imprimante est toujours respecté ;
 *   - niveau figé : suspect seulement si l'imprimante a imprimé l'équivalent d'au moins FROZEN_PERCENT_STEPS points de
 *     SA cartouche (rendement mesuré) sans que le niveau bouge — 1000 pages sans bouger : suspect ; 3 pages : non ;
 *     compteur de départ inconnu : non.
 *
 * Usage : php test_alerts.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
if (!class_exists('CommonDBTM')) {
    eval('class CommonDBTM {}');
}
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/tonerreading.class.php';
require $inc . '/alert.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected) . "\n      obtenu  : " . json_encode($got)) . "\n";
};
$A = 'PluginPrintgestionAlert';

echo "── Classement : % ou jours ──\n";
$check('12 % sous le seuil de 15 % : Critique', $A::classify(['level' => 12, 'days_remaining' => 200], 15, 30, 7), $A::STATUS_CRITICAL);
$check('50 %, 5 jours restants sous 7 : Critique', $A::classify(['level' => 50, 'days_remaining' => 5], 15, 30, 7), $A::STATUS_CRITICAL);
$check('50 %, 20 jours restants sous 30 : À surveiller', $A::classify(['level' => 50, 'days_remaining' => 20], 15, 30, 7), $A::STATUS_WATCH);
$check('critique en jours réglable : 5 jours avec seuil 3 → À surveiller', $A::classify(['level' => 50, 'days_remaining' => 5], 15, 30, 3), $A::STATUS_WATCH);
$check('client qui imprime peu : 3 %, 6 mois restants, seuil 2 % → Bon', $A::classify(['level' => 3, 'days_remaining' => 180], 2, 30, 7), $A::STATUS_OK);
$check('gros volume : 10 %, 3 jours restants → Critique', $A::classify(['level' => 10, 'days_remaining' => 3], 5, 30, 7), $A::STATUS_CRITICAL);

echo "── Jours restants fiables : ils décident ──\n";
$status = static function (array $computed, ?int $own = null, int $general = 15) use ($A): string {
    $computed += ['rate_days' => 28.0, 'yield_source' => 'measured', 'level_suspect' => false, 'readings_age' => null];
    return $A::classify($computed, $A::levelThreshold($computed, $general, $own), 30, 7);
};
$check('15 %, 30 jours fiables : À surveiller, plus Critique', $status(['level' => 15, 'days_remaining' => 30]), $A::STATUS_WATCH);
$check('15 %, 60 jours fiables : Bon', $status(['level' => 15, 'days_remaining' => 60]), $A::STATUS_OK);
$check('22 %, 7 jours : Critique', $status(['level' => 22, 'days_remaining' => 7]), $A::STATUS_CRITICAL);
$check('5 %, 20 jours fiables : Critique, le filet', $status(['level' => 5, 'days_remaining' => 20]), $A::STATUS_CRITICAL);
$check('6 %, 20 jours fiables : À surveiller', $status(['level' => 6, 'days_remaining' => 20]), $A::STATUS_WATCH);
$check('réglage général à 3 % : le filet ne le remonte pas', $status(['level' => 5, 'days_remaining' => 40], null, 3), $A::STATUS_OK);
$check('cartouches précédentes de l\'imprimante : fiable aussi', $status(['level' => 15, 'days_remaining' => 30, 'yield_source' => 'historical']), $A::STATUS_WATCH);
foreach ([
    '13 jours de relevés'             => ['rate_days' => 13.0],
    'moyenne du modèle'               => ['yield_source' => 'model'],
    'capacité de la cartouche'        => ['yield_source' => 'capacity'],
    'rendement par défaut'            => ['yield_source' => 'default'],
    'niveau figé suspect'             => ['level_suspect' => true],
    'relevés arrêtés'                 => ['readings_age' => 20],
    'jours restants inconnus'         => ['days_remaining' => null],
] as $why => $change) {
    $check("15 %, {$why} : Critique comme avant", $status($change + ['level' => 15, 'days_remaining' => 30]), $A::STATUS_CRITICAL);
}
$check('20 % saisi sur l\'imprimante : respecté, même fiable', $status(['level' => 18, 'days_remaining' => 60], 20), $A::STATUS_CRITICAL);
$check('2 % saisi sur l\'imprimante : respecté aussi', $status(['level' => 4, 'days_remaining' => 60], 2), $A::STATUS_OK);
// De bout en bout, sur de vrais relevés : 100 pages par point, 28 jours, puis 10 jours seulement.
$history = static function (int $days, int $from, int $to) use ($A): array {
    $rows = [];
    foreach ([0.0, 0.5, 1.0] as $part) {
        $level  = (int) round($from - ($from - $to) * $part);
        $rows[] = ['reading_date' => date('Y-m-d H:i:s', (int) (time() - 3600 - $days * 86400 * (1 - $part))), 'level_percent' => $level,
            'total_pages' => 10000 + ($from - $level) * 100, 'bw_pages' => 10000 + ($from - $level) * 100, 'color_pages' => 0, 'is_suspect' => 0];
    }
    return $A::computeRemainingPagesBased($to, $rows, 'black', 5000);
};
$check('28 jours de relevés, consommation mesurée : fiable', $A::isReliable($history(28, 29, 15)), true);
$check('… 15 %, un demi-point par jour : À surveiller', $status($history(28, 29, 15)), $A::STATUS_WATCH);
$check('10 jours de relevés : pas encore fiable', $A::isReliable($history(10, 20, 15)), false);
$check('… 15 % : Critique', $status($history(10, 20, 15)), $A::STATUS_CRITICAL);
$check('baisse de 2 points seulement : rendement non mesuré, pas fiable', $A::isReliable($history(28, 17, 15)), false);
$check('aucun relevé : pas fiable', $A::isReliable($A::computeRemainingPagesBased(15, [], 'black', 5000)), false);

echo "── Niveau figé suspect ──\n";
// Rendement mesuré : 97 % → 47 % pour 5000 pages = 100 pages par point ; seuil = 3 points = 300 pages, 7 jours au moins.
$reading = static fn(string $date, int $level, int $pages, int $suspect = 0) => [
    'reading_date' => $date, 'level_percent' => $level, 'total_pages' => $pages, 'bw_pages' => $pages, 'color_pages' => 0, 'is_suspect' => $suspect,
];
$base = [$reading('2026-09-01 00:00:00', 97, 1000), $reading('2026-10-01 00:00:00', 47, 6000)];
$frozen = static fn(array $readings, array $options = []) => $A::computeRemainingPagesBased((int) end($readings)['level_percent'], $readings, 'black', 5000, null, null, $options)['level_suspect'];
$stuck = array_merge($base, [$reading('2026-10-20 00:00:00', 47, 7000, 1)]);
$check('1000 pages imprimées, niveau inchangé : suspect', $frozen($stuck), true);
$check('les mêmes sur un kit ou un développeur : jamais suspect', $frozen($stuck, ['is_toner' => false]), false);
$check('1000 pages en 6 jours : pas encore suspect', $frozen(array_merge($base, [$reading('2026-10-07 00:00:00', 47, 7000, 1)])), false);
$check('cartouche presque vide (1 %) qui finit : jamais suspect, elle doit être commandée', $frozen([$reading('2026-09-01 00:00:00', 97, 1000), $reading('2026-10-01 00:00:00', 1, 10600), $reading('2026-10-20 00:00:00', 1, 12600, 1)]), false);
$tens = [$reading('2026-09-01 00:00:00', 90, 1000), $reading('2026-09-20 00:00:00', 80, 2000), $reading('2026-10-01 00:00:00', 70, 3000)];
$check('imprimante qui compte de 10 en 10 : un palier de 1000 pages, pas suspect ; 1600 pages, suspect', [$frozen(array_merge($tens, [$reading('2026-10-20 00:00:00', 70, 4000, 1)])), $frozen(array_merge($tens, [$reading('2026-10-20 00:00:00', 70, 4600, 1)]))], [false, true]);
$check('3 pages imprimées en un mois, niveau inchangé : pas suspect', $frozen(array_merge($base, [$reading('2026-10-31 00:00:00', 47, 6003)])), false);
$check('250 pages (sous les 3 points de cette cartouche) : pas suspect', $frozen(array_merge($base, [$reading('2026-10-20 00:00:00', 47, 6250, 1)])), false);
$check('compteur de départ inconnu (0) : jamais suspect', $frozen([$reading('2026-09-01 00:00:00', 50, 0), $reading('2026-10-01 00:00:00', 50, 9000, 1)]), false);
$check('le niveau a bougé au dernier relevé : pas suspect', $frozen(array_merge($base, [$reading('2026-10-20 00:00:00', 42, 6500)])), false);

echo "── Capacité importée (consommables compatibles) ──\n";
// Cycle trop court pour mesurer (1 point en 28 jours) : capacité de la cartouche, sinon rendement par défaut.
$short = [$reading(date('Y-m-d H:i:s', strtotime('-40 days')), 60, 1000), $reading(date('Y-m-d H:i:s', strtotime('-1 day')), 59, 1580)];
$estimate = static fn(string $color, ?float $historical, ?int $capacity) => array_intersect_key(
    $A::computeRemainingPagesBased(59, $short, $color, 5000, $historical, $capacity),
    array_flip(['yield_source', 'yield_per_pct'])
);
$check('sans mesure : la capacité (29 000 pages) passe avant le défaut (5 000)', $estimate('black', null, 29000), ['yield_source' => 'capacity', 'yield_per_pct' => 290.0]);
$check('cartouche couleur : la capacité telle quelle, sans le × 3 du défaut', $estimate('cyan', null, 28000), ['yield_source' => 'capacity', 'yield_per_pct' => 280.0]);
$check('cycle précédent mesuré : il passe avant la capacité', $estimate('black', 120.0, 29000), ['yield_source' => 'historical', 'yield_per_pct' => 120.0]);
$check('aucune capacité : défaut comme avant', $estimate('black', null, null), ['yield_source' => 'default', 'yield_per_pct' => 50.0]);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
