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
class CommonDBTM {}
class PluginPrintgestionSnmpadapter {
    public static array $levels = [];
    public static function getLevels(array $ids): array { return [$ids[0] => self::$levels]; }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/printerstatus.class.php';
require $inc . '/cartridgefill.class.php';
require $inc . '/snmpmapping.class.php';
require $inc . '/alert.class.php';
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
$check('plus de papier dans un bac (13, groupe 8) : information, même critique', $pick($S::classifyAlert(['sev' => 3, 'grp' => 8, 'grpi' => 2, 'code' => 13]), ['category', 'label']),
    ['category' => 'info', 'label' => 'Plus de papier']);
$check('papier bientôt fini (12, groupe 8) : information', $S::classifyAlert(['sev' => 4, 'grp' => 8, 'code' => 12])['category'], 'info');
$seen2 = [];
$check('bac de récupération presque plein (1107) : entretien', $S::classifyAlert(['sev' => 4, 'grp' => 11, 'code' => 1107])['category'], 'maintenance');
$check('bac de récupération plein (15, groupe 11) : entretien', $S::classifyAlert(['sev' => 3, 'grp' => 11, 'code' => 15])['family'], 'waste');
$check('toner vide (1101) : consommable, jamais une alerte de plus', $S::classifyAlert(['sev' => 3, 'grp' => 11, 'code' => 1101])['category'], 'supply');
$check('bac de sortie plein (903) : information', $S::classifyAlert(['sev' => 3, 'grp' => 9, 'code' => 903])['category'], 'info');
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
$check('tambour, hors du groupe consommables', $brand(['sev' => 4, 'grp' => 10, 'code' => 2, 'desc' => 'Drum End Soon']), $drum);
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
// Textes d'écran des marques, code « autre » : chacun avec la nature et la famille attendues.
foreach ([
    ['Belt End Soon', 'maintenance', 'life'], ['Fuser End Soon', 'maintenance', 'life'], ['Trommel wechseln', 'maintenance', 'drum'],
    ['WT Box End Soon', 'maintenance', 'waste'], ['Replace WT Box', 'maintenance', 'waste'], ['Change fuser unit', 'maintenance', 'life'],
    ['Order image drum', 'maintenance', 'drum'], ['Change the waste toner container', 'maintenance', 'waste'], ['Prepare new imaging unit', 'maintenance', 'drum'],
    ['Maintenance required. Code:FK3', 'maintenance', 'life'], ['Trans. Belt life end', 'maintenance', 'life'], ['Imaging Unit End', 'maintenance', 'drum'],
    ['Maintenance Box is at the end of its service life', 'maintenance', 'life'], ['Replace PCU: Black', 'maintenance', 'drum'],
    ['Replacement Needed Soon: PCDU (K)', 'maintenance', 'drum'], ['Used toner container is full', 'maintenance', 'waste'],
    ['Remplacer le module photorécepteur', 'maintenance', 'drum'], ['Black imaging kit low', 'maintenance', 'drum'],
    ['Toner recovery box full', 'maintenance', 'waste'], ['Waste Cartridge is full. Open the Front Door and replace the Waste Cartridge', 'maintenance', 'waste'],
    ['Drum must be replaced soon', 'maintenance', 'drum'], ['Waste toner box full. Printing is not possible', 'maintenance', 'waste'],
    ['Cleaning web near end', 'maintenance', 'life'], ['Waste toner box is full or not installed', 'maintenance', 'waste'], ['Niveau bas du kit de fusion', 'maintenance', 'life'],
    // Ni remplacement ni bac plein : la nature d'avant.
    ['Replace toner. Clean printer', 'info', 'other'], ['Waste toner bottle not installed', 'info', 'other'], ['Température basse du four', 'info', 'other'],
    ['Non-HP drum in use', 'info', 'other'], ['Cleaning transfer belt. Printing will pause', 'info', 'other'], ['Drum replaced. Initializing', 'info', 'other'],
    ['Fuser warming up, nearly ready', 'info', 'other'], ['Low temperature: Fusing unit', 'info', 'other'], ['Punch waste box full', 'info', 'other'],
    ['Replace defective imaging unit [31.40]', 'info', 'other'], ['Replace unsupported fuser', 'info', 'other'], ['Residual paper', 'info', 'other'],
    ['Drum cover open', 'info', 'other'],
    ['Vérifiez le bac de toner usé', 'info', 'other'], ['Insérez le bac de toner usé', 'info', 'other'], ['Bac de toner usé ouvert', 'info', 'other'],
    ['Bac de toner usé plein', 'maintenance', 'waste'], ['Remplacer le bac de toner usé', 'maintenance', 'waste'], ['Tambour usé', 'maintenance', 'drum'],
    ['Memory full. Fax transfer canceled', 'info', 'other'], ['Mémoire pleine. Transfert annulé', 'info', 'other'], ['Transferencia: memoria llena', 'info', 'other'],
    ['Transfer stopped: HDD full', 'info', 'other'], ['Transfert annulé : boîte pleine', 'info', 'other'], ['Transferencia: buzón lleno', 'info', 'other'],
    ['Replace Transfer Unit. Print, Copy, Scan and Fax services are available', 'maintenance', 'life'], ['Replace transfer unit and discard the old one', 'maintenance', 'life'],
    ['Transferband wechseln', 'maintenance', 'life'], ['Sostituire cinghia di trasferimento', 'maintenance', 'life'], ['Reemplazar unidad de transferencia', 'maintenance', 'life'],
    ['Trasferimento file: disco pieno', 'info', 'other'], ['Replace transfer belt', 'maintenance', 'life'], ['Remplacer le kit de transfert', 'maintenance', 'life'],
] as [$text, $category, $family]) {
    $check("« {$text} »", $pick($S::classifyAlert(['sev' => 4, 'train' => 3, 'grp' => 5, 'code' => 1, 'desc' => $text]), ['category', 'family']), ['category' => $category, 'family' => $family]);
}
$check('« Misfeed near fusing unit » : blocage, pas un entretien', $brand(['sev' => 3, 'grp' => 13, 'code' => 40100, 'desc' => 'Misfeed near fusing unit'])['category'], 'blocking');
$check('panne du four, technicien demandé : intervention', $brand(['sev' => 3, 'train' => 5, 'grp' => 10, 'code' => 1, 'desc' => 'Fuser error. Replace fuser. Call for service'])['category'], 'service');
$check('bac de perforation plein, finisseur : blocage', $brand(['sev' => 3, 'grp' => 30, 'code' => 2, 'desc' => 'Hole punch waste container is full'])['category'], 'blocking');

// ── Alerter ou non, selon ce que l'inventaire suit déjà ──
$should = new ReflectionMethod($S, 'shouldAlert');
$settle = new ReflectionMethod($S, 'settleOrphan');
$alerts = static function (array $alert, array $levels, array $supply = [], int $hours_ago = 0) use ($S, $should, $settle): bool {
    PluginPrintgestionSnmpadapter::$levels = array_map(static fn(?int $v): array => ['usable' => $v !== null, 'value' => $v, 'type' => $v === null ? 'warning' : 'percent'], $levels);
    $event   = $S::classifyAlert($alert + ['sev' => 4, 'grp' => 11, 'grpi' => 5], $supply ? [5 => $supply] : []);
    $tracked = null;
    $event   = $settle->invokeArgs(null, [$event, 1, &$tracked]);
    // Une alerte porte toujours une nature que les écrans et les tickets savent nommer.
    $GLOBALS['last_category'] = $event['category'];
    return $should->invokeArgs(null, [$event['category'], date('Y-m-d H:i:s', time() - $hours_ago * 3600), 4, 1, $event, &$tracked]);
};
$check('bac plein, niveau inconnu : alerte', $alerts(['code' => 1109], ['wastetoner' => null]), true);
$check('bac plein, niveau chiffré : les alertes toner s\'en chargent', $alerts(['code' => 1109], ['wastetoner' => 3]), false);
$check('tambour cyan en fin de vie, seul le noir est chiffré : alerte', $alerts(['code' => 11, 'desc' => ''], ['drumblack' => 80, 'drumcyan' => null], ['desc' => 'Cyan Drum']), true);
$check('tambour cyan en fin de vie (1112), seul le noir est chiffré : alerte', $alerts(['code' => 1112], ['drumblack' => 80, 'drumcyan' => null], ['desc' => 'Cyan Drum']), true);
$check('tambour cyan chiffré : suivi', $alerts(['code' => 1112], ['drumblack' => null, 'drumcyan' => 8], ['desc' => 'Cyan Drum']), false);
$check('tambour vide sans emplacement : alerte', $alerts(['code' => 13], ['tonerblack' => 80], ['desc' => 'Black Imaging Unit']), true);
$check('… sous « Entretien », jamais « Consommable » ni « Blocage »', $last_category, 'maintenance');
$check('tambour presque vide sans emplacement : alerte', $alerts(['code' => 12, 'desc' => 'Drum low'], ['tonerblack' => 84], ['desc' => 'Imaging Drum HP CF219A']), true);
$check('tambour cyan vide, seul le noir a un emplacement : alerte', $alerts(['code' => 13], ['drumblack' => 80], ['desc' => 'Drum Cartridge (Cyan)']), true);
$check('toner et tambour en une cartouche « toner » : les alertes toner la suivent', $alerts(['code' => 12], ['tonerblack' => 8], ['desc' => 'Toner/Drum Cartridge', 'type' => 3]), false);
$check('tambour couleur vide, le noir à 80 % : alerte', $alerts(['code' => 13], ['drumblack' => 80], ['desc' => 'Color Drum Unit']), true);
$check('tambour vide avec emplacement : les alertes toner le disent', $alerts(['code' => 13], ['drumblack' => null], ['desc' => 'Trommel Schwarz']), false);
$check('toner vide : jamais une alerte de plus', $alerts(['code' => 13], [], ['desc' => 'Black Toner']), false);
$check('cartouche de nettoyage en fin de vie, toner chiffré : alerte', $alerts(['code' => 11, 'desc' => 'Cleaning Cartridge'], ['tonerblack' => 80]), true);
$check('pièce suivie à 80 %, l\'imprimante s\'arrête dessus depuis 5 h : alerte', $alerts(['sev' => 3, 'code' => 1, 'desc' => 'Replace imaging unit'], ['drumblack' => 80], [], 5), true);
$check('la même depuis 1 h : pas encore', $alerts(['sev' => 3, 'code' => 1, 'desc' => 'Replace imaging unit'], ['drumblack' => 80], [], 1), false);
$overdue = $S::classifyErrorBits('0002')[0];
$tracked = ['maintenancekit' => true];
$check('développeur sans couleur, déjà chiffré : suivi', $alerts(['code' => 13], ['tonerblack' => 50, 'developerblack' => 3], ['desc' => 'Developer Unit']), false);
$check('entretien préventif en retard, kit à 60 % : alerte', $should->invokeArgs(null, [$overdue['category'], date('Y-m-d H:i:s'), 4, 1, $overdue, &$tracked]), true);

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

// ── Marque par marque : relevés réels et documents des constructeurs (1.0.4) ──
// Codes de la norme (RFC 3805, liste de l'IANA) : un changement de papier ou une feuille à glisser est un geste, un bac
// mal placé ou qui ne monte plus est une panne.
foreach ([
    [809, 'info', 'Changement de papier demandé'], [810, 'info', 'Alimentation manuelle demandée'], [811, 'service', 'Défaut de positionnement du bac'],
    [812, 'service', "Défaut d'élévation du bac"], [813, 'info', 'Format de papier indisponible'], [815, 'blocking', 'Bourrage papier'],
    [817, 'maintenance', "Rouleau d'entraînement : fin de vie proche"], [907, 'service', 'Panne du bac de sortie'], [1118, 'blocking', 'Unité de fusion absente'],
    [1306, 'blocking', 'Bourrage papier'], [1323, 'info', 'Bac de sortie plein'],
] as [$code, $category, $label]) {
    $check("code {$code} : {$label}", $pick($S::classifyAlert(['sev' => 4, 'train' => 3, 'grp' => 8, 'grpi' => 1, 'code' => $code]), ['category', 'label']), ['category' => $category, 'label' => $label]);
}
foreach ([1006, 1009, 1019, 1022, 1030] as $code) {
    $check("code {$code} (état normal du moteur) : rien", $S::classifyAlert(['sev' => 4, 'grp' => 10, 'code' => $code]), null);
}
$check('code 1126 : comme 1109, bac de récupération plein', $pick($S::classifyAlert(['sev' => 4, 'grp' => 11, 'grpi' => 5, 'code' => 1126]), ['category', 'family', 'code']), ['category' => 'maintenance', 'family' => 'waste', 'code' => 1109]);
$check('code 1122 : comme 12, nommé par son consommable', $pick($S::classifyAlert(['sev' => 4, 'grp' => 11, 'grpi' => 5, 'code' => 1122], [5 => ['desc' => 'Black Toner']]), ['category', 'label', 'code']),
    ['category' => 'supply', 'label' => 'Black Toner : presque vide', 'code' => 12]);
$both = array_intersect_key($S::getAlertCodes(), array_flip($S::NOISE_CODES) + $S::SAME_CODES);
$check('aucun code à la fois connu et ignoré', $both, []);

// Une lecture entière : alertes, état d'erreur, état général (2 en marche, 3 en alerte, 5 arrêtée).
$lecture = static fn(array $alerts, string $errors = '0000', int $device = 0, array $supplies = []): array => array_map(
    static fn(array $e): string => $e['category'] . ' ' . $e['label'],
    $S::interpret(['alerts' => $alerts, 'hr' => ['errors' => $errors, 'device' => $device], 'supplies' => $supplies])
);
$tray  = ['sev' => 4, 'train' => 3, 'grp' => 8, 'grpi' => 2, 'code' => 808, 'desc' => 'No Paper Tray2', 'age' => 9 * 86400];
$sleep = ['sev' => 4, 'train' => 3, 'grp' => 5, 'grpi' => -1, 'code' => 504, 'desc' => 'Sleep'];
// Bac vide.
$check('un bac vide, imprimante en marche : information', $lecture([$tray], '0000', 3), ['info Bac papier vide']);
$check('le même, « plus de papier » dans l\'état : une information, une seule ligne', $lecture([$tray], '4000', 5), ['info Plus de papier']);
$check('… même si l\'état général dit seulement « en alerte »', $lecture([$tray], '4000', 3), ['info Plus de papier']);
$check('… avec l\'heure où le bac s\'est vidé', $S::interpret(['alerts' => [$tray], 'hr' => ['errors' => '4000', 'device' => 5]])[0]['age'], 9 * 86400);
$check('imprimante arrêtée, rien d\'autre ne l\'explique : information', $lecture([$tray], '0000', 5), ['info Bac papier vide']);
$check('arrêtée par un bourrage : le bac vide reste une information', $lecture([$tray, ['sev' => 3, 'grp' => 13, 'code' => 8]], '0400', 5), ['info Bac papier vide', 'blocking Bourrage papier']);
$check('arrêtée faute de toner : le bac vide reste une information', $lecture([$tray], '1000', 5), ['info Bac papier vide', 'supply Toner vide']);
$check('plus de papier, critique : information', $lecture([['sev' => 3] + $tray], '0000', 3), ['info Plus de papier']);
$check('sévérité non dite, état inconnu : information', $lecture([['sev' => 1] + $tray]), ['info Plus de papier']);
$check('sévérité non dite, imprimante en marche : information', $lecture([['sev' => 1] + $tray], '0000', 2), ['info Bac papier vide']);
$check('état seul, un bac vide (0004), en marche : information', $lecture([], '0004', 3), ['info Bac papier vide']);
$check('état seul, un bac vide (0004), arrêtée : information', $lecture([], '0004', 5), ['info Bac papier vide']);
$check('état seul, plus de papier et bac vide : une seule ligne', $lecture([], '4004', 5), ['info Plus de papier']);
$check('état seul, un bac vide (0004), état général inconnu : information', $lecture([], '0004'), ['info Bac papier vide']);
$check('bac vide dit en avertissement, état général inconnu : information', $lecture([$tray]), ['info Bac papier vide']);
$check('état général inconnu mais au repos (hrPrinterStatus 3) : en marche', array_column($S::interpret(['alerts' => [], 'hr' => ['errors' => '0104', 'printer' => 3]]), 'category'), ['info', 'info']);
$check('arrêtée faute de papier, toner presque vide « critique » : rien à alerter', $lecture([$tray, ['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1104]], '0000', 5), ['info Bac papier vide', 'supply Toner presque vide']);
$check('arrêtée, toner vide critique : le bac vide reste une information', $lecture([$tray, ['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1101]], '0000', 5), ['info Bac papier vide', 'supply Toner vide']);
$check('état général pas lu cette fois, en marche au relevé précédent : information', array_column($S::interpret(['alerts' => [], 'hr' => ['errors' => '0100', 'device' => 1, 'before' => 3]]), 'category'), ['info']);
$check('état général pas lu, arrêtée au relevé précédent : intervention', array_column($S::interpret(['alerts' => [], 'hr' => ['errors' => '0100', 'before' => 5]]), 'category'), ['service']);
$check('bac vide « technicien », non critique : information', $lecture([['train' => 5] + $tray], '0000', 3), ['info Bac papier vide']);
// Konica (relevé réel d'un C258) : « intervention demandée » levée en veille ou pour un bac vide.
$check('Konica en veille : une information, pas une intervention', $lecture([$sleep], '0100', 3), ['info Intervention demandée']);
$check('Konica, un bac vide : deux informations', $lecture([$tray, $sleep], '0100', 3), ['info Bac papier vide', 'info Intervention demandée']);
$check('intervention demandée, imprimante arrêtée : intervention', $lecture([], '0100', 5), ['service Intervention demandée']);
$check('intervention demandée, état général inconnu : intervention', $lecture([], '0100'), ['service Intervention demandée']);
$check('panne dite par une alerte, imprimante en marche : intervention', $lecture([['sev' => 4, 'grp' => 10, 'code' => 30]], '0100', 3), ['service Panne']);
// HP 66.80.xx : le module de finition est en panne, « hors ligne » n'en est que la conséquence.
$hp = static fn(string $text, int $sev = 3): array => ['sev' => $sev, 'train' => 1, 'grp' => 5, 'grpi' => 1, 'code' => 1, 'desc' => $text];
$panne = ['service Panne du module de finition (66.80.27)'];
$check('HP 66.80, arrêtée et hors ligne : une seule ligne, une intervention', $lecture([$hp('66.80.27 Erreur')], '0200', 5), $panne);
$check('… « intervention demandée » en plus : toujours une ligne', $lecture([$hp('66.80.27 Erreur')], '0300', 5), $panne);
$check('… « hors ligne » dit par une alerte : toujours une ligne', $lecture([$hp('66.80.27 Erreur'), ['sev' => 3, 'grp' => 5, 'code' => 22]], '0000', 5), $panne);
$check('… numéro à la fin du texte, simple avertissement : pareil', $lecture([$hp('Error 66.80.27', 4)], '0000', 3), $panne);
$check('… un bourrage à côté garde sa ligne', $lecture([$hp('66.80.27 Erreur'), ['sev' => 3, 'grp' => 5, 'code' => 8]], '0200', 5), [...$panne, 'blocking Bourrage papier']);
$check('HP 66.80 : l\'alerte part tout de suite', $alerts($hp('66.80.27 Erreur'), []), true);
foreach (['13.80.27 Erreur', '66.10.27 Erreur', '10.66.80.27', '66.80.27.1', 'v66.80.271'] as $text) {
    $check("« {$text} » : pas ce code", $S::classifyAlert($hp($text))['category'], 'blocking');
}
$check('hors ligne seule : en pause, une information', $lecture([], '0200', 5), ['info En pause, mais joignable']);
$check('hors ligne dit par une alerte (22, 1016) : pareil', [$lecture([['sev' => 3, 'grp' => 5, 'code' => 22]], '0200', 5), $lecture([['sev' => 3, 'grp' => 10, 'code' => 1016]])],
    [['info En pause, mais joignable'], ['info Moteur d\'impression : en pause']]);
// Ricoh : chaque arrêt lève « hors ligne » et « intervention demandée ».
$ricoh = static fn(string $text, int $sev = 4, int $train = 5, int $code = 1, int $grp = 5): array => ['sev' => $sev, 'train' => $train, 'grp' => $grp, 'grpi' => 1, 'code' => $code, 'desc' => $text];
$check('Ricoh, bac de sortie plein : une information, rien d\'autre', $lecture([$ricoh('Full: Finisher Shift Tray {40341}', 3, 3, 903, 9)], '0300', 5), ['info Bac de sortie plein']);
$check('Ricoh, agrafes épuisées : un blocage, rien d\'autre', $lecture([$ricoh('Need more Staples {40490}', 3, 4)], '0300', 5), ['blocking Need more Staples {40490}']);
$check('Ricoh, appel au technicien : une intervention, rien d\'autre', $lecture([$ricoh('Call Service Center: SC542-0 {40800}', 3)], '0300', 5), ['service Call Service Center: SC542-0 {40800}']);
$check('Ricoh, toner vide : l\'arrêt garde son alerte', $lecture([$ricoh('Empty: Black Toner {40010}', 3, 4, 1101, 11)], '0300', 5), ['supply Toner vide', 'blocking Imprimante à l\'arrêt']);
$check('autre marque, toner vide et hors ligne : pareil', $lecture([['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1101]], '0200', 5), ['supply Toner vide', 'blocking Imprimante à l\'arrêt']);
$check('Ricoh hors ligne : une seule ligne, une information', $lecture([$ricoh('Offline {10002}', 1, 3)], '0200', 5), ['info En pause, mais joignable']);
$check('… même au niveau technicien', $S::classifyAlert($ricoh('Offline {10002}', 3))['category'], 'info');
$check('Ricoh, simple avertissement : « intervention demandée » de l\'état gardée si elle est arrêtée', $lecture([$ricoh('Nearly Full: Waste Toner {10032}', 4, 4, 1107, 11)], '0100', 5),
    ['maintenance Bac de récupération presque plein', 'service Intervention demandée']);
foreach ([
    ['Near Replacing: Fusing Unit {30427}', 'maintenance'], ['Replace PCU {30401}', 'maintenance'], ['Replace Cleaning Web {30402}', 'maintenance'],
    ['Replace Transfer Cleaning Unit {30420}', 'maintenance'], ['Replace K Charger Unit {31002}', 'maintenance'], ['Replace Feed Roller: Tray 2 {30433}', 'maintenance'],
    ['Texte dans une autre langue {30405}', 'maintenance'], ['Independent-supplier Toner {30136}', 'info'], ['RC Gate Connection Error {30608}', 'info'],
    ['Proxy User/Password Incorrect {30617}', 'info'], ['Malfunction: Staple Unit {30740}', 'service'], ['Error: HDD Board {50105}', 'service'],
] as [$text, $category]) {
    $check("Ricoh, technicien : « {$text} »", $S::classifyAlert($ricoh($text))['category'], $category);
}
foreach (["Mode économie d'énergie {10033}", 'Warming Up... {10003}', 'Loading Toner... {10037}', 'Panel Off Mode>>Printing ava. {310033}'] as $text) {
    $check("Ricoh, état de passage : « {$text} »", $S::classifyAlert($ricoh($text, 1, 3)), null);
}
$check('Ricoh, « Replacing toner » : pas une pièce à changer', $S::classifyAlert($ricoh('Replacing toner {10038}', 4, 3))['category'], 'info');
$check('Ricoh, veille dite « critique » : rien non plus', $S::classifyAlert($ricoh('Energy Saver Mode {10033}', 3, 3)), null);
$check('Ricoh, pièces en français : reconnues à leur numéro', array_map(static fn(string $x): string => $S::classifyAlert($ricoh($x))['category'], ['Remplacer PCU couleur {30403}', 'Remplacer unité de charge {30410}', 'Remplacer rouleau alim. : mag. 2 {30433}']), ['maintenance', 'maintenance', 'maintenance']);
$check('Ricoh, « Replacement Soon Required »', $S::classifyAlert($ricoh('Replacement Soon Required: Fuser Oil Unit {39999}'))['category'], 'maintenance');
$check('Ricoh à badge, entre deux utilisateurs : une information, rien d\'autre', $lecture([$ricoh('Key Card not inserted {40911}', 3, 3)], '0300', 5), ['info Key Card not inserted {40911}']);
$check('… avec un bac vide : deux informations', $lecture([$ricoh('Key Card not inserted {40911}', 3, 3), $tray], '0300', 5), ['info Key Card not inserted {40911}', 'info Bac papier vide']);
// Xerox et Kyocera : sévérité 5, un avertissement qui dure.
$check('Xerox, un bac vide (sévérité 5) : information', $lecture([['sev' => 5, 'train' => 3, 'grp' => 8, 'grpi' => 4, 'code' => 13, 'desc' => 'Tray 4 is out of paper. Printing is degraded']], '0000', 3), ['info Bac papier vide']);
$check('Xerox, bac de récupération presque plein (sévérité 5) : entretien', $S::classifyAlert(['sev' => 5, 'train' => 3, 'grp' => 11, 'grpi' => 10, 'code' => 14, 'desc' => 'Waste Toner Cartridge R5 is Nearly Full'])['category'], 'maintenance');
$check('Kyocera, toner presque vide (sévérité 5), sans texte : consommable, une seule ligne', $lecture([['sev' => 5, 'train' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1104, 'desc' => '']], '2000', 3), ['supply Toner presque vide']);
$check('Kyocera, four froid en veille (sévérité 5) : rien', $lecture([['sev' => 5, 'train' => 1, 'grp' => 10, 'grpi' => 1, 'code' => 1001, 'desc' => '']], '0000', 2), []);
$check('sévérité 5, bac de sortie plein : seul l\'état d\'erreur le dit', $lecture([['sev' => 5, 'grp' => 9, 'code' => 903]], '0000', 3), []);
$check('tambour en fin de vie : ne cache pas « entretien préventif en retard »', $lecture([['sev' => 5, 'grp' => 11, 'grpi' => 2, 'code' => 10]], '0002', 3, [['i' => '1.2', 'desc' => 'Black Drum']]),
    ['maintenance Black Drum : fin de vie proche', 'maintenance Entretien préventif en retard']);
$check('sévérité 5, bourrage : toujours ignoré, l\'état d\'erreur le dit', $lecture([['sev' => 5, 'grp' => 13, 'code' => 8]], '0400', 5), ['blocking Bourrage papier']);
// Toshiba : le texte seul.
foreach ([
    ['Fuser Error - Please Contact Service Technician.', 'service'], ['Call for Service', 'service'], ['Veuillez contacter le service.', 'service'], ['Contactez le technicien', 'service'],
    ['Time for periodic maintenance', 'maintenance'], ['Durée de la maintenance périodique', 'maintenance'], ['Dispose of used toner', 'maintenance'], ['Retirez le toner usagé', 'maintenance'],
    ['Periodic maintenance completed', 'info'], ['Entretien périodique effectué', 'info'], ['Maintenance périodique dans 2000 pages', 'info'],
    ['Contactez votre service informatique', 'info'], ['Do not call service', 'info'], ['Replace toner. Call service to order', 'info'], ['Supplies Order Call failed', 'info'], ['The service ink container in the duplex module is full.', 'maintenance'],
    ['Replace Document Feeder Kit', 'maintenance'], ['Paper jam in the document feeder rollers', 'info'], ['Black Toner Near Empty - Please Prepare New Toner Cartridge.', 'info'],
] as [$text, $category]) {
    $check("texte seul : « {$text} »", $S::classifyAlert(['sev' => 4, 'train' => 1, 'grp' => 5, 'code' => 1, 'desc' => $text])['category'], $category);
}
$check('tampon encreur, « contact Epson Support » : reste un entretien', $S::classifyAlert(['sev' => 4, 'grp' => 5, 'code' => 1, 'desc' => 'Ink pad is nearly full. Contact Epson Support.'])['category'], 'maintenance');
// HP, Brother, Epson : veille, repos, lignes vides.
foreach (['Sleep Mode', 'Sleep mode is on.', 'Idle', 'Energiesparen', 'Genuine HP Cartridge Installed', 'Genuine HP supplies installed'] as $text) {
    $check("état normal : « {$text} »", $S::classifyAlert(['sev' => 4, 'train' => 1, 'grp' => 5, 'code' => 2, 'desc' => $text]), null);
}
$check('ligne vide (code 2, sévérité « autre ») : rien', $S::classifyAlert(['sev' => 1, 'train' => 1, 'grp' => 1, 'grpi' => -1, 'code' => 2, 'desc' => '']), null);
$check('ligne entièrement à zéro : rien', $S::classifyAlert(['sev' => 0, 'train' => 0, 'grp' => 0, 'grpi' => 0, 'code' => 0, 'desc' => '']), null);
$check('« Genuine HP cartridge not installed » : pas un état normal', $S::classifyAlert(['sev' => 4, 'grp' => 5, 'code' => 2, 'desc' => 'Genuine HP cartridge not installed'])['category'], 'info');
$check('sans code ni texte, mais critique et « technicien » : gardée', $S::classifyAlert(['sev' => 3, 'train' => 5, 'grp' => 10, 'desc' => ''])['category'], 'service');
$check('ligne à zéro dite critique : rien non plus', $S::classifyAlert(['sev' => 3, 'grp' => 0, 'code' => 0, 'desc' => '']), null);
$check('sans texte mais critique, code « autre » : gardée', $S::classifyAlert(['sev' => 3, 'grp' => 5, 'code' => 1, 'desc' => ''])['category'], 'blocking');
$check('sans texte mais code normalisé : gardée', $S::classifyAlert(['sev' => 1, 'grp' => 13, 'code' => 8, 'desc' => ''])['label'], 'Bourrage papier');
$check('« Sleep mode error » : pas un état normal', $S::classifyAlert(['sev' => 4, 'grp' => 5, 'code' => 1, 'desc' => 'Sleep mode error'])['category'], 'info');

// ── Consommables que l'agent ne range pas ──
$check('« Waste Toner Box » déclaré « autre » : Corbeille (wastetoner)', $F::propertyFor(['type' => 1, 'desc' => 'Waste Toner Box']), 'wastetoner');
$check('« Drum Black » déclaré « autre » : tambour noir', $F::propertyFor(['type' => 1, 'desc' => 'Drum Black']), 'drumblack');
$check('« Tambour Cyan » : tambour cyan', $F::propertyFor(['type' => 1, 'desc' => 'Tambour Cyan']), 'drumcyan');
$check('« Unité de fixation » : kit de fusion', $F::propertyFor(['type' => 2, 'desc' => 'Unité de fixation']), 'fuserkit');
$check('« Fuser Kit » de type « autre » : déjà rangé par l\'agent, rien', $F::propertyFor(['type' => 1, 'desc' => 'Fuser Kit']), null);
$check('bac de récupération de type 4 : déjà rangé par l\'agent, rien', $F::propertyFor(['type' => 4, 'desc' => 'Toner Collection Unit']), null);
$check('toner noir de type 3 : déjà rangé par l\'agent, rien', $F::propertyFor(['type' => 3, 'desc' => 'Black Toner']), null);
$check('« Black Imaging Unit » : tambour noir', $F::propertyFor(['type' => 1, 'desc' => 'Black Imaging Unit']), 'drumblack');
$check('« Trommel Gelb » : tambour jaune', $F::propertyFor(['type' => 1, 'desc' => 'Trommel Gelb']), 'drumyellow');
$check('bac de chutes de perforation : rien', $F::propertyFor(['type' => 1, 'desc' => 'Punch Waste Box']), null);
$check('description inconnue : rien', $F::propertyFor(['type' => 1, 'desc' => 'Rouleau de prise']), null);
$check('valeur 40 sur 100 : « 40 »', $F::valueFor(['level' => 40, 'max' => 100]), '40');
$check('valeur 1500 sur 6000 : « 25 » (comme l\'agent, arrondi par défaut)', $F::valueFor(['level' => 1500, 'max' => 6000]), '25');
$check('niveau -2 : WARNING', $F::valueFor(['level' => -2, 'max' => 100]), 'WARNING');
$check('niveau -3 : OK', $F::valueFor(['level' => -3, 'max' => 100]), 'OK');
$check('maximum inconnu : rien', $F::valueFor(['level' => 10, 'max' => -2]), null);

// ── Rangement des lignes (base simulée) : deux messages d'un même code « autre » sont deux situations ──
class PgBase {
    public array $rows = [];
    public function insert($table, array $row): bool { $row += ['id' => count($this->rows) + 1, 'date_end' => null, 'date_solved' => null]; $this->rows[$row['id']] = $row; return true; }
    public function update($table, array $set, array $where): bool {
        if ($table === PluginPrintgestionPrinterstatus::EVENTS) { foreach ((array) $where['id'] as $id) { $this->rows[$id] = $set + $this->rows[$id]; } }
        return true;
    }
    public function updateOrInsert(...$args): bool { return true; }
}
$store = new ReflectionMethod($S, 'storeReading');
$read  = static function (array $alerts) use ($S, $store): void {
    global $DB;
    $open = $seen = [];
    foreach ($DB->rows as $row) {
        if ($row['date_end'] === null) { $open[$row['signature']] = $row; }
    }
    $store->invokeArgs(null, [['id' => 1, 'entities_id' => 0, 'is_recursive' => 0], 1, ['ok' => true, 'alerts' => $alerts], 4, ['id' => 1], $open, &$seen, null]);
};
$state = static fn(): array => array_values(array_map(static fn(array $r): string => $r['label'] . '|' . $r['category'] . '|' . ($r['date_end'] ? 'fermée' : 'ouverte') . '|' . ($r['date_alert'] ? 'alerte' : '-'), $GLOBALS['DB']->rows));
PluginPrintgestionSnmpadapter::$levels = [];
$msg = static fn(string $text, int $sev = 4, ?int $age = null): array => ['sev' => $sev, 'train' => 3, 'grp' => 5, 'grpi' => 1, 'code' => 1, 'desc' => $text, 'age' => $age];
$DB = new PgBase();
$read([$msg('Black toner low', 4, 6 * 86400)]);
$read([$msg('Paper jam in tray 2', 3, 120)]);
$check('toner bas puis bourrage récent, même code : deux lignes, pas d\'alerte', $state(), ['Black toner low|info|fermée|-', 'Paper jam in tray 2|blocking|ouverte|-']);
$DB = new PgBase();
$read([$msg('Black toner low'), $msg('Waste toner box full')]);
$check('toner bas et bac plein ensemble, même code : le bac plein alerte', $state(), ['Black toner low|info|ouverte|-', 'Waste toner box full|maintenance|ouverte|alerte']);
$read([$msg('Black toner low'), $msg('Waste toner box full')]);
$check('relecture : rien de nouveau', count($DB->rows), 2);
$DB = new PgBase();
$DB->insert('', ['signature' => 'A:5:1:1:0', 'category' => 'info', 'label' => 'Replace Drum', 'description' => 'Replace Drum', 'date_begin' => date('Y-m-d H:i:s', time() - 9 * 86400), 'date_alert' => null]);
$read([$msg('Replace Drum')]);
$check('ligne ouverte avant la mise à jour : gardée, reclassée, en alerte', $state(), ['Replace Drum|maintenance|ouverte|alerte']);
$DB = new PgBase();
$DB->insert('', ['signature' => 'A:11:5:13:0', 'category' => 'supply', 'label' => 'Waste Toner : vide', 'description' => null, 'date_begin' => date('Y-m-d H:i:s', time() - 9 * 86400), 'date_alert' => null]);
$store->invokeArgs(null, [['id' => 1, 'entities_id' => 0, 'is_recursive' => 0], 1, ['ok' => true, 'alerts' => [['sev' => 3, 'grp' => 11, 'grpi' => 5, 'code' => 13]], 'supplies' => [['i' => '1.5', 'class' => 4, 'type' => 4, 'desc' => 'Waste Toner']]], 4, ['id' => 1], ['A:11:5:13:0' => $DB->rows[1]], &$seen2, null]);
$check('bac plein déjà ouvert avant la mise à jour : entretien, en alerte', $state(), ['Bac de récupération plein|maintenance|ouverte|alerte']);

$last = $since = $answer = null;
$gap  = 0;
$hr = static function (string $errors, int $device, array $alerts, array $more = []) use ($S, $store, &$last, &$since, &$answer, &$gap): void {
    global $DB;
    $open = $seen = [];
    foreach ($DB->rows as $row) { if ($row['date_end'] === null) { $open[$row['signature']] = $row; } }
    $known   = ['id' => 1, 'hr_device' => $last, 'service_since' => $since, 'date_answer' => $answer ?? date('Y-m-d H:i:s', time() - 3600)];
    $reading = $more + ['ok' => true, 'alerts' => $alerts, 'hr' => ['errors' => $errors, 'device' => $device]];
    $since   = $reading['service_since'] = $S::serviceSince($reading, $known, time());
    $store->invokeArgs(null, [['id' => 1, 'entities_id' => 0, 'is_recursive' => 0], 1, $reading, 4, $known, $open, &$seen, null, 24]);
    $last = $device;
};
// Le temps passe : débuts des lignes et de la demande d'intervention reculés d'autant.
$later = static function (int $hours) use (&$since): void {
    foreach ($GLOBALS['DB']->rows as $id => $row) { $GLOBALS['DB']->rows[$id]['date_begin'] = date('Y-m-d H:i:s', strtotime($row['date_begin']) - $hours * 3600); }
    $since = $since === null ? null : date('Y-m-d H:i:s', strtotime($since) - $hours * 3600);
};
$start = static function (?int $device = null) use (&$last, &$since, &$answer): void { $GLOBALS['DB'] = new PgBase(); $last = $device; $since = $answer = null; };
// Papier : une information, une seule ligne, que l'imprimante tourne encore ou non, et quelle que soit la durée.
$start();
$hr('0000', 3, [$tray]); $hr('4000', 5, [$tray]); $later(300); $hr('4000', 5, [$tray]);
$check('bac vide depuis des jours, puis plus de papier du tout : une ligne, jamais d\'alerte', $state(), ['Plus de papier|info|ouverte|-']);
$hr('0000', 3, []);
$check('papier remis : la ligne se ferme seule', $state(), ['Plus de papier|info|fermée|-']);
// Une ligne de papier ouverte et en alerte avant la 1.0.6 perd son alerte et garde son début.
foreach (['A:8:2:808:0' => 'blocking', 'A:8:2:808:0:info' => 'info'] as $signature => $category) {
    $start(5); $begin = date('Y-m-d H:i:s', time() - 6 * 86400);
    $DB->insert('', ['signature' => $signature, 'category' => $category, 'label' => 'Plus de papier', 'description' => 'No Paper Tray2', 'date_begin' => $begin, 'date_alert' => $category === 'blocking' ? $begin : null]);
    $hr('0000', 5, [['sev' => 3] + $tray]);
    $check("ligne « {$category} » d'avant la 1.0.6 : une information, même début", [$state(), $DB->rows[1]['date_begin'], $DB->rows[1]['signature']], [['Plus de papier|info|ouverte|-'], $begin, 'A:8:2:808:0']);
}

// Le relevé de décembre : cinq lignes pour un bac 2 vide. Il en reste deux, des informations, et rien ne s'alerte.
$bac2   = ['sev' => 3, 'train' => 3, 'grp' => 8, 'grpi' => 2, 'loc' => 11205, 'code' => 13, 'desc' => 'Bac 2 vide', 'age' => 6 * 86400];
$charge = ['sev' => 3, 'train' => 3, 'grp' => 5, 'grpi' => 1, 'loc' => 41226, 'code' => 1, 'desc' => 'Charger Bac 2', 'age' => 6 * 86400];
$paused = ['sev' => 3, 'train' => 1, 'grp' => 5, 'grpi' => 1, 'loc' => 0, 'code' => 22, 'desc' => 'Paused', 'age' => 8 * 60];
$cinq   = [$bac2, $charge, $paused];
$start(5); $begin = date('Y-m-d H:i:s', time() - 6 * 86400);
foreach ([['B:serviceRequested', 'service', 'Intervention demandée', null, 480, true], ['B:lowPaper', 'info', 'Papier bientôt épuisé', null, 480, false],
    ['A:8:2:13:11205', 'blocking', 'Plus de papier', 'Bac 2 vide', 6 * 86400, false], ['A:5:1:22:0', 'blocking', 'Imprimante : hors ligne', 'Paused', 480, true],
    [$S::classifyAlert($charge)['signature'], 'blocking', 'Charger Bac 2', 'Charger Bac 2', 6 * 86400, true]] as [$sig, $cat, $label, $desc, $ago, $alerted]) {
    $DB->insert('', ['signature' => $sig, 'category' => $cat, 'label' => $label, 'description' => $desc, 'date_begin' => date('Y-m-d H:i:s', time() - $ago), 'date_alert' => $alerted ? date('Y-m-d H:i:s') : null]);
}
$hr('8300', 5, $cinq);
$check('cinq lignes pour un bac vide : deux informations restent, aucune alerte', $state(), ['Intervention demandée|service|fermée|alerte', 'Papier bientôt épuisé|info|fermée|-',
    'Plus de papier|info|ouverte|-', 'Imprimante : hors ligne|blocking|fermée|alerte', 'Charger Bac 2|info|ouverte|-']);
$later(47); $hr('8300', 5, $cinq);
$check('… 47 h plus tard : toujours rien', count($DB->rows), 5);
$later(2); $hr('8300', 5, $cinq);
$check('… au-delà de 48 h d\'« intervention demandée » : une seule alerte', array_slice($state(), 5), ['Intervention demandée depuis plus de 48 h|service|ouverte|alerte']);
$hr('0000', 3, []);
$check('… papier remis : tout se ferme', array_filter($state(), static fn(string $l): bool => str_contains($l, 'ouverte')), []);
$start(); $hr('8300', 5, $cinq);
$check('le même relevé sur une imprimante neuve : deux informations', $state(), ['Plus de papier|info|ouverte|-', 'Charger Bac 2|info|ouverte|-']);
$hr('0100', 5, []);
$check('papier remis, l\'intervention reste demandée : une vraie panne, alertée tout de suite', array_slice($state(), 2), ['Intervention demandée|service|ouverte|alerte']);
$start(); $hr('4100', 5, []); $later(62); $answer = date('Y-m-d H:i:s', time() - 62 * 3600); $hr('4100', 5, []); $answer = null; $later(20); $hr('4100', 5, []);
$check('éteinte tout le week-end : les 48 h repartent du lundi', $state(), ['Plus de papier|info|ouverte|-']);
$later(30); $hr('4100', 5, []);
$check('… puis l\'alerte vient', array_slice($state(), 1), ['Intervention demandée depuis plus de 48 h|service|ouverte|alerte']);

// « Intervention demandée » : ce qui l'explique, et ce qui ne l'explique jamais.
$check('hors ligne n\'explique rien : intervention', $lecture([$paused], '0300', 5), ['info En pause, mais joignable', 'service Intervention demandée']);
$check('un bac vide en simple avertissement non plus', $lecture([$tray], '0100', 5), ['info Bac papier vide', 'service Intervention demandée']);
$check('ni l\'état « un bac est vide »', $lecture([], '0104', 5), ['service Intervention demandée', 'info Bac papier vide']);
$check('ni un toner vide', $lecture([['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1101]], '0300', 5), ['supply Toner vide', 'service Intervention demandée']);
$check('ni un tambour en fin de vie', $lecture([['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1112]], '0100', 5), ['maintenance Tambour : fin de vie atteinte', 'service Intervention demandée']);
$check('ni un message inconnu', $lecture([$hp('50.2F.00')], '0300', 5), ['blocking 50.2F.00', 'service Intervention demandée']);
$check('un bourrage, oui : il a sa propre alerte', $lecture([$jamA = ['sev' => 3, 'grp' => 13, 'code' => 8]], '0700', 5), ['blocking Bourrage papier']);
$check('une panne et un bac vide : la panne alerte', $lecture([$bac2, ['sev' => 3, 'grp' => 10, 'code' => 30]], '0300', 5), ['info Plus de papier', 'service Panne']);
$check('« plein » n\'est du papier qu\'au bac de sortie', array_map(static fn(int $g): string => $S::classifyAlert(['sev' => 3, 'grp' => $g, 'code' => 15])['category'], [9, 5, 10, 12]), ['info', 'blocking', 'blocking', 'blocking']);

// Une vraie demande d'intervention ne disparaît pas parce qu'on ouvre le capot ou qu'un bac se vide ensuite.
$cover = ['sev' => 3, 'train' => 3, 'grp' => 6, 'grpi' => 1, 'code' => 3, 'desc' => 'Cover open', 'age' => null];
$start(); $hr('0100', 5, []); $later(3); $hr('0900', 5, [$cover]); $hr('0100', 5, []);
$check('capot ouvert pendant une panne : la même ligne continue', $state(), ['Intervention demandée|service|ouverte|alerte', 'Capot ouvert|blocking|fermée|-']);
$later(3); $hr('4100', 5, [['sev' => 3, 'age' => 600] + $bac2]);
$check('… un bac se vide ensuite : elle continue aussi', $state()[0], 'Intervention demandée|service|ouverte|alerte');
$start(); $hr('4100', 5, []); $later(50); $hr('4100', 5, []); $DB->rows[2]['date_solved'] = date('Y-m-d H:i:s'); $hr('4100', 5, [$cover]);
$check('« Solutionné » tient : pas de ligne neuve', [count(array_filter($DB->rows, static fn($r): bool => $r['label'] !== 'Capot ouvert')), $DB->rows[2]['date_end']], [2, null]);

// Un bac déjà vide à côté d'une panne ne l'explique pas quand il devient critique ; il peut alterner, la ligne reste.
$opened = static fn(string $label): array => array_values(array_filter($state(), static fn(string $l): bool => str_starts_with($l, $label)));
$low = ['sev' => 4] + $bac2; $crit = ['sev' => 3] + $bac2;
$start(3); $hr('0000', 3, [$low]); $later(144); $hr('0100', 5, [$low]);
foreach ([$crit, $low, $crit, $low, $crit] as $alert) { $later(1); $hr('0100', 5, [$alert]); }
$check('bac vide, puis panne, puis bac critique : une seule alerte, qui reste', $opened('Intervention'), ['Intervention demandée|service|ouverte|alerte']);
$start(3); $hr('0004', 3, []); $later(5); $hr('0104', 5, []); $later(3); $hr('4100', 5, []); $later(1); $hr('4100', 5, []);
$check('le même par l\'état seul', $opened('Intervention'), ['Intervention demandée|service|ouverte|alerte']);
// L'alerte des 48 h ne se referme pas pour un week-end éteint ou un relevé en marche.
foreach (['éteinte 62 h' => 62, 'un relevé en marche' => 0] as $what => $off) {
    $start(5); $hr('4100', 5, []); $later(50); $hr('4100', 5, []);
    if ($off) { $later($off); $answer = date('Y-m-d H:i:s', time() - $off * 3600); } else { $later(1); $hr('4100', 3, []); $later(1); }
    $hr('4100', 5, []); $answer = null; $later(1); $hr('4100', 5, []);
    $check("alerte des 48 h, puis {$what} : la même ligne", $opened('Intervention'), ['Intervention demandée depuis plus de 48 h|service|ouverte|alerte']);
}
// Relevé une fois par jour, un jour manqué ; et deux secondes plus tôt que la veille.
$start(); $hr('4100', 5, []); $later(24); $hr('4100', 5, []); $later(48); $answer = date('Y-m-d H:i:s', time() - 48 * 3600); $hr('4100', 5, []); $answer = null;
$check('relevé par jour, un manqué : l\'alerte des 48 h vient', $opened('Intervention'), ['Intervention demandée depuis plus de 48 h|service|ouverte|alerte']);
$start(); $hr('0000', 5, [$jamA]); $DB->rows[1]['date_begin'] = date('Y-m-d H:i:s', time() - 86400 + 2); $hr('0000', 5, [$jamA]);
$check('bourrage de la veille, relevé deux secondes plus tôt : alerte', $state(), ['Bourrage papier|blocking|ouverte|alerte']);
// État non lu une fois : rien ne se ferme, rien ne repart de zéro.
foreach ([['', 5], ['', 0]] as [$empty, $device]) {
    $start(); $hr('0400', 5, []); $later(12); $hr($empty, $device, []); $last = 5; $later(12); $hr('0400', 5, []);
    $check("bourrage par l'état, un relevé sans état (marche {$device}) : une ligne, alerte à 24 h", $state(), ['Bourrage papier|blocking|ouverte|alerte']);
    $start(); $hr('4100', 5, []); $later(24); $hr($empty, $device, []); $last = 5; $later(25); $hr('4100', 5, []);
    $check("papier et intervention, un relevé sans état (marche {$device}) : l'alerte vient à 48 h", $opened('Intervention'), ['Intervention demandée depuis plus de 48 h|service|ouverte|alerte']);
}
$start(); $hr('0400', 5, []); $later(3); $hr('', 3, []);
$check('état vide, imprimante en marche : plus rien, la ligne se ferme', $state(), ['Bourrage papier|blocking|fermée|-']);
// Base de la 1.0.5 : la fausse intervention se ferme, un bourrage « technicien » attend ses 24 h, l'arrêt sur un toner continue.
$start(5); $ago = static fn(int $h): string => date('Y-m-d H:i:s', time() - $h * 3600);
$DB->insert('', ['signature' => 'B:serviceRequested', 'category' => 'service', 'label' => 'Intervention demandée', 'description' => null, 'date_begin' => $ago(5), 'date_alert' => $ago(5)]);
$DB->insert('', ['signature' => 'A:8:2:13:11205', 'category' => 'blocking', 'label' => 'Plus de papier', 'description' => 'Bac 2 vide', 'date_begin' => $ago(6), 'date_alert' => $ago(1)]);
$hr('4100', 5, [['age' => 6 * 3600] + $low]);
$check('1.0.5, bac vide en avertissement et « plus de papier » : l\'intervention se ferme', $state(), ['Intervention demandée|service|fermée|alerte', 'Plus de papier|info|ouverte|-']);
$start(5); $DB->insert('', ['signature' => 'A:13:1:8:0', 'category' => 'service', 'label' => 'Bourrage papier', 'description' => null, 'date_begin' => $ago(1), 'date_alert' => $ago(1)]);
$hr('0000', 5, [['train' => 5, 'grpi' => 1] + $jamA]);
$check('1.0.5, bourrage « technicien » d\'une heure : plus d\'alerte avant 24 h', $state(), ['Bourrage papier|blocking|ouverte|-']);
$empty = ['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1101];
$start(5); $DB->insert('', ['signature' => 'B:offline', 'category' => 'blocking', 'label' => 'Hors ligne', 'description' => null, 'date_begin' => $ago(6), 'date_alert' => $ago(2)]);
$hr('0200', 5, [$empty]);
$check('1.0.5, « hors ligne » sur un toner vide : la même alerte continue', $state()[0], 'Imprimante à l\'arrêt|blocking|ouverte|alerte');
$start(5); $hr('0200', 5, []); $later(9); $hr('0200', 5, [$empty]);
$check('une pause ne donne pas son début à l\'arrêt', [$opened('En pause'), $opened('Imprimante')], [['En pause, mais joignable|info|fermée|-'], ['Imprimante à l\'arrêt|blocking|ouverte|-']]);
// Ricoh lève « intervention demandée » et « hors ligne » à chaque arrêt : son message décide seul.
$check('Ricoh, « Offline » critique : en pause, rien d\'autre', $lecture([$ricoh('Offline {10002}', 3, 3, 1, 5)], '0300', 5), ['info En pause, mais joignable']);
$check('Bourrage en sévérité « autre » ou avertissement : il explique la demande', [$lecture([['sev' => 1] + $jamA], '0100', 5), $lecture([['sev' => 4] + $jamA], '0100', 5)], [['blocking Bourrage papier'], ['blocking Bourrage papier']]);

// Bourrage et capot : 24 h. Pièce absente et message inconnu : 4 h.
foreach ([['Bourrage papier', ['sev' => 3, 'grp' => 13, 'grpi' => 1, 'code' => 8], 23, 2], ['Capot ouvert', $cover, 23, 2], ['Paper jam in tray 2', $msg('Paper jam in tray 2', 3), 23, 2],
    ['Unité de fusion absente', ['sev' => 3, 'grp' => 10, 'grpi' => 1, 'code' => 1118], 3, 2], ['Carte réseau absente', $msg('Carte réseau absente', 3), 3, 2]] as [$label, $alert, $before, $after]) {
    $start(); $hr('0000', 5, [$alert]); $later($before); $hr('0000', 5, [$alert]);
    $first = $state(); $later($after); $hr('0000', 5, [$alert]);
    $check("{$label} : rien à {$before} h, une alerte ensuite", [$first, $state()], [["{$label}|blocking|ouverte|-"], ["{$label}|blocking|ouverte|alerte"]]);
}
// Heure de l'alerte non donnée : la sonde rend le temps de marche entier, qui n'est pas la durée du bourrage.
$start(); $hr('0000', 5, [['sev' => 3, 'grp' => 13, 'grpi' => 1, 'code' => 8, 'age' => 30 * 86400]], ['uptime' => 30 * 86400]);
$check('bourrage sans heure de début : le délai part du relevé', $state(), ['Bourrage papier|blocking|ouverte|-']);
$start(); $hr('0000', 5, [['sev' => 3, 'grp' => 13, 'grpi' => 1, 'code' => 8, 'age' => 2 * 86400]], ['uptime' => 30 * 86400]);
$check('bourrage daté de deux jours : alerte', $state(), ['Bourrage papier|blocking|ouverte|alerte']);

// Messages libres : un geste du client est reconnu ; une panne, jamais prise pour du papier.
$gesture = new ReflectionMethod($S, 'gestureOf');
foreach (['paper' => ['Charger Bac 2', 'Charger Bac 2 : Ordinaire, A4', 'Chargez du papier dans le magasin 3', 'Ajoutez du papier', 'Load Tray 2', 'Load Letter paper in Tray 1', 'Tray 2 empty', 'Drawer 1 empty', 'Tiroir 1 vide',
        'Bac 2 vide', 'Plus de papier', 'Out of paper', 'Papier nachlegen', 'Fach 2 leer', 'Cassetto 2 vuoto', 'Bandeja 2 vacía', 'Cargue papel', 'Insert paper in tray 2', 'Insérez du papier dans le bac 1', 'Papier épuisé : magasin 1', 'Paper out', 'Manually feed: Plain, A4', 'Tray 2 empty: Plain, A4. To use another tray, press OK'],
    'size' => ['41.03.B2 Format inattendu dans le bac 2', 'Unexpected size in tray 2', 'Tray 2 size mismatch'],
    'outfull' => ['Bac de sortie plein', 'Output bin full', 'Ausgabefach voll', 'Bac supérieur plein'],
    'jam' => ['Bourrage papier', '13.B2.D1 Paper jam', 'Papierstau', 'No Paper Fed T1', 'No paper feed from cassette 1', 'Incident papier : magasin 1', 'Papier coincé'],
    'open' => ['Capot avant ouvert', 'Front door open', 'Close cover: open', 'Couvercle ouvert : avant', 'Fermez la porte A', 'Close front cover'],
    '' => ['Replace Tray 2 feed roller', 'Tray 2 feed unit abnormal', 'Paper feed trouble: Tray 2', 'Paper feed unit 2 abnormality', 'Feed roller life: tray 2', 'Machine check: tray 2 feed clutch',
        'Tray 2 cannot be used. Load paper in another tray', 'Tray 2 lifting error', 'Erreur de levage du bac 2', 'Moteur du bac 2 : charger', 'Load staples', 'Charger la cartouche noire', 'Residual paper', 'Jamais utilisé',
        'Call service: tray 2 empty', 'SC542 : bac 3 vide', 'E000-0001 / Magasin 3 : plus de papier', 'Door sensor failure, door open', 'Carte réseau absente', '50.2 Fuser',
        'Insert Tray 2', 'Insérez le tiroir 2', 'Insert or close tray 2', 'Fuser overheated. Open front door to cool', 'E000001-0000 Load paper', 'C-D010 Tray 2 empty', '042-325 Tray 2 empty', 'CF000 Add paper',
        'Tray 3 communication lost, load tray 2', 'Bac 2 débranché : charger le bac 1']] as $family => $texts) {
    foreach ($texts as $text) {
        $check("message « {$text} » : " . ($family ?: 'pas un geste'), $gesture->invoke(null, $text), $family);
    }
}
$check('« Charger Bac 2 » au niveau technicien : reste une information', $S::classifyAlert(['train' => 5] + $charge)['category'], 'info');
$check('bourrage au niveau technicien : reste un blocage', $S::classifyAlert(['sev' => 3, 'train' => 5, 'grp' => 13, 'code' => 8])['category'], 'blocking');
$check('« Paper jam » au niveau technicien, simple avertissement : un blocage aussi', $pick($S::classifyAlert(['train' => 5] + $msg('Paper jam in tray 2')), ['category', 'family']), ['category' => 'blocking', 'family' => 'jam']);
$check('bac tiré par une panne (812) : intervention', $S::classifyAlert(['sev' => 3, 'train' => 5, 'grp' => 8, 'code' => 812])['category'], 'service');

// Une imprimante qui alterne « arrêtée » et « en marche » : une seule alerte, pas une par relevé.
$start();
foreach ([5, 3, 5, 3, 5, 3] as $device) { $hr('0100', $device, []); }
$check('alternance arrêtée / en marche : une seule alerte', $state(), ['Intervention demandée|service|ouverte|alerte']);
// Le premier relevé en marche tient une ligne d'arrêt déjà ouverte ; il n'en crée jamais, et n'en met aucune en alerte.
$jam  = ['sev' => 3, 'train' => 3, 'grp' => 13, 'grpi' => 1, 'code' => 8, 'desc' => 'Paper jam', 'age' => null];
$start();
$hr('0400', 5, [$jam]); $hr('0100', 3, []);
$check('bourrage dégagé, puis veille avec « intervention demandée » : une information, aucune alerte', $state(), ['Bourrage papier|blocking|fermée|-', 'Intervention demandée|info|ouverte|-']);
$start();
$hr('0000', 3, [$tray]); $hr('0400', 5, [$tray, $jam]); $hr('0000', 3, [$tray]);
$check('bac vide, bourrage passager : deux lignes, aucune alerte', $state(), ['Bac papier vide|info|ouverte|-', 'Bourrage papier|blocking|fermée|-']);
$start();
$hr('0004', 5, []); $later(5); $hr('4004', 5, []); $hr('0004', 3, []);
$check('état seul, « bac vide » puis « plus de papier » : la même ligne', $state(), ['Bac papier vide|info|ouverte|-']);
// Lignes ouvertes par la version d'avant : la mise à jour les corrige au relevé suivant.
$start(3);
$DB->insert('', ['signature' => 'B:serviceRequested', 'category' => 'service', 'label' => 'Intervention demandée', 'description' => null, 'date_begin' => date('Y-m-d H:i:s', time() - 86400), 'date_alert' => date('Y-m-d H:i:s')]);
$hr('0100', 3, [$sleep]);
$check('fausse intervention d\'avant la mise à jour : fermée, une information la remplace', $state(), ['Intervention demandée|service|fermée|alerte', 'Intervention demandée|info|ouverte|-']);
$hr('0100', 5, [$sleep]);
$check('… et une vraie revient tout de suite si l\'imprimante s\'arrête', $state(), ['Intervention demandée|service|fermée|alerte', 'Intervention demandée|info|fermée|-', 'Intervention demandée|service|ouverte|alerte']);
$start(5);
$size = ['sev' => 3, 'train' => 3, 'grp' => 8, 'grpi' => 1, 'code' => 813, 'desc' => 'Load A4'];
$DB->insert('', ['signature' => 'A:8:1:813:0:' . substr(sha1('loada'), 0, 8), 'category' => 'blocking', 'label' => 'Load A4', 'description' => 'Load A4', 'date_begin' => date('Y-m-d H:i:s', time() - 6 * 3600), 'date_alert' => date('Y-m-d H:i:s')]);
$hr('0000', 5, [$size]);
$check('code appris depuis : la ligne ouverte garde son début, et n\'est plus une alerte', $state(), ['Format de papier indisponible|info|ouverte|-']);
$start(3);
PluginPrintgestionSnmpadapter::$levels = ['drumblack' => ['usable' => true, 'value' => 40, 'type' => 'percent']];
$pcu = $ricoh('Near Replacing: Black PCU {30426}');
$DB->insert('', ['signature' => $S::classifyAlert($pcu)['signature'], 'category' => 'service', 'label' => $pcu['desc'], 'description' => $pcu['desc'], 'date_begin' => date('Y-m-d H:i:s', time() - 86400), 'date_alert' => date('Y-m-d H:i:s')]);
$hr('0000', 3, [$pcu]);
$check('pièce Ricoh déjà suivie par son niveau : l\'ancienne alerte tombe', $state(), ['Near Replacing: Black PCU {30426}|maintenance|ouverte|-']);
PluginPrintgestionSnmpadapter::$levels = [];

// ── Durées ──
$check('3 minutes', $S::formatDuration(180), '3 min');
$check('2 h 10', $S::formatDuration(7800), '2 h 10');
$check('4 j', $S::formatDuration(4 * 86400 + 3600), '4 j');

echo $failures === 0 ? "\nTout est bon.\n" : "\n{$failures} échec(s).\n";
exit($failures === 0 ? 0 : 1);
