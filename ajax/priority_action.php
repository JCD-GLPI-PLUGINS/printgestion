<?php
/**
 * Actions des cartes de l'onglet « Alertes » (clic droit, bouton « ⋯ », « Réactiver ») — réponse JSON :
 *   - mute      : ne plus alerter pendant `days` jours (1 à 3650), ou définitivement (`days` = 0) ;
 *   - unmute    : réactiver une alerte masquée ;
 *   - delivered : livraison confirmée à la main (Expedition::markDeliveredManually()) ;
 *   - installed : pose confirmée à la main (Expedition::markInstalledManually()) ;
 *   - direct    : livrée en direct par le grossiste (Expedition::markDirectDelivery()) ;
 *   - cancel    : annuler l'expédition, motif `reason` obligatoire (Expedition::cancel()) ;
 *   - requeue   : remettre en demande d'envoi, motif `reason` obligatoire, droit Demandes d'envoi en modification en
 *                 plus (Expedition::requeue()).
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
        if ($days === 0 && !PluginPrintgestionPrioritymute::allowsForever($kind)) {
            // Commande qui verrouille la cartouche : la masquer pour toujours la ferait oublier, verrou compris.
            $result = ['ok' => false, 'error' => __('Cette alerte ne se masque pas définitivement : la cartouche reste verrouillée tant que la commande n\'est pas réglée. Choisissez une durée.', 'printgestion')];
            break;
        }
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
    case 'direct':
        $result = PluginPrintgestionExpedition::markDirectDelivery($expedition_id);
        break;
    case 'cancel':
    case 'requeue':
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($reason === '') {
            $result = ['ok' => false, 'error' => __('Motif obligatoire : rien n\'a été modifié.', 'printgestion')];
        } elseif ($action === 'requeue') {
            $result = PluginPrintgestionDemande::canUpdate()
                ? PluginPrintgestionExpedition::requeue($expedition_id, $reason)
                : ['ok' => false, 'error' => __('Droit insuffisant : modifier les demandes d\'envoi.', 'printgestion')];
        } else {
            $result = in_array((string) $expedition['statut'], [PluginPrintgestionExpedition::STATUS_INSTALLED, PluginPrintgestionExpedition::STATUS_CANCELLED], true)
                ? ['ok' => false, 'error' => sprintf(__('Expédition #%1$d déjà %2$s : non modifiée.', 'printgestion'), $expedition_id, mb_strtolower(PluginPrintgestionExpedition::getStatusLabel((string) $expedition['statut'])))]
                : ['ok' => PluginPrintgestionExpedition::cancel($expedition_id, $reason), 'error' => ''];
        }
        break;
    default:
        $result = ['ok' => false, 'error' => __('Action inconnue.', 'printgestion')];
}
if ($result['ok'] && in_array($action, ['delivered', 'installed', 'direct', 'cancel', 'requeue'], true)) {
    // Ligne des alertes toner de l'imprimante recalculée aussitôt (verrou, cartouche commandable).
    PluginPrintgestionAlertview::rebuild([(int) $expedition['printers_id']]);
}
echo json_encode(['ok' => (bool) $result['ok'], 'error' => (string) ($result['error'] ?? '')]);
