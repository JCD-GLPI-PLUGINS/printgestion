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
$check('plus de papier dans un bac (13, groupe 8) : blocage', $pick($S::classifyAlert(['sev' => 3, 'grp' => 8, 'grpi' => 2, 'code' => 13]), ['category', 'label']),
    ['category' => 'blocking', 'label' => 'Plus de papier']);
$check('papier bientôt fini (12, groupe 8) : information', $S::classifyAlert(['sev' => 4, 'grp' => 8, 'code' => 12])['category'], 'info');
$seen2 = [];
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
    [809, 'blocking', 'Changement de papier demandé'], [810, 'blocking', 'Alimentation manuelle demandée'], [811, 'service', 'Défaut de positionnement du bac'],
    [812, 'service', "Défaut d'élévation du bac"], [813, 'blocking', 'Format de papier indisponible'], [815, 'blocking', 'Bourrage papier'],
    [817, 'maintenance', "Rouleau d'entraînement : fin de vie proche"], [907, 'service', 'Panne du bac de sortie'], [1118, 'blocking', 'Unité de fusion absente'],
    [1306, 'blocking', 'Bourrage papier'], [1323, 'blocking', 'Bac de sortie plein'],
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
$check('le même, « plus de papier » dans l\'état : blocage, une seule ligne', $lecture([$tray], '4000', 5), ['blocking Plus de papier']);
$check('… même si l\'état général dit seulement « en alerte »', $lecture([$tray], '4000', 3), ['blocking Plus de papier']);
$check('… et le délai part de l\'arrêt, pas du jour où le bac s\'est vidé', $S::interpret(['alerts' => [$tray], 'hr' => ['errors' => '4000', 'device' => 5]])[0]['age'], null);
$check('imprimante arrêtée, rien d\'autre ne l\'explique : blocage', $lecture([$tray], '0000', 5), ['blocking Plus de papier']);
$check('arrêtée par un bourrage : le bac vide reste une information', $lecture([$tray, ['sev' => 3, 'grp' => 13, 'code' => 8]], '0400', 5), ['info Bac papier vide', 'blocking Bourrage papier']);
$check('arrêtée faute de toner : le bac vide reste une information', $lecture([$tray], '1000', 5), ['info Bac papier vide', 'supply Toner vide']);
$check('plus de papier, critique : blocage', $lecture([['sev' => 3] + $tray], '0000', 3), ['blocking Plus de papier']);
$check('sévérité non dite, état inconnu : blocage, comme avant', $lecture([['sev' => 1] + $tray]), ['blocking Plus de papier']);
$check('sévérité non dite, imprimante en marche : information', $lecture([['sev' => 1] + $tray], '0000', 2), ['info Bac papier vide']);
$check('état seul, un bac vide (0004), en marche : information', $lecture([], '0004', 3), ['info Bac papier vide']);
$check('état seul, un bac vide (0004), arrêtée : blocage', $lecture([], '0004', 5), ['blocking Plus de papier']);
$check('état seul, plus de papier et bac vide : une seule ligne', $lecture([], '4004', 5), ['blocking Plus de papier']);
$check('état seul, un bac vide (0004), état général inconnu : blocage, comme avant', $lecture([], '0004'), ['blocking Bac papier vide']);
$check('bac vide dit en avertissement, état général inconnu : information', $lecture([$tray]), ['info Bac papier vide']);
$check('état général inconnu mais au repos (hrPrinterStatus 3) : en marche', array_column($S::interpret(['alerts' => [], 'hr' => ['errors' => '0104', 'printer' => 3]]), 'category'), ['info', 'info']);
$check('arrêtée faute de papier, toner presque vide « critique » : blocage quand même', $lecture([$tray, ['sev' => 3, 'grp' => 11, 'grpi' => 1, 'code' => 1104]], '0000', 5), ['blocking Plus de papier', 'supply Toner presque vide']);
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
$check('hors ligne seule : toujours un blocage', $lecture([], '0200', 5), ['blocking Hors ligne']);
// Ricoh : chaque arrêt lève « hors ligne » et « intervention demandée ».
$ricoh = static fn(string $text, int $sev = 4, int $train = 5, int $code = 1, int $grp = 5): array => ['sev' => $sev, 'train' => $train, 'grp' => $grp, 'grpi' => 1, 'code' => $code, 'desc' => $text];
$check('Ricoh, bac de sortie plein : un blocage, rien d\'autre', $lecture([$ricoh('Full: Finisher Shift Tray {40341}', 3, 3, 903, 9)], '0300', 5), ['blocking Bac de sortie plein']);
$check('Ricoh, agrafes épuisées : un blocage, rien d\'autre', $lecture([$ricoh('Need more Staples {40490}', 3, 4)], '0300', 5), ['blocking Need more Staples {40490}']);
$check('Ricoh, appel au technicien : une intervention, rien d\'autre', $lecture([$ricoh('Call Service Center: SC542-0 {40800}', 3)], '0300', 5), ['service Call Service Center: SC542-0 {40800}']);
$check('Ricoh, toner vide : « hors ligne » garde l\'alerte de l\'arrêt', $lecture([$ricoh('Empty: Black Toner {40010}', 3, 4, 1101, 11)], '0300', 5), ['supply Toner vide', 'blocking Hors ligne']);
$check('Ricoh hors ligne : une seule ligne', $lecture([$ricoh('Offline {10002}', 1, 3)], '0200', 5), ['blocking Offline {10002}']);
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

// Bac vide depuis neuf jours : information. L'imprimante s'arrête : une autre ligne, dont le délai part de l'arrêt.
$last = null;
$hr = static function (string $errors, int $device, array $alerts) use ($store, &$last): void {
    global $DB;
    $open = $seen = [];
    foreach ($DB->rows as $row) { if ($row['date_end'] === null) { $open[$row['signature']] = $row; } }
    $store->invokeArgs(null, [['id' => 1, 'entities_id' => 0, 'is_recursive' => 0], 1, ['ok' => true, 'alerts' => $alerts, 'hr' => ['errors' => $errors, 'device' => $device]], 4, ['id' => 1, 'hr_device' => $last], $open, &$seen, null]);
    $last = $device;
};
$DB = new PgBase();
$hr('0000', 3, [$tray]);
$check('bac vide depuis neuf jours, imprimante en marche : pas d\'alerte', $state(), ['Bac papier vide|info|ouverte|-']);
$DB->rows[1]['date_solved'] = date('Y-m-d H:i:s');
$hr('4000', 5, [$tray]);
$check('arrêtée faute de papier : une ligne de blocage, pas encore d\'alerte', $state(), ['Bac papier vide|info|fermée|-', 'Plus de papier|blocking|ouverte|-']);
$DB->rows[2]['date_begin'] = date('Y-m-d H:i:s', time() - 5 * 3600);
$hr('4000', 5, [$tray]);
$check('… depuis cinq heures : alerte, même si l\'information avait été solutionnée', $state(), ['Bac papier vide|info|fermée|-', 'Plus de papier|blocking|ouverte|alerte']);
$hr('0000', 3, [$tray]);
$check('en marche depuis un seul relevé : l\'alerte attend', $state(), ['Bac papier vide|info|fermée|-', 'Plus de papier|blocking|ouverte|alerte']);
$hr('0000', 3, [$tray]);
$check('papier remis dans un autre bac : l\'arrêt reste dans l\'historique, avec son alerte', $state(), ['Bac papier vide|info|fermée|-', 'Plus de papier|blocking|fermée|alerte', 'Bac papier vide|info|ouverte|-']);
// Une imprimante qui alterne « arrêtée » et « en marche » : une seule alerte, pas une par relevé.
$DB = new PgBase(); $last = null;
foreach ([5, 3, 5, 3, 5, 3] as $device) { $hr('0100', $device, []); }
$check('alternance arrêtée / en marche : une seule alerte', $state(), ['Intervention demandée|service|ouverte|alerte']);
// Le premier relevé en marche tient une ligne d'arrêt déjà ouverte ; il n'en crée jamais, et n'en met aucune en alerte.
$later = static function (int $hours): void {
    foreach ($GLOBALS['DB']->rows as $id => $row) { $GLOBALS['DB']->rows[$id]['date_begin'] = date('Y-m-d H:i:s', strtotime($row['date_begin']) - $hours * 3600); }
};
$jam  = ['sev' => 3, 'train' => 3, 'grp' => 13, 'grpi' => 1, 'code' => 8, 'desc' => 'Paper jam', 'age' => null];
$door = ['sev' => 3, 'train' => 3, 'grp' => 6, 'grpi' => 1, 'code' => 3, 'desc' => 'Cover open', 'age' => null];
$DB = new PgBase(); $last = null;
$hr('0400', 5, [$jam]); $hr('0100', 3, []);
$check('bourrage dégagé, puis veille avec « intervention demandée » : une information, aucune alerte', $state(), ['Bourrage papier|blocking|fermée|-', 'Intervention demandée|info|ouverte|-']);
$DB = new PgBase(); $last = null;
$hr('0000', 3, [$tray]); $DB->rows[1]['date_solved'] = date('Y-m-d H:i:s');
$hr('0400', 5, [$tray, $jam]); $hr('0000', 3, [$tray]);
$check('bac vide solutionné, bourrage passager : pas de fausse ligne « Plus de papier »', [$state(), $DB->rows[1]['date_solved'] !== null], [['Bac papier vide|info|ouverte|-', 'Bourrage papier|blocking|fermée|-'], true]);
$DB = new PgBase(); $last = null;
$hr('4000', 5, [$tray]); $later(5); $hr('0000', 3, [$tray]);
$check('elle remarche quand le délai est atteint : pas d\'alerte', $state(), ['Plus de papier|blocking|ouverte|-']);
$hr('0000', 3, [$tray]);
$check('… puis l\'arrêt se ferme', $state(), ['Plus de papier|blocking|fermée|-', 'Bac papier vide|info|ouverte|-']);
$DB = new PgBase(); $last = null;
$hr('0000', 5, [$tray]); $later(3); $hr('0800', 5, [$tray, $door]); $later(2); $hr('0000', 5, [$tray]);
$check('arrêtée faute de papier, capot ouvert un moment : le délai continue, une seule alerte', $state(), ['Plus de papier|blocking|ouverte|alerte', 'Capot ouvert|blocking|fermée|-']);
$DB->rows[1]['date_solved'] = date('Y-m-d H:i:s'); $hr('0800', 5, [$tray, $door]); $hr('0000', 5, [$tray]);
$check('… et « Solutionné » tient aussi', [$DB->rows[1]['date_end'], count($DB->rows)], [null, 3]);
$DB = new PgBase(); $last = null;
$hr('0004', 5, []); $later(5); $hr('0004', 5, []); $hr('4004', 5, []);
$check('état seul, « bac vide » devient « plus de papier » : la même ligne, en alerte', $state(), ['Plus de papier|blocking|ouverte|alerte']);
$hr('0004', 3, []);
$check('… et elle tient au premier relevé en marche', $state(), ['Plus de papier|blocking|ouverte|alerte']);
$hr('0004', 3, []);
$check('… avant de laisser la place à l\'information', $state(), ['Plus de papier|blocking|fermée|alerte', 'Bac papier vide|info|ouverte|-']);
$DB = new PgBase(); $last = null;
$hr('0004', 1, []); $DB->rows[1]['date_solved'] = date('Y-m-d H:i:s'); $hr('4004', 1, []); $later(5); $hr('4004', 1, []);
$check('état seul, « bac vide » solutionné puis plus de papier : une ligne neuve, en alerte', $state(), ['Bac papier vide|blocking|fermée|-', 'Plus de papier|blocking|ouverte|alerte']);
$DB->rows[2]['date_solved'] = date('Y-m-d H:i:s'); $hr('0004', 5, []); $hr('4004', 5, []);
$check('… « Plus de papier » solutionné, encore arrêtée : pas de ligne neuve', count($DB->rows), 2);
// Lignes ouvertes par la version d'avant : la mise à jour les corrige au relevé suivant.
$DB = new PgBase(); $last = 3;
$DB->insert('', ['signature' => 'B:serviceRequested', 'category' => 'service', 'label' => 'Intervention demandée', 'description' => null, 'date_begin' => date('Y-m-d H:i:s', time() - 86400), 'date_alert' => date('Y-m-d H:i:s')]);
$hr('0100', 3, [$sleep]);
$check('fausse intervention d\'avant la mise à jour : fermée, une information la remplace', $state(), ['Intervention demandée|service|fermée|alerte', 'Intervention demandée|info|ouverte|-']);
$hr('0100', 5, [$sleep]);
$check('… et une vraie revient tout de suite si l\'imprimante s\'arrête', $state(), ['Intervention demandée|service|fermée|alerte', 'Intervention demandée|info|fermée|-', 'Intervention demandée|service|ouverte|alerte']);
$DB = new PgBase(); $last = 5;
$size = ['sev' => 3, 'train' => 3, 'grp' => 8, 'grpi' => 1, 'code' => 813, 'desc' => 'Load A4'];
$DB->insert('', ['signature' => 'A:8:1:813:0:' . substr(sha1('loada'), 0, 8), 'category' => 'blocking', 'label' => 'Load A4', 'description' => 'Load A4', 'date_begin' => date('Y-m-d H:i:s', time() - 6 * 3600), 'date_alert' => date('Y-m-d H:i:s')]);
$hr('0000', 5, [$size]);
$check('code appris depuis : la ligne ouverte garde son début et son alerte', $state(), ['Format de papier indisponible|blocking|ouverte|alerte']);
$DB = new PgBase(); $last = 3;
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
