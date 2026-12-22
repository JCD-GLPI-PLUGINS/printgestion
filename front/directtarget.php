<?php
/**
 * « Relever dans leur entité actuelle » (module Collecte SNMP / Déploiement Agent, 1.0.4) : aperçu des imprimantes
 * d'un raccordement que sa sonde voit sans pouvoir les relever (entité hors de portée de ses plages), ajout comme
 * cibles directes, retrait, inventaire immédiat. Lecture : droit Déploiement ; gestes (POST) : Déploiement en
 * modification et droit de modifier les imprimantes, revérifiés par PluginPrintgestionDirecttarget. L'entité du
 * raccordement est revérifiée à chaque requête.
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
$racc    = PluginPrintgestionDirecttarget::loadRaccordement((int) ($source['id'] ?? 0));
if ($racc === null) {
    throw new NotFoundHttpException();
}
$page = PluginPrintgestionDirecttarget::getUrl((int) $racc->getID());

if ($is_post) {
    // Jeton CSRF déjà validé par CheckCsrfListener avant ce fichier.
    Session::checkRight('plugin_printgestion_deploiement', UPDATE);
    if (isset($_POST['add'])) {
        $result = PluginPrintgestionDirecttarget::add($racc, (array) ($_POST['printers'] ?? []));
    } elseif (isset($_POST['remove'])) {
        $result = PluginPrintgestionDirecttarget::remove($racc, (int) ($_POST['printers_id'] ?? 0));
    } elseif (isset($_POST['agent_now'])) {
        $result = PluginPrintgestionProbecommand::request((int) $racc->fields['agents_id'], 'agent_now');
    } else {
        throw new NotFoundHttpException();
    }
    Session::addMessageAfterRedirect(htmlspecialchars((string) $result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
    Html::redirect($page);
}

Html::header(
    PluginPrintgestionRaccordement::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'dp_raccord'
);
echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('dp_raccord');
echo "<p class='mb-2'><a class='btn btn-sm btn-ghost-secondary' href='" . htmlspecialchars(PluginPrintgestionRaccordement::getPageURL((int) $racc->getID(), null, 4), ENT_QUOTES, 'UTF-8') . "'><i class='ti ti-arrow-left me-1'></i>"
    . htmlspecialchars(__('Retour au raccordement', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</a></p>";
PluginPrintgestionDirecttarget::showPage($racc);
echo "</div>";
Html::footer();
