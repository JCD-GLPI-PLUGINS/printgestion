<?php
/**
 * Forfaits mensuels d'un contrat (onglet « Coûts » de sa fiche), un bouton par action : add_fee (un forfait en plus),
 * change_fee (nouveau nom ou montant à partir d'une date), end_fee (dernier jour facturé), delete_fee (le forfait entier),
 * delete_change (un changement de montant) ; puis retour à l'onglet. Jeton CSRF vérifié par GLPI avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();
// Droit natif sur les contrats ET droit du plugin (« Contrats » : éditer les tarifs), comme les tarifs à la page.
Session::checkRight('contract', UPDATE);
Session::checkRight('plugin_printgestion_contrats', UPDATE);

if (!PluginPrintgestionConfig::isFeatureEnabled('contrats')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$action   = current(array_filter(['add_fee', 'change_fee', 'end_fee', 'delete_fee', 'delete_change'], static fn(string $name): bool => isset($_POST[$name])));
$contract = new Contract();
if ($action === false || !$contract->getFromDB((int) ($_POST['contracts_id'] ?? 0)) || !PluginPrintgestionContractrate::canEditRates($contract)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$posted    = static fn(string $name): string => is_scalar($_POST[$name] ?? null) ? (string) $_POST[$name] : '';
$fee       = (int) $posted('fee');
$unchanged = false;
$note      = '';
$errors    = match ($action) {
    'add_fee'       => PluginPrintgestionContractfee::addFee($contract, $posted('name'), $posted('amount'), $posted('date_start'), $posted('date_end')),
    'change_fee'    => PluginPrintgestionContractfee::changeFee($contract, $fee, $posted('name'), $posted('amount'), $posted('date_start'), $unchanged, $note),
    'end_fee'       => PluginPrintgestionContractfee::endFee($contract, $fee, $posted('date_end'), $note),
    'delete_fee'    => PluginPrintgestionContractfee::deleteFee($contract, $fee, $note),
    'delete_change' => PluginPrintgestionContractfee::deleteChange($contract, $fee),
};

foreach ($errors as $error) {
    Session::addMessageAfterRedirect(htmlspecialchars($error, ENT_QUOTES, 'UTF-8'), false, ERROR);
}
if ($errors === []) {
    Session::addMessageAfterRedirect(htmlspecialchars(match (true) {
        $unchanged                => __('Forfait inchangé : même nom, même montant. Pour le faire commencer plus tard, supprimez-le, puis ajoutez-le à la bonne date.', 'printgestion'),
        $action === 'add_fee'     => __('Forfait ajouté.', 'printgestion'),
        $action === 'change_fee'  => __('Forfait modifié.', 'printgestion'),
        $action === 'end_fee'     => trim($posted('date_end')) === '' ? __('Forfait sans date de fin.', 'printgestion') : __('Fin du forfait enregistrée.', 'printgestion'),
        $action === 'delete_fee'  => __('Forfait supprimé.', 'printgestion'),
        default                   => __('Changement annulé : le montant d\'avant reprend.', 'printgestion'),
    }, ENT_QUOTES, 'UTF-8'), false, INFO);
    if ((string) $note !== '') {
        Session::addMessageAfterRedirect(htmlspecialchars((string) $note, ENT_QUOTES, 'UTF-8'), false, WARNING);
    }
}
Html::redirect(Contract::getFormURLWithID((int) $contract->getID()) . '&forcetab=' . urlencode('ContractCost$1'));
