<?php
/**
 * Périodes du coût à la page (PluginPrintgestionPeriod), sans GLPI : mois en cours / précédent, les quatre derniers
 * trimestres (passage d'année compris), trimestre en cours borné à aujourd'hui, période libre, valeurs refusées.
 *
 * Usage : php test_periods.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
function __($text, $domain = '') { return $text; }
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }
require rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\') . '/period.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$P   = 'PluginPrintgestionPeriod';
$nov = new DateTimeImmutable('2026-11-07');
$jan = new DateTimeImmutable('2027-01-15');

$check('liste du 07/11/2026 : mois, T1 à T4 2026 (T4 en cours), période libre', $P::getChoices($nov), [
    'current' => 'Mois en cours', 'previous' => 'Mois précédent',
    'q2026-1' => 'T1 2026 (janvier – mars)', 'q2026-2' => 'T2 2026 (avril – juin)',
    'q2026-3' => 'T3 2026 (juillet – septembre)', 'q2026-4' => 'T4 2026 (en cours)',
    'custom' => 'Période libre',
]);
$check('en janvier 2027 : les trois derniers trimestres de 2026 restent proposés', array_keys($P::recentQuarters($jan)), ['q2026-2', 'q2026-3', 'q2026-4', 'q2027-1']);
$check('T3 2026 : du 1er juillet au 30 septembre', $P::boundsOf('q2026-3', $nov), ['start' => '2026-07-01', 'end' => '2026-09-30']);
$check('T1 : jusqu\'au 31 mars ; T4 2026 vu en janvier : jusqu\'au 31 décembre', [$P::boundsOf('q2026-1', $nov)['end'], $P::boundsOf('q2026-4', $jan)['end']], ['2026-03-31', '2026-12-31']);
$check('trimestre en cours : jusqu\'à aujourd\'hui', $P::boundsOf('q2026-4', $nov), ['start' => '2026-10-01', 'end' => '2026-11-07']);
$check('mois en cours et mois précédent', [$P::boundsOf('current', $nov), $P::boundsOf('previous', $nov)], [
    ['start' => '2026-11-01', 'end' => '2026-11-07'], ['start' => '2026-10-01', 'end' => '2026-10-31'],
]);
$check('mois précédent en janvier : décembre de l\'année d\'avant', $P::boundsOf('previous', $jan), ['start' => '2026-12-01', 'end' => '2026-12-31']);
$check('période prédéfinie recalculée, dates reçues ignorées', $P::resolve('q2026-2', '2020-01-01', '2020-01-02', $nov), ['q2026-2', '2026-04-01', '2026-06-30']);
$check('période libre : dates saisies gardées', $P::resolve('custom', '2026-02-10', '2026-03-05', $nov), ['custom', '2026-02-10', '2026-03-05']);
$check('période libre aux dates invalides : mois en cours', $P::resolve('custom', 'x', '2026-13', $nov), ['custom', '2026-11-01', '2026-11-07']);
$check('clé inconnue ou trimestre invalide : mois en cours', [$P::resolve('autre', null, null, $nov)[0], $P::resolve('q2026-5', null, null, $nov)[0], $P::resolve('q1999-1', null, null, $nov)[0]], ['current', 'current', 'current']);
$check('trimestre mémorisé trop ancien : gardé dans la liste et dans les dates', [isset($P::getChoices($jan, 'q2026-1')['q2026-1']), $P::getBounds($jan, 'q2026-1')['q2026-1']], [true, ['start' => '2026-01-01', 'end' => '2026-03-31']]);
$check('libellé de période de l\'export', $P::describe('2026-07-01', '2026-09-30'), 'du 01/07/2026 au 30/09/2026');
// Prix du contrat mensuel : chaque mois entamé de la période compte.
$check('mois de facturation : mois complet, mois en cours, trimestre', [$P::monthsCovered('2026-10-01', '2026-10-31'), $P::monthsCovered('2026-11-01', '2026-11-07'), $P::monthsCovered('2026-07-01', '2026-09-30')], [1, 1, 3]);
$check('mois de facturation : du 15/01 au 14/02 = 2, passage d\'année = 2, même jour = 1', [$P::monthsCovered('2026-01-15', '2026-02-14'), $P::monthsCovered('2026-12-01', '2027-01-31'), $P::monthsCovered('2026-05-05', '2026-05-05')], [2, 2, 1]);
$check('mois de facturation : fin avant début ou date invalide = 0', [$P::monthsCovered('2026-03-01', '2026-02-01'), $P::monthsCovered('x', '2026-02-01')], [0, 0]);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
