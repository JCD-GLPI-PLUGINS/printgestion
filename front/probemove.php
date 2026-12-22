<?php
/**
 * Déplacer une sonde et tout ce qui va avec vers une autre entité (PluginPrintgestionProbemove).
 *
 * GET  agents_id, target : aperçu exact de ce qui sera fait ; suivi=1 : suivi du dernier déplacement (toujours
 *      montré tant qu'un déplacement est interrompu).
 * POST start (agents_id, target, plan) : lance le déplacement affiché, si son empreinte est toujours la même ;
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
    $agents_id = (int) ($_POST['agents_id'] ?? 0);
    if (!PluginPrintgestionProbemove::canOpen($agents_id)) {
        if (!PluginPrintgestionProbemove::blockedByActiveEntity($agents_id)) {
            throw new NotFoundHttpException();
        }
        // Entité active changée entre-temps (autre onglet) : rien n'est fait, la page dit quoi faire.
        Session::addMessageAfterRedirect(htmlspecialchars(__('Rien n\'a été fait : la sonde n\'est pas dans votre entité active.', 'printgestion'), ENT_QUOTES, 'UTF-8'), false, WARNING);
        Html::redirect(PluginPrintgestionProbemove::getFollowUpUrl($agents_id));
    }
    if (isset($_POST['start'])) {
        $result = PluginPrintgestionProbemove::start($agents_id, (int) ($_POST['target'] ?? 0), (string) ($_POST['plan'] ?? ''));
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

$agents_id = (int) ($_GET['agents_id'] ?? 0);
$openable  = PluginPrintgestionProbemove::canOpen($agents_id);
if (!$openable && !PluginPrintgestionProbemove::blockedByActiveEntity($agents_id)) {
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
    if ($openable) {
        PluginPrintgestionProbemove::showPage($agents_id, (int) ($_GET['target'] ?? 0), !empty($_GET['suivi']));
    } else {
        PluginPrintgestionProbemove::showActiveEntityPage($agents_id);
    }
} catch (Throwable $e) {
    PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : page du déplacement non affichée.', $agents_id), $e);
    echo PluginPrintgestionUi::statusLine('error', __('Page du déplacement non affichée : erreur inattendue (détail dans printgestion.log). Rien n\'a été fait.', 'printgestion'));
}
echo "</div>";
Html::footer();
