<?php
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_expedition', UPDATE);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('toner')) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Plugin not active']);
    exit;
}

// Validation CSRF faite par CheckCsrfListener avant ce fichier.

header('Content-Type: application/json; charset=utf-8');

global $DB;

$expedition_id = (int)($_POST['expedition_id'] ?? 0);
if ($expedition_id <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Invalid expedition id']);
    exit;
}

// Cloisonnement client : l'expédition doit viser une imprimante du périmètre.
$before = PluginPrintgestionSecurity::getAccessibleExpedition($expedition_id);
if ($before === null) {
    PluginPrintgestionSecurity::denyJson();
}

$allowed_statuts  = ['pending', 'shipped', 'transit', 'delivered', 'installed', 'cancelled'];
$allowed_carriers = array_merge([''], PluginPrintgestionExpedition::CARRIERS_OFFERED);
// Chronopost n'est plus proposé mais reste lisible : accepté seulement s'il était déjà là (l'historique ne se réécrit pas).
$posted_carrier  = (string) ($_POST['carrier'] ?? '');
$current_carrier = (string) ($before['transport_carrier'] ?? '');
if ($posted_carrier === 'chronopost' && $current_carrier === 'chronopost') {
    $allowed_carriers[] = 'chronopost';
}

$statut   = in_array($_POST['statut']  ?? '', $allowed_statuts, true)  ? $_POST['statut']  : null;
$carrier  = in_array($posted_carrier, $allowed_carriers, true) ? $posted_carrier : null;
$tracking = trim((string)($_POST['tracking'] ?? ''));

if ($statut === null) {
    echo json_encode(['ok' => false, 'error' => 'Invalid status']);
    exit;
}
if ($carrier === null) {
    echo json_encode(['ok' => false, 'error' => __('Transporteur non proposé : GLS, UPS ou Autre.', 'printgestion')]);
    exit;
}
// Partie (expédiée, en transit) : le transporteur et le numéro de suivi, comme « Expédiée depuis notre stock » —
// sans eux, ni suivi ni information au commercial. « Autre » (livraison directe du grossiste) peut rester sans numéro.
if (in_array($statut, ['shipped', 'transit'], true) && ($carrier === '' || ($tracking === '' && $carrier !== 'other'))) {
    echo json_encode([
        'ok'    => false,
        'error' => __('Expédiée ou en transit : choisissez le transporteur et saisissez le numéro de suivi (seul « Autre » peut rester sans numéro).', 'printgestion'),
    ]);
    exit;
}

$data = [
    'statut'            => $statut,
    'transport_carrier' => ($carrier === '' || $carrier === null) ? null : $carrier,
    'transport_number'  => $tracking !== '' ? $tracking : null,
];
// Numéro ou transporteur changé (ancien numéro corrigé, nouveau colis) : ce que les suivis disaient de l'ancien ne
// vaut plus, il est relu de zéro.
if (trim((string) ($before['transport_number'] ?? '')) !== $tracking || $current_carrier !== $carrier) {
    $data += PluginPrintgestionExpedition::trackingResetFields();
}

// Complétion automatique des dates selon le statut
if ($statut === 'shipped' && empty($before['date_shipped'])) {
    $data['date_shipped'] = date('Y-m-d H:i:s');
}
// Dates posées au passage dans le statut seulement : réenregistrer une expédition déjà livrée ou posée ne les
// déplace pas (une date de pose déplacée ferait repartir le cycle de la cartouche).
if ($statut === 'delivered' && (string) $before['statut'] !== 'delivered') {
    $data['date_delivered'] = date('Y-m-d H:i:s');
}
if ($statut === 'installed' && (string) $before['statut'] !== 'installed') {
    // Confirmation manuelle de la pose (ex. pose non détectée en SNMP) : clôt l'envoi.
    $data['date_installed'] = date('Y-m-d H:i:s');
}

try {
    $ok = $DB->update('glpi_plugin_printgestion_expeditions', $data, ['id' => $expedition_id]);
} catch (Throwable $e) {
    // Rouvrir un envoi clos alors qu'un autre est déjà en cours pour la même imprimante
    // et le même toner : refusé par la clé unique, restitué comme un refus explicite.
    if (!PluginPrintgestionExpedition::isDuplicateActiveError($e)) {
        throw $e;
    }
    PluginPrintgestionLogger::warning(
        'edit_expedition',
        sprintf('Changement de statut de l\'expédition %d refusé : un autre envoi est déjà en cours pour cette imprimante et ce toner.', $expedition_id)
    );
    echo json_encode([
        'ok'    => false,
        'error' => __('Modification refusée : un autre envoi est déjà en cours pour cette imprimante et ce toner.', 'printgestion'),
    ]);
    exit;
}

// Envoi annulé ou pose confirmée à la main : une alerte « mauvaise imprimante » qui
// proposait de le réattribuer n'a plus d'objet.
if ($ok && in_array($statut, ['cancelled', 'installed'], true)) {
    PluginPrintgestionExpedition::resolveWrongPrinterAlerts($expedition_id);
}
// Pose confirmée : cartouche neuve, sa veille « Ne plus alerter » tombe et son cycle repart de la pose.
if ($ok && $statut === 'installed' && (string) $before['statut'] !== 'installed') {
    PluginPrintgestionAlert::onInstall((int) $before['printers_id'], (string) $before['toner_property']);
}
// Départ saisi ici plutôt que par « Expédiée depuis notre stock » : la même suite (suivi au commercial, écran des
// alertes), une seule fois, au passage d'« en attente » à « partie ».
if ($ok && in_array($statut, ['shipped', 'transit'], true) && (string) $before['statut'] === 'pending') {
    PluginPrintgestionExpedition::onShipped($expedition_id);
}
// Avancement reporté aussitôt sur la demande d'envoi rattachée.
if ($ok) {
    PluginPrintgestionDemande::syncForExpedition($expedition_id);
}

echo json_encode([
    'ok'      => (bool)$ok,
    'updated' => (int)$ok,
]);
