<?php
/**
 * Clé d'une sonde, jouée sur la base simulée (fakeglpi.php) : enregistrement, passage du script, « Adopter ».
 * test_sonde.php contrôle les règles pures ; ici, ce qui est écrit et ce qui est refusé :
 *   - fichier fait pour une sonde, lancé sur un autre PC : refusé ;
 *   - enregistrement : la clé vivante d'un homonyme n'est jamais supprimée ;
 *   - passage : la clé suit l'entité de son agent (sonde déplacée), un rattachement sur le nom seul ne supprime rien ;
 *   - script du PC : empreinte et date de la première proposition d'un autre script, écrites à chaque passage ;
 *   - passage : TAG de l'entité changé, le script 5 reçoit le nouveau, un plus ancien non ; ses erreurs se referment ;
 *   - « Adopter » : administrateur seulement, même PC seulement, jamais à la place d'un script vivant.
 *
 * Usage : php test_sonde_cle.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('PLUGIN_PRINTGESTION_DIR', dirname(rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\')));

function getSonsOf($table, $id) {
    global $DB;
    $out = [(int) $id => (int) $id];
    foreach ($DB->tables[$table] as $row) {
        if ($row['entities_id'] !== null && isset($out[(int) $row['entities_id']])) {
            $out[(int) $row['id']] = (int) $row['id'];
        }
    }
    return $out;
}

class CommonGLPI {}
class Log {
    const HISTORY_LOG_SIMPLE_MESSAGE = 12;
    static function history($items_id, $itemtype, $changes, $itemtype_link = '', $linked_action = 0) {}
}
class Agent extends CommonDBTM { public $oldvalues = []; }
class Computer extends CommonDBTM {}
class Entity extends CommonDBTM { static function getTable($classname = null) { return 'glpi_entities'; } }
class Printer extends CommonDBTM {}
class PluginPrintgestionAgentdeploy {
    static function getAssets(): array { return ['windows' => [], 'linux' => [], 'macos-x86_64' => []]; }
    static function getServerUrl(): array { return ['url' => 'https://glpi.exemple.test']; }
    static function isValidTag(string $tag): bool { return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $tag) === 1; }
    static function getTagRuleStatus(): array { return ['active' => ['id' => 1]]; }
}
class PluginPrintgestionAgentsetting {
    static function getHostName(array $agent): string {
        global $DB;
        return (string) ($DB->row('glpi_computers', (int) ($agent['items_id'] ?? 0))['name'] ?? '');
    }
    static function normalizeVersion($version): string { return trim((string) $version); }
    static function isValidVersion($version): bool { return preg_match('/^\d+(\.\d+)*$/', (string) $version) === 1; }
    static function getTargetVersion(): string { return '1.15'; }
}
class PluginPrintgestionAgentview { static function getTable() { return 'glpi_plugin_printgestion_agentviews'; } }
class PluginPrintgestionAgentalert {
    static function getTable() { return 'glpi_plugin_printgestion_agentalerts'; }
    public static bool $unknown = false;
    static function getCachedCoverage(): array { return []; }
    static function getScriptPrinters(int $agents_id): array { return []; }
    static function isCoverageUnknown(): bool { return self::$unknown; }
}
class PluginPrintgestionAgenttoken {
    public static array $list = [];
    static function readList(string $key): array { return ['raw' => json_encode(self::$list), 'list' => self::$list]; }
    static function writeList(string $key, array $state, array $list): bool { self::$list = $list; return true; }
}
class PluginPrintgestionCollectfrequency {
    /** Entité dont le rythme a servi au dernier passage. */
    public static int $asked = -1;
    static function getErrorHoursForEntity(int $id): int { self::$asked = $id; return 1; }
}
class PluginPrintgestionPrinterstatus {
    static function getPrintersForProbe(int $agents_id, int $age, int $max, ?bool &$none = null): array { $none = false; return []; }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
foreach (['raccordement', 'probekey', 'probeevent', 'probecommand', 'tagrename'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$FAILURES = 0;
$check    = fake_check();
$K        = 'PluginPrintgestionProbekey';
$ago      = static fn(int $seconds): string => date('Y-m-d H:i:s', time() - $seconds);
$DEVICE   = 'PC-ACCUEIL-2026-01-05-08-00-00';
$TWIN     = 'PC-ACCUEIL-2025-03-02-08-00-00';
$HASH     = hash('sha256', 'cle refusee');

/** Cas fictif : CABINETDEMO (5) et sa sous-entité (6), MAIRIEEXEMPLE (9) ; agent 12 (PC-ACCUEIL), agent 14 son homonyme. */
$reset = static function () use ($DEVICE, $TWIN): void {
    global $DB, $GLPI_CACHE;

    fake_reset();
    $GLPI_CACHE        = new class { public function get($k) { return null; } public function set($k, $v, $t = null) { return true; } public function delete($k) { return true; } };
    Session::$denied   = [];
    $_SESSION['glpiactiveentities'] = [0, 5, 6, 9];
    PluginPrintgestionAgenttoken::$list          = [];
    PluginPrintgestionCollectfrequency::$asked   = -1;
    $DB->tables = array_merge($DB->tables, [
        'glpi_entities'  => [['id' => 0, 'entities_id' => null], ['id' => 5, 'entities_id' => 0], ['id' => 6, 'entities_id' => 5], ['id' => 9, 'entities_id' => 0]],
        'glpi_agents'    => [
            ['id' => 12, 'name' => $DEVICE, 'deviceid' => $DEVICE, 'entities_id' => 5, 'itemtype' => 'Computer', 'items_id' => 30],
            ['id' => 14, 'name' => $TWIN, 'deviceid' => $TWIN, 'entities_id' => 6, 'itemtype' => 'Computer', 'items_id' => 31],
        ],
        'glpi_computers' => [['id' => 30, 'name' => 'PC-ACCUEIL', 'entities_id' => 5], ['id' => 31, 'name' => 'PC-ACCUEIL', 'entities_id' => 6]],
        'glpi_plugin_printgestion_probekeys'     => [],
        'glpi_plugin_printgestion_probeevents'   => [],
        'glpi_plugin_printgestion_probecommands' => [],
        'glpi_plugin_printgestion_agentviews'    => [],
        'glpi_plugin_printgestion_raccordements' => [],
        'glpi_plugin_printgestion_tagrenames'    => [],
    ]);
};
$key = static function (int $id, int $agents_id, int $entities_id, ?string $contact, array $more = []): array {
    global $DB;
    $row = $more + ['id' => $id, 'agents_id' => $agents_id, 'entities_id' => $entities_id, 'computer' => 'PC-ACCUEIL', 'platform' => 'windows', 'asset' => 'windows',
        'key_hash' => 'h' . $id, 'auto_update' => 1, 'update_now' => 0, 'update_state' => 'uptodate', 'update_date' => null, 'update_to' => '', 'check_date' => '2026-11-07 02:00:00',
        'status_asked' => null, 'status_date' => null, 'last_contact' => $contact, 'date_creation' => '2026-01-05 08:00:00'];
    $DB->tables['glpi_plugin_printgestion_probekeys'][] = $row;
    return $row;
};
$keys    = static function (string $field = 'entities_id'): array { global $DB; return array_column($DB->tables['glpi_plugin_printgestion_probekeys'], $field, 'id'); };
$payload = ['computer' => 'PC-ACCUEIL', 'deviceid' => $DEVICE, 'platform' => 'windows', 'asset' => 'windows', 'agent' => '1.15', 'sonde' => 5];

// ── Fichier fait pour une sonde : son PC, et lui seul ─────────────────────────
$reset();
$token = ['agents_id' => 12, 'entities_id' => 5];
$check('fichier d\'une sonde : son PC (deviceid, ou nom court)', [
    $K::isExpectedPc($token, ['deviceid' => strtolower($DEVICE), 'computer' => 'RENOMME']), $K::isExpectedPc($token, ['computer' => 'pc-accueil.cabinetdemo.lan']),
], [true, true]);
$check('fichier d\'une sonde lancé sur un autre PC : refusé', $K::isExpectedPc($token, ['deviceid' => 'PC-COMPTA-2026-02-01-09-00-00', 'computer' => 'PC-COMPTA']), false);
$check('fichier d\'installation (aucune sonde désignée) : tout PC', $K::isExpectedPc(['agents_id' => 0], ['computer' => 'PC-COMPTA']), true);

// ── Enregistrement : jamais la clé vivante d'un homonyme ──────────────────────
$enroll = static fn(): ?string => $K::enroll(['agents_id' => 12, 'entities_id' => 5], $payload, '192.0.2.10');
$reset();
$key(1, 14, 5, $ago(600));
$secret = $enroll();
$check('enregistrement : la clé vivante d\'un homonyme (autre agent) est gardée', [$keys('agents_id')[1] ?? null, count($keys())], [14, 2]);
$check('enregistrement : seule l\'empreinte de la clé est gardée, et elle ouvre la page', [$K::authenticate((string) $secret)['agents_id'] ?? null, in_array($secret, $keys('key_hash'), true)], [12, false]);
$reset();
$key(1, 12, 5, $ago(600));
$key(2, 0, 5, $ago(600));
$key(3, 14, 5, $ago(30 * DAY_TIMESTAMP));
$enroll();
$check('réinstallation : remplace la clé de son agent, la clé sans agent et la clé muette du même nom', array_values($keys('agents_id')), [12]);

$reset();
$key(1, 12, 5, $ago(600));
$key(5, 14, 5, $ago(600));
foreach ([[1, 12, 'pending'], [2, 12, 'sent'], [3, 12, 'done'], [4, 14, 'pending']] as [$cid, $aid, $status]) {
    $DB->tables['glpi_plugin_printgestion_probecommands'][] = ['id' => $cid, 'probekeys_id' => 1, 'agents_id' => $aid, 'entities_id' => 5, 'command' => 'snmp_test', 'status' => $status];
}
$enroll();
$new_key = array_key_last($keys());
$check('réinstallation : les commandes en attente ou en cours de la sonde passent à la nouvelle clé',
    array_map(static fn(array $c): bool => (int) $c['probekeys_id'] === $new_key, array_values($DB->tables['glpi_plugin_printgestion_probecommands'])), [true, true, false, false]);

// ── Passage du script ─────────────────────────────────────────────────────────
$reset();
$row = $key(1, 12, 5, $ago(1800));
$DB->tables['glpi_agents'][0]['entities_id'] = 9; // sonde déplacée
$DB->tables['glpi_plugin_printgestion_probecommands'][] = ['id' => 1, 'probekeys_id' => 1, 'agents_id' => 12, 'entities_id' => 5, 'command' => 'snmp_test', 'status' => 'done'];
$DB->tables['glpi_plugin_printgestion_probeevents'][]   = ['id' => 1, 'probekeys_id' => 1, 'agents_id' => 12, 'entities_id' => 5, 'computer' => 'PC-ACCUEIL', 'source' => 'inventaire', 'code' => 'x', 'date_end' => null];
$answer = $K::hello($row, $payload, '192.0.2.10');
$check('sonde déplacée : sa clé, ses erreurs et ses commandes suivent l\'entité de son agent, au rythme de la nouvelle entité', [
    $answer['ok'], $keys(), $DB->row('glpi_plugin_printgestion_probeevents', 1)['entities_id'], $DB->row('glpi_plugin_printgestion_probecommands', 1)['entities_id'], PluginPrintgestionCollectfrequency::$asked,
], [true, [1 => 9], 9, 9, 9]);
$reset();
$DB->tables['glpi_agents'] = [['id' => 12, 'name' => 'PC-ACCUEIL', 'deviceid' => '', 'entities_id' => 5, 'itemtype' => 'Computer', 'items_id' => 30]];
$key(1, 12, 5, $ago(5 * DAY_TIMESTAMP));
$row = $key(2, 0, 5, $ago(1800));
$K::hello($row, $payload, '192.0.2.10');
$check('rattachement sur le nom seul (agent sans deviceid) : l\'autre clé de cet agent est gardée', $keys('agents_id'), [1 => 12, 2 => 12]);
$reset();
$key(1, 12, 5, $ago(5 * DAY_TIMESTAMP));
$row = $key(2, 0, 5, $ago(1800));
$K::hello($row, $payload, '192.0.2.10');
$check('rattachement par le deviceid : la clé fantôme de ce PC s\'en va', $keys('agents_id'), [2 => 12]);

// ── Erreurs envoyées par le PC : la cause n'est jamais perdue ─────────────────
$reset();
PluginPrintgestionProbeevent::receive($key(1, 12, 5, $ago(1800)), [
    ['source' => 'script', 'code' => 'compilation', 'message' => 'Nouvelle version refusee : syntax error line 45', 'details' => ''],
    ['source' => 'script', 'code' => 'exception', 'message' => 'Erreur inattendue (run)', 'details' => 'la cause'],
    ['source' => 'tag', 'code' => 'ecriture', 'message' => 'registre non ecrit', 'details' => ''],
]);
$check('cause dite par le PC : en détail quand le texte ne la reprend pas, jamais à la place d\'un détail',
    array_map(static fn(array $e): string => (string) $e['details'], array_values($DB->tables['glpi_plugin_printgestion_probeevents'])),
    ['Nouvelle version refusee : syntax error line 45', 'la cause', '']);

// ── Script du PC : ce que chaque passage en retient ───────────────────────────
$SHA    = $K::getScriptSha();
$OTHER  = hash('sha256', 'ancien script');
$script = static function (): array { global $DB; $r = $DB->row('glpi_plugin_printgestion_probekeys', 1); return [$r['sonde_sha'] ?? null, $r['sonde_due_sha'] ?? null, $r['sonde_old_since'] ?? null]; };
$pass   = static function (array $more) use ($K, $payload): array { global $DB; return $K::hello($DB->row('glpi_plugin_printgestion_probekeys', 1), $more + $payload, '192.0.2.10'); };
$reset();
$key(1, 12, 5, $ago(1800));
$answer = $pass(['sonde_sha' => strtoupper($SHA)]);
$check('script du serveur : empreinte gardée, rien à proposer', [isset($answer['sonde']), $script()], [false, [$SHA, null, null]]);
$answer = $pass(['sonde_sha' => $OTHER]);
[$pc, $due, $since] = $script();
$check('autre empreinte sous le même numéro : le script du serveur est proposé, la date de cette proposition gardée', [
    $answer['sonde']['sha256'] ?? null, $pc, $due, $since === $DB->row('glpi_plugin_printgestion_probekeys', 1)['last_contact'],
], [$SHA, $OTHER, $SHA, true]);
$old = $ago(7200);
$DB->update('glpi_plugin_printgestion_probekeys', ['sonde_old_since' => $old], ['id' => 1]);
$pass(['sonde_sha' => $OTHER]);
$check('passage suivant, toujours l\'ancien script : la première date reste, la sonde est en retard', [
    $script()[2], $K::scriptState($DB->row('glpi_plugin_printgestion_probekeys', 1), $SHA),
], [$old, $K::SCRIPT_LATE]);
$DB->update('glpi_plugin_printgestion_probekeys', ['sonde_due_sha' => hash('sha256', 'script precedent du serveur')], ['id' => 1]);
$pass(['sonde_sha' => $OTHER]);
$check('le script du serveur a changé entre-temps : le délai repart de ce passage', [$script()[1], $script()[2] > $old, $K::scriptState($DB->row('glpi_plugin_printgestion_probekeys', 1), $SHA)], [$SHA, true, $K::SCRIPT_PENDING]);
$pass(['sonde_sha' => $SHA]);
$check('script mis en place par le PC : plus de retard', $script(), [$SHA, null, null]);
$answer = $pass(['sonde' => 2]);
$check('script d\'avant la révision 3 (numéro sans empreinte) : proposé, sans inventer d\'empreinte', [isset($answer['sonde']), $script()[0], $script()[1]], [true, null, $SHA]);
$before = $script();
$pass(['sonde_sha' => $SHA, 'probe_only' => 1]);
$check('simple vérification d\'une nouvelle adresse de GLPI : rien n\'est écrit', $script(), $before);
$reset();
$K::enroll(['agents_id' => 12, 'entities_id' => 5], ['sonde_sha' => $SHA] + $payload, '192.0.2.10');
$check('sonde qui vient de s\'enregistrer : son script est connu tout de suite', array_map(static fn(array $r): string => $K::scriptState($r, $SHA), $DB->tables['glpi_plugin_printgestion_probekeys']), [$K::SCRIPT_OK]);
$reset();
$key(1, 0, 5, $ago(600));
$check('clé enregistrée, pas encore reliée à son agent : « en attente », jamais « pas de script »', [
    str_contains($K::scriptBadge($K::SCRIPT_NONE, 12, null), 'En attente du prochain passage'), str_contains($K::scriptBadge($K::SCRIPT_NONE, 14, null), 'Pas de script'),
], [true, true]);

// ── TAG de l'entité changé dans GLPI ──────────────────────────────────────────
$reset();
$row = $key(1, 12, 5, $ago(1800));
$DB->tables['glpi_agents'][0]['tag']     = 'CABINET';
$DB->tables['glpi_entities'][1]['tag']   = 'CABINET-2';
$DB->tables['glpi_plugin_printgestion_tagrenames'][]  = ['id' => 1, 'entities_id' => 5, 'old_tag' => 'CABINET', 'new_tag' => 'CABINET-2', 'date_creation' => $ago(600)];
$DB->tables['glpi_plugin_printgestion_probeevents'][] = ['id' => 1, 'probekeys_id' => 1, 'agents_id' => 12, 'entities_id' => 5, 'computer' => 'PC-ACCUEIL', 'source' => 'tag', 'code' => 'ecriture', 'date_end' => null];
$open = static function (): bool { global $DB; return $DB->row('glpi_plugin_printgestion_probeevents', 1)['date_end'] === null; };
$check('script 5 : reçoit le nouveau TAG et celui qu\'il remplace ; son erreur de TAG reste ouverte', [$K::hello($row, $payload, '192.0.2.10')['tag'] ?? null, $open()], [['value' => 'CABINET-2', 'from' => 'CABINET'], true]);
$answer = $K::hello($row, ['sonde' => 4] + $payload, '192.0.2.10');
$check('script 4 : aucun TAG, seulement le nouveau script', [array_key_exists('tag', $answer), $answer['sonde']['version'] ?? null], [false, 5]);
$check('nouvelle adresse essayée (probe_only) : aucun TAG', array_key_exists('tag', $K::hello($row, ['probe_only' => 1] + $payload, '192.0.2.10')), false);
$DB->tables['glpi_agents'][0]['tag'] = 'CABINET-2';
$check('l\'agent envoie le nouveau : plus rien à envoyer, l\'erreur se referme', [array_key_exists('tag', $K::hello($row, $payload, '192.0.2.10')), $open()], [false, false]);

// ── TAG d'une seule sonde changé (« Déplacer vers… ») ──────────────────────────
$reset();
$row = $key(1, 12, 5, $ago(1800));
$twin = $key(2, 14, 5, $ago(1800), ['computer' => 'PC-ACCUEIL']);
$DB->update('glpi_agents', ['tag' => 'ANCIEN'], ['id' => 12]);
$DB->update('glpi_agents', ['tag' => 'ANCIEN', 'entities_id' => 5], ['id' => 14]);
$DB->tables['glpi_entities'][1]['tag'] = 'CABINETDEMO';
PluginPrintgestionTagrename::follow(12, 5, 'CABINETDEMO', ['ANCIEN']);
$check('la sonde déplacée reçoit son nouveau TAG ; une autre au même ancien TAG, dans la même entité : rien', [
    $K::hello($row, $payload, '192.0.2.10')['tag'] ?? null, $K::hello($twin, ['deviceid' => $TWIN] + $payload, '192.0.2.10')['tag'] ?? null,
], [['value' => 'CABINETDEMO', 'from' => 'ANCIEN'], null]);
$check('script 4 : aucun TAG', array_key_exists('tag', $K::hello($row, ['sonde' => 4] + $payload, '192.0.2.10')), false);
$agent = new Agent();
$agent->getFromDB(12);
$agent->fields['tag'] = 'CABINETDEMO';
$agent->oldvalues     = ['tag' => 'ANCIEN'];
$DB->update('glpi_agents', ['tag' => 'CABINETDEMO'], ['id' => 12]);
$K::onAgentChange($agent);
$check('l\'agent envoie le nouveau : reçu, plus rien à envoyer', [$DB->tables['glpi_plugin_printgestion_tagrenames'][0]['date_end'] !== null, array_key_exists('tag', $K::hello($row, $payload, '192.0.2.10'))], [true, false]);

// ── « Adopter » une clé refusée ───────────────────────────────────────────────
$refused = static function (string $deviceid, int $age = 60) use ($HASH): void {
    PluginPrintgestionAgenttoken::$list = [['hash' => $HASH, 'computer' => 'PC-ACCUEIL', 'deviceid' => $deviceid, 'platform' => 'windows', 'asset' => 'windows', 'agent' => '1.15',
        'sonde' => 5, 'ip' => '192.0.2.10', 'first' => time() - 7200, 'last' => time() - $age, 'count' => 3]];
};
foreach (['plugin_printgestion_config', 'plugin_printgestion_deploiement'] as $right) {
    $reset();
    $refused($DEVICE);
    Session::$denied = [$right];
    $check("adopter sans le droit « $right » : refusé", [$K::adopt(12, $HASH)['ok'], $keys()], [false, []]);
}
$reset();
$refused($DEVICE);
$DB->tables['glpi_agents'][0]['entities_id'] = 99; // hors des droits (fakeglpi.php)
$check('adopter pour une sonde hors de ses entités : refusé', [$K::adopt(12, $HASH)['ok'], $keys()], [false, []]);
$reset();
$refused($TWIN);
$check('adopter la clé d\'un homonyme (autre deviceid) : refusé', [$K::adopt(12, $HASH)['ok'], $keys()], [false, []]);
$reset();
$refused($DEVICE);
$key(1, 12, 5, $ago(1800));
$check('adopter alors que le script de la sonde parle encore : refusé, sa clé gardée', [$K::adopt(12, $HASH)['ok'], $keys('key_hash')], [false, [1 => 'h1']]);
$reset();
$refused($DEVICE, 5 * HOUR_TIMESTAMP);
$key(1, 12, 5, $ago(4 * HOUR_TIMESTAMP));
$check('adopter une clé qui a parlé avant la clé actuelle : refusé', [$K::adopt(12, $HASH)['ok'], $keys('key_hash')], [false, [1 => 'h1']]);
$reset();
$refused($DEVICE);
$key(1, 14, 6, $ago(1800), ['key_hash' => $HASH]);
$check('adopter une clé déjà celle d\'une autre sonde : refusé', [$K::adopt(12, $HASH)['ok'], $keys('agents_id')], [false, [1 => 14]]);
$reset();
$refused($DEVICE);
$check('adopter une clé jamais refusée ici : refusé', [$K::adopt(12, hash('sha256', 'autre'))['ok'], $keys()], [false, []]);
$key(1, 12, 5, $ago(3 * HOUR_TIMESTAMP), ['auto_update' => 0]);
$check('même PC, clé muette depuis 3 h : adoptée, une seule clé, réglage de mise à jour gardé, plus dans la liste des refus', [
    $K::adopt(12, $HASH)['ok'], array_values($keys('key_hash')), array_values($keys('auto_update')), PluginPrintgestionAgenttoken::$list, $K::adopt(12, $HASH)['ok'],
], [true, [$HASH], [0], [], false]);

// Clé refusée sans deviceid : le nom court ne désigne ce PC que si aucun autre agent, chez aucun client, ne le porte.
$agents = static fn(): array => array_column($DB->tables['glpi_agents'], 'id');
$reset();
$refused('');
$twins  = count(array_filter($DB->tables['glpi_agents'], static fn(array $a): bool => $K::shortName((string) $a['name']) === 'pc-accueil'));
$check('clé sans deviceid, nom porté par un autre agent : refusé', [$twins > 1, $K::adopt(12, $HASH)['ok'], $keys()], [true, false, []]);
$DB->tables['glpi_agents'] = array_values(array_filter($DB->tables['glpi_agents'], static fn(array $a): bool => (int) $a['id'] === 12 || $K::shortName((string) $a['name']) !== 'pc-accueil'));
$check('clé sans deviceid, nom unique : adoptée', $K::adopt(12, $HASH)['ok'], true);

// Couverture pas encore calculée : rien n'est dit au PC, et son erreur de relevé n'est pas refermée à tort.
$reset();
PluginPrintgestionAgentalert::$unknown = true;
$response = $K::hello($row, $payload, '192.0.2.10');
PluginPrintgestionAgentalert::$unknown = false;
$check('couverture inconnue : pas de bloc « etat »', [isset($response['etat']), isset($K::hello($row, $payload, '192.0.2.10')['etat'])], [false, true]);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
