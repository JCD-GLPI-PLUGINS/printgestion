<?php
/**
 * Onglet « Déploiement Agent » d'une entité que sa sonde a quittée (1.0.5), affiché pour de vrai sur la base simulée
 * (fakeglpi.php) :
 *   - TAG parti avec la sonde : une information, jamais une erreur ; « Aller sur … » si l'entité s'ouvre ; ni fichier ni
 *     lien, ni ici ni par l'URL ; le nom d'une entité hors des droits n'est jamais montré ;
 *   - « Réutiliser cette entité… » : replié, un TAG proposé que createTag() accepte, jamais celui qui est parti ;
 *   - TAG créé : tout redevient normal ; entité jamais quittée : l'écran d'avant ;
 *   - TAG changé dans GLPI : une ligne dans la carte 1, sa bulle.
 *
 * Cas fictif : PC-ACCUEIL (agent 12) parti de CABINETDEMO (5) vers MAIRIEEXEMPLE (9) avec le TAG CABINETDEMO.
 *
 * Usage : php test_entite_depart.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
require __DIR__ . '/fakeglpi.php';
$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
$TMP = str_replace('\\', '/', sys_get_temp_dir()) . '/pgdepart-' . bin2hex(random_bytes(4));
mkdir($TMP . '/printgestion/agent', 0700, true);
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
define('PLUGIN_PRINTGESTION_DIR', dirname($inc));
define('GLPI_PLUGIN_DOC_DIR', $TMP);
define('CREATE', 4);
define('PURGE', 16);
define('ERROR', 2);

function getAncestorsOf($table, $id) { return (int) $id === 0 ? [] : [0 => 0]; }
class CommonGLPI {}
class Log { const HISTORY_LOG_SIMPLE_MESSAGE = 12; static function history(...$arguments) {} }
class Agent extends CommonDBTM { public static $rightname = 'agent'; }
class Computer extends CommonDBTM { public static $rightname = 'computer'; }
class Transfer extends CommonDBTM { public static $rightname = 'transfer'; }
class RuleImportEntity extends CommonDBTM { static function getFormURLWithID($id) { return "/front/rule.php?id=$id"; } }
class Entity extends CommonDBTM {
    static function getTable($classname = null) { return 'glpi_entities'; }
    static function getFormURLWithID($id) { return "/front/entity.form.php?id=$id"; }
}
class Config {
    static function getTable() { return 'glpi_configs'; }
    static function getConfigurationValue($context, $name) { return '0'; }
    static function getConfigurationValues($context, array $names = []) { return ['auth_required' => 'none']; }
}
// Les autres blocs de l'onglet, réduits à leur place.
class PluginPrintgestionConfighealth {
    const STATE_ERROR = 'error';
    static function getChecks(): array { return [['key' => 'cron', 'state' => 'error', 'label' => 'Cron', 'status' => '', 'breaks' => '', 'fix' => '', 'url' => '']]; }
}
class PluginPrintgestionCollectsetup { static function isAvailable(): bool { return false; } }
class PluginPrintgestionCollectfrequency { static function showForEntity($entity): void { echo '[bloc 4]'; } }
class PluginPrintgestionRaccordement extends CommonDBTM {
    const IPS_TABLE        = 'glpi_plugin_printgestion_raccordementips';
    const STATUS_ABANDONED = 'abandoned';
    static function showForEntity($entity): void { echo '[bloc 3]'; }
}
class PluginPrintgestionProbe { static function isUsedByPrintgestion(int $agents_id): bool { return true; } }
class PluginPrintgestionAgentsetting {
    static function getHostName(array $agent): string { return 'PC-ACCUEIL'; }
    static function getPageURL(?int $agents_id = null): string { return '/front/sondes.php?id=' . $agents_id; }
}
class PluginPrintgestionNotify { static function isActive(string $itemtype, string $event): bool { return true; } }

foreach (['agentdeploy', 'ui', 'probekey', 'probemove', 'tagrename', 'agenttoken', 'installlink'] as $name) {
    require_once $inc . '/' . $name . '.class.php';
}

$FAILURES = 0;
$check    = fake_check();
$D        = 'PluginPrintgestionAgentdeploy';
$M        = 'PluginPrintgestionProbemove';

/** Trois clients au TAG posé, la règle d'affectation active ; pas encore de déplacement. */
$reset = static function (): void {
    global $DB, $CFG_GLPI;

    fake_reset();
    $CFG_GLPI = ['url_base' => 'https://glpi.example.org', 'use_notifications' => 1, 'notifications_mailing' => 1];
    PluginPrintgestionConfig::$values = ['agent_version' => '1.20'];
    $_SESSION['glpiactiveprofile']    = ['entities' => [['id' => 5, 'is_recursive' => 0], ['id' => 9, 'is_recursive' => 0]]];
    $client = static fn(int $id, string $name, ?string $tag): array => ['id' => $id, 'entities_id' => 0, 'name' => $name, 'completename' => 'Racine > Clients > ' . $name, 'tag' => $tag];
    $DB->tables = [
        'glpi_entities'      => [['id' => 0, 'entities_id' => null, 'name' => 'Racine', 'completename' => 'Racine', 'tag' => null],
            $client(5, 'CABINETDEMO', 'CABINETDEMO'), $client(9, 'MAIRIEEXEMPLE', null), $client(99, 'REVENDEUR DEMO', 'REVENDEUR')],
        'glpi_agents'        => [['id' => 12, 'name' => 'PC-ACCUEIL', 'deviceid' => 'PC-ACCUEIL', 'entities_id' => 5, 'tag' => 'CABINETDEMO']],
        'glpi_rules'         => [['id' => 1, 'name' => 'Entity from TAG', 'ranking' => 1, 'is_active' => 1, 'sub_type' => 'RuleImportEntity']],
        'glpi_ruleactions'   => [['id' => 1, 'rules_id' => 1, 'field' => '_affect_entity_by_tag']],
        'glpi_rulecriterias' => [['id' => 1, 'rules_id' => 1, 'criteria' => 'tag']],
        'glpi_configs' => [], 'glpi_logs' => [], 'glpi_computers' => [], 'glpi_plugin_printgestion_raccordements' => [], 'glpi_plugin_printgestion_raccordementips' => [],
        'glpi_plugin_printgestion_probekeys' => [], 'glpi_plugin_printgestion_tagrenames' => [],
        'glpi_plugin_printgestion_installkeys' => [], 'glpi_plugin_printgestion_installlinks' => [],
    ];
};
/** La sonde part de l'entité 5 avec son TAG, comme « Déplacer vers… » le laisse. */
$move = static function (int $target = 9, string $date = '2026-12-21 18:30:00') use ($reset): void {
    global $DB;

    $reset();
    $DB->update('glpi_entities', ['tag' => null], ['id' => 5]);
    $DB->update('glpi_entities', ['tag' => 'CABINETDEMO'], ['id' => $target]);
    $DB->update('glpi_agents', ['entities_id' => $target], ['id' => 12]);
    $DB->insert('glpi_configs', ['context' => 'plugin:printgestion', 'name' => 'probe_move_12', 'value' => json_encode([
        'agents_id' => 12, 'source' => 5, 'target' => $target, 'tag' => ['value' => 'CABINETDEMO', 'clear_source' => true], 'finished' => $date,
    ])]);
};
$entity = static function (int $id = 5): Entity { $entity = new Entity(); $entity->getFromDB($id); return $entity; };
$screen = static function () use ($D, $entity): string { ob_start(); $D::showForEntity($entity()); return html_entity_decode((string) ob_get_clean(), ENT_QUOTES); };
/** Les parties attendues qui manquent, et les parties interdites qui sont là. */
$look   = static fn(string $html, array $with, array $without): array => [
    array_values(array_filter($with, static fn(string $part): bool => !str_contains($html, $part))), array_values(array_filter($without, static fn(string $part): bool => str_contains($html, $part))),
];
$button = "<a class='btn btn-primary' href='/front/entity.form.php?id=9&forcetab=PluginPrintgestionAgentdeploy%241'>";
$files  = ['agentdeploy.download.php?entities_id=5&os=windows\'', 'Partager un lien', 'Comment lancer le fichier'];
$red    = ['text-danger', 'alert-danger', 'Configuration incomplète', 'Rien ne remontera', 'Mode local'];

// ── Entité quittée ────────────────────────────────────────────────────────────
$move();
$html = $screen();
$check('sonde partie : une information et « Aller sur », ni rouge, ni fichier, ni lien ; le reste de l\'onglet est là', $look($html,
    ['La sonde de cette entité a été déplacée vers « MAIRIEEXEMPLE » le 21/12/2026.', $button, 'Aller sur MAIRIEEXEMPLE', "title='Racine > Clients > MAIRIEEXEMPLE'", 'Pas de TAG : la sonde a été déplacée', '[bloc 3]', '[bloc 4]'],
    array_merge($files, $red)), [[], []]);
$fold = (string) strstr($html, '<details');
$check('« Réutiliser cette entité… » : replié, le formulaire du TAG dedans seulement, une seule action en avant', [
    preg_match("/<details class='[^']*'><summary[^>]*>Réutiliser cette entité…</", $fold), substr_count($html, "name='create_tag'"), substr_count($fold, "name='create_tag'"), substr_count($html, 'btn btn-primary'),
    str_contains($fold, "value='CABINETDEMO-2'"),
], [1, 1, 1, 1, true]);
$check('retirer l\'agent d\'un PC : toujours possible, ce menu n\'existe nulle part ailleurs', str_contains($html, 'os=windows-retrait'), true);
$check('la raison partout où le fichier se demande, URL et lien compris', [
    $D::getDeployBlockers($entity()), $D::buildWindowsSingleFile($entity())['ok'], PluginPrintgestionInstalllink::createFor($entity(), 'contact@example.org', '')['ok'], $DB->tables['glpi_plugin_printgestion_installkeys'],
], [['La sonde de cette entité a été déplacée vers « MAIRIEEXEMPLE » le 21/12/2026. Installez depuis cette entité-là.'], false, false, []]);

Session::$denied = ['plugin_printgestion_config'];
$check('technicien : le même écran, sans le détail technique', $look($screen(), ['déplacée vers « MAIRIEEXEMPLE »', $button, 'Réutiliser cette entité…'], [...$files, ...$red, 'data-pg-admin']), [[], []]);
Session::$denied = ['plugin_printgestion_deploiement'];
$check('sans le droit de retirer une sonde : pas de menu', str_contains($screen(), '-retrait'), false);
$DB->update('glpi_entities', ['name' => 'MAIRIE <b>"EXEMPLE"</b>'], ['id' => 9]);
ob_start();
$D::showForEntity($entity());
$check('nom de l\'entité cible échappé', str_contains((string) ob_get_clean(), '<b>'), false);

// ── La cible telle qu'elle est maintenant, et ce que l'utilisateur en voit ────
$move();
Session::$inactive = [9];
$html = $screen();
$check('cible dans le profil, pas dans l\'entité active : nommée, pas de bouton, la bulle dit quoi faire', $look($html, ['vers « MAIRIEEXEMPLE »', 'Changez d\'entité', 'Réutiliser cette entité…'], ['Aller sur', ...$files, ...$red]), [[], []]);
$move(99);
$html = $screen();
$check('cible hors des droits : ni nom ni bouton', $look($html, ['le 21/12/2026 vers une entité hors de vos droits.', 'Réutiliser cette entité…'], ['Aller sur', 'REVENDEUR', ...$files, ...$red]), [[], []]);
$reset();
$DB->update('glpi_entities', ['tag' => 'REVENDEUR'], ['id' => 5]);
Session::$denied = ['plugin_printgestion_config'];
$html = $screen();
$check('TAG déjà porté par une entité hors des droits : dit, sans la nommer', $look($html, ['déjà utilisé par l\'entité « une entité hors de vos droits »'], ['REVENDEUR DEMO']), [[], []]);
$move();
$DB->delete('glpi_entities', ['id' => 9]);
$html = $screen();
$check('cible supprimée depuis : le message, sans bouton', $look($html, ['le 21/12/2026 vers une entité supprimée depuis.', 'Réutiliser cette entité…'], ['Aller sur', ...$files, ...$red]), [[], []]);
$move();
Session::$can_update = false;
$check('sans le droit de modifier l\'entité : pas de « Réutiliser »', $look($screen(), ['déplacée vers « MAIRIEEXEMPLE »', $button], ['Réutiliser', 'create_tag', ...$files, ...$red]), [[], []]);

// ── Retour à la normale ───────────────────────────────────────────────────────
foreach ($D::getAssets('1.20') as $spec) {
    $content = $spec['magic'] . ' installeur fictif';
    file_put_contents($D::getCacheDir() . '/' . $spec['file'], $content);
    file_put_contents($D::getCacheDir() . '/' . $spec['meta'], json_encode(['version' => '1.20', 'file' => $spec['file'], 'size' => strlen($content), 'sha256' => hash('sha256', $content)]));
}
$move();
$check('réutilisée avec le TAG qui est parti : refusé, la sonde le porte ailleurs', $D::createTag(5, 'CABINETDEMO')['ok'], false);
$created         = $D::createTag(5, 'CABINETDEMO-2');
Session::$denied = ['plugin_printgestion_config'];
$html            = $screen();
$check('TAG créé : fichiers et lien reviennent, plus un mot du départ', [$created['ok'], $look($html, ['Rattachement : correct', ...$files], ['déplacée', 'Réutiliser', 'Aller sur', 'text-danger', 'disabled'])[0],
    $look($html, [], ['déplacée', 'Réutiliser', 'Aller sur', 'disabled'])[1], $D::getDeployBlockers($entity())], [true, [], [], []]);
$again = $D::createTag(5, 'AUTRE-TAG');
$check('formulaire resté ouvert dans un autre onglet : le TAG posé entre-temps n\'est pas remplacé, renvoyé tel quel il est accepté', [
    $again['ok'], str_contains($again['message'], 'a déjà le TAG « CABINETDEMO-2 »'), $DB->row('glpi_entities', 5)['tag'], $D::createTag(5, 'cabinetdemo-2')['ok'],
], [false, true, 'CABINETDEMO-2', true]);
$reset();
$DB->update('glpi_entities', ['tag' => null], ['id' => 5]);
$html = $screen();
$check('entité sans TAG que rien n\'a quittée : l\'écran d\'avant, bloqué et expliqué', $look($html, ['TAG de l\'entité absent', 'Configuration incomplète', "name='create_tag'", 'disabled'], ['déplacée', 'Réutiliser', '<details']), [[], []]);

// ── Déplacement arrêté en route : TAG parti, sonde pas encore ─────────────────
$move(9, '');
$html = $screen();
$fold = (string) strstr($html, '<details');
$check('déplacement arrêté : le reprendre d\'abord, ni alarme, ni fichier, ni « Aller sur » ; « Créer le TAG » replié', $look($html,
    ['Le déplacement de la sonde de cette entité vers « MAIRIEEXEMPLE » n\'est pas terminé.', "<a class='btn btn-primary' href='/plugins/printgestion/front/probemove.php?agents_id=12&suivi=1'>", 'Pas de TAG : déplacement de la sonde à terminer'],
    ['Aller sur', 'a été déplacée', 'TAG de l\'entité absent', ...$files, ...$red]), [[], []]);
$check('déplacement arrêté : une seule action en avant', [substr_count($html, 'btn btn-primary'), substr_count($html, "name='create_tag'"), substr_count($fold, "name='create_tag'")], [1, 1, 1]);
$check('déplacement arrêté : la raison dite aussi par l\'URL', $D::getDeployBlockers($entity()), ['Le déplacement de la sonde de cette entité vers « MAIRIEEXEMPLE » n\'est pas terminé.']);

$move();
$DB->insert('glpi_configs', ['context' => 'plugin:printgestion', 'name' => 'probe_move_13', 'value' => json_encode(['agents_id' => 13, 'source' => 9, 'target' => 5, 'tag' => ['value' => 'AUTRE'], 'finished' => '2026-12-22 09:00:00'])]);
$check('une sonde est arrivée depuis : plus de message de départ', [$M::getDeparture(5), str_contains($screen(), 'déplacée vers')], [null, false]);

// ── TAG proposé ───────────────────────────────────────────────────────────────
$move();
$check('TAG proposé : libre, sinon « -2 », « -3 »…', [$D::proposeTag('Nouveau client', 5), $D::proposeTag('Cabinet démo', 5), $D::proposeTag('Revendeur', 5)], ['NOUVEAUCLIENT', 'CABINETDEMO-2', 'REVENDEUR-2']);
$DB->update('glpi_entities', ['tag' => 'CABINETDEMO-2'], ['id' => 99]);
$DB->insert('glpi_agents', ['name' => 'PC-COMPTA', 'deviceid' => 'PC-COMPTA', 'entities_id' => 9, 'tag' => 'CABINETDEMO-3']);
$proposed = $D::proposeTag('CABINETDEMO', 5, 'CABINETDEMO');
$check('ni pris, ni encore envoyé par un PC d\'une autre entité : createTag() l\'accepte', [$proposed, $D::createTag(5, $proposed)['ok']], ['CABINETDEMO-4', true]);
$DB->update('glpi_entities', ['tag' => 'MAIRIE'], ['id' => 9]);
$DB->update('glpi_agents', ['tag' => 'MAIRIE'], ['id' => 12]);
$check('jamais celui qui est parti, même redevenu libre', [$D::proposeTag('CABINETDEMO', 5), $D::proposeTag('CABINETDEMO', 5, 'CabinetDemo ')], ['CABINETDEMO', 'CABINETDEMO-4']);
$DB->update('glpi_entities', ['tag' => null], ['id' => 99]);
$check('nom sans lettre ni chiffre : rien à proposer ; nom très long : cent caractères au plus', [$D::proposeTag('—', 5), strlen($D::proposeTag(str_repeat('A', 200), 5, str_repeat('A', 95)))], ['', 97]);

// ── TAG de l'entité changé dans GLPI ──────────────────────────────────────────
$reset();
$DB->update('glpi_entities', ['tag' => 'CABINET-NEUF'], ['id' => 5]);
$DB->insert('glpi_plugin_printgestion_tagrenames', ['entities_id' => 5, 'old_tag' => 'CABINETDEMO', 'new_tag' => 'CABINET-NEUF', 'users_id' => 7, 'date_creation' => date('Y-m-d H:i:s', time() - 600)]);
$DB->insert('glpi_plugin_printgestion_probekeys', ['agents_id' => 12, 'entities_id' => 5, 'computer' => 'PC-ACCUEIL', 'sonde_version' => 5, 'last_contact' => date('Y-m-d H:i:s', time() - 900)]);
Session::$denied = ['plugin_printgestion_config'];
$html            = $screen();
$line            = strpos($html, 'Nouveau TAG : reçu par 0 sonde sur 1');
$check('TAG changé : une ligne dans la carte 1, le détail en bulle pour tout le monde', [$line !== false && $line < strpos($html, '2. Télécharger'), preg_match("/title='TAG « CABINETDEMO » changé en « CABINET-NEUF »/", $html)], [true, 1]);
$DB->tables['glpi_plugin_printgestion_tagrenames'] = [];
$check('rien de changé : aucune ligne', str_contains($screen(), 'Nouveau TAG'), false);
$check('aucune erreur technique journalisée', PluginPrintgestionLogger::$errors, []);

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($TMP, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $path) {
    $path->isDir() ? @rmdir((string) $path) : @unlink((string) $path);
}
@rmdir($TMP);

echo $FAILURES === 0 ? "Tout est bon.\n" : "$FAILURES échec(s).\n";
exit($FAILURES === 0 ? 0 : 1);
