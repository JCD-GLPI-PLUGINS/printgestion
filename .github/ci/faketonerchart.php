<?php
/**
 * Ce que lit le graphique des cartouches (PluginPrintgestionTonerchart::getData()), simulé pour test_tonerchart.php et
 * test_historique.php : les relevés gardés, l'inventaire de GLPI, les poses et les envois, et le widget natif, qui garde
 * ici ce qu'on lui demande de tracer.
 */
class ChartDB {
    /** Séries reçues par le widget natif. */
    public static array $drawn = [];
    public static int $writes  = 0;
    /** Entités de l'utilisateur. */
    public static array $entities = [1];
    public array $tables          = [];

    /**
     * @param array $readings  [[propriété, niveau, jour]], du plus ancien au plus récent
     * @param array $inventory propriété => [valeur brute, date de la valeur]
     * @param array $installs  [[propriété, date, niveau, entité]] : poses détectées
     * @param array $orders    lignes d'expéditions
     */
    public static function reset(array $readings, array $inventory, array $installs = [], array $orders = []): void {
        global $DB;
        $DB         = new self();
        $DB->tables = [
            'readings'                     => array_map(static fn(array $r): array => ['printers_id' => 1, 'property_name' => $r[0], 'level_percent' => $r[1], 'reading_date' => $r[2] . ' 00:00:00'], $readings),
            'glpi_printers_cartridgeinfos' => array_map(static fn(string $property, array $v): array => ['printers_id' => 1, 'property' => $property, 'value' => $v[0], 'date_mod' => $v[1]], array_keys($inventory), $inventory),
            'glpi_printers'                => [['id' => 1, 'manufacturers_id' => 0]],
            'history'                      => array_map(static fn(array $i): array => ['printers_id' => 1, 'toner_property' => $i[0], 'date_install' => $i[1], 'level_at_install' => $i[2], 'is_detected' => 1, 'entities_id' => $i[3] ?? 1], $installs),
            'expeditions'                  => array_map(static fn(array $o): array => $o + ['printers_id' => 1, 'toner_property' => 'tonerblack', 'statut' => 'installed', 'date_alert' => null, 'date_installed' => null, 'level_at_alert' => null, 'entities_id' => 1], $orders),
        ];
        self::$drawn = [];
        PluginPrintgestionSnmpadapter::resetCache();
    }
    public function request(array $criteria): ArrayIterator {
        $rows = array_values(array_filter(
            $this->tables[explode(' AS ', $criteria['FROM'])[0]] ?? [],
            static fn(array $row): bool => self::matches($row, $criteria['WHERE'] ?? [])
        ));
        // Une date la plus récente par imprimante et toner (Alert::loadInstalls()).
        if (isset($criteria['GROUPBY']) && preg_match('/MAX\(`(\w+)`\)/', (string) end($criteria['SELECT'])->value, $m)) {
            $groups = [];
            foreach ($rows as $row) {
                $key          = $row['printers_id'] . '|' . $row['toner_property'];
                $groups[$key] = ['last_date' => max($groups[$key]['last_date'] ?? '', $row[$m[1]])] + $row;
            }
            $rows = array_values($groups);
        }
        return new ArrayIterator($rows);
    }
    /** Critères simples (égalité, liste, « >= », NOT null) ; une colonne absente de la ligne simulée est ignorée. */
    private static function matches(array $row, array $where): bool {
        foreach ($where as $key => $value) {
            if ($key === 'NOT') {
                if (self::matches($row, $value)) { return false; }
                continue;
            }
            $field = substr((string) strrchr('.' . $key, '.'), 1);
            if (!array_key_exists($field, $row)) { continue; }
            $ok = match (true) {
                is_array($value) && ($value[0] ?? '') === '>=' => $row[$field] >= $value[1],
                is_array($value)                               => in_array($row[$field], $value),
                default                                        => $row[$field] == $value,
            };
            if (!$ok) { return false; }
        }
        return true;
    }
    public function fieldExists(string $table, string $field): bool { return $this->tableExists($table); }
    public function tableExists(string $table): bool { return isset($this->tables[$table]); }
    public function __call(string $method, array $arguments) { self::$writes++; }
}
class Printer {
    public array $fields;
    public function __construct(string $last_inventory) { $this->fields = ['id' => 1, 'last_inventory_update' => $last_inventory]; }
    public function getID() { return 1; }
}
class CommonDBTM {}
class PluginPrintgestionConfig {
    /** Réglages de la partie toner posés par le test (1 sinon). */
    public static array $toner = [];
    public array $fields = ['detection_delta' => 20];
    static function getInstance() { return new self(); }
    static function getTonerSetting(string $field): int { return self::$toner[$field] ?? 1; }
}
class PluginPrintgestionTonerreading { const FROZEN_PERCENT_STEPS = 3; static function getTable() { return 'readings'; } static function latestCounters($ids = null) { return []; } }
class PluginPrintgestionCartridgehistory { static function getTable() { return 'history'; } }
class PluginPrintgestionExpedition { const STATUS_INSTALLED = 'installed'; const ACTIVE_STATUSES = ['pending', 'shipped', 'transit', 'delivered']; static function getTable() { return 'expeditions'; } }
class PluginPrintgestionSnmprule { const ACTION_IGNORE = 'ignore'; const ACTION_INVERT = 'invert'; static function getTable() { return 'rules'; } }
class PluginPrintgestionSnmpmapping {
    static function resolveForPrinter(int $printers_id, string $property): array { return ['toner_color' => substr($property, 5)]; }
    static function resolveCartridgeItemForSnmp(int $printers_id, string $property): int { return 0; }
    static function detectColor(string $text): string { return preg_match('/black|cyan|magenta|yellow/', $text, $m) ? $m[0] : 'other'; }
    static function preloadResolutions(array $pairs): void {}
}
class CartridgeItem { static function getIcon() { return 'ti ti-droplet'; } }
class Toolbox { static function slugify($text) { return $text; } }
function __($text, $domain = '') { return $text; }
function getEntitiesRestrictCriteria($table = '', $field = '', $value = '', $is_recursive = false) { return [$table . '.entities_id' => ChartDB::$entities]; }
eval('namespace Glpi\DBAL; class QueryExpression { public function __construct(public string $value) {} }');
eval('namespace Glpi\Inventory\Asset; class Cartridge { public function __construct($item) {} public function knownTags() { return []; } }');
eval('namespace Glpi\Dashboard; class Widget { static function multipleAreas(array $params) { \ChartDB::$drawn = $params["data"]["series"]; return "<div></div>"; } }');
