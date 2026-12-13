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

// ── Durées ──
$check('3 minutes', $S::formatDuration(180), '3 min');
$check('2 h 10', $S::formatDuration(7800), '2 h 10');
$check('4 j', $S::formatDuration(4 * 86400 + 3600), '4 j');

echo $failures === 0 ? "\nTout est bon.\n" : "\n{$failures} échec(s).\n";
exit($failures === 0 ? 0 : 1);
