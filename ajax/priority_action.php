<?php
/**
 * Actions des cartes de l'onglet « Alertes » (clic droit, bouton « ⋯ », « Réactiver ») — réponse JSON :
 *   - mute      : ne plus alerter pendant `days` jours (1 à 3650), ou définitivement (`days` = 0) ;
 *   - unmute    : réactiver une alerte masquée ;
 *   - delivered : livraison confirmée à la main (Expedition::markDeliveredManually()) ;
 *   - installed : pose confirmée à la main (Expedition::markInstalledManually()).
 * Une alerte est désignée par son type (`kind`) et son expédition (`expedition_id`). Droit Expéditions en
 * modification ; l'expédition doit être dans le périmètre de l'utilisateur.
 */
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

// Validation CSRF faite par CheckCsrfListener avant ce fichier (jeton en en-tête X-Glpi-Csrf-Token).
header('Content-Type: application/json; charset=utf-8');

$action        = (string) ($_POST['action'] ?? '');
$kind          = (string) ($_POST['kind'] ?? '');
$expedition_id = (int) ($_POST['expedition_id'] ?? 0);

// Cloisonnement client : une expédition hors du périmètre n'existe pas.
$expedition = PluginPrintgestionSecurity::getAccessibleExpedition($expedition_id);
if ($expedition === null) {
    echo json_encode(['ok' => false, 'error' => __('Expédition introuvable.', 'printgestion')]);
    exit;
}

switch ($action) {
    case 'mute':
        $days = (int) ($_POST['days'] ?? -1);
        $ok   = PluginPrintgestionPrioritymute::mute($kind, $expedition_id, $days);
        $result = ['ok' => $ok, 'error' => $ok ? '' : __('Masquage impossible : type d\'alerte ou durée invalide (1 à 3650 jours, ou définitivement).', 'printgestion')];
        break;
    case 'unmute':
        $ok     = PluginPrintgestionPrioritymute::unmute($kind, $expedition_id);
        $result = ['ok' => $ok, 'error' => $ok ? '' : __('Réactivation impossible.', 'printgestion')];
        break;
    case 'delivered':
        $result = PluginPrintgestionExpedition::markDeliveredManually($expedition_id);
        break;
    case 'installed':
        $result = PluginPrintgestionExpedition::markInstalledManually($expedition_id);
        break;
    default:
        $result = ['ok' => false, 'error' => __('Action inconnue.', 'printgestion')];
}
if ($result['ok'] && in_array($action, ['delivered', 'installed'], true)) {
    // Ligne des alertes toner de l'imprimante recalculée aussitôt (verrou, cartouche commandable).
    PluginPrintgestionAlertview::rebuild([(int) $expedition['printers_id']]);
}
echo json_encode(['ok' => (bool) $result['ok'], 'error' => (string) ($result['error'] ?? '')]);
