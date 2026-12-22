<?php
/**
 * Relais du recalcul des vues « Sondes » et « Imprimantes collectées » quand la tâche PrintgestionRebuildAlerts ne
 * passe pas (cron système absent alors que la tâche est en mode CLI) : une demande que la tâche n'a pas prise depuis
 * Collectview::RELAY_AFTER_SECONDS.
 *
 * Appelé une fois par l'écran, sans attendre la réponse : le calcul tourne dans CETTE requête, à part. La session est
 * libérée tout de suite (sinon chaque page de l'utilisateur attendrait la fin du calcul), le calcul continue si
 * l'onglet se ferme. Verrou de Collectview::rebuild() : jamais deux calculs en même temps, tâche ou relais.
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

// POST (jeton CSRF en en-tête, vérifié par GLPI) et droit de lecture du module : la demande a déjà été posée (bouton d'un
// utilisateur qui pouvait recalculer, ou vue trop vieille) ; ce relais ne fait que la traiter, une fois son délai passé.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}
if (!Session::haveRight('plugin_printgestion_deploiement', READ)) {
    PluginPrintgestionSecurity::denyJson();
}
if (!PluginPrintgestionCollectview::needsRelay()) {
    echo json_encode(['ok' => true, 'done' => null]);
    exit;
}

session_write_close();
ignore_user_abort(true);
@set_time_limit(0);

PluginPrintgestionLogger::info('collectview', sprintf(
    'Recalcul demandé des vues Sondes et Imprimantes collectées lancé par l\'écran de %s (la tâche PrintgestionRebuildAlerts ne l\'avait pas pris).',
    getUserName((int) Session::getLoginUserID())
));
try {
    $done = PluginPrintgestionCollectview::processRequest();
} catch (Throwable $e) {
    // Déjà au journal (Collectview::doRebuild) : l'écran garde l'état précédent et le signale.
    echo json_encode(['ok' => false, 'error' => 'Rebuild failed']);
    exit;
}

echo json_encode(['ok' => true, 'done' => $done]);
