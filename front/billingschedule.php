<?php
/**
 * Print Gestion — Coût à la page → Envois programmés.
 *
 * Le tableau natif des envois programmés des compteurs (recherche, tri, colonnes, actions de GLPI), avec « Ajouter »
 * au-dessus. Voir : le droit de lecture du coût à la page ; ajouter, modifier, envoyer, supprimer : celui de l'export
 * Excel (Créer).
 */
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_billing', READ);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion') || !PluginPrintgestionConfig::isFeatureEnabled('cout')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Entrée de menu « Envois programmés » : fil d'Ariane et boutons natifs de GLPI (« Rechercher », « + Ajouter »).
PluginPrintgestionBillingschedule::refreshMenuOnce();
Html::header(
    __('Print Gestion — Envois programmés', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'co_sched'
);

echo "<div class='container-fluid mt-3'>";
// L'explication tient dans la bulle d'information de la barre d'onglets, pas au milieu de l'écran.
PluginPrintgestionMenu::showTabBar('co_sched', false, __('Chaque envoi adresse à ses destinataires, à date fixe, le fichier Excel des compteurs d\'un client : les chiffres de la Facturation, plus une feuille « Compteurs » (relevés de début et de fin). Il porte sur les mois entiers qui précèdent le mois de l\'envoi.', 'printgestion'));
PluginPrintgestionBillingschedule::showList();
echo '</div>';

Html::footer();
