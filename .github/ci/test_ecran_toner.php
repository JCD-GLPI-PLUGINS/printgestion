<?php
/**
 * 1.0.6 — tableau « Alertes toner », sans base ni GLPI :
 *   - « Niveau » : barre, toner sans pourcentage, niveau figé, clic seulement avec le droit de voir l'historique ;
 *   - « Tous les toners » : ordre, toner de la ligne, alertes, toner non chiffré, imprimante noire, avant le premier calcul ;
 *   - client court, référence non résolue, jours restants vides ; exports en texte simple ;
 *   - calcul : tous les toners de l'imprimante sur chacune de ses lignes, sans requête de plus, base pas encore à jour ;
 *   - tri des jours restants, colonnes par défaut et leur reprise (vue d'origine, vue réglée à la main, vue personnelle).
 *
 * Usage : php test_ecran_toner.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
namespace Glpi\DBAL { class QueryExpression {} }
namespace Glpi\Search { interface DefaultSearchRequestInterface {} }
namespace Glpi\Toolbox { class SanitizedStringsDecoder { public function decodeHtmlSpecialCharsInCompletename(string $value): string { return str_replace('&#38;', '&', $value); } } }
namespace {
define('GLPI_ROOT', __DIR__);
define('READ', 1);
define('READNOTE', 32);
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');

function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb == 1 ? $singular : $plural; }
class CommonDBTM { static function getTable($classname = null) { return 'glpi_autre'; } }
class Printer { static $rightname = 'printer'; static bool $can = true; static function canView(): bool { return self::$can; } }
class Entity {
    static function getTypeName($nb = 0) { return 'Entité'; }
    static function badgeCompletename(string $name, ?string $title = null): string { return '<b title="' . htmlspecialchars($title) . '">' . htmlspecialchars($name) . '</b>'; }
}
class Search { const HTML_OUTPUT = 0; const GLOBAL_SEARCH = -1; const CSV_OUTPUT = 3; static $output_type = 0; }
class Session { static function haveRight($name, $right) { return false; } }
class DisplayPreference { static function getTable() { return 'glpi_displaypreferences'; } }
class PluginPrintgestionConfig { static bool $toner = true; static function isFeatureEnabled(string $feature): bool { return self::$toner; } }
class PluginPrintgestionContextmenu { static function rowMarker(string $type, int $id): string { return "<i data-ligne='$id'></i>"; } }
class PluginPrintgestionDemande { static function cartridgeLabel(string $name, string $ref): string { return $name; } }
/** Base : préférences d'affichage en mémoire, requêtes comptées. */
$DB = new class {
    public array $prefs = [];
    public int $requests = 0;
    public array $missing = [];
    public static function quoteName($name) { return $name; }
    public function fieldExists($table, $field) { return !in_array($field, $this->missing, true); }
    public function tableExists($table) { return false; }
    public function request($criteria) {
        $this->requests++;
        if (($criteria['FROM'] ?? '') !== 'glpi_displaypreferences') { return new ArrayIterator([]); }
        $rows = array_filter($this->prefs, static fn($r) => $r['itemtype'] === $criteria['WHERE']['itemtype'] && $r['users_id'] === $criteria['WHERE']['users_id']);
        usort($rows, static fn($a, $b) => $a['rank'] <=> $b['rank']);
        return new ArrayIterator($rows);
    }
    public function update($table, $values, $where) { $this->prefs[$where['id']] = $values + $this->prefs[$where['id']]; }
    public function insert($table, $row) { $id = max(array_keys($this->prefs)) + 1; $this->prefs[$id] = ['id' => $id] + $row; }
    public function delete($table, $where) { foreach ($where['id'] as $id) { unset($this->prefs[$id]); } }
};
spl_autoload_register(static function (string $class) use ($inc): void {
    $file = $inc . '/' . strtolower(substr($class, strlen('PluginPrintgestion'))) . '.class.php';
    if (str_starts_with($class, 'PluginPrintgestion') && is_file($file)) {
        require $file;
    }
});
require dirname($inc) . '/hook.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$V = 'PluginPrintgestionAlertview';
$T = 'PluginPrintgestionTonercell';
$S = 'PluginPrintgestionSchema';
/** Une cellule, comme GLPI la demande au plugin (vide : affichage natif). */
$cell = static fn(int $option, array $values): string => plugin_printgestion_giveItem($V, $option, [
    "{$V}_1" => [['name' => 'IMP "Accueil"']], "{$V}_{$option}" => ['count' => 1, 0 => $values],
], "{$V}_{$option}");
$export = static function (callable $render): string {
    Search::$output_type = Search::CSV_OUTPUT;
    try {
        return $render();
    } finally {
        Search::$output_type = Search::HTML_OUTPUT;
    }
};
$has = static fn(string $html, string ...$parts): array => array_map(static fn(string $part): bool => str_contains($html, $part), $parts);

echo "── Niveau ──\n";
$row  = ['name' => 13, 'toner_color' => 'black', 'toner_property' => 'tonerblack', 'printers_id' => 7, 'level_suspect' => 0];
$html = $cell(4, $row);
$check('barre à la couleur du toner, % en gras, clic vers l\'historique', $has($html, '<button', 'pg-ink-black', 'width:13%', '>13 %<',
    "data-pg-toner-chart='1'", "data-printers-id='7'", "data-property='tonerblack'"), [true, true, true, true, true, true, true]);
$check('nom de l\'imprimante échappé', $has($html, "data-printer-name='IMP &quot;Accueil&quot;'"), [true]);
Printer::$can = false;
$check('sans droit sur les imprimantes : simple texte', $has($cell(4, $row), '<button', 'data-pg-toner-chart', '>13 %<'), [false, false, true]);
Printer::$can = true;
$check('0 % : une barre vide, pas « Vide »', $has($cell(4, ['name' => 0] + $row), 'pg-level-track', '>0 %<', 'width:', 'pg-level-none'), [true, true, false, false]);
$check('« Vide » et « Presque vide » : hachures, aucune longueur', [$has($cell(4, ['name' => -2] + $row), 'pg-level-none', '>Vide<', 'width:'), $has($cell(4, ['name' => -1] + $row), 'pg-level-none', '>Presque vide<', 'width:')],
    [[true, true, false], [true, true, false]]);
$check('flocon seulement si le niveau est figé', [$has($html, 'ti-snowflake')[0], $has($cell(4, ['level_suspect' => 1] + $row), 'ti-snowflake')[0]], [false, true]);
$check('export : GLPI écrit le nombre', $export(static fn() => $cell(4, $row)), '');

echo "── Tous les toners ──\n";
$line = static fn(int $id, string $property, string $color, ?int $level, string $status, ?string $state = null): array => [
    'printers_id' => $id, 'entities_id' => 1, 'property' => $property, 'toner_color' => $color, 'level' => $level, 'level_state' => $state,
    'status' => $status, 'days_remaining' => null, 'cartridge_type' => 'Toner',
];
$rows = [
    $line(7, 'toneryellow', 'yellow', 17, 'watch'), $line(7, 'tonerblack', 'black', 13, 'critical'), $line(7, 'drumblack', 'black', 44, 'ok'),
    $line(7, 'tonercyan', 'cyan', 60, 'ok'), $line(8, 'tonerblack', 'black', null, 'critical', 'empty'),
];
$live = [7 => ['tonermagenta' => ['usable' => false], 'drumcyan' => ['usable' => false], 'tonercyan' => ['usable' => true]], 9 => ['tonerblack' => ['usable' => false]]];
$json = $T::collect($rows, $live);
$check('seulement les imprimantes du calcul', array_keys($json), [7, 8]);
$check('noir, cyan, magenta (non chiffré), jaune, puis le tambour', array_map(static fn(array $slot) => [$slot[0], $slot[2]], json_decode($json[7], true)),
    [['tonerblack', 13], ['tonercyan', 60], ['tonermagenta', null], ['toneryellow', 17], ['drumblack', 44]]);
$html = $T::gauges($json[7], 'tonercyan');
preg_match_all("/pg-gauge-letter'>(.)</u", $html, $letters);
$check('une jauge par toner, sans le tambour', implode('', $letters[1]), 'NCMJ');
$check('celle de la ligne en avant, une seule', [substr_count($html, 'pg-gauge-on'), preg_match("/pg-gauge-on'>.*?pg-ink-(\w+)/", $html, $m) ? $m[1] : ''], [1, 'cyan']);
$check('un point sur les deux toners en alerte', substr_count($html, 'pg-gauge-dot'), 2);
$text = 'Noir 13 % (critique) · Cyan 60 % · Magenta sans % · Jaune 17 % (à surveiller) · Tambour noir 44 %';
$check('tout est écrit dans la bulle', $has($html, "title='$text'"), [true]);
$check('export : le même texte, sans HTML', $export(static fn() => $V::getSpecificValueToDisplay('printer_levels', ['printer_levels' => $json[7], 'toner_property' => 'tonercyan'])), $text);
$check('imprimante noire : une seule jauge, hachurée', [substr_count($T::gauges($json[8], 'tonerblack'), 'pg-gauge-letter'), $has($T::gauges($json[8], 'tonerblack'), 'pg-level-none', 'height:')], [1, [true, false]]);
$check('avant le premier calcul, ou contenu illisible : « — »', [strip_tags($T::gauges('', 'tonerblack')), strip_tags($T::gauges('{', 'tonerblack')), $export(static fn() => $T::gauges('', ''))], ['—', '—', '—']);

echo "── Client, cartouche, jours restants, statut ──\n";
$path = 'JCD > Collectivités > MAIRIEEXEMPLE > École du Centre';
$check('deux derniers niveaux, sans la racine', array_map([$T, 'shortEntity'], ['JCD', 'JCD > CABINETDEMO', 'JCD > CABINETDEMO > Site Nord', $path]),
    ['JCD', 'CABINETDEMO', 'CABINETDEMO > Site Nord', 'MAIRIEEXEMPLE > École du Centre']);
$check('chemin complet en bulle ; à l\'export, le chemin complet seul', [$has($cell(80, ['name' => $path]), "title=\"" . htmlspecialchars($path) . '"')[0], $export(static fn() => $cell(80, ['name' => $path]))], [true, htmlspecialchars($path)]);
$check('référence connue : affichage de GLPI ; non résolue : icône et motif', [$cell(3, ['name' => 'TN-324', 'ref_error' => null]), $has($cell(3, ['name' => null, 'ref_error' => 'Aucune <cartouche>']), '—', "title='Aucune &lt;cartouche&gt;'")], ['', [true, true]]);
$check('jours connus (0 compris) : affichage de GLPI', [$cell(5, ['name' => 0, 'level_percent' => 13]), $cell(5, ['name' => 12, 'level_percent' => 13])], ['', '']);
$check('jours vides : « — » et la raison', [$has($cell(5, ['name' => null, 'level_percent' => 13]), '>—<', 'En cours de mesure'), $has($cell(5, ['name' => null, 'level_percent' => -2]), '>—<', 'ne donne pas de pourcentage')], [[true, true], [true, true]]);
$check('relevés arrêtés : les jours, et une horloge qui le dit', $has($cell(5, ['name' => 12, 'level_percent' => 13, 'readings_age' => 40]), '12', 'ti-clock-pause', 'arrêtés depuis 40 jours'), [true, true, true]);
$check('export des jours vides : vide', $export(static fn() => $cell(5, ['name' => null, 'level_percent' => 13])), '');
$check('statut en teinte claire, marqueur du clic droit gardé', $has($V::getSpecificValueToDisplay('status', ['status' => 'critical'], ['raw_data' => ['id' => 5]]), 'bg-red-lt', '>Critique<', "data-ligne='5'"), [true, true, true]);
$check('« Pris en charge » : le détail en bulle', $has($V::getSpecificValueToDisplay('lock_reason', ['lock_reason' => 'in_progress', 'lock_message' => 'Envoi #12 en cours']), 'Envoi en cours', "title='Envoi #12 en cours'"), [true, true]);
$check('autres colonnes, autres listes : rien ne change', [$cell(2, ['name' => 'tonerblack']), plugin_printgestion_giveItem('PluginPrintgestionExpedition', 4, [], 'x')], ['', '']);

echo "── Calcul ──\n";
$build = new ReflectionMethod($V, 'buildRecords');
$ok    = array_map(static fn(array $row): array => ['status' => 'ok'] + $row, $rows);
$DB->missing  = ['printer_levels'];
$DB->requests = 0;
$before  = $build->invoke(null, $ok, '2026-12-23 10:00:00');
$without = $DB->requests;
$check('base pas encore à jour : colonne ni écrite ni proposée', [array_key_exists('printer_levels', $before[0]), in_array('19', array_column((new $V())->rawSearchOptions(), 'id'), true)], [false, false]);
$DB->missing  = [];
// Niveaux déjà lus par le calcul : même lecture que listAll(), avant.
PluginPrintgestionSnmpadapter::getLevels([7, 8]);
$DB->requests = 0;
$records = $build->invoke(null, $ok, '2026-12-23 10:00:00');
$check('les mêmes toners sur chaque ligne de l\'imprimante', [count(array_unique(array_column(array_slice($records, 0, 4), 'printer_levels'))), count(json_decode($records[0]['printer_levels'], true)), count(json_decode($records[4]['printer_levels'], true))], [1, 4, 1]);
$check('aucune requête de plus', $DB->requests, $without);

echo "── Colonnes et tri ──\n";
$options = array_column(array_filter((new $V())->rawSearchOptions(), static fn(array $o): bool => is_numeric($o['id'])), null, 'id');
$check('« Niveau » et « Jours restants » restent des nombres (tri, filtres)', [$options['4']['datatype'], $options['4']['unit'], $options['5']['datatype']], ['number', '%', 'number']);
$check('« Tous les toners » : ni tri ni recherche', [$options['19']['nosort'], $options['19']['nosearch']], [true, true]);
$names = array_map(static fn(int $id): string => $options[$id]['name'] ?? ($id === 20 ? 'Changé le' : '?'), $S::DISPLAY_PREFERENCES['PluginPrintgestionAlertview']);
$check('colonnes par défaut, dans l\'ordre', $names, ['Toner', 'Niveau', 'Tous les toners', 'Jours restants', 'Changé le', 'Cartouche', 'Statut', 'Pris en charge']);
$sql = plugin_printgestion_addOrderBy($V, 5, 'ASC', 'x');
$check('tri : la vraie colonne, jamais l\'alias de GLPI (page résolue autrement par GLPI 12)', [str_contains($sql, 'ITEM_'), str_starts_with($sql, '`glpi_plugin_printgestion_alertview`.`days_remaining` IS NULL')], [false, true]);
$check('autre colonne, autre liste : tri natif', [plugin_printgestion_addOrderBy($V, 4, 'ASC'), plugin_printgestion_addOrderBy('Agent', 5, 'ASC')], ['', '']);
if (extension_loaded('pdo_sqlite')) {
    $lite = new PDO('sqlite::memory:');
    $lite->exec('CREATE TABLE glpi_plugin_printgestion_alertview (id INTEGER, days_remaining INTEGER, level_percent INTEGER)');
    $lite->exec('INSERT INTO glpi_plugin_printgestion_alertview VALUES (1, NULL, 14), (2, 12, 9), (3, NULL, -2), (4, 0, 3), (5, 12, 5), (6, NULL, 4)');
    $sorted = static fn(string $order): string => implode(' ', $lite->query('SELECT id FROM glpi_plugin_printgestion_alertview ORDER BY ' . plugin_printgestion_addOrderBy($V, 5, $order))->fetchAll(PDO::FETCH_COLUMN));
    $check('jours croissants, sans estimation en dernier, niveau croissant', $sorted('ASC'), '4 5 2 3 6 1');
    $check('jours décroissants : sans estimation toujours en dernier', $sorted('DESC'), '5 2 4 3 6 1');
}
$css = (string) file_get_contents(dirname($inc) . '/public/css/printgestion.css');
$check('couleurs des barres : celles du graphique', array_filter(PluginPrintgestionTonerchart::COLORS, static fn(string $hex, string $color): bool => preg_match("/\n\.pg-ink-$color\s*\{ background: $hex; \}/", $css) !== 1, ARRAY_FILTER_USE_BOTH), []);

echo "── Reprise des colonnes ──\n";
$new = $S::DISPLAY_PREFERENCES['PluginPrintgestionAlertview'];
$check('réglée à la main : ajoutées après « Niveau », ou à la fin', [$S::upgradedAlertColumns([6, 4, 3]), $S::upgradedAlertColumns([6, 3]), $S::upgradedAlertColumns([4, 19, 6])], [[6, 4, 19, 20, 3], [6, 3, 19, 20], [4, 20, 19, 6]]);
$view = static function (array $columns, int $user, string $type = 'PluginPrintgestionAlertview') use ($DB): void {
    foreach ($columns as $i => $num) {
        $id = count($DB->prefs) + 1;
        $DB->prefs[$id] = ['id' => $id, 'itemtype' => $type, 'num' => $num, 'rank' => $i + 1, 'users_id' => $user, 'interface' => 'central'];
    }
};
$shown = static function (int $user, string $type = 'PluginPrintgestionAlertview') use ($DB): array {
    $rows = array_filter($DB->prefs, static fn(array $r): bool => $r['users_id'] === $user && $r['itemtype'] === $type);
    usort($rows, static fn(array $a, array $b): int => $a['rank'] <=> $b['rank']);
    return array_column($rows, 'num');
};
$upgrade = new ReflectionMethod($S, 'upgradeAlertColumns');
$view($S::ALERT_COLUMNS_BEFORE, 0);
$view([6, 4], 12);
$view([2, 3], 0, 'PluginPrintgestionExpedition');
$upgrade->invoke(null);
$check('vue d\'origine : la nouvelle liste ; vue personnelle et autres listes intactes', [$shown(0), $shown(12), $shown(0, 'PluginPrintgestionExpedition')], [$new, [6, 4], [2, 3]]);
$upgrade->invoke(null);
$check('rejouée : rien ne bouge', $shown(0), $new);
$DB->prefs = [];
$view([6, 4, 13], 0);
$upgrade->invoke(null);
$check('vue réglée à la main : ses colonnes gardées', $shown(0), [6, 4, 19, 20, 13]);
$check('reprise enregistrée (jouée une seule fois par base)', in_array('alert_columns', $S::LATE_DATA_STEPS, true), true);

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
}
