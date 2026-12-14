<?php
/**
 * Active ou coupe une notification du plugin, depuis le tableau « Notifications du plugin » de la configuration.
 * Seul l'état change, par l'enregistrement natif de GLPI (historique compris). Seules les notifications des circuits
 * du plugin sont acceptées. Rend l'état réellement enregistré.
 */

include('../../../inc/includes.php');

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')) {
    http_response_code(404);
    echo json_encode(['ok' => false]);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

$id           = (int) ($_POST['id'] ?? 0);
$circuit      = PluginPrintgestionNotify::getCircuits()[(string) ($_POST['event'] ?? '')] ?? null;
$notification = new Notification();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || $circuit === null || $id <= 0 || !$notification->getFromDB($id)
    || $notification->fields['itemtype'] !== $circuit['itemtype'] || $notification->fields['event'] !== (string) $_POST['event']) {
    http_response_code(400);
    echo json_encode(['ok' => false]);
    exit;
}

// Droit de configurer le plugin, et droit natif de modifier cette notification.
if (!Session::haveRight('plugin_printgestion_config', UPDATE) || !$notification->can($id, UPDATE)) {
    PluginPrintgestionSecurity::denyJson();
}

$wanted = (int) ($_POST['active'] ?? 0) === 1 ? 1 : 0;
$ok     = (int) $notification->fields['is_active'] === $wanted || $notification->update(['id' => $id, 'is_active' => $wanted]);
$notification->getFromDB($id);

echo json_encode(['ok' => (bool) $ok, 'active' => (int) $notification->fields['is_active'] === 1]);
