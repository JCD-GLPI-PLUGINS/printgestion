<?php
/**
 * Page appelée par le script de sonde (1.0.3), sans session : route déclarée dans plugin_printgestion_boot().
 *
 * Le PC d'une sonde n'a aucun compte GLPI. Ce qui ouvre la page : la clé propre à la sonde, dans l'en-tête
 * X-PrintGestion-Key (jamais dans l'URL : elle finirait dans les journaux du serveur web), ou, une seule fois à
 * l'installation, la clé à usage unique du fichier d'installation dans X-PrintGestion-Enroll.
 *
 *   a=enroll     enregistrement : clé à usage unique → clé de la sonde, rendue une fois
 *   a=hello      « que dois-je faire ? » : mise à jour à faire, imprimantes à relever, script plus récent
 *   a=status     relevé d'état des imprimantes (PluginPrintgestionPrinterstatus)
 *   a=result     compte rendu d'une mise à jour de l'agent
 *   a=report     erreurs de la sonde : la file du script, ou le signalement de secours du lanceur (PluginPrintgestionProbeevent)
 *   a=installer  l'installeur officiel de GLPI Agent pour le système de la sonde, déjà vérifié par ce serveur
 *   a=sonde      le script de sonde lui-même, quand une version plus récente existe
 *
 * Toute demande refusée répond la même chose, sans détail : 403 pour une clé inconnue, 404 pour le reste. Chaque refus
 * laisse une ligne dans le journal du plugin. Les erreurs de la sonde, elles, ne font jamais échouer une réponse :
 * leur enregistrement est à part, et « report » répond toujours en JSON, même s'il n'a rien pu écrire (le PC garde
 * alors sa file et la renvoie au passage suivant).
 */
include('../../../inc/includes.php');

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

/** Adresse du demandeur, pour le journal et la fiche de la sonde : jamais un critère d'autorisation. */
$from   = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');
$action = (string) ($_GET['a'] ?? '');
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

/** Corps JSON de la demande, borné : ce qui vient d'un poste client n'entre pas sans mesure. */
$body = static function (int $max = 4194304): array {
    $raw = (string) file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === '' || strlen($raw) > $max) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
};
$refuse = static function (int $code, string $log) use ($from): JsonResponse {
    PluginPrintgestionLogger::warning('probe', $log . sprintf(' (depuis %s)', $from));
    return new JsonResponse(['ok' => false, 'error' => $code === 403 ? 'cle refusee' : 'demande refusee'], $code);
};

if ($action === 'enroll') {
    if ($method !== 'POST') {
        return $refuse(404, 'Enregistrement de sonde refusé : méthode ' . $method . '.');
    }
    $token = trim((string) ($_SERVER['HTTP_X_PRINTGESTION_ENROLL'] ?? ''));
    $entry = $token === '' ? null : PluginPrintgestionAgenttoken::consume($token, PluginPrintgestionAgenttoken::USAGE_ENROLL);
    if ($entry === null) {
        return $refuse(403, 'Enregistrement de sonde refusé : clé à usage unique inconnue, expirée ou déjà utilisée.');
    }
    $payload = $body(65536);
    $key     = PluginPrintgestionProbekey::enroll($entry, $payload, $from);
    if ($key === null) {
        return $refuse(404, 'Enregistrement de sonde refusé : nom du PC absent ou ligne non écrite.');
    }
    PluginPrintgestionLogger::info('probe', sprintf(
        'Sonde %1$s (%2$s, entité %3$d) enregistrée : mise à jour automatique %4$s.',
        (string) ($payload['computer'] ?? ''),
        (string) ($payload['platform'] ?? ''),
        (int) $entry['entities_id'],
        !empty($payload['auto']) ? 'posée' : 'laissée au technicien'
    ));
    return new JsonResponse(['ok' => true, 'key' => $key]);
}

$probe = PluginPrintgestionProbekey::authenticate(trim((string) ($_SERVER['HTTP_X_PRINTGESTION_KEY'] ?? '')));
if ($probe === null) {
    return $refuse(403, sprintf('Appel de sonde « %s » refusé : clé inconnue (sonde retirée, ou clé d\'une autre installation).', $action));
}

switch ($action) {
    case 'hello':
        if ($method !== 'POST') {
            return $refuse(404, 'Appel de sonde refusé : méthode ' . $method . '.');
        }
        return new JsonResponse(PluginPrintgestionProbekey::hello($probe, $body(65536), $from));

    case 'status':
        if ($method !== 'POST') {
            return $refuse(404, 'Relevé de sonde refusé : méthode ' . $method . '.');
        }
        $payload  = $body();
        $readings = array_values(array_filter((array) ($payload['readings'] ?? []), 'is_array'));
        $summary  = PluginPrintgestionPrinterstatus::receive($probe, array_slice($readings, 0, 2000));
        PluginPrintgestionProbekey::recordStatus($probe, $summary['printers'], $summary['read']);
        // Relevé reçu : ses erreurs se referment ; un module Perl absent du PC est une erreur de la sonde.
        PluginPrintgestionProbeevent::onStatus($probe, $readings);
        PluginPrintgestionLogger::info('probe', sprintf(
            'Sonde %1$s : relevé d\'état reçu, %2$d imprimante(s) lue(s) sur %3$d%4$s, %5$d s sur le PC.',
            (string) $probe['computer'],
            $summary['read'],
            $summary['printers'],
            $summary['refused'] > 0 ? sprintf(', %d écartée(s)', $summary['refused']) : '',
            (int) ($payload['seconds'] ?? 0)
        ));
        return new JsonResponse(['ok' => true] + $summary);

    case 'result':
        if ($method !== 'POST') {
            return $refuse(404, 'Compte rendu de sonde refusé : méthode ' . $method . '.');
        }
        PluginPrintgestionProbekey::recordResult($probe, $body(65536));
        return new JsonResponse(['ok' => true]);

    case 'report':
        if ($method !== 'POST') {
            return $refuse(404, 'Erreurs de sonde refusées : méthode ' . $method . '.');
        }
        try {
            $events   = array_values((array) ($body(262144)['events'] ?? []));
            $received = PluginPrintgestionProbeevent::receive($probe, $events);
            return new JsonResponse(['ok' => true, 'received' => $received]);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probe', sprintf('Sonde %s : erreurs reçues mais non enregistrées, le PC les renverra.', (string) $probe['computer']), $e);
            return new JsonResponse(['ok' => false, 'error' => 'enregistrement impossible']);
        }

    case 'installer':
        $installer = (string) $probe['asset'] !== '' ? PluginPrintgestionAgentdeploy::getCachedInstaller(true, (string) $probe['asset']) : null;
        if ($installer === null) {
            return $refuse(404, sprintf('Installeur refusé à la sonde %1$s : aucun fichier %2$s vérifié sur ce serveur.', (string) $probe['computer'], (string) $probe['asset']));
        }
        $path = (string) $installer['path'];
        PluginPrintgestionLogger::info('probe', sprintf(
            'Installeur GLPI Agent %1$s (%2$s) servi à la sonde %3$s depuis %4$s.',
            (string) $installer['version'],
            (string) $probe['asset'],
            (string) $probe['computer'],
            $from
        ));
        return new StreamedResponse(
            static function () use ($path): void {
                $handle = fopen($path, 'rb');
                if ($handle === false) {
                    PluginPrintgestionLogger::error('probe', sprintf('Installeur %s illisible au moment de l\'envoi.', $path));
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

    case 'sonde':
        $script = PluginPrintgestionProbekey::getScript();
        if ($script === '') {
            return $refuse(404, 'Script de sonde absent du plugin.');
        }
        return new Response($script, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
}

return $refuse(404, sprintf('Appel de sonde refusé : action « %s » inconnue.', $action));
