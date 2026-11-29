<?php
/**
 * Commandes à distance d'une sonde (1.0.3) : POST send (agents_id, command, printers_id) — droit Déploiement en
 * modification et accès à l'entité de la sonde, revérifiés par PluginPrintgestionProbecommand::request() ;
 * GET download=id — le résultat d'une commande, en fichier (droit Déploiement en lecture, entité de la sonde).
 */

use Glpi\Exception\Http\NotFoundHttpException;
use Symfony\Component\HttpFoundation\Response;

include('../../../inc/includes.php');

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new NotFoundHttpException();
}
Session::checkRight('plugin_printgestion_deploiement', READ);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Jeton CSRF déjà validé par CheckCsrfListener avant ce fichier.
    Session::checkRight('plugin_printgestion_deploiement', UPDATE);
    $agents_id = (int) ($_POST['agents_id'] ?? 0);
    if ($agents_id <= 0 || !isset($_POST['send'])) {
        throw new NotFoundHttpException();
    }
    $result = PluginPrintgestionProbecommand::request($agents_id, (string) ($_POST['command'] ?? ''), (int) ($_POST['printers_id'] ?? 0));
    Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
    Html::redirect(PluginPrintgestionAgentsetting::getPageURL($agents_id) . '#pg-probe-commands');
}

$row = PluginPrintgestionProbecommand::getForUser((int) ($_GET['download'] ?? 0));
if ($row === null || (string) ($row['output'] ?? '') === '') {
    throw new NotFoundHttpException();
}
return new Response((string) $row['output'], 200, [
    'Content-Type'        => 'text/plain; charset=UTF-8',
    'Content-Disposition' => 'attachment; filename="' . PluginPrintgestionProbecommand::getFileName($row) . '"',
    'Cache-Control'       => 'private, no-store',
    'X-Content-Type-Options' => 'nosniff',
]);
