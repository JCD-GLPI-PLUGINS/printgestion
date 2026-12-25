<?php
/**
 * Règles sans base de la facturation à la page, sans GLPI :
 *   - pages d'une période à partir des relevés (PluginPrintgestionBillingcounters) : relevé sans compteur couleur,
 *     remise à zéro, fautes de frappe, petite baisse, saut anormal, période coupée, client de chaque jour ;
 *   - tarifs et contrat de la période (PluginPrintgestionContractrate) : 0 € explicite, tarifs datés, contrat retenu ;
 *   - prix du contrat au prorata (PluginPrintgestionPeriod::monthsInForce()).
 *
 * Usage : php test_billing_counters.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
class CommonDBTM {}
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/period.class.php';
require $inc . '/billingcounters.class.php';
require $inc . '/contractrate.class.php';
require $inc . '/contractfee.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$C = 'PluginPrintgestionBillingcounters';
$K = 'PluginPrintgestionContractrate';
$P = 'PluginPrintgestionPeriod';

/** Relevé au format de Billingcounters::extract() : date, total, couleur. */
$r = static fn(string $date, int $total, int $color = 0) => ['date' => $date, 'total' => $total, 'color' => $color, 'nb' => max(0, $total - $color)];
$v = static fn(array $values) => array_map(static fn($i, $value) => ['date' => sprintf('2026-10-%02d', $i + 1), 'value' => $value], array_keys($values), $values);

// ── Relevé natif ─────────────────────────────────────────────────────────────────
$check('compteurs d\'un relevé : total = le plus grand des trois, couleur = le plus grand des deux', $C::extract([
    'date' => '2026-10-31', 'total_pages' => 0, 'bw_pages' => 0, 'color_pages' => 0, 'bw_prints' => 700, 'color_prints' => 200, 'bw_copies' => 50, 'color_copies' => 50,
]), ['date' => '2026-10-31', 'total' => 1000, 'color' => 250, 'nb' => 750]);
$check('relevé partiel : un total sans couleur ; relevé vide : pas partiel', [$C::isPartial($r('2026-10-01', 500)), $C::isPartial($r('2026-10-01', 500, 40)), $C::isPartial($r('2026-10-01', 0))], [true, false, false]);
$check('baisse : au-delà de 100 pages et de 2 %', [$C::isDrop(1000, 950), $C::isDrop(1000, 850), $C::isDrop(100000, 98500), $C::isDrop(100000, 97000)], [false, true, false, true]);

// ── Séries d'un compteur ──────────────────────────────────────────────────────────
$check('compteur qui monte : fin − début', $C::runs($v([1000, 1100, 1250]))['pages'], 250);
$check('remise à zéro : jusqu\'à la chute, puis depuis elle', $C::runs($v([150000, 150500, 200, 900])), ['pages' => 1200, 'resets' => ['2026-10-03'], 'anomalies' => [], 'backwards' => false]);
$check('faute de frappe vers le bas, rattrapée ensuite : écartée', $C::runs($v([150000, 15000, 151000])), ['pages' => 1000, 'resets' => [], 'anomalies' => ['2026-10-02'], 'backwards' => false]);
$check('faute de frappe vers le haut : écartée', $C::runs($v([1000, 91200, 1300, 1400])), ['pages' => 400, 'resets' => [], 'anomalies' => ['2026-10-02'], 'backwards' => false]);
$check('petite baisse (bruit) : ni remise à zéro ni pages perdues', $C::runs($v([1000, 1060, 1040, 1100]))['pages'], 100);
$check('petite baisse jamais rattrapée : 0 page, signalée', $C::runs($v([1000, 960])), ['pages' => 0, 'resets' => [], 'anomalies' => [], 'backwards' => true]);
$check('deux relevés seulement, gros recul : remise à zéro, rien à compter', $C::runs($v([5000, 300]))['pages'], 0);

// ── Pages des parties d'une période ───────────────────────────────────────────────
$color = ['is_color' => true];
$m = $C::measure([$r('2026-09-30', 10000, 2000), $r('2026-10-15', 10500, 0), $r('2026-10-31', 11200, 2300)], [['2026-10-01', '2026-10-31']], $color);
$check('imprimante couleur, relevé partiel au milieu : écarté, couleur et N&B justes', [$m[0]['nb'], $m[0]['color'], $m[0]['flags'][0]['code'], $m[0]['flags'][0]['dates']], [900, 300, 'partial', ['2026-10-15']]);
$m = $C::measure([$r('2026-09-30', 10000, 2000), $r('2026-10-31', 11000, 0)], [['2026-10-01', '2026-10-31']], $color);
$check('dernier relevé partiel : 0 ce mois-ci (reporté au relevé complet suivant), jamais 1 000 en N&B', [$m[0]['nb'], $m[0]['color'], $m[0]['end']['date']], [0, 0, '2026-09-30']);
$m = $C::measure([$r('2026-09-30', 10000, 2000), $r('2026-10-31', 11000, 0)], [['2026-10-01', '2026-10-31']], $color + ['skip_partial' => false]);
$check('réglage coupé : ancienne règle (tout en N&B), mais la chute du compteur couleur reste signalée', [$m[0]['nb'], $m[0]['color'], array_column($m[0]['flags'], 'code')], [1000, 0, ['reset']]);
$m = $C::measure([$r('2026-09-30', 10000, 2000), $r('2026-10-10', 10200, 2050)], [['2026-10-01', '2026-10-31']], ['is_color' => false]);
$check('imprimante N&B : aucun relevé écarté', [$m[0]['nb'], $m[0]['color'], $m[0]['flags']], [150, 50, []]);
$m = $C::measure([$r('2026-10-05', 500), $r('2026-10-31', 800)], [['2026-10-01', '2026-10-31']]);
$check('imprimante neuve (premier relevé dans la période) : départ à ce relevé', [$m[0]['nb'], $m[0]['start']['date']], [300, '2026-10-05']);
$m = $C::measure([$r('2026-09-30', 1000), $r('2026-10-15', 1500), $r('2026-10-31', 2100)], $C::split('2026-10-01', '2026-10-31', ['2026-10-16']));
$check('période coupée le 16 : chaque partie entre les relevés qui l\'entourent, rien de compté deux fois', [[$m[0]['nb'], $m[0]['end']['date']], [$m[1]['nb'], $m[1]['start']['date']]], [[500, '2026-10-15'], [600, '2026-10-15']]);
$m = $C::measure([$r('2026-08-31', 1000)], [['2026-10-01', '2026-10-31']]);
$check('aucun relevé dans la période : 0, départ = dernier relevé connu', [$m[0]['nb'], $m[0]['readings'], $m[0]['start']['date']], [0, 0, '2026-08-31']);
$m = $C::measure([$r('2026-09-30', 150000), $r('2026-10-11', 200), $r('2026-10-31', 900)], [['2026-10-01', '2026-10-31']], ['reset_segments' => false]);
$check('remise à zéro, réglage coupé : 0 (comme avant), signalée', [$m[0]['nb'], array_column($m[0]['flags'], 'code')], [0, ['backwards']]);

// ── Saut anormal ─────────────────────────────────────────────────────────────────
$daily = $C::dailyRate($r('2026-07-05', 10000), $r('2026-10-03', 19000));
$check('rythme habituel : pages par jour entre les deux relevés', $daily, 100.0);
$check('saut : au-delà de 5 fois le rythme et de 1 000 pages', [$C::isJump(16000, $daily, 31, 5, 1000), $C::isJump(15000, $daily, 31, 5, 1000), $C::isJump(900, 0.0, 31, 5, 1000), $C::isJump(1200, 0.0, 31, 5, 1000)], [true, false, false, true]);
$check('rythme inconnu ou détection coupée : jamais un saut', [$C::isJump(999999, null, 31, 5, 1000), $C::isJump(999999, 10.0, 31, 0, 1000), $C::dailyRate($r('2026-07-05', 20000), $r('2026-10-03', 100))], [false, false, null]);

// ── Relevés à lire en entier ─────────────────────────────────────────────────────────
$check('cas courant (compteur qui monte, relevés complets) : deux relevés suffisent', $C::needsDetail($r('2026-09-30', 1000, 100), $r('2026-10-31', 2000, 200), true, false, true), false);
$check('période coupée, compteur en baisse, relevé sans couleur : tous les relevés', [
    $C::needsDetail($r('2026-09-30', 1000), $r('2026-10-31', 2000), false, true, true),
    $C::needsDetail($r('2026-09-30', 150000), $r('2026-10-31', 900), false, false, true),
    $C::needsDetail($r('2026-09-30', 1000, 100), $r('2026-10-31', 2000, 0), true, false, true),
], [true, true, true]);

// ── Client de chaque jour ────────────────────────────────────────────────────────
$check('changement le 16 : l\'ancien client jusqu\'au 15, le nouveau ensuite', $C::entityParts(2, [['date' => '2026-10-16 09:00:00', 'old' => 1, 'new' => 2]], '2026-10-01', '2026-10-31'), [
    ['2026-10-01', '2026-10-15', 1], ['2026-10-16', '2026-10-31', 2],
]);
$check('changement après la période : tout au client d\'avant', $C::entityParts(2, [['date' => '2026-11-10 14:00:00', 'old' => 1, 'new' => 2]], '2026-10-01', '2026-10-31'), [['2026-10-01', '2026-10-31', 1]]);
$check('changement le premier jour : tout au nouveau client', $C::entityParts(2, [['date' => '2026-10-01 08:00:00', 'old' => 1, 'new' => 2]], '2026-10-01', '2026-10-31'), [['2026-10-01', '2026-10-31', 2]]);
$check('aller-retour dans la période : trois parties', count($C::entityParts(1, [['date' => '2026-10-10 08:00:00', 'old' => 1, 'new' => 2], ['date' => '2026-10-20 08:00:00', 'old' => 2, 'new' => 1]], '2026-10-01', '2026-10-31')), 3);
$check('parties d\'une période', $C::split('2026-10-01', '2026-12-31', ['2026-11-01', '2026-10-01', '2027-01-01']), [['2026-10-01', '2026-10-31'], ['2026-11-01', '2026-12-31']]);

// ── Tarifs d'un contrat ──────────────────────────────────────────────────────────
$check('tarif N&B à 0 € voulu : pas remplacé par « Les deux »', $K::foldRates([['type_cout' => 'nb', 'rate' => '0'], ['type_cout' => 'both', 'rate' => '0.05']]), ['nb' => 0.0, 'color' => 0.05]);
$check('« Les deux » seul : vaut pour les deux types', $K::foldRates([['type_cout' => 'both', 'rate' => '0.02']]), ['nb' => 0.02, 'color' => 0.02]);
$rows = [
    ['type_cout' => 'nb', 'rate' => '0.01', 'date_start' => null, 'date_end' => '2026-10-31'],
    ['type_cout' => 'nb', 'rate' => '0.02', 'date_start' => '2026-11-01', 'date_end' => null],
    ['type_cout' => 'color', 'rate' => '0.10', 'date_start' => null, 'date_end' => null],
];
$check('tarifs datés : celui de chaque jour', [$K::ratesAt($rows, '2026-10-31'), $K::ratesAt($rows, '2026-11-01')], [['nb' => 0.01, 'color' => 0.1], ['nb' => 0.02, 'color' => 0.1]]);
$check('jours où les tarifs changent', [$K::rateBoundaries($rows, '2026-10-01', '2026-12-31'), $K::rateBoundaries($rows, '2026-11-01', '2026-11-30')], [['2026-11-01'], []]);
$check('remplacé avant d\'avoir servi : jamais appliqué', $K::ratesAt([['type_cout' => 'nb', 'rate' => '0.5', 'date_start' => '2026-11-01', 'date_end' => '2026-10-31']], '2026-11-01'), ['nb' => 0.0, 'color' => 0.0]);

// ── Contrat de la période ────────────────────────────────────────────────────────
$c = static fn(int $id, string $begin, int $duration, int $renewal = 0) => ['id' => $id, 'begin_date' => $begin, 'duration' => $duration, 'renewal' => $renewal];
$old = $c(1, '2025-10-15', 12);   // jusqu'au 14/10/2026
$new = $c(2, '2026-10-15', 12);   // à partir du 15/10/2026
$check('en cours, terminé, reconduction tacite', [$K::isInForce($old, '2026-10-14'), $K::isInForce($old, '2026-10-15'), $K::isInForce($c(3, '2020-01-01', 12, 1), '2026-10-15')], [true, false, true]);
$check('jours en cours dans la période', [$K::inForceSpan($old, '2026-10-01', '2026-10-31'), $K::inForceSpan($c(4, '', 12), '2026-10-01', '2026-10-31')], [['2026-10-01', '2026-10-14'], null]);
$check('contrat de la période : celui en cours le dernier jour', $K::chooseContract([$new, $old], [1 => true, 2 => true], '2026-10-01', '2026-10-31'), 2);
$check('septembre (refait en décembre) : le contrat d\'alors, pas celui d\'aujourd\'hui', $K::chooseContract([$new, $old], [1 => true, 2 => true], '2026-09-01', '2026-09-30'), 1);
$check('aucun en cours le dernier jour : le dernier en cours pendant la période', $K::chooseContract([$c(5, '2026-01-01', 1), $c(6, '2025-01-15', 21)], [], '2026-10-01', '2026-10-31'), 6);
$check('deux en cours : celui qui a des tarifs l\'emporte sur un plus récent sans tarif', $K::chooseContract([$c(7, '2026-06-01', 12), $c(8, '2026-01-01', 12)], [8 => true], '2026-10-01', '2026-10-31'), 8);
$check('aucun contrat en cours sur la période : 0', $K::chooseContract([$c(9, '2025-01-01', 6)], [9 => true], '2026-10-01', '2026-10-31'), 0);

// ── Prix du contrat au prorata ───────────────────────────────────────────────────
$check('mois entier = 1, trimestre = 3 (inchangés)', [$P::monthsInForce('2026-10-01', '2026-10-31'), $P::monthsInForce('2026-07-01', '2026-09-30')], [1.0, 3.0]);
$check('mois entamé : jours couverts / jours du mois', [$P::monthsInForce('2026-06-01', '2026-06-15'), $P::monthsInForce('2026-01-15', '2026-02-14')], [0.5, round(17 / 31 + 14 / 28, 4)]);
$check('seulement les jours où un contrat est en cours (fin le 15/06)', $P::monthsInForce('2026-06-01', '2026-06-30', [['2025-06-16', '2026-06-15']]), 0.5);
$check('deux contrats qui se chevauchent : un jour ne compte qu\'une fois', $P::monthsInForce('2026-06-01', '2026-06-30', [['2026-01-01', '2026-06-20'], ['2026-06-10', null]]), 1.0);
$check('aucun contrat en cours : 0 ; dates fausses : 0', [$P::monthsInForce('2026-06-01', '2026-06-30', []), $P::monthsInForce('x', '2026-06-30')], [0.0, 0.0]);
$check('mois écrits comme facturés', [$P::formatMonths(3.0), $P::formatMonths(0.5), $P::formatMonths(0.9667)], ['3', '0,5', '0,9667']);
$months = static fn(array ...$parts): array => PluginPrintgestionContractfee::monthsWithoutProrata(array_map(static fn(array $p): array => ['from' => $p[0], 'to' => $p[1]], $parts));
$check('sans prorata, période coupée le 16 : le mois compté une fois, dans la dernière partie qui le touche', [$months(['2026-10-01', '2026-10-15'], ['2026-10-16', '2026-10-31']), $months(['2026-10-01', '2026-11-15'], ['2026-11-16', '2026-12-31'])], [[0, 1], [1, 2]]);
$check('sans prorata, mois en cours, ou contrat fini le 15 : compté une fois', [$months(['2026-11-01', '2026-11-29']), $months(['2026-10-01', '2026-11-15'])], [[1], [2]]);

// ── Ajout et suppression de tarifs datés ────────────────────────────────────────
$row = static fn(int $id, string $type, ?string $from, ?string $to = null, int $closed_by = 0) => ['id' => $id, 'type_cout' => $type, 'rate' => '0.01', 'actif' => 1, 'date_start' => $from, 'date_end' => $to, 'closed_by' => $closed_by];
$check('« Les deux » au 01/11 : un N&B déjà prévu au 01/12 ne l\'arrête pas (la couleur resterait à 0 €)', $K::planAdd([$row(1, 'nb', null), $row(2, 'nb', '2026-12-01')], 'both', '2026-11-01'), ['close' => [1], 'end' => null]);
$check('« Les deux » au 01/11 : arrêté par un « Les deux » prévu au 01/12', $K::planAdd([$row(1, 'both', '2027-01-01'), $row(2, 'both', '2026-12-01')], 'both', '2026-11-01')['end'], '2026-11-30');
$check('N&B au 01/11 : arrêté par un « Les deux » prévu au 01/12, un tarif couleur ne l\'arrête pas', [$K::planAdd([$row(1, 'both', '2026-12-01')], 'nb', '2026-11-01')['end'], $K::planAdd([$row(1, 'color', '2026-12-01')], 'nb', '2026-11-01')['end']], ['2026-11-30', null]);
$check('N&B au 01/11 : ferme le N&B en vigueur, pas le « Les deux »', $K::planAdd([$row(1, 'nb', null), $row(2, 'both', null)], 'nb', '2026-11-01')['close'], [1]);
// N&B 0,008 (1), « Les deux » 0,007 au 01/12 qui l'arrête (2), N&B 0,006 au 01/12 (3) ; supprimer 3 ne rouvre pas 1.
$rates = [$row(1, 'nb', null, '2026-11-30', 2), $row(2, 'both', '2026-12-01')];
$check('suppression : seuls les tarifs arrêtés par celui-là reprennent', [$K::planDelete($rates, $row(3, 'nb', '2026-12-01')), $K::planDelete($rates, $row(2, 'both', '2026-12-01'))], [
    [], [1 => ['date_end' => null, 'closed_by' => 0]],
]);
$check('suppression d\'un tarif lui-même arrêté : le tarif rouvert s\'arrête là où il s\'arrêtait', $K::planDelete([$row(1, 'nb', null, '2026-10-31', 2)], $row(2, 'nb', '2026-11-01', '2026-11-30', 3)), [1 => ['date_end' => '2026-11-30', 'closed_by' => 3]]);

// ── Contrat de chaque partie ────────────────────────────────────────────────────
$cv = static fn(int $id, int $entity, int $recursive) => ['id' => $id, 'begin_date' => '2026-01-01', 'duration' => 12, 'renewal' => 0, 'entities_id' => $entity, 'is_recursive' => $recursive];
$check('contrats visibles : ceux de l\'entité et ceux d\'une parente récursifs', array_column($K::visibleFrom([$cv(1, 1, 0), $cv(2, 2, 0), $cv(3, 0, 1), $cv(4, 0, 0)], 1, [0]), 'id'), [1, 3]);
$check('début et fin d\'un contrat coupent la période', $K::contractBoundaries([$c(1, '2025-10-16', 12), $c(2, '2026-10-16', 12), $c(3, '2020-01-01', 12, 1)], '2026-10-01', '2026-10-31'), ['2026-10-16']);

// ── Relevés : vraie chute, imprimante neuve, rythme après une remise à zéro ──────────
$board = array_merge([30000, 31000], range(20000, 50000, 1500));
$runs  = $C::runs($v($board));
$check('carte d\'occasion à 20 000, vingt relevés ensuite : une remise à zéro, rien d\'écarté', [$runs['pages'], count($runs['resets']), $runs['anomalies']], [1000 + (end($board) - 20000), 1, []]);
$m = $C::measure([$r('2026-10-20', 500), $r('2026-10-31', 800)], $C::split('2026-10-01', '2026-10-31', ['2026-10-16']));
$check('imprimante neuve après une coupure : sa partie part de son premier relevé', [$m[0]['nb'], $m[1]['nb'], $m[1]['start']['date']], [0, 300, '2026-10-20']);
$m = $C::measure([$r('2026-07-15', 150000), $r('2026-08-10', 200), $r('2026-09-30', 5300), $r('2026-10-31', 8300)], [['2026-10-01', '2026-10-31']]);
$check('remise à zéro il y a deux mois : pas signalée, rythme mesuré depuis elle', [array_column($m[0]['flags'], 'code'), $m[0]['daily']], [[], 100.0]);
$m = $C::measure([$r('2026-09-29', 150000), $r('2026-09-30', 300), $r('2026-10-31', 1300)], [['2026-10-01', '2026-10-31']]);
$check('remise à zéro juste avant la période : signalée ce mois-ci', array_column($m[0]['flags'], 'code'), ['reset_before']);
$m = $C::measure([$r('2026-09-30', 1000), $r('2026-10-15', 1200), $r('2026-10-31', 91400), $r('2026-11-05', 1500)], [['2026-10-01', '2026-10-31']]);
$check('dernier relevé démenti par le suivant : écarté, la période finit au relevé juste', [$m[0]['nb'], $m[0]['end']['date'], $m[0]['confirmed']], [200, '2026-10-15', true]);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
