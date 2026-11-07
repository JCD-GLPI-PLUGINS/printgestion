<?php
/**
 * Optimisations du calcul sur un gros parc, sans GLPI (base simulée : fakeglpi.php) — elles ne doivent RIEN changer :
 *
 *   - résolution des cartouches en lot (Snmpmapping::preloadResolutions()) : même résultat, cas par cas, que la
 *     résolution unitaire d'avant (resolveCartridge() sans préchargement), libellés compris ;
 *   - lecture des niveaux limitée aux imprimantes demandées (Snmpadapter::getLevels()) : mêmes niveaux que la lecture
 *     de tout le parc.
 *
 * Usage : php test_resolution.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('FAKE_REAL_SNMP', true);
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
fake_load_plugin($inc);
require_once $inc . '/snmpmapping.class.php';
require_once $inc . '/snmprule.class.php';
require_once $inc . '/snmpadapter.class.php';

$FAILURES = 0;
$check    = fake_check();
$S        = 'PluginPrintgestionSnmpmapping';
$A        = 'PluginPrintgestionSnmpadapter';

fake_reset();
$DB->tables['glpi_printermodels'] = [['id' => 1, 'name' => 'Modèle A'], ['id' => 2, 'name' => 'Modèle B'], ['id' => 3, 'name' => 'Modèle C']];
$DB->tables['glpi_printers'] = [
    ['id' => 1, 'printermodels_id' => 1, 'entities_id' => 1, 'manufacturers_id' => 0], // liaison directe unique
    ['id' => 2, 'printermodels_id' => 2, 'entities_id' => 1, 'manufacturers_id' => 0], // deux liées : celle de l'entité 1
    ['id' => 3, 'printermodels_id' => 2, 'entities_id' => 5, 'manufacturers_id' => 0], // deux liées, aucune de l'entité 5
    ['id' => 4, 'printermodels_id' => 3, 'entities_id' => 1, 'manufacturers_id' => 0], // par type du mapping
    ['id' => 5, 'printermodels_id' => 0, 'entities_id' => 1, 'manufacturers_id' => 0], // sans modèle
    ['id' => 6, 'printermodels_id' => 1, 'entities_id' => 1, 'manufacturers_id' => 0], // propriété sans cartouche
];
$DB->tables['glpi_cartridgeitemtypes'] = [['id' => 7, 'name' => 'Toner couleur']];
$DB->tables['glpi_cartridgeitems'] = [
    ['id' => 10, 'name' => 'TN-A noir', 'entities_id' => 0, 'is_deleted' => 0, 'cartridgeitemtypes_id' => 0],
    ['id' => 20, 'name' => 'TN-B noir XL', 'entities_id' => 1, 'is_deleted' => 0, 'cartridgeitemtypes_id' => 0],
    ['id' => 21, 'name' => 'TN-B noir', 'entities_id' => 0, 'is_deleted' => 0, 'cartridgeitemtypes_id' => 0],
    ['id' => 30, 'name' => 'TN-C cyan', 'entities_id' => 0, 'is_deleted' => 0, 'cartridgeitemtypes_id' => 7],
    ['id' => 31, 'name' => 'TN-C cyan supprimé', 'entities_id' => 0, 'is_deleted' => 1, 'cartridgeitemtypes_id' => 7],
];
$DB->tables['glpi_cartridgeitems_printermodels'] = [
    ['cartridgeitems_id' => 10, 'printermodels_id' => 1], ['cartridgeitems_id' => 20, 'printermodels_id' => 2],
    ['cartridgeitems_id' => 21, 'printermodels_id' => 2], ['cartridgeitems_id' => 30, 'printermodels_id' => 3],
    ['cartridgeitems_id' => 31, 'printermodels_id' => 3],
];
$DB->tables['glpi_plugin_printgestion_cartridge_snmp'] = [
    ['cartridgeitems_id' => 10, 'snmp_property' => 'tonerblack'],
    ['cartridgeitems_id' => 20, 'snmp_property' => 'tonerblack'],
    ['cartridgeitems_id' => 21, 'snmp_property' => 'tonerblack'],
];
$DB->tables['glpi_plugin_printgestion_snmp_mapping'] = [
    ['id' => 1, 'snmp_property' => 'tonerblack', 'cartridgeitemtypes_id' => null, 'toner_color' => 'black'],
    ['id' => 2, 'snmp_property' => 'tonercyan', 'cartridgeitemtypes_id' => 7, 'toner_color' => 'cyan'],
];
$pairs = [];
foreach ([1, 2, 3, 4, 5, 6, 99] as $pid) {
    foreach (['tonerblack', 'tonercyan', 'drumblack', ''] as $property) {
        $pairs[] = [$pid, $property];
    }
}

echo "── Résolution des cartouches : en lot = unitaire ──\n";
$one_by_one = [];
foreach ($pairs as [$pid, $property]) {
    $S::clearResolved();
    $one_by_one["$pid|$property"] = [$S::resolveCartridge($pid, $property), $S::getCartridgeLabelForProperty($pid, $property)];
}
$S::clearResolved();
$S::preloadResolutions($pairs);
$batched = [];
foreach ($pairs as [$pid, $property]) {
    $batched["$pid|$property"] = [$S::resolveCartridge($pid, $property), $S::getCartridgeLabelForProperty($pid, $property)];
}
$check(count($pairs) . ' couples : résultats et libellés identiques', $batched, $one_by_one);
$check('cas couverts : directe, entité, ambiguë, type, sans modèle, introuvable', [
    $batched['1|tonerblack'][0]['cartridgeitems_id'], $batched['2|tonerblack'][0]['cartridgeitems_id'], $batched['3|tonerblack'][0]['error'],
    $batched['4|tonercyan'][0]['cartridgeitems_id'], $batched['5|tonerblack'][0]['error'], $batched['99|tonerblack'][0]['error'],
    $batched['6|tonercyan'][0]['error'], $batched['4|tonercyan'][1], $batched['6|drumblack'][1],
], [10, 20, 'ambiguous', 30, 'no_model', 'no_printer', 'not_found', 'TN-C cyan', 'drumblack']);

// Nombre de requêtes : le lot ne dépend pas du nombre de couples.
$count_queries = static function (callable $work): int {
    global $DB;
    $real = $DB;
    $DB   = new class ($real) {
        public int $n = 0;
        public function __construct(private FakeDB $db) {}
        public function request(array $c) { $this->n++; return $this->db->request($c); }
        public function __call($m, $a) { return $this->db->$m(...$a); }
    };
    $work();
    $n  = $DB->n;
    $DB = $real;
    return $n;
};
$S::clearResolved();
$batch_queries = $count_queries(static fn() => $S::preloadResolutions($pairs));
$S::clearResolved();
$unit_queries = $count_queries(static function () use ($pairs, $S) {
    foreach ($pairs as [$pid, $property]) {
        $S::clearResolved();
        $S::resolveCartridge($pid, $property);
    }
});
$check("requêtes : en lot ($batch_queries) au plus 6, unitaire ($unit_queries) bien plus", [$batch_queries <= 6, $unit_queries > 3 * $batch_queries], [true, true]);

echo "── Niveaux : lecture limitée = lecture de tout le parc ──\n";
$DB->tables['glpi_printers_cartridgeinfos'] = [
    ['printers_id' => 1, 'property' => 'tonerblack', 'value' => '42'],
    ['printers_id' => 1, 'property' => 'tonercyan', 'value' => '-2'],
    ['printers_id' => 2, 'property' => 'tonerblack', 'value' => 'OK'],
    ['printers_id' => 3, 'property' => 'tonerblackremaining', 'value' => '300'],
    ['printers_id' => 3, 'property' => 'tonerblackmax', 'value' => '1000'],
];
$A::resetCache();
$all = $A::getLevels();
$A::resetCache();
$some = $A::getLevels([3, 1]) + $A::getLevels([2]);
ksort($all);
ksort($some);
$check('mêmes niveaux, pourcentage reconstitué compris (300 / 1000 → 30 %)', [$some, $all[3]['tonerblack']['value'] ?? null], [$all, 30]);
$A::resetCache();
$one = $count_queries(static fn() => $A::getLevels([1]));
$again = $count_queries(static fn() => $A::getLevels([1]));
$check('une imprimante : sa lecture seule, puis plus aucune requête', [$one <= 3, $again], [true, 0]);

echo $FAILURES === 0 ? "Tous les tests passent.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
