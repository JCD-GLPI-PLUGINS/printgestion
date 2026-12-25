<?php
/**
 * Forfaits mensuels d'un contrat (1.0.8), sans GLPI, sur une base en mémoire :
 *   - plusieurs forfaits s'additionnent, chacun compté une fois pour tout le contrat, quel que soit le nombre d'imprimantes ;
 *   - changer un montant ne l'ajoute pas : ajouts, changements, arrêts et annulations tirés au hasard, comparés à un modèle au
 *     jour près ; un nom déjà pris les mêmes jours est refusé ;
 *   - mois : au prorata, ou entiers (réglage) sans jamais compter un mois deux fois ; bornés aux jours où le contrat est en cours ;
 *   - à quel client ils vont : celui du contrat, ou celui de toutes ses imprimantes quand le contrat est rangé plus haut ; le client
 *     de chaque jour après un transfert ; une imprimante à la corbeille n'y change rien ;
 *   - dus sans page ni imprimante, dans le périmètre demandé seulement ;
 *   - jamais sur le contrat et sur l'imprimante : la saisie le refuse des deux côtés, le calcul n'en compte qu'un et le signale ;
 *     celui de l'imprimante s'arrête la veille de celui du contrat ;
 *   - aucun montant dans l'historique du contrat, lisible sans le droit de voir les tarifs ; rien à saisir sur un modèle.
 *
 * Usage : php test_contractfees.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('READ', 1);
define('UPDATE', 2);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
// Arbre : 0 racine ; 1 MAIRIE, dont 11 ÉCOLES et 12 STADE ; 2 GARAGE.
function getSonsOf($table, $id) { return [0 => [0, 1, 11, 12, 2], 1 => [1, 11, 12]][$id] ?? [$id]; }
// Comme GLPI : la racine est rendue comme parente d'elle-même.
function getAncestorsOf($table, $id) { return [0 => [0 => 0], 11 => [0 => 0, 1 => 1], 12 => [0 => 0, 1 => 1]][$id] ?? [0 => 0]; }

class CommonGLPI {}
class CommonDBTM extends CommonGLPI {
    public $fields = [];
    public function getID() { return (int) ($this->fields['id'] ?? 0); }
}
class Printer extends CommonDBTM {}
class Contract extends CommonDBTM { const RENEWAL_TACIT = 1; public function can($id, $right) { return true; } }
class Html { static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); } }
class Log { const HISTORY_LOG_SIMPLE_MESSAGE = 0; const HISTORY_DELETE_ITEM = 13; const HISTORY_ADD_RELATION = 15; const HISTORY_DEL_RELATION = 16; public static array $lines = []; static function history($id, $type, $changes, $link = '', $action = 0) { self::$lines[] = $changes[2]; } }
class Session { static function getLoginUserID() { return 7; } static function haveRight($r, $l) { return true; } public static array $hidden = []; static function haveAccessToEntity($id, $recursive = false) { return !in_array($id, self::$hidden, true); } }
class Dropdown { static function getDropdownName($table, $id) { return [1 => 'MAIRIE', 2 => 'GARAGE'][$id] ?? '#' . $id; } }
class PluginPrintgestionSecurity { static function canAccessPrinter($id) { return $id !== 13; } }
class PluginPrintgestionLogger { public static array $lines = []; static function info($c, $m) { self::$lines[] = $m; } static function error($c, $m, $e = null) { echo "journal : $m ", $e?->getMessage(), "\n"; } }
class PluginPrintgestionEntityscope { static function forContract(int $id): array { return ['entities_id' => 1, 'is_recursive' => 0]; } }
class PluginPrintgestionManualreading { static function getWarningsForPrinters(array $ids, string $from, string $to): array { return []; } }
class PluginPrintgestionPrinterCostsTab {
    public static array $pages  = [];
    /** Relevés réels d'une imprimante : id => [jour => total] ; sinon ses pages de la période d'un coup. */
    public static array $series = [];
    static function getReadingsForPrinters(array $ids, string $start, string $end, array $split = [], bool $skip = true): array {
        $out = [];
        foreach (array_intersect($ids, array_keys(self::$pages)) as $id) {
            $list = [['date' => date('Y-m-d', strtotime($start . ' -1 day')), 'total' => 1000, 'color' => 0, 'nb' => 1000], ['date' => $end, 'total' => 1000 + self::$pages[$id], 'color' => 0, 'nb' => 1000 + self::$pages[$id]]];
            $out[$id] = ['readings' => $list, 'last' => $end, 'in_period' => true, 'is_color' => false];
        }
        foreach (array_intersect_key(self::$series, array_flip($ids)) as $id => $totals) {
            $list     = array_map(static fn(string $day, int $total): array => ['date' => $day, 'total' => $total, 'color' => 0, 'nb' => $total], array_keys($totals), $totals);
            $out[$id] = ['readings' => $list, 'last' => max(array_keys($totals)), 'in_period' => true, 'is_color' => false];
        }
        return $out;
    }
}

/** Base en mémoire : égalités, listes, « > », « >= », OU ; une jointure rend les lignes de la table principale. */
class FeesDB {
    public array $tables = [];
    private int $next    = 1;
    private function match(array $row, array $where): bool {
        foreach ($where as $key => $value) {
            if ($key === 'OR') {
                if (array_filter(array_keys($value), fn($k): bool => $this->match($row, [$k => $value[$k]])) === []) {
                    return false;
                }
                continue;
            }
            if (is_int($key)) {
                if (is_array($value) && !$this->match($row, $value)) {
                    return false;
                }
                continue;
            }
            $have = $row[preg_replace('/^\w+\./', '', $key)] ?? null;
            $kept = is_array($value) ? match ($value[0] ?? null) { '>' => $have > $value[1], '>=' => $have >= $value[1], 'LIKE' => str_ends_with((string) $have, ltrim($value[1], '%')), default => in_array($have, $value) } : $have == $value;
            if (!$kept) {
                return false;
            }
        }
        return true;
    }
    public function request(array $criteria): ArrayIterator {
        $rows = array_values(array_filter($this->tables[preg_replace('/\s+AS\s+\w+$/i', '', $criteria['FROM'])] ?? [], fn(array $r): bool => $this->match($r, $criteria['WHERE'] ?? [])));
        return new class ($rows) extends ArrayIterator { public function current(): mixed { return $this->valid() ? parent::current() : null; } };
    }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack(): void {}
    public function insert(string $table, array $row): void { $this->tables[$table][] = ['id' => $this->next++] + $row + ['date_end' => null]; }
    public function update(string $table, array $values, array $where): void {
        foreach ($this->tables[$table] ?? [] as $i => $row) {
            if ($this->match($row, $where)) {
                $this->tables[$table][$i] = array_merge($row, $values);
            }
        }
    }
    public function delete(string $table, array $where): void { $this->tables[$table] = array_values(array_filter($this->tables[$table] ?? [], fn(array $r): bool => !$this->match($r, $where))); }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['period', 'printerrate', 'contractrate', 'contractfee', 'billingcounters', 'billing'] as $file) {
    require $inc . '/' . $file . '.class.php';
}
$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$F     = 'PluginPrintgestionContractfee';
$B     = 'PluginPrintgestionBilling';
$T     = $F::TABLE;
$RATES = 'glpi_plugin_printgestion_printerrates';
$B::setSettings([]);
$GLOBALS['DB'] = new FeesDB();
$DB            = $GLOBALS['DB'];

// Contrat $id et ses imprimantes (id => entité). La base simulée ne joint pas : chaque ligne porte les champs des deux tables.
$contract = static function (int $id, string $name, int $entity, string $begin, int $months, array $printers, array $more = []) use ($DB): Contract {
    $row = ['id' => $id, 'name' => $name, 'entities_id' => $entity, 'is_recursive' => $more['is_recursive'] ?? 1, 'begin_date' => $begin, 'duration' => $months, 'renewal' => 0, 'is_deleted' => $more['is_deleted'] ?? 0, 'is_template' => 0, 'contracttypes_id' => 0];
    $DB->tables['glpi_contracts'][] = $row;
    foreach ($printers as $printers_id => $at) {
        $DB->tables['glpi_printers'][] = ['id' => $printers_id, 'printers_id' => $printers_id, 'name' => 'IMP' . $printers_id, 'printer_name' => 'IMP' . $printers_id, 'entities_id' => $at, 'entity_name' => [1 => 'MAIRIE', 11 => 'MAIRIE > ÉCOLES', 12 => 'MAIRIE > STADE', 2 => 'GARAGE'][$at], 'contracts_id' => $id, 'is_deleted' => 0, 'is_template' => 0];
        $DB->tables['glpi_contracts_items'][] = ['items_id' => $printers_id, 'itemtype' => 'Printer'] + $row;
    }
    $item         = new Contract();
    $item->fields = $row;
    return $item;
};
$reset = static function () use ($DB): void {
    $DB->tables = ['glpi_entities' => array_map(static fn(int $id, string $name): array => ['id' => $id, 'completename' => $name], [0, 1, 11, 12, 2], ['Racine', 'MAIRIE', 'MAIRIE > ÉCOLES', 'MAIRIE > STADE', 'GARAGE'])];
    PluginPrintgestionPrinterrate::resetCache();
    PluginPrintgestionPrinterCostsTab::$pages = PluginPrintgestionPrinterCostsTab::$series = [];
    $_SESSION['glpiactiveentities'] = [0, 1, 11, 12, 2];
};
$fees  = static fn(array $rows): array => array_values(array_map(static fn(array $r): array => [$r['entity_name'], $r['fee_name'], $r['months'], $r['total_cost']], array_filter($rows, [$F, 'isLine'])));
$bill  = static fn(string $from, string $to, ?int $client = null, array $filters = []): array => $B::computeForPeriod($from, $to, $client, $filters);
$ids   = static fn(): array => array_column($DB->tables[$T] ?? [], 'id');

// ── Une fois par contrat, plusieurs s'additionnent ─────────────────────────────
$reset();
$c = $contract(5, 'C5', 1, '2026-01-01', 24, [11 => 1, 12 => 1, 14 => 1]);
$check('trois imprimantes, un forfait : ajouté', $F::addFee($c, ' Maintenance ', '110', '2026-06-01', ''), []);
$check('une seule ligne pour le mois, 110 €', $fees($bill('2026-07-01', '2026-07-31')), [['MAIRIE', 'Maintenance', 1.0, 110.0]]);
$check('un second forfait s\'additionne', [$F::addFee($c, 'Easy Print', '50,50', '2026-07-01', '2026-08-31'), array_sum(array_column($bill('2026-07-01', '2026-07-31'), 'total_cost'))], [[], 160.5]);
$check('trimestre : chacun ses mois', $fees($bill('2026-07-01', '2026-09-30')), [['MAIRIE', 'Maintenance', 3.0, 330.0], ['MAIRIE', 'Easy Print', 2.0, 101.0]]);
$check('ajout noté dans l\'historique du contrat sans son montant, écrit dans le journal du plugin', [Log::$lines[0], PluginPrintgestionLogger::$lines[0]],
    ['Print Gestion : forfait « Maintenance » ajouté, depuis le 01/06/2026.', 'Contrat 5, utilisateur 7 : forfait « Maintenance » ajouté, depuis le 01/06/2026. (110,00 €/mois)']);
$check('même nom les mêmes jours : refusé', count($F::addFee($c, 'maintenance', '120', '2026-07-01', '')), 1);
$check('même nom après la fin de l\'autre : accepté', $F::addFee($c, 'Easy Print', '60', '2026-09-01', ''), []);
$check('saisies refusées : sans nom, sans montant, 0, négatif, 3 décimales, date fausse, fin avant le début', array_map(static fn(array $a): int => count($F::addFee($c, ...$a)), [
    ['', '10', '2026-07-01', ''], ['A', '', '2026-07-01', ''], ['A', '0', '2026-07-01', ''], ['A', '-5', '2026-07-01', ''], ['A', '1,234', '2026-07-01', ''], ['A', '5', '2026-02-30', ''], ['A', '5', '2026-07-01', '2026-06-30'],
]), [1, 1, 1, 1, 1, 1, 1]);
$check('rien écrit par les refus', count($ids()), 3);

// ── Changer, arrêter, annuler ──────────────────────────────────────────────────
$reset();
$c = $contract(5, 'C5', 1, '2026-01-01', 24, [11 => 1]);
$F::addFee($c, 'Maintenance', '110', '2026-06-01', '');
[$root] = $ids();
$unchanged = null;
$check('110 → 120 à partir du 1er août : pas 230', [$F::changeFee($c, $root, 'Maintenance', '120', '2026-08-01'), $fees($bill('2026-07-01', '2026-08-31'))], [[], [['MAIRIE', 'Maintenance', 1.0, 110.0], ['MAIRIE', 'Maintenance', 1.0, 120.0]]]);
$check('changé en cours de mois : au prorata', [$F::changeFee($c, $root, 'Maintenance', '200', '2026-09-16'), $fees($bill('2026-09-01', '2026-09-30'))], [[], [['MAIRIE', 'Maintenance', 0.5, 60.0], ['MAIRIE', 'Maintenance', 0.5, 100.0]]]);
$check('partie de période écrite sur la ligne', array_column(array_filter($bill('2026-09-01', '2026-09-30'), [$F, 'isLine']), 'segment_label'), ['du 01/09/2026 au 15/09/2026', 'du 16/09/2026 au 30/09/2026']);
$B::setSettings(['prorate_price' => false]);
$check('sans prorata : le mois compté une fois, au dernier montant', $fees($bill('2026-09-01', '2026-09-30')), [['MAIRIE', 'Maintenance', 1.0, 200.0]]);
$F::endFee($c, $root, '2026-10-10');
$B::setSettings(['prorate_price' => false]);
$check('sans prorata, arrêté le 10 : son mois est dû', $fees($bill('2026-10-01', '2026-11-30')), [['MAIRIE', 'Maintenance', 1.0, 200.0]]);
$B::setSettings([]);
$check('au prorata, arrêté le 10 : 10 jours sur 31', $fees($bill('2026-10-01', '2026-11-30')), [['MAIRIE', 'Maintenance', 0.3226, 64.52]]);
$check('reprise : fin vidée', [$F::endFee($c, $root, ''), $fees($bill('2026-11-01', '2026-11-30'))], [[], [['MAIRIE', 'Maintenance', 1.0, 200.0]]]);
$check('même montant : rien d\'écrit', [$F::changeFee($c, $root, 'Maintenance', '200,00', '2026-10-01', $unchanged), $unchanged, count($ids())], [[], true, 3]);
$check('même date : corrigé, pas ajouté', [$F::changeFee($c, $root, 'Maintenance', '210', '2026-09-16'), count($ids()), $fees($bill('2026-10-01', '2026-10-31'))], [[], 3, [['MAIRIE', 'Maintenance', 1.0, 210.0]]]);
$check('changement annulé : le montant d\'avant reprend', [$F::deleteChange($c, $ids()[2]), $fees($bill('2026-10-01', '2026-10-31'))], [[], [['MAIRIE', 'Maintenance', 1.0, 120.0]]]);
$check('refusés : forfait d\'un autre contrat, première version annulée seule, fin avant le début', [
    count($F::changeFee($contract(6, 'C6', 1, '2026-01-01', 12, []), $root, 'Maintenance', '1', '2026-07-01')), count($F::deleteChange($c, $root)), count($F::endFee($c, $root, '2026-05-31')),
], [1, 1, 1]);
$check('modifié depuis une date passée : remplace le changement fait depuis', [$F::changeFee($c, $root, 'Maintenance', '130', '2026-07-01'), count($ids()), $fees($bill('2026-06-01', '2026-08-31'))],
    [[], 2, [['MAIRIE', 'Maintenance', 1.0, 110.0], ['MAIRIE', 'Maintenance', 2.0, 260.0]]]);
$check('montant d\'avant remis depuis une date passée : le changement part, rien ne s\'ajoute', [$F::changeFee($c, $root, 'Maintenance', '110', '2026-06-15'), count($ids()), $fees($bill('2026-06-01', '2026-08-31'))],
    [[], 1, [['MAIRIE', 'Maintenance', 3.0, 330.0]]]);
$check('date avant le début : le forfait commence plus tôt', [$F::changeFee($c, $root, 'Maintenance', '140', '2026-05-01'), count($ids()), $fees($bill('2026-04-01', '2026-06-30'))],
    [[], 1, [['MAIRIE', 'Maintenance', 2.0, 280.0]]]);
$month = date('Y-m-01');
$next  = date('Y-m-01', strtotime($month . ' +2 months'));
$later = date('Y-m-01', strtotime($month . ' +4 months'));
$spans = static fn(int $id): array => array_map(static fn(array $v): array => [$v['amount'], $v['from'], $v['to']], $F::of([5])[5][$id] ?? []);
$F::changeFee($c, $root, 'Maintenance', '150', $next);
$check('un changement prévu plus tard reste prévu', [$F::changeFee($c, $root, 'Maintenance', '145', $month), $spans($root)],
    [[], [[140.0, '2026-05-01', date('Y-m-d', strtotime($month . ' -1 day'))], [145.0, $month, date('Y-m-d', strtotime($next . ' -1 day'))], [150.0, $next, null]]]);
$F::addFee($c, 'Futur', '50', $next, '');
$future = max($ids());
$check('pas encore commencé, date seule changée : repoussé ; plus tôt : avancé', [$F::changeFee($c, $future, 'Futur', '50', $later), $spans($future), $F::changeFee($c, $future, 'Futur', '50', $next), $spans($future)],
    [[], [[50.0, $later, null]], [], [[50.0, $next, null]]]);
$F::deleteFee($c, $future);
$F::endFee($c, $root, '2026-12-31');
$check('changer après la fin : refusé', count($F::changeFee($c, $root, 'Maintenance', '1', '2027-01-01')), 1);
$check('supprimé avec tous ses montants', [$F::deleteFee($c, $root), $ids(), count($F::deleteFee($c, $root))], [[], [], 1]);

// Suites tirées au hasard autour d'aujourd'hui, comparées à un modèle au jour près : date => [nom, montant].
mt_srand(108);
$wrong = 0;
$today = date('Y-m-d');
$days  = array_map(static fn(int $n): string => date('Y-m-d', strtotime($today . ' ' . $n . ' days')), range(-60, 60));
$value = static function (array $fee, string $day): ?array {
    ksort($fee['changes']);
    $on = null;
    foreach ($fee['to'] === null || $day <= $fee['to'] ? $fee['changes'] : [] as $since => $what) {
        $on = $since <= $day ? $what : $on;
    }
    return $on;
};
for ($run = 0; $run < 300; $run++) {
    $reset();
    $c     = $contract(5, 'C5', 1, date('Y-m-d', strtotime($today . ' -1 year')), 60, [11 => 1]);
    $model = [];
    for ($step = 0; $step < 9; $step++) {
        $day    = $days[mt_rand(0, count($days) - 1)];
        $amount = (float) (10 * mt_rand(1, 3));
        $root   = $model === [] ? 0 : array_rand($model);
        $before = $ids();
        switch ($root === 0 ? 0 : mt_rand(0, 5)) {
            case 0:
                if ($F::addFee($c, 'F' . $step, (string) $amount, $day, '') === []) {
                    $model[current(array_diff($ids(), $before))] = ['to' => null, 'changes' => [$day => ['F' . $step, $amount]]];
                }
                break;
            case 1:
            case 2:
            case 3:
                $fee  = $model[$root];
                $name = current($fee['changes'])[0];
                $ok   = $F::changeFee($c, $root, $name, (string) $amount, $day) === [];
                if ($ok !== ($fee['to'] === null || $day <= $fee['to'])) { $wrong++; }
                if (!$ok) { break; }
                $start = min(array_keys($fee['changes']));
                $same  = $value($fee, $day) === [$name, $amount];
                $first = array_filter(array_keys($fee['changes']), static fn(string $since): bool => $since <= $day) === array_filter(array_keys($fee['changes']), static fn(string $since): bool => $since === $start);
                if ($same && $day > $start && $start > $today && $first) {
                    unset($fee['changes'][$start]);
                }
                $fee['changes'] = array_filter($fee['changes'], static fn(string $since): bool => $since <= $day || $since > max($today, $start), ARRAY_FILTER_USE_KEY);
                if ($value(['to' => null] + $fee, $day) !== [$name, $amount]) {
                    $fee['changes'][$day] = [$name, $amount];
                }
                $model[$root] = $fee;
                break;
            case 4:
                $to = mt_rand(0, 3) === 0 ? null : $day;
                $ok = $F::endFee($c, $root, (string) $to) === [];
                if ($ok !== ($to === null || $to >= min(array_keys($model[$root]['changes'])))) { $wrong++; }
                if ($ok) { $model[$root]['to'] = $to; }
                break;
            case 5:
                $row = current(array_filter($DB->tables[$T], static fn(array $r): bool => $r['version_of'] === $root));
                if ($row !== false && $F::deleteChange($c, $row['id']) === []) { unset($model[$root]['changes'][$row['date_start']]); }
        }
    }
    $got = $F::of([5])[5] ?? [];
    foreach ($days as $day) {
        foreach ($model as $id => $fee) {
            $on     = $F::clip($got[$id] ?? [], $day, $day);
            $wrong += count($on) > 1 || (isset($on[0]) ? [$on[0]['name'], $on[0]['amount']] : null) !== $value($fee, $day) ? 1 : 0;
        }
    }
}
$check('300 suites de gestes : même montant que le modèle chaque jour, jamais deux à la fois', $wrong, 0);

// ── Mois et jours du contrat ───────────────────────────────────────────────────
$reset();
$c = $contract(5, 'C5', 1, '2026-04-16', 3, [11 => 1]);
$F::addFee($c, 'Maintenance', '100', '2026-01-01', '');
$check('seulement les jours où le contrat est en cours (16/04 au 15/07)', $fees($bill('2026-01-01', '2026-12-31')), [['MAIRIE', 'Maintenance', round(0.5 + 1 + 1 + 15 / 31, 4), round(100 * round(2.5 + 15 / 31, 4), 2)]]);
$check('contrat terminé : plus rien', $bill('2026-08-01', '2026-08-31'), []);
$DB->tables['glpi_contracts'][0]['is_deleted'] = 1;
$check('contrat à la corbeille : plus rien', $fees($bill('2026-05-01', '2026-05-31')), []);
$check('mois sans prorata : trois versions, chaque mois une fois', $F::monthsWithoutProrata([['from' => '2026-11-10', 'to' => '2026-12-04'], ['from' => '2026-12-05', 'to' => '2027-01-31'], ['from' => '2027-02-01', 'to' => '2027-02-01']]), [1, 2, 1]);

// ── À quel client ──────────────────────────────────────────────────────────────
$ancestors = static fn(int $e): array => [0 => [], 11 => [0, 1], 12 => [0, 1]][$e] ?? [0];
$check('client : entité du contrat ; contrat à la racine, un seul client ; deux sites ; deux clients ; aucune imprimante ; imprimante partie ailleurs', [
    $F::clientOf(1, [1], $ancestors), $F::clientOf(0, [2, 2], $ancestors), $F::clientOf(0, [11, 12], $ancestors), $F::clientOf(0, [11, 2], $ancestors), $F::clientOf(1, [], $ancestors), $F::clientOf(1, [2], $ancestors),
], [1, 2, 1, 0, 1, 1]);
$reset();
$c = $contract(7, 'C7', 0, '2026-01-01', 24, [21 => 11, 22 => 12]);
$F::addFee($c, 'Maintenance', '80', '2026-01-01', '');
$check('contrat à la racine, imprimantes des deux sites de la mairie : facturé à la mairie, compris quand on la choisit', $fees($bill('2026-05-01', '2026-05-31', 1)), [['MAIRIE', 'Maintenance', 1.0, 80.0]]);
$check('autre client choisi : rien', $bill('2026-05-01', '2026-05-31', 2), []);
$_SESSION['glpiactiveentities'] = [11];
$check('utilisateur limité à un site : le forfait de la mairie ne lui est pas montré', $fees($bill('2026-05-01', '2026-05-31')), []);
$check('envoi programmé, sans session : les entités données', $fees($B::computeForPeriod('2026-05-01', '2026-05-31', null, [], [1, 11, 12])), [['MAIRIE', 'Maintenance', 1.0, 80.0]]);
$_SESSION['glpiactiveentities'] = [0, 1, 11, 12, 2];
$check('onglet d\'une imprimante : jamais le forfait du contrat', $fees($bill('2026-05-01', '2026-05-31', null, ['printers' => [21]])), []);
$reset();
$c = $contract(8, 'C8', 2, '2026-01-01', 24, []);
$F::addFee($c, 'Location', '35', '2026-01-01', '');
$check('contrat sans imprimante : son forfait est dû', $fees($bill('2026-05-01', '2026-05-31')), [['GARAGE', 'Location', 1.0, 35.0]]);

// Transfert : l'ancien client jusqu'à la veille, comme pour les pages. Entité du contrat ou de ses imprimantes, notée par GLPI.
$moved = static fn(string $type, int $id, string $at, int $old, int $new): array => ['id' => 1, 'items_id' => $id, 'itemtype' => $type, 'id_search_option' => $B::ENTITY_SEARCH_OPTION, 'date_mod' => $at . ' 10:00:00', 'old_value' => '', 'new_value' => '', 'old_id' => $old, 'new_id' => $new];
$half  = [['GARAGE', 'Maintenance', round(16 / 31, 4), round(100 * round(16 / 31, 4), 2)], ['MAIRIE', 'Maintenance', round(15 / 31, 4), round(100 * round(15 / 31, 4), 2)]];
$reset();
$c = $contract(5, 'C5', 2, '2026-01-01', 24, []);
$F::addFee($c, 'Maintenance', '100', '2026-01-01', '');
$DB->tables['glpi_logs'] = [$moved('Contract', 5, '2026-05-16', 1, 2)];
$check('contrat transféré le 16 : chaque client ses jours', $fees($bill('2026-05-01', '2026-05-31')), $half);
$check('période d\'avant le transfert : toujours à l\'ancien client ; d\'après : au nouveau', [$fees($bill('2026-04-01', '2026-04-30')), $fees($bill('2026-06-01', '2026-06-30'))], [[['MAIRIE', 'Maintenance', 1.0, 100.0]], [['GARAGE', 'Maintenance', 1.0, 100.0]]]);
$check('un seul des deux clients demandé : sa part seulement', $fees($bill('2026-05-01', '2026-05-31', 2)), [$half[0]]);
$B::setSettings(['split_entity' => false]);
$check('réglage coupé : tout au client actuel', $fees($bill('2026-05-01', '2026-05-31')), [['GARAGE', 'Maintenance', 1.0, 100.0]]);
$B::setSettings(['prorate_price' => false]);
$check('sans prorata : le mois du transfert compté une fois', array_sum(array_column($bill('2026-05-01', '2026-05-31'), 'total_cost')), 100.0);
$B::setSettings([]);
$reset();
$c = $contract(7, 'C7', 0, '2026-01-01', 24, [21 => 2, 22 => 2]);
$F::addFee($c, 'Maintenance', '100', '2026-01-01', '');
$DB->tables['glpi_logs'] = [$moved('Printer', 21, '2026-05-16', 1, 2), $moved('Printer', 22, '2026-05-16', 1, 2)];
$check('contrat à la racine, ses imprimantes transférées le 16 : pareil', $fees($bill('2026-05-01', '2026-05-31')), $half);
$reset();
$c = $contract(7, 'C7', 0, '2026-01-01', 24, [21 => 1, 22 => 2]);
$F::addFee($c, 'Maintenance', '100', '2026-01-01', '');
$DB->tables['glpi_printers'][1]['is_deleted'] = 1;
$check('imprimante d\'un autre client à la corbeille : le client reste le même', $fees($bill('2026-05-01', '2026-05-31')), [['MAIRIE', 'Maintenance', 1.0, 100.0]]);
$DB->tables['glpi_printers'][1]['entities_id'] = 1;
$DB->tables['glpi_printers'][0]['is_deleted'] = 1;
$check('contrat à la racine, client juste dessous : facturé au client, à l\'écran, seul choisi et dans son envoi', [$fees($bill('2026-05-01', '2026-05-31')), $fees($bill('2026-05-01', '2026-05-31', 1)), $fees($B::computeForPeriod('2026-05-01', '2026-05-31', null, [], [1, 11, 12]))],
    array_fill(0, 3, [['MAIRIE', 'Maintenance', 1.0, 100.0]]));
$check('toutes à la corbeille : le client reste le même', $fees($bill('2026-05-01', '2026-05-31')), [['MAIRIE', 'Maintenance', 1.0, 100.0]]);

// Imprimante venue d'un autre client : elle ne compte qu'à partir du jour où elle a été liée au contrat.
$link = static fn(int $contract, int $printer, string $at): array => ['id' => 1, 'items_id' => $contract, 'itemtype' => 'Contract', 'itemtype_link' => 'Printer', 'linked_action' => Log::HISTORY_ADD_RELATION, 'id_search_option' => 0, 'date_mod' => $at . ' 10:00:00', 'old_value' => '', 'new_value' => 'IMP' . $printer . ' (' . $printer . ')', 'old_id' => null, 'new_id' => null];
$quarter = static fn(): array => [$fees($bill('2026-10-01', '2026-12-31')), $fees($bill('2026-11-01', '2026-11-30', 1)), $fees($bill('2026-10-01', '2026-12-31', 2))];
$all_1   = [[['MAIRIE', 'Maintenance', 3.0, 300.0]], [['MAIRIE', 'Maintenance', 1.0, 100.0]], []];
$reset();
$c = $contract(7, 'C7', 0, '2026-01-01', 24, [21 => 1, 22 => 1]);
$F::addFee($c, 'Maintenance', '100', '2026-01-01', '');
$DB->tables['glpi_logs'] = [$moved('Printer', 22, '2026-12-12', 2, 1), $link(7, 22, '2026-12-12')];
$check('contrat à la racine, imprimante d\'un autre client transférée puis liée : les mois d\'avant ne changent pas de client', $quarter(), $all_1);
$DB->tables['glpi_printers'][0]['is_deleted'] = 1;
$check('elle remplace la première, mise à la corbeille : pareil', $quarter(), $all_1);
$DB->tables['glpi_logs'] = [$moved('Printer', 22, '2026-12-12', 2, 1), $link(7, 22, '2026-12-15')];
$check('liée trois jours après son transfert : pareil', $quarter(), $all_1);

// Imprimante remplacée : l'ancienne compte jusqu'à la veille, les mois déjà facturés gardent leur client.
$unlink = static fn(int $contract, int $printer, string $at): array => ['linked_action' => Log::HISTORY_DEL_RELATION, 'old_value' => 'IMP' . $printer . ' (' . $printer . ')', 'new_value' => ''] + $link($contract, $printer, $at);
$thrown = static fn(int $printer, string $at): array => ['id' => 1, 'items_id' => $printer, 'itemtype' => 'Printer', 'itemtype_link' => '0', 'linked_action' => Log::HISTORY_DELETE_ITEM, 'id_search_option' => 0, 'date_mod' => $at . ' 10:00:00', 'old_value' => '', 'new_value' => ''];
$sites  = static function (array $linked, array $others, array $logs, int $own = 1) use ($reset, $contract, $F, $DB): void {
    $reset();
    $F::addFee($contract(7, 'C7', $own, '2026-01-01', 24, $linked), 'Maintenance', '100', '2026-01-01', '');
    foreach ($others as $id => [$entity, $deleted]) { $DB->tables['glpi_printers'][] = ['id' => $id, 'printers_id' => $id, 'printer_name' => 'IMP' . $id, 'name' => 'IMP' . $id, 'entities_id' => $entity, 'is_deleted' => $deleted, 'is_template' => 0]; }
    $DB->tables['glpi_logs'] = $logs;
};
$clients = static function (string $from, string $to) use ($bill, $F): array {
    $lines = array_map(static fn(array $r): array => [$r['entities_id'], $r['period_start'], $r['period_end']], array_values(array_filter($bill($from, $to), [$F, 'isLine'])));
    usort($lines, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
    return $lines;
};
$q4      = [[1, '2026-10-01', '2026-12-31']];
$sites([21 => 11, 23 => 12], [22 => [12, 0]], [$link(7, 23, '2026-12-12'), $unlink(7, 22, '2026-12-12')]);
$check('deux sites, imprimante déliée et remplacée le même jour : le client ne change jamais', [$clients('2026-10-01', '2026-12-31'), $clients('2026-11-01', '2026-11-30')], [$q4, [[1, '2026-11-01', '2026-11-30']]]);
$sites([21 => 11, 22 => 12, 23 => 12], [], [$thrown(22, '2026-12-12'), $link(7, 23, '2026-12-12')]);
$DB->tables['glpi_printers'][1]['is_deleted'] = 1;
$check('l\'ancienne mise à la corbeille : pareil', $clients('2026-10-01', '2026-12-31'), $q4);
$sites([21 => 1, 23 => 2], [22 => [2, 0]], [$link(7, 23, '2026-12-12'), $unlink(7, 22, '2026-12-12')], 0);
$check('contrat à la racine partagé par deux clients : pareil', $clients('2026-10-01', '2026-12-31'), [[0, '2026-10-01', '2026-12-31']]);
$sites([21 => 11, 22 => 12], [], [$unlink(7, 22, '2026-12-12'), $link(7, 22, '2026-12-12')]);
$check('déliée puis reliée le même jour : rien ne change', $clients('2026-10-01', '2026-12-31'), $q4);
$sites([21 => 11, 22 => 12], [], [$link(7, 21, '2026-12-11'), $link(7, 22, '2026-12-12')]);
$check('contrat rempli en deux jours : un seul client, dès le début', $clients('2026-12-01', '2026-12-31'), [[1, '2026-12-01', '2026-12-31']]);
$check('le même, vu à partir du lendemain de la première : pareil', $clients('2026-12-12', '2026-12-31'), [[1, '2026-12-12', '2026-12-31']]);
$sites([21 => 11, 22 => 12], [], [$link(7, 22, '2026-12-12')]);
$check('imprimante ajoutée sur un second site : les mois d\'avant restent au premier', $clients('2026-11-01', '2026-12-31'), [[11, '2026-11-01', '2026-12-11'], [1, '2026-12-12', '2026-12-31']]);
$sites([21 => 11], [22 => [12, 0]], [$unlink(7, 22, '2026-12-12')]);
$check('imprimante retirée d\'un second site : le site qui reste, à partir de ce jour', $clients('2026-11-01', '2026-12-31'), [[1, '2026-11-01', '2026-12-11'], [11, '2026-12-12', '2026-12-31']]);
$sites([23 => 11], [22 => [11, 0]], [$unlink(7, 22, '2026-11-10'), $link(7, 23, '2026-12-12')]);
$check('remplacée un mois plus tard : pas de trou', $clients('2026-10-01', '2026-12-31'), [[11, '2026-10-01', '2026-12-31']]);
$sites([], [22 => [1, 0]], [$unlink(7, 22, '2026-12-12')], 0);
$check('dernière imprimante déliée : son client garde le forfait', $clients('2026-12-01', '2026-12-31'), [[1, '2026-12-01', '2026-12-31']]);
$check('les mois suivants aussi, même vus longtemps après', [$clients('2027-01-01', '2027-01-31'), $clients('2027-06-01', '2027-06-30')], [[[1, '2027-01-01', '2027-01-31']], [[1, '2027-06-01', '2027-06-30']]]);
$sites([23 => 1], [22 => [1, 0]], [$unlink(7, 22, '2026-10-05'), $link(7, 23, '2026-12-02')], 0);
$check('contrat rangé plus haut, vide deux mois puis imprimante remplacée : le rapport déjà envoyé reste vrai', [$clients('2026-10-01', '2026-10-31'), $clients('2026-11-01', '2026-11-30')], [[[1, '2026-10-01', '2026-10-31']], [[1, '2026-11-01', '2026-11-30']]]);
$sites([23 => 1], [22 => [2, 0]], [$unlink(7, 22, '2026-10-05'), $moved('Printer', 22, '2026-10-09', 1, 2), $link(7, 23, '2026-12-02')], 0);
$check('l\'ancienne renvoyée ailleurs ensuite (stock) : le forfait ne la suit pas', [$clients('2026-10-01', '2026-10-31'), $clients('2026-11-01', '2026-11-30')], [[[1, '2026-10-01', '2026-10-31']], [[1, '2026-11-01', '2026-11-30']]]);
$sites([23 => 2], [21 => [11, 0], 22 => [12, 0]], [$unlink(7, 21, '2026-03-05'), $unlink(7, 22, '2026-03-05'), $link(7, 23, '2026-12-02')], 0);
$check('deux sites retirés le même jour, un autre client plus tard : chacun ses mois', $clients('2026-11-01', '2026-12-31'), [[1, '2026-11-01', '2026-12-01'], [2, '2026-12-02', '2026-12-31']]);
$sites([21 => 11], [], [$unlink(7, 99, '2026-12-12')]);
$check('imprimante supprimée définitivement : sans erreur, les autres disent le client', $clients('2026-12-01', '2026-12-31'), [[11, '2026-12-01', '2026-12-31']]);
$check('période à l\'envers : rien, sans erreur', $bill('2026-12-31', '2026-12-01'), []);

// ── Imprimante retirée de son contrat avant l'envoi du mois : ses pages restent dues ────────
$left = static function (array $logs, array $others = [], int $entity = 1) use ($sites, $DB): void {
    $sites([21 => 1], [22 => [$entity, 0]], $logs);
    foreach ($others as $id => [$begin, $printer]) {
        $row = ['id' => $id, 'name' => 'C' . $id, 'begin_date' => $begin] + $DB->tables['glpi_contracts'][0];
        $DB->tables['glpi_contracts'][] = $row;
        $DB->tables['glpi_contracts_items'][] = ['items_id' => $printer, 'itemtype' => 'Printer'] + $row;
    }
    $DB->tables['glpi_plugin_printgestion_contractrates'] = array_map(static fn(int $id): array => ['id' => $id, 'contracts_id' => $id, 'type_cout' => 'nb', 'rate' => $id === 7 ? '0.01' : '0.02', 'actif' => 1], array_merge([7], array_keys($others)));
    PluginPrintgestionPrinterCostsTab::$pages = [21 => 100, 22 => 310];
};
$pages = static fn(string $from, string $to, array $filters = []): array => array_map(static fn(array $r): array => [$r['contracts_id'], $r['period_start'], $r['period_end'], $r['rate_nb'], $r['flags_codes']],
    array_values(array_filter($bill($from, $to, null, $filters + ['activity' => false]), static fn(array $r): bool => $r['printers_id'] === 22)));
$left([$unlink(7, 22, '2026-11-30')]);
$check('retirée le 30 : ses jours d\'avant au tarif du contrat, ligne signalée', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-29', 0.01, 'contract_left,contract_change']]);
$left([$unlink(7, 22, '2026-12-01')]);
$check('retirée le 1er, avant l\'envoi : le mois entier', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']]);
$check('le mois d\'après : plus rien', $pages('2026-12-01', '2026-12-31'), []);
$rows = $bill('2026-11-01', '2026-11-30');
$row  = array_values(array_filter($rows, static fn(array $r): bool => $r['printers_id'] === 22))[0];
$check('pages, montant et phrase', [$row['pages_nb'], $row['total_cost'], $row['to_check'], $row['flags_text']], [310, 3.1, true, 'Retirée du contrat « C7 » le 01/12/2026 : ses pages d\'avant le retrait sont comptées à ce contrat.']);
$check('envoi programmé où il ne reste qu\'elle : le forfait reste avec ses pages', array_map(static fn(array $r): string => $r['printer_name'] . ($r['fee_name'] ?? ''), $F::withoutPrinters($rows, [21])), ['IMP22', 'Maintenance']);
$check('décochée elle aussi : tout part', $F::withoutPrinters($rows, [21, 22]), []);
$left([$unlink(7, 22, '2026-10-31')]);
$check('retirée avant la période : rien', $pages('2026-11-01', '2026-11-30'), []);
$left([$link(7, 22, '2026-11-12'), $unlink(7, 22, '2026-11-12')]);
$check('liée par erreur et retirée le même jour : rien', $pages('2026-11-01', '2026-11-30'), []);
$left([$unlink(7, 22, '2026-11-20'), $link(7, 22, '2026-11-25'), $unlink(7, 22, '2026-11-25')]);
$check('remise par erreur et retirée le même jour : le premier retrait compte', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-19', 0.01, 'no_reading,contract_left,contract_change']]);
$left([$unlink(7, 22, '2026-12-01')], [8 => ['2026-12-01', 22]]);
$check('contrat remplacé par un nouveau qui commence après : l\'ancien mois à l\'ancien contrat', [$pages('2026-11-01', '2026-11-30'), $pages('2026-12-01', '2026-12-31')], [[[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']], [[8, '2026-12-01', '2026-12-31', 0.02, '']]]);
$left([$unlink(7, 22, '2026-12-01')], [8 => ['2026-02-01', 22]]);
$check('autre contrat déjà en cours ces jours-là : rien ne change', $pages('2026-11-01', '2026-11-30'), [[8, '2026-11-01', '2026-11-30', 0.02, '']]);
$left([$unlink(7, 22, '2026-12-01')], [], 2);
$check('imprimante d\'un client qui ne voit pas ce contrat : rien', $pages('2026-11-01', '2026-11-30'), []);
$left([$unlink(7, 22, '2026-12-01')], [8 => ['2026-02-01', 22]]);
unset($DB->tables['glpi_plugin_printgestion_contractrates'][1]);
$check('l\'autre contrat n\'a aucun tarif (maintenance) : celui qu\'elle a quitté, qui en a un', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']]);
// Partie chez un autre client, dont le contrat était déjà en cours.
$gone = static function (array $logs, bool $relinked) use ($left, $moved, $DB): void {
    $left(array_merge($logs, [$moved('Printer', 22, '2026-12-01', 1, 2)]), $relinked ? [8 => ['2026-02-01', 22]] : [], 2);
    foreach ($relinked ? ['glpi_contracts', 'glpi_contracts_items'] : [] as $table) {
        $DB->tables[$table][count($DB->tables[$table]) - 1]['entities_id'] = 2;
    }
};
$gone([$unlink(7, 22, '2026-12-01')], true);
$check('retirée et liée au contrat d\'un autre client : l\'ancien client garde son contrat et son tarif', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']]);
$gone([$link(7, 22, '2026-02-01')], false);
$check('transfert GLPI qui efface le lien sans l\'écrire : le retrait date du transfert', [$pages('2026-11-01', '2026-11-30'), $pages('2026-12-01', '2026-12-31')], [[[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']], []]);
$gone([$link(7, 22, '2026-02-01')], true);
$check('transfert GLPI qui copie le contrat chez le nouveau client : l\'ancien client garde le sien', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']]);
$gone([$unlink(7, 22, '2026-12-01')], false);
$B::setSettings(['split_entity' => false]);
$check('sans coupe au changement de client : ses pages restent, signalées, chez le client d\'aujourd\'hui', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 0.01, 'contract_entity,contract_left']]);
$sites([], [22 => [1, 0]], [$unlink(7, 22, '2026-10-12')], 0);
$B::setSettings(['split_entity' => false]);
$check('sans coupe, contrat rangé plus haut qui n\'a plus d\'imprimante : le client de la dernière', $clients('2026-10-01', '2026-11-30'), [[1, '2026-10-01', '2026-11-30']]);
$left([$unlink(7, 22, '2026-11-16')]);
$B::setSettings(['prorate_price' => false]);
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 22, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '30.00', 'date_start' => '2026-01-01']];
$DB->tables[$T]     = [];
PluginPrintgestionPrinterrate::resetCache();
$check('sans prorata, son propre forfait : le mois du retrait est dû en entier', array_map(static fn(array $r): array => [$r['period_end'], $r['contract_price_total']], $bill('2026-10-01', '2026-12-31', null, ['printers' => [22]])), [['2026-11-15', 60.0]]);
$B::setSettings([]);
$window = static fn(string $removed, array $rates): array => $B::readingWindows([['from' => '2026-12-01', 'to' => '2026-12-09', 'rates' => [1], 'removed' => $removed], ['from' => '2026-12-10', 'to' => '2026-12-31', 'rates' => $rates, 'removed' => '']]);
$check('relevé du jour du retrait : au contrat quitté si aucun autre avec un tarif ne suit, sinon au suivant', [$window('2026-12-10', []), $window('2026-12-10', [1]), $window('2026-12-15', [])],
    [[['2026-12-01', '2026-12-10'], ['2026-12-11', '2026-12-31']], [['2026-12-01', '2026-12-09'], ['2026-12-10', '2026-12-31']], [['2026-12-01', '2026-12-09'], ['2026-12-10', '2026-12-31']]]);
// Livrée puis liée le même jour, ou passée d'un site à l'autre : ce changement d'entité-là n'est pas la fin du lien.
$ended = static fn(string $linked, array $changes, array $blind): ?string => $F::endedByTransfer([[substr($linked, 0, 10), true, $linked]], array_map(static fn(array $c): array => ['date' => $c[0], 'old' => 0, 'new' => $c[1]], $changes), static fn(int $entity): bool => !in_array($entity, $blind, true))[1][0] ?? null;
$check('fin d\'un lien effacé par un transfert : après le lien, vers qui ne voit pas le contrat, sinon le dernier changement', [
    $ended('2026-11-12 14:00:00', [['2026-11-12 10:00:00', 1], ['2026-12-15 09:00:00', 2]], [2]),
    $ended('2026-01-02 10:00:00', [['2026-03-10 09:00:00', 12], ['2026-12-15 09:00:00', 2], ['2026-12-20 09:00:00', 2]], [2]),
    $ended('2026-01-02 10:00:00', [['2026-03-10 09:00:00', 12], ['2026-04-10 09:00:00', 11]], [2]),
    $ended('2026-11-12 14:00:00', [['2026-11-12 10:00:00', 1]], [2]),
], ['2026-12-15', '2026-12-15', '2026-04-10', null]);
$at = static fn(array $log, string $hour): array => ['date_mod' => substr($log['date_mod'], 0, 11) . $hour] + $log;
$left([$at($moved('Printer', 22, '2026-11-12', 2, 1), '08:00:00'), $link(7, 22, '2026-11-12'), $moved('Printer', 22, '2026-12-15', 1, 2)], [], 2);
$check('livrée et liée le même jour, repartie par un transfert un mois plus tard : ses deux mois restent dus', [$pages('2026-11-01', '2026-11-30'), $pages('2026-12-01', '2026-12-31')],
    [[[7, '2026-11-12', '2026-11-30', 0.01, 'contract_left,moved']], [[7, '2026-12-01', '2026-12-14', 0.01, 'no_reading,contract_left,moved']]]);
$left([$link(7, 22, '2026-01-02'), $moved('Printer', 22, '2026-03-10', 11, 12), $moved('Printer', 22, '2026-12-15', 12, 2)], [], 2);
$check('passée d\'un site à l\'autre avant : le lien dure jusqu\'au départ de chez le client', $pages('2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 0.01, 'contract_left']]);
$sites([], [22 => [2, 0]], [$link(7, 22, '2026-01-02'), $moved('Printer', 22, '2026-03-10', 11, 12), $moved('Printer', 22, '2026-12-15', 12, 2)]);
$check('et le forfait du contrat vidé reste au dernier site, pas au premier', $clients('2026-11-01', '2026-12-31'), [[12, '2026-11-01', '2026-12-31']]);
// Relevés réels autour d'un retrait : aucune page perdue, aucune comptée deux fois.
$read = static function (array $totals, string $from, string $to) use ($bill): array {
    PluginPrintgestionPrinterCostsTab::$pages  = [];
    PluginPrintgestionPrinterCostsTab::$series = [22 => $totals];
    return array_map(static fn(array $r): array => [$r['contracts_id'], $r['period_start'], $r['period_end'], $r['pages_nb'], $r['contract_price_total']], array_values(array_filter($bill($from, $to), static fn(array $r): bool => $r['printers_id'] === 22)));
};
$counts = ['2026-10-31' => 1000, '2026-11-05' => 1200, '2026-12-01' => 4000, '2026-12-20' => 4500];
$left([$unlink(7, 22, '2026-12-01')]);
$check('retirée le 1er : novembre, puis le relevé du 1er en décembre, et le même total d\'un seul tenant', [$read($counts, '2026-11-01', '2026-11-30'), $read($counts, '2026-12-01', '2026-12-31'), $read($counts, '2026-11-01', '2026-12-31')],
    [[[7, '2026-11-01', '2026-11-30', 200, 0.0]], [[7, '2026-12-01', '2026-12-01', 2800, 0.0]], [[7, '2026-11-01', '2026-11-30', 3000, 0.0]]]);
$check('retirée le 1er sans relevé ce jour-là : pas de ligne vide', $read(['2026-10-31' => 1000, '2026-11-30' => 1200, '2026-12-20' => 4500], '2026-12-01', '2026-12-31'), []);
$left([$unlink(7, 22, '2026-12-01')], [8 => ['2026-12-01', 22]]);
$check('retirée le 1er et liée à un autre contrat avec un tarif : le relevé est au nouveau', $read($counts, '2026-12-01', '2026-12-31'), [[8, '2026-12-01', '2026-12-31', 3300, 0.0]]);
$left([$unlink(7, 22, '2026-12-01')]);
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 22, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '30.00', 'date_start' => '2026-01-01']];
$DB->tables[$T]     = [];
PluginPrintgestionPrinterrate::resetCache();
foreach ([true, false] as $prorate) {
    $B::setSettings(['prorate_price' => $prorate]);
    $check('son propre forfait n\'est pas dû pour ce seul relevé, prorata ' . ($prorate ? 'compris' : 'coupé'), $read($counts, '2026-12-01', '2026-12-31'), [[7, '2026-12-01', '2026-12-01', 2800, 0.0]]);
}
$B::setSettings([]);
PluginPrintgestionPrinterrate::resetCache();
$left([$link(7, 22, '2026-02-01'), $moved('Printer', 22, '2026-12-15', 1, 2)], [8 => ['2026-02-01', 22]], 2);
unset($DB->tables['glpi_plugin_printgestion_contractrates'][1]);
foreach (['glpi_contracts', 'glpi_contracts_items'] as $table) {
    $DB->tables[$table][count($DB->tables[$table]) - 1]['entities_id'] = 2;
}
$check('transfert GLPI qui copie le contrat sans ses tarifs : le relevé du départ est au client quitté', $read(['2026-11-30' => 1000, '2026-12-15' => 6000, '2026-12-20' => 6100], '2026-12-01', '2026-12-31'),
    [[8, '2026-12-15', '2026-12-31', 100, 0.0], [7, '2026-12-01', '2026-12-14', 5000, 0.0]]);
// Le transfert emporte le contrat au stock avec elle, elle en est retirée ensuite : ses pages d'avant restent à l'ancien client.
$carried = static function (string $transfer, string $removal) use ($left, $moved, $link, $unlink, $DB): void {
    $left([$link(7, 22, '2026-01-02'), $moved('Printer', 22, $transfer, 1, 2), $moved('Contract', 7, $transfer, 1, 2), $unlink(7, 22, $removal)], [], 2);
    $DB->tables['glpi_contracts'][0]['entities_id'] = 2;
};
$carry = ['2026-10-31' => 1000, '2026-11-30' => 3000, '2026-12-01' => 4000, '2026-12-10' => 4500];
$carried('2026-12-01', '2026-12-01');
$check('contrat emporté par le transfert, retirée le même jour : novembre, puis le relevé du 1er', [$read($carry, '2026-11-01', '2026-11-30'), $read($carry, '2026-12-01', '2026-12-31')],
    [[[7, '2026-11-01', '2026-11-30', 2000, 0.0]], [[7, '2026-12-01', '2026-12-01', 1000, 0.0]]]);
$carried('2026-12-10', '2026-12-12');
$check('retirée deux jours après : novembre reste à l\'ancien client', [$read($carry, '2026-11-01', '2026-11-30'), array_column($bill('2026-11-01', '2026-11-30'), 'entities_id', 'printers_id')[22]], [[[7, '2026-11-01', '2026-11-30', 2000, 0.0]], 1]);
// Passée dans un contrat déjà en cours : il ne compte que du jour où elle y entre, sauf s'il vient de commencer ou s'il est choisi.
$swap = ['2026-10-31' => 1000, '2026-11-30' => 3000, '2026-12-09' => 3500, '2026-12-20' => 4600];
$left([$link(8, 21, '2026-02-01'), $unlink(8, 21, '2026-11-20'), $unlink(7, 22, '2026-12-10'), $link(8, 22, '2026-12-10')], [8 => ['2026-02-01', 22]]);
$DB->tables['glpi_printers'][1]['contracts_id'] = 8;
$check('autre contrat en cours depuis longtemps : l\'ancien garde les jours d\'avant', [$read($swap, '2026-11-01', '2026-11-30'), $read($swap, '2026-12-01', '2026-12-31')],
    [[[7, '2026-11-01', '2026-11-30', 2000, 0.0]], [[7, '2026-12-01', '2026-12-09', 500, 0.0], [8, '2026-12-10', '2026-12-31', 1100, 0.0]]]);
$left([$link(8, 99, '2026-02-01'), $unlink(7, 22, '2026-12-10'), $link(8, 22, '2026-12-10')], [8 => ['2026-02-01', 22]]);
$DB->tables['glpi_printers'][1]['contracts_id'] = 8;
$check('sa seule imprimante d\'avant supprimée définitivement : ce n\'est pas un contrat neuf', $read($swap, '2026-11-01', '2026-11-30'), [[7, '2026-11-01', '2026-11-30', 2000, 0.0]]);
$left([$link(8, 21, '2026-02-01'), $link(9, 21, '2026-03-01'), $unlink(7, 22, '2026-11-10'), $link(8, 22, '2026-11-10'), $unlink(8, 21, '2026-11-20'), $unlink(9, 21, '2026-11-20'), $unlink(8, 22, '2026-12-10'), $link(9, 22, '2026-12-10')], [8 => ['2026-02-01', 21], 9 => ['2026-03-01', 22]]);
$DB->tables['glpi_printers'][1]['contracts_id'] = 9;
$check('trois contrats à la suite : chacun ses jours', $read(['2026-10-31' => 1000, '2026-11-09' => 1300, '2026-12-09' => 3500, '2026-12-20' => 4600], '2026-11-01', '2026-12-31'),
    [[7, '2026-11-01', '2026-11-09', 300, 0.0], [8, '2026-11-10', '2026-12-09', 2200, 0.0], [9, '2026-12-10', '2026-12-31', 1100, 0.0]]);
$left([$link(9, 21, '2026-03-01'), $unlink(9, 21, '2026-11-20'), $link(9, 22, '2026-12-10')], [9 => ['2026-03-01', 22]]);
$DB->tables['glpi_contracts_items'][] = ['items_id' => 22, 'itemtype' => 'Printer'] + $DB->tables['glpi_contracts'][0];
$DB->tables['glpi_printers'][1]['contracts_id'] = 9;
$check('ajoutée à un second contrat sans quitter le premier : le second ne compte que de ce jour-là, par mois ou d\'un seul tenant', [$read($swap, '2026-11-01', '2026-11-30'), $read($swap, '2026-12-01', '2026-12-31'), $read($swap, '2026-11-01', '2026-12-31')],
    [[[7, '2026-11-01', '2026-11-30', 2000, 0.0]], [[7, '2026-12-01', '2026-12-09', 500, 0.0], [9, '2026-12-10', '2026-12-31', 1100, 0.0]], [[7, '2026-11-01', '2026-12-09', 2500, 0.0], [9, '2026-12-10', '2026-12-31', 1100, 0.0]]]);
$left([$link(7, 22, '2026-01-02'), $moved('Contract', 7, '2026-12-05', 1, 11), $unlink(7, 22, '2026-12-10')], [], 11);
$DB->tables['glpi_contracts'][0] = ['entities_id' => 11, 'is_recursive' => 0] + $DB->tables['glpi_contracts'][0];
$check('contrat du groupe ramené au client sans ses sous-entités, imprimante retirée ensuite : ses jours d\'avant restent', array_column($read($swap, '2026-11-01', '2026-11-30'), 3, 0), [7 => 2000]);
$left([$link(8, 21, '2026-02-01'), $unlink(8, 21, '2026-11-20'), $unlink(7, 22, '2026-12-10'), $link(8, 22, '2026-12-10')], [8 => ['2026-02-01', 22]]);
$DB->tables['glpi_printers'][1]['contracts_id'] = 8;
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 22, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => null, 'contracts_id' => 8, 'date_start' => '2026-11-01']];
PluginPrintgestionPrinterrate::resetCache();
$check('le nouveau contrat choisi à une date passée : il s\'applique depuis cette date', $read($swap, '2026-11-01', '2026-12-31'), [[8, '2026-11-01', '2026-12-31', 3600, 0.0]]);
$DB->tables[$RATES] = [];
PluginPrintgestionPrinterrate::resetCache();
$left([$unlink(7, 22, '2026-12-05'), $link(8, 22, '2026-12-05')], [8 => ['2026-12-01', 22]]);
$check('contrat neuf saisi quelques jours après son début : il compte depuis son début', $read($swap, '2026-12-01', '2026-12-31'), [[8, '2026-12-01', '2026-12-31', 1600, 0.0]]);
$check('jours dans un contrat : arrivée, départ, rien de connu', [
    array_map(static fn(string $day): bool => $F::isLinkedOn([['2026-12-05', '2026-12-09'], ['2026-12-20', null]], $day), ['2026-12-04', '2026-12-05', '2026-12-09', '2026-12-10', '2026-12-31']),
    $F::isLinkedOn([], '2026-01-01'), $F::linkBoundaries([['', '2026-12-09'], ['2026-12-20', null]]),
], [[false, true, true, false, true], true, ['2026-12-20', '2026-12-10']]);
// Contrat vidé dans la semaine : c'est quand même le contrat de cette imprimante.
$sites([], [22 => [1, 0]], [$link(7, 22, '2026-11-12'), $unlink(7, 22, '2026-11-17')], 0);
$check('contrat vidé cinq jours après son premier lien : son client garde le forfait', $clients('2026-11-01', '2026-12-31'), [[1, '2026-11-01', '2026-12-31']]);
// Deux envois pour un client, chacun son imprimante : le contrat vidé reste à l'envoi de la sienne.
$only = static fn(array $excluded, string $from, string $to): int => count(array_filter($F::withoutPrinters($bill($from, $to), $excluded), [$F, 'isLine']));
$sites([], [21 => [1, 0], 22 => [1, 0]], [$unlink(7, 22, '2026-12-01')]);
$check('contrat vidé : le forfait suit sa dernière imprimante, ce mois-là et les suivants', [$only([22], '2026-11-01', '2026-11-30'), $only([21], '2026-11-01', '2026-11-30'), $only([22], '2027-02-01', '2027-02-28'), $only([21], '2027-02-01', '2027-02-28')], [0, 1, 0, 1]);
$closing = ['printers_id' => 22, 'contracts_id' => 7, 'period_start' => '2026-12-01', 'closing' => true];
$sites([21 => 1], [22 => [1, 0]], [$unlink(7, 22, '2026-12-01')]);
$fee_row = array_values(array_filter($bill('2026-12-01', '2026-12-31'), [$F, 'isLine']))[0];
$check('le relevé du jour du retrait ne ramène pas le forfait dans un second envoi', [count($F::withoutPrinters([$closing, $fee_row], [21])), count($F::withoutPrinters([['closing' => false] + $closing, $fee_row], [21]))], [1, 2]);
$sites([], [21 => [1, 0]], [$link(7, 22, '2026-01-02')]);
$check('dernière imprimante supprimée définitivement sans avoir été déliée : pareil, compté une seule fois', [$only([22], '2026-11-01', '2026-11-30'), $only([21], '2026-11-01', '2026-11-30')], [0, 1]);
$sites([], [21 => [1, 0]], [$link(7, 22, '2024-01-02'), $link(7, 21, '2025-01-02'), $unlink(7, 21, '2026-12-01')]);
$check('supprimée avant l\'arrivée d\'une autre, partie depuis : c\'est l\'autre qui décide', [$only([21], '2026-11-01', '2026-11-30'), $only([22], '2026-11-01', '2026-11-30')], [0, 1]);
$sites([], [21 => [1, 0], 22 => [1, 0]], [$unlink(7, 22, '2026-12-01')]);
$check('à l\'enregistrement : prévenu seulement si l\'envoi le compte', [count($F::scheduleNotes([21], [22], [1, 11, 12], true)), count($F::scheduleNotes([22], [21], [1, 11, 12], true))], [0, 1]);
$DB->tables['glpi_printers'] = [];
$check('sa dernière imprimante supprimée définitivement : pareil', [$only([22], '2027-02-01', '2027-02-28'), $only([21], '2027-02-01', '2027-02-28')], [0, 1]);
$sites([], [], []);
$check('contrat qui n\'a jamais eu d\'imprimante : dans chaque envoi, prévenu', [$only([22], '2026-11-01', '2026-11-30'), count($F::scheduleNotes([21], [22], [1, 11, 12], true))], [1, 1]);

$left([$unlink(7, 22, '2026-11-16')]);
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 22, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '30.00', 'date_start' => '2026-01-01']];
$DB->tables[$T]     = [];
PluginPrintgestionPrinterrate::resetCache();
$check('son propre forfait : les jours sous contrat', array_values(array_filter(array_column($bill('2026-11-01', '2026-11-30'), 'contract_price_total'))), [15.0]);

// ── Avec les pages : lignes, totaux ────────────────────────────────────────────
$reset();
$c = $contract(5, 'C5', 1, '2026-01-01', 24, [11 => 1, 12 => 1, 14 => 1]);
$DB->tables['glpi_plugin_printgestion_contractrates'] = [['id' => 1, 'contracts_id' => 5, 'type_cout' => 'nb', 'rate' => '0.01', 'actif' => 1]];
PluginPrintgestionPrinterCostsTab::$pages = [11 => 1000, 12 => 500, 14 => 0];
$F::addFee($c, 'Maintenance', '110', '2026-01-01', '');
$F::addFee($c, 'Forfait Easy Print', '50', '2026-01-01', '');
$rows = $bill('2026-05-01', '2026-05-31');
$check('imprimantes puis forfaits du client', array_map(static fn(array $r): string => $r['printer_name'] . $r['fee_name'], array_map(static fn(array $r): array => $r + ['fee_name' => ''], $rows)), ['IMP11', 'IMP12', 'Maintenance', 'Forfait Easy Print']);
$client = $B::groupByClient($rows)[0];
$check('client : deux imprimantes, 15 € de pages, 160 € de forfaits', [$client['printers'], $client['contract_price_total'], $client['total_cost'], count($B::groupByClient($rows))], [2, 160.0, 175.0, 1]);
$check('nom écrit sans répéter « Forfait »', [$F::label('Maintenance'), $F::label('Forfait Easy Print')], ['Forfait Maintenance', 'Forfait Easy Print']);

$kept = static fn(array $excluded): array => array_map(static fn(array $r): string => $r['printer_name'] . ($r['fee_name'] ?? ''), $F::withoutPrinters($rows, $excluded));
$check('envoi programmé, à l\'enregistrement : seul, rien à dire ; deux envois et une imprimante décochée, prévenu ; contrat facturé ailleurs, prévenu ; aucune de ses imprimantes, rien', array_map('count', [
    $F::scheduleNotes([11, 12], [14], [1, 11, 12], false), $F::scheduleNotes([11, 12], [14], [1, 11, 12], true), $F::scheduleNotes([11, 12, 14], [], [1, 11, 12], true), $F::scheduleNotes([11], [], [2], false), $F::scheduleNotes([99], [], [2], true),
]), [0, 1, 0, 1, 0]);
$c9 = $contract(9, 'C9', 1, '2026-01-01', 24, []);
$F::addFee($c9, 'Location', '300', '2026-01-01', '');
$check('forfait d\'un contrat sans imprimante : dit seulement avec deux envois pour ce client', array_map('count', [$F::scheduleNotes([11, 12, 14], [], [1, 11, 12], false), $F::scheduleNotes([11, 12, 14], [], [1, 11, 12], true), $F::scheduleNotes([99], [], [2], true)]), [0, 1, 0]);
$F::deleteFee($c9, max($ids()));
$check('le client nommé dans l\'avertissement', str_contains($F::scheduleNotes([11], [], [2], false)[0], 'est facturé à « MAIRIE »'), true);
$check('envoi programmé : une imprimante décochée, les forfaits restent ; toutes décochées, ils partent avec elles', [$kept([]), $kept([11]), $kept([11, 12, 14])],
    [['IMP11', 'IMP12', 'Maintenance', 'Forfait Easy Print'], ['IMP12', 'Maintenance', 'Forfait Easy Print'], []]);
$DB->tables['glpi_printers'][0]['is_deleted'] = 1;
$check('la seule cochée jetée avant l\'envoi : ses pages et les forfaits restent', $kept([12, 14]), ['IMP11', 'Maintenance', 'Forfait Easy Print']);
$DB->tables['glpi_printers'][0]['is_deleted'] = 0;

// ── Jamais sur le contrat et sur l'imprimante ──────────────────────────────────
$printer         = new Printer();
$printer->fields = ['id' => 11, 'entities_id' => 1];
$check('forfait refusé sur l\'imprimante : le contrat en a un', count(PluginPrintgestionPrinterrate::saveFor($printer, null, null, '15', '2026-05-01')), 1);
$check('retirer celui de l\'imprimante reste permis', PluginPrintgestionPrinterrate::saveFor($printer, null, null, '', '2026-05-01'), []);
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => '2026-01-01']];
PluginPrintgestionPrinterrate::resetCache();
$rows = $bill('2026-05-01', '2026-05-31');
$check('les deux en base quand même (imprimante liée après coup) : celui de l\'imprimante pas compté, et signalé', [$rows[0]['contract_price_total'], $rows[0]['total_cost'], $rows[0]['flags_codes'], $rows[0]['to_check'], array_sum(array_column($rows, 'total_cost'))], [0.0, 10.0, 'price_ignored', true, 175.0]);
$check('forfait refusé sur le contrat : une imprimante a le sien', $F::addFee($c, 'Autre', '10', '2026-05-01', ''), ['Rien enregistré : un forfait est déjà saisi sur « IMP11 », il serait compté deux fois. Retirez-le d\'abord dans l\'onglet « Coût à la page » de l\'imprimante.']);
$reset();
$c = $contract(5, 'C5', 1, '2026-01-01', 24, [11 => 1, 13 => 1]);
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => '2026-05-16']];
$check('forfait du contrat arrêté la veille de celui de l\'imprimante : accepté, chacun ses jours', [$F::addFee($c, 'Maintenance', '100', '2026-05-01', '2026-05-15'),
    array_sum(array_column($bill('2026-05-01', '2026-05-31', null, ['activity' => false, 'counter' => false]), 'total_cost'))], [[], round(100 * round(15 / 31, 4), 2) + round(15 * round(16 / 31, 4), 2)]);
$check('le prolonger ensuite : refusé', count($F::endFee($c, $ids()[0], '')), 1);
$DB->tables[$RATES]                                                = [];
$DB->tables[PluginPrintgestionPrinterrate::HISTORY_TABLE] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => '2026-01-01', 'date_end' => '2026-06-14']];
PluginPrintgestionPrinterrate::resetCache();
$check('forfait de l\'imprimante déjà arrêté : le refus dit à partir de quand', $F::addFee($c, 'Autre', '10', '2026-06-01', ''),
    ['Rien enregistré : un forfait était saisi sur « IMP11 » jusqu\'au 14/06/2026, il serait compté deux fois. Faites commencer celui du contrat le 15/06/2026.']);
$check('à cette date : accepté ; l\'avancer avant : refusé', [$F::addFee($c, 'Autre', '10', '2026-06-15', ''), count($F::changeFee($c, max($ids()), 'Autre', '10', '2026-06-10'))], [[], 1]);
$DB->tables[PluginPrintgestionPrinterrate::HISTORY_TABLE] = [];
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => '2026-05-16']];
$DB->tables[$RATES][] = ['id' => 2, 'printers_id' => 13, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '9.00', 'date_start' => '2026-01-01'];
PluginPrintgestionPrinterrate::resetCache();
$check('imprimante que l\'utilisateur ne voit pas : comptée, jamais nommée', str_contains($F::addFee($c, 'Location', '10', '2026-06-01', '')[0], '« IMP11 » et 1 autre imprimante'), true);
$c6 = $contract(6, 'C6', 1, '2020-01-01', 12, []);
$DB->tables['glpi_contracts_items'][] = ['items_id' => 11, 'itemtype' => 'Printer'] + $c6->fields;
$DB->tables[$T] = [['id' => 900, 'contracts_id' => 6, 'version_of' => 0, 'name' => 'Vieux', 'amount' => '10', 'date_start' => '2020-01-01', 'date_end' => null]];
$check('forfait d\'un vieux contrat terminé : ne bloque pas l\'imprimante', PluginPrintgestionPrinterrate::saveFor($printer, null, null, '20', '2026-06-01'), []);


// Les jours où le contrat a un forfait, celui de l'imprimante ne vaut pas : il s'arrête la veille, et reprend après une fin prévue.
$P      = 'PluginPrintgestionPrinterrate';
$start  = static function (int $id, array $spans) use ($reset, $contract, $F, $P): Contract {
    $reset();
    $c = $contract($id, 'C' . $id, 1, '2026-01-01', 24, [11 => 1]);
    foreach ($spans as $i => [$from, $to]) { $F::addFee($c, 'Forfait ' . $i, '100', $from, $to); }
    $P::resetCache();
    return $c;
};
$own    = static fn(): array => array_map(static fn(array $v): array => [$v['price'], $v['from'], $v['to']], $P::getOverrideVersions(11));
$save   = static function (string $price, string $from) use ($P, $printer, $B): array { $u = $pause = null; $e = $P::saveFor($printer, null, null, $price, $from, $u, $pause); $B::setSettings([]); return [$e === [] ? ($u ? 'inchangé' : 'enregistré') : $e[0], $pause === null ? null : [$pause['from'], $pause['to']]]; };
$month  = static fn(array $months): array => array_map(static fn(string $m): float => (float) array_sum(array_column($bill($m . '-01', date('Y-m-t', strtotime($m . '-01')), null, ['activity' => false, 'counter' => false]), 'total_cost')), $months);
$start(5, [['2026-07-01', '']]);
$check('forfait de l\'imprimante avant celui du contrat : accepté, le contrat prend le relais', [$save('15', '2026-05-01'), $own(), $month(['2026-04', '2026-05', '2026-06', '2026-07'])], [['enregistré', ['2026-07-01', null]], [[15.0, '2026-05-01', '2026-06-30']], [0.0, 15.0, 15.0, 100.0]]);
$check('le même encore : inchangé', $save('15', '2026-05-01'), ['inchangé', null]);
$start(5, [['2026-03-01', '2026-06-30']]);
$check('forfait du contrat déjà terminé : celui de l\'imprimante reprend après, aucun mois perdu', [$save('15', '2026-01-01'), $own(), $month(['2026-02', '2026-03', '2026-06', '2026-07', '2026-12'])],
    [['enregistré', ['2026-03-01', '2026-06-30']], [[15.0, '2026-01-01', '2026-02-28'], [15.0, '2026-07-01', null]], [15.0, 100.0, 100.0, 15.0, 15.0]]);
$check('demandé pendant celui du contrat : le refus dit à partir de quand', [$save('20', '2026-04-01')[0], $save('20', '2026-07-01')[0]],
    ['Forfait non enregistré : le contrat « C5 » en a un jusqu\'au 30/06/2026, il serait compté deux fois. Faites commencer celui de l\'imprimante le 01/07/2026.', 'enregistré']);
$day = static fn(string $step): string => date('Y-m-d', strtotime(date('Y-m-01') . ' ' . $step));
$eve = static fn(string $d): string => date('Y-m-d', strtotime($d . ' -1 day'));
$c   = $start(5, [[$day('+4 months'), '']]);
$save('15', $day('+1 month'));
$check('forfait prévu, avec un relais déjà enregistré : la date seule le repousse', [$save('15', $day('+2 months')), $own()], [['enregistré', [$day('+4 months'), null]], [[15.0, $day('+2 months'), $eve($day('+4 months'))]]]);
$note = null;
$check('forfait du contrat repoussé : l\'écran dit que celui de l\'imprimante reste arrêté', [$F::changeFee($c, $ids()[0], 'Forfait 0', '100', $day('+6 months'), $unchanged, $note), $note],
    [[], 'Le forfait saisi sur « IMP11 » reste arrêté au ' . Html::convDate($eve($day('+4 months'))) . ' : à reprendre sur l\'imprimante si besoin.']);
$check('l\'avancer ensuite sur ces jours libres : rien à dire', [$F::changeFee($c, $ids()[0], 'Forfait 0', '100', $day('+4 months'), $unchanged, $note), $note], [[], '']);
$check('forfait du contrat supprimé : pareil', [$F::deleteFee($c, $ids()[0], $note), str_contains($note, '« IMP11 »')], [[], true]);
$start(5, [[$day('+1 month'), $eve($day('+4 months'))]]);
$DB->tables[$RATES] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => $day('+4 months')]];
$P::resetCache();
$check('forfait prévu après celui du contrat : un nouveau montant avant et après, rien d\'effacé', [$save('18', $day('')), $own()], [['enregistré', [$day('+1 month'), $eve($day('+4 months'))]], [[18.0, $day(''), $eve($day('+1 month'))], [18.0, $day('+4 months'), null]]]);
$check('date proposée : le 1er du mois ; le lendemain d\'un forfait du contrat qui s\'arrête ; aucune s\'il est sans fin', [
    [$start(5, []), $F::freeDay(11, 1)][1], [$start(5, [['2026-03-01', date('Y-m-t')]]), $F::freeDay(11, 1)][1], [$start(5, [['2026-03-01', '']]), $F::freeDay(11, 1)][1], [$start(5, [[$day('+1 month'), '']]), $F::freeDay(11, 1)][1],
], [date('Y-m-01'), $day('+1 month'), null, date('Y-m-01')]);
$start(5, [['2026-03-01', date('Y-m-t')]]);
$check('onglet de l\'imprimante : jusqu\'à quand le contrat a un forfait', array_map(static fn(array $f): array => [$f['from'], $f['to']], array_values($F::summaryFor(11, 1))), [[null, date('Y-m-t')]]);

// Jours libérés sur le contrat : l'écran dit lesquels ne sont plus comptés, et la marche à suivre les remplit.
$c = $start(5, [[$day('+1 month'), '']]);
$save('15', $day(''));
$DB->tables['glpi_contracts'][0]['begin_date'] = $c->fields['begin_date'] = $day('+1 month');
$check('contrat qui commence avec son forfait : supprimé, l\'écran le dit aussi', [$F::deleteFee($c, $ids()[0], $note), $note], [[], 'Le forfait saisi sur « IMP11 » reste arrêté au ' . Html::convDate($eve($day('+1 month'))) . ' : à reprendre sur l\'imprimante si besoin.']);
$c = $start(5, [[$day('+1 month'), $eve($day('+4 months'))]]);
$save('15', $day(''));
$check('forfait prévu arrêté plus tôt : les jours perdus sont dits', [$F::endFee($c, $ids()[0], $eve($day('+2 months')), $note), $note], [[], 'Le forfait saisi sur « IMP11 » n\'est pas compté du ' . Html::convDate($day('+2 months')) . ' au ' . Html::convDate($eve($day('+4 months')))
    . ' : pour le compter, enregistrez-le sur l\'imprimante à partir du ' . Html::convDate($day('+2 months')) . '.']);
$check('… et le geste indiqué les remplit', [$save('15', $day('+2 months'))[0], $own()], ['enregistré', [[15.0, $day(''), $eve($day('+1 month'))], [15.0, $day('+2 months'), null]]]);
$check('arrêté encore plus tôt, ou prolongé : rien à dire quand rien n\'est perdu', [$F::endFee($c, $ids()[0], $eve($day('+2 months')), $note), $note], [[], '']);
$c = $start(5, [['2026-03-01', '2026-06-30']]);
$save('15', '2026-01-01');
$check('forfait du contrat terminé, supprimé après coup : pareil, avec les deux gestes', [$F::deleteFee($c, $ids()[0], $note), $note],
    [[], 'Le forfait saisi sur « IMP11 » n\'est pas compté du 01/03/2026 au 30/06/2026 : pour le compter, videz-le sur l\'imprimante à partir du 01/03/2026, puis remettez-le à la même date.']);
$check('… et ils les remplissent', [$save('', '2026-03-01')[0], $save('15', '2026-03-01')[0], $own()], ['enregistré', 'enregistré', [[15.0, '2026-01-01', null]]]);

// Son montant a changé, il ne s'est pas arrêté : le refus sur le contrat ne propose pas une fausse date.
$c = $start(5, []);
$DB->tables[$RATES]            = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '20.00', 'date_start' => '2026-09-01']];
$DB->tables[$P::HISTORY_TABLE] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => '2026-01-01', 'date_end' => '2026-08-31']];
$P::resetCache();
$check('forfait de l\'imprimante au montant changé : « à retirer d\'abord »', str_contains($F::addFee($c, 'Autre', '10', '2026-06-01', '2026-08-31')[0], 'Retirez-le d\'abord'), true);

// Imprimante passée d'un client à l'autre : son ancien forfait reste dû par l'ancien, le contrat du nouveau n'y change rien.
$start(5, [['2026-01-01', '']]);
$DB->tables[$P::HISTORY_TABLE] = [['id' => 1, 'printers_id' => 11, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => '2026-01-01', 'date_end' => '2026-12-09']];
$DB->tables['glpi_logs']       = [$moved('Printer', 11, '2026-12-10', 2, 1), $link(5, 11, '2026-12-10')];
$P::resetCache();
$who   = static fn(int $client): array => array_column($bill('2026-11-01', '2026-11-30', $client, ['activity' => false, 'counter' => false]), 'total_cost');
$check('novembre, avant le transfert : 15 € à l\'ancien client, le forfait du contrat au nouveau', [$who(2), $who(1)], [[15.0], [100.0]]);
$place = static function (int $entity, int $recursive) use ($DB, $P): void {
    foreach (['glpi_contracts', 'glpi_contracts_items'] as $table) { $DB->tables[$table][0] = ['entities_id' => $entity, 'is_recursive' => $recursive] + $DB->tables[$table][0]; }
    $P::resetCache();
};
$place(0, 1);
$check('pareil quand le contrat du nouveau client est rangé à la racine', [$who(2), $who(1)], [[15.0], [100.0]]);
$place(1, 0);
$DB->tables['glpi_logs'][] = $moved('Contract', 5, '2026-12-10', 2, 1);
$check('le contrat transféré avec elle : un seul des deux, à l\'ancien client', array_sum($who(2)), 100.0);

// Nom corrigé : les changements déjà prévus le prennent aussi.
$c = $start(5, []);
$F::addFee($c, 'Maintenence', '110', '2026-06-01', '');
$F::changeFee($c, $ids()[0], 'Maintenence', '120', $day('+2 months'));
$F::changeFee($c, $ids()[0], 'Maintenance', '110', $day(''));
$check('nom corrigé : la hausse prévue le prend aussi, son montant reste', array_map(static fn(array $v): array => [$v['name'], $v['amount']], array_values($F::of([5])[5])[0]), [['Maintenence', 110.0], ['Maintenance', 110.0], ['Maintenance', 120.0]]);

// ── Ce que chacun voit, modèles ────────────────────────────────────────────────
Session::$hidden = [0];
$reset();
$c = $contract(7, 'C7', 0, '2026-01-01', 240, [11 => 1]);
$F::addFee($c, 'Maintenance', '100', '2026-01-01', '');
$P::resetCache();
$check('contrat d\'une entité que l\'utilisateur ne voit pas : montant jamais donné', array_column($F::summaryFor(11, 1), 'amount'), [null]);
Session::$hidden = [];
$check('le même, visible : 100 €', array_column($F::summaryFor(11, 1), 'amount'), [100.0]);
$check('modèle de contrat : rien à saisir', [PluginPrintgestionContractrate::canEditRates($c), PluginPrintgestionContractrate::canEditRates((static function () use ($c): Contract { $t = clone $c; $t->fields['is_template'] = 1; return $t; })())], [true, false]);
$check('aucun montant dans l\'historique des contrats', array_values(array_filter(Log::$lines, static fn(string $l): bool => str_contains($l, '€'))), []);

echo $failures === 0 ? "\nForfaits des contrats : tout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
