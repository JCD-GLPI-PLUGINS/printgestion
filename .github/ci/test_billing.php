<?php
/**
 * Coût à la page, sans GLPI : prix du contrat (forfait mensuel Easy Print) et calcul de la Facturation de bout en bout
 * — contrat de la période, tarifs datés, relevés (partiels, remise à zéro, faute de frappe, saut anormal), changement
 * de client en cours de période, imprimante à la corbeille, imprimante sans relevé, prorata, arrondis. Les vraies
 * classes du calcul sont chargées (Billing, Billingcounters, Contractrate, Printerrate, Period) ; base réduite aux tables
 * lues, relevés et relevés manuels douteux simulés.
 *
 * Usage : php test_billing.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
function getEntitiesRestrictCriteria($table = '', $field = '', $value = '', $is_recursive = false) { return []; }
// Arbre des entités : 0 racine, 1 MAIRIE (dont 11 MAIRIE > ÉCOLES), 2 ECOLE, 99 hors périmètre.
function getSonsOf($table, $id) { return ['1' => [1, 11], '0' => [0, 1, 11, 2, 99]][(string) $id] ?? [$id]; }
function getAncestorsOf($table, $id) { return ['11' => [0, 1], '0' => []][(string) $id] ?? [0]; }

class CommonDBTM {}
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }

class Log { const HISTORY_ADD_RELATION = 15; const HISTORY_DEL_RELATION = 16; }

/** Base simulée : chaque requête rend les lignes de sa table (FROM), sans filtre — le calcul filtre lui-même. Historique des liens d'un contrat : aucun. */
class FakeBillingDB {
    public array $tables = [];
    public function request(array $criteria): ArrayIterator {
        $from = preg_replace('/\s+AS\s+\w+$/i', '', (string) $criteria['FROM']);
        return new ArrayIterator(isset($criteria['WHERE']['itemtype_link']) ? [] : $this->tables[$from] ?? []);
    }
}

/**
 * Relevés simulés : printers_id => [['date', 'total', 'color'], …]. Comme le vrai chargeur sur une période coupée :
 * les relevés d'avant la période et ceux du mois qui la suit (pour juger le dernier relevé).
 */
class PluginPrintgestionPrinterCostsTab {
    public static array $readings = [];
    public static array $calls    = [];
    static function getReadingsForPrinters(array $ids, string $start, string $end, array $split = [], bool $skip_partial = true): array {
        self::$calls[] = count($ids);
        $out   = [];
        $after = date('Y-m-d', strtotime($end . ' +31 days'));
        foreach ($ids as $id) {
            $list = [];
            $last = null;
            foreach (self::$readings[$id] ?? [] as [$date, $total, $color]) {
                if ($date <= $after) {
                    $list[] = ['date' => $date, 'total' => $total, 'color' => $color, 'nb' => max(0, $total - $color)];
                }
                if ($date <= $end && ($last === null || $date > $last)) {
                    $last = $date;
                }
            }
            usort($list, static fn($a, $b) => strcmp($a['date'], $b['date']));
            $out[$id] = [
                'readings'  => $list,
                'last'      => $last,
                'in_period' => $last !== null && $last >= $start,
                'is_color'  => max(array_merge([0], array_column($list, 'color'))) > 0,
            ];
        }
        return $out;
    }
}

/** Relevés manuels signalés à la saisie : printers_id => [['date', 'source', 'text']]. */
class PluginPrintgestionManualreading {
    public static array $warnings = [];
    static function getWarningsForPrinters(array $ids, string $from, string $to): array {
        return array_intersect_key(self::$warnings, array_flip($ids));
    }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/period.class.php';
require $inc . '/printerrate.class.php';
require $inc . '/contractrate.class.php';
require $inc . '/contractfee.class.php';
require $inc . '/billingcounters.class.php';
require $inc . '/billing.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$R = 'PluginPrintgestionPrinterrate';
$B = 'PluginPrintgestionBilling';
$B::setSettings([]);

// ── Saisie du prix du contrat ──────────────────────────────────────────────────
$check('prix vide : aucun', $R::parsePrice('  '), null);
$check('prix saisis : « 45 », « 45,5 », « 1 234,50 € »', [$R::parsePrice('45'), $R::parsePrice('45,5'), $R::parsePrice("1\u{202F}234,50 €")], [45.0, 45.5, 1234.5]);
$check('prix refusés : négatif, 3 décimales, texte', [$R::parsePrice('-3'), $R::parsePrice('1,234'), $R::parsePrice('quinze')], [false, false, false]);
$check('applicable à partir du : vide = 1er du mois, date gardée, date fausse refusée', [$R::parseFrom('') === date('Y-m-01'), $R::parseFrom('2026-11-01'), $R::parseFrom('2026-02-30')], [true, '2026-11-01', false]);

// ── Prix × mois de la période ──────────────────────────────────────────────────
$check('15 €/mois : un mois, un trimestre', [$R::contractPriceFor(15.0, 1), $R::contractPriceFor(15.0, 3)], [15.0, 45.0]);
$check('sans prix ou sans mois : 0', [$R::contractPriceFor(null, 3), $R::contractPriceFor(15.0, 0), $R::contractPriceFor(0.0, 3)], [0.0, 0.0, 0.0]);
$check('arrondi au centime : 10,333 € × 3', $R::contractPriceFor(10.333, 3), 31.0);
$check('demi-centime : arrondi comme Excel, même quand le calcul de l\'ordinateur tombe juste dessous', [$R::contractPriceFor(110.0, 3.1935), $R::contractPriceFor(0.0045, 150)], [351.29, 0.68]);
$check('texte de l\'onglet et de l\'export', [$R::describeContractPrice(15.0, 3), $R::describeContractPrice(15.0, 3, false)], ['15,00 €/mois × 3 mois = 45,00 €', '15,00 €/mois × 3 mois']);
$check('prorata : demi-mois de juin écrit tel qu\'il est facturé', $R::describeContractPrice(15.0, 0.5), '15,00 €/mois × 0,5 mois = 7,50 €');

// ── Calcul de la Facturation ───────────────────────────────────────────────────
// Contrat 1 (C-2026) : 0,01 € N&B, 0,10 € couleur, en cours toute l'année. 101 : 1 000 pages N&B et 100 couleur au
// trimestre, forfait 15 €/mois ; 102 : rien imprimé, sans forfait ; 103 : aucun relevé, forfait 10 €/mois ; 104 :
// forfait 20 €/mois mais aucun contrat ; 201 : autre client, tarif N&B propre 0,02 €.
$contract = static fn(int $id, string $name, string $begin, int $duration, int $renewal = 0) => ['id' => $id, 'name' => $name, 'contracttypes_id' => 0, 'begin_date' => $begin, 'duration' => $duration, 'renewal' => $renewal];
$link     = static fn(int $printers_id, array $c) => ['items_id' => $printers_id] + $c;
$c1       = $contract(1, 'C-2026', '2026-01-01', 12);
$GLOBALS['DB'] = new FakeBillingDB();
$GLOBALS['DB']->tables = [
    'glpi_printers' => [
        ['printers_id' => 101, 'printer_name' => 'ACCUEIL', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0],
        ['printers_id' => 102, 'printer_name' => 'BUREAU', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0],
        ['printers_id' => 103, 'printer_name' => 'ARCHIVES', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0],
        ['printers_id' => 104, 'printer_name' => 'GARAGE', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0],
        ['printers_id' => 201, 'printer_name' => 'SALLE', 'entities_id' => 2, 'entity_name' => 'ECOLE', 'is_deleted' => 0],
    ],
    'glpi_contracts'       => [['id' => 1, 'name' => 'C-2026']],
    'glpi_entities'        => [['id' => 1, 'completename' => 'MAIRIE'], ['id' => 2, 'completename' => 'ECOLE'], ['id' => 11, 'completename' => 'MAIRIE > ÉCOLES']],
    'glpi_contracts_items' => [$link(101, $c1), $link(102, $c1), $link(103, $c1), $link(201, $c1)],
    'glpi_plugin_printgestion_contractrates' => [
        ['id' => 1, 'contracts_id' => 1, 'type_cout' => 'nb', 'rate' => '0.010000', 'actif' => 1, 'date_start' => null, 'date_end' => null],
        ['id' => 2, 'contracts_id' => 1, 'type_cout' => 'color', 'rate' => '0.100000', 'actif' => 1, 'date_start' => null, 'date_end' => null],
    ],
    'glpi_plugin_printgestion_printerrates' => [
        ['printers_id' => 101, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00'],
        ['printers_id' => 103, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '10.00'],
        ['printers_id' => 104, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '20.00'],
        ['printers_id' => 201, 'rate_nb' => '0.02', 'rate_color' => null, 'contract_price' => null],
    ],
];
$_SESSION['glpiactiveentities'] = [0, 1, 11, 2];
PluginPrintgestionPrinterCostsTab::$readings = [
    101 => [['2026-06-30', 5200, 200], ['2026-09-30', 6300, 300], ['2026-10-31', 7400, 400]],
    102 => [['2026-06-30', 800, 0], ['2026-09-30', 800, 0]],
    201 => [['2026-06-30', 100, 0], ['2026-09-30', 600, 0]],
];

$by_id = static fn(array $rows) => array_column($rows, null, 'printers_id');
$money = static fn(array $row) => [$row['pages_cost'], $row['contract_price_total'], $row['total_cost']];
$codes = static fn(array $row) => array_column($row['flags'], 'code');

$quarter = $by_id($B::computeForPeriod('2026-07-01', '2026-09-30'));
$check('trimestre, filtres par défaut : imprimantes retenues (par client, puis par nom)', array_keys($quarter), [201, 101, 103]);
$check('trimestre : pages 20 € + forfait 15 € × 3 = 65 €', $money($quarter[101]), [20.0, 45.0, 65.0]);
$check('trimestre : aucun relevé mais forfait 10 € × 3, gardée et signalée', [$money($quarter[103]), $codes($quarter[103])], [[0.0, 30.0, 30.0], ['no_reading']]);
$check('sans forfait : coût = pages seules (500 × 0,02 €)', $money($quarter[201]), [10.0, 0.0, 10.0]);
$check('prix mensuel et mois gardés pour l\'export', [$quarter[101]['contract_price'], $quarter[101]['months'], $quarter[201]['contract_price']], [15.0, 3.0, null]);
$check('dernier relevé de la période', [$quarter[101]['last_reading'], $quarter[103]['last_reading']], ['2026-09-30', null]);

$month = $by_id($B::computeForPeriod('2026-10-01', '2026-10-31'));
$check('mois : pages 20 € + forfait 15 € = 35 €', $money($month[101]), [20.0, 15.0, 35.0]);
$check('mois en cours au 15 : forfait au prorata (15 jours sur 31)', $by_id($B::computeForPeriod('2026-10-01', '2026-10-15', null, ['activity' => false]))[101]['contract_price_total'], round(15 * round(15 / 31, 4), 2));

$all = $by_id($B::computeForPeriod('2026-07-01', '2026-09-30', null, ['contract' => false, 'counter' => false, 'activity' => false]));
$check('tous filtres décochés : forfait compté même hors contrat', [isset($all[102]), $money($all[104])], [true, [0.0, 60.0, 60.0]]);

$clients = array_column($B::groupByClient(array_values($quarter)), null, 'entity_name');
$check('total du client : forfaits additionnés et compris dans le coût', [$clients['MAIRIE']['contract_price_total'], $clients['MAIRIE']['total_cost'], $clients['ECOLE']['contract_price_total']], [75.0, 95.0, 0.0]);
$check('client : imprimante à vérifier comptée', [$clients['MAIRIE']['flagged'], $clients['ECOLE']['flagged']], [1, 0]);

$_SESSION['glpiactiveentities'] = [2];
$check('périmètre de l\'utilisateur : ses entités seulement', array_keys($by_id($B::computeForPeriod('2026-07-01', '2026-09-30'))), [201]);
$_SESSION['glpiactiveentities'] = [0, 1, 11, 2];
$check('client choisi : lui et ses sous-entités', array_keys($by_id($B::computeForPeriod('2026-07-01', '2026-09-30', 2))), [201]);

// ── Relevés difficiles (octobre, imprimantes 301…, contrat 1) ──────────────────────
$add = static function (int $id, string $name, int $entity, array $readings, int $deleted = 0) use ($link, $c1): void {
    $GLOBALS['DB']->tables['glpi_printers'][] = ['printers_id' => $id, 'printer_name' => $name, 'entities_id' => $entity, 'entity_name' => $entity === 1 ? 'MAIRIE' : 'ECOLE', 'is_deleted' => $deleted];
    $GLOBALS['DB']->tables['glpi_contracts_items'][] = $link($id, $c1);
    PluginPrintgestionPrinterCostsTab::$readings[$id] = $readings;
};
$add(301, 'PARTIEL', 1, [['2026-09-30', 10000, 2000], ['2026-10-15', 10500, 0], ['2026-10-31', 11000, 0], ['2026-11-30', 12000, 2600]]);
$add(302, 'REMISE', 1, [['2026-09-30', 150000, 0], ['2026-10-10', 150500, 0], ['2026-10-11', 200, 0], ['2026-10-31', 900, 0]]);
$add(303, 'FAUTE BAS', 1, [['2026-09-30', 150000, 0], ['2026-10-10', 15000, 0], ['2026-10-31', 151000, 0]]);
$add(304, 'FAUTE HAUT', 1, [['2026-09-30', 1000, 0], ['2026-10-10', 91200, 0], ['2026-10-20', 1300, 0], ['2026-10-31', 1400, 0]]);
$add(305, 'SAUT', 1, [['2026-07-05', 10000, 0], ['2026-09-30', 19000, 0], ['2026-10-31', 40000, 0]]);
$add(306, 'CORBEILLE', 1, [['2026-09-30', 1000, 0], ['2026-10-20', 1500, 0]], 1);
$add(307, 'CORBEILLE VIDE', 1, [['2026-09-30', 1000, 0]], 1);
$add(308, 'MUETTE', 1, [['2026-08-01', 4000, 0], ['2026-09-15', 5000, 0]]);
$add(309, 'CLIENT DOUTEUX', 1, [['2026-09-30', 2000, 0], ['2026-10-20', 2500, 0]]);
PluginPrintgestionManualreading::$warnings = [309 => [['date' => '2026-10-20', 'source' => 'client', 'text' => 'Compteur saisi (2500) inférieur au précédent (2600).']]];

$oct = $by_id($B::computeForPeriod('2026-10-01', '2026-10-31'));
$nov = $by_id($B::computeForPeriod('2026-11-01', '2026-11-30'));
$pages = static fn(array $row) => [$row['pages_nb'], $row['pages_color']];
$check('relevé sans couleur : écarté, octobre à 0 et signalé (jamais tout en N&B)', [$pages($oct[301] ?? ['pages_nb' => null, 'pages_color' => null]), isset($oct[301]) ? $codes($oct[301]) : null], [[0, 0], ['partial']]);
$check('relevé sans couleur : novembre reprend au dernier relevé complet (pages ni perdues ni mal réparties)', $pages($nov[301]), [1400, 600]);
$check('compteur remis à zéro : pages de part et d\'autre (500 + 700), signalé', [$pages($oct[302]), $codes($oct[302])], [[1200, 0], ['reset']]);
$check('faute de frappe vers le bas : relevé écarté, 1 000 pages', [$pages($oct[303]), $codes($oct[303])], [[1000, 0], ['anomaly']]);
$check('faute de frappe vers le haut : relevé écarté, 400 pages', [$pages($oct[304]), $codes($oct[304])], [[400, 0], ['anomaly']]);
$check('saut anormal dans le dernier relevé, rien après : signalé « à confirmer », rien retiré', [$pages($oct[305]), $codes($oct[305])], [[21000, 0], ['jump', 'end_unconfirmed']]);
PluginPrintgestionPrinterCostsTab::$readings[305][] = ['2026-11-05', 41000, 0];
$check('même saut confirmé par le relevé suivant : saut seulement', $codes($by_id($B::computeForPeriod('2026-10-01', '2026-10-31'))[305]), ['jump']);
$check('à la corbeille, relevée en octobre : comptée et signalée', [$pages($oct[306]), $codes($oct[306])], [[500, 0], ['deleted']]);
$check('à la corbeille sans relevé sur la période : absente', isset($oct[307]), false);
$check('aucun relevé sur la période : montrée malgré le critère d\'activité, dernier relevé daté', [isset($oct[308]), $codes($oct[308] ?? ['flags' => []]), $oct[308]['last_reading'] ?? null], [true, ['no_reading'], '2026-09-15']);
$B::setSettings(['show_unread' => false]);
$check('réglage coupé : sans relevé, cachée par le critère d\'activité (comme avant)', isset($by_id($B::computeForPeriod('2026-10-01', '2026-10-31'))[308]), false);
$B::setSettings([]);
$check('relevé client douteux : signalé « relevé client à vérifier »', [$pages($oct[309]), $codes($oct[309])], [[500, 0], ['client']]);
$check('ligne signalée : « À vérifier » et phrase complète', [$oct[302]['to_check'], str_contains($oct[302]['flags_text'], '11/10/2026')], [true, true]);
$check('corbeille seule : information, pas « à vérifier »', $oct[306]['to_check'], false);

// ── Changement de client en cours de période (historique natif de GLPI) ─────────────
$add(401, 'DEMENAGEE', 2, [['2026-09-30', 1000, 0], ['2026-10-15', 1500, 0], ['2026-10-31', 2100, 0]]);
$add(402, 'PARTIE APRES', 2, [['2026-09-30', 1000, 0], ['2026-10-31', 1300, 0]]);
$GLOBALS['DB']->tables['glpi_logs'] = [
    ['items_id' => 401, 'itemtype' => 'Printer', 'id_search_option' => 80, 'date_mod' => '2026-10-16 09:12:00', 'old_value' => 'MAIRIE (1)', 'new_value' => 'ECOLE (2)', 'old_id' => 1, 'new_id' => 2],
    // Sans identifiants (ancien historique) : relus dans « Nom (id) ».
    ['items_id' => 402, 'itemtype' => 'Printer', 'id_search_option' => 80, 'date_mod' => '2026-11-10 14:00:00', 'old_value' => 'MAIRIE (1)', 'new_value' => 'ECOLE (2)', 'old_id' => null, 'new_id' => null],
];
$parts = array_values(array_filter($B::computeForPeriod('2026-10-01', '2026-10-31'), static fn(array $r) => $r['printers_id'] === 401));
$check('déménagée le 16/10 : deux lignes, chaque client ses jours', array_map(static fn(array $r) => [$r['entity_name'], $r['period_start'], $r['period_end'], $r['pages_nb']], $parts), [
    ['ECOLE', '2026-10-16', '2026-10-31', 600], ['MAIRIE', '2026-10-01', '2026-10-15', 500],
]);
$mairie = $by_id($B::computeForPeriod('2026-10-01', '2026-10-31', 1));
$check('vue du client d\'avant : sa partie seulement ; déplacée après la période : toute à lui', [$mairie[401]['pages_nb'] ?? null, $mairie[402]['entity_name'] ?? null, $mairie[402]['pages_nb'] ?? null], [500, 'MAIRIE', 300]);
$ecole = $by_id($B::computeForPeriod('2026-10-01', '2026-10-31', 2));
$check('vue du nouveau client : sa partie seulement, rien de la période d\'avant', [$ecole[401]['pages_nb'] ?? null, isset($ecole[402])], [600, false]);
$check('envoi programmé (entités passées par l\'appelant) : même règle', array_map(static fn(array $r) => $r['pages_nb'], array_values(array_filter(
    $B::computeForPeriod('2026-10-01', '2026-10-31', null, ['contract' => true, 'counter' => false, 'activity' => false], [1, 11]),
    static fn(array $r) => in_array($r['printers_id'], [401, 402], true)))), [500, 300]);
$B::setSettings(['split_entity' => false]);
$check('réglage coupé : toute la période au client actuel (comme avant)', count(array_filter($B::computeForPeriod('2026-10-01', '2026-10-31'), static fn(array $r) => $r['printers_id'] === 401)), 1);
$B::setSettings([]);
unset($GLOBALS['DB']->tables['glpi_logs']);

// ── Tarifs datés et contrat de la période ──────────────────────────────────────────
// Contrat 2 : N&B 0,01 € jusqu'au 31/10, 0,02 € à partir du 01/11 ; imprimante 501, 1 000 pages par mois.
$c2 = $contract(2, 'C-TARIF', '2026-01-01', 24);
$GLOBALS['DB']->tables['glpi_contracts'][] = ['id' => 2, 'name' => 'C-TARIF'];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'][] = ['id' => 10, 'contracts_id' => 2, 'type_cout' => 'nb', 'rate' => '0.01', 'actif' => 1, 'date_start' => null, 'date_end' => '2026-10-31'];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'][] = ['id' => 11, 'contracts_id' => 2, 'type_cout' => 'nb', 'rate' => '0.02', 'actif' => 1, 'date_start' => '2026-11-01', 'date_end' => null];
$GLOBALS['DB']->tables['glpi_printers'][] = ['printers_id' => 501, 'printer_name' => 'TARIF', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0];
$GLOBALS['DB']->tables['glpi_contracts_items'][] = $link(501, $c2);
PluginPrintgestionPrinterCostsTab::$readings[501] = [['2026-09-30', 1000, 0], ['2026-10-31', 2000, 0], ['2026-11-30', 3000, 0], ['2026-12-31', 4000, 0]];
$q4 = array_values(array_filter($B::computeForPeriod('2026-10-01', '2026-12-31'), static fn(array $r) => $r['printers_id'] === 501));
$check('tarif changé au 01/11 : trimestre coupé, chaque partie à son tarif', array_map(static fn(array $r) => [$r['period_start'], $r['rate_nb'], $r['pages_nb'], $r['pages_cost']], $q4), [
    ['2026-10-01', 0.01, 1000, 10.0], ['2026-11-01', 0.02, 2000, 40.0],
]);
$check('octobre refait après le changement : toujours l\'ancien tarif', $by_id($B::computeForPeriod('2026-10-01', '2026-10-31'))[501]['pages_cost'], 10.0);
// Tarif propre de l'imprimante changé au 01/12 (historique) : novembre garde l'ancien.
$GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates'][] = ['printers_id' => 501, 'rate_nb' => '0.05', 'rate_color' => null, 'contract_price' => null, 'date_start' => '2026-12-01'];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_printerratehistories'] = [
    ['printers_id' => 501, 'rate_nb' => '0.03', 'rate_color' => null, 'contract_price' => null, 'date_start' => '2026-11-15', 'date_end' => '2026-11-30'],
];
$R::resetCache();
$nov501 = array_values(array_filter($B::computeForPeriod('2026-11-01', '2026-12-31'), static fn(array $r) => $r['printers_id'] === 501));
$check('tarif propre daté : contrat du 01 au 14/11, ancien tarif propre du 15 au 30/11, nouveau en décembre',
    array_map(static fn(array $r) => [$r['period_start'], $r['rate_nb']], $nov501), [['2026-11-01', 0.02], ['2026-11-15', 0.03], ['2026-12-01', 0.05]]);
unset($GLOBALS['DB']->tables['glpi_plugin_printgestion_printerratehistories']);
array_pop($GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates']);
$R::resetCache();

// Contrat terminé le 14/10 (avec tarifs) et contrat plus récent sans tarif : le contrat en cours le dernier jour est
// celui de la période ; en septembre, c'était l'ancien.
$c3 = $contract(3, 'ANCIEN', '2025-10-15', 12);       // terminé le 14/10/2026
$c4 = $contract(4, 'SANS TARIF', '2026-10-01', 12);   // plus récent, aucun tarif
$GLOBALS['DB']->tables['glpi_contracts'][] = ['id' => 3, 'name' => 'ANCIEN'];
$GLOBALS['DB']->tables['glpi_contracts'][] = ['id' => 4, 'name' => 'SANS TARIF'];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'][] = ['id' => 20, 'contracts_id' => 3, 'type_cout' => 'both', 'rate' => '0.05', 'actif' => 1];
$GLOBALS['DB']->tables['glpi_printers'][] = ['printers_id' => 601, 'printer_name' => 'CHOIX', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0];
$GLOBALS['DB']->tables['glpi_contracts_items'][] = $link(601, $c4);
$GLOBALS['DB']->tables['glpi_contracts_items'][] = $link(601, $c3);
PluginPrintgestionPrinterCostsTab::$readings[601] = [['2026-08-31', 900, 0], ['2026-09-30', 1000, 0], ['2026-10-31', 1100, 0]];
$oct601 = array_values(array_filter($B::computeForPeriod('2026-10-01', '2026-10-31', null, ['activity' => false]), static fn(array $r) => $r['printers_id'] === 601));
$check('octobre : l\'ancien contrat (avec tarifs) jusqu\'à sa fin, le nouveau ensuite, signalé sans tarif', array_map(static fn(array $r) => [$r['contract_name'], $r['period_start'], in_array('no_rate', array_column($r['flags'], 'code'), true)], $oct601), [
    ['ANCIEN', '2026-10-01', false], ['SANS TARIF', '2026-10-15', true],
]);
$check('septembre : le contrat en cours alors, pas celui d\'aujourd\'hui', [$by_id($B::computeForPeriod('2026-09-01', '2026-09-30'))[601]['contract_name'], $by_id($B::computeForPeriod('2026-09-01', '2026-09-30'))[601]['pages_cost']], ['ANCIEN', 5.0]);

// ── Contrat de chaque partie ──────────────────────────────────────────────────────
// 701 déménage le 16/10 de MAIRIE (contrat CA, 0,01 €) à ECOLE (contrat CB, 0,02 €), les deux contrats liés.
$ca = $contract(7, 'CA', '2026-01-01', 24) + ['entities_id' => 1, 'is_recursive' => 0];
$cb = $contract(8, 'CB', '2026-01-01', 24) + ['entities_id' => 2, 'is_recursive' => 0];
// 702 : contrat renouvelé le 16/10 par un nouveau contrat au nouveau prix.
$old = $contract(9, 'RENOUV 2025', '2025-10-16', 12) + ['entities_id' => 1, 'is_recursive' => 0];
$new = $contract(10, 'RENOUV 2026', '2026-10-16', 12) + ['entities_id' => 0, 'is_recursive' => 1];
foreach ([7 => 'CA', 8 => 'CB', 9 => 'RENOUV 2025', 10 => 'RENOUV 2026'] as $cid => $cname) {
    $GLOBALS['DB']->tables['glpi_contracts'][] = ['id' => $cid, 'name' => $cname];
}
array_push($GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'],
    ['id' => 30, 'contracts_id' => 7, 'type_cout' => 'both', 'rate' => '0.01', 'actif' => 1],
    ['id' => 31, 'contracts_id' => 8, 'type_cout' => 'both', 'rate' => '0.02', 'actif' => 1],
    ['id' => 32, 'contracts_id' => 9, 'type_cout' => 'both', 'rate' => '0.01', 'actif' => 1],
    ['id' => 33, 'contracts_id' => 10, 'type_cout' => 'both', 'rate' => '0.02', 'actif' => 1]);
foreach ([[701, 2, [$ca, $cb]], [702, 1, [$new, $old]]] as [$id, $entity, $links]) {
    $GLOBALS['DB']->tables['glpi_printers'][] = ['printers_id' => $id, 'printer_name' => 'P' . $id, 'entities_id' => $entity, 'entity_name' => $entity === 1 ? 'MAIRIE' : 'ECOLE', 'is_deleted' => 0];
    foreach ($links as $c) {
        $GLOBALS['DB']->tables['glpi_contracts_items'][] = $link($id, $c);
    }
    PluginPrintgestionPrinterCostsTab::$readings[$id] = [['2026-09-30', 1000, 0], ['2026-10-15', 2000, 0], ['2026-10-31', 4000, 0]];
}
$GLOBALS['DB']->tables['glpi_logs'] = [
    ['items_id' => 701, 'itemtype' => 'Printer', 'id_search_option' => 80, 'date_mod' => '2026-10-16 09:00:00', 'old_value' => 'MAIRIE (1)', 'new_value' => 'ECOLE (2)', 'old_id' => 1, 'new_id' => 2],
];
$lines = static fn(int $id, array $rows) => array_map(static fn(array $r) => [$r['entity_name'], $r['contract_name'], $r['rate_nb'], $r['pages_nb'], $r['pages_cost']],
    array_values(array_filter($rows, static fn(array $r) => $r['printers_id'] === $id)));
$oct7 = $B::computeForPeriod('2026-10-01', '2026-10-31');
$check('déménagée d\'un contrat à l\'autre : chaque partie au contrat et au tarif de son client', $lines(701, $oct7), [
    ['ECOLE', 'CB', 0.02, 2000, 40.0], ['MAIRIE', 'CA', 0.01, 1000, 10.0],
]);
$check('renouvelée le 16/10 : l\'ancien prix jusqu\'au 15, le nouveau ensuite', $lines(702, $oct7), [
    ['MAIRIE', 'RENOUV 2025', 0.01, 1000, 10.0], ['MAIRIE', 'RENOUV 2026', 0.02, 2000, 40.0],
]);
unset($GLOBALS['DB']->tables['glpi_logs']);

// 703 : deux contrats en cours avec tarif, CX (0,01 €) et CY (0,02 €), plus récent. Le contrat choisi (1.0.8), daté.
$cx = $contract(11, 'CX', '2025-01-01', 36) + ['entities_id' => 1, 'is_recursive' => 0];
$cy = $contract(12, 'CY', '2026-02-01', 9) + ['entities_id' => 1, 'is_recursive' => 0];   // dernier jour : 31/10/2026
array_push($GLOBALS['DB']->tables['glpi_contracts'], ['id' => 11, 'name' => 'CX'], ['id' => 12, 'name' => 'CY']);
array_push($GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'],
    ['id' => 34, 'contracts_id' => 11, 'type_cout' => 'both', 'rate' => '0.01', 'actif' => 1], ['id' => 35, 'contracts_id' => 12, 'type_cout' => 'both', 'rate' => '0.02', 'actif' => 1]);
$GLOBALS['DB']->tables['glpi_printers'][] = ['printers_id' => 703, 'printer_name' => 'P703', 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'is_deleted' => 0];
array_push($GLOBALS['DB']->tables['glpi_contracts_items'], $link(703, $cy), $link(703, $cx));
PluginPrintgestionPrinterCostsTab::$readings[703] = [['2026-08-31', 0, 0], ['2026-09-30', 1000, 0], ['2026-10-15', 2000, 0], ['2026-10-31', 4000, 0], ['2026-11-30', 5000, 0]];
$chosen = static function (int $contracts_id, ?string $from, string $start = '2026-10-01', string $end = '2026-10-31') use ($lines, $B, $R): array {
    $kept = $GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates'];
    if ($contracts_id > 0) {
        $GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates'][] = ['printers_id' => 703, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => null, 'contracts_id' => $contracts_id, 'date_start' => $from];
    }
    $R::resetCache();
    $out = array_map(static fn(array $l): array => array_slice($l, 1), $lines(703, $B::computeForPeriod($start, $end)));
    $GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates'] = $kept;
    $R::resetCache();
    return $out;
};
$check('deux contrats en cours, rien de choisi : le plus récent', $chosen(0, null), [['CY', 0.02, 3000, 60.0]]);
$check('contrat choisi au 16/10 : l\'automatique jusqu\'au 15, le contrat choisi ensuite', $chosen(11, '2026-10-16'), [['CY', 0.02, 1000, 20.0], ['CX', 0.01, 2000, 20.0]]);
$check('choisir celui que l\'automatique prenait déjà : une seule ligne, mêmes montants', $chosen(12, '2026-10-16'), [['CY', 0.02, 3000, 60.0]]);
$check('contrat choisi terminé le 31/10 : novembre à l\'automatique', $chosen(12, null, '2026-10-01', '2026-11-30'), [['CY', 0.02, 3000, 60.0], ['CX', 0.01, 1000, 10.0]]);
$check('contrat choisi qui n\'est plus lié : l\'automatique', $chosen(99, null), [['CY', 0.02, 3000, 60.0]]);
$check('septembre, déjà facturé : inchangé par un choix d\'octobre', $chosen(11, '2026-10-01', '2026-09-01', '2026-09-30'), [['CY', 0.02, 1000, 20.0]]);

// Prix du contrat sans prorata (réglage coupé) sur une période coupée : le mois compté une fois, pas une par partie.
$GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates'][] = ['printers_id' => 702, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00'];
$R::resetCache();
$B::setSettings(['prorate_price' => false]);
$check('sans prorata, période coupée : 15 € une fois', array_sum(array_column(array_filter($B::computeForPeriod('2026-10-01', '2026-10-31'), static fn(array $r) => $r['printers_id'] === 702), 'contract_price_total')), 15.0);
$B::setSettings([]);
$check('au prorata, période coupée : 15/31 + 16/31 du mois = 15 €', round(array_sum(array_column(array_filter($B::computeForPeriod('2026-10-01', '2026-10-31'), static fn(array $r) => $r['printers_id'] === 702), 'contract_price_total')), 2), 15.0);
array_pop($GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates']);
$R::resetCache();

// ── Dernier relevé faux, remise à zéro ancienne ─────────────────────────────────────
$add(801, 'FIN FAUSSE', 1, [['2026-09-30', 1000, 0], ['2026-10-15', 1200, 0], ['2026-10-31', 91400, 0], ['2026-11-05', 1500, 0]]);
$add(802, 'REMISE ANCIENNE', 1, [['2026-07-15', 150000, 0], ['2026-08-10', 200, 0], ['2026-09-30', 5200, 0], ['2026-10-31', 8300, 0]]);
$add(803, 'SAUT APRES REMISE', 1, [['2026-07-15', 150000, 0], ['2026-08-10', 200, 0], ['2026-09-30', 5200, 0], ['2026-10-31', 40000, 0], ['2026-11-04', 40400, 0]]);
$oct8 = $by_id($B::computeForPeriod('2026-10-01', '2026-10-31'));
$check('dernier relevé démenti par le suivant : écarté, la période s\'arrête au relevé juste', [$pages($oct8[801]), $codes($oct8[801])], [[200, 0], ['anomaly']]);
$check('remise à zéro il y a deux mois : plus signalée ce mois-ci', [$pages($oct8[802]), $codes($oct8[802])], [[3100, 0], []]);
$check('après une remise à zéro ancienne, la détection des sauts marche encore', $codes($oct8[803]), ['jump']);

// ── Gros clients et lignes cochées ──────────────────────────────────────────────────
$many = [];
for ($i = 1; $i <= 25; $i++) {
    $many[] = ['printers_id' => 9000 + $i, 'printer_name' => 'IMP' . $i, 'entities_id' => 1, 'entity_name' => 'MAIRIE', 'pages_nb' => 0, 'pages_color' => 0,
        'contract_price_total' => 0.0, 'total_cost' => 0.0, 'to_check' => true, 'flags_codes' => 'no_reading'];
}
$big = $B::groupByClient($many)[0];
$check('client de 25 imprimantes à vérifier : 20 nommées, les autres comptées', [$big['flagged'], substr_count($big['flags_text'], 'IMP'), str_ends_with($big['flags_text'], '… et 5 autres')], [25, 20, true]);
require $inc . '/billingview.class.php';
$V = 'PluginPrintgestionBillingview';
$check('lignes cochées : la partie cochée d\'une imprimante déménagée, pas l\'autre', array_map(static fn(array $r) => $r['entity_name'],
    $V::filterSelection(array_values(array_filter($oct7, static fn(array $r) => $r['printers_id'] === 701)), ['lines' => array_map([$V, 'lineKey'], array_values(array_filter($oct7, static fn(array $r) => $r['printers_id'] === 701 && $r['period_start'] === '2026-10-16')))])), ['ECOLE']);
$two = [['printers_id' => 701, 'period_start' => '2026-12-01', 'contracts_id' => 7, 'entities_id' => 1], ['printers_id' => 701, 'period_start' => '2026-12-01', 'contracts_id' => 8, 'entities_id' => 2]];
$check('retirée le premier jour : deux lignes du même jour, seule la cochée part', array_map(static fn(array $row): array => array_column($V::filterSelection($two, ['lines' => [$V::lineKey($row)]]), 'contracts_id'), $two), [[7], [8]]);
$check('ancienne sélection (imprimantes seules) : toute l\'imprimante', count($V::filterSelection(array_values(array_filter($oct7, static fn(array $r) => $r['printers_id'] === 701)), ['printers' => [701]])), 2);

// ── Mémoire : relevés lus et mesurés par paquets de 500 ─────────────────────────────
PluginPrintgestionPrinterCostsTab::$calls = [];
$GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'][] = ['id' => 99, 'contracts_id' => 99, 'type_cout' => 'both', 'rate' => '0.01', 'actif' => 1];
$c99 = $contract(99, 'PARC', '2026-01-01', 12);
$GLOBALS['DB']->tables['glpi_contracts'][] = ['id' => 99, 'name' => 'PARC'];
for ($i = 1; $i <= 1100; $i++) {
    $GLOBALS['DB']->tables['glpi_printers'][] = ['printers_id' => 20000 + $i, 'printer_name' => 'PARC' . $i, 'entities_id' => 2, 'entity_name' => 'ECOLE', 'is_deleted' => 0];
    $GLOBALS['DB']->tables['glpi_contracts_items'][] = $link(20000 + $i, $c99);
}
$B::computeForPeriod('2026-10-01', '2026-10-31', 2);
$check('1 100 imprimantes : relevés lus en paquets de 500 au plus', max(PluginPrintgestionPrinterCostsTab::$calls) <= 500 && array_sum(PluginPrintgestionPrinterCostsTab::$calls) >= 1100, true);

// ── Arrondis : chaque ligne arrondie une fois, le total est la somme des lignes ──────────
$rows = $B::computeForPeriod('2026-10-01', '2026-10-31');
$sum  = 0.0;
foreach ($rows as $row) {
    if ($row['total_cost'] !== round($row['total_cost'], 2)) {
        $sum = -1.0;
        break;
    }
    $sum = round($sum + $row['total_cost'], 2);
}
$check('lignes arrondies au centime, total des clients = somme des lignes', round(array_sum(array_column($B::groupByClient($rows), 'total_cost')), 2), $sum);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
