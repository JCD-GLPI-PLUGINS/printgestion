<?php
/**
 * Relevé saisi par le client : la page qu'ouvre le lien du mail « Relevé de votre imprimante ».
 *
 * Page joignable sans être connecté (route déclarée dans plugin_printgestion_boot()) : le contact d'un client n'a
 * aucun compte GLPI. La clé du lien est le seul contrôle d'accès (PluginPrintgestionReadingrequest) : 192 bits
 * aléatoires, seule son empreinte est en base, elle ne vaut que pour une imprimante, une seule saisie, jusqu'à la
 * demande suivante. Elle ne montre que le nom, le numéro de série et le lieu de cette imprimante, et n'écrit que des
 * nombres bornés (compteurs, niveaux de 0 à 100), enregistrés comme un relevé manuel marqué « saisi par le client ».
 *
 * Un lien déjà envoyé reste utilisable après la coupure du réglage : couper arrête les demandes, pas les réponses.
 */
include('../../../inc/includes.php');

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('toner')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

// Hors session : l'heure de GLPI sert aux dates de modification des objets natifs écrits par le relevé.
if (empty($_SESSION['glpi_currenttime'])) {
    $_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
}

$posted  = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$token   = (string) ($posted ? ($_POST['t'] ?? '') : ($_GET['t'] ?? ''));
$from    = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
$headers = [
    'Content-Type'    => 'text/html; charset=UTF-8',
    'Cache-Control'   => 'no-store',
    'Referrer-Policy' => 'no-referrer',
    'X-Robots-Tag'    => 'noindex, nofollow',
];
$page = static fn(string $html, int $status = 200) => new \Symfony\Component\HttpFoundation\Response($html, $status, $headers);

$found = PluginPrintgestionReadingrequest::findByToken($token);
if ($found === null) {
    // Journalisée seulement si la clé a la bonne forme : une clé plausible mais inconnue mérite une trace, une adresse
    // sans clé (robot, lien tronqué par une messagerie) ne doit pas remplir le journal.
    if (PluginPrintgestionReadingrequest::isTokenShape($token)) {
        PluginPrintgestionLogger::warning('releve_client', sprintf('Page de relevé refusée (clé inconnue) depuis %s.', $from));
    }
    return $page(PluginPrintgestionReadingrequest::renderPage('unknown'), 404);
}
if ($found['state'] !== 'open') {
    return $page(PluginPrintgestionReadingrequest::renderPage($found['state']));
}
if (!$posted) {
    return $page(PluginPrintgestionReadingrequest::renderPage('open', $found, $token));
}

// Ce qui vient du formulaire : deux listes de valeurs et une remarque, rien d'autre.
$input = [
    'levels'   => is_array($_POST['levels'] ?? null) ? array_map('strval', array_filter($_POST['levels'], 'is_scalar')) : [],
    'counters' => is_array($_POST['counters'] ?? null) ? array_map('strval', array_filter($_POST['counters'], 'is_scalar')) : [],
    'comment'  => is_scalar($_POST['comment'] ?? '') ? (string) ($_POST['comment'] ?? '') : '',
];
try {
    $result = PluginPrintgestionReadingrequest::answer($found, $input);
} catch (Throwable $e) {
    PluginPrintgestionLogger::error('releve_client', sprintf('Relevé du client non enregistré (demande %d).', (int) $found['request']['id']), $e);
    $result = ['ok' => false, 'errors' => [__('Le relevé n\'a pas pu être enregistré. Merci de réessayer dans quelques minutes.', 'printgestion')]];
}
if (!$result['ok']) {
    return $page(PluginPrintgestionReadingrequest::renderPage('open', $found, $token, $result['errors'], $input));
}
return $page(PluginPrintgestionReadingrequest::renderPage('done'));
