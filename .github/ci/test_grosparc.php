<?php
/**
 * Gros parc (2 500 imprimantes, 300 sondes, passages toutes les 30 minutes), sans GLPI ni base : les décisions du
 * serveur qui évitent les orages.
 *   - couverture des sondes : copie servie, recalculée ou calculée ; copie gardée ou non après un calcul ;
 *   - contrôle du schéma : repère à jour, à revérifier ou absent ;
 *   - journal : une ligne par clé et par période, une ligne par vague de relevés ;
 *   - journal d'inventaire réseau de GLPI Inventory : lignes reconnues sans LIKE, inventaires fusionnés ;
 *   - tâches GLPI Inventory sans aucune cible : repoussées après deux constats, de deux heures au plus ;
 *   - installeurs : pas de rattrapage de journée (sauf sonde en retard de vérification), quota par tranche de dix
 *     minutes ;
 *   - relevé d'état : imprimante non essayée (budget de temps) reconnue ;
 *   - panne du cron : délai de grâce, seuil décalé ; notifications groupées par entité, résumé au-delà de dix quand une
 *     notification couvre l'entité commune, un mail par entité sinon.
 *
 * Usage : php test_grosparc.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('MINUTE_TIMESTAMP', 60);
define('HOUR_TIMESTAMP', 3600);
define('DAY_TIMESTAMP', 86400);
define('WEEK_TIMESTAMP', 604800);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
class CommonGLPI {}
class CommonDBTM extends CommonGLPI {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/logger.class.php';
require $inc . '/agentalert.class.php';
require $inc . '/schema.class.php';
require $inc . '/collect.class.php';
require $inc . '/collectfrequency.class.php';
require $inc . '/agentdeploy.class.php';
require $inc . '/printerstatus.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};

$now = 1766300000;

// ── Couverture des sondes ────────────────────────────────────────────────────────────────────────
$A     = 'PluginPrintgestionAgentalert';
$entry = static fn(int $age, string $generation = 'g1') => ['generation' => $generation, 'coverage' => [12 => [5 => true]], 'computed_at' => $now - $age];
$check('aucune copie : calcul (un seul, les autres attendent)', [$A::coverageDecision(null, 'g1', $now, false), $A::coverageDecision(null, 'g1', $now, true)], ['compute', 'compute']);
$check('copie de 5 min : servie à la sonde comme à l\'écran', [$A::coverageDecision($entry(300), 'g1', $now, false), $A::coverageDecision($entry(300), 'g1', $now, true)], ['serve', 'serve']);
$check('copie de 15 min (tâche en retard) : encore servie, sans calcul pendant la vague', $A::coverageDecision($entry(900), 'g1', $now, false), 'serve');
$check('copie de plus de 20 min : recalculée si personne ne le fait (filet quand le cron est arrêté)', [$A::coverageDecision($entry(1200), 'g1', $now, false), $A::coverageDecision($entry(5000), 'g1', $now, true)], ['refresh', 'refresh']);
$check('copie invalidée : servie à la sonde, recalculée pour l\'écran du technicien', [$A::coverageDecision($entry(60, 'g0'), 'g1', $now, false), $A::coverageDecision($entry(60, 'g0'), 'g1', $now, true)], ['serve', 'refresh']);
$check('copie de l\'ancien format (sans date) : très ancienne, recalculée', $A::coverageDecision(['generation' => 'g1', 'coverage' => [], 'computed_at' => 0], 'g1', $now, false), 'refresh');
$check('copie datée dans le futur (horloge reculée) : recalculée', $A::coverageDecision($entry(-3600), 'g1', $now, false), 'refresh');
$check('calcul gardé : aucune copie, ou copie plus ancienne de la même génération', [
    $A::shouldStoreCoverage(null, 'g1', 'g1', $now),
    $A::shouldStoreCoverage($entry(600), 'g1', 'g1', $now),
], [true, true]);
$check('calcul jeté : une copie commencée après lui est déjà gardée', $A::shouldStoreCoverage($entry(-10), 'g1', 'g1', $now), false);
$check('calcul invalidé pendant qu\'il tournait : gardé comme copie périmée, sauf sur une copie à jour', [
    $A::shouldStoreCoverage($entry(600, 'g0'), 'g1', 'g0', $now),
    $A::shouldStoreCoverage($entry(600, 'g1'), 'g1', 'g0', $now),
], [true, false]);

// ── Contrôle du schéma ───────────────────────────────────────────────────────────────────────────
$S = 'PluginPrintgestionSchema';
$check('repère du schéma : ancien format (1) à jour, rien = absent', [$S::lateMarkerState(1, $now), $S::lateMarkerState(null, $now), $S::lateMarkerState('x', $now)], ['fresh', 'absent', 'absent']);
$check('repère du schéma : à jour avant sa date, à revérifier après', [
    $S::lateMarkerState(['checked' => $now - DAY_TIMESTAMP, 'next' => $now + 3600], $now),
    $S::lateMarkerState(['checked' => $now - 8 * DAY_TIMESTAMP, 'next' => $now - 1], $now),
], ['fresh', 'stale']);
$check('repère du schéma : horloge reculée de plus d\'un jour, revérifié', $S::lateMarkerState(['checked' => $now + 2 * DAY_TIMESTAMP, 'next' => $now + 9 * DAY_TIMESTAMP], $now), 'stale');
$check('contrôle du schéma : une reprise nouvelle change la clé (jouée tout de suite)', in_array('grouped_probe_templates', $S::LATE_DATA_STEPS, true), true);

// ── Journal : lignes limitées, vagues ────────────────────────────────────────────────────────────
$L = 'PluginPrintgestionLogger';
$first = $L::throttleDecision(null, $now, 3600);
$check('ligne limitée : la première est écrite', [$first['write'], $first['suppressed']], [true, 0]);
$second = $L::throttleDecision($first['state'], $now + 60, 3600);
$third  = $L::throttleDecision($second['state'], $now + 120, 3600);
$check('ligne limitée : les suivantes de l\'heure sont comptées, pas écrites', [$second['write'], $third['write'], $third['state']['count']], [false, false, 2]);
$after = $L::throttleDecision($third['state'], $now + 3600, 3600);
$check('ligne limitée : l\'heure passée, écrite avec le nombre de lignes tues', [$after['write'], $after['suppressed'], $after['since'], $after['state']], [true, 2, $now, ['since' => $now + 3600, 'count' => 0]]);
$check('ligne limitée : horloge reculée, écrite', $L::throttleDecision(['since' => $now, 'count' => 4], $now - 10, 3600)['write'], true);
$window = $L::waveWindow($now);
$check('vague : début de la demi-heure', [$window % 1800, $window <= $now, $now - $window < 1800], [0, true, true]);
$add  = static fn(int $read, int $total, int $seconds, string $pc, int $skipped = 0) => ['posts' => 1, 'printers' => $total, 'read' => $read, 'refused' => 0, 'skipped' => $skipped, 'partial' => $read < $total ? 1 : 0, 'slowest' => $seconds, 'slowest_name' => $pc];
$wave = $L::mergeWave(null, $window, $add(8, 8, 40, 'PC-MAIRIEEXEMPLE'));
$wave = $L::mergeWave($wave['wave'], $window, $add(95, 100, 900, 'PC-CABINETDEMO', 5));
$check('vague : relevés additionnés, le plus long retenu', [$wave['flush'], $wave['wave']['posts'], $wave['wave']['read'], $wave['wave']['printers'], $wave['wave']['skipped'], $wave['wave']['partial'], $wave['wave']['slowest_name']],
    [null, 2, 103, 108, 5, 1, 'PC-CABINETDEMO']);
$next = $L::mergeWave($wave['wave'], $window + 1800, $add(3, 3, 10, 'PC-ECOLEDEMO'));
$check('vague : la demi-heure change, l\'ancienne est rendue pour être écrite', [$next['flush']['posts'] ?? null, $next['wave']['posts'], $next['wave']['window']], [2, 1, $window + 1800]);
$check('vague : une ligne lisible', str_contains($L::formatWave($wave['wave']), '2 sonde(s), 103 imprimante(s) lue(s) sur 108, 5 non lue(s) faute de temps ; 1 relevé(s) incomplet(s) ; le plus long : PC-CABINETDEMO, 900 s'), true);

// ── Journal d'inventaire réseau de GLPI Inventory ────────────────────────────────────────────────
$C = 'PluginPrintgestionCollect';
$check('ligne d\'inventaire réussi reconnue (texte en français ou en anglais)', [
    $C::parseNetworkRunComment('[==detail==] ==updatetheitem== Imprimante [[Printer::42]]'),
    $C::parseNetworkRunComment('[==detail==] ==updatetheitem== Printer [[Printer::7]]'),
], [[42], [7]]);
$check('autres lignes ignorées : début, refus, erreur, équipement réseau', [
    $C::parseNetworkRunComment('==inventorystarted=='),
    $C::parseNetworkRunComment('==importdenied== [type]: PRINTER'),
    $C::parseNetworkRunComment('[==detail==] Timeout [[Printer::42]]'),
    $C::parseNetworkRunComment('[==detail==] ==updatetheitem== Switch [[NetworkEquipment::3]]'),
], [[], [], [], []]);
$runs = $C::mergeNetworkRuns(['5' => ['date' => '2026-12-20 10:00:00', 'agents_id' => 1]], [
    5 => ['date' => '2026-12-21 09:00:00', 'agents_id' => 2],
    6 => ['date' => '2026-12-21 09:05:00', 'agents_id' => 2],
]);
$check('inventaires fusionnés : le plus récent l\'emporte, imprimante nouvelle ajoutée', [$runs[5], $runs[6]], [['date' => '2026-12-21 09:00:00', 'agents_id' => 2], ['date' => '2026-12-21 09:05:00', 'agents_id' => 2]]);
$check('inventaires fusionnés : une date plus ancienne ne remplace rien, à date égale la ligne lue en dernier', [
    $C::mergeNetworkRuns($runs, [5 => ['date' => '2026-12-01 00:00:00', 'agents_id' => 9]])[5]['agents_id'],
    $C::mergeNetworkRuns($runs, [5 => ['date' => '2026-12-21 09:00:00', 'agents_id' => 3]])[5]['agents_id'],
], [2, 3]);

// ── Tâches GLPI Inventory sans aucune cible ──────────────────────────────────────────────────────
$F = 'PluginPrintgestionCollectfrequency';
$check('tâche due avec des travaux préparés : rien à faire', $F::idleDecision(true, null, null, $now, $now)['action'], 'none');
$check('tâche due sans rien de préparé, premier constat : observée', $F::idleDecision(false, null, null, $now, $now), ['action' => 'watch', 'since' => $now]);
$memo = ['since' => $now - 900, 'until' => null];
$check('second constat 15 min après, planificateur passé entre les deux : repoussée', $F::idleDecision(false, null, $memo, $now - 60, $now), ['action' => 'defer', 'since' => $now - 900]);
$check('second constat trop tôt, ou planificateur pas repassé : encore observée', [
    $F::idleDecision(false, null, ['since' => $now - 300, 'until' => null], $now - 60, $now)['action'],
    $F::idleDecision(false, null, $memo, $now - 1000, $now)['action'],
    $F::idleDecision(false, null, $memo, null, $now)['action'],
], ['watch', 'watch', 'watch']);
$check('relevé rendu depuis le premier constat : observation reprise', $F::idleDecision(false, $now - 300, $memo, $now - 60, $now), ['action' => 'watch', 'since' => $now]);
$check('report échu (date posée passée) : observation reprise', $F::idleDecision(false, null, ['since' => $now - DAY_TIMESTAMP, 'until' => '2026-12-20 10:00:00'], $now - 60, $now), ['action' => 'watch', 'since' => $now]);

// ── Relevé demandé à la main : gardé jusqu'à ce que la sonde l'ait rendu ─────────────────────────
$check('demandé, préparé, la sonde n\'a pas encore appelé (17 h 45 → 18 h 39) : aucune date de début, même avec un relevé du matin', [
    $F::askedDecision($now - 60, $now - 6 * 3600, true, $now), $F::askedDecision($now - 54 * 60, $now - 6 * 3600, true, $now), $F::askedDecision($now - 23 * 3600, null, true, $now),
], ['keep', 'keep', 'keep']);
$check('rendu depuis la demande : la fréquence reprend', [$F::askedDecision($now - 3600, $now - 60, false, $now), $F::askedDecision($now - 3600, $now - 3600, true, $now)], ['drop', 'drop']);
$check('demandé à l\'instant, le planificateur n\'a encore rien préparé : gardé dix minutes', [$F::askedDecision($now - 599, null, false, $now), $F::askedDecision($now - 600, null, false, $now)], ['keep', 'drop']);
$check('sonde jamais revenue en deux jours : la fréquence reprend', [$F::askedDecision($now - 2 * DAY_TIMESTAMP + 1, null, true, $now), $F::askedDecision($now - 2 * DAY_TIMESTAMP, null, true, $now)], ['keep', 'drop']);
$check('agents appelés tous les trois jours : la demande tient deux contacts', $F::askedDecision($now - 5 * DAY_TIMESTAMP, null, true, $now, 6 * DAY_TIMESTAMP), 'keep');
$check('horloge reculée depuis la demande : oubliée', $F::askedDecision($now + DAY_TIMESTAMP, null, true, $now), 'drop');
$check('report d\'une tâche sans cible : une période de la fréquence, deux heures au plus (plage peuplée ensuite relevée vite)', [
    $F::idleDeferral(1),
    $F::idleDeferral(0),
    $F::idleDeferral(24),
    $F::idleDeferral(24 * 365),
], [HOUR_TIMESTAMP, HOUR_TIMESTAMP, 2 * HOUR_TIMESTAMP, 2 * HOUR_TIMESTAMP]);

// ── Installeurs remis aux sondes ─────────────────────────────────────────────────────────────────
$D = 'PluginPrintgestionAgentdeploy';
$check('nuit (3 h serveur), tranche pas pleine : remis', $D::installerSlotDecision(3, 0, false, null), 'ok');
$check('rattrapage de journée (10 h serveur) : gardé pour la nuit', $D::installerSlotDecision(10, 0, false, null), 'day');
$check('tranche pleine (20 déjà remis) : gardé pour un passage suivant', [$D::installerSlotDecision(3, 19, false, null), $D::installerSlotDecision(3, 20, false, null)], ['ok', 'quota']);
$check('« Mettre à jour maintenant » : à toute heure, même tranche pleine', [$D::installerSlotDecision(14, 0, true, null), $D::installerSlotDecision(3, 50, true, true)], ['ok', 'ok']);
$check('rattrapage dit par le PC (catchup 1) : la nuit du serveur, remis ; de jour, gardé pour la nuit', [
    $D::installerSlotDecision(3, 0, false, true),
    $D::installerSlotDecision(10, 0, false, true),
], ['ok', 'day']);
$check('vraie nuit dite par le PC (autre fuseau) : remise, même de jour au serveur', $D::installerSlotDecision(10, 0, false, false), 'ok');
$check('sonde en retard de vérification (PC éteint toutes les nuits) : rattrapage de jour remis, quota compris', [
    $D::installerSlotDecision(10, 0, false, true, true),
    $D::installerSlotDecision(10, 0, false, null, true),
    $D::installerSlotDecision(10, 20, false, true, true),
], ['ok', 'ok', 'quota']);
$check('retard de vérification : jamais vérifiée, plus de 2 jours ; pas une seule nuit manquée', [
    $D::isCheckOverdue(null, $now),
    $D::isCheckOverdue('', $now),
    $D::isCheckOverdue(date('Y-m-d H:i:s', $now - 2 * DAY_TIMESTAMP - 60), $now),
    $D::isCheckOverdue(date('Y-m-d H:i:s', $now - 26 * HOUR_TIMESTAMP), $now),
    $D::isCheckOverdue(date('Y-m-d H:i:s', $now - 3600), $now),
], [true, true, true, false, false]);

// ── Relevé d'état : imprimante non essayée ───────────────────────────────────────────────────────
$P = 'PluginPrintgestionPrinterstatus';
$check('budget de temps dépassé (script 3) ou drapeau « skipped » : non essayée', [
    $P::isSkippedReading(['id' => 4, 'ok' => false, 'error' => 'temps du releve depasse, imprimante non lue']),
    $P::isSkippedReading(['id' => 4, 'ok' => false, 'skipped' => true]),
], [true, true]);
$check('imprimante essayée sans réponse, ou lue : pas « non essayée »', [
    $P::isSkippedReading(['id' => 4, 'ok' => false, 'error' => 'pas de reponse SNMP']),
    $P::isSkippedReading(['id' => 4, 'ok' => true, 'skipped' => true]),
], [false, false]);

// ── Panne du cron ────────────────────────────────────────────────────────────────────────────────
$start  = $now - 3 * DAY_TIMESTAMP;
$outage = $A::mergeOutage(null, $start, $now, $A::CRON_GRACE);
$check('panne notée : début, reprise, temps perdu', $outage, ['start' => $start, 'end' => $now, 'lost' => 3 * DAY_TIMESTAMP, 'first' => $now]);
$check('délai de grâce : un contact des agents + 2 h après la reprise, 24 h au moins', [$A::graceUntil($outage, 12) - $now, $A::graceUntil($outage, 24) - $now, $A::graceUntil($outage, 48) - $now], [DAY_TIMESTAMP, 26 * HOUR_TIMESTAMP, 50 * HOUR_TIMESTAMP]);
$again = $A::mergeOutage($outage, $now + 2 * HOUR_TIMESTAMP, $now + 4 * HOUR_TIMESTAMP, $A::CRON_GRACE);
$check('nouvelle panne pendant le délai de grâce : même épisode, temps perdu additionné', $again, ['start' => $start, 'end' => $now + 4 * HOUR_TIMESTAMP, 'lost' => 3 * DAY_TIMESTAMP + 2 * HOUR_TIMESTAMP, 'first' => $now]);
$check('panne bien plus tard : nouvel épisode', $A::mergeOutage($outage, $now + 10 * DAY_TIMESTAMP, $now + 10 * DAY_TIMESTAMP + 7200, $A::CRON_GRACE)['lost'], 7200);
// Cron coupé $stop secondes chaque nuit pendant 60 jours : combien de contrôles de 8 h peuvent encore ouvrir une alerte ?
$open_days = static function (int $stop, int $every = 1, ?int $big_at = null) use ($A): array {
    $midnight = 1767225600;
    $outage   = null;
    $open     = [];
    for ($day = 0; $day < 60; $day++) {
        $base = $midnight + $day * DAY_TIMESTAMP;
        $long = $big_at === $day ? 2 * DAY_TIMESTAMP : 0;
        if ($stop + $long >= $A::CRON_GAP && ($day % $every === 0 || $long > 0)) {
            $outage = $A::mergeOutage($outage, $base - $long, $base + $stop, $A::CRON_GRACE);
        }
        if ($outage === null || $A::graceUntil($outage, 24) <= $base + 8 * HOUR_TIMESTAMP) {
            $open[] = $day;
        }
    }
    return $open;
};
$check('arrêt de 65 min chaque nuit, ou une nuit sur deux : aucune alerte retenue', [count($open_days(3900)), count($open_days(3900, 2))], [60, 60]);
$check('cron coupé 7 h 30 chaque nuit : alertes retenues les premiers jours seulement', [count($open_days(7 * HOUR_TIMESTAMP + 1800)) >= 55, count($open_days(7 * HOUR_TIMESTAMP + 1800)) < 60], [true, true]);
$check('vraie panne de deux jours après un mois d\'arrêts de nuit : délai de grâce ce jour-là', [in_array(30, $open_days(3900, 1, 30), true), in_array(40, $open_days(3900, 1, 30), true)], [false, true]);
$check('arrêt de 5 h : seulement décompté, pas de délai de grâce', $A::graceUntil($A::mergeOutage(null, $now - 5 * HOUR_TIMESTAMP, $now, $A::CRON_GRACE), 24), $now);
$check('panne notée par une version précédente (sans « first ») : même délai', $A::graceUntil(['start' => $start, 'end' => $now, 'lost' => 3 * DAY_TIMESTAMP], 24), $now + 26 * HOUR_TIMESTAMP);

$later  = $now + 2 * DAY_TIMESTAMP;
$cutoff = $later - 3 * DAY_TIMESTAMP;
$check('seuil « muette » décalé du temps de panne compris dans la fenêtre', $A::shiftCutoff($cutoff, $outage, $later), $cutoff - ($now - $cutoff));
$check('panne hors de la fenêtre, ou aucune panne : seuil inchangé', [$A::shiftCutoff($now + 5 * DAY_TIMESTAMP, $outage, $now + 8 * DAY_TIMESTAMP), $A::shiftCutoff($cutoff, null, $later)], [$now + 5 * DAY_TIMESTAMP, $cutoff]);

// ── Notifications groupées ───────────────────────────────────────────────────────────────────────
$plan = $A::planNotifications(['agent_silent' => [3 => [10, 11], 4 => [12]], 'probe_error' => [3 => []]], 10);
$check('sondes muettes groupées par entité ; groupe vide ignoré', $plan, [
    ['type' => 'agent_silent', 'ids' => [10, 11], 'entities' => [3], 'summary' => false],
    ['type' => 'agent_silent', 'ids' => [12], 'entities' => [4], 'summary' => false],
]);
$many = [];
for ($e = 1; $e <= 11; $e++) {
    $many[$e] = [100 + $e];
}
$summary = $A::planNotifications(['printer_silent' => $many], 10);
$check('plus de dix entités dans le même passage : un seul résumé', [count($summary), $summary[0]['summary'], count($summary[0]['ids']), count($summary[0]['entities'])], [1, true, 11, 11]);
$check('dix entités : encore un mail par entité', count($A::planNotifications(['printer_silent' => array_slice($many, 0, 10, true)], 10)), 10);
$asked   = [];
$covered = $A::planNotifications(['printer_silent' => $many], 10, static function (string $type, array $entities) use (&$asked): ?int {
    $asked[] = [$type, count($entities)];
    return 2;
});
$check('résumé : adressé à l\'entité commune quand une notification la couvre', [count($covered), $covered[0]['summary'], $covered[0]['entities_id'], $asked], [1, true, 2, [['printer_silent', 11]]]);
$uncovered = $A::planNotifications(['printer_silent' => $many], 10, static fn(string $type, array $entities): ?int => null);
$check('aucune notification pour l\'entité commune (posée seulement sur les sous-entités) : un mail par entité, aucune alerte perdue', [
    count($uncovered),
    array_values(array_unique(array_map(static fn(array $g) => $g['summary'], $uncovered))),
    array_merge(...array_map(static fn(array $g) => $g['ids'], $uncovered)),
], [11, [false], range(101, 111)]);
$check('sous le seuil : l\'entité commune n\'est pas cherchée', [
    count($A::planNotifications(['printer_silent' => array_slice($many, 0, 10, true)], 10, static function () use (&$asked): ?int { $asked[] = 'cherchée'; return 0; })),
    count($asked),
], [10, 1]);
$check('entité commune la plus basse', [
    $A::commonEntity([5 => [0, 2, 5], 6 => [0, 2, 6]], [0 => 1, 2 => 2, 5 => 3, 6 => 3]),
    $A::commonEntity([5 => [0, 2, 5], 9 => [0, 9]], [0 => 1, 2 => 2, 5 => 3, 9 => 2]),
    $A::commonEntity([7 => [0, 2, 7]], [0 => 1, 2 => 2, 7 => 3]),
    $A::commonEntity([], []),
], [2, 0, 7, 0]);

echo $failures === 0 ? "\nTous les contrôles passent.\n" : "\n$failures contrôle(s) en échec.\n";
exit($failures === 0 ? 0 : 1);
