<?php
/**
 * Règles sans base de données des pages du parc (1.0.4), sans GLPI :
 *   - purge par paquets (PluginPrintgestionPurge::nextStep()) : fin, paquet suivant, arrêt sur la durée, jamais de
 *     boucle sans fin ;
 *   - clés et comptes rendus rangés dans la configuration (PluginPrintgestionAgenttoken::fitList()) : nombre et taille
 *     bornés, les plus anciens oubliés d'abord, l'ordre des autres gardé ;
 *   - vues « Sondes » et « Imprimantes collectées » (PluginPrintgestionCollectview) : vue à recalculer, relais de
 *     l'écran quand la tâche minute ne passe pas.
 *
 * Usage : php test_parcpages.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('MINUTE_TIMESTAMP', 60);
define('HOUR_TIMESTAMP', 3600);
define('DAY_TIMESTAMP', 86400);
function __($text, $domain = '') { return $text; }
class CommonDBTM {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/purge.class.php';
require $inc . '/agenttoken.class.php';
require $inc . '/collectview.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};

// ── Purge par paquets ────────────────────────────────────────────────────────────────────────────
$P = 'PluginPrintgestionPurge';
$check('paquet incomplet : plus rien à lire, fini', $P::nextStep(1200, 1200, 5000, 0.4, 20.0), $P::STEP_DONE);
$check('paquet plein, effacé, dans le temps : paquet suivant', $P::nextStep(5000, 5000, 5000, 3.0, 20.0), $P::STEP_CONTINUE);
$check('paquet plein mais durée dépassée : la suite au prochain passage', $P::nextStep(5000, 5000, 5000, 20.0, 20.0), $P::STEP_BUDGET);
$check('paquet plein sans aucune écriture : arrêt, jamais de boucle sans fin', $P::nextStep(5000, 0, 5000, 1.0, 20.0), $P::STEP_STUCK);
$check('paquet en partie écrit (lignes changées entre-temps) : on continue', $P::nextStep(5000, 4990, 5000, 1.0, 20.0), $P::STEP_CONTINUE);
$check('taille de paquet nulle ramenée à 1', [$P::nextStep(0, 0, 0, 0.0, 20.0), $P::nextStep(1, 1, 0, 0.0, 20.0)], [$P::STEP_DONE, $P::STEP_CONTINUE]);
$check('journal des raccordements gardé un an', $P::RACCORDEMENT_LOG_DAYS, 365);

// ── Listes rangées dans la configuration ─────────────────────────────────────────────────────────
$T     = 'PluginPrintgestionAgenttoken';
$entry = static fn(int $i, int $pad = 0) => ['hash' => str_repeat('a', 64), 'n' => $i, 'pad' => str_repeat('x', $pad)];
$list  = array_map($entry, range(1, 130));
$fit   = $T::fitList($list, 120);
$check('au-delà de 120 : les 10 plus anciennes oubliées', [count($fit['list']), array_column($fit['dropped'], 'n')], [120, range(1, 10)]);
$check('ordre gardé, la plus récente en dernier', [$fit['list'][0]['n'], end($fit['list'])['n']], [11, 130]);
$fit = $T::fitList(array_map($entry, range(1, 5)), 120);
$check('liste courte : rien d\'oublié', [count($fit['list']), $fit['dropped']], [5, []]);

// 200 comptes rendus de 600 octets : bien plus que 60 Ko une fois encodés.
$big = array_map(static fn(int $i) => $entry($i, 600), range(1, 200));
$fit = $T::fitList($big, 200);
$check('taille bornée : sous 60 000 octets encodés', $T::encodedSize($fit['list']) <= $T::MAX_VALUE_BYTES, true);
$check('taille bornée : au plus juste (une entrée de plus dépasserait)', $T::encodedSize(array_merge([end($fit['dropped'])], $fit['list'])) > $T::MAX_VALUE_BYTES, true);
$check('taille bornée : les plus anciennes oubliées, la plus récente gardée', [
    $fit['dropped'][0]['n'], end($fit['list'])['n'], count($fit['list']) + count($fit['dropped']),
], [1, 200, 200]);
$check('le calcul de taille suit l\'encodage réel', $T::encodedSize($fit['list']), strlen(base64_encode(json_encode($fit['list']))));
$fit = $T::fitList([$entry(1, 70000)], 120);
$check('une entrée seule trop longue : rien de gardé (l\'appelant refuse)', [count($fit['list']), count($fit['dropped'])], [0, 1]);
$check('marge sous le champ TEXT de glpi_configs', $T::MAX_VALUE_BYTES < $T::FIELD_BYTES, true);

// ── Vues Sondes et Imprimantes collectées ────────────────────────────────────────────────────────
$C   = 'PluginPrintgestionCollectview';
$now = strtotime('2026-12-21 10:00:00');
$check('vue jamais calculée : à recalculer', $C::isStale(null, $now), true);
$check('vue d\'il y a une heure : gardée (la tâche horaire la refait)', $C::isStale('2026-12-21 09:00:00', $now), false);
$check('vue d\'il y a une heure et demie : à recalculer', $C::isStale('2026-12-21 08:30:00', $now), true);
$check('date illisible : à recalculer', $C::isStale('n\'importe quoi', $now), true);
$check('pas de demande : pas de relais', $C::isRelayDue(null, null, $now), false);
$check('demande récente : la tâche minute a encore le temps', $C::isRelayDue('2026-12-21 09:59:30', null, $now), false);
$check('demande non prise depuis 90 s : l\'écran relaie', $C::isRelayDue('2026-12-21 09:58:30', null, $now), true);
$check('calcul déjà en cours : pas de relais', $C::isRelayDue('2026-12-21 09:50:00', '2026-12-21 09:50:00', $now), false);
$check('relais avant l\'avertissement de retard', $C::RELAY_AFTER_SECONDS < $C::REQUEST_LATE_SECONDS, true);

echo $failures === 0 ? "Tout est bon.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
