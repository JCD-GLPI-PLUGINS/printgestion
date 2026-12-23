<?php
/**
 * Onglet « Alertes » du module toner, en trois parties dans un menu à gauche (PluginPrintgestionPriorityalert) :
 * imprimantes (liste native de ce qu'elles signalent), envois (commandes non transmises aux Achats, retards, mauvaise
 * imprimante) et sondes en difficulté.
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

// ?onglet=… : la partie ; ?kind=… : une nature d'alerte, qui ouvre la sienne (valeurs revérifiées par la classe).
PluginPrintgestionPriorityalert::showPage(
    is_string($_GET['onglet'] ?? null) ? $_GET['onglet'] : '',
    is_string($_GET['kind'] ?? null) ? $_GET['kind'] : ''
);

echo "</div>";
Html::footer();
