<?php
/**
 * Fichiers d'installation, liens et codes par mail sur la base simulée (fakeglpi.php) : ce que partagent
 * test_installkeys.php et test_installlink.php.
 *
 * La base suit ici le vrai schéma, lu dans schema.class.php : une colonne inconnue lève une erreur, les valeurs par
 * défaut sont posées, et les empreintes sont uniques. Données fictives : CABINETDEMO (5), MAIRIEEXEMPLE (9).
 */
require __DIR__ . '/fakeglpi.php';
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('INFO', 0);
define('ERROR', 2);

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
// Sous Windows, Git peut écrire les fichiers en CRLF.
define('REAL_SCHEMA', str_replace("\r\n", "\n", (string) file_get_contents($inc . '/schema.class.php')));

class SchemaDB extends FakeDB {
    const KEYS  = 'glpi_plugin_printgestion_installkeys';
    const LINKS = 'glpi_plugin_printgestion_installlinks';
    const CONFIGS = 'glpi_plugin_printgestion_configs';

    /** Avant chaque écriture d'un lien ou d'une clé : ce qu'une demande simultanée fait au même moment. */
    public ?Closure $race = null;

    /** Colonnes d'une table du plugin et leurs valeurs par défaut, d'après son CREATE TABLE. */
    public static function columns(string $table): array {
        $sql = substr(REAL_SCHEMA, (int) strpos(REAL_SCHEMA, "CREATE TABLE `$table`"));
        $sql = substr($sql, 0, (int) strpos($sql, 'PRIMARY KEY'));
        preg_match_all('/^\s+`(\w+)` .*?(?:DEFAULT (NULL|\\\\\'\\\\\'|-?\d+))?,$/m', $sql, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $column) {
            $out[$column[1]] = match ($column[2] ?? '') { 'NULL' => null, '' => null, "\\'\\'" => '', default => (int) $column[2] };
        }
        return $out;
    }

    /** Colonne ajoutée par « Mettre à jour » à une table déjà installée. */
    public static function ensureColumn(string $table, string $column, string $definition): void {
        global $DB;

        $DB->tables[$table] = array_map(static fn(array $row): array => $row + [$column => null], $DB->tables[$table]);
    }

    /** Configuration : les colonnes de la base installée, qui peut être plus ancienne que le fichier. */
    private function checked(string $table, array $row): array {
        $unknown = array_diff_key($row, $table === self::CONFIGS ? $this->tables[$table][0] : self::columns($table));
        if ($unknown !== []) {
            throw new RuntimeException("Unknown column '" . implode("', '", array_keys($unknown)) . "' in $table");
        }
        return $row;
    }

    public function insert(string $table, array $row): bool {
        if ($table === self::KEYS || $table === self::LINKS) {
            unset($row['_no_message']);
            $row    = $this->checked($table, $row) + self::columns($table);
            $unique = $table === self::KEYS ? 'key_hash' : 'token_hash';
            if (in_array($row[$unique], array_column($this->tables[$table], $unique), true)) {
                throw new RuntimeException("(1062) Duplicate entry for key '$unique' in $table");
            }
        }
        return parent::insert($table, $row);
    }

    public function update(string $table, array $data, array $where): bool {
        if ($table === self::CONFIGS) {
            $this->checked($table, $data);
        }
        if ($table === self::KEYS || $table === self::LINKS) {
            $this->checked($table, $data);
            if ($this->race !== null) {
                $race       = $this->race;
                $this->race = null;
                $race();
            }
        }
        return parent::update($table, $data, $where);
    }
}

class Config {
    public static array $values = [];
    static function getTable() { return 'glpi_configs'; }
    static function getConfigurationValues($context, array $names = []) { return array_intersect_key(self::$values, array_flip($names)); }
    static function setConfigurationValues($context, array $values = []) { self::$values = $values + self::$values; }
    static function deleteConfigurationValues($context, array $names = []) { self::$values = array_diff_key(self::$values, array_flip($names)); }
}
/** Clé de sécurité de GLPI. */
class GLPIKey { public static ?string $key = 'cle-du-serveur-de-test'; function get(): ?string { return self::$key; } }
class Entity extends CommonDBTM {
    static function getTable($classname = null) { return 'glpi_entities'; }
    static function getFormURLWithID($id = 0, $full = true) { return '/front/entity.form.php?id=' . $id; }
}
class Log {
    const HISTORY_LOG_SIMPLE_MESSAGE = 12;
    public static array $lines = [];
    static function history($items_id, $itemtype, $changes, $itemtype_link = '', $linked_action = 0) { self::$lines[] = $items_id . ' ' . $changes[2]; }
}
class NotificationTarget extends CommonDBTM {
    const EXTERNAL_USER = 2;
    public $data             = [];
    public $tag_descriptions = [];
    public array $targets    = [];
    function addTarget($target = '', $label = '', $type = 1) { $this->targets[$target] = $label; }
    function addTagToList($options = []) { $this->tag_descriptions[$options['tag']] = $options['label']; }
}
class Notification extends CommonDBTM { const USER_TYPE = 1; const GLOBAL_ADMINISTRATOR = 1; const ENTITY_ADMINISTRATOR = 11; public static bool $may = true; static function canUpdate(): bool { return self::$may; } }
class NotificationTemplate extends CommonDBTM { static function canView(): bool { return true; } }
class NotificationTemplateTranslation extends CommonDBTM { static function getTable($classname = null) { return 'glpi_notificationtemplatetranslations'; } }
class Notification_NotificationTemplate extends CommonDBTM {
    const MODE_MAIL = 'mailing';
    static function getTable($classname = null) { return 'glpi_notifications_notificationtemplates'; }
}
class DBConnection { static function getDefaultPrimaryKeySignOption(): string { return 'unsigned'; } }
class NotificationSetting { const ATTACH_NO_DOCUMENT = 0; const ATTACH_ALL_DOCUMENTS = 1; }
class PluginPrintgestionNotificationTargetPurchaseorder { const AUTHOR = 7320; }
class Plugin {
    public function isInstalled($name) { return true; }
    public function isActivated($name) { return true; }
}
class PluginPrintgestionUi { static function hint(string $text): string { return $text === '' ? '' : '[?' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . ']'; }
    static function modalButton(string $label, string $title, string $html, array $options = []): string { return "[$label]" . $html; }
    static function statusRow(string $level, string $text, string $action_html = '', bool $admin = false): string { return "<$level>" . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . $action_html . "</$level>\n"; }
}
class PluginPrintgestionAgentreport { static function ensureStore(): void {} }
// Habillage de la page du client par GLPI : ici, son titre et son corps seulement.
class FakeTemplateRenderer {
    static function getInstance(): self { return new self(); }
    function render(string $template, array $variables = []): string { return '<h1>' . htmlspecialchars($variables['title'], ENT_QUOTES, 'UTF-8') . '</h1>' . $variables['body']; }
}
class_alias('FakeTemplateRenderer', 'Glpi\\Application\\View\\TemplateRenderer');
// Mails : la vraie classe (circuits, balises, notifications posées par « Mettre à jour »), sauf l'envoi, simulé.
eval('?>' . str_replace(['class PluginPrintgestionNotify {', 'PluginPrintgestionSchema::ensureColumn('], ['class RealNotify {', 'SchemaDB::ensureColumn('], (string) file_get_contents($inc . '/notify.class.php')));
class PluginPrintgestionNotify extends RealNotify {
    public static bool $active = true;
    public static bool $works = true;
    public static array $sent = [];
    /** Ce que répond le serveur mail quand l'envoi rate ; « %s » : le lien envoyé, cité dans la réponse. */
    public static string $error = 'serveur mail injoignable';
    /** Serveur mail muet : la requête est arrêtée pendant l'envoi. */
    public static bool $hangs = false;
    static function isActive(string $itemtype, string $event): bool { return self::$active; }
    static function raise(CommonDBTM $item, string $event, array $options = []): array {
        self::$sent[] = ['id' => $item->getID(), 'event' => $event] + $options;
        // File d'attente de GLPI 11 : le corps y est en clair, et reste une fois le mail parti. Un mail raté en est retiré.
        if (self::$works || self::$hangs) {
            $body = 'Bonjour, ' . ($options['link'] ?? $options['code'] ?? '');
            $GLOBALS['DB']->insert('glpi_queuednotifications', ['itemtype' => $item::class, 'items_id' => $item->getID(), 'event' => $event,
                'sent_time' => self::$hangs ? null : date('Y-m-d H:i:s'), 'body_text' => $body, 'body_html' => $body]);
        }
        if (self::$hangs) {
            throw new Error('Maximum execution time exceeded');
        }
        return ['ok' => self::$works, 'error' => self::$works ? '' : str_replace('%s', (string) ($options['link'] ?? ''), self::$error)];
    }
}
class PluginPrintgestionAgentdeploy {
    const PLATFORM_ASSETS = ['windows' => ['windows'], 'linux' => ['linux'], 'macos' => ['macos-arm64', 'macos-x86_64']];
    public static string $version = '1.20';
    /** Systèmes bloqués pour toutes les entités, en plus d'un TAG vide. */
    public static array $blocked = [];
    /** Installeur présent mais modifié sur le disque : vu seulement à la vérification complète. */
    public static bool $altered = false;
    public static array $built = [];
    static function getTagOwners(string $tag, int $except): array {
        return array_column(array_filter($GLOBALS['DB']->tables['glpi_entities'], static fn(array $e): bool => strcasecmp((string) $e['tag'], $tag) === 0 && $e['id'] !== $except), 'completename', 'id');
    }
    static function getServerUrl(): array { return ['url' => 'https://glpi.exemple.test/', 'error' => '']; }
    static function getPlatforms(): array { return ['windows' => 'Windows', 'linux' => 'Linux', 'macos' => 'macOS']; }
    static function getVisitorPlatform(): string { return str_contains((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 'Macintosh') ? 'macos' : 'windows'; }
    static function getPackageBlockers(Entity $entity, string $platform = 'windows'): array {
        return array_merge((string) $entity->fields['tag'] === '' ? ['TAG de l\'entité vide.'] : [], in_array($platform, self::$blocked, true) ? ["$platform bloqué."] : []);
    }
    static function getCachedInstaller(bool $verify = false, string $asset = 'windows'): ?array {
        return $verify && self::$altered ? null : ['version' => self::$version, 'sha256' => hash('sha256', $asset . self::$version), 'path' => __FILE__];
    }
    private static function build(string $platform, Entity $entity, ?array $link): array {
        self::$built[] = [$platform, $link];
        return ['ok' => true, 'errors' => [], 'content' => 'fichier ' . $platform, 'filename' => 'installer-' . $platform, 'version' => self::$version, 'tag' => 'X', 'expires' => ''];
    }
    static function buildWindowsSingleFile(Entity $entity, ?array $link = null): array { return self::build('windows', $entity, $link); }
    static function buildLinuxSingleFile(Entity $entity, ?array $link = null): array { return self::build('linux', $entity, $link); }
    static function buildMacosSingleFile(Entity $entity, ?array $link = null): array { return self::build('macos', $entity, $link); }
}
// Réponses HTTP des pages jouées telles quelles (front/agentpull.php, front/installlink.php).
eval('namespace Symfony\Component\HttpFoundation;
    class Response { public function __construct(public $content = "", public int $status = 200, public array $headers = []) {} }
    class StreamedResponse extends Response {}');
eval('namespace Glpi\Exception\Http; class NotFoundHttpException extends \Exception {}');

foreach (['raccordement', 'probekey', 'probemove', 'tagrename', 'purge', 'agenttoken', 'installlink'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

/** Joue une page du plugin et rend sa réponse, ou null pour un 404. */
function fake_page(string $page, array $get, array $post = [], string $method = 'GET') {
    $_GET                      = $get;
    $_POST                     = $post;
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REMOTE_ADDR']    = '192.0.2.10';
    try {
        return require dirname($GLOBALS['inc']) . '/front/' . $page;
    } catch (\Glpi\Exception\Http\NotFoundHttpException $e) {
        return null;
    }
}

function fake_install_reset(): void {
    global $DB, $CFG_GLPI;

    fake_reset();
    $DB = new SchemaDB();
    $DB->tables = [
        'glpi_entities'  => [
            ['id' => 5, 'name' => 'CABINETDEMO', 'completename' => 'Racine > Clients > CABINETDEMO', 'tag' => 'CABINETDEMO'],
            ['id' => 9, 'name' => 'MAIRIEEXEMPLE', 'completename' => 'Racine > Clients > MAIRIEEXEMPLE', 'tag' => 'MAIRIEEXEMPLE'],
            ['id' => 99, 'name' => 'HORSPORTEE', 'completename' => 'Racine > HORSPORTEE', 'tag' => 'HORSPORTEE'],
        ],
        SchemaDB::KEYS  => [],
        SchemaDB::LINKS => [],
        'glpi_configs'  => [],
        'glpi_queuednotifications' => [],
        'glpi_plugin_printgestion_tagrenames' => [],
    ];
    $_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
    unset($_SESSION['plugin_printgestion_installlinks'], $_SERVER['HTTP_USER_AGENT']);
    $CFG_GLPI = ['url_base' => 'https://glpi.exemple.test', 'use_notifications' => 1, 'notifications_mailing' => 1];
    Config::$values = [];
    Log::$lines     = [];
    PluginPrintgestionNotify::$active       = true;
    PluginPrintgestionNotify::$works        = true;
    PluginPrintgestionNotify::$sent         = [];
    PluginPrintgestionNotify::$error        = 'serveur mail injoignable';
    PluginPrintgestionNotify::$hangs        = false;
    PluginPrintgestionAgentdeploy::$version = '1.20';
    PluginPrintgestionAgentdeploy::$blocked = [];
    PluginPrintgestionAgentdeploy::$altered = false;
    PluginPrintgestionAgentdeploy::$built   = [];
}

/** Une sonde de $source partie dans $target, à cet instant : l'état que laisse « Déplacer vers… ». $left : le TAG de la source est parti avec elle. */
function fake_departure(int $source, int $target, string $tag, int $time, int $agents_id = 12, bool $left = true): void {
    global $DB;
    $DB->tables['glpi_configs'][] = ['id' => $agents_id, 'context' => 'plugin:printgestion', 'name' => 'probe_move_' . $agents_id,
        'value' => json_encode(['agents_id' => $agents_id, 'source' => $source, 'target' => $target, 'tag' => ['value' => $tag, 'clear_source' => $left], 'finished' => date('Y-m-d H:i:s', $time)])];
}

/** Change des champs de toutes les lignes d'une table (le temps qui passe, un TAG renommé…). */
function fake_set(string $table, array $fields, array $where = []): void {
    global $DB;
    foreach ($DB->tables[$table] as $i => $row) {
        if (array_intersect_assoc($where, $row) === $where) {
            $DB->tables[$table][$i] = $fields + $row;
        }
    }
}
