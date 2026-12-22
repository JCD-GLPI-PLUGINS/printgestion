<?php
/**
 * Récupération de l'installeur GLPI Agent par la clé d'un fichier d'installation — page joignable sans être connecté
 * (route déclarée dans plugin_printgestion_boot()).
 *
 * Le PC d'un client n'a aucun compte GLPI : le fichier unique d'installation vient donc chercher ici l'installeur
 * officiel avec la clé écrite dedans. Ce que la clé ouvre : cet installeur, déjà vérifié, et rien d'autre — aucune
 * donnée de GLPI, aucune écriture, aucune session. Elle vaut sept jours et pour un seul PC, qui peut relancer un
 * téléchargement coupé jusqu'à la fin de son installation (PluginPrintgestionAgenttoken).
 *
 *   q=1   vérification faite à l'ouverture du fichier : une ligne « PGCLE … » (OK, EXPIREE, UTILISEE, EPUISEE, AUTRE,
 *         ANNULEE, REFAIRE, INCONNUE), toujours en 200, sans rien consommer. Celui qui la reçoit tient déjà la clé : elle
 *         ne lui apprend que ce qu'elle vaut encore, jamais un nom de PC ni d'entité.
 *
 * Une récupération refusée, elle, répond toujours la même chose, un 404 sans explication. La raison est au journal du
 * plugin, si la clé a la bonne forme : une adresse sans clé (robot, lien tronqué) ne doit pas le remplir.
 */
include('../../../inc/includes.php');

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

/** Adresse du demandeur, pour le journal seulement : jamais un critère d'autorisation. */
$from  = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
$param = static fn(string $name): string => is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
$token = $param('t');
$pc    = $param('pc');

if ($param('q') === '1') {
    $status = PluginPrintgestionAgenttoken::status($token, $pc, $param('a'), $param('v'));
    if ($status !== 'PGCLE OK' && PluginPrintgestionAgenttoken::isWellFormed($token)) {
        PluginPrintgestionLogger::info('agentpull', sprintf('Fichier d\'installation ouvert depuis %1$s : %2$s, rien n\'est installé.', $from, substr($status, 6)));
    }
    return new \Symfony\Component\HttpFoundation\Response(
        $status . "\n",
        200,
        ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']
    );
}

$refuse = static function (string $reason) use ($token, $from): never {
    if (PluginPrintgestionAgenttoken::isWellFormed($token)) {
        PluginPrintgestionLogger::warning('agentpull', sprintf('Récupération refusée à %1$s : %2$s.', $from, $reason));
    }
    throw new \Glpi\Exception\Http\NotFoundHttpException();
};

$entry = PluginPrintgestionAgenttoken::peek($token, PluginPrintgestionAgenttoken::USAGE_PULL);
if ($entry === null) {
    $refuse('clé inconnue, expirée, annulée, déjà utilisée ou relancée trop de fois');
}
$asset = PluginPrintgestionAgenttoken::resolveAsset($entry, $param('a'));
if ($asset === null) {
    $refuse('fichier demandé hors de ce que la clé ouvre');
}
if (PluginPrintgestionAgenttoken::isOutdated($entry, $asset)) {
    $refuse('fichier à refaire (TAG de l\'entité, déploiement ou version de l\'agent changés)');
}
// L'installeur est revérifié ici, empreinte comparée (recalculée s'il a changé sur le disque depuis le dernier calcul,
// voir getCachedInstaller), et l'utilisation n'est comptée qu'ensuite : un cache vide ne coûte rien au fichier.
$installer = PluginPrintgestionAgentdeploy::getCachedInstaller(true, $asset);
if ($installer === null || !PluginPrintgestionAgenttoken::isPromised($entry, $asset, $installer)) {
    $refuse(sprintf('installeur « %s » indisponible ou différent de celui promis', $asset));
}
if (PluginPrintgestionAgenttoken::consume($token, PluginPrintgestionAgenttoken::USAGE_PULL, $pc) === null) {
    $refuse('fichier réservé par un autre PC, ou utilisé entre-temps');
}

PluginPrintgestionLogger::info('agentpull', sprintf(
    'Installeur GLPI Agent %1$s (%5$s) servi à %2$s (fichier de l\'entité %3$d, créé le %4$s).',
    (string) $installer['version'],
    $from,
    (int) $entry['entities_id'],
    date('Y-m-d H:i:s', (int) $entry['created_at']),
    $asset
));

// Trace dans l'historique de l'entité, là où l'administrateur regarde : la sonde est bien venue chercher l'agent,
// à telle heure. Sans auteur — personne n'était connecté, c'est la clé qui a ouvert. Le journal du plugin garde
// l'adresse ; l'historique, lui, reste lisible par le gestionnaire.
try {
    Log::history((int) $entry['entities_id'], Entity::class, [0, '', sprintf(
        __('Installeur GLPI Agent %1$s récupéré par le fichier unique (créé le %2$s).', 'printgestion'),
        (string) $installer['version'],
        Html::convDateTime(date('Y-m-d H:i:s', (int) $entry['created_at']))
    )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
} catch (Throwable $e) {
    // Une trace manquante ne prive pas le technicien de son installeur.
    PluginPrintgestionLogger::warning('agentpull', 'Historique de l\'entité non écrit pour une récupération par clé.', $e);
}

$path = (string) $installer['path'];

return new \Symfony\Component\HttpFoundation\StreamedResponse(
    static function () use ($path): void {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            PluginPrintgestionLogger::error('agentpull', sprintf('Installeur %s illisible au moment de l\'envoi.', $path));
            return;
        }
        while (!feof($handle)) {
            echo fread($handle, 65536);
            flush();
        }
        fclose($handle);
    },
    200,
    [
        'Content-Type'        => 'application/octet-stream',
        'Content-Length'      => (string) filesize($path),
        'Content-Disposition' => 'attachment; filename="' . basename($path) . '"',
        'Cache-Control'       => 'private, no-store',
    ]
);
