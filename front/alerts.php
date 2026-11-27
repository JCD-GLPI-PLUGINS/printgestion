<?php
/**
 * Onglet « Alertes » du module toner : commandes non transmises aux Achats et alertes prioritaires (mauvaise
 * imprimante, livraison en retard, cartouche toujours pas changée), avec en haut un bandeau de filtres par nature
 * (PluginPrintgestionPriorityalert).
 */
include('../../../inc/includes.php');

Session::checkLoginUser();
// 1.0.3 : les erreurs d'imprimante s'y voient aussi avec le seul droit Alertes toner, les sondes avec le seul droit
// Collecte SNMP / Déploiement Agent.
if (!Session::haveRight('plugin_printgestion_expedition', READ) && !Session::haveRight('plugin_printgestion_validation', READ)
    && !Session::haveRight('plugin_printgestion_dashboard', READ) && !Session::haveRight('plugin_printgestion_deploiement', READ)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
if (!PluginPrintgestionConfig::isFeatureEnabled('toner') || !PluginPrintgestionUserpref::isEnabledByAdmin('alerts')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

Html::header(
    __('Print Gestion — Alertes', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu'
);

// Livraisons constatées depuis le dernier passage reprises maintenant : une alerte de retard déjà livrée disparaît.
PluginPrintgestionTracking::syncOnDisplay();

echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('tn_prio');

// Bandeau de filtres : ?kind=… ne garde qu'une nature d'alerte (valeur revérifiée par la classe).
if (!PluginPrintgestionPriorityalert::show(null, is_string($_GET['kind'] ?? null) ? $_GET['kind'] : '')) {
    echo PluginPrintgestionUi::emptyState(
        __('Aucune alerte : aucune commande en attente de transmission aux Achats, aucune cartouche partie vers une autre imprimante, aucune livraison ni pose en retard.', 'printgestion'),
        [
            __('Expéditions', 'printgestion')   => PLUGIN_PRINTGESTION_WEBDIR . '/front/dashboard_expeditions.php',
            __('Alertes toner', 'printgestion') => PLUGIN_PRINTGESTION_WEBDIR . '/front/dashboard_alerts.php',
        ]
    );
}

echo "</div>";
Html::footer();
