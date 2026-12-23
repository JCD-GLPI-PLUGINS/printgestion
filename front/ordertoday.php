<?php
/**
 * Print Gestion — Commande du jour.
 *
 * Toutes les cartouches en alerte prêtes à partir, en une seule commande, sans les cocher une à une dans la liste des
 * alertes. Deux étapes : la liste (toutes cochées, « Tout commander »), puis la préparation de la commande — la même
 * que « Commander » : lieux de livraison, contrôle du fichier Gesconso, références à saisir, mails — et l'envoi.
 * Même droit que « Commander » (validation, modification). Jeton CSRF vérifié par GLPI avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_validation', UPDATE);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('toner') || !PluginPrintgestionUserpref::isEnabledByAdmin('ordertoday')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$ids = static fn($raw): array => array_values(array_unique(array_filter(array_map('intval', (array) $raw), static fn(int $id) => $id > 0)));

if (isset($_POST['send_order'])) {
    $result = PluginPrintgestionAlertview::orderLines(array_slice($ids($_POST['ids'] ?? []), 0, PluginPrintgestionAlertview::TODAY_MAX), $_POST);
    foreach ($result['messages'] as $message) {
        Session::addMessageAfterRedirect($esc($message), false, $result['ok'] ? INFO : ERROR);
    }
    // Commande partie : retour aux alertes (le téléchargement du fichier Gesconso y part s'il a été demandé).
    Html::redirect($result['ok'] ? PluginPrintgestionAlertview::getSearchURL() : PluginPrintgestionAlertview::getTodayURL());
}

// Même précaution que l'écran des alertes : un BL signé pas encore repris ferait proposer une cartouche déjà livrée.
PluginPrintgestionTracking::syncOnDisplay();

Html::header(
    __('Print Gestion — Commande du jour', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu'
);

echo "<div class='container-fluid mt-3'>";
$back = "<a href='" . $esc(PluginPrintgestionAlertview::getSearchURL()) . "' class='btn btn-sm btn-outline-secondary flex-shrink-0 align-self-center'>"
    . "<i class='ti ti-arrow-left me-1'></i>" . $esc(__('Retour aux alertes', 'printgestion')) . '</a>';
PluginPrintgestionMenu::showTabBar('tn_alerts', false, '', $back);

$chosen = array_slice($ids($_GET['ids'] ?? []), 0, PluginPrintgestionAlertview::TODAY_MAX);
if (isset($_GET['prepare']) && $chosen !== []) {
    PluginPrintgestionAlertview::showOrderTodayConfirm($chosen, PluginPrintgestionAlertview::companionKeys($_GET['also'] ?? []));
} else {
    if (isset($_GET['prepare'])) {
        echo "<div class='alert alert-warning'>" . $esc(__('Aucune cartouche cochée.', 'printgestion')) . '</div>';
    }
    PluginPrintgestionAlertview::showOrderToday(!empty($_GET['watch']));
}
echo '</div>';

Html::footer();
