<?php
/**
 * Onglet « Coût à la page » de la fiche imprimante, un bouton par action : save_rate (tarif propre à l'imprimante),
 * reset_rate (retour au tarif du contrat), save_price (son forfait mensuel), save_contract (contrat utilisé
 * quand plusieurs sont en cours) ; puis retour à la fiche.
 * Jeton CSRF vérifié par GLPI avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();

if (!PluginPrintgestionConfig::isFeatureEnabled('cout')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$action  = current(array_filter(['save_rate', 'reset_rate', 'save_price', 'save_contract'], static fn(string $name): bool => isset($_POST[$name])));
$printer = new Printer();
if ($action === false || !$printer->getFromDB((int) ($_POST['printers_id'] ?? 0))
    || !PluginPrintgestionPrinterrate::canEditFor($printer)) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

// Un champ absent du formulaire n'est pas touché : le tarif et le forfait ont chacun le leur.
$posted = static fn(string $name): ?string => isset($_POST[$name]) ? (string) $_POST[$name] : null;
[$nb, $color, $price] = match ($action) {
    'save_rate'  => [$posted('rate_nb'), $posted('rate_color'), $posted('contract_price')],
    'reset_rate' => ['', '', null],
    'save_price' => [null, null, $posted('contract_price')],
    'save_contract' => [null, null, null],
};
$from      = (string) ($_POST['date_start'] ?? '');
$unchanged = false;
$pause     = null;
$chosen    = $posted('contracts_id');
$errors    = match (true) {
    $action !== 'save_contract'               => PluginPrintgestionPrinterrate::saveFor($printer, $nb, $color, $price, $from, $unchanged, $pause),
    $chosen === null || !ctype_digit($chosen) => [__('Choisissez un contrat, ou « Automatique ».', 'printgestion')],
    default                                   => PluginPrintgestionPrinterrate::saveContractFor($printer, (int) $chosen, $from, $unchanged),
};
$say       = static fn(string $text, int $level = INFO) => Session::addMessageAfterRedirect(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false, $level);
if (!empty($errors)) {
    foreach ($errors as $error) {
        $say($error, ERROR);
    }
} elseif ($unchanged) {
    $say(match ($action) {
        'save_price'    => __('Forfait inchangé : rien n\'a été enregistré.', 'printgestion'),
        'save_contract' => __('Contrat inchangé : ce choix est déjà enregistré (la date seule ne change pas un choix en cours).', 'printgestion'),
        default         => __('Tarif inchangé : il est déjà enregistré ainsi (la date seule ne change pas un tarif en cours).', 'printgestion'),
    });
} else {
    // Champs vidés : c'est un retrait, le message le dit.
    $emptied = static fn(?string $value): bool => trim((string) $value) === '';
    $done    = $action === 'save_rate' && $price === null && $emptied($nb) && $emptied($color) ? 'reset_rate' : $action;
    $say(sprintf(match ($done) {
        'save_rate'  => __('Tarif de l\'imprimante enregistré, à partir du %s.', 'printgestion'),
        'reset_rate' => __('Tarif propre à l\'imprimante retiré à partir du %s.', 'printgestion'),
        'save_price' => $emptied($price)
            ? __('Forfait de l\'imprimante retiré à partir du %s.', 'printgestion')
            : __('Forfait de l\'imprimante enregistré, à partir du %s.', 'printgestion'),
        'save_contract' => (int) $chosen > 0
            ? __('Contrat choisi enregistré, à partir du %s.', 'printgestion')
            : __('Choix automatique du contrat, à partir du %s.', 'printgestion'),
    }, Html::convDate(PluginPrintgestionPrinterrate::parseFrom($from)))
        . match (true) {
            $pause === null       => '',
            $pause['to'] === null => ' ' . sprintf(__('Le forfait du contrat prend le relais le %s.', 'printgestion'), Html::convDate($pause['from'])),
            default               => ' ' . sprintf(__('Pas compté du %1$s au %2$s : le contrat a un forfait ces jours-là.', 'printgestion'), Html::convDate($pause['from']), Html::convDate($pause['to'])),
        });
}
Html::back();
