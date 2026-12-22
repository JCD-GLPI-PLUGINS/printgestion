<?php
/**
 * Clé et journal des sondes (1.0.4), sans GLPI : nom court d'un PC (rattachement de la clé à son agent), jamais un
 * homonyme (deviceid comparé, pas de recherche dans les sous-entités depuis la racine), texte envoyé au journal du PC,
 * journal rapatrié montré du plus récent au plus ancien, révision du script de sonde.
 *
 * Usage : php test_sonde.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('DAY_TIMESTAMP', 86400);
define('HOUR_TIMESTAMP', 3600);
define('MINUTE_TIMESTAMP', 60);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }

class CommonDBTM {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
define('PLUGIN_PRINTGESTION_DIR', dirname($inc));
require $inc . '/probekey.class.php';
require $inc . '/probecommand.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$K = 'PluginPrintgestionProbekey';
$C = 'PluginPrintgestionProbecommand';

// ── Nom court : ce qui rattache une clé à son agent ───────────────────────────
$check('deviceid de GLPI Agent : date retirée', $K::shortName('PC-ACCUEIL-2026-12-21-12-45-32'), 'pc-accueil');
$check('nom complet : domaine retiré, minuscules', $K::shortName('PC-COMPTA.mairieexemple.local'), 'pc-compta');
$check('plus de 15 caractères : tronqué comme COMPUTERNAME', $K::shortName('POSTE-ACCUEIL-MAIRIEEXEMPLE'), 'poste-accueil-m');
$check('le nom court du script et le nom long de l\'agent concordent',
    $K::shortName('POSTE-ACCUEIL-M') === $K::shortName('POSTE-ACCUEIL-MAIRIEEXEMPLE-2026-01-05-08-00-00'), true);
$check('nom vide', $K::shortName('  '), '');
$check('nom enregistré : sans guillemets, barres inverses ni retour à la ligne, comme dans sonde.cfg ; octets mal formés lisibles', [
    $K::normalizeComputer(" Mac \"Accueil\"\\\r\n"), mb_check_encoding($K::normalizeComputer("PC-\xE9TE"), 'UTF-8'), mb_strlen($K::normalizeComputer(str_repeat('é', 300))),
], ['Mac Accueil', true, 255]);
$check('nom avec guillemets : le même nom court dans GLPI et sur le PC', $K::shortName('Mac "Accueil"'), $K::shortName('Mac Accueil'));
$check('noms de l\'agent : nom, deviceid, ordinateur, sans doublon ni vide',
    $K::agentShortNames(['name' => 'PC-ACCUEIL-2026-12-21-12-45-32', 'deviceid' => 'PC-ACCUEIL-2026-12-21-12-45-32'], 'pc-accueil.cabinetdemo.lan'),
    ['pc-accueil']);
$check('noms de l\'agent : ordinateur renommé depuis', $K::agentShortNames(['name' => 'ANCIEN-PC', 'deviceid' => ''], 'NOUVEAU-PC'),
    ['ancien-pc', 'nouveau-pc']);

// ── Rattachement d'une clé à son agent : jamais un homonyme ───────────────────
$check('même PC : deviceid égal, casse indifférente', $K::sameDevice('PC-ACCUEIL-2026-12-21-12-45-32', 'pc-accueil-2026-12-21-12-45-32'), true);
$check('pas le même PC : deviceid différent, ou l\'un des deux inconnu', [
    $K::sameDevice('PC-ACCUEIL-2026-12-21-12-45-32', 'PC-ACCUEIL-2025-03-02-08-00-00'),
    $K::sameDevice('', 'PC-ACCUEIL-2026-12-21-12-45-32'),
    $K::sameDevice('PC-ACCUEIL-2026-12-21-12-45-32', ' '),
], [false, false, false]);
$check('candidat par le nom : écarté s\'il porte un autre deviceid que le PC, gardé si l\'un est inconnu', [
    $K::deviceAllows('PC-ACCUEIL-2025-03-02-08-00-00', 'PC-ACCUEIL-2026-12-21-12-45-32'),
    $K::deviceAllows('PC-ACCUEIL-2026-12-21-12-45-32', 'PC-ACCUEIL-2026-12-21-12-45-32'),
    $K::deviceAllows('PC-ACCUEIL-2025-03-02-08-00-00', ''),
    $K::deviceAllows('', 'PC-ACCUEIL-2026-12-21-12-45-32'),
], [false, true, true, true]);
$rows = [
    ['id' => 10, 'name' => 'PC-ACCUEIL-2025-03-02-08-00-00', 'deviceid' => 'PC-ACCUEIL-2025-03-02-08-00-00', 'itemtype' => 'Computer', 'computer_name' => 'PC-ACCUEIL'],
    ['id' => 11, 'name' => 'PC-ACCUEIL2', 'deviceid' => 'PC-ACCUEIL2-2026-01-01-00-00-00', 'itemtype' => 'Computer', 'computer_name' => 'PC-ACCUEIL2'],
    ['id' => 12, 'name' => 'srv', 'deviceid' => 'srv-2026-01-01-00-00-00', 'itemtype' => 'NetworkEquipment', 'computer_name' => 'PC-ACCUEIL'],
];
$check('noms courts : l\'agent du PC, pas un nom plus long, pas le nom d\'un ordinateur pour un agent d\'un autre type',
    $K::matchNameRows($rows, 'pc-accueil.cabinetdemo.lan', 50), [10 => 'PC-ACCUEIL-2025-03-02-08-00-00']);
$check('lecture pleine (trop d\'homonymes) : on ne conclut pas', $K::matchNameRows(array_fill(0, 50, $rows[0]), 'PC-ACCUEIL', 50), null);
$check('clé sans agent posée depuis la racine : jamais de recherche dans les sous-entités (tout GLPI)', $K::subEntitySince(0, '2026-12-21 10:00:00'), null);
$check('clé sans agent d\'une entité : sous-entités, ordinateur apparu au plus une heure avant la clé',
    $K::subEntitySince(5, '2026-12-21 10:00:00'), '2026-12-21 09:00:00');
$check('clé sans date : pas de recherche dans les sous-entités', [$K::subEntitySince(5, null), $K::subEntitySince(5, '')], [null, null]);

// ── Texte envoyé au journal du PC ─────────────────────────────────────────────
$check('une ligne, sans caractère de contrôle', $K::pcText("plages dans n°12,\r\nimprimantes\tdans n°13", 200), 'plages dans n°12, imprimantes dans n°13');
$check('borné', mb_strlen($K::pcText(str_repeat('é', 300), 200)), 200);

// ── « Inventaire immédiat » : accepté ne veut pas dire fait ───────────────────
$row = ['status' => 'done', 'date_sent' => '2026-12-22 17:11:00', 'date_done' => '2026-12-22 17:11:20'];
$at  = static fn(string $hour): int => (int) strtotime("2026-12-22 $hour");
$check('contact reçu depuis la remise de la commande, même avant son résultat', [
    $C::contactState($row, '2026-12-22 17:11:00', $at('17:12:00')),
    $C::contactState($row, '2026-12-22 17:11:05', $at('18:00:00')),
    $C::contactState($row, '2026-12-23 09:00:00', $at('18:00:00')),
], ['contact', 'contact', 'contact']);
$check('pas encore de contact : attendu dix minutes, puis dit', [
    $C::contactState($row, '2026-12-22 11:56:00', $at('17:12:00')),
    $C::contactState($row, '2026-12-22 11:56:00', $at('17:21:19')),
    $C::contactState($row, '2026-12-22 11:56:00', $at('17:21:20')),
    $C::contactState($row, null, $at('18:00:00')),
    $C::contactState($row, '', $at('18:00:00')),
], ['wait', 'wait', 'silent', 'silent', 'silent']);
$check('commande pas rendue « faite » : son état ordinaire', array_map(static fn(string $s): array => [$C::contactState(['status' => $s] + $row, null, $at('18:00:00')), $C::getContactLabel(['status' => $s] + $row, null, $at('18:00:00'))],
    ['pending', 'sent', 'failed', 'expired']), array_fill(0, 4, ['', null]));
$check('ligne ancienne sans date de remise : date du résultat', [
    $C::contactState(['date_sent' => null] + $row, '2026-12-22 17:11:20', $at('18:00:00')),
    $C::contactState(['date_sent' => null] + $row, '2026-12-22 17:11:19', $at('18:00:00')),
    $C::contactState(['status' => 'done'], null, $at('18:00:00')),
], ['contact', 'silent', 'contact']);
$check('à l\'écran : jamais « Faite » sans contact', [
    $C::getContactLabel($row, '2026-12-22 11:56:00', $at('18:00:00'))[0],
    str_contains($C::getContactLabel($row, '2026-12-22 11:56:00', $at('18:00:00'))[2], 'Relancer GLPI Agent'),
    $C::getContactLabel($row, '2026-12-22 17:11:05', $at('18:00:00'))[0],
], ['Acceptée, aucun contact reçu', true, 'Faite']);

// ── Journal rapatrié : le plus récent d'abord, partie par partie ──────────────
$journal = implode("\n", [
    '== C:\ProgramData\PrintGestion\sonde.log (300 dernieres lignes)',
    '[2026-12-21 12:07:01] ligne 1',
    '[2026-12-21 12:37:01] ligne 2',
    '[2026-12-21 13:07:01] ligne 3',
    '',
    '== C:\ProgramData\PrintGestion\sonde.log.old (lignes precedentes)',
    '[2026-12-20 23:37:01] ancienne a',
    '[2026-12-21 00:07:01] ancienne b',
    '',
    '== C:\ProgramData\PrintGestion\sonde.err',
    'erreur perl',
]);
$check('journal : titres gardés, lignes retournées dans chaque partie', $C::journalNewestFirst($journal), implode("\n", [
    '== C:\ProgramData\PrintGestion\sonde.log (300 dernieres lignes)',
    '[2026-12-21 13:07:01] ligne 3',
    '[2026-12-21 12:37:01] ligne 2',
    '[2026-12-21 12:07:01] ligne 1',
    '',
    '== C:\ProgramData\PrintGestion\sonde.log.old (lignes precedentes)',
    '[2026-12-21 00:07:01] ancienne b',
    '[2026-12-20 23:37:01] ancienne a',
    '',
    '== C:\ProgramData\PrintGestion\sonde.err',
    'erreur perl',
]));
$check('journal sans titre (ancien script) : lignes retournées', $C::journalNewestFirst("a\r\nb\r\nc\r\n"), "c\nb\na");
$check('journal vide', $C::journalNewestFirst(''), '');

// ── Script de sonde ───────────────────────────────────────────────────────────
$check('révision du script de sonde (TAG changé dans GLPI : 5)', $K::getScriptVersion(), 5);
$script = $K::getScript();
$check('script : étalement de 0 à 10 minutes, jamais plus', preg_match('/my \$SPREAD_MAX\s+= 600;/', $script) === 1, true);
$check('script : aucun module Perl nouveau', array_values(array_unique(array_map(static fn(array $m): string => $m[1], (function () use ($script): array {
    preg_match_all('/^use ([A-Za-z:]+)/m', $script, $m, PREG_SET_ORDER);
    return $m;
})()))), ['strict', 'warnings', 'Encode', 'Fcntl', 'File::Path', 'File::Spec', 'JSON::PP', 'Digest::SHA', 'POSIX', 'constant']);

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
