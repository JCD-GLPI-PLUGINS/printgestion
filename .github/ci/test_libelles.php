<?php
/**
 * Ce que l'utilisateur lit, sans GLPI (base simulée : fakeglpi.php) :
 *
 *   - noms lisibles des emplacements (« Toner noir » pour tonerblack), partout où un toner est affiché ;
 *   - libellé d'une cartouche : nom et référence, sans répéter une référence déjà dans le nom ;
 *   - tarifs et montants : « 0,008 € » (sans zéros inutiles), « 1 332,54 € » ;
 *   - imprimante suivie à la main : « muette » seulement après 35 jours sans relevé, pas après le délai des sondes.
 *
 * Usage : php test_libelles.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('FAKE_REAL_SNMP', true);
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
fake_load_plugin($inc);
if (!class_exists('CommonGLPI')) {
    class CommonGLPI {}
}
require_once $inc . '/snmpmapping.class.php';
require_once $inc . '/manualreading.class.php';
require_once $inc . '/billing.class.php';
require_once $inc . '/collect.class.php';

$FAILURES = 0;
$check    = fake_check();
$M        = 'PluginPrintgestionManualreading';

echo "── Noms lisibles des emplacements ──\n";
$check('toners des quatre couleurs', array_map([$M, 'labelFor'], ['tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow']),
    ['Toner noir', 'Toner cyan', 'Toner magenta', 'Toner jaune']);
$check('tambours et kits', array_map([$M, 'labelFor'], ['drumblack', 'wastetoner', 'fuserkit', 'maintenancekit']),
    ['Tambour noir', 'Bac de récupération', 'Four', 'Kit de maintenance']);
$check('emplacement inconnu : laissé tel quel', $M::labelFor('autrechose'), 'autrechose');

echo "── Libellé d'une cartouche ──\n";
$D = 'PluginPrintgestionDemande';
$check('nom et référence', $D::cartridgeLabel('Toner noir C-EXV 54', 'C-EXV54BK'), 'Toner noir C-EXV 54 (C-EXV54BK)');
$check('référence déjà dans le nom : pas répétée', $D::cartridgeLabel('Toner noir TK-8345K', 'TK-8345K'), 'Toner noir TK-8345K');
$check('sans nom : la référence', $D::cartridgeLabel('', 'REF-1'), 'REF-1');

echo "── Tarifs et montants ──\n";
$B = 'PluginPrintgestionBilling';
$check('tarifs : 2 à 6 décimales, sans zéros inutiles', array_map([$B, 'formatRate'], [0.008, 0.065, 0.0065, 0.01, 1.5]),
    ['0,008 €', '0,065 €', '0,0065 €', '0,01 €', '1,50 €']);
$check('montants : 2 décimales, espace des milliers', array_map([$B, 'formatMoney'], [1332.54, 551.4, 0.0]),
    ['1 332,54 €', '551,40 €', '0,00 €']);

echo "── Imprimante suivie à la main ──\n";
$C   = 'PluginPrintgestionCollect';
$now = strtotime('2026-11-08 10:00:00');
$sonde_cutoff = date('Y-m-d H:i:s', $now - 3 * DAY_TIMESTAMP);
$cutoff = $C::getManualCutoff($sonde_cutoff, $now);
$check('limite : 35 jours avant maintenant', $cutoff, '2026-10-04 10:00:00');
$check('relevé manuel il y a 7 jours : collecte normale', $C::getState('2026-11-01 09:00:00', true, $cutoff), $C::STATE_OK);
$check('relevé manuel il y a 40 jours : muette', $C::getState('2026-09-29 09:00:00', true, $cutoff), $C::STATE_STALE);
$check('entité relevée moins souvent (60 jours) : sa limite, plus ancienne, est gardée',
    $C::getManualCutoff(date('Y-m-d H:i:s', $now - 60 * DAY_TIMESTAMP), $now), '2026-09-09 10:00:00');

echo $FAILURES === 0 ? "Tous les tests passent.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
