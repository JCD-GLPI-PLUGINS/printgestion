<?php
/**
 * TAG d'une entité changé dans GLPI (1.0.5), joué sur la base simulée (fakeglpi.php) :
 *   - mémoire : un renommage est retenu ; un TAG posé, vidé, de casse différente ou déplacé avec ses sondes, non ;
 *   - envoi : seulement l'ancien TAG de l'entité où l'agent est rangé, vers un TAG valide porté par elle seule, et
 *     seulement si une règle native range les équipements d'après leur TAG ;
 *   - transition : l'ancien TAG est traduit pour la règle d'affectation, sauf si une autre entité l'a repris ;
 *   - garde-fou : un TAG encore envoyé par les PC d'une autre entité est refusé par createTag(), signalé sur la fiche ;
 *   - une sonde seule (« Déplacer vers… », changer de TAG) : reconnue à son agent, les autres PC ne changent pas ;
 *   - écran : ligne de l'entité, ligne de la sonde, nombre de requêtes fixe pour une liste.
 *
 * Cas fictif : CABINETDEMO (5), MAIRIEEXEMPLE (9), entité par défaut de l'inventaire (3).
 *
 * Usage : php test_tagrename.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('PLUGIN_PRINTGESTION_DIR', dirname(rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\')));
define('WARNING', 2);
define('CREATE', 4);

class CommonGLPI {}
class Log { static function getTable() { return 'glpi_logs'; } }
class Agent extends CommonDBTM { public $oldvalues = []; }
class Entity extends CommonDBTM {
    public $oldvalues = [];
    static function getTable($classname = null) { return 'glpi_entities'; }
    /** Comme GLPI : anciennes valeurs des champs changés, puis le crochet item_update du plugin. */
    public function update(array $input) {
        global $DB;
        $before = $DB->row('glpi_entities', (int) $input['id']);
        if (!parent::update($input)) {
            return false;
        }
        $this->oldvalues = $before['tag'] !== $this->fields['tag'] ? ['tag' => $before['tag']] : [];
        if ($input['tag'] === 'NULL') {
            $this->fields['tag'] = 'NULL';
        }
        PluginPrintgestionTagrename::onEntityUpdate($this);
        return true;
    }
}
class Config {
    static function getConfigurationValue($context, $name) { return $name === 'entities_id_default' ? '3' : ''; }
}
class PluginPrintgestionProbemove {
    const MAX_PROBES = 10;
    public static array $states = [];
    static function readState(int $agents_id): ?array { return self::$states[$agents_id] ?? null; }
    static function visibleName(int $id): string { return Session::haveAccessToEntity($id) ? Dropdown::getDropdownName('glpi_entities', $id) : 'une entité hors de vos droits'; }
}
class PluginPrintgestionProbekey { static function getTable($classname = null) { return 'glpi_plugin_printgestion_probekeys'; } }
class PluginPrintgestionProbeevent {
    static function getOpenByAgents(array $ids): array {
        global $DB;
        $out = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_printgestion_probeevents', 'WHERE' => ['agents_id' => $ids, 'date_end' => null]]) as $row) {
            $out[(int) $row['agents_id']][] = $row;
        }
        return $out;
    }
}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require_once $inc . '/agentdeploy.class.php';
require_once $inc . '/tagrename.class.php';

/** Base simulée qui compte ses lectures : une liste ne doit pas coûter une requête par sonde. */
class CountingDB extends FakeDB {
    public int $reads = 0;
    public function request(array $criteria): FakeResult { $this->reads++; return parent::request($criteria); }
}

$FAILURES = 0;
$check    = fake_check();
$T        = 'PluginPrintgestionTagrename';
$ago      = static fn(int $seconds): string => date('Y-m-d H:i:s', time() - $seconds);

/** Agents : 12 et 13 (sondes) et 14 (PC sans script) chez CABINETDEMO, 20 chez MAIRIEEXEMPLE. */
$reset = static function () use ($ago): void {
    global $DB;

    fake_reset();
    $DB                                  = new CountingDB();
    Session::$denied                     = ['rule_import'];
    Session::$messages                   = [];
    PluginPrintgestionProbemove::$states = [];
    PluginPrintgestionLogger::$errors    = [];
    $agent = static fn(int $id, int $entity, string $tag): array => ['id' => $id, 'deviceid' => 'PC-' . $id, 'entities_id' => $entity, 'tag' => $tag];
    $probe = static fn(int $id, int $agent, int $entity): array => ['id' => $id, 'agents_id' => $agent, 'entities_id' => $entity, 'sonde_version' => 5, 'last_contact' => $ago(900)];
    $DB->tables = [
        'glpi_entities' => [
            ['id' => 0, 'entities_id' => null, 'completename' => 'Racine', 'tag' => null],
            ['id' => 3, 'entities_id' => 0, 'completename' => 'Arrivées', 'tag' => null],
            ['id' => 5, 'entities_id' => 0, 'completename' => 'CABINETDEMO', 'tag' => 'CABINET'],
            ['id' => 9, 'entities_id' => 0, 'completename' => 'MAIRIEEXEMPLE', 'tag' => 'MAIRIE'],
        ],
        'glpi_agents' => [$agent(12, 5, 'CABINET'), $agent(13, 5, 'CABINET'), $agent(14, 5, 'CABINET'), $agent(20, 9, 'MAIRIE')],
        'glpi_logs'   => [],
        // Règle native « entité d'après le TAG » : sans elle, un TAG ne mène à aucune entité.
        'glpi_rules'  => [['id' => 1, 'sub_type' => 'RuleImportEntity', 'is_active' => 1, 'ranking' => 1, 'name' => 'TAG']],
        'glpi_rulecriterias' => [['id' => 1, 'rules_id' => 1, 'criteria' => 'tag']],
        'glpi_ruleactions'   => [['id' => 1, 'rules_id' => 1, 'field' => '_affect_entity_by_tag']],
        'glpi_plugin_printgestion_probekeys'   => [$probe(1, 12, 5), $probe(2, 13, 5), $probe(3, 20, 9)],
        'glpi_plugin_printgestion_probeevents' => [],
        'glpi_plugin_printgestion_tagrenames'  => [],
    ];
};
$rename  = static fn(int $id, string $tag): bool => (new Entity())->update(['id' => $id, 'tag' => $tag]);
$memory  = static function (): array {
    global $DB;
    return array_map(static fn(array $r): array => [$r['entities_id'], $r['old_tag'], $r['new_tag'], $r['users_id']], $DB->tables['glpi_plugin_printgestion_tagrenames']);
};
$setAgent = static function (int $id, array $fields): void { global $DB; $DB->update('glpi_agents', $fields, ['id' => $id]); };
$rule     = static fn(string $tag, string $deviceid = 'PC-12'): array => PluginPrintgestionTagrename::prepareRuleInput(['rule_itemtype' => 'RuleImportEntity', 'values' => ['input' => ['tag' => $tag, 'deviceid' => $deviceid], 'params' => []]]);

// ── Mémoire ────────────────────────────────────────────────────────────────────
$reset();
$rename(5, 'CABINET-2');
$check('renommage : entité, ancien, nouveau, auteur', $memory(), [[5, 'CABINET', 'CABINET-2', 7]]);
$check('renommage sans gêner personne : aucun message', Session::$messages, []);
foreach (['vidé' => [5, 'NULL'], 'posé sur une entité sans TAG' => [3, 'ARRIVEES'], 'seule la casse change' => [5, 'cabinet']] as $what => [$id, $tag]) {
    $reset();
    $rename($id, $tag);
    $check("TAG $what : pas un renommage", $memory(), []);
}
$reset();
$rename(5, 'NULL');
$rename(5, 'AUTRE');
$check('TAG vidé puis posé : pas un renommage', $memory(), []);
$reset();
$item = new Entity();
$item->fields    = ['id' => 5, 'tag' => 'CABINET'];
$item->oldvalues = ['name' => 'Ancien nom'];
$T::onEntityUpdate($item);
$check('autre champ de l\'entité : rien', $memory(), []);
$reset();
$DB->cut_at = 2; // la première écriture est celle de l'entité
$check('mémoire impossible à écrire : l\'entité est enregistrée quand même, l\'erreur est au journal', [$rename(5, 'CABINET-2'), $memory(), count(PluginPrintgestionLogger::$errors)], [true, [], 1]);

// « Déplacer vers… » : CABINETDEMO perd son TAG, MAIRIEEXEMPLE (qui en avait un, envoyé par personne) le reçoit.
$reset();
$DB->tables['glpi_agents'] = [['id' => 12, 'deviceid' => 'PC-12', 'entities_id' => 5, 'tag' => 'CABINET']];
PluginPrintgestionProbemove::$states[12] = ['agents_id' => 12, 'source' => 5, 'target' => 9, 'tag' => ['value' => 'CABINET'], 'finished' => null];
$rename(5, 'NULL');
$rename(9, 'CABINET');
$check('TAG déplacé avec la sonde : pas un renommage, aucun avertissement', [$memory(), Session::$messages], [[], []]);
$check('sonde en cours de déplacement : rien ne lui est envoyé', $T::getOrder(5, 'CABINET'), null);
// Deux sondes du même TAG déplacées ensemble, puis une seule des deux en route : là, le TAG est bien pris à l'autre.
$reset();
$DB->tables['glpi_agents'] = [['id' => 12, 'deviceid' => 'PC-12', 'entities_id' => 5, 'tag' => 'CABINET'], ['id' => 13, 'deviceid' => 'PC-13', 'entities_id' => 5, 'tag' => 'CABINET']];
$going = static fn(int $id): array => ['agents_id' => $id, 'source' => 5, 'target' => 9, 'tag' => ['value' => 'CABINET'], 'finished' => null];
PluginPrintgestionProbemove::$states = [12 => $going(12), 13 => $going(13)];
$rename(5, 'NULL');
$rename(9, 'CABINET');
$check('TAG déplacé avec ses deux sondes : pas un renommage, aucun avertissement', [$memory(), Session::$messages], [[], []]);
PluginPrintgestionProbemove::$states = [12 => $going(12)];
$DB->update('glpi_entities', ['tag' => 'MAIRIE'], ['id' => 9]);
$rename(9, 'CABINET');
$check('une seule des deux est déplacée : renommage retenu et avertissement', [$memory(), count(Session::$messages)], [[[9, 'MAIRIE', 'CABINET', 7]], 1]);
// Plusieurs sondes du même TAG dans un seul geste ; puis la même chose avec une troisième qui ne part pas.
foreach (['toutes en route : aucun avertissement' => [false, 0], 'l\'une d\'elles ne part pas : le dire' => [true, 1]] as $what => [$other, $messages]) {
    $reset();
    if (!$other) {
        $setAgent(14, ['tag' => 'AUTRE']);
    }
    foreach ([12, 13] as $id) {
        PluginPrintgestionProbemove::$states[$id] = ['agents_id' => $id, 'source' => 5, 'target' => 9, 'tag' => ['value' => 'CABINET'], 'finished' => null];
    }
    $rename(5, 'NULL');
    $rename(9, 'CABINET');
    $check("TAG déplacé avec deux sondes, $what", [count($memory()), count(Session::$messages)], [$messages, $messages]);
}

// ── Ce que la sonde reçoit ─────────────────────────────────────────────────────
$reset();
$check('aucun renommage : rien à envoyer', $T::getOrder(5, 'CABINET'), null);
$rename(5, 'CABINET-2');
$check('ancien TAG de son entité : le nouveau, et celui qu\'il remplace', $T::getOrder(5, 'CABINET'), ['value' => 'CABINET-2', 'from' => 'CABINET']);
$check('nouveau TAG, TAG inconnu, aucun TAG, agent d\'une autre entité : rien', [$T::getOrder(5, 'CABINET-2'), $T::getOrder(5, 'MAIRIE'), $T::getOrder(5, ''), $T::getOrder(9, 'CABINET')], [null, null, null, null]);
$rename(5, 'CABINET-3');
$check('deux renommages de suite : toujours le TAG actuel', [$T::getOrder(5, 'CABINET'), $T::getOrder(5, 'CABINET-2')],
    [['value' => 'CABINET-3', 'from' => 'CABINET'], ['value' => 'CABINET-3', 'from' => 'CABINET-2']]);
$rename(5, 'CABINET');
$check('TAG remis comme avant : rien pour ceux qui l\'ont gardé, retour pour les autres', [$T::getOrder(5, 'CABINET'), $T::getOrder(5, 'CABINET-2')],
    [null, ['value' => 'CABINET', 'from' => 'CABINET-2']]);
$reset();
$rename(5, 'CABINET-2');
$DB->update('glpi_entities', ['tag' => 'CABINET-2'], ['id' => 9]);
$check('TAG actuel porté aussi par une autre entité : rien', [$T::getOrder(5, 'CABINET'), $rule('CABINET')], [null, []]);
$DB->update('glpi_entities', ['tag' => null], ['id' => 9]);
$DB->update('glpi_entities', ['tag' => null], ['id' => 5]);
$check('entité sans TAG : rien', [$T::getOrder(5, 'CABINET'), $rule('CABINET')], [null, []]);
$DB->update('glpi_entities', ['tag' => 'CABINET 2'], ['id' => 5]);
$check('TAG actuel invalide : rien', [$T::getOrder(5, 'CABINET'), $rule('CABINET')], [null, []]);
$reset();
$rename(5, 'CABINET 2');
$check('TAG mal saisi (espace) : rien n\'est envoyé ni traduit', [$T::getOrder(5, 'CABINET'), $rule('CABINET')], [null, []]);
$rename(5, 'CABINET-2');
$check('puis corrigé : les PC restés sur le premier TAG suivent', $T::getOrder(5, 'CABINET'), ['value' => 'CABINET-2', 'from' => 'CABINET']);
// Sans règle « entité d'après le TAG » (une règle par client, écrite avec l'ancien TAG) : le nouveau ne mènerait nulle part.
foreach (['désactivée' => [['id' => 1, 'sub_type' => 'RuleImportEntity', 'is_active' => 0, 'ranking' => 1, 'name' => 'TAG']], 'absente' => []] as $what => $rules) {
    $DB->tables['glpi_rules'] = $rules;
    $check("règle d'affectation par TAG $what : rien n'est envoyé, traduit ni affiché", [$T::getOrder(5, 'CABINET'), $rule('CABINET'), $T::getEntityLine(5), $T::getProbeLine(12)], [null, [], null, null]);
}

// ── Pendant la transition ──────────────────────────────────────────────────────
$reset();
$check('aucun renommage : la règle de GLPI reçoit le TAG tel quel', $rule('CABINET'), []);
$rename(5, 'CABINET-2');
$check('ancien TAG : traduit, pour tout PC (jamais inventorié compris)', [$rule('CABINET'), $rule('CABINET', 'PC-NEUF')], [['tag' => 'CABINET-2'], ['tag' => 'CABINET-2']]);
$check('autre TAG, aucun TAG, envoi sans TAG : rien', [$rule('MAIRIE'), $rule(''), $T::prepareRuleInput(['values' => ['input' => []]]), $T::prepareRuleInput([])], [[], [], [], []]);
$rename(9, 'CABINET');
$check('ancien TAG repris par une autre entité : c\'est elle qui le reçoit', $rule('CABINET'), []);
$rename(9, 'MAIRIE-2');
$check('ancien TAG de deux entités : celle où l\'agent est rangé, sinon aucune', [$rule('CABINET', 'PC-12'), $rule('CABINET', 'PC-20'), $rule('CABINET', 'PC-NEUF')], [['tag' => 'CABINET-2'], ['tag' => 'MAIRIE-2'], []]);

foreach (['vidé' => null, 'mal saisi' => 'CABINET 9', 'porté aussi par une autre' => 'MAIRIE-2'] as $what => $tag) {
    $DB->update('glpi_entities', ['tag' => $tag], ['id' => 5]);
    $check("ancien TAG de deux entités, TAG actuel de l'une $what : ses PC ne partent pas chez l'autre", $rule('CABINET', 'PC-12'), []);
}

// ── Garde-fou ──────────────────────────────────────────────────────────────────
$create = static fn(int $id, string $tag): array => PluginPrintgestionAgentdeploy::createTag($id, $tag);
$reset();
$rename(5, 'CABINET-2');
$answer = $create(9, 'CABINET');
$check('createTag : TAG encore envoyé par 3 PC de CABINETDEMO, refusé, rien d\'écrit', [$answer['ok'], str_contains($answer['message'], 'encore utilisé par 3 PC de « CABINETDEMO », jusqu\'à leur prochain passage'), $DB->row('glpi_entities', 9)['tag']], [false, true, 'MAIRIE']);
$check('fiche native de l\'entité : enregistré, et dit tout de suite', [$rename(9, 'CABINET'), count(Session::$messages), str_contains(Session::$messages[0] ?? '', 'encore utilisé par 3 PC')], [true, 1, true]);
$reset();
$DB->tables['glpi_agents'][] = ['id' => 30, 'deviceid' => 'PC-30', 'entities_id' => 3, 'tag' => 'NOUVEAU'];
$DB->tables['glpi_agents'][] = ['id' => 31, 'deviceid' => 'PC-31', 'entities_id' => 0, 'tag' => 'NOUVEAU'];
$DB->update('glpi_entities', ['tag' => null], ['id' => 9]);
$check('createTag : PC installés avant leur TAG, en attente dans l\'entité par défaut : permis', [$create(9, 'NOUVEAU')['ok'], $DB->row('glpi_entities', 9)['tag']], [true, 'NOUVEAU']);
$reset();
$setAgent(20, ['tag' => 'CABINET']);
$check('createTag : le TAG que l\'entité porte déjà : rien à redire', $create(5, 'CABINET')['ok'], true);

// ── À l'écran ──────────────────────────────────────────────────────────────────
$reset();
$check('aucun renommage : aucune ligne', [$T::getEntityLine(5), $T::getProbeLines([12, 13, 14, 20])], [null, []]);
$rename(5, 'CABINET-2');
$line = $T::getEntityLine(5);
$check('entité : aucune sonde sur deux, un PC sans script dans la bulle', [$line[0], $line[1], str_contains($line[2], '1 PC sans script de sonde')], ['info', 'Nouveau TAG : reçu par 0 sonde sur 2', true]);
$setAgent(12, ['tag' => 'cabinet']); // la casse ne compte pas, comme dans la base
$lines = $T::getProbeLines([12, 14, 20]);
$check('sondes : au prochain passage ; sans script : le fichier d\'installation ; autre entité : rien', array_map(static fn(array $l): array => [$l[0], $l[1]], $lines),
    [12 => ['info', 'Nouveau TAG envoyé au prochain passage (30 minutes au plus)'], 14 => ['warning', 'Pas de script de sonde : relancez le fichier d\'installation sur ce PC']]);
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => date('Y-m-d H:i:s', time() + 5)], ['agents_id' => 12]);
$check('sonde repassée depuis : envoyé, l\'agent n\'a pas encore contacté GLPI', $T::getProbeLine(12)[1], 'Nouveau TAG envoyé, attendu au prochain contact de GLPI Agent');
$DB->update('glpi_plugin_printgestion_probekeys', ['sonde_version' => 4], ['agents_id' => 12]);
$line = $T::getProbeLine(12);
$check('ancien script : se met d\'abord à jour', [$line[1], str_contains($line[2], 'se met d\'abord à jour')], ['Nouveau TAG envoyé au prochain passage (30 minutes au plus)', true]);
$DB->tables['glpi_plugin_printgestion_probeevents'][] = ['id' => 1, 'agents_id' => 12, 'source' => 'tag', 'code' => 'ecriture', 'message' => 'Accès refusé', 'date_end' => null];
$line = $T::getProbeLine(12);
$check('erreur d\'écriture ouverte : dite', [$line[0], str_contains($line[2], 'Accès refusé')], ['warning', true]);
$setAgent(12, ['tag' => 'CABINET-2']);
$DB->tables['glpi_logs'] = [
    ['id' => 1, 'itemtype' => 'Agent', 'items_id' => 12, 'id_search_option' => 11, 'new_value' => 'CABINET-2', 'date_mod' => $ago(-60)],
    ['id' => 2, 'itemtype' => 'Agent', 'items_id' => 12, 'id_search_option' => 8, 'new_value' => 'CABINET-2', 'date_mod' => $ago(-90)],
];
$check('reçu : date de l\'historique natif de l\'agent', $T::getProbeLine(12)[1], 'Nouveau TAG reçu le ' . $DB->tables['glpi_logs'][0]['date_mod']);
$check('entité : une sonde sur deux', array_slice($T::getEntityLine(5), 0, 2), ['info', 'Nouveau TAG : reçu par 1 sonde sur 2']);
$setAgent(13, ['tag' => 'CABINET-2']);
$check('entité : toutes', array_slice($T::getEntityLine(5), 0, 2), ['ok', 'Nouveau TAG : reçu par 2 sondes sur 2']);
$DB->update('glpi_plugin_printgestion_tagrenames', ['date_creation' => $ago(8 * DAY_TIMESTAMP)], ['entities_id' => 5]);
$check('toutes, depuis plus de sept jours : plus rien à dire', $T::getEntityLine(5), null);

$reset();
$rename(5, 'CABINET-2');
$setAgent(12, ['tag' => 'CABINET-2']);
$setAgent(13, ['tag' => 'CABINET-2']);
$setAgent(14, ['tag' => 'CABINET-2']);
$DB->update('glpi_entities', ['tag' => null], ['id' => 5]);
$DB->update('glpi_entities', ['tag' => 'CLIENT-B'], ['id' => 5]);
$setAgent(12, ['tag' => 'CLIENT-B']);
$check('TAG renommé, parti ailleurs, puis entité réutilisée avec un autre : l\'ancien renommage ne se dit plus', $T::getEntityLine(5), null);

// ── Une sonde seule ────────────────────────────────────────────────────────────
/** L'agent contacte GLPI avec ce TAG : ligne mise à jour, puis crochet item_update. */
$contact = static function (int $id, string $tag) use ($T, $setAgent): void {
    global $DB;
    $before = $DB->row('glpi_agents', $id)['tag'];
    $setAgent($id, ['tag' => $tag]);
    $item = new Agent();
    $item->getFromDB($id);
    $item->oldvalues = $before !== $tag ? ['tag' => $before] : [];
    $T::onAgentChange($item);
};
$open  = static function (): array {
    global $DB;
    return array_values(array_map(static fn(array $r): string => $r['agents_id'] . ':' . $r['entities_id'] . ':' . $r['old_tag'],
        array_filter($DB->tables['glpi_plugin_printgestion_tagrenames'], static fn(array $r): bool => !empty($r['agents_id']) && empty($r['date_end']))));
};
/** La sonde 12 part chez MAIRIEEXEMPLE et prend son TAG ; 13 et 14 restent chez CABINETDEMO, qui garde le sien. */
$alone = static function () use ($reset, $T, $setAgent): void {
    $reset();
    $T::follow(12, 9, 'MAIRIE', ['CABINET']);
    $setAgent(12, ['entities_id' => 9]);
};
$alone();
$check('ancien TAG gardé par son entité : la sonde seule est traduite, pas les autres PC, ni un PC inconnu', [$rule('CABINET'), $rule('cabinet'), $rule('CABINET', 'PC-13'), $rule('CABINET', 'PC-14'), $rule('CABINET', 'PC-NEUF'), $rule('CABINET', '')],
    [['tag' => 'MAIRIE'], ['tag' => 'MAIRIE'], [], [], [], []]);
$check('elle seule reçoit le nouveau TAG ; sans dire quelle sonde, rien', [$T::getOrder(9, 'CABINET', 12), $T::getOrder(9, 'CABINET', 20), $T::getOrder(9, 'CABINET'), $T::getOrder(5, 'CABINET', 13)], [['value' => 'MAIRIE', 'from' => 'CABINET'], null, null, null]);
$check('pas encore rangée dans la cible : rien ne lui est envoyé (reprise en cours), mais elle y est menée', [$setAgent(12, ['entities_id' => 5]) ?? $T::getOrder(5, 'CABINET', 12), PluginPrintgestionProbemove::$states = [12 => ['target' => 9, 'finished' => null]], $rule('CABINET')],
    [null, [12 => ['target' => 9, 'finished' => null]], ['tag' => 'MAIRIE']]);
PluginPrintgestionProbemove::$states = [12 => ['target' => 9, 'finished' => '2026-12-01 08:00:00']];
$check('déplacement fini, remise à la main dans l\'entité de l\'ancien TAG : elle y reste', $rule('CABINET'), []);
$alone();
$check('l\'entité ne parle pas d\'un changement qui n\'est pas le sien', [$T::getEntityLine(9), $T::getEntityLine(5)], [null, null]);
$contact(12, 'CABINET-X');
$check('un autre TAG que le nouveau : pas une réception', $open(), ['12:9:CABINET']);
$DB->update('glpi_agents', ['tag' => 'CABINET'], ['id' => 12]);
$contact(13, 'MAIRIE');
$check('le TAG envoyé par une autre sonde : pas une réception', $open(), ['12:9:CABINET']);
$contact(12, 'MAIRIE');
$check('reçu : l\'ancien TAG n\'est plus traduit pour elle, son entité peut le perdre', [$open(), $rule('CABINET'), $T::getOrder(9, 'MAIRIE', 12)], [[], [], null]);
$rename(5, 'NULL');
$setAgent(13, ['entities_id' => 9]);
$setAgent(14, ['entities_id' => 9]);
$check('reçu, l\'ancien TAG n\'étant plus à personne : s\'il revient sur ce PC, elle reste dans sa cible', [$rule('CABINET'), $T::getOrder(9, 'CABINET', 12)], [['tag' => 'MAIRIE'], ['value' => 'MAIRIE', 'from' => 'CABINET']]);
$rename(3, 'CABINET');
$check('reçu, puis ancien TAG repris par une autre entité : plus rien n\'est traduit ni envoyé', [$rule('CABINET'), $rule('CABINET', 'PC-NEUF'), $T::getOrder(9, 'CABINET', 12)], [[], [], null]);

$alone();
$T::follow(12, 3, 'ARRIVEES', ['CABINET', 'MAIRIE']);
$DB->update('glpi_entities', ['tag' => 'ARRIVEES'], ['id' => 3]);
PluginPrintgestionProbemove::$states = [12 => ['target' => 3, 'finished' => null]];
$check('changée de nouveau avant réception : seul le dernier changement compte, pour les deux TAG', [$open(), $rule('CABINET'), $rule('MAIRIE'), $rule('MAIRIE', 'PC-20')], [['12:3:CABINET', '12:3:MAIRIE'], ['tag' => 'ARRIVEES'], ['tag' => 'ARRIVEES'], []]);
$setAgent(12, ['entities_id' => 3]);
$check('TAG que son PC peut porter : celui que GLPI connaît, et ceux en route', $T::getPossibleTags(12, 3, 'CABINET'), ['cabinet' => 'CABINET', 'arrivees' => 'ARRIVEES', 'mairie' => 'MAIRIE']);

// Aucun TAG sur le PC.
$reset();
$setAgent(12, ['tag' => null, 'entities_id' => 9]);
$T::follow(12, 9, 'MAIRIE', ['']);
$check('PC sans TAG : reconnu à son agent, rien ne lui est envoyé ; un autre PC sans TAG : rien', [$rule(''), $rule('', 'PC-13'), $rule('', ''), $T::getOrder(9, '', 12)], [['tag' => 'MAIRIE'], [], [], null]);

// Qui compte encore sur un TAG.
$alone();
$names = static fn(array $rows): array => array_map('intval', array_column($rows, 'id'));
$check('sonde partie : elle ne compte plus sur l\'ancien TAG, les autres si', [$T::getLeaving('CABINET'), $T::getLeaving(''), $names($T::getDependents(5, 'CABINET', [])), $names($T::getDependents(5, 'CABINET', [13, 14]))], [[12], [], [13, 14], []]);
$check('dans sa cible, elle compte sur le nouveau avant même de l\'envoyer', $names($T::getDependents(9, 'MAIRIE', [20])), [12]);
$DB->tables['glpi_plugin_printgestion_probekeys'][] = ['id' => 9, 'agents_id' => 0, 'entities_id' => 5, 'computer' => 'PC-NEUF', 'last_contact' => $ago(3600)];
$DB->tables['glpi_plugin_printgestion_probekeys'][] = ['id' => 10, 'agents_id' => 0, 'entities_id' => 5, 'computer' => 'PC-VIEUX', 'last_contact' => $ago(3 * DAY_TIMESTAMP)];
$check('PC installé aujourd\'hui, pas encore inventorié : il compte ; vu il y a trois jours : non', array_column($T::getDependents(5, 'CABINET', [13, 14]), 'name'), ['PC-NEUF']);
$check('ancien TAG encore envoyé par la sonde partie : refusé à une autre entité, puis permis une fois le nouveau reçu', [
    $setAgent(13, ['tag' => 'X']) ?? $setAgent(14, ['tag' => 'X']) ?? $rename(5, 'NULL'), $create(3, 'CABINET')['ok'], $contact(12, 'MAIRIE') ?? $create(3, 'CABINET')['ok'],
], [true, false, true]);

// Oubli.
$alone();
$setAgent(12, ['entities_id' => 5]);
$T::forget(12, 9);
$check('oublié avant le départ, l\'entité ayant gardé son TAG : comme avant', [$open(), $rule('CABINET')], [[], []]);
$alone();
$T::forget(12, 9);
$check('oublié une fois partie : le changement reste', $open(), ['12:9:CABINET']);
$alone();
$setAgent(12, ['entities_id' => 5]);
$setAgent(13, ['tag' => 'X']);
$setAgent(14, ['tag' => 'X']);
$rename(5, 'NULL');
$T::forget(12, 9);
$check('oublié, le TAG déjà retiré du départ : le changement reste, sinon le PC irait dans l\'entité par défaut', [$open(), $rule('CABINET')], [['12:9:CABINET'], ['tag' => 'MAIRIE']]);

// Rien ne doit casser un inventaire.
$alone();
$DB->cut_at = $DB->writes + 2; // la première écriture est celle de l'agent
$contact(12, 'MAIRIE');
$check('réception impossible à noter : aucune exception, au journal, la traduction tient', [count(PluginPrintgestionLogger::$errors), $open(), $rule('CABINET')], [1, ['12:9:CABINET'], ['tag' => 'MAIRIE']]);
$failed = false;
$DB->cut_at = $DB->writes + 2;
try {
    $T::follow(12, 3, 'ARRIVEES', ['CABINET']);
} catch (Throwable $e) {
    $failed = true;
}
$check('changement impossible à retenir : l\'appelant le sait, il annule sa transaction', $failed, true);

// Lignes de la sonde.
$alone();
$line = static fn(bool $recent = true): array => $T::getProbeLines([12, 13, 20], $recent);
$check('en route : nommé, au prochain passage ; les autres : rien', array_map(static fn(array $l): array => [$l[0], $l[1]], $line()), [12 => ['info', 'Nouveau TAG « MAIRIE » : envoyé au prochain passage (30 minutes au plus)']]);
$DB->update('glpi_plugin_printgestion_probekeys', ['last_contact' => $ago(-5)], ['agents_id' => 12]);
$check('sonde repassée depuis', $line()[12][1], 'Nouveau TAG « MAIRIE » : envoyé, attendu au prochain contact de GLPI Agent');
$DB->tables['glpi_plugin_printgestion_probeevents'][] = ['id' => 1, 'agents_id' => 12, 'source' => 'tag', 'code' => 'ecriture', 'message' => 'Fichier en lecture seule', 'date_end' => null];
$check('fichier de configuration en lecture seule : dit', [$line()[12][0], $line()[12][1], str_contains($line()[12][2], 'Fichier en lecture seule')], ['warning', 'Nouveau TAG « MAIRIE » : pas encore pris par ce PC', true]);
$contact(12, 'MAIRIE');
$check('reçu, avec sa date', [$line()[12][0], str_starts_with($line()[12][1], 'Nouveau TAG « MAIRIE » : reçu le ' . date('Y-m-d'))], ['ok', true]);
$DB->update('glpi_plugin_printgestion_tagrenames', ['date_end' => $ago(8 * DAY_TIMESTAMP)], ['agents_id' => 12]);
$check('reçu depuis plus de sept jours : plus rien, sauf dans le suivi du déplacement', [$line(), array_keys($line(false))], [[], [12]]);

$reset();
$rename(5, 'CABINET-2');
$DB->reads = 0;
$T::getProbeLines([12]);
$one = $DB->reads;
for ($i = 100; $i < 300; $i++) {
    $DB->tables['glpi_agents'][] = ['id' => $i, 'deviceid' => 'PC-' . $i, 'entities_id' => 5, 'tag' => 'CABINET'];
}
$DB->reads = 0;
$count = count($T::getProbeLines(range(100, 299)));
$check('liste de 200 sondes : autant de requêtes que pour une', [$count, $DB->reads], [200, $one]);
for ($i = 100; $i < 300; $i++) {
    $T::follow($i, 9, 'MAIRIE', ['CABINET']);
    $setAgent($i, ['entities_id' => 9]);
}
$DB->reads = 0;
$count = count($T::getProbeLines(range(100, 299)));
$check('200 sondes qui changent chacune de TAG : pas plus de requêtes', [$count, $DB->reads <= $one], [200, true]);
$DB->reads = 0;
$T::getOrder(9, 'MAIRIE');
$check('passage d\'une sonde dont le TAG n\'a pas changé : une lecture', $DB->reads, 1);
$DB->reads = 0;
$rule('MAIRIE');
$check('équipement qui arrive avec un TAG qui n\'a pas changé : une lecture', $DB->reads, 1);

echo $FAILURES === 0 ? "\nTout est bon.\n" : "\n$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
