<?php
/**
 * Sondes (module Collecte SNMP / Déploiement Agent) : les sondes dans la liste native des Agents de GLPI (type
 * dédié, colonnes du plugin), tuiles, fiche d'une sonde. Lecture : droit Déploiement ; recalcul et fiche d'une sonde
 * (POST) : Déploiement en modification. Les actions massives sur les agents se font dans Administration > Agents,
 * qui porte les mêmes colonnes. Les imprimantes collectées ont leur propre onglet (collect.php).
 */
include('../../../inc/includes.php');

use Glpi\Exception\Http\NotFoundHttpException;

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new NotFoundHttpException();
}
Session::checkRight('plugin_printgestion_deploiement', READ);

$is_post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$source  = $is_post ? $_POST : $_GET;
$agent   = null;
if (!empty($source['id'])) {
    $agent = new Agent();
    if (!$agent->getFromDB((int) $source['id']) || !Session::haveAccessToEntity((int) $agent->fields['entities_id'])) {
        throw new NotFoundHttpException();
    }
}

if ($is_post) {
    // Jeton CSRF déjà validé par CheckCsrfListener avant ce fichier.
    Session::checkRight('plugin_printgestion_deploiement', UPDATE);
    if (isset($_POST['recompute_views'])) {
        PluginPrintgestionCollectview::processRecompute(PluginPrintgestionSonde::getSearchURL());
    }
    // 1.0.3 : la mise à jour se commande d'ici, le script de sonde l'applique à son prochain passage.
    if ($agent !== null && (isset($_POST['probe_update_now']) || isset($_POST['probe_auto']))) {
        $agents_id = (int) $agent->getID();
        if (isset($_POST['probe_update_now'])) {
            $ok      = PluginPrintgestionProbekey::askUpdateNow($agents_id);
            $message = $ok
                ? __('Mise à jour demandée : la sonde la fera à son prochain passage (30 minutes au plus), dès que l\'agent est au repos.', 'printgestion')
                : __('Cette sonde n\'a pas encore le script de sonde : posez-le d\'abord (bouton « Poser le script de sonde »).', 'printgestion');
        } else {
            $auto    = (string) $_POST['probe_auto'] === '1';
            $ok      = PluginPrintgestionProbekey::setAutoUpdate($agents_id, $auto);
            $message = !$ok
                ? __('Cette sonde n\'a pas encore le script de sonde : posez-le d\'abord (bouton « Poser le script de sonde »).', 'printgestion')
                : ($auto
                    ? __('Mise à jour automatique posée : chaque nuit à 3 h, rien à lancer sur le PC.', 'printgestion')
                    : __('Mise à jour automatique coupée : l\'agent ne se met plus à jour que sur demande (« Mettre à jour maintenant »).', 'printgestion'));
        }
        if ($ok) {
            PluginPrintgestionLogger::info('probe', sprintf('Sonde %1$s (agent %2$d) : %3$s (par %4$s).', (string) $agent->fields['name'], $agents_id, $message, getUserName((int) Session::getLoginUserID())));
        }
        Session::addMessageAfterRedirect(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), false, $ok ? INFO : ERROR);
        Html::back();
    }
    // Marquer le PC comme sonde.
    if ($agent === null || !isset($_POST['mark_probe_host'])) {
        throw new NotFoundHttpException();
    }
    $result = PluginPrintgestionAgentsetting::markProbeHost($agent);
    Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
    Html::back();
}

Html::header(
    PluginPrintgestionSonde::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'dp_probes'
);
echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('dp_probes');
if ($agent !== null) {
    PluginPrintgestionAgentsetting::showDetail($agent);
} else {
    // PC des sondes marqués d'office (statut « PC sonde », mention) : la liste montre l'état à jour.
    if (Session::haveRight('plugin_printgestion_deploiement', UPDATE)) {
        try {
            PluginPrintgestionProbe::markAll();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('sonde', 'Marquage des PC de sonde interrompu à l\'affichage de la liste.', $e);
        }
    }
    // Vues fraîches (quinze minutes au plus), puis l'onglet : tuiles, liste native des sondes.
    PluginPrintgestionCollectview::rebuildIfStale();
    PluginPrintgestionCollectview::showPage('sondes');
}
echo "</div>";
Html::footer();
