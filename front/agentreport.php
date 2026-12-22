<?php
/**
 * Compte rendu d'installation d'une sonde : le fichier unique dit ici, en dernier geste, ce qu'il a fait sur le PC —
 * tâche de mise à jour posée, ou non.
 *
 * Deuxième et dernière page du plugin joignable sans être connecté (route déclarée dans plugin_printgestion_boot()),
 * pour la même raison que front/agentpull.php : le PC d'un client n'a aucun compte GLPI. La clé est différente de
 * celle du téléchargement, vaut une seule fois, sept jours et pour un seul PC, et n'ouvre rien — elle ne permet que
 * d'écrire cette ligne-là. Le compte rendu ferme le fichier : l'installation est faite.
 *
 * Ce qu'on accepte d'elle : un nom de PC et des oui/non. Une seule décision peut en sortir : supprimer la sonde de
 * ce PC, après son retrait (« gl=1 »). Elle n'est prise que si celui qui a généré le fichier en avait le droit — noté
 * dans la clé pendant sa session (Agenttoken::createReport()) — et ne touche que la sonde de ce PC dans cette entité.
 *
 * Une question, aussi, qui ne décide de rien : « q=1 » demande ce qu'un « tout supprimer » emporterait, pour que la
 * fenêtre du poste l'annonce AVANT de commencer. Elle relit la clé sans la consommer (elle doit encore servir au
 * compte rendu), ne répond qu'à une clé qui pouvait déjà supprimer, et compte avec la même sélection que la
 * suppression elle-même (Agentreport::probeScope()) : le nombre promis est celui qui partira.
 */
include('../../../inc/includes.php');

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

/** Adresse du demandeur, pour le journal seulement : jamais un critère d'autorisation. */
$from = (string) ($_SERVER['REMOTE_ADDR'] ?? '?');

$token = (string) ($_GET['t'] ?? '');

// « q=1 » : la fenêtre du poste demande, AVANT de lancer un « tout supprimer », ce que ce choix emporterait.
// Avant la consommation de la clé, et sans la consommer (peek) : elle doit encore servir au compte rendu, quelques
// minutes plus tard. Lecture seule — rien n'en sort qu'un nombre, et seulement si cette clé pouvait déjà supprimer.
// Elle n'apprend donc rien à qui la détient, et ce nombre est celui-là même que la suppression emportera
// (Agentreport::probeScope(), partagée avec purgeProbe()).
if ((string) ($_GET['q'] ?? '') === '1') {
    $lecture = $token === '' ? null : PluginPrintgestionAgenttoken::peek($token, PluginPrintgestionAgenttoken::USAGE_REPORT);
    if ($lecture === null) {
        if (PluginPrintgestionAgenttoken::isWellFormed($token)) {
            PluginPrintgestionLogger::warning('agentreport', sprintf('Compte refusé (clé inconnue ou expirée) depuis %s.', $from));
        }
        throw new \Glpi\Exception\Http\NotFoundHttpException();
    }
    $demande = (string) ($_GET['pc'] ?? '');
    $entete  = ['Content-Type' => 'text/plain; charset=UTF-8'];
    if (empty($lecture['purge'])) {
        return new \Symfony\Component\HttpFoundation\Response('COMPTE REFUSE', 200, $entete);
    }
    $vu = PluginPrintgestionAgentreport::countProbe((int) $lecture['entities_id'], $demande);
    PluginPrintgestionLogger::info('agentreport', sprintf(
        'Sonde %1$s (entité %2$d) : le poste demande ce qu\'un « tout supprimer » emporterait — %3$s.',
        $demande,
        (int) $lecture['entities_id'],
        $vu['issue'] === 'ABSENT' ? 'aucune sonde de ce nom' : sprintf(
            '%1$d sonde(s), %2$d imprimante(s), %3$d ordinateur(s), %4$d objet(s) de collecte',
            $vu['agents'],
            $vu['printers'],
            $vu['computers'],
            $vu['collecte']
        )
    ));
    return new \Symfony\Component\HttpFoundation\Response($vu['issue'] === 'ABSENT'
        ? 'COMPTE ABSENT'
        : sprintf('COMPTE OK %1$d %2$d %3$d %4$d', $vu['agents'], $vu['printers'], $vu['computers'], $vu['collecte']), 200, $entete);
}

$computer = (string) ($_GET['pc'] ?? '');
$entry    = PluginPrintgestionAgenttoken::consume($token, PluginPrintgestionAgenttoken::USAGE_REPORT, $computer);
if ($entry === null) {
    // Une clé tronquée ou absente (robot) ne remplit pas le journal.
    if (PluginPrintgestionAgenttoken::isWellFormed($token)) {
        PluginPrintgestionLogger::warning('agentreport', sprintf('Compte rendu refusé (clé inconnue, expirée, déjà utilisée ou d\'un autre PC) depuis %s.', $from));
    }
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

$scheduled = (string) ($_GET['maj'] ?? '') === '1';
// « off=1 » : le fichier de retrait, qui vient de désinstaller l'agent de ce poste.
$removed   = (string) ($_GET['off'] ?? '') === '1';
// Ce que la fenêtre de retrait a demandé pour GLPI : rien, la sonde (« gl=1 »), ou tout — la sonde, ses
// imprimantes et la fiche de l'ordinateur (« gl=2 »).
$niveau      = (string) ($_GET['gl'] ?? '');
$purge_asked = $removed && in_array($niveau, ['1', '2'], true);

// Adresses des imprimantes et communauté SNMP saisies dans la fenêtre d'installation, sur le PC. Bornées ici : ce
// qui vient d'un poste client n'entre pas sans mesure, même avec une clé valable. Une liste trop longue est refusée
// et le PC le dit : coupée, elle perdrait des imprimantes, ou finirait sur une adresse tronquée. 4 000 caractères,
// soit 250 adresses environ : la valeur voyage dans une URL.
$ips       = trim((string) ($_GET['ips'] ?? ''));
if ($ips === '' && !$removed) {
    // Rien de tapé sur le PC : les adresses données avec le lien de téléchargement, si ce fichier en vient.
    $ips = str_replace("\n", ', ', trim((string) ($entry['ips'] ?? '')));
}
$trop_long = strlen($ips) > 4000;
$refus     = '';
// Refus de la saisie elle-même : dit au PC même si GLPI ne connaît pas encore la sonde.
$refus_saisie = $trop_long;
// Adresses confiées au PC (mode local, ou GLPI Inventory absent).
$au_pc = false;
if ($trop_long) {
    $ips   = '';
    $refus = 'ERREUR ' . __('Liste d\'adresses trop longue (4 000 caractères au plus) : à saisir dans GLPI, fiche du client, onglet « Déploiement Agent ».', 'printgestion');
}
// Une adresse fausse est refusée ici, avant les deux chemins (GLPI ou le PC) : sinon une sonde encore inconnue de GLPI
// recevait « sonde inconnue », et la vraie raison ne se voyait qu'à l'essai suivant.
$lues = $ips !== '' ? PluginPrintgestionRaccordement::parseIps($ips) : ['ips' => [], 'errors' => []];
if (!$removed && $ips !== '' && (!empty($lues['errors']) || empty($lues['ips']))) {
    $refus_saisie = true;
    $refus        = 'ERREUR ' . mb_substr(implode(' ', $lues['errors'] ?: [__('Aucune adresse lisible.', 'printgestion')]), 0, 240);
}
// Fréquence des relevés choisie sur le PC : un code d'une liste fermée, refusé s'il n'en fait pas partie.
$rythme    = PluginPrintgestionCollectfrequency::parseInstallerChoice((string) ($_GET['freq'] ?? ''));
$community = substr(trim((string) ($_GET['snmp'] ?? '')), 0, 255);
// « mode=local » : le technicien a choisi, dans la fenêtre, que le scan soit planifié par l'agent de ce poste
// plutôt que par GLPI. Toute autre valeur (ou aucune, pour un ancien fichier) vaut « piloté par GLPI ».
$mode_local = (string) ($_GET['mode'] ?? '') === 'local';
if ($community !== '' && preg_match('/^[\\x21-\\x7E]{1,255}$/', $community) !== 1) {
    $community = '';
}

// Deux chemins, et un seul à la fois. Avec GLPI Inventory : c'est GLPI qui pilotera le scan, on crée donc le
// raccordement (plage IP, identifiants SNMP, tâches). Sans lui : personne ne pilotera, c'est le PC qui scannera, et
// on ne tente même pas le raccordement — l'assistant refuse de travailler sans le plugin voisin, et l'essayer
// n'écrirait qu'une erreur dans le journal pour une situation parfaitement normale.
// La fréquence d'abord : les tâches créées juste après naissent alors directement à la bonne cadence, et le seuil
// « cette imprimante ne remonte plus » suit du même coup (Collectfrequency::getSilentDaysForEntity()).
if (!$removed && $rythme !== null) {
    $entity = new Entity();
    if ($entity->getFromDB((int) $entry['entities_id'])) {
        $retour = PluginPrintgestionCollectfrequency::saveForEntity($entity, [
            'frequency' => $rythme['frequency'],
            'modifier'  => $rythme['modifier'],
        ]);
        PluginPrintgestionLogger::info('agentreport', sprintf(
            'Sonde %1$s : fréquence des relevés réglée depuis le PC sur « %2$s » — %3$s',
            $computer,
            $rythme['label'],
            (string) ($retour['message'] ?? '')
        ));
    }
}

// Les modules de la sonde, avant tout le reste et indépendamment des adresses : sans « Découverte réseau » et
// « Inventaire réseau », GLPI Inventory n'enverrait aucune tâche réseau à cette sonde, raccordement ou pas.
$sonde = 0;
if (!$removed && PluginPrintgestionCollectsetup::isAvailable()) {
    $sonde = PluginPrintgestionRaccordement::findAgentByComputer((int) $entry['entities_id'], $computer);
    if ($sonde > 0) {
        $profil = PluginPrintgestionCollectsetup::applyPrinterProbeProfile($sonde);
        // Un module qu'on n'a pas pu poser condamne toutes les tâches réseau de cette sonde : ça se journalise en
        // erreur, pas en information noyée au milieu du compte rendu.
        foreach ($profil['events'] as [$niveau_module, $message_module]) {
            if ($niveau_module === 'error') {
                PluginPrintgestionLogger::error('agentreport', sprintf(
                    'Sonde %1$s (agent %2$d) : %3$s — aucune tâche réseau ne lui sera envoyée.',
                    $computer,
                    $sonde,
                    $message_module
                ));
            }
        }
        PluginPrintgestionLogger::info('agentreport', sprintf(
            'Sonde %1$s (agent %2$d) : modules pour les imprimantes — %3$s',
            $computer,
            $sonde,
            implode(' ', array_column($profil['events'], 1))
        ));
    } else {
        PluginPrintgestionLogger::warning('agentreport', sprintf(
            'Sonde %s : pas encore connue de GLPI au moment du compte rendu, modules non réglés.',
            $computer
        ));
    }
}

$racc = 0;
$scan = false;
// « Le serveur a armé la découverte » : le PC peut alors réveiller son agent lui-même, sans rien attendre.
$relancer = false;
if (!$removed && $ips !== '') {
    if (!$mode_local && PluginPrintgestionCollectsetup::isAvailable()) {
        $creation = PluginPrintgestionRaccordement::createFromInstaller((int) $entry['entities_id'], $computer, $ips, $community);
        $racc     = (int) $creation['id'];
        $relancer = !empty($creation['triggered']);
        // La cause exacte, renvoyée au PC. Sans elle, un chevauchement de plages ou une tâche désactivée se
        // terminait par une réponse vide et un « rien à lancer » dans la fenêtre : le technicien repartait sans
        // savoir, et la raison dormait dans le journal du raccordement, côté serveur.
        if (!$relancer && !$refus_saisie) {
            $cause = trim((string) end($creation['messages']));
            if ($cause !== '') {
                $refus = 'ERREUR ' . preg_replace('/\s+/', ' ', mb_substr($cause, 0, 240));
            }
        }
        PluginPrintgestionLogger::info('agentreport', sprintf(
            'Sonde %1$s : adresses déclarées depuis le PC (%2$s) — %3$s',
            $computer,
            $ips,
            implode(' ', $creation['messages'])
        ));
    } else {
        // Choisi en local, ou GLPI Inventory absent : c'est l'agent du poste qui planifiera et scannera, et la
        // réponse « SCANS » lui donne les plages et la cadence. Un fichier d'installation d'avant (sans « plages=1 »)
        // ne sait écrire qu'une plage, du minimum au maximum : refusé si elle déborde trop des adresses saisies.
        $listes = array_keys($lues['ips']);
        $scan   = empty($lues['errors']) && !empty($listes);
        $au_pc  = true;
        if ($scan && empty($_GET['plages']) && max($listes) - min($listes) >= PluginPrintgestionRaccordement::MAX_IPS) {
            $scan  = false;
            $refus = 'ERREUR ' . __('Adresses trop éloignées pour ce fichier d\'installation : en télécharger un nouveau dans GLPI.', 'printgestion');
        }
        $refus_saisie = !$scan;
        if ($scan && $mode_local) {
            PluginPrintgestionLogger::info('agentreport', sprintf(
                'Sonde %s : scan local demandé depuis le PC — la ToolBox de l\'agent s\'en charge, aucune tâche créée dans GLPI.',
                $computer
            ));
        }
    }
}

// Raccordement sans saisie : aucune adresse saisie sur le PC (et le scan n'a pas été confié au poste) — le réseau du
// PC de la sonde est déclaré d'office, 254 adresses au plus. Si GLPI ne connaît pas encore la sonde ou son adresse
// (l'inventaire du PC n'est pas arrivé), le compte rendu le note et la tâche des raccordements s'en charge.
$attente_auto = false;
if (!$removed && $ips === '' && !$trop_long && !$mode_local && PluginPrintgestionCollectsetup::isAvailable() && PluginPrintgestionRaccordement::isAutoEnabled()) {
    $auto = PluginPrintgestionRaccordement::createAutomatic((int) $entry['entities_id'], $computer, $community);
    if ($auto === null) {
        $attente_auto = true;
        PluginPrintgestionLogger::info('agentreport', sprintf(
            'Sonde %s : aucune adresse saisie, et GLPI ne connaît pas encore le réseau de ce PC — raccordement d\'office laissé à la tâche des raccordements.',
            $computer
        ));
    } else {
        $ips      = (string) $auto['ips'];
        $racc     = (int) $auto['id'];
        $relancer = !empty($auto['triggered']);
        PluginPrintgestionLogger::info('agentreport', sprintf(
            'Sonde %1$s : aucune adresse saisie, raccordement sans saisie sur %2$s — %3$s',
            $computer,
            $ips !== '' ? $ips : 'aucun réseau',
            implode(' ', $auto['messages'])
        ));
    }
}

if (!PluginPrintgestionAgentreport::record((int) $entry['entities_id'], $computer, (string) ($entry['platform'] ?? ''), $scheduled, $removed, $ips, $racc, $scan, $attente_auto, $au_pc)) {
    // Nom de PC vide ou configuration non écrite : rien à dire au PC, tout est déjà dans le journal du plugin.
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
// 1.0.3 : agent retiré du poste, son script de sonde avec lui — sa clé ne vaut plus rien.
if ($removed) {
    PluginPrintgestionProbekey::revoke((int) $entry['entities_id'], $computer);
} else {
    // Script de sonde posé ou non par le fichier d'installation (« sonde=ok|echec|sanscron », cause bornée) : un échec
    // est une erreur de la sonde, refermée quand le script finit par s'enregistrer. Un ancien fichier n'en dit rien.
    $pose = (string) ($_GET['sonde'] ?? '');
    if (in_array($pose, ['ok', 'echec', 'sanscron'], true)) {
        PluginPrintgestionProbeevent::fromInstaller((int) $entry['entities_id'], $computer, $sonde, $pose, mb_substr(trim((string) ($_GET['sondecause'] ?? '')), 0, 250));
    }
}

PluginPrintgestionLogger::info('agentreport', $removed
    ? sprintf(
        'Sonde %1$s (%2$s, entité %3$d) : agent retiré du poste, déclaré depuis %4$s.',
        $computer,
        (string) ($entry['platform'] ?? ''),
        (int) $entry['entities_id'],
        $from
    )
    : sprintf(
        'Sonde %1$s (%2$s, entité %3$d) : mise à jour automatique %4$s à l\'installation, déclaré depuis %5$s.',
        $computer,
        (string) ($entry['platform'] ?? ''),
        (int) $entry['entities_id'],
        $scheduled ? 'posée' : 'non posée',
        $from
    ));

// Trace dans l'historique de l'entité, là où le gestionnaire regarde : la sonde a été installée, et voilà ce
// qu'elle a reçu. Sans auteur — personne n'était connecté, c'est la clé qui a ouvert.
try {
    Log::history((int) $entry['entities_id'], Entity::class, [0, '', $removed
        ? sprintf(
            __('Sonde %1$s : GLPI Agent retiré du poste (TAG « %2$s »).', 'printgestion'),
            $computer,
            (string) ($entry['tag'] ?? '')
        )
        : sprintf(
            __('Sonde %1$s installée (TAG « %2$s ») : mise à jour automatique %3$s sur le PC.', 'printgestion'),
            $computer,
            (string) ($entry['tag'] ?? ''),
            $scheduled ? __('posée', 'printgestion') : __('non posée', 'printgestion')
        )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
} catch (Throwable $e) {
    PluginPrintgestionLogger::warning('agentreport', 'Historique de l\'entité non écrit pour un compte rendu d\'installation.', $e);
}

// La sonde supprimée de GLPI, si le fichier de retrait l'a demandé et que la clé le permet. Le PC reçoit l'issue et
// l'affiche : « supprimée », « introuvable » ou « refusée ».
$reponse = '';
if ($purge_asked) {
    // Le pouvoir vient de la clé : elle n'existe que parce que quelqu'un ayant le droit « Retirer une sonde » a
    // téléchargé ce fichier de retrait. Une clé d'installation, elle, ne supprime rien.
    $compte = empty($entry['purge'])
        ? ['issue' => 'REFUSE', 'agents' => 0, 'printers' => 0, 'computers' => 0]
        : PluginPrintgestionAgentreport::purgeProbe((int) $entry['entities_id'], $computer, $niveau === '2');
    $reponse = $compte['issue'] === 'TOTAL'
        ? sprintf('PURGE TOTAL %1$d %2$d %3$d %4$d', $compte['agents'], $compte['printers'], $compte['computers'], $compte['collecte'])
        : 'PURGE ' . $compte['issue'];
    $auteur  = getUserName((int) ($entry['users_id'] ?? 0));
    $detail  = sprintf(
        __('%1$d sonde(s), %2$d imprimante(s), %3$d ordinateur(s), %4$d objet(s) de collecte', 'printgestion'),
        $compte['agents'],
        $compte['printers'],
        $compte['computers'],
        $compte['collecte']
    );
    PluginPrintgestionLogger::info('agentreport', sprintf(
        'Sonde %1$s (entité %2$d) : suppression dans GLPI demandée par le fichier de retrait de %3$s — %4$s (%5$s).',
        $computer,
        (int) $entry['entities_id'],
        $auteur,
        empty($entry['purge']) ? 'refusée, ce fichier n\'en avait pas le droit' : $compte['issue'],
        $detail
    ));
    if (in_array($compte['issue'], ['OK', 'TOTAL'], true)) {
        try {
            Log::history((int) $entry['entities_id'], Entity::class, [0, '', sprintf(
                __('Suppression depuis le fichier de retrait de %1$s, poste %2$s : %3$s.', 'printgestion'),
                $auteur,
                $computer,
                $detail
            )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::warning('agentreport', 'Historique de l\'entité non écrit pour une suppression demandée depuis un poste.', $e);
        }
    }
}

// Le PC scanne lui-même : on lui rend les plages à balayer, calculées ici par l'analyseur d'adresses du plugin —
// pas par un bout d'arithmétique en batch.
if ($scan) {
    $adresses = PluginPrintgestionRaccordement::parseIps($ips)['ips'];
    if (!empty($adresses)) {
        $longs   = array_keys($adresses);
        // La cadence part avec la plage, dans le format de la ToolBox de l'agent : le même sur les trois systèmes.
        $rythme  ??= PluginPrintgestionCollectfrequency::parseInstallerChoice(PluginPrintgestionCollectfrequency::INSTALLER_DEFAULT);
        $reponse  = empty($_GET['plages'])
            ? sprintf('SCAN %1$s %2$s %3$s', long2ip((int) min($longs)), long2ip((int) max($longs)), $rythme['toolbox'])
            : sprintf('SCANS %1$s %2$s', implode(',', array_map(
                static fn(array $groupe): string => long2ip($groupe[0]) . '-' . long2ip($groupe[1]),
                PluginPrintgestionRaccordement::groupIps($longs)
            )), $rythme['toolbox']);
        PluginPrintgestionLogger::info('agentreport', sprintf(
            'Sonde %1$s : GLPI Inventory absent, scan confié à la ToolBox de l\'agent sur %2$s.',
            $computer,
            substr($reponse, (int) strpos($reponse, ' ') + 1)
        ));
    }
    // Le PC suivra lui-même ce que la ToolBox trouve : même clé de suivi que le chemin piloté.
    if ($reponse !== '') {
        $suivi = (string) PluginPrintgestionAgenttoken::createProgress((int) $entry['entities_id'], $computer, $ips, true);
        if ($suivi !== '') {
            $reponse .= ' ' . PluginPrintgestionAgenttoken::getProgressURL($suivi);
        }
    }
} elseif ($relancer) {
    // La découverte est armée côté serveur : le PC n'a plus qu'à faire rappeler GLPI par son agent, depuis sa
    // propre interface locale. C'est ce qui remplace l'attente d'un intervalle d'inventaire.
    // « RUN » suivi de l'adresse de suivi : le PC réveille son agent, puis regarde ce que la découverte trouve.
    // Sans suivi, le raccordement n'avancerait que le jour où quelqu'un ouvre son écran dans GLPI.
    $reponse = 'RUN';
    $suivi   = (string) PluginPrintgestionAgenttoken::createProgress((int) $entry['entities_id'], $computer, $ips, false);
    if ($suivi !== '') {
        $reponse .= ' ' . PluginPrintgestionAgenttoken::getProgressURL($suivi);
        // L'agent parcourt encore une ancienne plage, que GLPI vient de remplacer : le PC relance son service d'abord. Un
        // ancien fichier d'installation ignore ce mot.
        if (PluginPrintgestionCollectsetup::hasStoppedSearch()) {
            $reponse .= ' RELANCE';
        }
    }
    PluginPrintgestionLogger::info('agentreport', sprintf(
        'Sonde %1$s : découverte armée, réveil local demandé au PC (raccordement %2$d).',
        $computer,
        $racc
    ));
}

// Adresses refusées telles quelles : la vraie raison d'abord, sonde connue ou non.
if ($reponse === '' && $refus_saisie && !$removed && $refus !== '') {
    $reponse = $refus;
    PluginPrintgestionLogger::warning('agentreport', sprintf('Sonde %1$s : adresses refusées, rien n\'est configuré — %2$s', $computer, substr($refus, 7)));
}
// GLPI ne connaît pas encore la sonde : ni ses modules ni ses imprimantes n'ont pu être réglés. Le PC doit le
// dire au lieu d'annoncer une fin normale. Un ancien fichier, qui ne connaît pas cette réponse, l'ignore.
if ($reponse === '' && !$removed && PluginPrintgestionCollectsetup::isAvailable() && $sonde === 0) {
    $reponse = 'NOAGENT';
}
if ($reponse === '' && $refus !== '') {
    $reponse = $refus;
}

// Le PC n'attend rien d'autre : une page d'erreur ne doit pas passer pour un succès.
return new \Symfony\Component\HttpFoundation\Response($reponse, $reponse === '' ? 204 : 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
