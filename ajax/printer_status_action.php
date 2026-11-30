<?php
/**
 * 1.0.3 : « Ne plus alerter » et « Réactiver » des cartes « Erreur d'imprimante » et « Sonde en difficulté » de
 * l'onglet Alertes — réponse JSON. Une alerte est désignée par sa nature (`kind` : printer_error ou probe_update) et
 * son objet (`id` : l'imprimante ou l'agent).
 *   - mute   : ne plus alerter pendant `days` jours (1 à 3650), ou définitivement (`days` = 0) ;
 *   - unmute : réactiver ;
 *   - solve, solve_all, reopen : « Solutionné » d'une ligne de l'historique d'une imprimante (`event`), de toutes celles
 *     en cours, et « Remettre en cours ».
 * Droits : Alertes toner en modification (imprimante dans le périmètre de l'utilisateur), Déploiement en
 * modification (sonde dans ses entités).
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

// Validation CSRF faite par CheckCsrfListener avant ce fichier (jeton en en-tête X-Glpi-Csrf-Token).
header('Content-Type: application/json; charset=utf-8');

$action = (string) ($_POST['action'] ?? '');
$kind   = (string) ($_POST['kind'] ?? '');
$id     = (int) ($_POST['id'] ?? 0);

$allowed = false;
if ($kind === 'printer_error') {
    $allowed = Session::haveRight('plugin_printgestion_dashboard', UPDATE) && $id > 0 && PluginPrintgestionSecurity::canAccessPrinter($id);
} elseif ($kind === 'probe_update') {
    $agent   = new Agent();
    $allowed = Session::haveRight('plugin_printgestion_deploiement', UPDATE) && $id > 0 && $agent->getFromDB($id)
        && Session::haveAccessToEntity((int) $agent->fields['entities_id']);
}
if (!$allowed) {
    echo json_encode(['ok' => false, 'error' => __('Alerte introuvable, ou droit insuffisant.', 'printgestion')]);
    exit;
}

switch ($action) {
    case 'mute':
        $ok     = PluginPrintgestionPrioritymute::mute($kind, $id, (int) ($_POST['days'] ?? -1));
        $result = ['ok' => $ok, 'error' => $ok ? '' : __('Masquage impossible : durée invalide (1 à 3650 jours, ou définitivement).', 'printgestion')];
        break;
    case 'unmute':
        $ok     = PluginPrintgestionPrioritymute::unmute($kind, $id);
        $result = ['ok' => $ok, 'error' => $ok ? '' : __('Réactivation impossible.', 'printgestion')];
        break;
    case 'solve':
    case 'solve_all':
    case 'reopen':
        $event   = (int) ($_POST['event'] ?? 0);
        $printer = new Printer();
        $ok      = $kind === 'printer_error' && $printer->getFromDB($id) && PluginPrintgestionPrinterstatus::canSolveFor($printer)
            && match ($action) {
                'solve'     => $event > 0 && PluginPrintgestionPrinterstatus::solve($id, [$event]) > 0,
                'solve_all' => PluginPrintgestionPrinterstatus::solve($id) > 0,
                'reopen'    => PluginPrintgestionPrinterstatus::reopen($id, $event),
            };
        $result  = ['ok' => $ok, 'error' => $ok ? '' : __('Rien à modifier : cette ligne n\'est plus en cours. Recharger la page.', 'printgestion')];
        break;
    default:
        $result = ['ok' => false, 'error' => __('Action inconnue.', 'printgestion')];
}
echo json_encode($result);
