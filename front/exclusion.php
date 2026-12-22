<?php
/**
 * « Ne plus remonter » une imprimante (module Collecte SNMP / Déploiement Agent, 1.0.3) : confirmation du geste
 * (?printers_id=…), liste des imprimantes exclues et « Remonter à nouveau ». Lecture : droit Déploiement ; gestes
 * (POST) : Déploiement en modification et droit natif de mettre l'imprimante à la corbeille, revérifiés par
 * PluginPrintgestionPrinterexclusion.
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

$printer = null;
$source  = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' ? $_POST : $_GET;
if (!empty($source['printers_id'])) {
    $printer = new Printer();
    if (!$printer->getFromDB((int) $source['printers_id']) || !$printer->canViewItem()) {
        throw new NotFoundHttpException();
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    // Jeton CSRF déjà validé par CheckCsrfListener avant ce fichier.
    Session::checkRight('plugin_printgestion_deploiement', UPDATE);
    // Règle d'import posée puis imprimante à la corbeille (ou l'inverse) : jamais coupé entre les deux par la limite
    // de temps de PHP (30 s par défaut) sur un serveur lent, ni par un onglet fermé.
    @set_time_limit(0);
    ignore_user_abort(true);
    if (isset($_POST['exclude']) && $printer !== null) {
        $result = PluginPrintgestionPrinterexclusion::exclude($printer);
        Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
        Html::redirect($result['ok'] ? PluginPrintgestionPrinterexclusion::getPageURL() : PluginPrintgestionPrinterexclusion::getPageURL((int) $printer->getID()));
    }
    if (isset($_POST['readmit']) && !empty($_POST['id'])) {
        $result = PluginPrintgestionPrinterexclusion::readmit((int) $_POST['id']);
        Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
        Html::redirect(PluginPrintgestionPrinterexclusion::getPageURL());
    }
    throw new NotFoundHttpException();
}

Html::header(
    PluginPrintgestionPrinterexclusion::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu',
    'dp_collect'
);
echo "<div class='container-fluid mt-3'>";
PluginPrintgestionMenu::showTabBar('dp_collect');
echo "<p class='mb-2'><a class='btn btn-sm btn-ghost-secondary' href='" . htmlspecialchars(PluginPrintgestionPrintercollect::getSearchURL(), ENT_QUOTES, 'UTF-8') . "'><i class='ti ti-arrow-left me-1'></i>"
    . htmlspecialchars(__('Imprimantes collectées', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</a></p>";
if ($printer !== null) {
    PluginPrintgestionPrinterexclusion::showConfirm($printer);
}
PluginPrintgestionPrinterexclusion::showList();
echo "</div>";
Html::footer();
