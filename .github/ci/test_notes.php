<?php
/**
 * 1.0.6 — notes de l'imprimante depuis Alertes toner et la Facturation, sans GLPI. Les vraies classes des deux tableaux
 * et du clic droit, sur une base SQLite en mémoire (les critères de GLPI y sont traduits en SQL) :
 *   - droits : rien sans « Lire les notes », un lien vers la fiche en lecture seule, la fenêtre pour qui peut écrire ;
 *   - fenêtre : dernière commande et dernier changement du toner, cinq dernières notes, nettoyées ;
 *   - ajout : une note par imprimante même avec plusieurs lignes, texte échappé, autre client refusé, réussites comptées
 *     d'un seul coup et en premier (GLPI rejoue les lignes pas encore comptées) ;
 *   - colonne « Dernière note » : la plus récente, texte complet en bulle, une requête par page, texte simple à l'export ;
 *   - colonnes de l'utilisateur gardées quand « Transférée » ou « Dernière note » s'ajoute, message du transfert en bulle ;
 *   - clic droit de la Facturation : accès aux imprimantes lu d'un coup.
 *
 * Usage : php test_notes.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('READ', 1);
define('UPDATE', 2);
define('CREATE', 4);
define('READNOTE', 32);
define('UPDATENOTE', 64);
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
function formatUserName($id, $login, $realname, $firstname) { return trim($realname . ' ' . $firstname) ?: $login; }
/** Périmètre de l'utilisateur : entité 1. */
function getEntitiesRestrictCriteria($table = '', $field = '', $value = '', $is_recursive = false) { return [crc32($table) => [($table !== '' ? $table . '.' : '') . 'entities_id' => [1]]]; }
function countElementsInTable($table, $where = []) { global $DB; return count(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => $where]))); }

eval('namespace Glpi\Search; interface DefaultSearchRequestInterface {}');
eval('namespace Glpi\DBAL; class QueryExpression { public function __construct(public string $sql) {} } class QuerySubQuery { public function __construct(public array $criteria) {} }');
eval('namespace Glpi\RichText; class RichText {
    static function getSafeHtml(?string $html): string { return (string) preg_replace("#<script.*?</script>#si", "", (string) $html); }
    static function getTextFromHtml(string $html, bool $keep = true, bool $compact = false, bool $encode = false, bool $case = false): string { return html_entity_decode(strip_tags(preg_replace("#</p>|<br ?/?>#i", "\n", $html)), ENT_QUOTES); }
}');

if (!class_exists('SQLite3') && function_exists('dl')) {
    @dl('sqlite3');
}
/** Critères de GLPI → SQL de SQLite : ce que les requêtes testées utilisent. */
class NotesDB {
    public SQLite3 $db;
    public array $log = [];
    public function __construct() { $this->db = new SQLite3(':memory:'); $this->db->enableExceptions(true); }
    private function value($value): string { return is_int($value) ? (string) $value : "'" . SQLite3::escapeString((string) $value) . "'"; }
    private function where(array $where, string $glue = ' AND '): string {
        $out = [];
        foreach ($where as $key => $value) {
            $out[] = match (true) {
                $value instanceof \Glpi\DBAL\QueryExpression => $value->sql,
                is_int($key)     => '(' . $this->where($value) . ')',
                $key === 'NOT'   => 'NOT (' . $this->where($value) . ')',
                $key === 'OR'    => '(' . $this->where($value, ' OR ') . ')',
                $value === null  => $key . ' IS NULL',
                $value instanceof \Glpi\DBAL\QuerySubQuery => $key . ' IN (' . $this->sql($value->criteria) . ')',
                is_array($value) && in_array($value[0] ?? null, ['>', '>=', '<', '<='], true) => $key . ' ' . $value[0] . ' ' . $this->value($value[1]),
                is_array($value) => $key . ' IN (' . implode(',', array_map($this->value(...), $value)) . ')',
                default          => $key . ' = ' . $this->value($value),
            };
        }
        return $out === [] ? '1' : implode($glue, $out);
    }
    private function sql(array $criteria): string {
        $select = array_map(static fn($field) => is_object($field) ? $field->sql : $field, (array) ($criteria['SELECT'] ?? '*'));
        $sql    = 'SELECT ' . implode(', ', $select) . ' FROM ' . $criteria['FROM'];
        foreach (['INNER JOIN', 'LEFT JOIN'] as $type) {
            foreach ($criteria[$type] ?? [] as $table => $join) {
                $extra = array_values(array_filter($join['ON'], 'is_array'))[0]['AND'] ?? [];
                $pairs = array_filter($join['ON'], 'is_string');
                $sql  .= " $type $table ON " . implode(' = ', array_map(static fn($t, $f) => "$t.$f", array_keys($pairs), $pairs)) . ' AND ' . $this->where($extra);
            }
        }
        return $sql . ' WHERE ' . $this->where($criteria['WHERE'] ?? [])
            . (isset($criteria['ORDER']) ? ' ORDER BY ' . implode(', ', $criteria['ORDER']) : '')
            . (isset($criteria['LIMIT']) ? ' LIMIT ' . (int) $criteria['LIMIT'] : '');
    }
    public function request(array $criteria): ArrayIterator {
        $this->log[] = $criteria['FROM'];
        $result = $this->db->query($this->sql($criteria));
        $rows   = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) { $rows[] = $row; }
        return new ArrayIterator($rows);
    }
    public function insert(string $table, array $row): int {
        $this->db->exec("INSERT INTO $table (" . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $this->value($v), $row)) . ')');
        return $this->db->lastInsertRowID();
    }
    public function fieldExists(string $table, string $field): bool { return true; }
    public function tableExists(string $table): bool { return true; }
}

class CommonGLPI {}
class CommonDBTM extends CommonGLPI {
    public $fields = [];
    public static function getTable($classname = null) { return ''; }
    public function getID() { return (int) ($this->fields['id'] ?? 0); }
    public function getFromDB($id) { global $DB; $this->fields = $DB->request(['FROM' => static::getTable(), 'WHERE' => ['id' => (int) $id]])->current() ?? []; return $this->fields !== []; }
    function getSpecificMassiveActions($checkitem = null) { return []; }
    static function getSpecificValueToDisplay($field, $values, array $options = []) { return ''; }
}
class Printer extends CommonDBTM {
    static $rightname = 'printer';
    public static function getTable($classname = null) { return 'glpi_printers'; }
    static function canView() { return Session::haveRight('printer', READ); }
    static function getFormURLWithID($id) { return '/front/printer.form.php?id=' . $id; }
    static function getAssignableVisiblityCriteria(?string $table = null) { return []; }
    public function canViewItem() { return (int) $this->fields['entities_id'] === 1; }
}
/** Note native : droits et champs posés par GLPI. */
class Notepad {
    public static array $added = [];
    private array $input = [];
    public function can($id, $right, array &$input) { $this->input = $input; return Session::haveRight('printer', UPDATENOTE) && $input['itemtype'] === 'Printer'; }
    public function add(array $input) {
        global $DB;
        self::$added[] = $input;
        return $DB->insert('glpi_notepads', $input + ['date_mod' => '2026-12-23 10:00:00', 'users_id' => 7, 'users_id_lastupdater' => 7]);
    }
}
class MassiveAction {
    const CLASS_ACTION_SEPARATOR = ':';
    const ACTION_OK = 1;
    const ACTION_KO = 2;
    const ACTION_NORIGHT = 3;
    /** Appels de itemDone(), dans l'ordre : [lignes, résultat]. */
    public array $calls = [];
    public array $messages = [];
    public function __construct(private string $type, private array $ids, private array $input = []) {}
    public function getAction() { return 'pg_note'; }
    public function getItems() { return [$this->type => array_combine($this->ids, $this->ids)]; }
    public function getInput() { return $this->input; }
    public function itemDone($type, $id, $result) { $this->calls[] = [$id, $result]; }
    public function addMessage($message) { $this->messages[] = $message; }
}
class Session {
    public static array $rights = [];
    static function haveRight($right, $value) { return ((self::$rights[$right] ?? 0) & $value) === $value; }
    static function getLoginUserID() { return 7; }
    static function getCurrentInterface() { return 'central'; }
}
class Html {
    static function convDate($date) { return implode('/', array_reverse(explode('-', (string) $date))); }
    static function convDateTime($date) { return self::convDate(substr((string) $date, 0, 10)) . substr((string) $date, 10, 6); }
    static function submit($label, $options = []) { return "<button name='" . $options['name'] . "'>$label</button>"; }
}
class Search { const HTML_OUTPUT = 0; const CSV_OUTPUT = 3; const ODS_OUTPUT = 5; const XLSX_OUTPUT = 6; public static $output_type = 0; }
class Entity { static function getTypeName($nb = 0) { return 'Entité'; } }
class CartridgeItem { static function canView() { return true; } }
class Contract { static function getTypeName($nb = 0) { return 'Contrat'; } }
/** Colonnes choisies par l'utilisateur (même signature sur GLPI 11 et 12). */
class DisplayPreference {
    public static array $columns = [];
    public static array $asked = [];
    static function getForTypeUser($itemtype, $user_id, string $interface = 'central') { self::$asked = [$itemtype, $user_id, $interface]; return self::$columns; }
}
class PluginPrintgestionConfig { static function isFeatureEnabled($feature) { return true; } }
class PluginPrintgestionUserpref { static function isShown($key) { return true; } }
class PluginPrintgestionTracking { static function isGestionLinkActive() { return false; } }
class PluginPrintgestionDemande { static function canView() { return true; } }
class PluginPrintgestionManualreading { static function labelFor($property) { return ['tonerblack' => 'Toner noir', 'tonercyan' => 'Toner cyan'][$property] ?? $property; } }
class PluginPrintgestionTonerchart { static function canView($printer = null): bool { return false; } }
class PluginPrintgestionCartridgehistory { static function getTable() { return 'glpi_plugin_printgestion_cartridge_history'; } }
class PluginPrintgestionExpedition {
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_INSTALLED = 'installed';
    static function getTable() { return 'glpi_plugin_printgestion_expeditions'; }
    static function getStatusLabel(string $statut) { return ['shipped' => 'Expédiée', 'installed' => 'Posée'][$statut] ?? $statut; }
}
class PluginPrintgestionUi { static function hint(string $text): string { return $text === '' ? '' : '[' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . ']'; } }

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['security', 'alert', 'guard', 'printernote', 'alertview', 'billingview', 'contextmenu'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$has = static fn(string $html, string ...$texts): array => array_values(array_filter($texts, static fn(string $text): bool => !str_contains($html, $text)));
$N = 'PluginPrintgestionPrinternote';
$A = 'PluginPrintgestionAlertview';
$B = 'PluginPrintgestionBillingview';
$C = 'PluginPrintgestionContextmenu';
$FULL = ['printer' => READ | READNOTE | UPDATENOTE, 'plugin_printgestion_dashboard' => READ | UPDATE, 'plugin_printgestion_billing' => READ | CREATE];
$READER = ['printer' => READ | READNOTE] + $FULL;
/** Nouvelle page : ce que les classes gardent pour la durée d'un affichage. */
$page = static function (array $rights) use ($N, $A): void {
    Session::$rights = $rights;
    Search::$output_type = Search::HTML_OUTPUT;
    (new ReflectionProperty($N, 'last'))->setValue(null, []);
    (new ReflectionProperty($A, 'transfer_messages'))->setValue(null, null);
    $GLOBALS['DB']->log = [];
};
$form = static function (string $type, array $ids) use ($N): string {
    ob_start();
    $N::showForm(new MassiveAction($type, $ids), $type);
    return (string) ob_get_clean();
};

// CABINETDEMO (entité 1) : imprimantes 100, 200 et 300 ; MAIRIEEXEMPLE (entité 2), hors périmètre : 900.
$DB = $GLOBALS['DB'] = new NotesDB();
$DB->db->exec('CREATE TABLE glpi_printers (id INTEGER PRIMARY KEY, name, entities_id INTEGER);
    CREATE TABLE glpi_users (id INTEGER PRIMARY KEY, name, realname, firstname);
    CREATE TABLE glpi_notepads (id INTEGER PRIMARY KEY, itemtype, items_id INTEGER, date_mod, users_id INTEGER, users_id_lastupdater INTEGER, content);
    CREATE TABLE glpi_plugin_printgestion_alertview (id INTEGER PRIMARY KEY, printers_id INTEGER, entities_id INTEGER, toner_property, transfer_info);
    CREATE TABLE glpi_plugin_printgestion_alerttransfers (id INTEGER PRIMARY KEY, printers_id INTEGER, toner_property, comment, date_creation);
    CREATE TABLE glpi_plugin_printgestion_billing_view (id INTEGER PRIMARY KEY, users_id INTEGER, printers_id INTEGER, entities_id INTEGER);
    CREATE TABLE glpi_plugin_printgestion_expeditions (id INTEGER PRIMARY KEY, printers_id INTEGER, toner_property, entities_id INTEGER, statut, date_alert, date_installed);
    CREATE TABLE glpi_plugin_printgestion_cartridge_history (id INTEGER PRIMARY KEY, printers_id INTEGER, toner_property, entities_id INTEGER, is_detected INTEGER, date_install);');
foreach ([[100, 'ACCUEIL', 1], [200, 'ATELIER', 1], [300, 'DIRECTION', 1], [900, 'MAIRIE-RDC', 2]] as [$id, $name, $entity]) {
    $DB->insert('glpi_printers', ['id' => $id, 'name' => $name, 'entities_id' => $entity]);
}
$DB->insert('glpi_users', ['id' => 7, 'name' => 'adupont', 'realname' => 'Dupont', 'firstname' => 'Alice']);
$DB->insert('glpi_users', ['id' => 8, 'name' => 'bmartin', 'realname' => 'Martin', 'firstname' => 'Bruno']);
$note = static fn(int $printer, string $date, string $content, int $user = 7, string $type = 'Printer') => $DB->insert('glpi_notepads',
    ['itemtype' => $type, 'items_id' => $printer, 'date_mod' => $date, 'users_id' => $user, 'users_id_lastupdater' => $user, 'content' => $content]);
foreach ([[1, 100, 1, 'tonerblack'], [2, 100, 1, 'tonercyan'], [3, 200, 1, 'tonerblack'], [4, 300, 1, 'tonerblack'], [9, 900, 2, 'tonerblack']] as [$id, $printer, $entity, $toner]) {
    $DB->insert('glpi_plugin_printgestion_alertview', ['id' => $id, 'printers_id' => $printer, 'entities_id' => $entity, 'toner_property' => $toner, 'transfer_info' => null]);
}
// Facturation : 11 à 13 à l'utilisateur (13 : imprimante partie chez un autre client), 14 : ligne de client, 15 : lignes d'un collègue.
foreach ([[11, 7, 100, 1], [12, 7, 200, 1], [13, 7, 900, 1], [14, 7, 0, 1], [15, 8, 200, 1]] as [$id, $user, $printer, $entity]) {
    $DB->insert('glpi_plugin_printgestion_billing_view', ['id' => $id, 'users_id' => $user, 'printers_id' => $printer, 'entities_id' => $entity]);
}

echo "── Droits et clic droit ──\n";
$menu  = static fn(string $type): array => array_column($C::getItems($type), null, 'key');
$ids   = static fn(string $type): array => array_column((new $type())->rawSearchOptions(), 'id');
$page(['printer' => READ] + $FULL);
$check('sans « Lire les notes » : ni entrée, ni action, ni colonne, ni lecture',
    [isset($menu($A)['notes']), isset($menu($B)['notes']), array_key_exists("$A:pg_note", (new $A())->getSpecificMassiveActions()), in_array('21', $ids($A), true), in_array('15', $ids($B), true), $N::lastNotes($A), $N::getTabURL(100), $DB->log],
    [false, false, false, false, false, [], '', []]);
$page($READER);
$check('lecture seule : un lien vers l\'onglet Notes, pas d\'action',
    [$menu($A)['notes']['kind'], $menu($A)['notes']['field'], $menu($A)['notes']['label'], array_key_exists("$A:pg_note", (new $A())->getSpecificMassiveActions()), $N::getTabURL(100)],
    ['link', 'notes_url', 'Notes de l\'imprimante', false, '/front/printer.form.php?id=100&forcetab=Notepad%241']);
$page($FULL);
$keys = array_keys($menu($A));
$check('Alertes toner : la fenêtre, juste après « Ouvrir la demande d\'envoi en cours », au premier niveau',
    [$menu($A)['notes']['kind'], $menu($A)['notes']['action'], $menu($A)['notes']['group'], $keys[array_search('notes', $keys, true) - 1]], ['native', "$A:pg_note", '', 'open-demande']);
$check('Facturation : la même fenêtre, action proposée', [$menu($B)['notes']['action'], array_key_exists("$B:pg_note", (new $B())->getSpecificMassiveActions())], ["$B:pg_note", true]);
$_SESSION['plugin_printgestion_billing_view'] = 'client';
$check('Facturation par client : pas d\'action', array_key_exists("$B:pg_note", (new $B())->getSpecificMassiveActions()), false);
$_SESSION['plugin_printgestion_billing_view'] = 'printer';
$check('numéros de colonnes : 21 dans Alertes toner, 15 dans la Facturation, une fois chacun', [array_count_values($ids($A))['21'] ?? 0, array_count_values($ids($B))['15'] ?? 0], [1, 1]);

echo "── Fenêtre ──\n";
$check('aucune note, aucune commande, aucun changement', $has($form($A, [1]), 'ACCUEIL', 'Toner noir', 'Dernière commande : aucune dans GLPI', 'Dernier changement de cartouche : aucun constaté', 'Aucune note pour cette imprimante.', 'Ajouter la note'), []);
for ($i = 1; $i <= 7; $i++) {
    $note(100, "2026-11-0$i 09:00:00", "<p>note $i</p>" . ($i === 6 ? '<script>alert(1)</script>' : ''), $i % 2 ? 7 : 8);
}
$note(100, '2026-12-20 09:00:00', '<p>note d\'un autre objet</p>', 7, 'Computer');
foreach ([['shipped', '2026-11-12 08:00:00', null, 1, 'tonerblack'], ['installed', '2026-08-01 08:00:00', '2026-08-20 00:00:00', 1, 'tonerblack'],
    ['cancelled', '2026-12-01 08:00:00', null, 1, 'tonerblack'], ['shipped', '2026-12-10 08:00:00', null, 2, 'tonerblack']] as [$statut, $date, $installed, $entity, $toner]) {
    $DB->insert('glpi_plugin_printgestion_expeditions', ['printers_id' => 100, 'toner_property' => $toner, 'entities_id' => $entity, 'statut' => $statut, 'date_alert' => $date, 'date_installed' => $installed]);
}
foreach ([['tonerblack', 1, '2026-10-02 00:00:00', 1], ['tonerblack', 0, '2026-12-22 00:00:00', 1], ['tonerblack', 1, '2026-12-21 00:00:00', 2]] as [$toner, $detected, $date, $entity]) {
    $DB->insert('glpi_plugin_printgestion_cartridge_history', ['printers_id' => 100, 'toner_property' => $toner, 'entities_id' => $entity, 'is_detected' => $detected, 'date_install' => $date]);
}
$html = $form($A, [1]);
$check('dernière commande (ni annulée, ni celle d\'un autre client) et dernier changement constaté', $has($html, 'Dernière commande : 12/11/2026 (Expédiée)', 'Dernier changement de cartouche : 02/10/2026'), []);
preg_match_all('/note (\d)/', $html, $m);
$check('les cinq dernières notes, la plus récente d\'abord, nettoyées', [$m[1], str_contains($html, '<script'), $has($html, '07/11/2026 09:00 — Dupont Alice', '06/11/2026 09:00 — Martin Bruno', 'Toutes les notes de l&#039;imprimante')], [['7', '6', '5', '4', '3'], false, []]);
$check('deux toners d\'une imprimante : une ligne chacun, les notes une fois', [substr_count($form($A, [1, 2]), 'Dernière commande'), substr_count($form($A, [1, 2]), 'note 7')], [2, 1]);
$check('Facturation : les notes, sans toner', [$has($form($B, [11]), 'note 7', 'ACCUEIL'), str_contains($form($B, [11]), 'Dernière commande')], [[], false]);
$several = $form($A, [1, 3, 9]);
$check('plusieurs imprimantes : le champ seul, celle d\'un autre client pas comptée', [$has($several, 'chacune des 2 imprimantes', 'Ajouter la note'), str_contains($several, 'note 7')], [[], false]);
$check('imprimante d\'un autre client seule : ni note ni champ', [str_contains($form($A, [9]), 'textarea'), str_contains($form($B, [13]), 'textarea')], [false, false]);

echo "── Ajouter la note ──\n";
$add = static function (string $type, array $ids, string $text) use ($page, $FULL): MassiveAction {
    Notepad::$added = [];
    $ma = new MassiveAction($type, $ids, ['pg_note' => $text]);
    $type::processMassiveActionsForOneItemtype($ma, new $type(), array_combine($ids, $ids));
    return $ma;
};
$ma = $add($A, [1, 2, 3, 9], "Client rappelé <b>\nlivrer lundi");
$check('trois lignes de deux imprimantes : deux notes', [array_column(Notepad::$added, 'items_id'), $ma->messages], [[100, 200], ['Note ajoutée à 2 imprimantes.']]);
$check('texte échappé, retour à la ligne gardé', Notepad::$added[0]['content'], "<p>Client rappelé &lt;b&gt;<br>\nlivrer lundi</p>");
$check('réussites comptées d\'un seul coup et en premier, puis la ligne d\'un autre client', $ma->calls, [[[1, 2, 3], MassiveAction::ACTION_OK], [[9], MassiveAction::ACTION_NORIGHT]]);
$ma = $add($A, [1], " \n ");
$check('note vide : rien d\'écrit, dit à l\'écran', [Notepad::$added, $ma->calls, $ma->messages], [[], [[[1], MassiveAction::ACTION_KO]], ['Note vide : rien n&#039;a été ajouté.']]);
$ma = $add($B, [11, 13, 14, 15], 'Compteur vérifié');
$check('Facturation : ni autre client, ni ligne de client, ni ligne d\'un collègue', [array_column(Notepad::$added, 'items_id'), $ma->calls], [[100], [[[11], MassiveAction::ACTION_OK], [[13, 14, 15], MassiveAction::ACTION_NORIGHT]]]);
$page($READER);
$ma = $add($A, [1], 'sans le droit');
$check('lecture seule : refusé par le serveur', [Notepad::$added, $ma->calls], [[], [[[1], MassiveAction::ACTION_NORIGHT]]]);

echo "── Colonne « Dernière note » ──\n";
$DB->db->exec('DELETE FROM glpi_notepads');
$long = str_repeat('mot ', 30) . 'fin & "guillemets"';
$note(100, '2026-12-01 09:00:00', '<p>ancienne, modifiée ce matin</p>', 8);
$note(100, '2026-11-01 09:00:00', '<p>plus récente mais jamais retouchée</p>');
$note(200, '2026-12-02 09:00:00', '<p>première</p>');
$note(200, '2026-12-02 09:00:00', '<p>' . htmlspecialchars($long, ENT_QUOTES) . '</p><p>&lt;img src=x&gt;</p>');
$note(900, '2026-12-23 09:00:00', '<p>secret d\'un autre client</p>');
$page($FULL);
$cell = static fn(string $type, int $printer): string => $type::getSpecificValueToDisplay('printers_id', ['printers_id' => $printer]);
$check('la dernière écrite ou modifiée, avec son auteur', $has($cell($A, 100), '01/12/2026 — Martin Bruno', 'ancienne, modifiée ce matin'), []);
$check('à la même seconde, la dernière créée ; texte complet en bulle, début seul dans la cellule, tout échappé',
    [$has($cell($A, 200), 'fin &amp; &quot;guillemets&quot;', '&lt;img src=x&gt;', '…</span>'), str_contains($cell($A, 200), '<img'), substr_count($cell($A, 200), 'guillemets')], [[], false, 1]);
$check('sans note : un tiret, jamais le numéro de l\'imprimante', [$cell($A, 300), $cell($A, 900)], ["<span class='text-muted'>—</span>", "<span class='text-muted'>—</span>"]);
$check('une requête pour toute la page', $DB->log, ['glpi_notepads AS n']);
$check('imprimantes d\'un autre client jamais lues, même facturées ce mois-ci', [array_keys($N::lastNotes($A)), array_keys($N::lastNotes($B))], [[200, 100], [200, 100]]);
Search::$output_type = Search::CSV_OUTPUT;
$check('export : du texte simple', [$cell($A, 100), $cell($B, 300)], ['01/12/2026 — Martin Bruno : ancienne, modifiée ce matin', '—']);

echo "── Colonnes montrées, message du transfert ──\n";
DisplayPreference::$columns = ['2', '4', '5', '3', '6', '11'];
$page($FULL);
$check('une note : les colonnes de l\'utilisateur, dans l\'ordre, puis « Dernière note »', [$A::getShownColumns(), DisplayPreference::$asked], [[2, 4, 5, 3, 6, 11, 21], [$A, 7, 'central']]);
$DB->db->exec("UPDATE glpi_plugin_printgestion_alertview SET transfer_info = 'à la planification le 22/12/2026 par Dupont' WHERE id IN (9)");
$check('transfert d\'un autre client : rien de changé', $A::getShownColumns(), [2, 4, 5, 3, 6, 11, 21]);
$DB->db->exec("UPDATE glpi_plugin_printgestion_alertview SET transfer_info = 'à la planification le 22/12/2026 par Dupont' WHERE id IN (1, 2)");
$check('un transfert visible : « Transférée » aussi', $A::getShownColumns(), [2, 4, 5, 3, 6, 11, 18, 21]);
DisplayPreference::$columns = ['2', '21', '4'];
$check('colonne déjà choisie par l\'utilisateur : à sa place', $A::getShownColumns(), [2, 21, 4, 18]);
$page(['printer' => READ] + $FULL);
$check('sans « Lire les notes » : le transfert seul', $A::getShownColumns(), [2, 21, 4, 18]);
$DB->db->exec('DELETE FROM glpi_notepads; UPDATE glpi_plugin_printgestion_alertview SET transfer_info = NULL');
$page($FULL);
$check('rien à montrer : GLPI lit les préférences lui-même', $A::getShownColumns(), []);
foreach ([[100, 'tonerblack', 'ancien message', '-3 days'], [100, 'tonerblack', 'Prévenir <l\'accueil>', '-1 day'], [100, 'tonercyan', 'message d\'avant', '-3 days'], [100, 'tonercyan', '', '-1 day']] as [$printer, $toner, $comment, $ago]) {
    $DB->insert('glpi_plugin_printgestion_alerttransfers', ['printers_id' => $printer, 'toner_property' => $toner, 'comment' => $comment, 'date_creation' => date('Y-m-d H:i:s', strtotime($ago))]);
}
$page($FULL);
$transfer = static fn(string $toner): string => $A::getSpecificValueToDisplay('transfer_info', ['transfer_info' => 'à <la> planification', 'printers_id' => '100', 'toner_property' => $toner]);
$check('le message du dernier transfert en bulle, échappé ; sans message, pas celui d\'avant', [$transfer('tonerblack'), $transfer('tonercyan'), $DB->log],
    ['à &lt;la&gt; planification[Prévenir &lt;l&#039;accueil&gt;]', 'à &lt;la&gt; planification', ['glpi_plugin_printgestion_alerttransfers AS t']]);
Search::$output_type = Search::CSV_OUTPUT;
$check('export : la trace seule, comme avant', $transfer('tonerblack'), 'à &lt;la&gt; planification');

echo "── Clic droit de la Facturation ──\n";
$page($FULL);
$context = $C::getContext($B, [11, 12, 13, 14, 15]);
$check('deux requêtes pour toute la page', $DB->log, ['glpi_plugin_printgestion_billing_view', 'glpi_printers']);
$check('imprimante d\'un autre client et ligne de client : aucune adresse ; ligne d\'un collègue absente',
    array_map(static fn(array $row): array => [$row['has_printer'], $row['notes_url'] !== '', $row['printer_url'] !== ''], $context),
    [11 => [true, true, true], 12 => [true, true, true], 13 => [false, false, false], 14 => [false, false, false]]);

echo $failures === 0 ? "Tous les tests passent.\n" : "$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
