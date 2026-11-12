<?php
/**
 * Print Gestion — Facturation → Envois programmés des compteurs.
 *
 * La liste des envois (un par client et par cadence), puis le formulaire : nouvel envoi, ou celui qu'on modifie.
 * Trois gestes, un bouton chacun : Enregistrer, Envoyer maintenant, Supprimer. Voir : le droit de lecture du coût à
 * la page ; agir : celui de l'export Excel (Créer). Jeton CSRF vérifié par GLPI avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_billing', READ);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion') || !PluginPrintgestionConfig::isFeatureEnabled('cout')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!PluginPrintgestionBillingschedule::canManage()) {
        throw new \Glpi\Exception\Http\AccessDeniedHttpException();
    }
    $id     = (int) ($_POST['id'] ?? 0);
    $target = PluginPrintgestionBillingschedule::getPageURL();

    if (isset($_POST['save'])) {
        $result = PluginPrintgestionBillingschedule::saveFromForm($_POST, $id);
        foreach ($result['errors'] as $error) {
            Session::addMessageAfterRedirect($esc($error), false, ERROR);
        }
        foreach ($result['warnings'] as $warning) {
            Session::addMessageAfterRedirect($esc($warning), false, WARNING);
        }
        if ($result['ok']) {
            Session::addMessageAfterRedirect($esc(__('Envoi programmé enregistré.', 'printgestion')));
        } else {
            // Retour au formulaire, pour corriger sans tout ressaisir du client.
            $target = PluginPrintgestionBillingschedule::getPageURL($id > 0 ? ['id' => $id] : ['entities_id' => (int) ($_POST['entities_id'] ?? -1)]);
        }
    } elseif (isset($_POST['send_now']) || isset($_POST['delete'])) {
        // Un envoi hors du périmètre de l'utilisateur n'existe pas pour lui.
        $schedule = new PluginPrintgestionBillingschedule();
        if (!$schedule->getFromDB($id) || !Session::haveAccessToEntity((int) $schedule->fields['entities_id'])) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
        if (isset($_POST['send_now'])) {
            $result = PluginPrintgestionBillingschedule::send($id, null, true);
            Session::addMessageAfterRedirect($esc($result['message']), false, $result['ok'] ? INFO : ERROR);
        } elseif (PluginPrintgestionBillingschedule::remove($id)) {
            Session::addMessageAfterRedirect($esc(__('Envoi programmé supprimé.', 'printgestion')));
        }
    }
    Html::redirect($target);
}

Html::header(
    __('Print Gestion — Envois programmés des compteurs', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu'
);

echo "<div class='container-fluid mt-3'>";
$back = "<a href='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/dashboard_billing.php') . "' class='btn btn-sm btn-outline-secondary flex-shrink-0 align-self-center'>"
    . "<i class='ti ti-arrow-left me-1'></i>" . $esc(__('Retour à la Facturation', 'printgestion')) . '</a>';
PluginPrintgestionMenu::showTabBar('co_bill', false, '', $back);
PluginPrintgestionBillingschedule::showPage($_GET);
echo '</div>';

Html::footer();
