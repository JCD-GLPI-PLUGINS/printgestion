<?php
/**
 * Déplacer une ou plusieurs sondes et tout ce qui va avec vers une autre entité (PluginPrintgestionProbemove).
 *
 * GET  agents_id (ou agents_id[] : dix sondes au plus), target : aperçu exact de ce qui sera fait ; tag_choice=change et
 *      new_tag : la sonde prend un autre TAG (sinon elle garde le sien) ; suivi=1 : suivi du dernier déplacement (toujours
 *      montré tant qu'un déplacement est interrompu).
 * POST start (agents_id, target, plan, et le choix du TAG) : lance le déplacement affiché, si son empreinte est la même ;
 *      resume (agents_id, step) : reprend à l'étape en erreur ; forget (agents_id) : oublie un déplacement
 *      interrompu, sans rien défaire.
 * Module Déploiement, droit Déploiement en modification ; les droits natifs (entités, transfert, ordinateurs,
 * agents, GLPI Inventory) et l'accès aux deux entités sont revérifiés par la classe, à l'aperçu et à chaque étape.
 * Une sonde rangée hors de l'entité active, mais dans les entités du profil : la page le dit (changer d'entité
 * active), au lieu d'une page introuvable.
 */
include('../../../inc/includes.php');

use Glpi\Exception\Http\NotFoundHttpException;

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new NotFoundHttpException();
}
Session::checkRight('plugin_printgestion_deploiement', UPDATE);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Jeton CSRF déjà validé par CheckCsrfListener avant ce fichier.
    // Six étapes (transferts natifs, tâches, plages) : jamais coupées au milieu par la limite de temps de PHP (30 s par
    // défaut) sur un serveur lent, ni par un onglet fermé.
    @set_time_limit(0);
    ignore_user_abort(true);
    $ids       = PluginPrintgestionProbemove::parseIds($_POST['agents_id'] ?? 0);
    $agents_id = $ids[0] ?? 0;
    $closed    = array_filter($ids, static fn(int $id): bool => !PluginPrintgestionProbemove::canOpen($id));
    if ($ids === [] || $closed !== []) {
        if ($ids === [] || array_filter($closed, [PluginPrintgestionProbemove::class, 'blockedByActiveEntity']) !== $closed) {
            throw new NotFoundHttpException();
        }
        // Entité active changée entre-temps (autre onglet) : rien n'est fait, la page dit quoi faire.
        Session::addMessageAfterRedirect(htmlspecialchars(__('Rien n\'a été fait : la sonde n\'est pas dans votre entité active.', 'printgestion'), ENT_QUOTES, 'UTF-8'), false, WARNING);
        Html::redirect(count($ids) === 1 ? PluginPrintgestionProbemove::getFollowUpUrl($agents_id) : PluginPrintgestionProbemove::getMoveUrl($ids, (int) ($_POST['target'] ?? 0), PluginPrintgestionProbemove::parseTagChoice($_POST)));
    }
    if (isset($_POST['start'])) {
        $result = PluginPrintgestionProbemove::start($ids, (int) ($_POST['target'] ?? 0), (string) ($_POST['plan'] ?? ''), PluginPrintgestionProbemove::parseTagChoice($_POST));
    } elseif (isset($_POST['resume'])) {
        $result = PluginPrintgestionProbemove::resume($agents_id, (int) ($_POST['step'] ?? 0));
    } elseif (isset($_POST['forget'])) {
        $result = PluginPrintgestionProbemove::forget($agents_id);
    } else {
        throw new NotFoundHttpException();
    }
    Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
    Html::redirect($result['url']);
}

$ids      = PluginPrintgestionProbemove::parseIds($_GET['agents_id'] ?? 0);
$openable = array_values(array_filter($ids, [PluginPrintgestionProbemove::class, 'canOpen']));
$inactive = array_values(array_filter(array_diff($ids, $openable), [PluginPrintgestionProbemove::class, 'blockedByActiveEntity']));
if ($openable === [] && $inactive === []) {
    throw new NotFoundHttpException();
}

Html::header(
    __('Déplacer une sonde', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'dp_probes'
);
echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('dp_probes');
try {
    if ($inactive === [] && count($ids) === 1) {
        PluginPrintgestionProbemove::showInMenu($openable[0], (int) ($_GET['target'] ?? 0), !empty($_GET['suivi']), 0, PluginPrintgestionProbemove::parseTagChoice($_GET));
    } elseif ($inactive === []) {
        PluginPrintgestionProbemove::showPage($openable, (int) ($_GET['target'] ?? 0), !empty($_GET['suivi']), count($ids) - count($openable), PluginPrintgestionProbemove::parseTagChoice($_GET));
    } else {
        // Une sonde hors de l'entité active : le dire, avec le passage en structure complète, plutôt que d'en laisser une.
        PluginPrintgestionProbemove::showActiveEntityPage(array_merge($openable, $inactive));
    }
} catch (Throwable $e) {
    PluginPrintgestionLogger::error('probemove', sprintf('Sonde %s : page du déplacement non affichée.', implode(', ', $ids)), $e);
    echo PluginPrintgestionUi::statusLine('error', __('Page du déplacement non affichée : erreur inattendue (détail dans printgestion.log). Rien n\'a été fait.', 'printgestion'));
}
echo "</div>";
Html::footer();
