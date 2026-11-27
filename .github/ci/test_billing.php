<?php
/**
 * Coût à la page et prix du contrat (forfait mensuel Easy Print), sans GLPI : saisie du prix, prix × mois de la
 * période, imprimante gardée par son forfait même sans page, filtre « liée à un contrat » toujours appliqué, total du
 * client. Contrats, tarifs et compteurs simulés ; base réduite aux tables lues par le calcul.
 *
 * Usage : php test_billing.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
function getEntitiesRestrictCriteria($table = '', $field = '', $value = '', $is_recursive = false) { return []; }

class CommonDBTM {}
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }

/** Base simulée : chaque requête rend les lignes de sa table (FROM), sans filtre — le calcul filtre lui-même. */
class FakeBillingDB {
    public array $tables = [];
    public function request(array $criteria): ArrayIterator {
        $from = preg_replace('/\s+AS\s+\w+$/i', '', (string) $criteria['FROM']);
        return new ArrayIterator($this->tables[$from] ?? []);
    }
}

/** Contrat en cours de chaque imprimante et tarifs des contrats (contrat 1 : 0,01 € N&B, 0,10 € couleur). */
class PluginPrintgestionContractrate {
    public static array $contracts = [];
    static function preloadLinkedContracts(array $ids): void {}
    static function clearLinkedContracts(): void {}
    static function getContractIdForPrinter(int $id): int { return self::$contracts[$id] ?? 0; }
    static function getRatesForContract(int $id): array { return $id === 1 ? ['nb' => 0.01, 'color' => 0.10] : ['nb' => 0.0, 'color' => 0.0]; }
    // Tous les contrats d'un coup, comme le vrai (une requête au lieu d'une par contrat, depuis la 1.0.2).
    static function getRatesForContracts(array $ids): array { $out = []; foreach ($ids as $id) { $out[(int) $id] = self::getRatesForContract((int) $id); } return $out; }
}

/** Compteurs de la période : début et fin par imprimante (absente : aucun relevé). */
class PluginPrintgestionPrinterCostsTab {
    public static array $counters = [];
    static function getCountersForPrinters(array $ids, string $start, string $end): array {
        return array_intersect_key(self::$counters, array_flip($ids));
    }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/period.class.php';
require $inc . '/printerrate.class.php';
require $inc . '/billing.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$R = 'PluginPrintgestionPrinterrate';
$B = 'PluginPrintgestionBilling';

// ── Saisie du prix du contrat ──────────────────────────────────────────────────
$check('prix vide : aucun', $R::parsePrice('  '), null);
$check('prix saisis : « 45 », « 45,5 », « 1 234,50 € »', [$R::parsePrice('45'), $R::parsePrice('45,5'), $R::parsePrice("1\u{202F}234,50 €")], [45.0, 45.5, 1234.5]);
$check('prix refusés : négatif, 3 décimales, texte', [$R::parsePrice('-3'), $R::parsePrice('1,234'), $R::parsePrice('quinze')], [false, false, false]);

// ── Prix × mois de la période ──────────────────────────────────────────────────
$check('15 €/mois : un mois, un trimestre', [$R::contractPriceFor(15.0, 1), $R::contractPriceFor(15.0, 3)], [15.0, 45.0]);
$check('sans prix ou sans mois : 0', [$R::contractPriceFor(null, 3), $R::contractPriceFor(15.0, 0), $R::contractPriceFor(0.0, 3)], [0.0, 0.0, 0.0]);
$check('arrondi au centime : 10,333 € × 3', $R::contractPriceFor(10.333, 3), 31.0);
$check('texte de l\'onglet et de l\'export', [$R::describeContractPrice(15.0, 3), $R::describeContractPrice(15.0, 3, false)], ['15,00 €/mois × 3 mois = 45,00 €', '15,00 €/mois × 3 mois']);

// ── Calcul de la Facturation ───────────────────────────────────────────────────
// 101 : 1 000 pages N&B et 100 couleur, forfait 15 €/mois ; 102 : rien imprimé, sans forfait ; 103 : aucun relevé,
// forfait 10 €/mois ; 104 : forfait 20 €/mois mais aucun contrat en cours ; 201 : autre client, sans forfait.
$GLOBALS['DB'] = new FakeBillingDB();
$GLOBALS['DB']->tables = [
    'glpi_printers' => [
        ['printers_id' => 101, 'printer_name' => 'ACCUEIL', 'entities_id' => 1, 'entity_name' => 'MAIRIE'],
        ['printers_id' => 102, 'printer_name' => 'BUREAU', 'entities_id' => 1, 'entity_name' => 'MAIRIE'],
        ['printers_id' => 103, 'printer_name' => 'ARCHIVES', 'entities_id' => 1, 'entity_name' => 'MAIRIE'],
        ['printers_id' => 104, 'printer_name' => 'GARAGE', 'entities_id' => 1, 'entity_name' => 'MAIRIE'],
        ['printers_id' => 201, 'printer_name' => 'SALLE', 'entities_id' => 2, 'entity_name' => 'ECOLE'],
    ],
    'glpi_contracts' => [['id' => 1, 'name' => 'C-2026']],
    'glpi_plugin_printgestion_printerrates' => [
        ['printers_id' => 101, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00'],
        ['printers_id' => 103, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '10.00'],
        ['printers_id' => 104, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '20.00'],
        ['printers_id' => 201, 'rate_nb' => '0.02', 'rate_color' => null, 'contract_price' => null],
    ],
];
PluginPrintgestionContractrate::$contracts = [101 => 1, 102 => 1, 103 => 1, 201 => 1];
PluginPrintgestionPrinterCostsTab::$counters = [
    101 => ['start_nb' => 5000, 'end_nb' => 6000, 'start_color' => 200, 'end_color' => 300],
    102 => ['start_nb' => 800, 'end_nb' => 800, 'start_color' => 0, 'end_color' => 0],
    201 => ['start_nb' => 100, 'end_nb' => 600, 'start_color' => 0, 'end_color' => 0],
];

$by_id = static fn(array $rows) => array_column($rows, null, 'printers_id');
$money = static fn(array $row) => [round($row['pages_cost'], 2), $row['contract_price_total'], round($row['total_cost'], 2)];

$quarter = $by_id($B::computeForPeriod('2026-07-01', '2026-09-30'));
$check('trimestre, filtres par défaut : imprimantes retenues', array_keys($quarter), [101, 103, 201]);
$check('trimestre : pages 20 € + forfait 15 € × 3 = 65 €', $money($quarter[101]), [20.0, 45.0, 65.0]);
$check('trimestre : aucun relevé mais forfait 10 € × 3, gardée', $money($quarter[103]), [0.0, 30.0, 30.0]);
$check('sans forfait : coût = pages seules (500 × 0,02 €)', $money($quarter[201]), [10.0, 0.0, 10.0]);
$check('prix mensuel et mois gardés pour l\'export', [$quarter[101]['contract_price'], $quarter[101]['months'], $quarter[201]['contract_price']], [15.0, 3, null]);

$month = $by_id($B::computeForPeriod('2026-10-01', '2026-10-31'));
$check('mois : pages 20 € + forfait 15 € = 35 €', $money($month[101]), [20.0, 15.0, 35.0]);

$all = $by_id($B::computeForPeriod('2026-07-01', '2026-09-30', null, ['contract' => false, 'counter' => false, 'activity' => false]));
$check('tous filtres décochés : forfait compté même hors contrat', [isset($all[102]), $money($all[104])], [true, [0.0, 60.0, 60.0]]);

$clients = array_column($B::groupByClient(array_values($quarter)), null, 'entity_name');
$check('total du client : forfaits additionnés et compris dans le coût', [$clients['MAIRIE']['contract_price_total'], round($clients['MAIRIE']['total_cost'], 2), $clients['ECOLE']['contract_price_total']], [75.0, 95.0, 0.0]);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
