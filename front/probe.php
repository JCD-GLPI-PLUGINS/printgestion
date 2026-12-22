<?php
/**
 * Page appelée par le script de sonde (1.0.3), sans session : route déclarée dans plugin_printgestion_boot().
 *
 * Le PC d'une sonde n'a aucun compte GLPI. Ce qui ouvre la page : la clé propre à la sonde, dans l'en-tête
 * X-PrintGestion-Key (jamais dans l'URL : elle finirait dans les journaux du serveur web), ou, à l'installation, la
 * clé d'enregistrement du fichier d'installation dans X-PrintGestion-Enroll, échangée une fois.
 *
 *   a=enroll     enregistrement : clé du fichier d'installation → clé de la sonde, rendue une fois
 *   a=hello      « que dois-je faire ? » : mise à jour à faire, imprimantes à relever, script plus récent
 *   a=status     relevé d'état des imprimantes (PluginPrintgestionPrinterstatus), en morceaux depuis le script 3
 *   a=result     compte rendu d'une mise à jour de l'agent
 *   a=cmdresult  résultat d'une commande demandée depuis GLPI (PluginPrintgestionProbecommand)
 *   a=report     erreurs de la sonde : la file du script, ou le signalement de secours du lanceur (PluginPrintgestionProbeevent)
 *   a=installer  l'installeur officiel de GLPI Agent pour le système de la sonde, déjà vérifié par ce serveur
 *   a=sonde      le script de sonde lui-même, quand une version plus récente existe
 *
 * Toute demande refusée répond la même chose, sans détail : 403 pour une clé inconnue, 404 pour le reste. Chaque refus
 * laisse une ligne dans le journal du plugin (une clé inconnue : une ligne par clé et par heure au plus, avec le nombre
 * de refus entre deux ; elle peut être adoptée depuis la fiche de la sonde). Les erreurs de la sonde, elles, ne font jamais échouer une réponse :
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
// Ce que le journal écrit de l'action demandée : jamais un texte arbitraire (retours à la ligne, ligne inventée).
$action_log = mb_substr((string) preg_replace('/[^a-z_]/', '?', strtolower($action)), 0, 20);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

/**
 * Corps JSON de la demande, borné : ce qui vient d'un poste client n'entre pas sans mesure. $readable : faux si le
 * corps était vide, trop gros ou mal formé (la réponse le dit au PC, qui garde ce qu'il voulait envoyer).
 */
$body = static function (int $max = 4194304, ?bool &$readable = null): array {
    $readable = false;
    $raw = (string) file_get_contents('php://input', false, null, 0, $max + 1);
    if ($raw === '' || strlen($raw) > $max) {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return [];
    }
    $readable = true;
    return $data;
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
    $payload = $body(65536);
    // Fichier d'une autre sonde lancé sur ce PC : refusé sans consommer sa clé, qui servira sur le bon.
    $entry = $token === '' ? null : PluginPrintgestionAgenttoken::peek($token, PluginPrintgestionAgenttoken::USAGE_ENROLL);
    $known = $entry === null ? null : PluginPrintgestionProbekey::authenticate(trim((string) ($_SERVER['HTTP_X_PRINTGESTION_KEY'] ?? '')));
    $same  = $known !== null && (int) $known['agents_id'] > 0 && (int) $known['agents_id'] === (int) $entry['agents_id'];
    if ($entry !== null && !$same && !PluginPrintgestionProbekey::isExpectedPc($entry, $payload)) {
        PluginPrintgestionLogger::warning('probe', sprintf('Enregistrement de sonde refusé : fichier de la sonde %1$d lancé sur le PC « %2$s » (depuis %3$s).',
            (int) $entry['agents_id'], (string) preg_replace('/[^A-Za-z0-9._-]/', '?', mb_substr((string) ($payload['computer'] ?? ''), 0, 60)), $from));
        return new JsonResponse(['ok' => false, 'error' => 'autre poste'], 409);
    }
    if ($entry === null) {
        return PluginPrintgestionAgenttoken::isWellFormed($token)
            ? $refuse(403, 'Enregistrement de sonde refusé : clé inconnue, expirée ou déjà utilisée.')
            : new JsonResponse(['ok' => false, 'error' => 'cle refusee'], 403);
    }
    // Fichier d'installation déjà pris par un autre PC : le premier arrivé garde ses trois clés.
    if (!PluginPrintgestionAgenttoken::reserve($entry, (string) ($payload['computer'] ?? ''))) {
        PluginPrintgestionLogger::warning('probe', sprintf('Enregistrement de sonde refusé : fichier déjà utilisé par un autre PC (depuis %s).', $from));
        return new JsonResponse(['ok' => false, 'error' => 'autre poste'], 409);
    }
    $key = PluginPrintgestionProbekey::enroll($entry, $payload, $from, $info);
    if ($key === null) {
        // La clé n'est pas fermée : le même PC peut recommencer.
        return $refuse(404, 'Enregistrement de sonde refusé : nom du PC absent ou ligne non écrite.');
    }
    PluginPrintgestionAgenttoken::close($entry);
    PluginPrintgestionLogger::info('probe', sprintf(
        'Sonde %1$s (%2$s, entité %3$d, %4$s) enregistrée : mise à jour automatique %5$s.',
        (string) ($payload['computer'] ?? ''),
        (string) ($payload['platform'] ?? ''),
        (int) $entry['entities_id'],
        (int) ($info['agents_id'] ?? 0) > 0 ? sprintf('agent %d', (int) $info['agents_id']) : 'agent pas encore connu',
        !empty($payload['auto']) ? 'posée' : 'laissée au technicien'
    ));
    // Script 4 : l'entité et l'agent trouvés, pour la ligne d'enregistrement du journal du PC (numéros seulement). Un
    // ancien script ne lit que la clé.
    return new JsonResponse(['ok' => true, 'key' => $key, 'entite' => (int) ($info['entities_id'] ?? 0), 'agent' => (int) ($info['agents_id'] ?? 0)]);
}

$header_key = trim((string) ($_SERVER['HTTP_X_PRINTGESTION_KEY'] ?? ''));
$probe      = PluginPrintgestionProbekey::authenticate($header_key);
if ($probe === null) {
    // Clé inconnue : une ligne de journal par clé et par heure au plus ; le passage d'un PC (hello) dit son nom, pour
    // que la clé puisse être adoptée depuis la fiche de sa sonde. Même réponse qu'avant pour le PC.
    PluginPrintgestionProbekey::noteRefused($header_key, $action_log, $action === 'hello' && $method === 'POST' ? $body(65536) : [], $from);
    return new JsonResponse(['ok' => false, 'error' => 'cle refusee'], 403);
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
        $payload = $body(4194304, $readable);
        if (!$readable) {
            // Corps vide, coupé ou mal formé : rien n'est rangé ni daté, et le PC l'apprend (il le signale, et refait
            // le relevé au passage suivant). Avant, la page répondait « reçu » pour un relevé vide.
            PluginPrintgestionLogger::warning('probe', sprintf('Sonde %1$s : relevé d\'état illisible (vide, trop gros ou mal formé), non enregistré (depuis %2$s).', (string) $probe['computer'], $from));
            return new JsonResponse(['ok' => false, 'error' => 'releve illisible']);
        }
        if ((int) ($probe['agents_id'] ?? 0) > 0 && PluginPrintgestionAgentalert::isCoverageUnknown()) {
            // Couverture en cours de calcul, aucune copie (cache vidé) : le relevé serait refusé en entier. Le PC le refait.
            return new JsonResponse(['ok' => false, 'error' => 'calcul en cours, releve a refaire']);
        }
        $readings = array_values(array_filter((array) ($payload['readings'] ?? []), 'is_array'));
        $summary  = PluginPrintgestionPrinterstatus::receive($probe, array_slice($readings, 0, 2000));
        // Script 3 : le relevé part en morceaux (part / parts) ; le dernier porte les totaux et les modules Perl absents.
        $parts = max(1, min(100, (int) ($payload['parts'] ?? 1)));
        $part  = max(1, min($parts, (int) ($payload['part'] ?? 1)));
        if ($part < $parts) {
            PluginPrintgestionProbekey::touch($probe);
            // Gros parc (parcsrv) : écarts de ce morceau, lignes limitées par sonde.
            PluginPrintgestionLogger::statusReceived($probe, $summary, null);
            return new JsonResponse(['ok' => true] + $summary);
        }
        $total = isset($payload['total']) ? max(0, (int) $payload['total']) : $summary['printers'];
        $read  = isset($payload['read_total']) ? max(0, (int) $payload['read_total']) : $summary['read'];
        PluginPrintgestionProbekey::recordStatus($probe, $total, $read);
        // Relevé reçu : ses erreurs se referment ; un module Perl absent du PC est une erreur de la sonde.
        PluginPrintgestionProbeevent::onStatus($probe, $readings, isset($payload['modules']) && is_array($payload['modules']) ? $payload['modules'] : null);
        // Gros parc (parcsrv) : plus de ligne par relevé ; une ligne par vague de relevés (demi-heure), et les écarts.
        PluginPrintgestionLogger::statusReceived($probe, $summary, ['total' => $total, 'read' => $read, 'seconds' => (int) ($payload['seconds'] ?? 0), 'parts' => $parts]);
        return new JsonResponse(['ok' => true] + $summary);

    case 'result':
        if ($method !== 'POST') {
            return $refuse(404, 'Compte rendu de sonde refusé : méthode ' . $method . '.');
        }
        PluginPrintgestionProbekey::recordResult($probe, $body(65536));
        return new JsonResponse(['ok' => true]);

    case 'cmdresult':
        if ($method !== 'POST') {
            return $refuse(404, 'Résultat de commande refusé : méthode ' . $method . '.');
        }
        $payload = $body(PluginPrintgestionProbecommand::MAX_OUTPUT + 65536, $readable);
        if (!$readable) {
            return new JsonResponse(['ok' => false, 'error' => 'resultat illisible']);
        }
        return new JsonResponse(['ok' => PluginPrintgestionProbecommand::recordResult($probe, $payload)]);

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

return $refuse(404, sprintf('Appel de sonde refusé : action « %s » inconnue.', $action_log));
