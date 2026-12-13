<?php
/**
 * Toner → livraison, règles sans base ni GLPI (audit de la 1.0.3) :
 *
 *   - estimation : cycle ouvert par le delta réglé, ou par la pose (puce figée) ; rendement couleur sans le « × 3 » ;
 *     rendement d'un autre cycle seulement sur le même compteur ; rendement du modèle pour une imprimante neuve ;
 *     l'estimation vieillit (niveau en direct, jours écoulés, relevés arrêtés) ;
 *   - toner sans pourcentage : WARNING, alertes « vide » / « presque vide » de l'imprimante, rattachées au bon
 *     emplacement ;
 *   - masquages retirés quand le problème est réglé, plus récent, ou le toner devenu critique ;
 *   - demande de recalcul servie par un calcul complet commencé après elle, jamais une demande faite pendant ;
 *   - transporteur : livraison annoncée avant le départ, retour à l'expéditeur GLS, numéros inconnus relus moins souvent ;
 *   - rendement d'un cycle mesuré sur le compteur du toner ; emplacement renommé retrouvé.
 *
 * Usage : php test_toners.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('DAY_TIMESTAMP', 86400);
define('HOUR_TIMESTAMP', 3600);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
eval('namespace Glpi\Search; interface DefaultSearchRequestInterface {}');
class CommonDBTM {}
class CommonGLPI {}
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['tonerreading', 'snmpmapping', 'printerstatus', 'alert', 'alertview', 'prioritymute', 'delivery', 'publicclient', 'publictracking', 'cartridgehistory', 'expedition'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$A   = 'PluginPrintgestionAlert';
$NOW = strtotime('2026-11-29 12:00:00');
$day = static fn(int $offset): string => date('Y-m-d 00:00:00', $NOW + $offset * 86400);
$reading = static fn(int $offset, int $level, int $bw, int $color = 0, int $suspect = 0) => [
    'reading_date' => $day($offset), 'level_percent' => $level, 'total_pages' => $bw + $color, 'bw_pages' => $bw,
    'color_pages' => $color, 'is_suspect' => $suspect,
];
$compute = static fn(int $live, array $readings, string $color, array $options = [], ?int $capacity = null, int $default = 5000)
    => $A::computeRemainingPagesBased($live, $readings, $color, $default, null, $capacity, $options + ['now' => $NOW]);

echo "── Cycle courant : delta réglé, pose ──\n";
// Hausse de 12 points : nouveau cycle avec un delta de 10, pas avec celui de 20.
$rise = [$reading(-60, 60, 1000), $reading(-40, 50, 2000), $reading(-30, 62, 2100), $reading(-2, 50, 3300)];
$check('delta 20 : la hausse de 12 points ne coupe pas le cycle (60 → 50, mesuré sur 2300 pages)', round($compute(50, $rise, 'black', ['delta' => 20])['yield_per_pct'], 1), 230.0);
$check('delta 10 (réglage detection_delta) : le cycle repart à 62 (1200 pages pour 12 points)', round($compute(50, $rise, 'black', ['delta' => 10])['yield_per_pct'], 1), 100.0);

// Puce figée à 100 % : aucune hausse, la pose confirmée fait foi.
$frozen = [$reading(-60, 100, 1000), $reading(-30, 100, 6000, 0, 1), $reading(-2, 100, 6100, 0, 1)];
$before = $compute(100, $frozen, 'black');
$after  = $compute(100, $frozen, 'black', ['installed_at' => $day(-3)]);
$check('puce figée, sans pose : pages comptées depuis le début, toner « vide »', $before['days_remaining'], 0);
$check('puce figée, pose confirmée : le cycle repart de la pose, l\'estimation aussi', $after['days_remaining'] > 30, true);
$check('puce figée : toujours « niveau figé suspect » (ni mail ni proposition)', $after['level_suspect'], true);
$fresh = $compute(85, $frozen, 'black', ['installed_at' => date('Y-m-d H:i:s', $NOW - 3600)]);
$check('pose confirmée sans relevé depuis : le niveau en direct, rien de mesuré', [$fresh['level'], $fresh['yield_source']], [85, 'default']);

echo "── Rendement couleur, compteur, modèle ──\n";
$cyan = [$reading(-40, 60, 1000, 500), $reading(-1, 59, 1500, 600)];
$check('défaut couleur : plus de « × 3 » (5 000 pages = 50 par point)', $compute(59, $cyan, 'cyan')['yield_per_pct'], 50.0);
$check('défaut couleur réglé (2 000 pages)', $compute(59, $cyan, 'cyan', ['default_color_yield' => 2000])['yield_per_pct'], 20.0);
$check('cycle précédent mesuré sur le total : jamais pour un toner couleur', $compute(59, $cyan, 'cyan', ['historical' => ['total' => 300.0]])['yield_source'], 'default');
$check('cycle précédent mesuré sur le compteur couleur : retenu', $compute(59, $cyan, 'cyan', ['historical' => ['color' => 80.0]])['yield_per_pct'], 80.0);
$mono = [$reading(-40, 60, 1000), $reading(-1, 59, 1500)];
$check('monochrome : un rendement mesuré sur le total vaut pour le noir', $compute(59, $mono, 'black', ['historical' => ['total' => 120.0]])['yield_per_pct'], 120.0);
$model = ['color' => ['yield' => 70.0, 'cycles' => 3]];
$check('imprimante neuve : rendement moyen du modèle (3 cartouches)', array_intersect_key($compute(59, $cyan, 'cyan', ['model' => $model]), array_flip(['yield_source', 'yield_per_pct', 'model_cycles'])),
    ['yield_source' => 'model', 'yield_per_pct' => 70.0, 'model_cycles' => 3]);
$check('le modèle passe avant la capacité, après l\'historique propre',
    [$compute(59, $cyan, 'cyan', ['model' => $model], 28000)['yield_source'], $compute(59, $cyan, 'cyan', ['model' => $model, 'historical' => ['color' => 90.0]], 28000)['yield_source']],
    ['model', 'historical']);
$check('base de l\'estimation gardée pour la bulle : « model:3 »', $A::estimateSourceOf($compute(59, $cyan, 'cyan', ['model' => $model])), 'model:3');

echo "── L'estimation vieillit ──\n";
$steady = [$reading(-50, 80, 1000), $reading(-10, 60, 5000)];
$at_reading = $A::computeRemainingPagesBased(60, $steady, 'black', 5000, null, null, ['now' => strtotime($day(-10)) + 3600]);
$now_calc   = $compute(60, $steady, 'black');
$check('dix jours après le relevé : dix jours de moins', $at_reading['days_remaining'] - $now_calc['days_remaining'], 10);
$check('niveau en direct plus bas et plus récent : il fait foi', $compute(40, $steady, 'black', ['live_date' => $day(-1)])['level'], 40);
$check('niveau en direct plus bas mais plus ancien que le relevé : le relevé', $compute(40, $steady, 'black', ['live_date' => $day(-20)])['level'], 60);
$stopped = [$reading(-80, 80, 1000), $reading(-40, 60, 5000)];
$late    = $compute(60, $stopped, 'black', ['seen_at' => $day(-40), 'stale_days' => 7]);
$check('relevés arrêtés depuis 40 jours : le dernier rythme connu reste (100 pages par jour)', round($late['pages_per_day']), 100.0);
$check('… et l\'alerte le dit : relevés arrêtés depuis 40 j, estimation approximative', [$late['readings_age'], $late['is_estimate']], [40, true]);
$check('inventaire récent : rien de signalé', $compute(60, $stopped, 'black', ['seen_at' => $day(-1), 'stale_days' => 7])['readings_age'], null);
// Imprimante à l'arrêt trois semaines (vacances), inventoriée chaque jour au même niveau : aucun relevé gardé depuis.
$idle = [$reading(-50, 80, 1000), $reading(-22, 60, 3800)];
$fresh_idle = $compute(60, $idle, 'black', ['seen_at' => date('Y-m-d H:i:s', $NOW - 3600), 'live_counters' => ['total_pages' => 3800, 'bw_pages' => 3800, 'color_pages' => 0]]);
$no_inventory = $compute(60, $idle, 'black');
$check('arrêtée mais inventoriée (compteur inchangé) : aucun jour perdu', $fresh_idle['days_remaining'] - $no_inventory['days_remaining'], 22);
$printed = $compute(60, $idle, 'black', ['seen_at' => date('Y-m-d H:i:s', $NOW - 3600), 'live_counters' => ['total_pages' => 4800, 'bw_pages' => 4800, 'color_pages' => 0]]);
$check('inventoriée après 1 000 pages : ces pages-là sont retirées (10 jours à 100 pages par jour)', $fresh_idle['days_remaining'] - $printed['days_remaining'], 10);
$check('sans inventaire depuis le relevé : les jours écoulés (22) sont retirés', $A::computeRemainingPagesBased(60, $idle, 'black', 5000, null, null, ['now' => strtotime($day(-22)) + 3600])['days_remaining'] - $no_inventory['days_remaining'], 22);
$check('estimation douteuse (niveau figé, relevés arrêtés) : ni mail ni proposition ; sinon : oui',
    [$A::isDoubtful(['level_suspect' => true, 'readings_age' => null]), $A::isDoubtful(['level_suspect' => false, 'readings_age' => 9]), $A::isDoubtful(['level_suspect' => false, 'readings_age' => null])],
    [true, true, false]);
$check('mail « toner bas » parti pour une partie des destinataires : noté parti (pas renvoyé chaque heure)',
    [$A::isDigestSent(['ok' => false, 'sent' => 2, 'reason' => 'failed']), $A::isDigestSent(['ok' => false, 'sent' => 0, 'reason' => 'failed']), $A::isDigestSent(['ok' => true, 'sent' => 3])],
    [true, false, true]);
$check('« Marquer posée » le jour d\'une hausse détectée : la plus ancienne (le cycle ne repart pas deux fois) ; jours différents : la plus récente',
    [$A::combineInstalls('2026-11-20 00:00:00', '2026-11-20 15:00:00'), $A::combineInstalls('2026-11-10 00:00:00', '2026-11-20 15:00:00'), $A::combineInstalls(null, '2026-11-20 15:00:00')],
    ['2026-11-20 00:00:00', '2026-11-20 15:00:00', '2026-11-20 15:00:00']);
$check('libellé de la bulle', PluginPrintgestionAlertview::describeEstimate('model:3', 40),
    'Rendement moyen du même modèle d\'imprimante (3 cartouches mesurées) — relevés arrêtés depuis 40 j');

echo "── Toner sans pourcentage ──\n";
$levels = [
    'tonerblack'   => ['type' => 'warning', 'value' => null, 'usable' => false],
    'tonercyan'    => ['type' => 'sentinel_some', 'value' => null, 'usable' => false],
    'tonermagenta' => ['type' => 'percent', 'value' => 30, 'usable' => true],
    'drumblack'    => ['type' => 'ok', 'value' => null, 'usable' => false],
];
$events = [
    ['code' => 12, 'signature' => 'A:11:2:12:0', 'label' => 'Cyan Toner : presque vide', 'description' => 'Cyan Toner'],
    ['code' => 13, 'signature' => 'A:11:3:13:0', 'label' => 'Magenta Toner : vide', 'description' => 'Magenta Toner'],
    ['code' => 1109, 'signature' => 'A:11:9:1109:0', 'label' => 'Bac de récupération plein', 'description' => ''],
    ['code' => 13, 'signature' => 'A:11:5:13:0', 'label' => 'Drum Unit : vide', 'description' => 'Black Drum'],
];
$check('WARNING : presque vide ; alerte de l\'imprimante : par couleur ; un emplacement chiffré garde son % ; bac ignoré',
    $A::slotStates($levels, $events), ['tonerblack' => 'low', 'tonercyan' => 'low', 'drumblack' => 'empty']);
$check('« Toner vide » sans couleur : le toner noir, vide (il l\'emporte sur presque vide)',
    $A::slotStates($levels, [['code' => 0, 'signature' => 'B:noToner', 'label' => 'Toner vide', 'description' => null]]),
    ['tonerblack' => 'empty']);
$check('cartouche d\'agrafes vide, bac plein, kit de fusion : jamais un toner noir',
    $A::slotStates($levels, [
        ['code' => 13, 'signature' => 'A:30:1:13:0', 'label' => 'Staple Cartridge : vide', 'description' => 'Staple Cartridge'],
        ['code' => 12, 'signature' => 'A:11:7:12:0', 'label' => 'Fuser Kit : presque vide', 'description' => 'Fuser Kit'],
        ['code' => 13, 'signature' => 'A:11:8:13:0', 'label' => 'Consommable : vide', 'description' => ''],
    ]), ['tonerblack' => 'low']);
$inconnu = static fn(string ...$names): array => array_fill_keys($names, ['type' => 'warning', 'value' => null, 'usable' => false]);
$check('WARNING du bac de récupération, des tambours, du développeur et des kits : niveau inconnu, jamais « presque vide »',
    $A::slotStates($inconnu('wastetoner', 'drumblack', 'drumcyan', 'developerblack', 'fuserkit', 'transferkit', 'maintenancekit', 'staples'), []), []);
$check('WARNING d\'un toner ou d\'une cartouche d\'encre : presque vide', $A::slotStates($inconnu('tonercyan', 'cartridgeblack', 'wastetoner'), []), ['tonercyan' => 'low', 'cartridgeblack' => 'low']);
$check('tambour en WARNING que l\'imprimante dit vide : vide', $A::slotStates($inconnu('drumblack', 'wastetoner'), [['code' => 13, 'signature' => 'A:11:6:13:0', 'label' => 'Black Drum : vide', 'description' => '']]), ['drumblack' => 'empty']);
foreach (['Trommel Schwarz' => 'drumblack', 'Photo Conductor Unit Black' => 'drumblack', 'Bildeinheit Cyan' => 'drumcyan', 'Image Unit Cyan' => 'drumcyan', 'Toner Gelb' => 'toneryellow'] as $name => $slot) {
    $check("« {$name} » vide : {$slot}", $A::matchEventSlot(['code' => 13, 'label' => $name . ' : vide', 'description' => ''], ['drumblack', 'drumcyan', 'tonerblack', 'toneryellow']), $slot);
}
$check('« Toner Collection Unit » n\'est pas un toner', $A::matchEventSlot(['code' => 13, 'label' => 'Toner Collection Unit : vide', 'description' => ''], ['tonerblack']), null);
$check('bac livré, niveau toujours inconnu : pas de pose constatée', PluginPrintgestionCartridgehistory::isStateCleared('2026-12-02', '2026-12-01', '2026-11-30', null, ['type' => 'warning', 'value' => null, 'usable' => false]), false);
$check('développeur : par sa couleur', $A::matchEventSlot(['code' => 13, 'label' => 'Cyan Developer : vide', 'description' => ''], ['developerblack', 'developercyan']), 'developercyan');
$check('développeur unique, nommé noir par l\'inventaire', $A::matchEventSlot(['code' => 13, 'label' => 'Developer : vide', 'description' => ''], ['developerblack', 'tonerblack']), 'developerblack');
$check('« Replace toner. Clean printer » : le toner, vide', $A::matchEventSlot(['code' => 13, 'label' => 'Black Toner : vide', 'description' => 'Replace toner. Clean printer'], ['tonerblack']), 'tonerblack');
$check('développeur unique sans couleur', $A::matchEventSlot(['code' => 13, 'label' => 'Developer : vide', 'description' => ''], ['developer', 'tonerblack']), 'developer');
$check('« Toner presque vide » (code 1104), libellé muet : le toner noir', $A::matchEventSlot(['code' => 1104, 'label' => 'Consommable', 'description' => ''], ['tonerblack']), 'tonerblack');
$check('toner que l\'inventaire ne remonte pas : son nom d\'inventaire, pour se commander',
    $A::slotStates([], [['code' => 1104, 'signature' => 'A:11:1:1104:0', 'label' => 'Toner presque vide', 'description' => 'Yellow Cartridge']]),
    ['toneryellow' => 'low']);
$check('niveau rangé dans la vue : marques négatives, jamais un %', [
    PluginPrintgestionAlertview::levelValueOf(['level' => null, 'level_state' => 'low']),
    PluginPrintgestionAlertview::levelValueOf(['level' => null, 'level_state' => 'empty']),
    PluginPrintgestionAlertview::levelValueOf(['level' => 35, 'level_state' => null]),
], [-1, -2, 35]);
$check('relu pour commander : aucun niveau, l\'état', [
    PluginPrintgestionAlertview::levelOf(['level_percent' => -2]), PluginPrintgestionAlertview::levelStateOf(['level_percent' => -2]),
    PluginPrintgestionAlertview::levelOf(['level_percent' => 0]), PluginPrintgestionAlertview::levelLabel(-1),
], [null, 'empty', 0, 'Presque vide (sans %)']);

echo "── Masquages ──\n";
$M     = 'PluginPrintgestionPrioritymute';
$mute  = static fn(int $id, string $kind, int $subject, ?string $until, string $created = '2026-11-20 10:00:00', ?string $status = null)
    => ['id' => $id, 'kind' => $kind, 'expeditions_id' => $subject, 'mute_until' => $until, 'date_creation' => $created, 'toner_status' => $status];
$mutes = [
    $mute(1, 'late_shipment', 10, '2026-12-20 00:00:00'),                       // problème toujours ouvert
    $mute(2, 'late_shipment', 11, '2026-12-20 00:00:00'),                       // posée depuis : plus de problème
    $mute(3, 'printer_error', 500, null),                                       // nouvelle panne après le masquage
    $mute(4, 'stale_order', 12, '2026-12-20 00:00:00', '2026-11-20 10:00:00', 'watch'), // toner devenu critique
    $mute(5, 'stale_order', 13, '2026-12-20 00:00:00', '2026-11-20 10:00:00', 'critical'), // déjà critique au masquage
    $mute(6, 'late_delivery', 14, null),                                        // définitif d'avant la règle
    $mute(7, 'probe_update', 77, null),                                         // non jugé (module coupé)
];
$problems = [
    'late_shipment|10' => '2026-11-01 09:00:00', 'printer_error|500' => '2026-11-25 08:00:00',
    'stale_order|12' => '2026-11-01 09:00:00', 'stale_order|13' => '2026-11-01 09:00:00', 'late_delivery|14' => '2026-11-10 09:00:00',
];
$check('retirés : problème réglé, problème plus récent, toner devenu critique, définitif d\'une commande ; gardés : le reste',
    $M::selectObsolete($mutes, $problems, [12 => true, 13 => true], '2026-11-29 12:00:00', true, true, ['probe_update']), [2, 3, 4, 6]);
$check('réglages éteints : rien n\'est retiré', $M::selectObsolete($mutes, $problems, [12 => true], '2026-11-29 12:00:00', false, false), []);

echo "── Demande de recalcul ──\n";
$V = 'PluginPrintgestionAlertview';
$check('demande faite avant le calcul complet : servie', $V::isRequestServedBy(1000.5, '2026-11-29 10:00:00', 999.9), true);
$check('demande faite pendant le calcul : gardée pour la tâche minute', $V::isRequestServedBy(1000.5, '2026-11-29 10:00:00', 1000.7), false);
$check('aucune demande : rien à servir', $V::isRequestServedBy(1000.5, null, 999.0), false);
$check('cache d\'avant (date seule) : servie seulement si elle date d\'une seconde antérieure',
    [$V::isRequestServedBy((float) strtotime('2026-11-29 10:00:05'), '2026-11-29 10:00:04', null), $V::isRequestServedBy((float) strtotime('2026-11-29 10:00:05') + 0.2, '2026-11-29 10:00:05', null)],
    [true, false]);

echo "── Transporteurs ──\n";
$D = 'PluginPrintgestionDelivery';
$check('livraison deux jours avant le départ (ancien numéro) : impossible', $D::isDeliveredBeforeShipped('2026-11-20 15:00:00', '2026-11-18T10:00:00+0100', 1), true);
$check('livraison la veille du départ saisi en retard : tolérée (1 jour)', $D::isDeliveredBeforeShipped('2026-11-20 15:00:00', '2026-11-19 17:00:00', 1), false);
$check('départ inconnu : rien à conclure', $D::isDeliveredBeforeShipped('', '2026-11-18 10:00:00', 1), false);
$C = 'PluginPrintgestionPublicclient';
$returned = $C::parseGls(['colis' => ['statutColis' => 'LIV'], 'evenements' => [
    ['typeEvenement' => 'LIV', 'statutEvenement' => 'LIV', 'datereference' => '2026-11-22 10:00:00.0'],
    ['typeEvenement' => 'RET', 'statutEvenement' => 'RET', 'datereference' => '2026-11-20 10:00:00.0', 'libelleEvenement' => 'Retour expéditeur'],
]], 'ABCD1234');
$check('GLS : retour à l\'expéditeur puis « livré » chez nous — jamais livré au client', $returned['status'], $C::STATUS_RETURNED);
$check('GLS : « retour à l\'expéditeur » dit par le libellé seul', $C::parseGls(['colis' => ['statutColis' => 'TRV', 'libelleStatutColis' => 'Colis en retour à l\'expéditeur'], 'evenements' => []], 'ABCD1234')['status'], $C::STATUS_RETURNED);
$check('GLS : « Retourné à l’expéditeur » (accent, apostrophe typographique)', $C::parseGls(['colis' => ['statutColis' => 'XXX'], 'evenements' => [['typeEvenement' => 'XXX', 'statutEvenement' => 'XXX', 'datereference' => '2026-11-22 10:00:00.0', 'libelleEvenement' => 'Retourné à l’expéditeur']]], 'ABCD1234')['status'], $C::STATUS_RETURNED);
$check('GLS : « retour en agence » n\'est pas un retour à l\'expéditeur', $C::parseGls(['colis' => ['statutColis' => 'REC', 'libelleStatutColis' => 'Retour en agence'], 'evenements' => []], 'ABCD1234')['status'], $C::STATUS_TRANSIT);
$check('GLS : livré sans retour, toujours livré', $C::parseGls(['colis' => ['statutColis' => 'LIV'], 'evenements' => [['typeEvenement' => 'LIV', 'statutEvenement' => 'LIV', 'datereference' => '2026-11-22 10:00:00.0']]], 'ABCD1234')['status'], $C::STATUS_DELIVERED);
$check('numéro inconnu relu de moins en moins souvent : 1, 2, 4 puis 7 jours au plus',
    array_map(['PluginPrintgestionPublictracking', 'backoffHours'], [0, 1, 2, 3, 4, 9]), [0, 24, 48, 96, 168, 168]);

echo "── Pose d'un toner sans pourcentage ──\n";
$H = 'PluginPrintgestionCartridgehistory';
$cleared = static fn(string $read, ?string $state, ?array $parsed = null) => $H::isStateCleared($read, '2026-11-20 10:00:00', '2026-11-27 12:00:00', $state, $parsed);
$H = 'PluginPrintgestionCartridgehistory';
$check('livrée, lue depuis, plus d\'état bas : posée', $cleared('2026-11-28 08:00:00', null), true);
$check('encore presque vide, ou lue avant la livraison, ou plus lue depuis deux jours : pas posée',
    [$cleared('2026-11-28 08:00:00', 'low'), $cleared('2026-11-19 08:00:00', null), $cleared('2026-11-22 08:00:00', null)], [false, false, false]);
$check('se chiffre maintenant : posée à 50 % ou plus seulement',
    [$cleared('2026-11-28 08:00:00', null, ['usable' => true, 'value' => 95]), $cleared('2026-11-28 08:00:00', null, ['usable' => true, 'value' => 8])], [true, false]);

echo "── Rendement d'un cycle, emplacement renommé ──\n";
$H = 'PluginPrintgestionCartridgehistory';
$first = ['level_percent' => 100, 'total_pages' => 10000, 'bw_pages' => 7000, 'color_pages' => 3000];
$last  = ['level_percent' => 20, 'total_pages' => 26000, 'bw_pages' => 19000, 'color_pages' => 7000];
$check('toner cyan : mesuré sur les pages couleur (4 000 pages pour 80 points)', $H::measureCycleYield($first, $last, 'cyan'), ['yield' => 50.0, 'pages' => 4000, 'counter' => 'color']);
$check('toner noir : sur les pages noires', $H::measureCycleYield($first, $last, 'black')['counter'], 'bw');
$check('compteur de départ inconnu : pas mesurable', $H::measureCycleYield(['level_percent' => 100, 'total_pages' => 0, 'bw_pages' => 0, 'color_pages' => 0], $last, 'black'), null);
$E = 'PluginPrintgestionExpedition';
$check('« Toner Noir » renommé « tonerblack » : retrouvé', $E::findReplacementSlot('Toner Noir', ['tonerblack', 'tonercyan', 'drumblack']), 'tonerblack');
$check('deux candidats ou aucun : jamais de choix au hasard',
    [$E::findReplacementSlot('Black Toner', ['tonerblack', 'Toner Black XL']), $E::findReplacementSlot('Toner Magenta', ['tonerblack'])], [null, null]);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
