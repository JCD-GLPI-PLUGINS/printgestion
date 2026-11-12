<?php
/**
 * Consommables compatibles (fichier fournisseur) et reprise d'une fiche saisie à la main, sans GLPI : familles de
 * modèles (E77822 = E778, Flow = MFP), emplacement déduit du nom, capacité, nom de la cartouche, suite de modèles
 * recopiée par Excel, plan d'import selon les choix de l'écran de contrôle ; champs gardés quand l'inventaire reprend
 * une fiche manuelle.
 *
 * Usage : php test_compat.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }

class CommonDBTM {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/sageimport.class.php';
require $inc . '/compatimport.class.php';
require $inc . '/inventorylink.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$C = 'PluginPrintgestionCompatimport';

// ── Familles de modèles ────────────────────────────────────────────────────────
$check('E778 : fichier « Flow », GLPI « MFP E778 », « MFP E77822 », SNMP « HP … E77830dn »', [
    $C::familyCodes('Color LaserJet Flow E778'),
    $C::familyCodes('Color LaserJet MFP E778'),
    $C::familyCodes('Color LaserJet MFP E77822'),
    $C::familyCodes('HP Color LaserJet MFP E77830dn'),
], [['e778'], ['e778'], ['e778'], ['e778']]);
$check('autres familles HP : M553dn, X58045, P57750, E45028', [
    $C::familyCodes('Color LaserJet Enterprise M553dn'),
    $C::familyCodes('HP Color LaserJet MFP X58045'),
    $C::familyCodes('PageWide MFP P57750'),
    $C::familyCodes('Color LaserJet E45028'),
], [['m553'], ['x580'], ['p577'], ['e450']]);
$check('deux codes (M428-M429), nombre seul écarté (LaserJet 600 M602)', [
    $C::familyCodes('LaserJet Pro M428-M429'),
    $C::familyCodes('LaserJet 600 M602'),
], [['m428', 'm429'], ['m602']]);
$check('Toshiba : code entier, avec ou sans espace après e-STUDIO', [
    $C::familyCodes('e-STUDIO 2010AC'),
    $C::familyCodes('TOSHIBA e-STUDIO2010AC'),
    $C::familyCodes('e-STUDIO 2015AC'),
], [['2010ac'], ['2010ac'], ['2015ac']]);
$check('Toshiba 330AC ≠ 3330AC, PageWide 477dw', [
    $C::familyCodes('e-STUDIO 330AC'),
    $C::familyCodes('e-STUDIO 3330AC'),
    $C::familyCodes('PageWide Pro 477dw MFP'),
], [['330ac'], ['3330ac'], ['477dw']]);

// ── Même famille : le code, sans marque ni gamme qui se contredisent ───────────
$check('même famille : fichier / GLPI / inventaire, avec ou sans marque', [
    $C::sameFamily('HP Color LaserJet Flow E778', 'Color LaserJet MFP E778'),
    $C::sameFamily('Color LaserJet MFP E778', 'HP Color LaserJet MFP E77830'),
    $C::sameFamily('Hewlett-Packard Color LaserJet MFP E77822', 'HP Color LaserJet Flow E778'),
    $C::sameFamily('TOSHIBA e-STUDIO2010AC', 'e-STUDIO 2010AC'),
], [true, true, true, true]);
$check('pas la même famille : autre code, autre marque, autre gamme', [
    $C::sameFamily('Color LaserJet MFP E778', 'Color LaserJet MFP E785'),
    $C::sameFamily('e-STUDIO 2010AC', 'e-STUDIO 2015AC'),
    $C::sameFamily('HP LaserJet M602', 'Lexmark M602'),
    $C::sameFamily('HP LaserJet E600', 'HP PageWide E600'),
    $C::sameFamily('TOSHIBA e-STUDIO2010AC', 'HP LaserJet 2010AC'),
], [false, false, false, false, false]);
$check('même nom à la marque près, sans code : même famille', $C::sameFamily('HP LaserJet Pro', 'LaserJet Pro'), true);

// ── Emplacement déduit du nom ──────────────────────────────────────────────────
$check('toners HP et Toshiba', [
    $C::guessSlots('Cartouche de noir HP W9190MC'),
    $C::guessSlots('Cartouche de jaune HP W9192MC'),
    $C::guessSlots('Black Toner'),
    $C::guessSlots('Magenta Cartridge'),
], [['tonerblack'], ['toneryellow'], ['tonerblack'], ['tonermagenta']]);
$check('tambours : par couleur, « Color Drum » = trois couleurs, « Imaging Unit » = noir', [
    $C::guessSlots('Tambour cyan HP W9044MC'),
    $C::guessSlots('Color Drum'),
    $C::guessSlots('Imaging Unit'),
], [['drumcyan'], ['drumcyan', 'drummagenta', 'drumyellow'], ['drumblack']]);
$check('bac de récupération (avant « toner »), fusion, transfert, maintenance, nettoyage', [
    $C::guessSlots('Unité récupération de toner HP B5L37A'),
    $C::guessSlots('Unitede recuperateur de toner HP CE980A'),
    $C::guessSlots('Waste Toner'),
    $C::guessSlots('Kit de fusion HP 110V-P1B91A, 220V-P1B92A'),
    $C::guessSlots('Courroie de transfert HP 430H4A'),
    $C::guessSlots('Maintenance Kit'),
    $C::guessSlots('Unité de nettoyage transfert HP Z7Y81A'),
], [['wastetoner'], ['wastetoner'], ['wastetoner'], ['fuserkit'], ['transferkit'], ['maintenancekit'], ['cleaningkit']]);
$check('aucun emplacement : rouleaux, agrafes, chargeur, développeur d\'une couleur', [
    $C::guessSlots('Rouleaux de transfert HP Z9M04A'),
    $C::guessSlots('Kit du rouleau du bac 3 HP Z7Y83A'),
    $C::guessSlots('Agrafeuse 1 HP J8J96A'),
    $C::guessSlots('Document Feeder Kit HP B5L52A'),
    $C::guessSlots('Unité de développeur noire HP Z7Y70A'),
], [[], [], [], [], []]);
$check('encre PageWide : cartouche (pas toner)', $C::guessSlots('cyan ink HP F6T81A'), ['cartridgecyan']);

// ── Capacité ───────────────────────────────────────────────────────────────────
$check('capacités lues : « 29000 », « 29 000 », « 29.000 pages », vide', [
    $C::parseCapacity('29000'),
    $C::parseCapacity('29 000'),
    $C::parseCapacity('29.000 pages'),
    $C::parseCapacity(''),
], [29000, 29000, 29000, null]);
$check('capacités refusées : texte, zéro, négatif', [$C::parseCapacity('beaucoup'), $C::parseCapacity('0'), $C::parseCapacity('-5')], [false, false, false]);

// ── Nom de la cartouche ────────────────────────────────────────────────────────
$check('tambour commun aux quatre couleurs : nom sans la couleur', $C::cartridgeName(
    ['Tambour noir HP W9044MC', 'Tambour cyan HP W9044MC', 'Tambour magenta HP W9044MC', 'Tambour jaune HP W9044MC'],
    'W9044MC'
), 'Tambour HP W9044MC');
$check('nom Toshiba sans référence : référence ajoutée', $C::cartridgeName(['Black Toner'], 'T-FC210EK'), 'Black Toner T-FC210EK');
$check('nom avec référence : gardé tel quel', $C::cartridgeName(['Cartouche de noir 827A HP CF300A'], 'CF300AH'), 'Cartouche de noir 827A HP CF300A');
$check('nom qui cite une autre référence : écarté (ligne fautive du fichier)', [
    $C::trustedNames(['Unite de nettoyage transfert HP Z7Y80A', 'Unite recuperation de toner HP W9058MC'], 'W9058MC'),
    $C::cartridgeName(['Unite de nettoyage transfert HP Z7Y80A', 'Unite recuperation de toner HP W9058MC'], 'W9058MC'),
], [['Unite recuperation de toner HP W9058MC'], 'Unite recuperation de toner HP W9058MC']);
$check('même nom avec et sans accents : celui avec', $C::cartridgeName(
    ['Unite recuperation de toner HP P1B94A', 'Unité récupération de toner HP P1B94A'],
    'P1B94A'
), 'Unité récupération de toner HP P1B94A');
$check('racine de référence : variantes égales, autre référence différente', [
    $C::refStem('CF287JC') === $C::refStem('CF287X'),
    $C::refStem('CF300AH') === $C::refStem('CF300A'),
    $C::refStem('W9058MC') === $C::refStem('Z7Y80A'),
], [true, true, false]);

$check('numéros de ligne lisibles', [
    PluginPrintgestionSageimport::describeLines([377, 371, 372, 373, 374, 375, 376]),
    PluginPrintgestionSageimport::describeLines([79, 80]),
    PluginPrintgestionSageimport::describeLines([12, 40, 41, 42]),
    PluginPrintgestionSageimport::describeLines([5]),
], ['371 à 377', '79, 80', '12 et 40 à 42', '5']);

// ── Suite recopiée par Excel ───────────────────────────────────────────────────
$models = ['a' => ['model' => 'Color LaserJet Enterprise M553dn', 'lines' => 5]];
foreach (range(880, 890) as $n) {
    $models['m' . $n] = ['model' => 'Color LaserJet Enterprise flow MFP M' . $n, 'lines' => 1];
}
$models['z'] = ['model' => 'Color LaserJet Flow E575', 'lines' => 7];
$groups = $C::suspectSequences($models);
$group  = reset($groups);
$check('M880 → M890 : un groupe de 11, premier M880', [count($groups), count($group['members']), $group['first']], [1, 11, 'm880']);
$check('modèles différents qui se suivent par hasard : pas de groupe', $C::suspectSequences([
    'a' => ['model' => 'LaserJet E600', 'lines' => 2],
    'b' => ['model' => 'LaserJet E601', 'lines' => 2],
    'c' => ['model' => 'LaserJet E602', 'lines' => 2],
]), []);

// ── Plan d'import selon les choix ──────────────────────────────────────────────
$analysis = [
    'glpi_models' => [10 => ['name' => 'Color LaserJet MFP E77822'], 11 => ['name' => 'HP Color LaserJet Flow E778'], 20 => ['name' => 'M880']],
    'models'      => [
        'mE778' => ['model' => 'Color LaserJet Flow E778', 'matches' => [10 => true, 11 => true]],
        'mM880' => ['model' => 'M880', 'matches' => [20 => true]],
        'mM881' => ['model' => 'M881', 'matches' => []],
    ],
    'groups'      => ['g1' => ['first' => 'mM880', 'members' => ['mM880', 'mM881'], 'label' => 'M880 → M881']],
    'cartridges'  => [
        'rA' => ['ref' => 'W9190MC', 'slots' => ['tonerblack'], 'models' => ['mE778' => 29000], 'existing' => []],
        'rB' => ['ref' => 'C8091A', 'slots' => [], 'models' => ['mM881' => 5000], 'existing' => []],
        'rC' => ['ref' => 'X1', 'slots' => [], 'models' => ['mE778' => null], 'existing' => [5 => 'X1 a', 6 => 'X1 b']],
    ],
];
$plan = $C::plan($analysis, $C::defaultChoices($analysis));
$check('par défaut : E778 → deux modèles GLPI avec la capacité', $plan['rA']['targets'], [10 => 29000, 11 => 29000]);
$check('suite regroupée : le consommable de M881 va au modèle GLPI de M880', $plan['rB']['targets'], [20 => 5000]);
$check('référence portée par deux cartouches GLPI : écartée', $plan['rC']['skip'] !== null, true);
$plan = $C::plan($analysis, ['models' => ['mE778' => ['11', '999']], 'slots' => ['rA' => ['tonerblack', 'inconnu']], 'exclude' => [], 'merge' => []]);
$check('choix : modèle retiré, modèle inexistant ignoré, emplacement inconnu ignoré', [$plan['rA']['targets'], $plan['rA']['slots']], [[11 => 29000], ['tonerblack']]);
$check('suite non regroupée : consommable sans modèle GLPI, ignoré', $plan['rB']['skip'] !== null, true);
$plan = $C::plan($analysis, ['exclude' => ['rA']] + $C::defaultChoices($analysis));
$check('référence décochée : ignorée', $plan['rA']['skip'] !== null, true);

// ── Fiche saisie à la main reprise par l'inventaire ────────────────────────────
$I = 'PluginPrintgestionInventorylink';
$fields = ['name' => 'MAIRIE-ACCUEIL', 'locations_id' => 4, 'printermodels_id' => 4, 'manufacturers_id' => 0, 'otherserial' => '', 'contact' => 'Accueil'];
$input  = ['name' => 'NPI1234', 'locations_id' => 6, 'printermodels_id' => 90002, 'manufacturers_id' => 6, 'otherserial' => 'TAG-1', 'contact' => 'Accueil', 'serial' => 'X'];
$check('champs gardés : nom, lieu, modèle remplis et changés ; vides (fabricant, n° d\'inventaire) et identiques (contact) laissés', $I::fieldsToKeep($fields, $input), ['name', 'locations_id', 'printermodels_id']);
$check('champ absent de l\'inventaire : rien à garder', $I::fieldsToKeep($fields, ['serial' => 'X']), []);

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
