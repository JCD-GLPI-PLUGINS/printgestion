<?php
/**
 * 1.0.6 — liste native des alertes d'imprimantes (partie « Imprimantes » de l'onglet Alertes), sans GLPI :
 *   - l'état d'une ligne : la règle PHP et la règle SQL (filtre et tri), comparées sur tous les cas dans SQLite, avec et
 *     sans imprimante masquée ;
 *   - le filtre « État » (hook addWhere), la restriction de la liste (addDefaultWhere), les colonnes ;
 *   - la vue par défaut, les boutons-filtres et leurs nombres, la pastille de l'onglet ;
 *   - ce qui a un effet sur une ligne : actions massives et clic droit, revérifiés ligne par ligne ;
 *   - le menu du clic droit : au-delà de 200 lignes affichées, et à la place du pointeur (script joué par Node) ;
 *   - les parties de l'onglet selon les droits, et les liens d'avant.
 *
 * Usage : php test_printerevent.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('PLUGIN_PRINTGESTION_NOTFULL_WEBDIR', 'plugins/printgestion');

class CommonGLPI {}
class Printer extends CommonDBTM {
    static $rightname = 'printer';
    static function canView() { return Session::haveRight('printer', READ); }
    static function getFormURLWithID($id) { return '/front/printer.form.php?id=' . $id; }
}
class Agent extends CommonDBTM {}
class Entity { static function getTable() { return 'glpi_entities'; } }
class DisplayPreference { static function getTable() { return 'glpi_displaypreferences'; } }
/** Moteur de recherche : ce que la page lui demande, rien de plus. */
class Search {
    public static array $asked = [];
    static function manageParams($itemtype, $params) { self::$asked = $params; return $params + $itemtype::getDefaultSearchRequest(); }
    static function showList($itemtype, $params) { echo '<table data-liste="' . $itemtype . '"></table>'; }
}
class PluginPrintgestionUserpref {
    public static bool $alerts = true;
    static function isEnabledByAdmin(string $key): bool { return self::$alerts; }
    static function isShown(string $key): bool { return true; }
}
class PluginPrintgestionUi {
    static function hint(string $text): string { return $text === '' ? '' : '[' . $text . ']'; }
    /** Menu de gauche : parties montrées, avec leur nombre, et partie ouverte. */
    public static array $side = [];
    static function sideStart(array $items, string $active): void { self::$side = [array_map(static fn(array $item): int => $item['count'], $items), $active]; }
    static function sideEnd(): void {}
    static function emptyState(string $text, array $links = []): string { return '<vide>' . $text . '</vide>'; }
    static function jsonData(string $id, $data, string $global = ''): string { return '<script type="application/json" id="' . $id . '">' . json_encode($data) . '</script>'; }
}
class PluginPrintgestionAgentsetting { static function getPageURL(?int $id = null, string $tab = ''): string { return '/plugins/printgestion/front/sondes.php?id=' . $id; } }
class PluginPrintgestionProbekey {
    public static array $problems = [];
    static function getProblems(array $entities): array { return self::$problems; }
    static function describe(array $row): array { return ['', 'dernier contact le 2026-10-01', '']; }
    static function isStale(array $row): bool { return true; }
}
class PluginPrintgestionAgentview { const OPTION_SCRIPT = 9001; }

fake_load_plugin($inc);
foreach (['printerstatus', 'printerevent', 'contextmenu'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}
require_once $inc . '/../hook.php';

$FAILURES = 0;
$check    = fake_check();
$E        = 'PluginPrintgestionPrinterevent';
$S        = 'PluginPrintgestionPrinterstatus';
$M        = 'PluginPrintgestionPrioritymute';
$PA       = 'PluginPrintgestionPriorityalert';
$C        = 'PluginPrintgestionContextmenu';
$T        = 'glpi_plugin_printgestion_printerevents';
$RIGHT    = 'plugin_printgestion_dashboard';
$DEPLOY   = 'plugin_printgestion_deploiement';

/** Ce que les classes gardent pour la durée d'une page. */
$forget = static function () use ($E, $M, $PA): void {
    (new ReflectionProperty($M, 'active'))->setValue(null, null);
    foreach (['alerts', 'silent', 'has_menu'] as $name) {
        (new ReflectionProperty($E, $name))->setValue(null, null);
    }
    (new ReflectionProperty($E, 'texts'))->setValue(null, []);
    foreach (['count', 'probes', 'shipments'] as $name) {
        (new ReflectionProperty($PA, $name))->setValue(null, null);
    }
};
$event = static fn(int $id, int $printers_id, array $fields = []): array => $fields + [
    'id' => $id, 'printers_id' => $printers_id, 'entities_id' => 1, 'is_recursive' => 0, 'agents_id' => 12, 'category' => 'blocking', 'code' => 8,
    'label' => 'Bourrage papier', 'description' => 'Bourrage papier dans le bac 2', 'location' => 13200, 'console' => null,
    'date_begin' => '2026-11-07 08:00:00', 'date_end' => null, 'date_seen' => '2026-11-07 09:55:00', 'date_alert' => '2026-11-07 09:00:00',
    'open_lock' => 1, 'date_solved' => null, 'users_id_solved' => 0,
];
$INFO = $S::CAT_INFO;
/** Le parc de démonstration : CABINETDEMO (100, 200), MAIRIEEXEMPLE (300), corbeille (400), autre client (500). */
$reset = static function () use ($event, $forget, $T, $INFO): void {
    fake_reset();
    $db = $GLOBALS['DB'];
    $db->tables['glpi_printers'] = [];
    foreach ([100 => [1, 0], 200 => [1, 0], 300 => [2, 0], 400 => [1, 1], 500 => [99, 0]] as $id => [$entity, $deleted]) {
        $db->tables['glpi_printers'][] = ['id' => $id, 'name' => 'DEMO-' . $id, 'entities_id' => $entity, 'is_recursive' => 0, 'is_deleted' => $deleted];
    }
    $db->tables['glpi_entities'] = [['id' => 1, 'completename' => 'CABINETDEMO'], ['id' => 2, 'completename' => 'MAIRIEEXEMPLE']];
    $db->tables['glpi_agents'] = [['id' => 12, 'name' => 'PCSONDE-DEMO', 'entities_id' => 1, 'is_recursive' => 0], ['id' => 99, 'name' => 'AUTRE', 'entities_id' => 99, 'is_recursive' => 0]];
    $db->tables['glpi_displaypreferences']                    = [['id' => 1, 'itemtype' => 'PluginPrintgestionPrinterevent', 'users_id' => 0]];
    $db->tables['glpi_plugin_printgestion_priority_mutes']    = [];
    $db->tables['glpi_plugin_printgestion_printerstates']     = [['id' => 1, 'printers_id' => 200, 'answered' => 0], ['id' => 2, 'printers_id' => 100, 'answered' => 1]];
    $db->tables[$T] = [
        $event(1, 100),                                                                                  // à traiter
        $event(2, 100, ['label' => 'Toner bientôt vide', 'category' => 'supply']),                       // à traiter, même imprimante
        $event(3, 100, ['date_alert' => null]),                                                          // en cours
        $event(4, 100, ['date_alert' => null, 'category' => $INFO, 'label' => 'Plus de papier']),        // en cours, information
        $event(5, 100, ['date_end' => '2026-11-07 09:30:00', 'open_lock' => null]),                      // terminée
        $event(6, 100, ['date_solved' => '2026-11-07 09:40:00', 'users_id_solved' => 7]),                // solutionnée, encore signalée
        $event(7, 100, ['date_solved' => '2026-11-07 09:10:00', 'date_end' => '2026-11-07 09:30:00', 'open_lock' => null]), // solutionnée, finie
        $event(8, 200, ['agents_id' => 99]),                                                             // à traiter, sonde d'un autre client
        $event(9, 300, ['entities_id' => 2, 'agents_id' => 0]),                                          // à traiter, autre entité visible
        $event(10, 400),                                                                                 // imprimante à la corbeille
        $event(11, 500, ['entities_id' => 99]),                                                          // hors périmètre
    ];
    PluginPrintgestionUserpref::$alerts   = true;
    PluginPrintgestionProbekey::$problems = [];
    PluginPrintgestionSchema::$late       = true;
    $forget();
};
$muteFor = static function (int $printers_id, int $days = 7) use ($M, $forget): void {
    $M::mute('printer_error', $printers_id, $days);
    $forget();
};
$row = static fn(int $id): array => (array) $GLOBALS['DB']->row($T, $id);

// ═══ L'état d'une ligne : une règle, écrite en PHP et en SQL ═════════════════
echo "── État d'une ligne ──\n";
$reset();
$check('à traiter', $E::stateOf($row(1), false), 'todo');
$check('masquée : imprimante en « Ne plus alerter »', $E::stateOf($row(1), true), 'muted');
$check('en cours : sans alerte, même sur une imprimante masquée', [$E::stateOf($row(3), false), $E::stateOf($row(3), true)], ['running', 'running']);
$check('terminée', $E::stateOf($row(5), true), 'done');
$check('solutionnée, encore signalée ou finie', [$E::stateOf($row(6), true), $E::stateOf($row(7), false)], ['solved', 'solved']);
$check('colonnes « Solutionné » pas encore posées : sans erreur', $E::stateOf(['date_alert' => 'x', 'date_end' => null], false), 'todo');

if (!class_exists('SQLite3') && function_exists('dl')) {
    @dl('sqlite3');
}
$check('SQLite disponible pour rejouer la règle SQL', class_exists('SQLite3'), true);
if (class_exists('SQLite3')) {
    $db = new SQLite3(':memory:');
    $db->enableExceptions(true);
    $db->exec("CREATE TABLE $T (id INTEGER, printers_id INTEGER, date_end TEXT, date_alert TEXT, date_solved TEXT)");
    // Tous les cas : trois dates posées ou non, trois imprimantes. En double de la liste, une table jointe qui porte les
    // mêmes noms de colonnes : sans préfixe, la requête échouerait.
    $db->exec('CREATE TABLE glpi_autre (id INTEGER, printers_id INTEGER, date_end TEXT, date_alert TEXT, date_solved TEXT)');
    $cases = [];
    foreach ([100, 200, 300] as $pid) {
        for ($bits = 0; $bits < 8; $bits++) {
            $case    = ['id' => count($cases) + 1, 'printers_id' => $pid];
            $case   += ['date_end' => $bits & 1 ? '2026-11-07 09:00:00' : null, 'date_alert' => $bits & 2 ? '2026-11-07 08:30:00' : null, 'date_solved' => $bits & 4 ? '2026-11-07 08:45:00' : null];
            $cases[] = $case;
            $insert  = $db->prepare("INSERT INTO $T VALUES (:id, :printers_id, :date_end, :date_alert, :date_solved)");
            foreach ($case as $name => $value) {
                $insert->bindValue(':' . $name, $value);
            }
            $insert->execute();
            $db->exec("INSERT INTO glpi_autre (id) VALUES ({$case['id']})");
        }
    }
    $from = "FROM `$T` INNER JOIN glpi_autre ON glpi_autre.id = `$T`.id";
    $read = static function (string $sql) use ($db): array {
        $out    = [];
        $result = $db->query($sql);
        while ($line = $result->fetchArray(SQLITE3_NUM)) {
            $out[] = $line;
        }
        return $out;
    };
    foreach (['aucune imprimante masquée' => [], 'une imprimante masquée' => [200], 'deux imprimantes masquées' => [100, 300]] as $what => $muted) {
        $states = $values = $where = [];
        foreach ($cases as $case) {
            $states[$case['id']] = $E::stateOf($case, in_array($case['printers_id'], $muted, true));
        }
        foreach ($read("SELECT `$T`.id, " . $E::stateSql($muted, "`$T`") . " $from ORDER BY 1") as [$id, $state]) {
            $values[$id] = $state;
        }
        foreach (array_keys($E::getStates()) as $state) {
            foreach ($read("SELECT `$T`.id $from WHERE " . $E::stateCondition($state, $muted, "`$T`")) as [$id]) {
                $where[$id] = isset($where[$id]) ? 'deux états' : $state;
            }
        }
        ksort($where);
        $check("$what : valeur triée = règle PHP (24 cas)", $values, $states);
        $check("$what : filtres = règle PHP, chaque ligne dans un seul état", $where, $states);
        $sql = $E::stateSql($muted, "`$T`") . implode(' ', array_map(static fn(string $s): string => $E::stateCondition($s, $muted, "`$T`"), array_keys($E::getStates())));
        $check("$what : colonnes préfixées, ni liste vide ni paramètre",
            [preg_match('/(?<!`\.)`(date_\w+|printers_id)`/', $sql), preg_match('/IN\s*\(\s*\)/', $sql), str_contains($sql, '?')], [0, 0, false]);
    }
    // Avant « Mettre à jour » : pas de colonne date_solved.
    $check('sans les colonnes « Solutionné » : la règle ne les nomme pas, et aucune ligne solutionnée',
        [str_contains($E::stateSql([1], 't', false) . $E::stateCondition('todo', [1], 't', false) . $E::stateCondition('done', [], 't', false), 'date_solved'), $E::stateCondition('solved', [], 't', false)],
        [false, '1 = 0']);

    // ── Filtre « État » de la recherche ──
    $ids = static fn(string $sql): array => array_map(static fn(array $line): int => $line[0], $read("SELECT `$T`.id $from WHERE $sql ORDER BY 1"));
    $of  = static fn(bool $in, string ...$wanted): array => array_values(array_map(static fn(array $case): int => $case['id'], array_filter($cases, static fn(array $case): bool => in_array($E::stateOf($case, $case['printers_id'] === 200), $wanted, true) === $in)));
    $muteFor(200);
    $hook = static fn(string $value, string $type, $not = 0): string => plugin_printgestion_addWhere(' AND ', $not, $E, $E::OPTION_STATE, $value, $type);
    $check('« est à traiter »', $ids($hook('todo', 'equals')), $of(true, 'todo'));
    $check('« est masquée »', $ids($hook('muted', 'equals')), $of(true, 'muted'));
    $check('« n\'est pas terminée », écrit des deux façons', [$ids($hook('done', 'notequals')), $ids($hook('done', 'equals', 1))], [$of(false, 'done'), $of(false, 'done')]);
    $check('double négation : terminée', $ids($hook('done', 'notequals', 1)), $of(true, 'done'));
    $check('valeur inventée : rien, jamais recopiée dans la requête', [$ids($hook("x' OR 1=1", 'equals')), str_contains($hook("x' OR 1=1", 'equals'), 'OR')], [[], false]);
    $check('recherche de texte, « vide » : cette colonne ne compte pas', [$hook('tod', 'contains'), $hook('tod', 'contains', 1), $hook('null', 'empty')], ['1 = 0', '1 = 1', '1 = 0']);
}
$check('hook addWhere : les autres colonnes et les autres listes ne sont pas touchées',
    [plugin_printgestion_addWhere(' AND ', 0, $E, 3, 'blocking', 'equals'), plugin_printgestion_addWhere(' AND ', 0, 'Printer', 7, 'todo', 'equals')], ['', '']);

// Restriction de la liste : la vraie fonction de setup.php, prise seule (le fichier entier demande GLPI).
preg_match('/^function plugin_printgestion_addDefaultWhere.*?^}$/ms', (string) file_get_contents($inc . '/../setup.php'), $m);
eval($m[0] ?? '');
$where = plugin_printgestion_addDefaultWhere($E);
$check('restriction : imprimantes hors corbeille, sans alias', $where, "`$T`.`printers_id` IN (SELECT `id` FROM `glpi_printers` WHERE `is_deleted` = 0)");
if (isset($read)) {
    $db->exec('CREATE TABLE glpi_printers (id INTEGER, is_deleted INTEGER)');
    $db->exec('INSERT INTO glpi_printers VALUES (100, 0), (200, 1), (300, 0)');
    $check('une imprimante à la corbeille disparaît de la liste', array_column($read("SELECT DISTINCT `$T`.printers_id $from WHERE $where ORDER BY 1"), 0), [100, 300]);
}

// ═══ Colonnes ════════════════════════════════════════════════════════════════
echo "── Colonnes ──\n";
$reset();
$options = array_filter((new $E())->rawSearchOptions(), static fn(array $o): bool => is_numeric($o['id']));
$byId    = array_column($options, null, 'id');
$check('numéros uniques', count($byId), count($options));
$check('aucune colonne « ID »', in_array('id', array_column($options, 'field'), true), false);
$check('en tête : imprimante, puis client', [$byId['1']['name'], $byId['80']['name']], ['Imprimante', 'Client']);
preg_match("/'PluginPrintgestionPrinterevent'\s*=>\s*\[([\d, ]+)\]/", (string) file_get_contents($inc . '/schema.class.php'), $m);
$check('colonnes par défaut, dans l\'ordre', array_map(static fn(string $id): string => $byId[trim($id)]['name'] ?? '?', explode(',', $m[1] ?? '')),
    ['Modèle', 'Nature', 'Situation', 'Début', 'Durée', 'État']);
$check('au choix : le reste', array_values(array_map(static fn(array $o): string => $o['name'], array_filter($options, static fn(array $o): bool => (int) $o['id'] >= 8 && (int) $o['id'] !== 80))),
    ['Fin', 'Code', 'Code constructeur', 'Écran', 'Texte de l\'imprimante', 'Mise en alerte', 'Solutionnée le', 'Solutionnée par', 'Dernière confirmation', 'Sonde', 'Lieu', 'N° de série']);
$check('numéros nommés dans le code', [$byId[$E::OPTION_BEGIN]['field'], $byId[$E::OPTION_STATE]['name'], $byId[$E::OPTION_END]['field'], $byId[$E::OPTION_SOLVED]['field']],
    ['date_begin', 'État', 'date_end', 'date_solved']);
$check('« Durée » : ni tri ni recherche', [$byId['6']['nosort'] ?? false, $byId['6']['nosearch'] ?? false], [true, true]);
$check('rien à modifier en masse', array_values(array_filter($options, static fn(array $o): bool => ($o['massiveaction'] ?? true) !== false)), []);
// GLPI range la valeur calculée d'une colonne dans son champ : il ne doit pas servir au calcul lui-même.
$check('« État » : son champ ne sert pas au calcul', in_array($byId['7']['field'], $byId['7']['additionalfields'], true), false);
PluginPrintgestionSchema::$late = false;
$late = array_column((new $E())->rawSearchOptions(), 'name', 'id');
$check('avant « Mettre à jour » : pas de colonne « Solutionnée »', [isset($late[14]), isset($late[15]), isset($late[13])], [false, false, true]);

// ═══ Droits ══════════════════════════════════════════════════════════════════
echo "── Droits ──\n";
$reset();
$check('lecture seule, avec le droit et les modules', [$E::canView(), $E::canCreate(), $E::canUpdate(), $E::canDelete(), $E::canPurge()], [true, false, false, false, false]);
$views = [];
foreach (['toner', 'deploiement'] as $feature) {
    PluginPrintgestionConfig::$values = ['enable_' . $feature => 0];
    $views[] = $E::canView();
}
PluginPrintgestionConfig::$values   = [];
PluginPrintgestionUserpref::$alerts = false;
$views[] = $E::canView();
PluginPrintgestionUserpref::$alerts = true;
Session::$denied = [$RIGHT];
$views[] = $E::canView();
$check('module toner, module collecte, onglet ou droit retiré : liste refusée', $views, [false, false, false, false]);
$check('sans le droit : ni nombre, ni menu, ni contexte', [$E::countTodoPrinters(), $C::canRead($E), $C::getContext($E, [1, 2])], [0, false, []]);
Session::$denied = [];
$check('actions natives de GLPI écartées', array_values(array_intersect((new $E())->getForbiddenStandardMassiveAction(), ['MassiveAction:*', 'Lock:*'])), ['MassiveAction:*', 'Lock:*']);

// ═══ Vue par défaut, boutons-filtres, nombres ════════════════════════════════
echo "── Filtres et nombres ──\n";
$reset();
$default = $E::getDefaultSearchRequest();
$check('par défaut : à traiter, du plus récent au plus ancien', [$default['criteria'][0]['field'], $default['criteria'][0]['value'], $default['sort'], $default['order']], [7, 'todo', 5, 'DESC']);
$check('écran ouvert sans rien demander : vue par défaut, pas la dernière recherche', $E::openingParams(['onglet' => 'imprimantes', 'kind' => 'printer_error']), ['reset' => 'reset']);
$check('recherche, tri ou page demandés : gardés tels quels', [$E::openingParams(['sort' => 3, 'onglet' => 'imprimantes']), $E::openingParams(['start' => 50])], [['sort' => 3], ['start' => 50]]);
$check('nombre de lignes par bouton : entités de l\'utilisateur, hors corbeille', $E::getFilterCounts(), ['todo' => 4, 'running' => 2, 'muted' => 0]);
$check('pastille : une imprimante compte une fois', $E::countTodoPrinters(), 3);
$muteFor(100);
$check('imprimante masquée : ses lignes passent dans « Masquées »', [$E::getFilterCounts(), $E::countTodoPrinters()], [['todo' => 2, 'running' => 2, 'muted' => 2], 2]);
$GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'][0]['mute_until'] = '2026-11-01 00:00:00';
$forget();
$check('masquage échu : à traiter de nouveau', $E::countTodoPrinters(), 3);
$check('jamais de « OU » au premier niveau : GLPI 12.0.0 y perdrait la restriction aux entités', array_map(static fn(string $f): int => count($E::getFilterCriteria($f)), ['todo', 'running', 'history', 'muted']), [1, 1, 1, 1]);
$history = $E::getFilterCriteria('history')[0]['criteria'];
$check('« Historique » : terminées depuis un mois, ou solutionnées depuis un mois',
    array_map(static fn(array $group): array => [$group['link'], $group['criteria'][0]['value'], $group['criteria'][1]['field'], $group['criteria'][1]['searchtype'], $group['criteria'][1]['value']], $history),
    [['AND', 'done', 8, 'morethan', '-1MONTH'], ['OR', 'solved', 14, 'morethan', '-1MONTH']]);
$active = [];
foreach (['todo', 'running', 'history', 'muted'] as $filter) {
    parse_str((string) parse_url($E::getFilterURL($filter), PHP_URL_QUERY), $query);
    $active[] = $E::getActiveFilter($query['criteria']);
}
$check('chaque bouton se reconnaît dans son adresse', $active, ['todo', 'running', 'history', 'muted']);
$check('formulaire renvoyé par GLPI (nombres en texte, lien vide) : reconnu', $E::getActiveFilter([['link' => '', 'field' => '7', 'searchtype' => 'equals', 'value' => 'todo']]), 'todo');
$not = [];
foreach (['todo', 'history'] as $filter) {
    foreach (['AND NOT', 'OR NOT', 'OR'] as $link) {
        $not[] = $E::getActiveFilter(array_replace_recursive($E::getFilterCriteria($filter), [['link' => $link]]));
    }
}
$not[] = $E::getActiveFilter(array_replace_recursive($E::getFilterCriteria('history'), [['criteria' => [['link' => 'AND NOT']]]]));
$check('« NON » sur la première règle : la liste montre l\'inverse, aucun bouton allumé ; « OU » n\'y change rien', $not, ['', '', 'todo', '', '', 'history', '']);
$check('recherche personnelle : aucun bouton allumé', [$E::getActiveFilter([]), $E::getActiveFilter([['field' => 3, 'searchtype' => 'equals', 'value' => 'blocking']]),
    $E::getActiveFilter([['field' => 7, 'searchtype' => 'equals', 'value' => 'todo'], ['link' => 'AND', 'field' => 1, 'searchtype' => 'contains', 'value' => 'DEMO']])], ['', '', '']);

$page = static function (callable $show): string { ob_start(); $show(); return (string) ob_get_clean(); };
$_GET = ['onglet' => 'imprimantes'];
$html = $page([$E, 'showList']);
$check('écran : trois boutons (aucune imprimante masquée), « À traiter » allumé, liste native, un seul menu',
    [preg_match_all('/<a class=\'btn btn-sm/', $html), preg_match("/btn-primary' href='[^']*todo[^']*' aria-current='true'/", $html), substr_count($html, 'data-liste="' . $E . '"'), substr_count($html, "id='pc-ctx-menu'")], [3, 1, 1, 1]);
$muteFor(100);
$check('une imprimante masquée : quatrième bouton', preg_match('/Masquées \(2\)/', $page([$E, 'showList'])), 1);
$_GET = [];

// ═══ Affichage d'une ligne ═══════════════════════════════════════════════════
echo "── Affichage ──\n";
$reset();
$cell = static fn(string $field, array $values, int $id = 1): string => $E::getSpecificValueToDisplay($field, $values, ['html' => true, 'raw_data' => ['id' => $id]]);
$text = static fn(string $html): string => trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
$check('texte venu de l\'imprimante : échappé', [str_contains($cell('label', ['label' => 'Bourrage papier', 'description' => '<img src=x onerror=alert(1)>', 'printers_id' => 100]), '<img'), $text($cell('label', ['label' => 'Porte ouverte', 'description' => 'Porte ouverte', 'printers_id' => 100]))], [false, 'Porte ouverte']);
$check('nature : libellé en clair, inconnue = information', [$text($cell('category', ['category' => 'blocking'])) !== '', $text($cell('category', ['category' => 'autre'])) === $S::getCategories()[$INFO][0]], [true, true]);
$check('code absent : tiret', [$text($cell('location', ['location' => null])), $text($cell('location', ['location' => 13200]))], ['—', '13200']);
$check('durée : terminée = jusqu\'à la fin ; solutionnée = jusqu\'à « Solutionné »', [$text($cell('date_begin', $row(5))), $text($cell('date_begin', $row(6)))], [$S::formatDuration(5400), $S::formatDuration(6000)]);
$state = $cell('open_lock', $row(1), 1);
$check('état : pastille, bouton « ⋯ », marqueur de la ligne', [str_contains($state, 'À traiter'), substr_count($state, 'data-pg-ctx-open'), str_contains($state, "data-itemtype='$E' data-id='1'"), str_contains($state, 'ti-plug-off')], [true, 1, true, false]);
$check('imprimante qui ne répond pas : icône et bulle, sur une ligne ouverte seulement',
    [str_contains($cell('open_lock', $row(8), 8), "title='Ne répond pas au dernier relevé'"), str_contains($cell('open_lock', $event(20, 200, ['date_end' => '2026-11-07 09:00:00'])), 'ti-plug-off')], [true, false]);
$check('solutionnée : quand, par qui, et si elle est encore signalée', [str_contains($cell('open_lock', $row(6)), '[2026-11-07 09:40:00, par Technicien. L\'imprimante le signale encore.]'), str_contains($cell('open_lock', $row(7)), 'signale encore')], [true, false]);
$muteFor(100);
$check('masquée : jusqu\'à quand', str_contains($cell('open_lock', $row(1)), '[Masquée jusqu\'au 2026-11-14 10:00:00, par Technicien]'), true);

// ═══ Actions massives ════════════════════════════════════════════════════════
echo "── Actions massives ──\n";
$run = static function (string $action, array $ids, array $input = []) use ($E, $forget): array {
    $ma = new MassiveAction($action, $input);
    $E::processMassiveActionsForOneItemtype($ma, new $E(), $ids);
    $forget();
    ksort($ma->done);
    return [$ma->done, $ma->messages];
};
$reset();
$check('proposées avec le droit de modification', array_map(static fn(string $key): string => explode(':', $key)[1], array_keys((new $E())->getSpecificMassiveActions())), ['pg_solve', 'pg_reopen', 'pg_mute', 'pg_unmute']);
Session::$denied = [$RIGHT];
$check('sans le droit : aucune, et la demande directe est refusée', [(new $E())->getSpecificMassiveActions(), $run('pg_solve', [1])[0], $row(1)['date_solved']], [[], [1 => 'noright'], null]);
Session::$denied = [];
[$done, $messages] = $run('pg_solve', [1, 3, 4, 5, 6, 10, 11, 999]);
$check('« Solutionné » : à traiter et en cours oui ; information, terminée, déjà solutionnée non ; corbeille, autre client, inconnue refusées',
    $done, [1 => 'ok', 3 => 'ok', 4 => 'ko', 5 => 'ko', 6 => 'ko', 10 => 'noright', 11 => 'noright', 999 => 'noright']);
$check('écrit pour les bonnes lignes seulement, et dit pourquoi le reste est refusé', [array_values(array_filter(array_map(static fn(array $r): int => $r['date_solved'] !== null ? $r['id'] : 0, $GLOBALS['DB']->tables[$T]))), count($messages)], [[1, 3, 6, 7], 1]);
[$done] = $run('pg_reopen', [1, 5, 6, 7, 2]);
$check('« Remettre en cours » : solutionnée et encore signalée seulement', $done, [1 => 'ok', 2 => 'ko', 5 => 'ko', 6 => 'ok', 7 => 'ko']);
$reset();
[$done] = $run('pg_mute', [1, 2, 3, 9, 11], ['pg_days' => '15']);
$check('« Ne plus alerter » : une fois par imprimante, deux lignes de la même suivent le même sort', [$done, count($GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes']), $E::getMutedPrinters()],
    [[1 => 'ok', 2 => 'ok', 3 => 'ko', 9 => 'ok', 11 => 'noright'], 2, [100, 300]]);
$check('jusqu\'à dans quinze jours', $GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'][0]['mute_until'], '2026-11-22 10:00:00');
[$done] = $run('pg_unmute', [1, 2, 3, 8]);
$check('« Réactiver » : seulement une ligne masquée', [$done, $E::getMutedPrinters()], [[1 => 'ok', 2 => 'ok', 3 => 'ko', 8 => 'ko'], [300]]);
$check('durées', array_map([$E, 'readDays'], [['pg_days' => '3'], ['pg_days' => '0'], ['pg_days' => 'custom', 'pg_days_custom' => '60'], ['pg_days' => 'custom', 'pg_days_custom' => '0'], ['pg_days' => 'custom', 'pg_days_custom' => '4000'], ['pg_days' => '-1'], ['pg_days' => 'x'], []]),
    [3, 0, 60, null, null, null, null, null]);
$reset();
[$done, $messages] = $run('pg_mute', [1], ['pg_days' => 'custom', 'pg_days_custom' => '0']);
$check('durée invalide : rien d\'écrit, message', [$done, $messages, $GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes']], [[1 => 'ko'], ['Nombre de jours invalide : de 1 à 3650.'], []]);
[$done] = $run('pg_mute', [1], ['pg_days' => '0']);
$check('définitivement : sans date de fin', [$done, $GLOBALS['DB']->tables['glpi_plugin_printgestion_priority_mutes'][0]['mute_until']], [[1 => 'ok'], null]);
$forms = [];
foreach (array_keys($E::ACTIONS) as $action) {
    ob_start();
    $shown   = $E::showMassiveActionsSubForm(new MassiveAction($action, []));
    $forms[] = $shown && str_contains((string) ob_get_clean(), '<button>');
}
$check('fenêtre de chaque action : un bouton', $forms, [true, true, true, true]);

// ═══ Clic droit ══════════════════════════════════════════════════════════════
echo "── Clic droit ──\n";
$reset();
$keys  = static fn(): array => array_column($C::getItems($E), 'key');
$can   = static fn(array $context): array => array_keys(array_filter(array_intersect_key($context, array_flip(['can_solve', 'can_reopen', 'can_unmute', 'can_mute', 'can_mute_forever', 'has_printer', 'has_probe']))));
$check('entrées', $keys(), ['solve', 'reopen', 'unmute', 'mute-3', 'mute-7', 'mute-15', 'mute-30', 'mute-custom', 'mute-forever', 'open-printer', 'open-events', 'open-probe']);
$check('chaque entrée a sa condition : rien d\'affiché tant que la ligne n\'est pas lue', array_filter($C::getItems($E), static fn(array $item): bool => $item['require'] === ''), []);
Session::$denied = [$RIGHT, $DEPLOY];
$check('sans modification ni Déploiement : ouvrir seulement', $keys(), ['open-printer', 'open-events']);
Session::$denied = [$RIGHT, $DEPLOY, 'printer'];
$forget();
$check('aucune entrée : pas de bouton « ⋯ »', [$keys(), substr_count($cell('open_lock', $row(1)), 'data-pg-ctx-open')], [[], 0]);
$reset();
$muteFor(300);
$context = $C::getContext($E, [1, 3, 4, 5, 6, 7, 8, 9, 10, 11, 999]);
$check('lignes du périmètre seulement', array_keys($context), [1, 3, 4, 5, 6, 7, 8, 9]);
$check('ce qui a un effet, ligne par ligne', array_map($can, $context), [
    1 => ['has_printer', 'has_probe', 'can_solve', 'can_mute', 'can_mute_forever'],
    3 => ['has_printer', 'has_probe', 'can_solve'],
    4 => ['has_printer', 'has_probe'],
    5 => ['has_printer', 'has_probe'],
    6 => ['has_printer', 'has_probe', 'can_reopen'],
    7 => ['has_printer', 'has_probe'],
    8 => ['has_printer', 'can_solve', 'can_mute', 'can_mute_forever'],
    9 => ['has_printer', 'can_solve', 'can_unmute'],
]);
$check('adresses, et ce qu\'attend printer_status_action.php', [$context[1]['kind'], $context[1]['expedition_id'], $context[1]['events_url'], $context[1]['probe_url'], $context[8]['probe_url']],
    ['printer_error', 100, '/front/printer.form.php?id=100&forcetab=PluginPrintgestionPrinterstatus%241', '/plugins/printgestion/front/sondes.php?id=12', '']);
// Le menu et l'action massive suivent la même règle.
$verbs = ['can_solve' => 'solve', 'can_reopen' => 'reopen', 'can_mute' => 'mute', 'can_unmute' => 'unmute'];
$gaps  = [];
foreach ($context as $id => $values) {
    $allowed = $E::getAllowedActions($row($id), (int) $row($id)['printers_id'] === 300);
    foreach ($verbs as $key => $verb) {
        if ($values[$key] !== $allowed[$verb]) { $gaps[] = "$id $verb"; }
    }
}
$check('menu = actions massives', $gaps, []);
$GLOBALS['DB']->tables[$T] = array_map(static fn(int $id): array => $event($id, 100), range(1, 450));
$check('au plus 200 lignes par appel', count($C::getContext($E, range(1, 450))), $C::MAX_ROWS);

// Le script du menu, joué tel quel : 450 lignes à l'écran sont lues en trois appels, chacune une fois.
$script = preg_match('#<script>(.*)</script>#s', (new ReflectionMethod($C, 'getScript'))->invoke(null), $m) === 1 ? $m[1] : '';
$file   = tempnam(sys_get_temp_dir(), 'pgctx');
file_put_contents($file, <<<'JS'
const calls = [];
let fail = process.argv[2] === 'panne', observer = null;
const el = () => ({ addEventListener() {}, querySelectorAll: () => [], querySelector: () => null, style: {} });
const line = (id) => ({ classList: { add() {} }, setAttribute() {}, querySelectorAll: () => [], getAttribute: (n) => (n === 'data-itemtype' ? 'T' : String(id)) });
let rows = Array.from({ length: 450 }, (_, i) => line(i + 1));
const menu = el(), box = el();
global.window = { PG_CTX_CONFIG: { itemtype: 'T', ajax: '/ctx', max: 200, items: [] }, MutationObserver: true };
global.MutationObserver = class { constructor(f) { observer = f; } observe() {} };
global.document = {
  readyState: 'complete', addEventListener() {}, getElementById: () => menu, body: { appendChild() {} },
  querySelector: () => box, querySelectorAll: () => rows,
};
global.fetch = (url) => {
  const ids = url.split('ids=')[1].split(',');
  calls.push(ids.map(Number));
  if (fail) { return Promise.resolve({ ok: false }); }
  // La ligne 450 n'est pas rendue (autre client) : elle ne doit pas être redemandée sans fin.
  return Promise.resolve({ ok: true, json: () => Promise.resolve({ ok: true, rows: Object.fromEntries(ids.filter((id) => id !== '450').map((id) => [id, {}])) }) });
};
const wait = () => new Promise((r) => setTimeout(r, 30));
JS . "\n" . $script . "\n" . <<<'JS'
(async () => {
  await wait();
  const first = calls.length;
  rows = rows.concat([line(451)]); fail = false; observer();
  await wait();
  observer();
  await wait();
  console.log(JSON.stringify({ first, sizes: calls.map((c) => c.length), once: new Set(calls.flat()).size }));
})();
JS);
$node = static function (string $argument) use ($file): ?array {
    $process = @proc_open(['node', $file, $argument], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    proc_close($process);
    return json_decode($out, true) ?? ['sortie' => $out];
};
$check('Node disponible pour jouer le script du menu', ($normal = $node('')) !== null, true);
$check('450 lignes : 200 + 200 + 50, puis la seule ligne arrivée ensuite', $normal, ['first' => 3, 'sizes' => [200, 200, 50, 1], 'once' => 451]);
$check('serveur en erreur : un seul appel, tout est redemandé au prochain affichage', $node('panne'), ['first' => 1, 'sizes' => [200, 200, 200, 51], 'once' => 451]);

// Place du menu : rendu dans le volet du menu de gauche, il passe sous <body> et s'ouvre au pointeur ; un onglet rechargé
// remplace le menu d'avant.
file_put_contents($file, <<<'JS'
const handlers = {}, body = [];
let page = null;
const make = (name) => ({
  name, style: {}, offsetWidth: 260, offsetHeight: 300, addEventListener() {}, querySelectorAll: () => [], querySelector: () => null,
  remove() { body.splice(body.indexOf(this), 1); },
});
global.window = { PG_CTX_CONFIG: { itemtype: 'T', ajax: '/ctx', max: 200, items: [] }, innerWidth: 1500, innerHeight: 800, scrollX: 0, scrollY: 900 };
global.document = {
  readyState: 'complete', addEventListener(name, f) { (handlers[name] = handlers[name] || []).push(f); },
  // Dans l'ordre de la page : le contenu, puis ce qui a été posé à la fin de <body>.
  getElementById: () => page || body[0] || null, querySelector: () => null, querySelectorAll: () => [],
  body: { appendChild(menu) { page = null; body.push(menu); } },
};
const row = { getAttribute: () => '5' };
const open = (x, y) => {
  handlers.contextmenu.forEach((f) => f({ target: { closest: () => row }, clientX: x, clientY: y, preventDefault() {} }));
  return body.map((m) => [m.name, m.style.display, m.style.left, m.style.top]);
};
const play = () => {
JS . "\n" . $script . "\n" . <<<'JS'
};
const out = [];
page = make('premier'); play();
out.push(open(477, 314), open(1450, 768));
page = make('second'); play();
out.push(open(477, 314));
console.log(JSON.stringify(out));
JS);
$check('menu au pointeur, vers le haut et la gauche près des bords ; un seul menu après un onglet rechargé', $node(''), [
    [['premier', 'block', '477px', '1214px']], [['premier', 'block', '1190px', '1368px']], [['second', 'block', '477px', '1214px']],
]);

// Recherche changée sans recharger la page : le même bouton allumé qu'en PHP.
$script = preg_match('#<script>(.*)</script>#s', $page(static fn() => (new ReflectionMethod($E, 'showFilters'))->invoke(null, [])), $m) === 1 ? $m[1] : '';
$search = static fn(string $filter, array $change = []): string => '?' . http_build_query(['criteria' => array_replace_recursive($E::getFilterCriteria($filter), $change), 'start' => 0]);
file_put_contents($file, 'const names = ' . json_encode(['todo', 'running', 'history', 'muted']) . ', urls = ' . json_encode(array_map($E::getFilterURL(...), ['todo', 'running', 'history', 'muted']))
    . ', searches = ' . json_encode([$search('todo'), $search('todo', [['link' => '']]), $search('todo', [['link' => 'AND NOT']]), $search('history'), $search('history', [['link' => 'OR']]),
        $search('history', [['link' => 'OR NOT']]), $search('history', [['criteria' => [['link' => 'AND NOT']]]]), $search('todo', [['value' => 'done']])]) . ";\n" . <<<'JS'
let refresh = null;
const links = urls.map((url, i) => ({ name: names[i], search: url.slice(url.indexOf('?')), on: false, classList: { toggle(c, on) { if (c === 'btn-primary') { links[i].on = on; } } }, setAttribute() {}, removeAttribute() {} }));
global.document = { getElementById: () => ({ querySelectorAll: () => links }) };
global.window = { location: { search: '' }, jQuery: () => ({ on(name, f) { refresh = f; } }) };
JS . "\n" . $script . "\n" . <<<'JS'
console.log(JSON.stringify(searches.map((s) => { window.location.search = s; refresh(); return links.filter((a) => a.on).map((a) => a.name).join(' '); })));
JS);
$check('recherche relancée dans la page : bouton allumé, éteint dès que la première règle est en « NON »', $node(''), ['todo', 'todo', '', 'history', 'history', '', '', '']);

// Ce que chaque entrée envoie à printer_status_action.php : l'imprimante, et la ligne pour « Solutionné ».
$script = preg_match('#<script>(.*)</script>#s', $page(static fn() => (new ReflectionMethod($PA, 'renderScript'))->invoke(null)), $m) === 1 ? $m[1] : '';
file_put_contents($file, <<<'JS'
const sent = [], handlers = {};
global.window = { PA_CONFIG: { url: '/envois', machine: '/imprimantes', msg: {} }, prompt: () => '45', alert() {}, confirm: () => true, location: { reload() {} } };
global.document = { addEventListener(name, f) { handlers[name] = f; }, querySelector: () => null };
global.FormData = class { constructor() { this.d = {}; } append(k, v) { this.d[k] = v; } };
global.HTMLFormElement = class {};
global.fetch = (url, o) => { sent.push([url, o.body.d]); return Promise.resolve({ json: () => Promise.resolve({ ok: true }) }); };
JS . "\n" . $script . "\n" . <<<'JS'
for (const action of process.argv[2].split(',')) {
  handlers['pg:contextmenu']({ detail: { action, itemtype: 'PluginPrintgestionPrinterevent', id: 5, context: { kind: 'printer_error', expedition_id: 100 } } });
}
console.log(JSON.stringify(sent));
JS);
$events = array_values(array_filter(array_column($C::getItems($E), 'event')));
$sent   = (array) $node(implode(',', $events));
$post   = static fn(string $action, array $more): array => ['/imprimantes', ['action' => $action, 'kind' => 'printer_error', 'id' => 100] + $more];
$check('chaque entrée du menu envoie son action', $sent, [
    $post('solve', ['event' => 5]), $post('reopen', ['event' => 5]), $post('unmute', ['event' => 5]),
    $post('mute', ['days' => 3]), $post('mute', ['days' => 7]), $post('mute', ['days' => 15]), $post('mute', ['days' => 30]), $post('mute', ['days' => 45]), $post('mute', ['days' => 0]),
]);
unlink($file);

// ═══ Parties de l'onglet ═════════════════════════════════════════════════════
echo "── Parties de l'onglet ──\n";
$all = $PA::PARTS;
$check('sans rien demander : imprimantes ; sinon la première permise', [$PA::resolvePart('', '', $all), $PA::resolvePart('', '', ['envois', 'sondes']), $PA::resolvePart('', '', [])], ['imprimantes', 'envois', '']);
$check('liens d\'avant : sondes, imprimantes, envois', [$PA::resolvePart('', 'probe_update', $all), $PA::resolvePart('', 'printer_error', $all), $PA::resolvePart('', 'late_delivery', $all), $PA::resolvePart('', 'wrong_printer', $all)], ['sondes', 'imprimantes', 'envois', 'envois']);
$check('partie demandée, inventée, ou refusée par les droits', [$PA::resolvePart('envois', '', $all), $PA::resolvePart('autre', '', $all), $PA::resolvePart('sondes', '', ['imprimantes'])], ['envois', 'imprimantes', 'imprimantes']);
$check('adresse d\'une partie', [$PA::getPartURL('envois'), $PA::getPartURL('envois', 'late_delivery')], ['/plugins/printgestion/front/alerts.php?onglet=envois', '/plugins/printgestion/front/alerts.php?onglet=envois&kind=late_delivery']);
$check('retour après « Réattribuer », « Ignorer » : les envois', array_map(static fn(string $f): bool => str_contains((string) file_get_contents("$inc/../ajax/$f.php"), "Html::redirect(PluginPrintgestionPriorityalert::getPartURL('envois'));"), ['reassign_expedition', 'resolve_alert']), [true, true]);
$check('plus de carte « Erreur d\'imprimante », son ancien code reste libre', [array_key_exists('printer_error', $PA::KIND_CODES), in_array(5, $PA::KIND_CODES, true), $PA::decodeCardId(1005)[0]], [false, false, '']);
// L'écran entier selon les droits : menu de gauche, nombres, pastille.
$shown = static function (array $denied, string $part = '', string $kind = '') use ($PA, $page, $forget): array {
    $forget();
    Session::$denied = $denied;
    (new ReflectionProperty($PA, 'shipments'))->setValue(null, [[], []]);
    PluginPrintgestionUi::$side = [];
    $html  = $page(static fn() => $PA::showPage($part, $kind));
    $count = $PA::count();
    Session::$denied = [];
    return [PluginPrintgestionUi::$side, $count, $html];
};
$reset();
PluginPrintgestionProbekey::$problems = [['agents_id' => 12, 'entities_id' => 1, 'computer' => 'PCSONDE-DEMO', 'events' => []]];
$orders = PluginPrintgestionPurchaseorder::$rightname;
[$side, $count, $html] = $shown(['plugin_printgestion_expedition', $orders, $DEPLOY]);
$check('Alertes toner seul : la liste des imprimantes, et la pastille du même nombre', [$side, $count, str_contains($html, 'data-liste')], [[['imprimantes' => 3], 'imprimantes'], 3, true]);
[$side, $count, $html] = $shown(['plugin_printgestion_expedition', $orders], '', 'probe_update');
$check('lien d\'un mail (?kind=probe_update) : les sondes, une carte, et la pastille compte tout', [$side, $count, substr_count($html, "data-id='126'"), str_contains($html, 'data-liste')], [[['imprimantes' => 3, 'sondes' => 1], 'sondes'], 4, 1, false]);
$context = $C::getContext($PA, [126, 996, 1005]);
$check('clic droit d\'une carte de sonde ; sonde d\'un autre client et ancien code d\'imprimante : rien', [array_keys($context), $context[126]['kind'], $context[126]['expedition_id'], $context[126]['can_mute']], [[126], 'probe_update', 12, true]);
$M::mute('probe_update', 12, 7);
[$side, $count, $html] = $shown(['plugin_printgestion_expedition', $orders], 'sondes');
$check('sonde masquée : plus comptée, toujours listée dans « Alertes masquées »', [$side[0], $count, str_contains($html, 'Alertes masquées (1)')], [['imprimantes' => 3, 'sondes' => 0], 3, true]);
[$side, , $html] = $shown([$RIGHT, $DEPLOY]);
$check('Expéditions seul : les envois', [$side, str_contains($html, 'data-liste')], [[['envois' => 0], 'envois'], false]);
[$side, $count] = $shown([$RIGHT, $DEPLOY, 'plugin_printgestion_expedition', $orders]);
$check('aucun droit : un écran vide, pas de menu', [$side, $count], [[], 0]);
$check('aucune autre partie ne demande le droit Alertes toner', (static function () use ($C, $RIGHT, $DEPLOY): array {
    Session::$denied = ['plugin_printgestion_expedition', $DEPLOY];
    $dashboard = $C::canRead('PluginPrintgestionPriorityalert');
    Session::$denied = [$RIGHT];
    $others = $C::canRead('PluginPrintgestionPriorityalert');
    Session::$denied = [];
    return [$dashboard, $others];
})(), [false, true]);

$check('aucune erreur écrite au journal', PluginPrintgestionLogger::$errors, []);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
