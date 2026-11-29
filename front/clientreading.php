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

// Ce qui vient du formulaire : par demande du lot, deux listes de valeurs ; une date et une remarque, rien d'autre.
// Une ancienne page (une imprimante) envoie ses listes sans numéro de demande : gardées telles quelles.
$values = static function ($raw): array {
    $out = [];
    foreach (is_array($raw) ? $raw : [] as $key => $value) {
        if (is_array($value)) {
            $out[(int) $key] = array_map('strval', array_filter($value, 'is_scalar'));
        } elseif (is_scalar($value)) {
            $out[(string) $key] = (string) $value;
        }
    }
    return $out;
};
$input = [
    'levels'       => $values($_POST['levels'] ?? null),
    'counters'     => $values($_POST['counters'] ?? null),
    'reading_date' => is_scalar($_POST['reading_date'] ?? '') ? (string) ($_POST['reading_date'] ?? '') : '',
    'comment'      => is_scalar($_POST['comment'] ?? '') ? (string) ($_POST['comment'] ?? '') : '',
];
try {
    $result = PluginPrintgestionReadingrequest::answer($found, $input);
} catch (Throwable $e) {
    PluginPrintgestionLogger::error('releve_client', sprintf('Relevé du client non enregistré (demande %d).', (int) $found['request']['id']), $e);
    $result = ['ok' => false, 'errors' => [__('Le relevé n\'a pas pu être enregistré. Merci de réessayer dans quelques minutes.', 'printgestion')], 'saved' => []];
}
// Relu après l'enregistrement : les imprimantes saisies sortent du formulaire, celles qui restent y sont encore.
$after = PluginPrintgestionReadingrequest::findByToken($token) ?? $found;
if (!$result['ok']) {
    return $page(PluginPrintgestionReadingrequest::renderPage($after['state'] === 'open' ? 'open' : 'done', $after, $token, $result['errors'], $input, $result['saved'] ?? []));
}
if ($after['state'] === 'open') {
    // D'autres imprimantes du même mail restent à relever : le même lien les garde.
    return $page(PluginPrintgestionReadingrequest::renderPage('open', $after, $token, [], [], $result['saved'] ?? []));
}
return $page(PluginPrintgestionReadingrequest::renderPage('done'));
