<?php
/**
 * Colonne « Script de sonde » : le script du PC est-il celui du serveur ? (1.0.5)
 *   - la règle, cas par cas, dont « le serveur change de script : toutes les sondes en attente, sans leur passage » ;
 *   - la même règle en SQL, rejouée sur SQLite (le filtre et le tri des listes en dépendent) ;
 *   - le filtre des listes d'agents, qui ne touche à aucune autre colonne ;
 *   - la pastille : dernier passage en bulle, raison d'un retard lue une seule fois pour toute la page.
 * Ce qui est écrit à chaque passage de la sonde est contrôlé par test_sonde_cle.php.
 *
 * Usage : php test_sonde_etat.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
define('PLUGIN_PRINTGESTION_DIR', dirname($inc));

class Agent extends CommonDBTM {}
class PluginPrintgestionUi { static function hint(string $text): string { return '[' . $text . ']'; } }
foreach (['probekey', 'probeevent', 'agentview'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}
require_once $inc . '/../hook.php';

$FAILURES = 0;
$check    = fake_check();
$K        = 'PluginPrintgestionProbekey';
$V        = 'PluginPrintgestionAgentview';
$SHA      = $K::getScriptSha();
$OLD      = hash('sha256', 'ancien script');
$NEXT     = hash('sha256', 'script suivant du serveur');

// ── La règle ──────────────────────────────────────────────────────────────────
$at    = static fn(int $minutes): string => date('Y-m-d H:i:s', strtotime('2026-11-07 08:00:00') + $minutes * 60);
$row   = static fn(?string $pc, ?string $due, ?string $since, ?string $last): array => ['id' => 1, 'sonde_sha' => $pc, 'sonde_due_sha' => $due, 'sonde_old_since' => $since, 'last_contact' => $last];
$cases = [
    'script du serveur'                                              => [$row($SHA, null, null, $at(0)), 'ok'],
    'script du serveur, retard pas encore effacé'                    => [$row($SHA, $SHA, $at(0), $at(600)), 'ok'],
    'clé d\'avant la 1.0.5, pas encore repassée'                     => [$row(null, null, null, $at(0)), 'pending'],
    'script du serveur changé depuis son dernier passage'            => [$row($OLD, null, null, $at(0)), 'pending'],
    'nouveau script proposé à l\'instant'                            => [$row($OLD, $SHA, $at(0), $at(0)), 'pending'],
    'repassée 75 minutes après, pas plus'                            => [$row($OLD, $SHA, $at(0), $at(75)), 'pending'],
    'repassée plus de 75 minutes après'                              => [$row($OLD, $SHA, $at(0), $at(76)), 'late'],
    'ancien script sans empreinte, repassé longtemps après'          => [$row(null, $SHA, $at(0), $at(300)), 'late'],
    'en retard sur un script que le serveur a remplacé : en attente' => [$row($OLD, $NEXT, $at(0), $at(300)), 'pending'],
    'muette depuis la proposition : garde son état'                  => [$row($OLD, $SHA, $at(0), $at(30)), 'pending'],
];
foreach ($cases as $what => [$key, $expected]) {
    $check($what, $K::scriptState($key, $SHA), $expected);
}
$check('aucune clé : pas de script', $K::scriptState(null, $SHA), 'none');
$check('le serveur change de script : toutes les sondes en attente, en retard ou à jour comprises',
    array_values(array_unique(array_map(static fn(array $case): string => $K::scriptState($case[0], hash('sha256', 'tout nouveau')), $cases))), ['pending']);

// ── La même règle pour le moteur de recherche ─────────────────────────────────
// Sans SQLite, la règle des listes ne serait contrôlée par rien : le module est chargé ici s'il est seulement livré avec
// PHP, et son absence est un échec, pas une ligne qu'on ne lit pas.
if (!class_exists('SQLite3') && function_exists('dl')) {
    @dl('sqlite3');
}
$check('SQLite disponible pour rejouer la règle SQL', class_exists('SQLite3'), true);
if (class_exists('SQLite3')) {
    $db = new SQLite3(':memory:');
    $db->createFunction('UNIX_TIMESTAMP', static fn(?string $date): ?int => $date === null ? null : (int) strtotime($date), 1);
    $db->exec('CREATE TABLE a (id INTEGER, agents_id INTEGER, sonde_sha TEXT, sonde_due_sha TEXT, sonde_old_since TEXT, last_contact TEXT)');
    $sql = static function (?array $key) use ($db, $K, $SHA): string {
        $db->exec('DELETE FROM a');
        if ($key !== null) {
            $insert = $db->prepare('INSERT INTO a VALUES (1, 12, :sonde_sha, :sonde_due_sha, :sonde_old_since, :last_contact)');
            foreach (['sonde_sha', 'sonde_due_sha', 'sonde_old_since', 'last_contact'] as $field) {
                $insert->bindValue(':' . $field, $key[$field]);
            }
            $insert->execute();
        }
        // « TABLE » remplacé par le nom protégé de la table jointe, comme GLPI.
        return (string) $db->querySingle('SELECT ' . str_replace('TABLE', '`k`', $K::scriptStateSql($SHA)) . ' FROM (SELECT 12 AS id) AS g LEFT JOIN a AS k ON k.agents_id = g.id');
    };
    $check('même résultat en SQL, cas par cas', array_map(static fn(array $case): string => $sql($case[0]), $cases) + ['aucune clé' => $sql(null)],
        array_map(static fn(array $case): string => $case[1], $cases) + ['aucune clé' => 'none']);
}

// ── Colonne et filtre des listes d'agents ─────────────────────────────────────
fake_reset();
$option = array_values(array_filter($V::getOptionsForAgents(false), static fn(array $o): bool => $o['id'] === $V::OPTION_SCRIPT))[0];
$check('colonne calculée sur la jointure de « Dernière vérification » : triable, filtrable, sans autre jointure', [
    $option['table'], $option['joinparams'], isset($option['nosort']), isset($option['nosearch']), $option['computation'] === $K::scriptStateSql($SHA),
], [$K::getTable(), ['jointype' => 'child'], false, false, true]);
$where = static fn(...$args): string => (string) plugin_printgestion_addWhere('', ...$args);
$state = $K::scriptStateSql($SHA, '`glpi_plugin_printgestion_probekeys`');
$check('filtre « est », « n\'est pas », et leur négation', [
    $where(false, 'Agent', $V::OPTION_SCRIPT, 'late', 'equals'), $where(false, 'PluginPrintgestionSonde', $V::OPTION_SCRIPT, 'late', 'notequals'),
    $where(true, 'Agent', $V::OPTION_SCRIPT, 'none', 'equals'), $where(true, 'Agent', $V::OPTION_SCRIPT, 'ok', 'notequals'),
], ["($state) = 'late'", "($state) <> 'late'", "($state) <> 'none'", "($state) = 'ok'"]);
$check('autre colonne, autre type, valeur inventée : le moteur de GLPI continue', [
    $where(false, 'Agent', $V::OPTION_ERRORS, '1', 'equals'), $where(false, 'Printer', $V::OPTION_SCRIPT, 'late', 'equals'),
    $where(false, 'Agent', $V::OPTION_SCRIPT, "x' OR 1=1 -- ", 'equals'), $where(false, 'Agent', $V::OPTION_ERRORS, 'one', 'contains'),
], ['', '', '', '']);
// GLPI relie les colonnes par OU pour « contient », par ET pour « ne contient pas » et « ET PAS contient ». Pour « ne
// contient pas », il a déjà inversé la négation quand il appelle le hook.
$check('recherche de texte sur les éléments visualisés : la colonne est neutre, ses codes internes ne sortent aucune ligne', [
    $where(false, 'Agent', $V::OPTION_SCRIPT, 'one', 'contains'), $where(false, 'PluginPrintgestionSonde', $V::OPTION_SCRIPT, "x' OR 1=1 -- ", 'contains'),
    $where(true, 'Agent', $V::OPTION_SCRIPT, 'one', 'notcontains'), $where(true, 'Agent', $V::OPTION_SCRIPT, 'one', 'contains'),
    $where(false, 'Agent', $V::OPTION_SCRIPT, 'one', 'notcontains'),
], ['1 = 0', '1 = 0', '1 = 1', '1 = 1', '1 = 0']);

// Colonnes pas encore posées (mise à jour en cours, base occupée) : ni la colonne ni le filtre ne les demandent, sinon la
// liste des sondes, qui montre toujours cette colonne, et celle des agents ne s'afficheraient plus.
$full = $DB;
$DB   = new class extends FakeDB { public function fieldExists(string $table, string $field, bool $usecache = true): bool { return !str_starts_with($field, 'sonde_') && parent::fieldExists($table, $field, $usecache); } };
$DB->tables[$K::getTable()]        = [];
PluginPrintgestionSchema::$late    = false;
$option = array_values(array_filter($V::getOptionsForAgents(false), static fn(array $o): bool => $o['id'] === $V::OPTION_SCRIPT))[0];
$check('colonnes de la 1.0.5 absentes : la liste s\'affiche sans elles', [
    str_contains($option['computation'], 'sonde_'), str_contains($where(false, 'Agent', $V::OPTION_SCRIPT, 'late', 'equals'), '`sonde_'), $option['computation'],
], [false, false, "CASE WHEN TABLE.`id` IS NULL THEN 'none' ELSE 'pending' END"]);
$DB = $full;
$DB->tables[$K::getTable()] = [];
$check('contrôle du schéma en cours ailleurs, colonnes déjà là : l\'état reste calculé', str_contains($K::scriptStateSql($SHA), 'sonde_due_sha'), true);
PluginPrintgestionSchema::$late = true;

// ── Pastille ──────────────────────────────────────────────────────────────────
$DB->tables['glpi_plugin_printgestion_probekeys'] = [];
$event = static fn(int $agents_id, string $source, string $code, string $message, string $last, ?string $end = null): array => ['agents_id' => $agents_id, 'source' => $source, 'code' => $code, 'message' => $message, 'date_last' => $last, 'date_end' => $end];
$DB->tables[PluginPrintgestionProbeevent::TABLE] = [
    $event(12, 'lanceur', 'retour_arriere', 'Ancien script remis en place.', $at(60)),
    $event(12, 'script', 'empreinte', 'Empreinte <différente>.', $at(120)),
    $event(12, 'releve', 'envoi', 'Relevé non reçu.', $at(180)),
    $event(14, 'script', 'compilation', 'Ne démarre pas.', $at(60), $at(90)),
    $event(14, 'lanceur', 'script_absent', 'Script absent.', $at(60)),
    $event(15, 'lanceur', 'retour_arriere', 'Ancien script remis en place.', $at(60)),
];
$show = static fn(string $state, int $agents_id): string => $K::getSpecificValueToDisplay('sonde_sha', ['sonde_sha' => $state, 'last_contact' => $at(0), 'last_ip' => '192.0.2.10'], ['raw_data' => ['id' => $agents_id]]);
$last = 'Dernier passage du script : ' . $at(0) . ', depuis 192.0.2.10.';
$check('à jour : le dernier passage en bulle', $show('ok', 12), "<span class='badge bg-green text-green-fg' title='$last'>À jour</span>");
$check('en retard : l\'erreur ouverte la plus récente du script, échappée, puis le dernier passage', [
    str_contains($show('late', 12), "title='Empreinte &lt;différente&gt;. $last'"), str_ends_with($show('late', 12), "[Empreinte <différente>. $last]"),
], [true, true]);
$check('en retard, nouvelle version remise en arrière par le lanceur : c\'est la raison', str_contains($show('late', 15), "title='Ancien script remis en place. $last'"), true);
$check('en retard sans erreur de script ouverte (refermée, ou d\'une autre source) : quoi faire', str_contains($show('late', 14), 'Reposer le script de sonde'), true);
$check('pas de script : rien en bulle', $show('none', 12), "<span class='badge bg-secondary text-secondary-fg'>Pas de script</span>");
$DB->tables[PluginPrintgestionProbeevent::TABLE] = [];
$check('les raisons ne sont lues qu\'une fois par page', str_contains($show('late', 12), 'Empreinte'), true);

// ── Schéma : colonnes d'une base installée et d'une installation neuve ────────
$schema = (string) file_get_contents($inc . '/schema.class.php');
$create = preg_match('/CREATE TABLE `glpi_plugin_printgestion_probekeys` \(.*?ENGINE=/s', $schema, $m) === 1 ? $m[0] : '';
foreach (['sonde_sha' => 'char(64) NULL DEFAULT NULL', 'sonde_due_sha' => 'char(64) NULL DEFAULT NULL', 'sonde_old_since' => 'timestamp NULL DEFAULT NULL'] as $column => $definition) {
    $check("colonne $column : même définition à l'installation et à la mise à jour", [
        str_contains($create, "`$column` $definition,"), str_contains($schema, "['glpi_plugin_printgestion_probekeys', '$column', '$definition']"),
    ], [true, true]);
}

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
