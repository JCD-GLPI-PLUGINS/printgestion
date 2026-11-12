<?php
/**
 * Enregistre les préférences personnelles de Print Gestion (Mes préférences → onglet « Print Gestion »), puis revient
 * à la page. Chacun n'écrit que ses propres choix. Jeton CSRF vérifié par GLPI avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

if (isset($_POST['save_printgestion_prefs']) && PluginPrintgestionUserpref::saveForCurrentUser($_POST)) {
    Session::addMessageAfterRedirect(htmlspecialchars(__('Préférences Print Gestion enregistrées.', 'printgestion'), ENT_QUOTES, 'UTF-8'));
}
Html::back();
