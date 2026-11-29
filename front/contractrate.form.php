<?php
include('../../../inc/includes.php');

Session::checkLoginUser();
// Droit natif sur les contrats ET droit du plugin (« Contrats » : créer print / éditer tarifs).
Session::checkRight('contract', UPDATE);
Session::checkRight('plugin_printgestion_contrats', UPDATE);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('contrats')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Validation CSRF faite par CheckCsrfListener (kernel Symfony) avant ce fichier.

global $DB;

$contracts_id = (int)($_POST['contracts_id'] ?? 0);
if ($contracts_id <= 0) {
    Html::back();
}

$contract = new Contract();
if (!$contract->getFromDB($contracts_id) || !PluginPrintgestionContractrate::canEditRates($contract)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

if (isset($_POST['add_rate'])) {
    $allowed = ['nb', 'color', 'both'];
    $type    = in_array($_POST['type_cout'] ?? '', $allowed, true) ? $_POST['type_cout'] : 'both';
    $rate    = (float)str_replace(',', '.', (string)($_POST['rate'] ?? '0'));
    $rate    = max(0.0, min(9999.999999, $rate));
    $actif   = ((int)($_POST['actif'] ?? 1) === 1) ? 1 : 0;
    // Applicable à partir du : le 1er du mois en cours si rien n'est saisi (un mois déjà facturé garde ses tarifs).
    $from    = PluginPrintgestionPrinterrate::parseFrom((string) ($_POST['date_start'] ?? ''));

    if ($from === false) {
        Session::addMessageAfterRedirect(htmlspecialchars(__('Applicable à partir du : une date valide.', 'printgestion'), ENT_QUOTES, 'UTF-8'), true, ERROR);
    } elseif (PluginPrintgestionContractrate::addRate($contracts_id, $type, $rate, $actif, $from) > 0) {
        Session::addMessageAfterRedirect(__('Tarif ajouté', 'printgestion'), true, INFO);
    }
}

if (isset($_POST['delete_rate'])) {
    $rate_id = (int)$_POST['delete_rate'];
    if ($rate_id > 0) {
        // Tarif déjà supprimé ou d'un autre contrat : rien n'a été supprimé, ne pas l'annoncer.
        if (PluginPrintgestionContractrate::deleteRate($contracts_id, $rate_id)) {
            Session::addMessageAfterRedirect(__('Tarif supprimé', 'printgestion'), true, INFO);
        } else {
            Session::addMessageAfterRedirect(__('Tarif introuvable sur ce contrat : rien n\'a été supprimé.', 'printgestion'), true, WARNING);
        }
    }
}

// Tarifs changés : la Facturation et ses exports recalculent au prochain affichage, sans attendre la fin du cache.
PluginPrintgestionBilling::invalidateCache();

Html::redirect(Contract::getFormURLWithID($contracts_id) . '&forcetab=' . urlencode('PluginPrintgestionContractrate$1'));
