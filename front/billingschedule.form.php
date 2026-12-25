<?php
/**
 * Print Gestion — fiche d'un envoi programmé des compteurs (Coût à la page → Envois programmés).
 *
 * Nouvel envoi ou envoi existant. Trois gestes, un bouton chacun : Enregistrer, Envoyer maintenant, Supprimer.
 * Droit de l'export Excel (Coût à la page, Créer). Jeton CSRF vérifié par GLPI avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_billing', READ);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion') || !PluginPrintgestionConfig::isFeatureEnabled('cout')
    || !PluginPrintgestionBillingschedule::canManage()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$list = PluginPrintgestionBillingschedule::getSearchURL();
$form = PluginPrintgestionBillingschedule::getFormURL();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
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
            Html::redirect($list);
        }
        // Retour à la fiche, pour corriger.
        Html::redirect($form . ($id > 0 ? '?id=' . $id : '?entities_id=' . (int) ($_POST['entities_id'] ?? -1)));
    }
    // Un envoi hors du périmètre de l'utilisateur (le client ou l'une de ses sous-entités) n'existe pas pour lui.
    $schedule = new PluginPrintgestionBillingschedule();
    if (!$schedule->getFromDB($id) || !PluginPrintgestionBillingschedule::canAccessClient((int) $schedule->fields['entities_id'])) {
        throw new \Glpi\Exception\Http\AccessDeniedHttpException();
    }
    if (isset($_POST['send_now'])) {
        if (PluginPrintgestionBillingschedule::hasUnsavedChanges($_POST, $schedule->fields)) {
            // Le rapport partirait à l'ancien destinataire, et la date d'un envoi en retard avancerait.
            Session::addMessageAfterRedirect($esc(__('Rien n\'est parti : la fiche affichée n\'était pas celle enregistrée. Enregistrez d\'abord vos modifications, puis « Envoyer maintenant ».', 'printgestion')), false, WARNING);
            Html::redirect($form . '?id=' . $id);
        }
        foreach (PluginPrintgestionBillingschedule::sendNow($id, isset($_POST['shown']) ? (string) $_POST['shown'] : null) as $result) {
            Session::addMessageAfterRedirect($esc($result['message']), false, PluginPrintgestionBillingschedule::messageLevel($result));
        }
        Html::redirect($form . '?id=' . $id);
    }
    if (isset($_POST['delete']) && $schedule->delete(['id' => $id], true)) {
        Session::addMessageAfterRedirect($esc(__('Envoi programmé supprimé.', 'printgestion')));
    }
    Html::redirect($list);
}

// Entrée de menu « Envois programmés » : fil d'Ariane et boutons natifs de GLPI (« Rechercher », « + Ajouter »).
PluginPrintgestionBillingschedule::refreshMenuOnce();
Html::header(
    __('Print Gestion — Envoi programmé', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'co_sched'
);

echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('co_sched');

$id       = (int) ($_GET['id'] ?? 0);
$schedule = new PluginPrintgestionBillingschedule();
if ($id > 0) {
    if (!$schedule->getFromDB($id) || !PluginPrintgestionBillingschedule::canAccessClient((int) $schedule->fields['entities_id'])) {
        throw new \Glpi\Exception\Http\NotFoundHttpException();
    }
    PluginPrintgestionBillingschedule::showScheduleForm($schedule->fields);
} else {
    $entities_id = isset($_GET['entities_id']) && $_GET['entities_id'] !== '' ? (int) $_GET['entities_id'] : -1;
    if ($entities_id >= 0 && (!(new Entity())->getFromDB($entities_id) || !PluginPrintgestionBillingschedule::canAccessClient($entities_id))) {
        // Une sous-entité hors périmètre : ses imprimantes ne s'affichent pas ; on dit pourquoi le client n'est pas pris.
        if (Session::haveAccessToEntity($entities_id)) {
            echo "<div class='alert alert-warning'><i class='ti ti-alert-triangle me-1'></i>" . $esc(__('Ce client a des sous-entités que vous ne voyez pas : l\'envoi les compterait. Passer en vue récursive de l\'entité, ou choisir une sous-entité.', 'printgestion')) . '</div>';
        }
        $entities_id = -1;
    }
    PluginPrintgestionBillingschedule::showScheduleForm(PluginPrintgestionBillingschedule::blank($entities_id));
}
echo '</div>';

Html::footer();
