<?php
/**
 * Tarif d'une imprimante : celui de son contrat d'office, le sien seulement sur demande. Sans GLPI, sur une base en
 * mémoire :
 *   - tarif propre et prix du contrat s'enregistrent chacun de leur côté : changer l'un ne touche ni les montants ni les
 *     dates de l'autre, jour par jour (suites de changements tirées au hasard, comparées à un modèle au jour près) ;
 *   - jamais deux versions pour un même jour, une seule en vigueur, un jour d'avant la date ne change jamais ;
 *   - 0 € est un tarif, pas un champ vide ; mêmes montants : rien d'écrit ; saisie annulée : la version d'avant continue ;
 *     écriture coupée : rien n'a changé ; un changement prévu s'avance ou se repousse, un tarif déjà retiré garde ses
 *     derniers jours ;
 *   - ce que chaque fenêtre propose : jamais un montant avec la date de son retrait, et ce qui sera remplacé est dit ;
 *   - dates d'un montant (stretch) : celles de son propre changement, jamais celles de l'autre ;
 *   - fiche du contrat : chaque imprimante à tarif propre, au montant d'aujourd'hui, avec ses dates ;
 *   - tarif du contrat d'une imprimante et, sinon, la raison : terminé (dernier jour couvert, comme GLPI), pas commencé,
 *     sans tarif, aucun contrat ; même choix de contrat que la Facturation ;
 *   - phrase de l'onglet « Coût à la page » dans chaque cas ;
 *   - plusieurs contrats en cours (1.0.8) : lesquels se choisissent, le contrat choisi daté comme le reste, et le choix
 *     automatique dès qu'il n'est plus en cours, n'a plus de tarif ou n'est plus lié.
 *
 * Usage : php test_tarifs.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('READ', 1);
define('UPDATE', 2);
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
function getAncestorsOf($table, $id) { return ['11' => [0, 1], '0' => []][(string) $id] ?? [0]; }

class CommonGLPI {}
class CommonDBTM extends CommonGLPI {
    public $fields = [];
    public function getID() { return (int) ($this->fields['id'] ?? 0); }
}
class Printer extends CommonDBTM {}
class Contract extends CommonDBTM { const RENEWAL_TACIT = 1; }
class Html {
    static function convDate($d) { return implode('/', array_reverse(explode('-', (string) $d))); }
    static function hidden($name, $options = []) { return ''; }
    static function closeForm($display = true) { return '</form>'; }
}
class Session { static function getLoginUserID() { return 7; } static function haveRight($r, $l) { return true; } static function haveAccessToEntity($id, $recursive = false) { return $id !== 2; } }
class PluginPrintgestionSecurity { static function getPrinterCriteria() { return []; } }
class PluginPrintgestionLogger { public static array $errors = []; static function error($c, $m, $e = null) { self::$errors[] = $m; } }

/** Base en mémoire : égalités, listes, tri ; coupure à la n-ième écriture ; transaction = retour à l'état du début. */
class RatesDB {
    public array $tables = [];
    public int $cut      = 0;
    public int $writes   = 0;
    private array $snapshot = [];
    private int $next    = 1000;
    private function match(array $row, array $where): bool {
        foreach ($where as $key => $value) {
            $key = preg_replace('/^\w+\./', '', $key);
            if (is_array($value) ? !in_array($row[$key] ?? null, $value) : ($row[$key] ?? null) != $value) {
                return false;
            }
        }
        return true;
    }
    public function request(array $criteria): ArrayIterator {
        $table = preg_replace('/\s+AS\s+\w+$/i', '', $criteria['FROM']);
        $rows  = array_values(array_filter($this->tables[$table] ?? [], fn(array $r): bool => $this->match($r, $criteria['WHERE'] ?? [])));
        $order = (array) ($criteria['ORDER'] ?? []);
        if ($order !== [] && !str_contains((string) $order[0], 'DESC')) {
            usort($rows, static fn(array $a, array $b): int => array_map(static fn($f) => $a[$f] ?? '', $order) <=> array_map(static fn($f) => $b[$f] ?? '', $order));
        }
        return new class ($rows) extends ArrayIterator { public function current(): mixed { return $this->valid() ? parent::current() : null; } };
    }
    private function write(): void {
        if (++$this->writes === $this->cut) {
            throw new RuntimeException('coupure simulée');
        }
    }
    public function insert(string $table, array $row): void {
        $this->write();
        if ($table === 'glpi_plugin_printgestion_printerrates' && $this->request(['FROM' => $table, 'WHERE' => ['printers_id' => $row['printers_id']]])->count() > 0) {
            throw new RuntimeException('clé unique printers_id');
        }
        $this->tables[$table][] = ['id' => $this->next++] + $row;
    }
    public function update(string $table, array $values, array $where): void {
        $this->write();
        foreach ($this->tables[$table] ?? [] as $i => $row) {
            if ($this->match($row, $where)) {
                $this->tables[$table][$i] = array_merge($row, $values);
            }
        }
    }
    public function delete(string $table, array $where): void {
        $this->write();
        $this->tables[$table] = array_values(array_filter($this->tables[$table] ?? [], fn(array $r): bool => !$this->match($r, $where)));
    }
    public function beginTransaction(): void { $this->snapshot = $this->tables; }
    public function commit(): void {}
    public function rollBack(): void { $this->tables = $this->snapshot; }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['period', 'printerrate', 'contractrate', 'contractfee', 'billingcounters', 'billing', 'printercoststab'] as $file) {
    require $inc . '/' . $file . '.class.php';
}
PluginPrintgestionBilling::setSettings([]);

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$R       = 'PluginPrintgestionPrinterrate';
$C       = 'PluginPrintgestionContractrate';
$T       = 'PluginPrintgestionPrinterCostsTab';
$NOW     = 'glpi_plugin_printgestion_printerrates';
$OLD     = 'glpi_plugin_printgestion_printerratehistories';
$printer = new Printer();
$printer->fields = ['id' => 5, 'entities_id' => 1, 'is_recursive' => 0];
$reset   = static function () use ($R): void { $GLOBALS['DB'] = new RatesDB(); $R::resetCache(); };
$at      = static function (string $day) use ($R): array { $v = $R::overrideAt(5, $day); return [$v['nb'], $v['color'], $v['price']]; };
$list    = static fn(): array => array_map(static fn(array $v): array => [$v['nb'], $v['color'], $v['price'], $v['from'], $v['to']], $R::getOverrideVersions(5));

// ── Le tarif et le prix du contrat, chacun de leur côté ────────────────────────
$reset();
$check('forfait seul : enregistré, tarifs du contrat gardés', [$R::saveFor($printer, null, null, '15', '2026-06-01'), $at('2026-06-01')], [[], [null, null, 15.0]]);
$check('tarif N&B seul : le forfait ne bouge pas, ses jours d\'avant non plus', [$R::saveFor($printer, '0,01', '', null, '2026-09-01'), $at('2026-08-31'), $at('2026-09-01')], [[], [null, null, 15.0], [0.01, null, 15.0]]);
$check('tarif antidaté avant le forfait : le forfait commence toujours en juin', [$R::saveFor($printer, '0,02', '0,2', null, '2026-05-01'), $at('2026-04-30'), $at('2026-05-31'), $at('2026-06-01'), $at('2027-01-01')],
    [[], [null, null, null], [0.02, 0.2, null], [0.02, 0.2, 15.0], [0.02, 0.2, 15.0]]);
$check('historique : deux versions, aucune en double', $list(), [[0.02, 0.2, null, '2026-05-01', '2026-05-31'], [0.02, 0.2, 15.0, '2026-06-01', null]]);
$check('retour au tarif du contrat : le forfait reste', [$R::saveFor($printer, '', '', null, '2026-12-01'), $at('2026-11-30'), $at('2026-12-01')], [[], [0.02, 0.2, 15.0], [null, null, 15.0]]);
$check('forfait retiré : plus rien de propre, l\'historique garde les jours d\'avant', [$R::saveFor($printer, null, null, '', '2026-12-10'), $at('2026-12-09'), $at('2026-12-10'), count($GLOBALS['DB']->tables[$NOW])], [[], [null, null, 15.0], [null, null, null], 0]);

$reset();
$R::saveFor($printer, null, null, '15', '2026-06-01');
$before = $list();
$R::saveFor($printer, '0,05', '', null, '2026-12-01');
$R::saveFor($printer, '', '', null, '2026-12-01');
$check('tarif saisi par erreur puis retiré : la version d\'avant continue, sans coupure', $list(), $before);

$reset();
$R::saveFor($printer, null, null, '15', '2026-06-01');
$check('0 € est un tarif, pas un champ vide', [$R::saveFor($printer, '0', '', null, '2026-07-01'), $at('2026-07-01')], [[], [0.0, null, 15.0]]);
$saved = $GLOBALS['DB']->tables;
$check('mêmes montants : rien d\'écrit, même à une autre date', [$R::saveFor($printer, '0,00', '', null, '2026-03-01', $same), $same, $GLOBALS['DB']->tables === $saved], [[], true, true]);
$check('mêmes montants, forfait : pareil', [$R::saveFor($printer, null, null, '15,00', '2026-03-01', $same), $same, $GLOBALS['DB']->tables === $saved], [[], true, true]);
$check('saisie refusée : rien d\'écrit', [count($R::saveFor($printer, '-1', 'x', null, '2026-12-01')), count($R::saveFor($printer, null, null, '1,234', '2026-02-30')), $GLOBALS['DB']->tables === $saved], [2, 2, true]);
$reset();
$check('retour au contrat sans tarif propre : rien à faire', [$R::saveFor($printer, '', '', null, '2026-12-01', $same), $same, $GLOBALS['DB']->tables], [[], true, []]);
$check('trois champs d\'un coup (page ouverte avant la mise à jour)', [$R::saveFor($printer, '0,01', '0,1', '20', '2026-12-01'), $at('2026-12-01')], [[], [0.01, 0.1, 20.0]]);

// ── Un changement prévu : l'avancer, le corriger, l'annuler ────────────────────
$today = date('Y-m-d');
$soon  = date('Y-m-d', strtotime('+40 days'));
$later = date('Y-m-d', strtotime('+80 days'));
$eve   = static fn(string $day): string => date('Y-m-d', strtotime($day . ' -1 day'));
$dates = static fn(array $keys, string $day = '9999-12-31'): array => array_values($R::stretch($R::getOverrideVersions(5), $keys, $day));
$reset();
$R::saveFor($printer, '0,01', '', null, '2026-01-01');
$R::saveFor($printer, null, null, '20', $soon);
$check('tarif depuis janvier, forfait prévu : chacun ses dates', [$dates(['nb', 'color']), $dates(['price']), $dates(['nb', 'color'], $today)], [['2026-01-01', null], [$soon, null], ['2026-01-01', null]]);
$R::saveFor($printer, '0,03', '', null, $later);
$check('puis un tarif prévu encore après : la date du forfait reste la sienne', [$dates(['price']), $dates(['nb', 'color']), $dates(['nb', 'color'], $today)], [[$soon, null], [$later, null], ['2026-01-01', $eve($later)]]);
$check('forfait renvoyé tel quel à sa date : inchangé', [$R::saveFor($printer, null, null, '20', $soon, $same), $same], [[], true]);
$check('forfait prévu avancé à aujourd\'hui : enregistré, le tarif prévu ne bouge pas', [$R::saveFor($printer, null, null, '20', $today, $same), $same, $at($eve($today)), $at($today), $at($later)], [[], false, [0.01, null, null], [0.01, null, 20.0], [0.03, null, 20.0]]);
$reset();
$R::saveFor($printer, '0,005', '0,04', null, '2026-01-01');
$R::saveFor($printer, '', '', null, $soon);
$check('retour au contrat prévu : tarif propre jusqu\'à la veille', [$at($today), $at($soon), $dates(['nb', 'color'], $today), $dates(['nb', 'color'])], [[0.005, 0.04, null], [null, null, null], ['2026-01-01', $eve($soon)], [$soon, null]]);
$check('retour au contrat avancé à aujourd\'hui', [$R::saveFor($printer, '', '', null, $today, $same), $same, $at($eve($today)), $at($today)], [[], false, [0.005, 0.04, null], [null, null, null]]);
$check('retour déjà passé, redemandé plus tôt : rien à faire, ses derniers jours gardés', [$R::saveFor($printer, '', '', null, '2026-02-01', $same), $same, $at($eve($today))], [[], true, [0.005, 0.04, null]]);
$reset();
$check('sans aucune version : pas de dates', $dates(['nb']), [null, null]);

// Repousser : la date reculée d'un changement encore à venir, mêmes montants.
$middle = date('Y-m-d', strtotime('+60 days'));
$reset();
$R::saveFor($printer, '0,005', '', null, '2026-01-01');
$R::saveFor($printer, '0,006', '', null, $soon);
$check('hausse prévue repoussée : l\'ancien tarif jusqu\'à la veille', [$R::saveFor($printer, '0,006', '', null, $later, $same), $same, $list()],
    [[], false, [[0.005, null, null, '2026-01-01', $eve($later)], [0.006, null, null, $later, null]]]);
$R::saveFor($printer, null, null, '15', $middle);
$check('forfait prévu entre-temps, hausse repoussée encore : le forfait garde sa date', [$R::saveFor($printer, '0,006', '', null, date('Y-m-d', strtotime($later . ' +5 days')), $same), $same, $at($eve($middle)), $at($middle), $at($later)],
    [[], false, [0.005, null, null], [0.005, null, 15.0], [0.005, null, 15.0]]);
$check('forfait prévu repoussé : le tarif ne bouge pas', [$R::saveFor($printer, null, null, '15', $later, $same), $same, $at($middle), $at($later)], [[], false, [0.005, null, null], [0.005, null, 15.0]]);
$reset();
$R::saveFor($printer, '0,005', '', null, '2026-01-01');
$R::saveFor($printer, '', '', null, $soon);
$check('retour au contrat repoussé', [$R::saveFor($printer, '', '', null, $later, $same), $same, $list()], [[], false, [[0.005, null, null, '2026-01-01', $eve($later)]]]);
$reset();
$R::saveFor($printer, '0,005', '', null, '2026-01-01');
$check('tarif en cours, redonné à une date à venir : inchangé, rien à repousser', [$R::saveFor($printer, '0,005', '', null, $later, $same), $same, $list()], [[], true, [[0.005, null, null, '2026-01-01', null]]]);

// Ce que la fenêtre propose.
$propose = static function (array $saves, array $keys) use ($reset, $R, $printer, $today): ?array {
    $reset();
    foreach ($saves as $save) { $R::saveFor($printer, ...$save); }
    return $R::proposal($R::getOverrideVersions(5), $keys, $today);
};
$rates = ['nb', 'color'];
$check('fenêtre, aucun tarif propre', $propose([[null, null, '15', '2026-01-01']], $rates), null);
$check('fenêtre, tarif en cours', $propose([['0,005', '', null, '2026-01-01'], [null, null, '15', $soon]], $rates), ['nb' => 0.005, 'color' => null, 'from' => '2026-01-01', 'next' => null]);
$check('fenêtre, hausse prévue : ses montants, sa date', $propose([['0,005', '', null, '2026-01-01'], ['0,006', '', null, $soon]], $rates), ['nb' => 0.006, 'color' => null, 'from' => $soon, 'next' => null]);
$check('fenêtre, retour prévu : le montant d\'aujourd\'hui à sa date, et le jour du retour', $propose([['0,005', '', null, '2026-01-01'], ['', '', null, $soon]], $rates), ['nb' => 0.005, 'color' => null, 'from' => '2026-01-01', 'next' => $soon]);
$check('fenêtre, tarif temporaire à venir : sa date, et celle de sa fin', $propose([['0,005', '', null, $soon], ['', '', null, $later]], $rates), ['nb' => 0.005, 'color' => null, 'from' => $soon, 'next' => $later]);
$check('fenêtre, forfait arrêté plus tard', $propose([['0,005', '', null, '2026-01-01'], [null, null, '15', '2026-02-01'], [null, null, '', $soon]], ['price']), ['price' => 15.0, 'from' => '2026-02-01', 'next' => $soon]);

// La fenêtre elle-même : montant, date proposée, phrase qui prévient.
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
class PluginPrintgestionUi {
    static function hint($text) { return ''; }
    static function modalButton($label, $title, $body, $options = []) { return "[$label] $body"; }
}
$window = static function (string $method, array $args) use ($T): array {
    $html = (new ReflectionMethod($T, $method))->invoke(null, ...$args);
    preg_match('/^ ?\[(.*?)\]/', $html, $label);
    preg_match("/name='date_start' value='([^']*)'/", $html, $date);
    preg_match('/prévu le ([\d\/]+)/u', $html, $next);
    preg_match_all("/name='(?:rate_nb|rate_color|contract_price)' value='([^']*)'/", $html, $values);
    return [$label[1] ?? '', $values[1], $date[1] ?? '', $next[1] ?? ''];
};
$month = date('Y-m-01');
$none  = ['state' => 'none', 'contracts' => [], 'nb' => 0.0, 'color' => 0.0];
$check('« Définir un tarif pour cette imprimante » : champs vides, 1er du mois', $window('rateButton', [5, null, $none]), ['Définir un tarif pour cette imprimante', ['', ''], $month, '']);
$check('« Modifier », retour prévu : le montant du jour au 1er du mois, le retour annoncé', $window('rateButton', [5, $propose([['0,005', '', null, '2026-01-01'], ['', '', null, $soon]], $rates), $none]), ['Modifier', ['0,005', ''], $month, Html::convDate($soon)]);
$check('« Revenir au tarif du contrat », retour déjà prévu : annoncé', $window('resetButton', [5, $none, $soon]), ['Revenir au tarif du contrat', [], $month, Html::convDate($soon)]);
$check('« Modifier » un tarif temporaire à venir : à sa date', $window('rateButton', [5, $propose([['0,005', '', null, $soon], ['', '', null, $later]], $rates), $none]), ['Modifier', ['0,005', ''], $soon, Html::convDate($later)]);
$check('forfait : « Ajouter », puis « Modifier » avec son arrêt annoncé', [$window('priceButton', [5, null]), $window('priceButton', [5, $propose([[null, null, '15', '2026-02-01'], [null, null, '', $soon]], ['price'])])],
    [['Ajouter un forfait', [''], $month, ''], ['Modifier', ['15,00'], $month, Html::convDate($soon)]]);
$history = static fn(array $versions): string => strip_tags((new ReflectionMethod($T, 'renderVersions'))->invoke(null, $versions, null));
$always  = ['nb' => 0.01, 'color' => null, 'price' => null, 'from' => null, 'to' => null];
$check('historique : rien pour un tarif « toujours » en cours, affiché une fois retiré', [$history([]), $history([$always]), str_contains($history([['to' => '2026-11-30'] + $always]), 'Historique du tarif (1)')], ['', '', true]);

// ── Fiche du contrat : imprimantes qui ont leur propre tarif ───────────────────
$linked = static function () use ($C): array {
    $method = new ReflectionMethod($C, 'getLinkedPrinters');
    return array_map(static fn(array $p): ?array => $p['own'] === null ? null : array_values(array_intersect_key($p['own'], array_flip(['nb', 'color', 'from', 'to']))), $method->invoke(null, 1, true));
};
$setup  = static function (array $saves) use ($reset, $R, $printer): void {
    $reset();
    $GLOBALS['DB']->tables['glpi_contracts_items'] = [['itemtype' => 'Printer', 'contracts_id' => 1, 'id' => 5, 'name' => 'ACCUEIL', 'is_deleted' => 0, 'is_template' => 0]];
    foreach ($saves as $save) { $R::saveFor($printer, ...$save); }
};
$setup([['0,005', '', null, '2026-01-01'], [null, null, '15', $eve($today)]]);
$check('forfait ajouté ensuite : la date reste celle du tarif', $linked(), [5 => [0.005, null, '2026-01-01', null]]);
$setup([['0,005', '0,04', null, '2026-01-01'], ['', '', null, $soon]]);
$check('retour au contrat prévu : encore dans la liste, avec sa fin', $linked(), [5 => [0.005, 0.04, '2026-01-01', $eve($soon)]]);
$setup([['0,005', '', null, '2026-01-01'], ['0,006', '', null, $soon]]);
$check('hausse prévue : le montant d\'aujourd\'hui', $linked(), [5 => [0.005, null, '2026-01-01', $eve($soon)]]);
$setup([['0,006', '', null, $soon]]);
$check('tarif seulement prévu : dans la liste, à sa date', $linked(), [5 => [0.006, null, $soon, null]]);
$setup([[null, null, '15', '2026-01-01']]);
$check('forfait seul : pas un tarif propre', $linked(), []);

// ── Au hasard, contre un modèle au jour près ───────────────────────────────────
mt_srand(20261224);
// Deux mois autour d'aujourd'hui : des changements passés, et d'autres prévus.
$days   = array_map(static fn(int $i): string => date('Y-m-d', strtotime(($i - 30) . ' days')), range(0, 60));
$amount = static fn(array $list): ?float => $list[mt_rand(0, count($list) - 1)];
$raw    = static fn(?float $v): string => $v === null ? '' : rtrim(rtrim(number_format($v, 4, ',', ''), '0'), ',');
$at4    = static function (string $day) use ($R): array { $v = $R::overrideAt(5, $day); return [$v['nb'], $v['color'], $v['price'], $v['contract']]; };
$fields = ['tarif' => [0, 1], 'forfait' => [2], 'contrat' => [3]];
$signed = static fn(int $id): array => ['items_id' => 5, 'itemtype' => 'Printer', 'id' => $id, 'name' => 'C' . $id, 'contracttypes_id' => 0, 'begin_date' => '2020-01-0' . $id, 'duration' => 12, 'renewal' => 1, 'entities_id' => 1, 'is_recursive' => 0];
$wrong  = $overlap = $cuts = $kept = $saves = $misread = $delayed = $silent = 0;
for ($run = 0; $run < 300; $run++) {
    $reset();
    $GLOBALS['DB']->tables['glpi_contracts_items'] = [$signed(3), $signed(2), $signed(1)];
    $GLOBALS['DB']->tables['glpi_plugin_printgestion_contractrates'] = array_map(static fn(int $id): array => ['id' => $id, 'contracts_id' => $id, 'type_cout' => 'both', 'rate' => '0.0' . $id, 'actif' => 1], [1, 2, 3]);
    $model = array_fill_keys($days, [null, null, null, null]);
    // Une imprimante sur trois a déjà un tarif d'avant les dates (« toujours »).
    if ($run % 3 === 0) {
        $GLOBALS['DB']->tables[$NOW] = [['id' => 1, 'printers_id' => 5, 'rate_nb' => '0.010000', 'rate_color' => null, 'contract_price' => '15.00', 'date_start' => null]];
        $model = array_fill_keys($days, [0.01, null, 15.0, null]);
    }
    $latest = end($model);
    for ($op = 0; $op < 6; $op++) {
        $from  = $days[mt_rand(1, 58)];
        $what  = ['tarif', 'tarif', 'forfait', 'contrat'][mt_rand(0, 3)];
        $new   = $latest;
        if ($what === 'tarif') { [$new[0], $new[1]] = [$amount([null, 0.0, 0.01, 0.02]), $amount([null, 0.0, 0.1])]; }
        elseif ($what === 'forfait') { $new[2] = $amount([null, 0.0, 15.0, 20.0]); }
        else { $new[3] = [null, 1, 2, 3][mt_rand(0, 3)]; }
        // Les champs changés prennent la valeur d'un autre jour (ou la nouvelle), les autres gardent la leur.
        $mix   = static function (array $kept, array $taken) use ($fields, $what): array { foreach ($fields[$what] as $i) { $kept[$i] = $taken[$i]; } return $kept; };
        $state = $GLOBALS['DB']->tables;
        // Une fois sur cinq, la base coupe pendant l'enregistrement.
        $GLOBALS['DB']->writes = 0;
        $GLOBALS['DB']->cut    = mt_rand(0, 4) === 0 ? mt_rand(1, 3) : 0;
        $errors = match ($what) {
            'tarif'   => $R::saveFor($printer, $raw($new[0]), $raw($new[1]), null, $from, $same),
            'forfait' => $R::saveFor($printer, null, null, $raw($new[2]), $from, $same),
            'contrat' => $R::saveContractFor($printer, (int) $new[3], $from, $same),
        };
        $GLOBALS['DB']->cut = 0;
        if ($errors !== []) {
            $cuts++;
            $kept += $GLOBALS['DB']->tables === $state ? 1 : 0;
            $R::resetCache();
        } else {
            $next = $model;
            foreach ($days as $day) {
                if ($day >= $from) {
                    $next[$day] = $mix($model[$day], $new);
                }
            }
            // « Inchangé » : aucun jour ne change à partir d'aujourd'hui.
            $moved = array_filter($days, static fn(string $day): bool => $day >= $today && $next[$day] !== $model[$day]) !== [];
            if (!$moved && $from > $today) {
                // Sauf si ces montants étaient prévus entre-temps : repoussés, ceux d'avant valent jusqu'à la veille.
                $part  = static fn(array $v): array => array_intersect_key($v, array_flip($fields[$what]));
                $first = array_search($from, $days, true);
                while ($first > 0 && $part($model[$days[$first - 1]]) === $part($model[$from])) { $first--; }
                if ($first > 0 && $days[$first] > $today && $days[$first] < $from) {
                    $moved = true;
                    $delayed++;
                    $old   = $model[$days[$first - 1]];
                    $next  = $model;
                    for ($i = $first; $days[$i] < $from; $i++) {
                        $next[$days[$i]] = $mix($model[$days[$i]], $old);
                    }
                }
            }
            $misread += $same === !$moved ? 0 : 1;
            if (!$same) {
                $saves++;
                $model  = $next;
                $latest = $new;
            }
        }
        // Une fenêtre renvoyée telle quelle ne change rien, ou elle a prévenu.
        foreach ([['nb', 'color'], ['price'], ['contract']] as $keys) {
            $offer = $keys === ['contract'] ? $R::contractProposal($R::getOverrideVersions(5), $today) : $R::proposal($R::getOverrideVersions(5), $keys, $today);
            if ($offer !== null && ($offer['next'] ?? null) === null) {
                $before = $GLOBALS['DB']->tables;
                $date   = $offer['from'] !== null && $offer['from'] > $today ? $offer['from'] : date('Y-m-01');
                match ($keys[0]) {
                    'price'    => $R::saveFor($printer, null, null, $raw($offer['price']), $date, $same),
                    'contract' => $R::saveContractFor($printer, (int) $offer['contract'], $date, $same),
                    default    => $R::saveFor($printer, $raw($offer['nb']), $raw($offer['color']), null, $date, $same),
                };
                $silent += $same && $GLOBALS['DB']->tables === $before ? 0 : 1;
            }
        }
        foreach ($days as $day) {
            $wrong += $at4($day) === $model[$day] ? 0 : 1;
            $overlap += count(array_filter($R::getOverrideVersions(5), static fn(array $v): bool => ($v['from'] === null || $v['from'] <= $day) && ($v['to'] === null || $v['to'] >= $day))) > 1 ? 1 : 0;
        }
    }
}
$check('300 suites de changements : chaque jour au bon tarif, jamais couvert deux fois, « inchangé » à raison', [$wrong, $overlap, $misread], [0, 0, 0]);
$check('des changements prévus repoussés dans le lot ; fenêtre renvoyée telle quelle : rien ne change sans prévenir', [$delayed > 10, $silent], [true, 0]);
$check('écriture coupée : base comme avant, à chaque fois', [$cuts > 50, $kept === $cuts, $saves > 700], [true, true, true]);

// ── Le tarif du contrat, ou pourquoi il n'y en a pas ───────────────────────────
$contract = static fn(int $id, string $name, string $begin, int $duration, int $renewal = 0, int $entity = 1, int $recursive = 0): array
    => ['items_id' => 5, 'itemtype' => 'Printer', 'id' => $id, 'name' => $name, 'contracttypes_id' => 0, 'begin_date' => $begin, 'duration' => $duration, 'renewal' => $renewal, 'entities_id' => $entity, 'is_recursive' => $recursive, 'is_deleted' => 0, 'is_template' => 0];
$rate     = static fn(int $contracts_id, string $type, string $value, ?string $start = null): array => ['id' => $contracts_id * 10, 'contracts_id' => $contracts_id, 'type_cout' => $type, 'rate' => $value, 'actif' => 1, 'date_start' => $start, 'date_end' => null];
$explain  = static function (array $contracts, array $rates = [], int $entity = 1) use ($reset, $C): array {
    $reset();
    $GLOBALS['DB']->tables = ['glpi_contracts_items' => $contracts, 'glpi_plugin_printgestion_contractrates' => $rates];
    return $C::explainForPrinter(5, $entity, '2026-12-24');
};
$ended = $contract(1, 'MAINT', '2018-09-03', 60);
$e = $explain([$ended], [$rate(1, 'both', '0.01')]);
$check('contrat terminé, même avec un tarif : aucun tarif, dernier jour couvert comme dans GLPI', $e, ['state' => 'not_in_force', 'contracts' => [1 => ['name' => 'MAINT', 'reason' => 'terminé le 02/09/2023']], 'nb' => 0.0, 'color' => 0.0]);
$check('phrase : contrat terminé', $T::describeRate(['nb' => null, 'color' => null], $e), ['warning', 'Pages comptées à 0 € aujourd\'hui : aucun contrat en cours, « MAINT » (terminé le 02/09/2023)']);
$e = $explain([['renewal' => 1] + $ended], [$rate(1, 'nb', '0.008'), ['id' => 11] + $rate(1, 'color', '0.05')]);
$check('reconduction tacite : le tarif du contrat s\'applique', [$e['state'], $e['nb'], $e['color'], $e['contracts']], ['ok', 0.008, 0.05, [1 => ['name' => 'MAINT', 'reason' => '']]]);
$check('contrat sans tarif couleur : la phrase le dit, un « Les deux » suffit', [
    $T::describeRate(['nb' => null, 'color' => null], $explain([['renewal' => 1] + $ended], [$rate(1, 'nb', '0.008')])),
    $T::describeRate(['nb' => 0.005, 'color' => null], $explain([['renewal' => 1] + $ended], [$rate(1, 'nb', '0.008')])),
    $T::describeRate(['nb' => null, 'color' => 0.04], $explain([['renewal' => 1] + $ended], [$rate(1, 'nb', '0.008')])),
    isset($explain([['renewal' => 1] + $ended], [$rate(1, 'both', '0')])['missing']),
], [
    ['warning', 'Tarif du contrat « MAINT » : N&B 0,008 €/page, couleur 0 € (pas de tarif au contrat)'],
    ['warning', 'Tarif propre à l\'imprimante en N&B : 0,005 €/page ; couleur à 0 € : pas de tarif au contrat « MAINT »'],
    ['ok', 'Tarif propre à l\'imprimante en couleur : 0,04 €/page ; N&B, tarif du contrat « MAINT » : 0,008 €/page'],
    false,
]);
// La carte et la Facturation appliquent la même règle : mêmes montants, type par type.
$agree = true;
foreach ([[null, null], [0.005, null], [null, 0.04], [0.0, 0.0]] as [$nb, $color]) {
    $reset();
    if ($nb !== null || $color !== null) { $R::saveFor($printer, $raw($nb), $raw($color), null, '2026-01-01'); }
    $billed = $R::getRatesForPrinter(5, ['nb' => 0.008, 'color' => 0.05], '2026-12-24');
    $said   = $T::describeRate(['nb' => $nb, 'color' => $color], ['state' => 'ok', 'contracts' => [1 => ['name' => 'X', 'reason' => '']], 'nb' => 0.008, 'color' => 0.05])[1];
    $agree  = $agree && str_contains($said, PluginPrintgestionBilling::formatRate($billed['nb']) . '/page') && str_contains($said, PluginPrintgestionBilling::formatRate($billed['color']) . '/page');
}
$check('la phrase de la carte donne les montants facturés', $agree, true);
$check('phrases : tarif du contrat, un seul type propre, les deux', [
    $T::describeRate(['nb' => null, 'color' => null], $e),
    $T::describeRate(['nb' => 0.005, 'color' => null], $e),
    $T::describeRate(['nb' => null, 'color' => 0.0], $e),
    $T::describeRate(['nb' => 0.005, 'color' => 0.04], $e),
], [
    ['ok', 'Tarif du contrat « MAINT » : N&B 0,008 €/page, couleur 0,05 €/page'],
    ['ok', 'Tarif propre à l\'imprimante en N&B : 0,005 €/page ; couleur, tarif du contrat « MAINT » : 0,05 €/page'],
    ['ok', 'Tarif propre à l\'imprimante en couleur : 0,00 €/page ; N&B, tarif du contrat « MAINT » : 0,008 €/page'],
    ['ok', 'Tarif propre à l\'imprimante : N&B 0,005 €/page, couleur 0,04 €/page'],
]);
$e = $explain([$contract(2, 'NEUF', '2026-01-01', 36)], [$rate(2, 'both', '0.01', '2027-01-01')]);
$check('contrat en cours, tarif seulement l\'an prochain : sans tarif aujourd\'hui', [$e['state'], $T::describeRate(['nb' => null, 'color' => null], $e)], ['no_rate', ['warning', 'Pages comptées à 0 € aujourd\'hui : le contrat « NEUF » n\'a pas de tarif en vigueur']]);
$e = $explain([$contract(3, 'FUTUR', '2027-01-01', 12), $ended, $contract(4, '', '', 12), $contract(5, 'SANS FIN', '2020-01-01', 0)]);
$check('plusieurs contrats, aucun en cours : trois raisons, les autres comptées', $T::whyNoContractRate($e), 'aucun contrat en cours, « FUTUR » (commence le 01/01/2027), « MAINT » (terminé le 02/09/2023), « #4 » (date de début non renseignée) et 1 autre');
$check('un seul type propre, contrat terminé : l\'autre à 0 €', $T::describeRate(['nb' => 0.005, 'color' => null], $explain([$ended])),
    ['warning', 'Tarif propre à l\'imprimante en N&B : 0,005 €/page ; couleur à 0 € : aucun contrat en cours, « MAINT » (terminé le 02/09/2023)']);
$check('aucun contrat lié : une information, pas une alerte', $T::describeRate(['nb' => null, 'color' => null], $explain([])), ['info', 'Pages comptées à 0 € aujourd\'hui : aucun contrat lié']);
$e = $explain([$contract(6, 'RECENT', '2026-06-01', 12), $contract(7, 'TARIFE', '2026-01-01', 24)], [$rate(7, 'both', '0.02')]);
$check('deux contrats en cours : celui qui a un tarif', [$e['state'], array_keys($e['contracts']), $e['nb']], ['ok', [7], 0.02]);
$e = $explain([$contract(8, 'AUTRE CLIENT', '2026-01-01', 24, 0, 2), ['entities_id' => 1] + $ended], [$rate(8, 'both', '0.02')], 11);
$check('contrat qu\'aucun client de l\'imprimante ne voit : le contrat lié, comme la Facturation, sans son nom', [$e['state'], $e['other'] ?? false, $T::describeRate(['nb' => null, 'color' => null], $e)],
    ['ok', true, ['warning', 'Tarif du contrat « contrat d\'une autre entité » : N&B 0,02 €/page, couleur 0,02 €/page — contrat d\'une autre entité, à vérifier']]);
$e = $explain([$contract(8, 'AUTRE CLIENT', '2026-01-01', 24, 0, 2), ['entities_id' => 1, 'is_recursive' => 1] + $ended], [$rate(8, 'both', '0.02')], 11);
$check('contrat visible mais terminé : pas celui d\'un autre client', [$e['state'], array_keys($e['contracts'])], ['not_in_force', [1]]);

// ── Plusieurs contrats en cours : lequel sert ─────────────────────────────────
$RECENT  = $contract(21, 'RECENT', '2026-06-01', 0, 1);
$ANCIEN  = $contract(22, 'ANCIEN', '2025-01-01', 0, 1);
$SANS    = $contract(23, 'ASSISTANCE', '2026-09-01', 0, 1);
$FINI    = $contract(24, 'FINI', '2018-09-03', 60);
$AILLEURS = $contract(25, 'AUTRE CLIENT', '2026-01-01', 0, 1, 2);
$tariffs = [$rate(21, 'both', '0.01'), $rate(22, 'nb', '0.02'), $rate(24, 'both', '0.09'), $rate(25, 'both', '0.08')];
$several = [$SANS, $RECENT, $AILLEURS, $ANCIEN, $FINI];
$pose    = static function (array $contracts) use ($reset, $tariffs): void {
    $reset();
    $GLOBALS['DB']->tables = ['glpi_contracts_items' => $contracts, 'glpi_plugin_printgestion_contractrates' => $tariffs];
};
$today_is = static fn(int $chosen = 0): array => $T::describeRate(['nb' => null, 'color' => null], $C::explainForPrinter(5, 1, $today, $chosen));
$pose($several);
$check('à choisir : en cours et visibles seulement, avec tarif d\'abord, sans tarif non sélectionnable', $C::choicesFor(5, 1, $today), [
    21 => ['name' => 'RECENT', 'rated' => true, 'missing' => [], 'nb' => 0.01, 'color' => 0.01],
    22 => ['name' => 'ANCIEN', 'rated' => true, 'missing' => ['color'], 'nb' => 0.02, 'color' => 0.0],
    23 => ['name' => 'ASSISTANCE', 'rated' => false, 'missing' => [], 'nb' => 0.0, 'color' => 0.0],
]);
$check('automatique : le premier de la liste, et la phrase dit qu\'il y en a d\'autres', [$C::getContractIdForPrinter(5), $today_is()],
    [21, ['ok', 'Tarif du contrat « RECENT » : N&B 0,01 €/page, couleur 0,01 €/page — choix automatique parmi 3 contrats en cours']]);
$check('refusés : terminé, sans tarif, d\'un autre client, pas lié, date fausse ; rien d\'écrit', [
    array_map(static fn(int $id): int => count($R::saveContractFor($printer, $id, '2026-12-01')), [24, 23, 25, 99]), count($R::saveContractFor($printer, 21, '2026-02-30')), isset($GLOBALS['DB']->tables[$NOW]),
], [[1, 1, 1, 1], 1, false]);
$check('choisi : c\'est lui partout, à partir de sa date', [$R::saveContractFor($printer, 22, $today, $same), $same, $C::getContractIdForPrinter(5), $C::getContractIdForPrinter(5, $eve($today), $eve($today)), $today_is(22)],
    [[], false, 22, 21, ['warning', 'Tarif du contrat choisi « ANCIEN » : N&B 0,02 €/page, couleur 0 € (pas de tarif au contrat)']]);
$check('même choix : inchangé', [$R::saveContractFor($printer, 22, $today, $same), $same], [[], true]);
$R::saveFor($printer, '0,005', '', '15', '2026-01-01');
$check('tarif propre et forfait antidatés : le choix garde sa date, le tarif propre passe devant', [$at4($eve($today)), $at4($today), $R::getRatesForPrinter(5)], [
    [0.005, null, 15.0, null], [0.005, null, 15.0, 22], ['nb' => 0.005, 'color' => 0.0, 'nb_own' => true, 'color_own' => false, 'price' => 15.0]]);
$check('choix repoussé, puis automatique : le tarif et le forfait ne bougent pas', [$R::saveContractFor($printer, 0, $soon), $R::saveContractFor($printer, 0, $later, $same), $same, $at4($soon), $at4($later)],
    [[], [], false, [0.005, null, 15.0, 22], [0.005, null, 15.0, null]]);
$check('prévu : un contrat qui ne sera plus en cours à la date est refusé', (static function () use ($pose, $R, $printer, $soon, $today, $contract, $rate): array {
    $pose([$contract(21, 'BIENTOT FINI', date('Y-m-d', strtotime($today . ' -355 days')), 12), $contract(22, 'ANCIEN', '2025-01-01', 0, 1)]);
    return [count($R::saveContractFor($printer, 21, $today)), count($R::saveContractFor($printer, 21, $soon))];
})(), [0, 1]);
$lost = static function (array $contracts, int $chosen) use ($pose, $today_is): array { $pose($contracts); return $today_is($chosen); };
$auto = 'Tarif du contrat « RECENT » : N&B 0,01 €/page, couleur 0,01 €/page — contrat choisi « %s » non appliqué (%s) : choix automatique';
$check('contrat choisi terminé, sans tarif, chez un autre client, délié : l\'automatique reprend, et c\'est dit', [
    $lost($several, 24), $lost($several, 23), $lost($several, 25), $lost([$RECENT], 22),
], [
    ['warning', sprintf($auto, 'FINI', 'terminé le 02/09/2023')], ['warning', sprintf($auto, 'ASSISTANCE', 'pas de tarif en vigueur')],
    ['warning', sprintf($auto, 'contrat d\'une autre entité', 'contrat d\'une autre entité')], ['warning', sprintf($auto, '#22', 'plus lié à cette imprimante')],
]);
$check('contrat choisi, plus aucun contrat lié ou en cours : la phrase d\'avant suffit', [$lost([], 22), $lost([$FINI], 24)], [
    ['info', 'Pages comptées à 0 € aujourd\'hui : aucun contrat lié'], ['warning', 'Pages comptées à 0 € aujourd\'hui : aucun contrat en cours, « FINI » (terminé le 02/09/2023)'],
]);
$check('un seul type propre, contrat choisi pour l\'autre', (static function () use ($pose, $several, $T, $C, $today): array { $pose($several); return $T::describeRate(['nb' => null, 'color' => 0.04], $C::explainForPrinter(5, 1, $today, 22)); })(),
    ['ok', 'Tarif propre à l\'imprimante en couleur : 0,04 €/page ; N&B, tarif du contrat choisi « ANCIEN » : 0,02 €/page']);
$check('règle seule : choisi en cours et avec tarif ; sinon l\'automatique', [
    $C::chooseContract([$RECENT, $ANCIEN], [21 => true, 22 => true], $today, $today, 22), $C::chooseContract([$RECENT, $ANCIEN], [21 => true], $today, $today, 22),
    $C::chooseContract([$RECENT, $FINI], [21 => true, 24 => true], $today, $today, 24), $C::chooseContract([$RECENT], [21 => true, 22 => true], $today, $today, 22), $C::chooseContract([], [], $today, $today, 22),
], [22, 21, 21, 21, 0]);

// La fenêtre « Changer de contrat » : [valeur, cochée, désactivée] de chaque ligne, la date, puis la remarque s'il y en a une.
$pick = static function (array $choices, ?array $proposal, bool $own = false) use ($T): array {
    $html = (new ReflectionMethod($T, 'contractButton'))->invoke(null, 5, $choices, $proposal, [24 => 'FINI'], $own);
    preg_match_all("/type='radio' name='contracts_id' required value='(\d+)'( disabled)?( checked)?>/", $html, $lines, PREG_SET_ORDER);
    preg_match("/name='date_start' value='([^']*)'/", $html, $date);
    preg_match("/alert-info[^>]*>([^<]*)</", $html, $note);
    return array_merge([array_map(static fn(array $l): array => [(int) $l[1], ($l[3] ?? '') !== '', ($l[2] ?? '') !== ''], $lines), $date[1] ?? ''], isset($note[1]) ? [html_entity_decode($note[1], ENT_QUOTES)] : []);
};
$pose($several);
$list3 = $C::choicesFor(5, 1, $today);
$check('fenêtre : automatique coché, sans tarif désactivé', $pick($list3, null), [[[0, true, false], [21, false, false], [22, false, false], [23, false, true]], $month]);
$plans = [[['contract' => 22, 'from' => '2026-01-01'] + $always], [['contract' => 22, 'from' => '2026-01-01', 'to' => date('Y-m-d', strtotime($soon . ' -1 day'))] + $always],
    [['contract' => 22, 'from' => '2026-01-01', 'to' => '2026-01-31'] + $always], [['contract' => 22, 'from' => $soon] + $always]];
$check('fenêtre : le dernier choix, avec sa date ; retour prévu à l\'automatique compris', array_map(static fn(array $v): array => $pick($list3, $R::contractProposal($v, $today)), $plans), [
    [[[0, false, false], [21, false, false], [22, true, false], [23, false, true]], $month], [[[0, true, false], [21, false, false], [22, false, false], [23, false, true]], $soon],
    [[[0, true, false], [21, false, false], [22, false, false], [23, false, true]], $month], [[[0, false, false], [21, false, false], [22, true, false], [23, false, true]], $soon],
]);
$check('pas de bouton : un seul contrat en cours, ou aucun avec tarif', [$pick([21 => $list3[21]], null)[0], $pick([23 => $list3[23], 26 => $list3[23]], null)[0], $pick([], null)[0]], [[], [], []]);
$check('plus aucun contrat en cours : pas de bouton, même avec un choix enregistré', $pick([], ['contract' => 24, 'from' => null])[0], []);
$check('choix qui ne s\'applique plus : rien de coché, date du jour, et la fenêtre le dit ; prévu plus tard, sa date', [$pick([21 => $list3[21]], ['contract' => 24, 'from' => null]), $pick([21 => $list3[21]], ['contract' => 99, 'from' => $soon])[1]], [
    [[[0, false, false], [21, false, false]], $today, 'Contrat choisi : « FINI ». Il ne s\'applique pas aujourd\'hui. Pour le garder, fermez cette fenêtre.'], $soon,
]);
$check('tarif propre complet : le bouton reste, la fenêtre dit qu\'il passe avant', $pick($list3, null, true)[2] ?? '', 'Cette imprimante a son propre tarif, en N&B et en couleur : il passe avant celui du contrat.');
$check('un seul type propre, l\'autre sans tarif au contrat : contrat choisi, ou automatique parmi plusieurs', array_map(static function (int $chosen) use ($pose, $contract, $rate, $T, $C, $today, $ANCIEN, $several): string {
    $pose($chosen > 0 ? $several : [$ANCIEN, $contract(26, 'VIEUX', '2024-01-01', 0, 1)]);
    return $T::describeRate(['nb' => 0.005, 'color' => null], $C::explainForPrinter(5, 1, $today, $chosen))[1];
}, [22, 0]), ['Tarif propre à l\'imprimante en N&B : 0,005 €/page ; couleur à 0 € : pas de tarif au contrat choisi « ANCIEN »',
    'Tarif propre à l\'imprimante en N&B : 0,005 €/page ; couleur à 0 € : pas de tarif au contrat « ANCIEN » — choix automatique parmi 2 contrats en cours']);
$pose([['begin_date' => '2026-09-15'] + $AILLEURS, $RECENT]);
$check('contrat d\'un autre client, plus récent ou choisi : jamais pris tant que le client en a un ; sinon oui', [
    $C::getContractIdForPrinter(5, null, null, 1), (static function () use ($C, $R, $printer, $today, $NOW): int {
        $GLOBALS['DB']->tables[$NOW] = [['id' => 1, 'printers_id' => 5, 'rate_nb' => null, 'rate_color' => null, 'contract_price' => null, 'contracts_id' => 25, 'date_start' => '2026-01-01', 'users_id' => 7, 'entities_id' => 1]];
        $R::resetCache();
        return $C::getContractIdForPrinter(5, null, null, 1);
    })(), $C::getContractIdForPrinter(5, null, null, 2), (static function () use ($C, $R): int { unset($GLOBALS['DB']->tables['glpi_plugin_printgestion_printerrates']); $R::resetCache(); $GLOBALS['DB']->tables['glpi_printers'] = [['id' => 5, 'entities_id' => 1]]; return $C::getContractIdForPrinter(5); })(),
], [21, 21, 25, 21]);
$pose([$RECENT, ['name' => 'RECENT'] + $ANCIEN]);
$check('deux contrats du même nom : leur numéro les distingue', array_column($C::choicesFor(5, 1, $today), 'name'), ['RECENT (#21)', 'RECENT (#22)']);
$check('historique : le contrat choisi est nommé, sinon rien de plus', [
    str_contains(strip_tags((new ReflectionMethod($T, 'renderVersions'))->invoke(null, [['contract' => 22, 'nb' => null, 'to' => '2026-11-30'] + $always, ['contract' => null, 'from' => '2026-12-01'] + $always], [22 => 'ANCIEN'])), 'contrat choisi « ANCIEN »'),
    str_contains($history([['to' => '2026-11-30'] + $always]), 'contrat choisi'),
], [true, false]);

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
