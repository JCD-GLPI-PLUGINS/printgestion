<?php
/**
 * État du recalcul des vues « Sondes » et « Imprimantes collectées » (lecture seule, JSON), interrogé par ces deux
 * écrans pendant qu'un recalcul demandé attend ou tourne : l'écran se recharge quand `pending` repasse à null, et
 * lance le relais (collect_rebuild.php) quand `relay` passe à vrai (la tâche minute n'a pas pris la demande).
 */
include('../../../inc/includes.php');

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Plugin not active']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if (!Session::haveRight('plugin_printgestion_deploiement', READ)) {
    PluginPrintgestionSecurity::denyJson();
}

echo json_encode([
    'ok'      => true,
    'pending' => PluginPrintgestionCollectview::getPendingRequest(),
    'relay'   => PluginPrintgestionCollectview::needsRelay(),
]);
