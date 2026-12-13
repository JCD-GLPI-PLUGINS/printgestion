<?php
/**
 * 1.0.3 — erreurs et alertes des imprimantes, sans GLPI : ce que Print Gestion comprend d'un relevé de la sonde.
 *  - table des alertes de l'imprimante (Printer-MIB) : nature (intervention, entretien, blocage, consommable,
 *    information), libellé, bruit écarté (capot refermé, préchauffage, événement de passage) ;
 *  - état d'erreur Host-Resources (hrPrinterDetectedErrorState) : ses bits, et pas de doublon avec une alerte qui dit
 *    déjà la même chose ;
 *  - consommables que l'agent ne range pas : nom GLPI (wastetoner, drumblack…) et valeur comme l'agent la donnerait ;
 *    ceux que l'agent range lui-même ne sont jamais repris.
 *
 * Usage : php test_printerstatus.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('HOUR_TIMESTAMP', 3600);
define('DAY_TIMESTAMP', 86400);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }

class CommonGLPI {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/printerstatus.class.php';
require $inc . '/cartridgefill.class.php';
$S = 'PluginPrintgestionPrinterstatus';
$F = 'PluginPrintgestionCartridgefill';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    echo ($ok ? 'ok   ' : 'ÉCHEC ') . $what . ($ok ? '' : ' — obtenu ' . var_export($got, true) . ', attendu ' . var_export($expected, true)) . "\n";
    if (!$ok) {
        $failures++;
    }
};
// Champs choisis d'une ligne, dans l'ordre des clés attendues (la comparaison stricte des tableaux tient à l'ordre).
$pick = static function (?array $e, array $keys): ?array {
    if ($e === null) {
        return null;
    }
    $out = [];
    foreach ($keys as $key) {
        $out[$key] = $e[$key] ?? null;
    }
    return $out;
};

// ── Table des alertes ──
$jam = $S::classifyAlert(['sev' => 3, 'train' => 3, 'grp' => 13, 'grpi' => 1, 'loc' => 13200, 'code' => 8, 'desc' => 'Bourrage papier dans le bac 2', 'age' => 7200]);
$check('bourrage : blocage, libellé, début donné par l\'imprimante', $pick($jam, ['category', 'label', 'family', 'age', 'signature']),
    ['category' => 'blocking', 'label' => 'Bourrage papier', 'family' => 'jam', 'age' => 7200, 'signature' => 'A:13:1:8:13200']);
$kit = $S::classifyAlert(['sev' => 4, 'train' => 5, 'grp' => 11, 'grpi' => 4, 'loc' => 0, 'code' => 10, 'desc' => 'Kit de maintenance presque use'],
    [4 => ['desc' => 'Maintenance Kit']]);
$check('kit presque usé (technicien) : entretien, nommé par son consommable', $pick($kit, ['category', 'label']),
    ['category' => 'maintenance', 'label' => 'Maintenance Kit : fin de vie proche']);
$check('code « autre » + niveau technicien : intervention', $S::classifyAlert(['sev' => 3, 'train' => 5, 'grp' => 5, 'code' => 1, 'desc' => 'Error E000-0001 Call service'])['category'], 'service');
$check('code « autre » sans technicien, critique : blocage, libellé = texte de l\'imprimante',
    $pick($S::classifyAlert(['sev' => 3, 'train' => 3, 'grp' => 5, 'code' => 2, 'desc' => 'Carte réseau absente']), ['category', 'label']),
    ['category' => 'blocking', 'label' => 'Carte réseau absente']);
$check('panne (30) : intervention', $S::classifyAlert(['sev' => 3, 'grp' => 10, 'code' => 30])['category'], 'service');
$check('plus de papier dans un bac (13, groupe 8) : blocage', $pick($S::classifyAlert(['sev' => 3, 'grp' => 8, 'grpi' => 2, 'code' => 13]), ['category', 'label']),
    ['category' => 'blocking', 'label' => 'Plus de papier']);
$check('papier bientôt fini (12, groupe 8) : information', $S::classifyAlert(['sev' => 4, 'grp' => 8, 'code' => 12])['category'], 'info');
$check('bac de récupération presque plein (1107) : entretien', $S::classifyAlert(['sev' => 4, 'grp' => 11, 'code' => 1107])['category'], 'maintenance');
$check('bac de récupération plein (15, groupe 11) : entretien', $S::classifyAlert(['sev' => 3, 'grp' => 11, 'code' => 15])['family'], 'waste');
$check('toner vide (1101) : consommable, jamais une alerte de plus', $S::classifyAlert(['sev' => 3, 'grp' => 11, 'code' => 1101])['category'], 'supply');
$check('bac de sortie plein (903) : blocage', $S::classifyAlert(['sev' => 3, 'grp' => 9, 'code' => 903])['category'], 'blocking');
$check('capot refermé (4) : bruit, pas historisé', $S::classifyAlert(['sev' => 4, 'grp' => 6, 'code' => 4]), null);
$check('préchauffage (24) : bruit', $S::classifyAlert(['sev' => 4, 'grp' => 5, 'code' => 24]), null);
$check('sévérité « changement d\'état » (5) : bruit', $S::classifyAlert(['sev' => 5, 'grp' => 6, 'code' => 3]), null);

// ── Les mêmes situations, comme chaque marque les dit ──
$brand = static fn(array $alert, array $supply = []): array => $pick($S::classifyAlert($alert + ['grp' => 11, 'grpi' => 5], $supply ? [5 => $supply] : []) ?? [], ['category', 'family']);
$waste = ['category' => 'maintenance', 'family' => 'waste'];
$life  = ['category' => 'maintenance', 'family' => 'life'];
$drum  = ['category' => 'maintenance', 'family' => 'drum'];
$check('bac plein, code normalisé (1109)', $brand(['sev' => 3, 'code' => 1109]), $waste);
$check('bac presque plein, code générique (14)', $brand(['sev' => 4, 'code' => 14], ['desc' => 'Waste Toner Box', 'class' => 4]), $waste);
$check('bac « vide » (13) : plus de place, donc plein', $pick($S::classifyAlert(['sev' => 3, 'grp' => 11, 'grpi' => 5, 'code' => 13], [5 => ['desc' => 'Toner Collection Unit', 'class' => 4]]), ['category', 'label']),
    ['category' => 'maintenance', 'label' => 'Bac de récupération plein']);
$check('bac reconnu à sa classe (4), nom muet', $brand(['sev' => 4, 'code' => 12], ['desc' => 'Unit 5', 'class' => 4]), $waste);
$check('code « autre », anglais', $brand(['sev' => 4, 'code' => 1, 'desc' => 'Replace Waste Toner Bottle']), $waste);
$check('code « autre », français', $brand(['sev' => 4, 'code' => 1, 'desc' => 'Bac récup. toner presque plein']), $waste);
$check('code propre à la marque, allemand', $brand(['sev' => 3, 'code' => 30055, 'desc' => 'Resttonerbehälter voll']), $waste);
$check('code « autre », espagnol', $brand(['sev' => 4, 'code' => 2, 'desc' => 'Depósito de tóner residual lleno']), $waste);
$check('code « autre », italien', $brand(['sev' => 4, 'code' => 2, 'desc' => 'Vaschetta di recupero toner piena']), $waste);
$check('tambour à remplacer, code « autre »', $brand(['sev' => 4, 'code' => 1, 'desc' => 'Replace Drum']), $drum);
$check('tambour, hors du groupe consommables', $brand(['sev' => 4, 'grp' => 10, 'code' => 2, 'desc' => 'Drum End Soon : near end of life']), $drum);
$check('tambour : fin de vie atteinte (1112)', $brand(['sev' => 3, 'code' => 1112]), $drum);
$check('four « vide » (13) : fin de vie atteinte', $pick($S::classifyAlert(['sev' => 3, 'grp' => 11, 'grpi' => 5, 'code' => 13], [5 => ['desc' => 'Fuser Kit', 'class' => 3]]), ['category', 'label']),
    ['category' => 'maintenance', 'label' => 'Fuser Kit : fin de vie atteinte']);
$check('kit de maintenance bas (12)', $brand(['sev' => 4, 'code' => 12], ['desc' => 'Maintenance Kit', 'class' => 3]), $life);
$check('courroie à remplacer, code « autre »', $brand(['sev' => 4, 'code' => 1, 'desc' => 'Belt Unit near end']), $life);
$check('toner vide (13) : reste un consommable, suivi par les alertes toner', $brand(['sev' => 3, 'code' => 13], ['desc' => 'Black Toner', 'class' => 3])['category'], 'supply');
$check('tambour vide (13) : reste un consommable, rattaché à son emplacement', $brand(['sev' => 3, 'code' => 13], ['desc' => 'Drum Black', 'class' => 3])['category'], 'supply');
$check('agrafes vides (13) : consommable', $brand(['sev' => 4, 'code' => 13], ['desc' => 'Staples', 'class' => 3])['category'], 'supply');
$check('bourrage près du four, code « autre » : pas un entretien', $brand(['sev' => 3, 'grp' => 13, 'code' => 1, 'desc' => 'Paper jam near fuser'])['category'], 'blocking');
$check('« Drum calibrating » : simple information', $brand(['sev' => 4, 'grp' => 10, 'code' => 1, 'desc' => 'Drum calibrating'])['category'], 'info');
$check('bac absent, code « autre » critique : blocage', $brand(['sev' => 3, 'code' => 1, 'desc' => 'Waste toner bottle not installed'])['category'], 'blocking');
// Canon en SNMP v1 : bac de récupération et tambours au niveau « inconnu » (-2), aucune alerte, état 0000.
$canon = [['i' => '1.1', 'class' => 3, 'type' => 3, 'desc' => 'Black Toner', 'max' => 100, 'level' => 84], ['i' => '1.5', 'class' => 4, 'type' => 4, 'desc' => 'Waste Toner', 'max' => 100, 'level' => -2],
    ['i' => '1.6', 'class' => 3, 'type' => 9, 'desc' => 'Black Drum', 'max' => 100, 'level' => -2]];
$check('niveaux inconnus sans alerte : rien à signaler', $S::interpret(['hr' => ['errors' => '0000'], 'alerts' => [], 'supplies' => $canon]), []);
$check('la même, bac plein : un entretien', array_column($S::interpret(['hr' => ['errors' => '0000'], 'alerts' => [['sev' => 3, 'train' => 4, 'grp' => 11, 'grpi' => 5, 'code' => 1109]], 'supplies' => $canon]), 'label'),
    ['Bac de récupération plein']);

// ── État d'erreur Host-Resources ──
$bits = array_column($S::classifyErrorBits('0400'), 'signature');
$check('0400 : bourrage seul', $bits, ['B:jammed']);
$check('4800 : plus de papier + porte ouverte', array_column($S::classifyErrorBits('4800'), 'signature'), ['B:noPaper', 'B:doorOpen']);
$check('0102 : intervention demandée + entretien préventif en retard', array_column($S::classifyErrorBits('0102'), 'signature'), ['B:serviceRequested', 'B:overduePreventMaint']);
$check('0000 : rien', $S::classifyErrorBits('0000'), []);
$check('valeur illisible : rien', $S::classifyErrorBits('zz'), []);

// ── Lecture complète : alertes d'abord, l'état ajoute seulement ce qu'elles ne disent pas ──
$events = $S::interpret([
    'hr'       => ['errors' => '0c00'],     // bourrage + porte ouverte
    'alerts'   => [['sev' => 3, 'train' => 3, 'grp' => 13, 'grpi' => 1, 'code' => 8, 'desc' => 'Jam'], ['sev' => 4, 'grp' => 6, 'code' => 4]],
    'supplies' => [],
]);
$check('bourrage dit deux fois : une seule ligne ; porte ouverte reprise de l\'état', array_column($events, 'signature'), ['A:13:1:8:0', 'B:doorOpen']);

// ── Consommables que l'agent ne range pas ──
$check('« Waste Toner Box » déclaré « autre » : Corbeille (wastetoner)', $F::propertyFor(['type' => 1, 'desc' => 'Waste Toner Box']), 'wastetoner');
$check('« Drum Black » déclaré « autre » : tambour noir', $F::propertyFor(['type' => 1, 'desc' => 'Drum Black']), 'drumblack');
$check('« Tambour Cyan » : tambour cyan', $F::propertyFor(['type' => 1, 'desc' => 'Tambour Cyan']), 'drumcyan');
$check('« Unité de fixation » : kit de fusion', $F::propertyFor(['type' => 2, 'desc' => 'Unité de fixation']), 'fuserkit');
$check('« Fuser Kit » de type « autre » : déjà rangé par l\'agent, rien', $F::propertyFor(['type' => 1, 'desc' => 'Fuser Kit']), null);
$check('bac de récupération de type 4 : déjà rangé par l\'agent, rien', $F::propertyFor(['type' => 4, 'desc' => 'Toner Collection Unit']), null);
$check('toner noir de type 3 : déjà rangé par l\'agent, rien', $F::propertyFor(['type' => 3, 'desc' => 'Black Toner']), null);
$check('description inconnue : rien', $F::propertyFor(['type' => 1, 'desc' => 'Rouleau de prise']), null);
$check('valeur 40 sur 100 : « 40 »', $F::valueFor(['level' => 40, 'max' => 100]), '40');
$check('valeur 1500 sur 6000 : « 25 » (comme l\'agent, arrondi par défaut)', $F::valueFor(['level' => 1500, 'max' => 6000]), '25');
$check('niveau -2 : WARNING', $F::valueFor(['level' => -2, 'max' => 100]), 'WARNING');
$check('niveau -3 : OK', $F::valueFor(['level' => -3, 'max' => 100]), 'OK');
$check('maximum inconnu : rien', $F::valueFor(['level' => 10, 'max' => -2]), null);

// ── Durées ──
$check('3 minutes', $S::formatDuration(180), '3 min');
$check('2 h 10', $S::formatDuration(7800), '2 h 10');
$check('4 j', $S::formatDuration(4 * 86400 + 3600), '4 j');

echo $failures === 0 ? "\nTout est bon.\n" : "\n{$failures} échec(s).\n";
exit($failures === 0 ? 0 : 1);
