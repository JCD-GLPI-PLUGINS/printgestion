<?php
/**
 * Lien de téléchargement du fichier d'installation : la page qu'ouvre le client.
 *
 * Page joignable sans être connecté (route déclarée dans plugin_printgestion_boot()) : le client n'a aucun compte GLPI.
 * La clé du lien ouvre la page, un code envoyé à l'adresse choisie par le technicien débloque le fichier
 * (PluginPrintgestionInstalllink). Ouvrir la page n'a aucun effet, les robots des messageries le font avant le client :
 * seuls ses boutons agissent, par POST.
 */
include('../../../inc/includes.php');

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Hors session : l'heure de GLPI sert à l'envoi du mail du code.
if (empty($_SESSION['glpi_currenttime'])) {
    $_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
}

$token = is_string($_GET['t'] ?? null) ? $_GET['t'] : '';
try {
    $answer = PluginPrintgestionInstalllink::respond($token, ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST', $_POST);
} catch (Throwable $e) {
    PluginPrintgestionLogger::error('installlink', 'Page d\'un lien d\'installation en erreur.', $e);
    $answer = ['status' => 503, 'html' => PluginPrintgestionInstalllink::renderPage('trouble')];
}
// Journalisée seulement si la clé a la bonne forme : un lien tronqué par une messagerie ne doit pas remplir le journal.
if (($answer['status'] ?? 200) === 404 && PluginPrintgestionAgenttoken::isWellFormed($token)) {
    PluginPrintgestionLogger::warning('installlink', sprintf('Page d\'installation refusée (clé inconnue) depuis %s.', (string) ($_SERVER['REMOTE_ADDR'] ?? '?')));
}

$headers = [
    'Cache-Control'   => 'private, no-store',
    // « same-origin » : la clé du lien ne part vers aucun autre site, et le navigateur sait d'où vient le fichier.
    'Referrer-Policy' => 'same-origin',
    'X-Robots-Tag'    => 'noindex, nofollow',
];
if (isset($answer['file'])) {
    return new \Symfony\Component\HttpFoundation\Response($answer['file']['content'], 200, $headers + [
        'Content-Type'        => 'application/octet-stream',
        'Content-Length'      => (string) strlen($answer['file']['content']),
        'Content-Disposition' => 'attachment; filename="' . $answer['file']['filename'] . '"',
    ]);
}
return new \Symfony\Component\HttpFoundation\Response($answer['html'], $answer['status'], $headers + ['Content-Type' => 'text/html; charset=UTF-8']);
