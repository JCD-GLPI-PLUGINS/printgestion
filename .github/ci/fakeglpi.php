<?php
/**
 * GLPI simulé pour les tests sans base des demandes d'envoi et des expéditions (test_cancel.php, test_retours.php).
 *
 * Les classes du plugin testées sont chargées telles quelles ; autour d'elles, juste ce qu'elles touchent :
 *   - FakeDB : tables en mémoire, critères de GLPI (alias « l. », NOT, opérateurs, ORDER simple), transactions
 *     (annulation = retour à l'état du début) et les TROIS clés uniques du schéma qui portent les garanties
 *     anti-double-envoi : une ligne de demande ouverte par imprimante et toner, une demande proposée par client et
 *     site, un envoi en cours par imprimante et toner. Un doublon lève l'erreur que lèverait MariaDB ;
 *   - CommonDBTM : getFromDB, add, update (comme GLPI : seuls les champs changés sont écrits) ;
 *   - verrous (Guard) calculés sur ces tables : envoi en cours, demande en cours, plus des verrous « garde » ou
 *     « ticket » posés à la main par le test.
 *
 * Usage : require __DIR__ . '/fakeglpi.php'; fake_load_plugin($inc); puis fake_reset() avant chaque scénario.
 */
define('GLPI_ROOT', __DIR__);
define('READ', 1);
define('UPDATE', 2);
define('DAY_TIMESTAMP', 86400);
define('HOUR_TIMESTAMP', 3600);

function __($text, $domain = '') { return $text; }
// Comme GLPI sans traduction : zéro prend le pluriel (« 0 sondes ») ; en français, l'appelant passe max(1, nombre).
function _n($singular, $plural, $nb, $domain = '') { return $nb == 1 ? $singular : $plural; }
function getUserName($id) { return 'Technicien'; }
// Cloisonnement client : même règle que PluginPrintgestionSecurity ci-dessous (entité 99 = hors périmètre).
function getEntitiesRestrictCriteria($table = '', $field = '', $value = '', $is_recursive = false) { return [($table !== '' ? $table . '.' : '') . 'entities_id' => ['!=', 99]]; }
function countElementsInTable($table, $where = []) { global $DB; return count($DB->request(['FROM' => $table, 'WHERE' => $where])->rows()); }

eval('namespace Glpi\Search; interface DefaultSearchRequestInterface {}');
class QueryExpression { public function __construct(public string $expression) {} }

class FakeResult implements IteratorAggregate {
    public function __construct(private array $rows) {}
    public function current() { return $this->rows[0] ?? null; }
    public function rows(): array { return $this->rows; }
    public function getIterator(): Iterator { return new ArrayIterator($this->rows); }
}

class FakeDB {
    /**
     * Coupure simulée : à la n-ième écriture ($cut_at, 0 = jamais), 'erreur' (cette requête lève une erreur SQL, comme
     * DBmysql::doQuery(), les suivantes passent) ou 'perdue' (connexion perdue ou arrêt net : tout échoue jusqu'à revive()).
     */
    public int $cut_at      = 0;
    public string $cut_mode = 'erreur';
    public int $writes      = 0;
    private bool $lost      = false;

    private function query(bool $write = true): void {
        if ($write && !$this->lost && ++$this->writes === $this->cut_at) {
            $this->lost = $this->cut_mode === 'perdue';
            throw new RuntimeException('MySQL query error (coupure simulée)');
        }
        if ($this->lost) {
            throw new RuntimeException('MySQL server has gone away (coupure simulée)');
        }
    }

    /** Base de nouveau joignable : ce qui n'était pas validé est perdu, comme après une déconnexion. */
    public function revive(): void {
        if ($this->lost && $this->in_transaction) {
            $this->tables         = $this->snapshot;
            $this->in_transaction = false;
        }
        $this->lost   = false;
        $this->cut_at = 0;
    }

    public array $tables = [];
    private array $snapshot = [];
    private bool $in_transaction = false;
    private array $next_id = [];

    /** Clés uniques du schéma : table => [champs, condition de la colonne générée active_lock / proposal_lock, nom]. */
    private const UNIQUE = [
        'glpi_plugin_printgestion_demandelines' => [['printers_id', 'toner_property'], ['proposed', 'validated'], 'uniq_active_slot'],
        'glpi_plugin_printgestion_demandes'     => [['entities_id', 'locations_id'], ['proposed'], 'uniq_open_proposal'],
        'glpi_plugin_printgestion_expeditions'  => [['printers_id', 'toner_property'], ['pending', 'shipped', 'transit', 'delivered'], 'uniq_active_slot'],
    ];

    private static function field(string $key): string {
        $pos = strrpos($key, '.');
        return $pos === false ? $key : substr($key, $pos + 1);
    }

    /** « table AS alias » => [table, alias]. */
    private static function parseTable(string $def): array {
        return preg_match('/^(\S+)\s+AS\s+(\w+)$/i', trim($def), $m) ? [$m[1], $m[2]] : [trim($def), trim($def)];
    }

    /** Valeur d'un champ dans une ligne jointe [alias => ligne] : « a.champ », ou « champ » dans la table de base. */
    private static function value(array $combined, string $key, string $base) {
        $pos = strrpos($key, '.');
        if ($pos !== false) {
            return $combined[substr($key, 0, $pos)][substr($key, $pos + 1)] ?? null;
        }
        return $combined[$base][$key] ?? null;
    }

    /** Égalité de la base : la casse ne compte pas (collation unicode_ci des tables de GLPI). */
    private static function same($a, $b): bool {
        return $a == $b || (is_string($a) && is_string($b) && mb_strtolower($a) === mb_strtolower($b));
    }

    private static function matches(array $row, array $where, ?string $base = null): bool {
        if ($base === null) {
            $row  = ['_' => $row];
            $base = '_';
        }
        foreach ($where as $key => $value) {
            // Critères imbriqués sans nom ($criteria['WHERE'][] = [...]) : tous doivent être vrais.
            if (is_int($key) && is_array($value)) {
                if (!self::matches($row, $value, $base)) {
                    return false;
                }
                continue;
            }
            if ($key === 'NOT') {
                if (self::matches($row, $value, $base)) {
                    return false;
                }
                continue;
            }
            if ($key === 'OR') {
                $any = false;
                // Critères nommés (['a' => 1, 'b' => 2]) ou groupes sans nom ([['a' => 1], ['b' => 2]]).
                foreach ($value as $field => $sub) {
                    $any = $any || self::matches($row, is_int($field) ? (array) $sub : [$field => $sub], $base);
                }
                if (!$any) {
                    return false;
                }
                continue;
            }
            $actual = self::value($row, (string) $key, $base);
            // null : « IS NULL », comme DBmysqlIterator — une chaîne vide n'est pas « aucune valeur ».
            if ($value === null) {
                if ($actual !== null) {
                    return false;
                }
                continue;
            }
            if (is_array($value) && count($value) === 2 && array_is_list($value) && $value[0] === 'LIKE') {
                $like = '/^' . str_replace(['%', '_'], ['.*', '.'], preg_quote((string) $value[1], '/')) . '$/isu';
                if ($actual === null || preg_match($like, (string) $actual) !== 1) {
                    return false;
                }
                continue;
            }
            if (is_array($value) && count($value) === 2 && in_array($value[0], ['>', '>=', '<', '<=', '<>', '!='], true) && array_is_list($value)) {
                [$op, $operand] = $value;
                $ok = match ($op) {
                    '>' => $actual > $operand, '>=' => $actual >= $operand, '<' => $actual < $operand,
                    '<=' => $actual <= $operand, default => !self::same($actual, $operand),
                };
                if (!$ok) {
                    return false;
                }
            } elseif (array_filter((array) $value, static fn($one): bool => self::same($actual, $one)) === []) {
                return false;
            }
        }
        return true;
    }

    public function request(array $criteria): FakeResult {
        $this->query(false);
        [$from, $base] = self::parseTable((string) $criteria['FROM']);
        $combined      = array_map(static fn(array $r) => [$base => $r], $this->tables[$from] ?? []);
        foreach (['INNER JOIN', 'LEFT JOIN'] as $type) {
            foreach ((array) ($criteria[$type] ?? []) as $def => $spec) {
                [$table, $alias] = self::parseTable((string) $def);
                $on              = $spec['ON'];
                $new_key         = array_key_exists($alias, $on) ? $alias : $table;
                $other           = array_values(array_diff(array_keys($on), [$new_key]))[0];
                // Condition de plus : ['AND' => ['s.champ' => valeur, ou expression `a`.`champ`]].
                $extra           = $on[0]['AND'] ?? [];
                $next            = [];
                foreach ($combined as $row) {
                    $hits = array_filter($this->tables[$table] ?? [], static fn(array $j) => ($j[$on[$new_key]] ?? null) == ($row[$other][$on[$other]] ?? null) && ($row[$other] ?? null) !== null);
                    foreach ($extra as $key => $value) {
                        $wanted = is_object($value) ? self::value($row, str_replace('`', '', $value->expression), $base) : $value;
                        $hits   = array_filter($hits, static fn(array $j) => self::same($j[self::field($key)] ?? null, $wanted));
                    }
                    foreach ($hits as $hit) {
                        $next[] = $row + [$alias => $hit];
                    }
                    if (empty($hits) && $type === 'LEFT JOIN') {
                        $next[] = $row + [$alias => null];
                    }
                }
                $combined = $next;
            }
        }
        $combined = array_values(array_filter($combined, static fn(array $r) => self::matches($r, $criteria['WHERE'] ?? [], $base)));
        // Tri sur les lignes jointes, avant projection (un champ trié n'est pas forcément sélectionné).
        foreach (array_reverse((array) ($criteria['ORDER'] ?? [])) as $order) {
            if (preg_match('/^([\w.]+)(?:\s+(ASC|DESC))?$/i', (string) $order, $m)) {
                $f    = $m[1];
                $desc = strtoupper($m[2] ?? 'ASC') === 'DESC';
                usort($combined, static fn($a, $b) => $desc
                    ? (self::value($b, $f, $base) ?? 0) <=> (self::value($a, $f, $base) ?? 0)
                    : (self::value($a, $f, $base) ?? 0) <=> (self::value($b, $f, $base) ?? 0));
            }
        }
        // Agrégats : 'COUNT' / 'MAX' => « champ AS nom », sur tout ou par 'GROUPBY' (un champ simple par groupe).
        $select = (array) ($criteria['SELECT'] ?? []);
        if (isset($select['COUNT']) || isset($select['MAX'])) {
            $groups = [];
            foreach ($combined as $row) {
                $key            = array_map(static fn($f) => self::value($row, (string) $f, $base), (array) ($criteria['GROUPBY'] ?? []));
                $groups[json_encode($key)][] = $row;
            }
            if ($groups === [] && empty($criteria['GROUPBY'])) {
                $groups = [[]];
            }
            $rows = [];
            foreach ($groups as $group) {
                $out = [];
                foreach ($select as $fn => $expr) {
                    [$field, $name] = array_pad(preg_split('/\s+AS\s+/i', (string) $expr), 2, null);
                    $name ??= self::field($field);
                    $values = array_map(static fn(array $r) => self::value($r, $field, $base), $group);
                    $out[$name] = match ($fn) { 'COUNT' => count($values), 'MAX' => $values === [] ? null : max($values), default => $values[0] ?? null };
                }
                $rows[] = $out;
            }
            return new FakeResult($rows);
        }
        // Projection : « a.* », « a.champ AS nom », « champ » ; sans SELECT, la ligne de la table de base.
        $rows = [];
        foreach ($combined as $row) {
            if (empty($criteria['SELECT'])) {
                $rows[] = $row[$base];
                continue;
            }
            $out = [];
            foreach ((array) $criteria['SELECT'] as $expr) {
                if (!is_string($expr)) {
                    continue;
                }
                if (preg_match('/^(\w+)\.\*$/', $expr, $m)) {
                    $out += (array) ($row[$m[1]] ?? []);
                } elseif (preg_match('/^([\w.]+)\s+AS\s+(\w+)$/i', $expr, $m)) {
                    $out[$m[2]] = self::value($row, $m[1], $base);
                } else {
                    $out[self::field($expr)] = self::value($row, $expr, $base);
                }
            }
            $rows[] = $out;
        }
        if (!empty($criteria['DISTINCT'])) {
            $rows = array_values(array_unique($rows, SORT_REGULAR));
        }
        return new FakeResult(isset($criteria['LIMIT']) ? array_slice($rows, 0, (int) $criteria['LIMIT']) : $rows);
    }

    private function checkUnique(string $table): void {
        if (!isset(self::UNIQUE[$table])) {
            return;
        }
        [$fields, $active, $name] = self::UNIQUE[$table];
        $seen = [];
        foreach ($this->tables[$table] as $row) {
            if (!in_array($row['statut'] ?? null, $active, true)) {
                continue;
            }
            $key = implode('|', array_map(static fn($f) => (string) ($row[$f] ?? ''), $fields));
            if (isset($seen[$key])) {
                throw new RuntimeException("(1062) Duplicate entry '$key' for key '$name' in $table");
            }
            $seen[$key] = true;
        }
    }

    public function insert(string $table, array $row): bool {
        $this->query();
        $this->next_id[$table] ??= 1 + max([0, ...array_map(static fn($r) => (int) $r['id'], $this->tables[$table] ?? [])]);
        $row['id'] ??= $this->next_id[$table]++;
        $before                 = $this->tables[$table] ?? [];
        $this->tables[$table][] = $row;
        try {
            $this->checkUnique($table);
        } catch (RuntimeException $e) {
            $this->tables[$table] = $before;
            throw $e;
        }
        $this->last_id = (int) $row['id'];
        return true;
    }
    public int $last_id = 0;
    public static function quoteName(string $name): string { return '`' . str_replace('.', '`.`', $name) . '`'; }
    public function insertId(): int { return $this->last_id; }

    public function update(string $table, array $data, array $where): bool {
        $this->query();
        // DBmysql : la chaîne 'NULL' s'écrit NULL.
        $data   = array_map(static fn($v) => $v === 'NULL' ? null : $v, $data);
        $before = $this->tables[$table] ?? [];
        // Lignes réellement modifiées, comme MariaDB (getAffectedRows) : une réservation atomique se teste ainsi.
        $this->affected_rows = 0;
        foreach ($this->tables[$table] ?? [] as $i => $row) {
            if (self::matches($row, $where)) {
                $this->tables[$table][$i] = array_merge($row, $data);
                $this->affected_rows += $this->tables[$table][$i] != $row ? 1 : 0;
            }
        }
        try {
            $this->checkUnique($table);
        } catch (RuntimeException $e) {
            $this->tables[$table] = $before;
            throw $e;
        }
        return true;
    }

    public function delete(string $table, array $where): bool {
        $this->query();
        $before               = count($this->tables[$table] ?? []);
        $this->tables[$table] = array_values(array_filter($this->tables[$table] ?? [], static fn(array $r) => !self::matches($r, $where)));
        $this->affected_rows  = $before - count($this->tables[$table]);
        return true;
    }
    public function tableExists(string $table): bool { return isset($this->tables[$table]); }
    // Colonnes : celles du schéma, toutes présentes sur une table qui existe (ensureLate() les a posées).
    public function fieldExists(string $table, string $field, bool $usecache = true): bool { return isset($this->tables[$table]); }
    public int $affected_rows = 0;
    public function getAffectedRows(): int { return $this->affected_rows; }
    /** GLPI 11 : même chose, sous son ancien nom. */
    public function affectedRows(): int { return $this->affected_rows; }
    public function beginTransaction(): void {
        if ($this->in_transaction) {
            throw new LogicException('Transaction déjà ouverte (pas d\'imbrication dans GLPI).');
        }
        $this->in_transaction = true;
        $this->snapshot       = $this->tables;
    }
    public function commit(): void { $this->in_transaction = false; }
    public function rollBack(): void { $this->tables = $this->snapshot; $this->in_transaction = false; }
    public function row(string $table, int $id): ?array {
        foreach ($this->tables[$table] ?? [] as $row) {
            if ((int) $row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }
}

class CommonDBTM {
    public $fields = [];
    const TABLES = [
        'PluginPrintgestionDemande'     => 'glpi_plugin_printgestion_demandes',
        'PluginPrintgestionDemandeline' => 'glpi_plugin_printgestion_demandelines',
        'PluginPrintgestionRaccordement' => 'glpi_plugin_printgestion_raccordements',
        'PluginPrintgestionInstalllink'  => 'glpi_plugin_printgestion_installlinks',
    ];
    public static function getTable($classname = null) { return self::TABLES[$classname ?? static::class] ?? 'glpi_' . strtolower((string) ($classname ?? static::class)) . 's'; }
    public function getType() { return static::class; }
    public function getID() { return (int) ($this->fields['id'] ?? 0); }
    public function getFromDB($id) {
        global $DB;
        $row = $DB->row(static::getTable(), (int) $id);
        $this->fields = $row ?? [];
        return $row !== null;
    }
    public function add(array $input) {
        global $DB;
        $input += ['date_creation' => $_SESSION['glpi_currenttime'], 'date_mod' => $_SESSION['glpi_currenttime']];
        $DB->insert(static::getTable(), $input);
        $this->getFromDB($DB->insertId());
        return $DB->insertId();
    }
    public function update(array $input) {
        global $DB;
        $id = (int) $input['id'];
        if (!$this->getFromDB($id)) {
            return false;
        }
        // Comme GLPI : seuls les champs changés (comparaison sans typage) sont écrits.
        $changes = [];
        foreach ($input as $field => $value) {
            if ($field !== 'id' && (!array_key_exists($field, $this->fields) || $this->fields[$field] != $value)) {
                $changes[$field] = $value;
            }
        }
        if (!empty($changes)) {
            $DB->update(static::getTable(), $changes + ['date_mod' => $_SESSION['glpi_currenttime']], ['id' => $id]);
        }
        $this->getFromDB($id);
        return true;
    }
    public function delete(array $input, $force = false) { global $DB; return $DB->delete(static::getTable(), ['id' => (int) $input['id']]); }
    public function can($id, $right) { return $this->getFromDB($id) && Session::$can_update; }
    public function canUpdateItem() { return true; }
    function getSpecificMassiveActions($checkitem = null) { return []; }
    public function getForbiddenStandardMassiveAction() { return []; }
    static function showMassiveActionsSubForm(MassiveAction $ma) { return false; }
    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {}
}
class CommonDBChild extends CommonDBTM {}

class MassiveAction {
    const CLASS_ACTION_SEPARATOR = ':';
    const ACTION_OK = 'ok';
    const ACTION_KO = 'ko';
    const ACTION_NORIGHT = 'noright';
    public array $done = [];
    public array $messages = [];
    /** Objets choisis : itemtype => [id => id]. */
    public array $items = [];
    public function __construct(private string $action, private array $input) {}
    public function getItems() { return $this->items; }
    public function getAction() { return $this->action; }
    public function getInput() { return $this->input; }
    public function itemDone($itemtype, $id, $result) { foreach ((array) $id as $one) { $this->done[(int) $one] = $result; } }
    public function addMessage($message) { $this->messages[] = html_entity_decode($message, ENT_QUOTES, 'UTF-8'); }
}
class Session {
    public static bool $can_update = true;
    /** Droits refusés un par un : ['transfer', …]. */
    public static array $denied = [];
    static function haveRight($right, $value) { return self::$can_update && !in_array($right, self::$denied, true); }
    static function getCurrentTime() { return $_SESSION['glpi_currenttime']; }
    static function isMultiEntitiesMode() { return true; }
    static function getLoginUserID() { return 7; }
    /** Messages affichés à l'utilisateur, dans l'ordre. */
    public static array $messages = [];
    /** Gravité de chacun : INFO, WARNING ou ERROR. */
    public static array $levels = [];
    static function addMessageAfterRedirect($message, $check = false, $type = 0) { self::$messages[] = $message; self::$levels[] = $type; }
    // Même cloisonnement que getEntitiesRestrictCriteria() : entité 99 = hors périmètre.
    static function haveAccessToEntity($id, $is_recursive = false) { return (int) $id !== 99 && !in_array((int) $id, self::$inactive, true); }
    /** Entités du profil hors de l'entité active. */
    public static array $inactive = [];
}
/** Html::redirect() arrête la requête en levant une exception, comme GLPI (RedirectException). */
class FakeRedirect extends RuntimeException {}
class Html {
    static function redirect($url) { throw new FakeRedirect($url); }
    static function convDateTime($date) { return $date; }
    static function convDate($date) { return implode('/', array_reverse(explode('-', (string) $date))); }
    static function submit($label, $options = []) { return "<button>$label</button>"; }
    static function hidden($name, $options = []) {
        $value = $options['value'] ?? '';
        return is_array($value)
            ? implode('', array_map(static fn($k) => self::hidden($name . '[' . $k . ']', ['value' => $value[$k]]), array_keys($value)))
            : '<input type="hidden" name="' . $name . '" value="' . htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8') . '" />';
    }
    static function closeForm($display = true) { return ''; }
}
class Dropdown {
    /** Nom complet quand la table du test en porte un, sinon « table#id ». */
    static function getDropdownName($table, $id) {
        global $DB;
        return (string) (array_column($DB->tables[$table] ?? [], 'completename', 'id')[$id] ?? "$table#$id");
    }
}
class Location { static function getTable() { return 'glpi_locations'; } }
class PluginPrintgestionSchema {
    static function createIfMissing(string $table): void { global $DB; $DB->tables[$table] ??= []; }
    static function ensureEnumValue(string $table, string $column, string $value, string $definition): void {}
    /** Faux : colonnes ajoutées depuis la version installée pas encore posées. */
    static bool $late = true;
    static function ensureLate(bool $force = false): bool { return self::$late; }
    static function insertBulk(string $table, array $rows, int $chunk = 500): void { global $DB; foreach ($rows as $row) { $DB->insert($table, $row); } }
}
/**
 * Configuration : valeurs posées par le test dans $values, sinon les défauts du code — ceux de TONER_SETTINGS lus dans
 * le vrai config.class.php (jamais recopiés ici : un défaut changé là se teste tel quel).
 */
class PluginPrintgestionConfig {
    public static array $values = [];
    public array $fields = [];
    private static ?array $defaults = null;
    static function getInstance() { $c = new self(); $c->fields = self::$values; return $c; }
    static function isInstallReminderEnabled(): bool { return (int) (self::$values['install_reminder'] ?? 1) === 1; }
    static function isFeatureEnabled(string $feature): bool { return (int) (self::$values['enable_' . $feature] ?? 1) === 1; }
    static function getTonerSetting(string $field): int {
        if (self::$defaults === null) {
            $src = (string) file_get_contents($GLOBALS['FAKE_INC'] . '/config.class.php');
            $src = substr($src, (int) strpos($src, 'const TONER_SETTINGS'), 3000);
            preg_match_all("/'(\w+)'\s*=>\s*\[(\d+),\s*(\d+),\s*(\d+)\]/", substr($src, 0, (int) strpos($src, '];')), $m, PREG_SET_ORDER);
            self::$defaults = [];
            foreach ($m as [, $name, $default, $min, $max]) {
                self::$defaults[$name] = [(int) $default, (int) $min, (int) $max];
            }
        }
        [$default, $min, $max] = self::$defaults[$field];
        return array_key_exists($field, self::$values) ? max($min, min($max, (int) self::$values[$field])) : $default;
    }
}
class NotificationEvent {
    public static array $raised = [];
    /** Erreur de GLPI pendant l'émission. */
    public static ?Throwable $error = null;
    static function raiseEvent($event, $item) {
        if (self::$error !== null) { throw self::$error; }
        self::$raised[] = [$event, $item->getID()];
        return true;
    }
}

// ── Classes du plugin hors du sujet testé ────────────────────────────────────
class PluginPrintgestionLogger {
    public static array $errors = [];
    static function error($channel, $message, $e = null) { self::$errors[] = $message . ($e ? ' — ' . $e->getMessage() : ''); }
    /** Avertissements et informations, dans l'ordre : « warning agentpull … ». */
    public static array $lines = [];
    static function warning($channel, $message, $e = null) { self::$lines[] = "warning $channel $message"; }
    static function info($channel, $message) { self::$lines[] = "info $channel $message"; }
    static function duration(...$args) {}
    /** Verrous tenus ($locks) et verrous d'un autre utilisateur ($foreign) : GET_LOCK sans attente. */
    public static array $locks = [];
    public static array $foreign = [];
    static function lock(string $name): bool {
        if (in_array($name, self::$foreign, true)) { return false; }
        self::$locks[$name] = (self::$locks[$name] ?? 0) + 1;
        return true;
    }
    static function releaseLock(string $name): void {
        if (isset(self::$locks[$name]) && --self::$locks[$name] <= 0) { unset(self::$locks[$name]); }
    }
}
class PluginPrintgestionSecurity {
    static function canAccessRow(array $row): bool { return (int) ($row['entities_id'] ?? 0) !== 99; }
    static function canAccessPrinter(int $id): bool { global $DB; return (int) ($DB->row('glpi_printers', $id)['entities_id'] ?? 0) !== 99; }
    static function getAccessibleExpedition(int $id): ?array {
        global $DB;
        $row = $DB->row('glpi_plugin_printgestion_expeditions', $id);
        return is_array($row) && self::canAccessRow($row) ? $row : null;
    }
}
// Alertes, leur vue et les verrous simulés, sauf pour le test qui charge les vraies classes (test_remplacement.php).
if (!defined('FAKE_REAL_ALERTS')) {
class PluginPrintgestionAlert {
    const STATUS_OK = 'ok';
    const STATUS_WATCH = 'watch';
    const STATUS_CRITICAL = 'critical';
    const STATE_LOW = 'low';
    const STATE_EMPTY = 'empty';
    const ALERT_EARLY_INSTALL = 'early_install';
    /** Poses notées (Alert::onInstall()) : « imprimante|toner ». */
    public static array $installs = [];
    static function invalidateCache(): void {}
    static function onInstall(int $printers_id, string $property): void { self::$installs[] = $printers_id . '|' . $property; }
}
class PluginPrintgestionAlertview {
    public static array $rebuilt = [];
    static function getTable() { return 'glpi_plugin_printgestion_alertviews'; }
    static function rebuild(?array $printer_ids = null): int { self::$rebuilt = array_merge(self::$rebuilt, $printer_ids ?? []); return 0; }
}
}
// Résolution des cartouches simulée (référence 900), sauf pour le test qui charge la vraie classe (test_resolution.php).
if (!defined('FAKE_REAL_SNMP')) {
    class PluginPrintgestionSnmpmapping {
        static function resolveCartridge(int $pid, string $prop): array { return ['cartridgeitems_id' => 900]; }
        static function preloadResolutions(array $pairs): void {}
    }
}
class PluginPrintgestionContractrate { static function getConsumablesCoverage(int $pid): array { return ['under_contract' => false, 'contracts_id' => 0]; } }
class PluginPrintgestionDeliverylocation {
    static function getLocation(int $id): ?array { global $DB; return $id > 0 ? $DB->row('glpi_locations', $id) : null; }
    static function ancestors(string $table, int $id): array {
        $out = [];
        while (($row = self::getLocation($id)) !== null && (int) $row['locations_id'] > 0) {
            $id    = (int) $row['locations_id'];
            $out[] = $id;
        }
        return $out;
    }
    static function loadLocations(array $ids): void {}
    static function isWithin(int $id, int $ancestor): bool {
        return $id > 0 && $ancestor > 0 && ($id === $ancestor || in_array($ancestor, self::ancestors('glpi_locations', $id), true));
    }
}
/** Verrous : envoi en cours et demande en cours lus dans les tables ; garde et ticket posés par le test. */
if (!defined('FAKE_REAL_ALERTS')) {
class PluginPrintgestionGuard {
    const REASON_IN_PROGRESS = 'in_progress';
    const REASON_GUARD       = 'guard';
    const REASON_TICKET      = 'ticket';
    const REASON_DEMANDE     = 'demande';
    public static array $manual = [];
    static function evaluate(array $slots, array $options = []): array {
        global $DB;
        $out = [];
        foreach ($slots as $slot) {
            $key = (int) $slot['printers_id'] . '|' . (string) $slot['property'];
            $where = ['printers_id' => (int) $slot['printers_id'], 'toner_property' => (string) $slot['property']];
            $exp = $DB->request(['FROM' => 'glpi_plugin_printgestion_expeditions', 'WHERE' => $where + ['statut' => ['pending', 'shipped', 'transit', 'delivered']]])->current();
            $lines = array_filter(
                $DB->request(['FROM' => 'glpi_plugin_printgestion_demandelines', 'WHERE' => $where + ['statut' => ['proposed', 'validated']]])->rows(),
                static fn(array $l) => (int) $l['plugin_printgestion_demandes_id'] !== (int) ($options['exclude_demandes_id'] ?? 0)
            );
            if ($exp !== null) {
                $out[$key] = ['reason' => self::REASON_IN_PROGRESS, 'blocking' => true, 'message' => 'envoi #' . $exp['id'] . ' en cours'];
            } elseif (!empty($lines)) {
                $out[$key] = ['reason' => self::REASON_DEMANDE, 'blocking' => true, 'message' => 'demande d\'envoi en cours'];
            } elseif (isset(self::$manual[$key])) {
                $out[$key] = self::$manual[$key];
            }
        }
        return $out;
    }
    static function evaluateLive(array $slots, array $options = []): array { return self::evaluate($slots, $options); }
}
}

function fake_load_plugin(string $inc): void {
    $GLOBALS['FAKE_INC'] = $inc;
    foreach (['demandeline', 'demande', 'expedition', 'purchaseorder', 'delivery', 'prioritymute', 'priorityalert'] as $name) {
        require_once $inc . '/' . $name . '.class.php';
    }
}

/** Base de départ commune : un client (entité 1), un site (lieu 10) et son sous-lieu (11), deux imprimantes. */
function fake_reset(): void {
    global $DB;
    $DB = new FakeDB();
    $_SESSION['glpi_currenttime'] = '2026-11-07 10:00:00';
    Session::$messages = Session::$levels = [];
    $DB->tables = [
        'glpi_locations' => [
            ['id' => 10, 'locations_id' => 0, 'level' => 1, 'name' => 'Site'],
            ['id' => 11, 'locations_id' => 10, 'level' => 2, 'name' => 'Étage 1'],
        ],
        'glpi_printers' => [
            ['id' => 100, 'entities_id' => 1, 'locations_id' => 10, 'contact' => 'Accueil', 'contact_num' => '0102', 'is_deleted' => 0],
            ['id' => 200, 'entities_id' => 1, 'locations_id' => 10, 'contact' => '', 'contact_num' => '', 'is_deleted' => 0],
        ],
        'glpi_plugin_printgestion_expeditions'   => [],
        'glpi_plugin_printgestion_demandes'      => [],
        'glpi_plugin_printgestion_demandelines'  => [],
        'glpi_plugin_printgestion_alerts'        => [],
        'glpi_plugin_printgestion_purchaseorders' => [],
    ];
    Session::$can_update                  = true;
    Session::$denied                      = [];
    Session::$inactive                    = [];
    PluginPrintgestionLogger::$locks      = [];
    PluginPrintgestionLogger::$foreign    = [];
    PluginPrintgestionLogger::$errors     = [];
    PluginPrintgestionLogger::$lines      = [];
    NotificationEvent::$raised            = [];
    NotificationEvent::$error             = null;
    PluginPrintgestionConfig::$values     = [];
    if (!defined('FAKE_REAL_ALERTS')) {
        PluginPrintgestionGuard::$manual      = [];
        PluginPrintgestionAlertview::$rebuilt = [];
        PluginPrintgestionAlert::$installs    = [];
    }
}

/** Expédition de test : valeurs par défaut d'une commande en attente. */
function fake_expedition(array $fields): int {
    global $DB;
    $DB->insert('glpi_plugin_printgestion_expeditions', $fields + [
        'printers_id' => 100, 'toner_property' => 'tonerblack', 'statut' => 'pending', 'entities_id' => 1, 'is_recursive' => 0,
        'notes' => null, 'group_id' => 'G1', 'locations_id' => 0, 'level_at_alert' => 5, 'estimated_days' => 3,
        'transport_carrier' => null, 'transport_number' => null, 'date_shipped' => null, 'date_delivered' => null,
        'tracking_status' => null, 'tracking_state' => '', 'tracking_failures' => 0,
    ]);
    return $DB->insertId();
}

function fake_check(): Closure {
    return static function (string $what, $got, $expected): void {
        global $FAILURES;
        $ok = $got === $expected;
        $FAILURES += $ok ? 0 : 1;
        echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
    };
}
