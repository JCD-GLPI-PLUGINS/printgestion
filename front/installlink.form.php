<?php
/**
 * Liens de téléchargement donnés aux clients : envoi, renvoi et annulation, depuis l'onglet « Déploiement Agent » de
 * l'entité. Même droit que le téléchargement du fichier (Déploiement, lecture) et accès à l'entité ; en POST seulement,
 * jeton CSRF validé par CheckCsrfListener avant ce fichier.
 */
include('../../../inc/includes.php');

Session::checkLoginUser();

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
Session::checkRight('plugin_printgestion_deploiement', READ);

$text = static fn(string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';

if (isset($_POST['add'])) {
    $entities_id = (int) ($_POST['entities_id'] ?? -1);
    $entity      = new Entity();
    if ($entities_id < 0 || !Session::haveAccessToEntity($entities_id) || !$entity->getFromDB($entities_id)) {
        throw new \Glpi\Exception\Http\NotFoundHttpException();
    }
    $result = PluginPrintgestionInstalllink::createFor($entity, $text('email'), $text('ips'));
} elseif (isset($_POST['cancel'])) {
    $result      = PluginPrintgestionInstalllink::cancel((int) ($_POST['id'] ?? 0));
    $entities_id = $result['entities_id'];
} elseif (isset($_POST['resend'])) {
    $result      = PluginPrintgestionInstalllink::resend((int) ($_POST['id'] ?? 0));
    $entities_id = $result['entities_id'];
} else {
    $entities_id = null;
}
if ($entities_id === null) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

Session::addMessageAfterRedirect(htmlspecialchars($result['message'], ENT_QUOTES, 'UTF-8'), false, $result['ok'] ? INFO : ERROR);
Html::redirect(Entity::getFormURLWithID($entities_id) . '&forcetab=' . urlencode('PluginPrintgestionAgentdeploy$1'));
