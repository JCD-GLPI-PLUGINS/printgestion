<?php
/**
 * Clé de sonde refusée (1.0.4) : POST adopt (agents_id, key = empreinte SHA-256 de la clé refusée) — la clé que le PC
 * de cette sonde présente devient la sienne. Administrateur de Print Gestion et droit Déploiement en modification ;
 * accès à l'entité de la sonde et conditions revérifiés par PluginPrintgestionProbekey::adopt().
 */
include('../../../inc/includes.php');

use Glpi\Exception\Http\NotFoundHttpException;

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new NotFoundHttpException();
}
Session::checkRight('plugin_printgestion_deploiement', UPDATE);

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['adopt'])) {
    throw new NotFoundHttpException();
}
// Jeton CSRF déjà validé par CheckCsrfListener avant ce fichier.
$agents_id = (int) ($_POST['agents_id'] ?? 0);
$hash      = strtolower(trim((string) ($_POST['key'] ?? '')));
if ($agents_id <= 0 || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
    throw new NotFoundHttpException();
}
$result = PluginPrintgestionProbekey::adopt($agents_id, $hash);
Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
Html::redirect(PluginPrintgestionAgentsetting::getPageURL($agents_id));
