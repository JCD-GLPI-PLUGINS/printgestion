<?php
/**
 * Imprimantes collectées (module Collecte SNMP / Déploiement Agent) : ce que l'inventaire GLPI reçoit réellement
 * des imprimantes — l'état de la collecte dans la liste native des imprimantes (type dédié), tuiles par état,
 * prérequis, analyses de réglage pour l'administrateur. Lecture : droit Déploiement ; recalcul (POST) :
 * Déploiement en modification.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
Session::checkRight('plugin_printgestion_deploiement', READ);

// Ancien lien « ?state=… » (tuiles des alertes, favoris) : le filtre natif équivalent.
$state = (string) ($_GET['state'] ?? '');
if ($state !== '' && isset(PluginPrintgestionCollect::getStateLabels()[$state])) {
    Html::redirect(PluginPrintgestionCollectview::getStateURL($state));
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    PluginPrintgestionCollectview::processRecompute(PluginPrintgestionCollectview::getRecomputeURL('imprimantes'));
}

Html::header(
    __('Imprimantes collectées', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'dp_collect'
);
echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('dp_collect');
if ((string) ($_GET['report'] ?? '') === 'models') {
    // 1.0.3 : ce que remonte chaque modèle d'imprimante (onglet natif « Cartouches »).
    PluginPrintgestionCollectview::showInPrintersMenu('modeles', [PluginPrintgestionCartridgefill::class, 'showModelReport']);
} else {
    // Le dernier calcul, jamais refait dans la page : trop vieux, il est demandé à la tâche minute et l'écran se met
    // à jour seul. Puis la partie demandée : liste, santé ou recalcul.
    PluginPrintgestionCollectview::requestIfStale();
    PluginPrintgestionCollectview::showPage('imprimantes', (string) ($_GET['onglet'] ?? ''));
}
echo "</div>";
Html::footer();
