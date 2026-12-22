<?php
/**
 * « Déplacer la sonde et tout ce qui va avec vers… » (PluginPrintgestionProbemove), règles sans base de données :
 *   - nom d'une plage ou d'une tâche du plugin pour sa nouvelle entité (et noms laissés tels quels) ;
 *   - décision de l'étape TAG : à faire, déjà fait, refusé (TAG sur une troisième entité, partagé, TAG de la cible
 *     envoyé par d'autres agents) ; la même étape quand la sonde change de TAG (1.0.5) ;
 *   - acteurs d'un job de GLPI Inventory, job propre à la sonde ;
 *   - entité proposée d'office ;
 *   - empreinte de l'aperçu : stable, et changée par ce qui change le geste ;
 *   - TAG vide : entité qui serait seule à l'avoir, critère de la règle d'affectation par TAG (TAG vide refusé) ;
 *   - entité dans le profil mais hors de l'entité active (changer d'entité active suffit).
 *
 * Usage : php test_probemove.php <dossier inc/ du plugin> — code de sortie 1 au moindre échec.
 */
define('GLPI_ROOT', __DIR__);
define('PLUGIN_PRINTGESTION_WEBDIR', '/plugins/printgestion');
function __($text, $domain = '') { return $text; }
function _n($singular, $plural, $nb, $domain = '') { return $nb > 1 ? $plural : $singular; }
class CommonGLPI {}
class CommonDBTM extends CommonGLPI {}

$inc = rtrim($argv[1] ?? __DIR__ . '/../../inc', '/\\');
require $inc . '/collectsetup.class.php';
require $inc . '/agentdeploy.class.php';
require $inc . '/probemove.class.php';

$failures = 0;
$check = static function (string $what, $got, $expected) use (&$failures): void {
    $ok = $got === $expected;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'ÉCHEC') . " $what" . ($ok ? '' : "\n      attendu : " . json_encode($expected, JSON_UNESCAPED_UNICODE) . "\n      obtenu  : " . json_encode($got, JSON_UNESCAPED_UNICODE)) . "\n";
};
$M = 'PluginPrintgestionProbemove';

// ── Noms des plages et des tâches ────────────────────────────────────────────────────────────────
$src = 'Entité racine > CABINETDEMO';
$dst = 'Entité racine > MAIRIEEXEMPLE';
$check('plage : le nom de l\'entité source devient celui de la cible',
    $M::renameForTarget('Print Gestion · Entité racine > CABINETDEMO · 192.168.10.1 – 192.168.10.254', $src, $dst),
    'Print Gestion · Entité racine > MAIRIEEXEMPLE · 192.168.10.1 – 192.168.10.254');
$check('tâche : l\'entité après la méthode, le nom de la sonde gardé',
    $M::renameForTarget('Print Gestion · Relevé des niveaux · Entité racine > CABINETDEMO · PC-ACCUEIL', $src, $dst),
    'Print Gestion · Relevé des niveaux · Entité racine > MAIRIEEXEMPLE · PC-ACCUEIL');
$check('nom posé par un administrateur (sans le préfixe) : gardé',
    $M::renameForTarget('Plage du cabinet · Entité racine > CABINETDEMO · 10.0.0.0', $src, $dst),
    'Plage du cabinet · Entité racine > CABINETDEMO · 10.0.0.0');
$check('nom qui ne porte pas l\'entité source (entité renommée depuis) : gardé',
    $M::renameForTarget('Print Gestion · Entité racine > ANCIENNOM · 10.0.0.1 – 10.0.0.9', $src, $dst),
    'Print Gestion · Entité racine > ANCIENNOM · 10.0.0.1 – 10.0.0.9');
$check('entité fille de la source : pas confondue avec la source',
    $M::renameForTarget('Print Gestion · Entité racine > CABINETDEMO > Annexe · 10.0.0.1 – 10.0.0.9', $src, $dst),
    'Print Gestion · Entité racine > CABINETDEMO > Annexe · 10.0.0.1 – 10.0.0.9');
$check('nom de la source au milieu d\'un mot : pas remplacé',
    $M::renameForTarget('Print Gestion · XCABINETDEMO · 10.0.0.1 – 10.0.0.9', 'CABINETDEMO', 'MAIRIEEXEMPLE'),
    'Print Gestion · XCABINETDEMO · 10.0.0.1 – 10.0.0.9');
$check('déjà renommé (deuxième passage) : inchangé',
    $M::renameForTarget('Print Gestion · Entité racine > MAIRIEEXEMPLE · 10.0.0.1 – 10.0.0.9', $src, $dst),
    'Print Gestion · Entité racine > MAIRIEEXEMPLE · 10.0.0.1 – 10.0.0.9');
$long = $M::renameForTarget('Print Gestion · A · ' . str_repeat('x', 240), 'A', str_repeat('é', 40));
$check('nom coupé à 255 caractères', mb_strlen($long), 255);

// ── Étape TAG ────────────────────────────────────────────────────────────────────────────────────
$d = $M::decideTag('CABINETDEMO', [5], 5, 9, '', 0, 0);
$check('TAG sur la source, cible sans TAG : à faire', [$d['status'], $d['clear_source'], $d['set_target'], $d['replace']], ['todo', true, true, false]);
$d = $M::decideTag('CABINETDEMO', [9], 5, 9, 'cabinetdemo', 0, 0);
$check('TAG déjà sur la cible seule (casse différente) : déjà fait', $d['status'], 'already');
$d = $M::decideTag('CABINETDEMO', [5, 9], 5, 9, 'CABINETDEMO', 0, 0);
$check('TAG posé sur la cible à la main, encore sur la source : retirer de la source seulement', [$d['status'], $d['clear_source'], $d['set_target']], ['todo', true, false]);
$d = $M::decideTag('CABINETDEMO', [], 5, 9, '', 0, 0);
$check('TAG porté par aucune entité : posé sur la cible', [$d['status'], $d['clear_source'], $d['set_target']], ['todo', false, true]);
$d = $M::decideTag('CABINETDEMO', [5, 7], 5, 9, '', 0, 0);
$check('TAG aussi sur une troisième entité : refusé', [$d['status'], $d['blockers']], ['blocked', ['tag_elsewhere']]);
$d = $M::decideTag('CABINETDEMO', [5], 5, 9, '', 2, 0);
$check('TAG envoyé par d\'autres agents : refusé', [$d['status'], $d['blockers']], ['blocked', ['tag_shared']]);
$d = $M::decideTag('CABINETDEMO', [5], 5, 9, 'MAIRIEEXEMPLE', 0, 3);
$check('la cible a son TAG, envoyé par d\'autres agents : refusé', [$d['status'], $d['blockers']], ['blocked', ['target_tag_used']]);
$d = $M::decideTag('CABINETDEMO', [5], 5, 9, 'MAIRIEEXEMPLE', 0, 0);
$check('la cible a un TAG que personne n\'envoie : remplacé', [$d['status'], $d['replace']], ['todo', true]);
$d = $M::decideTag('  ', [], 5, 9, '', 0, 0);
$check('agent sans TAG : refusé', [$d['status'], $d['blockers']], ['blocked', ['agent_no_tag']]);
$d = $M::decideTag('CABINETDEMO', [5, 7], 5, 9, 'MAIRIEEXEMPLE', 1, 2);
$check('tous les refus à la fois', $d['blockers'], ['tag_elsewhere', 'tag_shared', 'target_tag_used']);

// Changer de TAG (1.0.5) : TAG saisi ou de la cible, pris, encore envoyé ailleurs, celui de cette sonde ou non, autres PC qui comptent dessus.
$n = static fn(...$args): array => array_values($M::decideNewTag(...$args));
$check('nouveau TAG, cible sans TAG, plus personne sur l\'ancien : posé, et l\'ancien retiré', $n('MAIRIEEXEMPLE', '', false, false, true, 0), [true, true, []]);
$check('d\'autres PC comptent encore sur l\'ancien, ou ce n\'est pas celui de la sonde : la source le garde', [$n('MAIRIEEXEMPLE', '', false, false, true, 2), $n('MAIRIEEXEMPLE', '', false, false, false, 0)], [[false, true, []], [false, true, []]]);
$check('la cible a son TAG : pris tel quel, même envoyé ailleurs', $n('MAIRIE', 'MAIRIE', false, true, true, 0), [true, false, []]);
$check('refus : vide, invalide, déjà pris, encore envoyé ailleurs', array_map(static fn(array $a): array => $M::decideNewTag(...$a)['blockers'], [
    ['  ', '', false, false, true, 0], ['MAIRIE DEMO', '', false, false, true, 0], ['AUTRECLIENT', '', true, true, true, 0], ['RESTE', '', false, true, true, 0], [str_repeat('a', 101), '', false, false, true, 0],
]), [['new_empty'], ['new_invalid'], ['new_taken'], ['new_used'], ['new_invalid']]);
$check('refus : le TAG de la cible est invalide, ou porté aussi par une autre entité', [$n('MAIRIE DEMO', 'MAIRIE DEMO', false, false, true, 0)[2], $n('MAIRIE', 'MAIRIE', true, false, true, 0)[2]], [['target_tag_invalid'], ['new_taken']]);
$check('choix reçu par la page : garder d\'office, tout le reste est ignoré', array_map([$M, 'parseTagChoice'], [
    [], ['tag_choice' => 'keep', 'new_tag' => 'X'], ['new_tag' => 'X'], ['tag_choice' => ['change']], ['tag_choice' => 'change'], ['tag_choice' => 'change', 'new_tag' => ' X '], ['tag_choice' => 'change', 'new_tag' => ['X']],
]), [null, null, null, null, '', 'X', '']);
$check('adresse de l\'aperçu : inchangée pour garder ; le choix et le TAG sinon', [$M::getMoveUrl(12, 9), $M::getMoveUrl(12, 9, ''), $M::getMoveUrl([12, 14], 9, 'A&B')], [
    '/plugins/printgestion/front/probemove.php?agents_id=12&target=9', '/plugins/printgestion/front/probemove.php?agents_id=12&target=9&tag_choice=change',
    '/plugins/printgestion/front/probemove.php?agents_id%5B%5D=12&agents_id%5B%5D=14&target=9&tag_choice=change&new_tag=A%26B',
]);

// ── Acteurs des jobs ─────────────────────────────────────────────────────────────────────────────
$check('liste de GLPI Inventory lue', $M::parseRefs('[{"Agent":"12"},{"PluginGlpiinventoryIPRange":"4"}]'), [['Agent', 12], ['PluginGlpiinventoryIPRange', 4]]);
$check('liste vide ou illisible', [$M::parseRefs(''), $M::parseRefs(null), $M::parseRefs('{oups')], [[], [], []]);
$check('job propre à la sonde', $M::isOwnActors($M::parseRefs('[{"Agent":"12"}]'), 12), true);
$check('job d\'une autre sonde', $M::isOwnActors($M::parseRefs('[{"Agent":"13"}]'), 12), false);
$check('job partagé avec un autre agent', $M::isOwnActors($M::parseRefs('[{"Agent":"12"},{"Agent":"13"}]'), 12), false);
$both = $M::parseRefs('[{"Agent":"12"},{"Agent":"14"}]');
$check('job commun à deux sondes du même geste : à elles ; un troisième acteur, ou un autre agent : non', [$M::isOwnActors($both, [12, 14]), $M::isOwnActors($both, [12, 15]), $M::isOwnActors($both, 12), $M::isOwnActors([], [12, 14])], [true, false, false, false]);
$check('sondes demandées à la page : une ou une liste, sans doublon ni valeur fausse', [$M::parseIds('12'), $M::parseIds(['14', 12, '12', 'x', -3, ['9']]), $M::parseIds('')], [[12], [12, 14], []]);
$check('job visant un groupe d\'agents', $M::isOwnActors($M::parseRefs('[{"PluginGlpiinventoryDeployGroup":"2"}]'), 12), false);
$check('plage citée par un job', $M::hasRef($M::parseRefs('[{"PluginGlpiinventoryIPRange":"4"}]'), 'PluginGlpiinventoryIPRange', 4), true);

// ── Entité proposée ──────────────────────────────────────────────────────────────────────────────
$check('toutes les imprimantes dans une même autre entité : proposée', $M::proposeTarget([9 => 4], 5), 9);
$check('imprimantes dans deux entités : rien de proposé', $M::proposeTarget([9 => 4, 11 => 1], 5), 0);
$check('certaines dans la source : rien de proposé', $M::proposeTarget([9 => 4, 5 => 1], 5), 0);
$check('aucune imprimante : rien de proposé', $M::proposeTarget([], 5), 0);
$check('entité à zéro imprimante ignorée', $M::proposeTarget([9 => 3, 11 => 0], 5), 9);

// ── Empreinte de l'aperçu ────────────────────────────────────────────────────────────────────────
$plan = [
    'agents_id' => 12, 'source' => 5, 'target' => 9, 'computers_id' => 30, 'computer_entity' => 5, 'agent_entity' => 5,
    'tag' => ['value' => 'CABINETDEMO', 'clear_source' => true, 'set_target' => true, 'old_target' => ''],
    'ranges' => [4 => ['name' => 'a', 'new_name' => 'b', 'entities_id' => 5, 'todo' => true]],
    'tasks' => [], 'raccordements' => [3 => 'triggered'], 'keys' => [2], 'rights' => [],
    'steps' => [1 => ['status' => 'todo', 'blockers' => [], 'lines' => ['x']], 2 => ['status' => 'todo', 'blockers' => [], 'lines' => []]],
];
$sig   = $M::signature($plan);
$other = $plan;
$other['steps'][1]['lines'] = ['autre texte'];
$check('empreinte stable (les lignes affichées n\'y entrent pas)', $M::signature($other), $sig);
$other = $plan;
$other['computer_entity'] = 9;
$check('empreinte changée : le PC a changé d\'entité', $M::signature($other) !== $sig, true);
$other = $plan;
$other['steps'][2]['blockers'] = ['Appareils branchés'];
$check('empreinte changée : un blocage est apparu', $M::signature($other) !== $sig, true);
$other = $plan;
$other['ranges'][4]['new_name'] = 'c';
$check('empreinte changée : le nom d\'une plage a changé', $M::signature($other) !== $sig, true);
$other = $plan;
$other['target'] = 11;
$check('empreinte changée : autre cible', $M::signature($other) !== $sig, true);
$other = $plan;
$other['tag']['new'] = 'MAIRIEEXEMPLE';
$change = $M::signature($other);
$other['tag']['new'] = 'MAIRIE-2';
$check('empreinte changée : la sonde change de TAG, ou en prend un autre', [$change !== $sig, $M::signature($other) !== $change], [true, true]);

// ── TAG vide ─────────────────────────────────────────────────────────────────────────────────────
$check('aucune entité au TAG vide : rien à dire', $M::loneEmptyTag([], 5, 9, true, true), 0);
$check('une seule entité au TAG vide, ni source ni cible : signalée', $M::loneEmptyTag([7], 5, 9, true, true), 7);
$check('deux entités au TAG vide : GLPI n\'en choisit aucune, rien à dire', $M::loneEmptyTag([7, 8], 5, 9, true, true), 0);
$check('la cible au TAG vide reçoit le TAG : l\'autre devient seule', $M::loneEmptyTag([7, 9], 5, 9, true, true), 7);
$check('la cible ne reçoit pas de TAG et garde son TAG vide : deux entités, rien à dire', $M::loneEmptyTag([7, 9], 5, 9, true, false), 0);
$check('la source repasse à « aucun TAG » : plus comptée', $M::loneEmptyTag([5, 7], 5, 9, true, true), 7);
$check('identifiants en texte (lecture de la base)', $M::loneEmptyTag(['7', '7'], 5, 9, true, true), 7);
$D = 'PluginPrintgestionAgentdeploy';
$match = static function (string $pattern, string $tag): ?string {
    // Comme RuleCriteria::match (REGEX_MATCH) : motif suivi de « si », premier groupe = TAG cherché par « Entity from TAG ».
    return @preg_match_all($pattern . 'si', $tag, $results) > 0 ? (string) $results[1][0] : null;
};
$check('règle du plugin : un agent sans TAG ne la déclenche plus', $match($D::TAG_RULE_PATTERN, ''), null);
$check('règle du plugin : un TAG non vide est rendu tel quel', $match($D::TAG_RULE_PATTERN, 'MAIRIEEXEMPLE'), 'MAIRIEEXEMPLE');
$check('ancien motif : acceptait un TAG vide (le défaut corrigé)', $match($D::TAG_RULE_LOOSE_PATTERN, ''), '');
$check('ancien motif reconnu, nouveau non (correction idempotente)', [$D::isLooseTagPattern('/^(.*)$/'), $D::isLooseTagPattern(' /^(.*)$/ '), $D::isLooseTagPattern($D::TAG_RULE_PATTERN), $D::isLooseTagPattern('/^CABINET(.*)$/')], [true, true, false, false]);
$check('seule la règle créée par Print Gestion est corrigée d\'office', [$D::isOwnTagRuleName('Affectation par TAG (Print Gestion)'), $D::isOwnTagRuleName('Entité par TAG (maison)'), $D::isOwnTagRuleName('Print Gestion')], [true, false, false]);

// ── Entités du profil (ce que « Structure complète » rend actif) ──────────────────────────────────
// Profil : CABINETDEMO (5) seule, MAIRIEEXEMPLE (3) avec ses sous-entités. Entités : 0 > 3 > 7 > 9, 0 > 5 > 6.
$profile = [5 => ['id' => 5, 'name' => 'CABINETDEMO', 'is_recursive' => 0], 3 => ['id' => 3, 'name' => 'MAIRIEEXEMPLE', 'is_recursive' => 1]];
$check('entité listée par le profil', [$M::profileCovers($profile, 5, [0]), $M::profileCovers($profile, 3, [0])], [true, true]);
$check('sous-entité d\'une entité du profil donnée avec ses sous-entités', [$M::profileCovers($profile, 7, [0, 3]), $M::profileCovers($profile, 9, ['0', '3', '7'])], [true, true]);
$check('sous-entité d\'une entité du profil sans ses sous-entités : hors du profil', $M::profileCovers($profile, 6, [0, 5]), false);
$check('entité mère ou sœur : hors du profil', [$M::profileCovers($profile, 0, []), $M::profileCovers($profile, 4, [0])], [false, false]);
$check('profil vide ou illisible : hors du profil', [$M::profileCovers([], 5, [0]), $M::profileCovers([5 => 'x', ['is_recursive' => 1]], 5, [0])], [false, false]);

// ── Réglages du transfert natif ──────────────────────────────────────────────────────────────────
$o = $M::TRANSFER_OPTIONS;
$check('transfert : historique, composants, disques, ports, réservations, infos financières et lieu gardés',
    [$o['keep_history'], $o['keep_device'], $o['keep_disk'], $o['keep_networklink'], $o['keep_reservation'], $o['keep_infocom'], $o['keep_location']],
    [1, 1, 1, 2, 1, 1, 1]);
$check('transfert : tickets déplacés avec le PC', $o['keep_ticket'], 2);
$zero = [];
foreach ($o as $key => $value) {
    if (str_starts_with($key, 'clean_') && $value !== 0) {
        $zero[] = $key;
    }
}
$check('transfert : aucun nettoyage demandé', $zero, []);
$check('transfert : ni logiciels, ni contrats, ni documents, ni certificats emportés',
    [$o['keep_software'], $o['keep_contract'], $o['keep_document'], $o['keep_certificate'], $o['keep_supplier'], $o['keep_contact']],
    [0, 0, 0, 0, 0, 0]);
$check('transfert : appareils branchés laissés en place (lien retiré, appareil ni emporté ni supprimé)',
    [$o['keep_dc_monitor'], $o['keep_dc_printer'], $o['keep_dc_peripheral'], $o['keep_dc_phone'], $o['clean_dc_monitor'], $o['clean_dc_printer'], $o['clean_dc_peripheral'], $o['clean_dc_phone']],
    [0, 0, 0, 0, 0, 0, 0, 0]);

// ── Entité de départ : où la sonde est partie ─────────────────────────────────────────────────
$d = static fn(int $agent, int $source, int $target, ?string $finished): array => ['agents_id' => $agent, 'source' => $source, 'target' => $target, 'finished' => $finished];
$check('départ : dernier déplacement terminé parti de l\'entité',
    $M::pickDeparture([$d(1, 5, 6, '2026-12-01 10:00:00'), $d(2, 5, 7, '2026-12-02 10:00:00'), $d(3, 8, 9, '2026-12-03 10:00:00')], 5)['target'], 7);
$check('départ : déplacement interrompu ignoré', $M::pickDeparture([$d(1, 5, 6, null)], 5), null);
$check('déplacement arrêté en route : seulement s\'il a pris le TAG de cette entité', [
    $M::pickHalted([$d(1, 5, 6, null)], 5), $M::pickHalted([['tag' => ['clear_source' => true]] + $d(1, 5, 6, null)], 6), $M::pickHalted([['tag' => ['clear_source' => true]] + $d(1, 5, 6, '2026-12-01 10:00:00')], 5),
    $M::pickHalted([['tag' => ['clear_source' => true]] + $d(1, 5, 6, null)], 5)['target'] ?? null,
], [null, null, null, 6]);
$check('départ : une sonde revenue depuis efface le message', $M::pickDeparture([$d(1, 5, 6, '2026-12-01 10:00:00'), $d(2, 6, 5, '2026-12-02 10:00:00')], 5), null);
$check('départ : arrivée plus ancienne sans effet', $M::pickDeparture([$d(1, 6, 5, '2026-12-01 10:00:00'), $d(2, 5, 7, '2026-12-02 10:00:00')], 5)['target'], 7);
$check('départ : entité jamais quittée', $M::pickDeparture([$d(1, 5, 6, '2026-12-01 10:00:00')], 6), null);

echo $failures === 0 ? "\nTout est bon.\n" : "\n$failures échec(s).\n";
exit($failures === 0 ? 0 : 1);
