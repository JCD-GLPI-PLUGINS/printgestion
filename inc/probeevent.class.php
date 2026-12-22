<?php
/**
 * PluginPrintgestionProbeevent — les erreurs des sondes (1.0.3) : ce qui ne va pas sur le PC d'une sonde ou dans son
 * dialogue avec GLPI. Jamais une erreur d'imprimante : celles-là sont relevées par la sonde et rangées à part
 * (PluginPrintgestionPrinterstatus, onglet « Erreurs et alertes » de chaque imprimante).
 *
 * D'où elles viennent :
 *  - du PC (front/probe.php?a=report). Le script de sonde garde chaque erreur dans une file sur le PC (erreurs.json)
 *    et l'envoie au passage suivant, jusqu'à ce que GLPI l'ait reçue : GLPI injoignable, relevé interrompu ou non
 *    reçu, GLPI Agent arrêté, nouvelle version du script refusée, erreur inattendue. Le lanceur (tâche planifiée,
 *    cron, launchd) signale lui-même, par PowerShell ou curl, ce que le script ne peut pas dire : GLPI Agent ou script
 *    introuvable, script arrêté net (avec ses premières lignes d'erreur) ;
 *  - des comptes rendus que GLPI reçoit déjà : mise à jour de l'agent en échec, installeur absent du serveur
 *    (PluginPrintgestionProbekey), script de sonde non posé par le fichier d'installation (front/agentreport.php),
 *    module Perl manquant pour lire les imprimantes (relevé d'état) ;
 *  - des veilleurs de GLPI, pour ce que le PC ne peut pas dire (tâche des raccordements, toutes les dix minutes) :
 *    sans nouvelles depuis plusieurs jours, mise à jour envoyée sans compte rendu, relevé demandé et jamais reçu.
 *
 * Une erreur s'ouvre, puis se ferme d'elle-même quand sa cause disparaît : passage suivant terminé, relevé reçu,
 * mise à jour réussie, agent qui répond. La même erreur qui revient ne crée pas de ligne : elle compte ses
 * occurrences. Les erreurs ouvertes font le statut « Erreur rencontrée » (listes des sondes et des raccordements,
 * onglet Alertes, carte Santé) ; l'historique (douze mois) est sur la page de la sonde.
 *
 * Rien ici ne lève d'exception vers l'appelant : signaler une erreur ne doit jamais en créer une autre.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbeevent extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    const TABLE = 'glpi_plugin_printgestion_probeevents';

    /** Historique gardé : douze mois, comme celui des imprimantes. */
    const RETENTION_DAYS = 365;

    /** Installeur envoyé et toujours sans compte rendu au-delà de ce délai (secondes) : signalé. */
    const UPDATE_SILENCE = 7200;

    /** Relevé demandé et toujours pas reçu au-delà de ce délai (secondes) : signalé. */
    const STATUS_SILENCE = 3600;

    /** Erreurs lues d'un envoi du PC, au plus. */
    const MAX_REPORT = 100;

    /** Clé de sonde sans agent dans GLPI et sans nouvelles depuis ce délai (jours) : retirée par le veilleur. */
    const ORPHAN_KEY_DAYS = 30;

    /** Où l'erreur s'est produite. */
    const SOURCES = ['installation', 'lanceur', 'script', 'agent', 'maj', 'releve', 'connexion', 'tag', 'serveur'];

    /** Ce que le PC peut signaler lui-même ; le reste n'est constaté que par GLPI. */
    const PC_SOURCES = ['lanceur', 'script', 'agent', 'maj', 'releve', 'connexion', 'tag'];


    static function getTypeName($nb = 0) {
        return _n('Erreur de sonde', 'Erreurs de sonde', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return self::TABLE;
        }
        return parent::getTable($classname);
    }

    private static function now(): string {
        return date('Y-m-d H:i:s');
    }

    // ── Schéma ─────────────────────────────────────────────────────────────────

    /**
     * Tables et colonnes de la 1.0.3 ajoutées après la première publication de ce numéro : posées à la première
     * utilisation, sans attendre « Mettre à jour » ni une réinstallation forcée. Une fois par requête, puis gardé en
     * cache. Faux si quelque chose manque encore (droits de la base) : les erreurs ne s'enregistrent pas, le reste
     * marche.
     */
    public static function ensureSchema(): bool {
        // Tables et colonnes de la 1.0.3 posées en un seul endroit (PluginPrintgestionSchema::ensureLate()), avec un
        // cache propre à la base.
        return PluginPrintgestionSchema::ensureLate();
    }

    // ── La sonde d'une erreur ──────────────────────────────────────────────────

    /** La sonde d'une ligne de clé (PluginPrintgestionProbekey). */
    public static function fromProbekey(array $row): array {
        return [
            'agents_id'    => (int) ($row['agents_id'] ?? 0),
            'probekeys_id' => (int) ($row['id'] ?? 0),
            'entities_id'  => (int) ($row['entities_id'] ?? 0),
            'computer'     => mb_substr(trim((string) ($row['computer'] ?? '')), 0, 255),
        ];
    }

    /** La sonde d'un PC désigné par son nom dans une entité (fichier d'installation), et son agent s'il est connu. */
    public static function fromComputer(int $entities_id, string $computer, int $agents_id = 0): array {
        return [
            'agents_id'    => max(0, $agents_id),
            'probekeys_id' => 0,
            'entities_id'  => $entities_id,
            'computer'     => PluginPrintgestionProbekey::normalizeComputer($computer),
        ];
    }

    /** Ce qui désigne la sonde : son agent s'il est connu, sinon sa clé, sinon le nom du PC dans l'entité. */
    private static function ownerWhere(array $owner): array {
        if ((int) $owner['agents_id'] > 0) {
            return ['agents_id' => (int) $owner['agents_id']];
        }
        if ((int) $owner['probekeys_id'] > 0) {
            return ['agents_id' => 0, 'probekeys_id' => (int) $owner['probekeys_id']];
        }
        return ['agents_id' => 0, 'probekeys_id' => 0, 'entities_id' => (int) $owner['entities_id'], 'computer' => (string) $owner['computer']];
    }

    // ── Ouvrir, fermer ─────────────────────────────────────────────────────────

    /**
     * Ouvre une erreur, ou compte une occurrence de plus si la même est déjà ouverte.
     *
     * @param array $opt count (occurrences), begin / last (horodatages du PC), closed (fait passé : historique
     *                   seulement), once (déjà ouverte : rien à compter, cas des veilleurs), throw (erreur d'écriture
     *                   relancée vers l'appelant au lieu d'être seulement journalisée : réception des envois du PC)
     * @return bool une erreur a été ouverte (pas une occurrence de plus)
     */
    public static function raise(array $owner, string $source, string $code, string $message, string $details = '', array $opt = []): bool {
        global $DB;

        try {
            if (!in_array($source, self::SOURCES, true)) {
                return false;
            }
            if (!self::ensureSchema()) {
                throw new RuntimeException('table des erreurs de sondes absente');
            }
            $now     = self::now();
            $code    = mb_substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower($code)), 0, 40) ?: 'inconnu';
            $message = mb_substr(trim($message), 0, 255);
            $details = mb_substr(trim($details), 0, 2000);
            $count   = max(1, (int) ($opt['count'] ?? 1));
            $last    = isset($opt['last']) && (int) $opt['last'] > 0 ? date('Y-m-d H:i:s', (int) $opt['last']) : $now;
            $begin   = isset($opt['begin']) && (int) $opt['begin'] > 0 ? date('Y-m-d H:i:s', (int) $opt['begin']) : $last;
            $closed  = !empty($opt['closed']);
            $open    = $closed ? null : $DB->request([
                'FROM'  => self::TABLE,
                'WHERE' => self::ownerWhere($owner) + ['source' => $source, 'code' => $code, 'date_end' => null],
                'LIMIT' => 1,
            ])->current();
            if (is_array($open)) {
                if (!empty($opt['once'])) {
                    return false;
                }
                $DB->update(self::TABLE, [
                    'message'     => $message !== '' ? $message : (string) $open['message'],
                    'details'     => $details !== '' ? $details : $open['details'],
                    'occurrences' => (int) $open['occurrences'] + $count,
                    'date_last'   => max((string) $open['date_last'], $last),
                    'date_mod'    => $now,
                ], ['id' => (int) $open['id']]);
                return false;
            }
            $DB->insert(self::TABLE, [
                'entities_id'   => (int) $owner['entities_id'],
                'is_recursive'  => 0,
                'agents_id'     => (int) $owner['agents_id'],
                'probekeys_id'  => (int) $owner['probekeys_id'],
                'computer'      => (string) $owner['computer'],
                'source'        => $source,
                'code'          => $code,
                'message'       => $message,
                'details'       => $details !== '' ? $details : null,
                'occurrences'   => $count,
                'date_begin'    => min($begin, $last),
                'date_last'     => $last,
                'date_end'      => $closed ? $now : null,
                'date_creation' => $now,
                'date_mod'      => $now,
            ]);
            if (!$closed) {
                PluginPrintgestionLogger::warning('probeevent', sprintf(
                    'Sonde %1$s (agent %2$d) : erreur rencontrée — %3$s / %4$s : %5$s',
                    (string) $owner['computer'],
                    (int) $owner['agents_id'],
                    $source,
                    $code,
                    $message
                ));
                self::syncView((int) $owner['agents_id']);
            }
            return !$closed;
        } catch (Throwable $e) {
            self::fail('Erreur de sonde non enregistrée (' . $source . ' / ' . $code . ').', $e);
            if (!empty($opt['throw'])) {
                throw $e;
            }
            return false;
        }
    }

    /**
     * Clés remplacées (réinstallation, clé fantôme d'un même agent) : leurs erreurs, ouvertes et refermées, passent à la
     * nouvelle clé. Ouvertes, elles se refermeront avec elle ; sinon elles resteraient sans propriétaire.
     */
    public static function moveToKey(array $old_ids, int $new_id): void {
        global $DB;

        $old_ids = array_values(array_filter(array_map('intval', $old_ids), static fn(int $id): bool => $id > 0 && $id !== $new_id));
        if ($old_ids === [] || $new_id <= 0) {
            return;
        }
        try {
            if (self::ensureSchema()) {
                $DB->update(self::TABLE, ['probekeys_id' => $new_id, 'date_mod' => self::now()], ['probekeys_id' => $old_ids]);
            }
        } catch (Throwable $e) {
            self::fail('Erreurs d\'une clé de sonde remplacée non reprises par la nouvelle.', $e);
        }
    }

    /**
     * Clé rattachée à son agent (passage du script, inventaire du PC, clé adoptée) : les erreurs notées sur la seule
     * clé lui reviennent, et la colonne « Erreurs de la sonde » suit tout de suite.
     */
    public static function attachToAgent(int $probekeys_id, int $agents_id): void {
        global $DB;

        if ($probekeys_id <= 0 || $agents_id <= 0) {
            return;
        }
        try {
            if (self::ensureSchema()) {
                $DB->update(self::TABLE, ['agents_id' => $agents_id, 'date_mod' => self::now()], ['probekeys_id' => $probekeys_id, 'agents_id' => 0]);
                self::syncView($agents_id);
            }
        } catch (Throwable $e) {
            self::fail('Erreurs d\'une clé de sonde non reprises par son agent.', $e);
        }
    }

    /**
     * La clé a suivi son agent dans une autre entité : ses erreurs ouvertes la suivent, pour être vues par ceux qui
     * voient la sonde. L'historique refermé garde l'entité du moment.
     */
    public static function moveEntity(int $probekeys_id, int $agents_id, int $entities_id): void {
        global $DB;

        $owners = [];
        if ($probekeys_id > 0) {
            $owners['probekeys_id'] = $probekeys_id;
        }
        if ($agents_id > 0) {
            $owners['agents_id'] = $agents_id;
        }
        if ($owners === []) {
            return;
        }
        try {
            if (self::ensureSchema()) {
                $DB->update(self::TABLE, ['entities_id' => $entities_id, 'date_mod' => self::now()], [
                    'date_end'    => null,
                    'NOT'         => ['entities_id' => $entities_id],
                    'OR'          => $owners,
                ]);
            }
        } catch (Throwable $e) {
            self::fail('Erreurs d\'une sonde non déplacées dans l\'entité de son agent.', $e);
        }
    }

    /**
     * Agent supprimé de GLPI (purge native, nettoyage des agents anciens) : ses erreurs restent à sa clé, qui retrouvera
     * l'agent au passage suivant si le PC revient (nouvel inventaire, même deviceid ou même nom).
     */
    public static function detachAgent(int $agents_id): void {
        global $DB;

        if ($agents_id <= 0) {
            return;
        }
        try {
            if (self::ensureSchema()) {
                $DB->update(self::TABLE, ['agents_id' => 0, 'date_mod' => self::now()], ['agents_id' => $agents_id]);
            }
        } catch (Throwable $e) {
            self::fail('Erreurs d\'un agent supprimé non détachées.', $e);
        }
    }

    /** Erreurs ouvertes d'une sonde, les plus récentes d'abord. */
    public static function getOpen(array $owner): array {
        global $DB;

        if (!self::ensureSchema()) {
            return [];
        }
        return iterator_to_array($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => self::ownerWhere($owner) + ['date_end' => null],
            'ORDER' => ['date_last DESC'],
        ]), false);
    }

    /**
     * Ferme les erreurs ouvertes d'une sonde pour une source, toutes ou seulement certains codes.
     *
     * @return int erreurs fermées
     */
    public static function resolve(array $owner, string $source, ?array $codes = null): int {
        try {
            $ids = [];
            foreach (self::getOpen($owner) as $row) {
                if ($row['source'] === $source && ($codes === null || in_array((string) $row['code'], $codes, true))) {
                    $ids[] = (int) $row['id'];
                }
            }
            return self::closeIds($ids, $owner);
        } catch (Throwable $e) {
            self::fail('Erreurs de sonde non fermées (' . $source . ').', $e);
            return 0;
        }
    }

    private static function closeIds(array $ids, array $owner): int {
        global $DB;

        if ($ids === []) {
            return 0;
        }
        $DB->update(self::TABLE, ['date_end' => self::now(), 'date_mod' => self::now()], ['id' => $ids, 'date_end' => null]);
        PluginPrintgestionLogger::info('probeevent', sprintf(
            'Sonde %1$s (agent %2$d) : %3$d erreur(s) refermée(s), cause disparue.',
            (string) $owner['computer'],
            (int) $owner['agents_id'],
            count($ids)
        ));
        self::syncView((int) $owner['agents_id']);
        return count($ids);
    }

    // ── Ce que le PC signale ───────────────────────────────────────────────────

    private static function cleanText(string $text, int $max, bool $single = false): string {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', ' ', $text);
        // Message : une ligne (journal, listes) ; détail : ses lignes, sans retour chariot.
        $text = (string) preg_replace($single ? '/[\r\n\t]+/' : '/\r/', $single ? ' ' : '', $text);
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        // Caractères de contrôle C1 : un texte cp1252 lu comme Latin-1 en route (apostrophe de Windows, par exemple).
        $text = (string) preg_replace('/[\x{80}-\x{9F}]+/u', '', $text);
        return mb_substr(trim($text), 0, $max);
    }

    /** Horodatage du PC, gardé s'il est vraisemblable (pendant la conservation, pas dans le futur). */
    private static function cleanTime($value): ?int {
        $time = is_numeric($value) ? (int) $value : 0;
        return $time > time() - (self::RETENTION_DAYS + 30) * DAY_TIMESTAMP && $time < time() + DAY_TIMESTAMP ? $time : null;
    }

    /**
     * Erreurs envoyées par le PC (file du script, signalement de secours du lanceur). Une ligne illisible est comptée
     * comme reçue et ignorée : le PC ne la renverrait pas indéfiniment. Une ligne lisible que la base refuse lève une
     * exception : la page répond « non enregistrée » et le PC garde toute sa file pour le passage suivant.
     *
     * @return int lignes reçues (écrites ou ignorées)
     * @throws Throwable base indisponible ou écriture refusée
     */
    public static function receive(array $probe, array $events): int {
        $owner    = self::fromProbekey($probe);
        $received = 0;
        foreach (array_slice($events, 0, self::MAX_REPORT) as $event) {
            $received++;
            if (!is_array($event)) {
                continue;
            }
            $source = (string) ($event['source'] ?? '');
            $code   = (string) ($event['code'] ?? '');
            if (!in_array($source, self::PC_SOURCES, true) || $code === '') {
                continue;
            }
            $first = self::cleanTime($event['first'] ?? null);
            $last  = self::cleanTime($event['last'] ?? null);
            // « Relevé non reçu » alors que GLPI l'a bien rangé après (réponse perdue en route) : rien à signaler.
            if ($source === 'releve' && strtolower($code) === 'envoi' && $last !== null && !empty($probe['status_date'])
                && (int) strtotime((string) $probe['status_date']) >= $last) {
                continue;
            }
            $count   = max(1, min(100000, (int) ($event['count'] ?? 1)));
            $raw     = self::cleanText((string) ($event['message'] ?? ''), 250, true);
            $message = self::composeMessage($source, $code, $raw, $count);
            $details = self::cleanText((string) ($event['details'] ?? ''), 2000);
            // La cause dite par le PC, quand le texte de l'écran ne la reprend pas et qu'aucun détail ne l'accompagne.
            if ($details === '' && !str_contains($message, $raw)) {
                $details = $raw;
            }
            self::raise($owner, $source, $code, $message, $details, [
                'count'  => $count,
                'begin'  => $first,
                'last'   => $last,
                // GLPI injoignable : on l'apprend une fois la liaison revenue, c'est donc déjà du passé. De même
                // pour une mise à jour réussie dont le compte rendu arrive en retard.
                'closed' => $source === 'connexion' || strtolower($code) === 'compte_rendu_ok',
                'throw'  => true,
            ]);
            if (strtolower($code) === 'compte_rendu_ok') {
                self::resolve($owner, 'maj');
            }
        }
        return $received;
    }

    /**
     * Ce que dit l'écran d'une erreur signalée par le PC, en français ; un code inconnu (script plus récent) garde son
     * texte. Jamais de date dans le texte : elles sont dans leurs colonnes, affichées au format de chacun.
     */
    private static function composeMessage(string $source, string $code, string $raw, int $count): string {
        $known = match ($source . '/' . strtolower($code)) {
            'lanceur/perl_absent'     => __('GLPI Agent introuvable sur le PC : le script de sonde ne peut plus tourner (agent désinstallé, déplacé ou abîmé).', 'printgestion'),
            'lanceur/script_absent'   => __('Script de sonde absent du PC : à reposer depuis la page de la sonde (« Reposer le script de sonde »).', 'printgestion'),
            'lanceur/script_crash'    => sprintf(__('Le script de sonde s\'est arrêté net (%s) : la cause est dans le détail.', 'printgestion'), $raw !== '' ? $raw : '?'),
            'lanceur/result_crash'    => sprintf(__('Le compte rendu de la mise à jour s\'est arrêté net (%s) : la cause est dans le détail.', 'printgestion'), $raw !== '' ? $raw : '?'),
            'script/exception'        => __('Erreur inattendue du script de sonde : le passage s\'est arrêté avant la fin.', 'printgestion'),
            'script/nouvelle_version' => __('Nouvelle version du script de sonde refusée (téléchargement interrompu ou empreinte différente) : nouvel essai au passage suivant.', 'printgestion'),
            'script/telechargement'   => __('Nouvelle version du script de sonde incomplète (coupure du réseau ou disque plein sur le PC) : nouvel essai au passage suivant.', 'printgestion'),
            'script/empreinte'        => __('Nouvelle version du script de sonde refusée : le fichier reçu n\'est pas celui de GLPI (empreinte différente). Nouvel essai au passage suivant.', 'printgestion'),
            'script/compilation'      => __('Nouvelle version du script de sonde refusée : elle ne démarre pas sur ce PC (détail). L\'ancienne reste en place et continue de tourner.', 'printgestion'),
            'lanceur/retour_arriere'  => __('Nouvelle version du script de sonde arrêtée net à son premier passage : le lanceur a remis l\'ancienne en place (détail). Elle ne sera plus proposée à ce PC tant que le script du serveur ne change pas.', 'printgestion'),
            'lanceur/connexion_perl'  => __('Le script de sonde n\'arrive plus à joindre GLPI alors que le PC, lui, y arrive : réglages réseau de GLPI Agent (proxy, certificat du serveur). La cause est dans le détail.', 'printgestion'),
            'releve/tronque'          => __('Relevé d\'état reçu incomplet par GLPI : nouvel essai au relevé suivant.', 'printgestion'),
            'connexion/refus'         => sprintf(__('GLPI refuse les appels de la sonde (%s) : module Collecte SNMP / Déploiement Agent coupé, ou plugin désactivé ?', 'printgestion'), $raw !== '' ? $raw : '?'),
            'script/fichiers'         => __('Le script de sonde n\'arrive pas à écrire ses fichiers sur le PC (disque plein, droits du dossier).', 'printgestion'),
            'agent/injoignable'       => __('GLPI Agent ne répond pas sur ce PC (service arrêté ?) : plus d\'inventaire ni de découverte réseau tant qu\'il ne repart pas.', 'printgestion'),
            'maj/compte_rendu'        => sprintf(__('Compte rendu de la mise à jour de l\'agent non reçu par GLPI : %s', 'printgestion'), $raw !== '' ? $raw : '?'),
            'maj/compte_rendu_ok'     => sprintf(__('Mise à jour de l\'agent réussie (%s) ; son compte rendu arrive en retard, GLPI était injoignable à la fin de l\'installation.', 'printgestion'), $raw !== '' ? $raw : '?'),
            'releve/exception'        => __('Le relevé d\'état des imprimantes s\'est interrompu sur le PC : la cause est dans le détail.', 'printgestion'),
            'releve/envoi'            => __('Relevé d\'état fait sur le PC, mais pas reçu par GLPI : nouvel essai au relevé suivant.', 'printgestion'),
            'tag/ecriture'            => sprintf(__('Nouveau TAG non écrit sur ce PC, l\'ancien y est resté ; nouvel essai à chaque passage. Cause : %s', 'printgestion'), $raw !== '' ? $raw : '?'),
            'tag/relance'             => sprintf(__('Nouveau TAG écrit sur ce PC, mais GLPI Agent ne s\'est pas relancé : il le prendra à son prochain démarrage. Cause : %s', 'printgestion'), $raw !== '' ? $raw : '?'),
            'connexion/injoignable'   => sprintf(_n('GLPI injoignable depuis ce PC : %d passage manqué.', 'GLPI injoignable depuis ce PC : %d passages manqués.', $count, 'printgestion'), $count)
                . ($raw !== '' ? ' ' . sprintf(__('Dernière réponse : %s', 'printgestion'), $raw) : ''),
            default                   => null,
        };
        return $known ?? ($raw !== '' ? $raw : sprintf(__('Erreur « %1$s / %2$s » signalée par le PC.', 'printgestion'), $source, $code));
    }

    // ── Ce que GLPI constate en recevant la sonde ──────────────────────────────

    /**
     * Passage de la sonde (a=hello) : ce qui est réglé se referme. Le passage précédent s'est terminé normalement
     * (« previous_ok ») : plus d'erreur de script ni de lanceur ; l'agent répond (« agent_up ») ; la sonde a le
     * script du serveur ; et bien sûr, elle donne des nouvelles.
     *
     * @param bool $agent_found l'agent vient d'être retrouvé : les erreurs notées sur la seule clé lui reviennent
     * @param bool $tag_waiting un nouveau TAG attend encore ce PC : ses erreurs de TAG restent ouvertes
     */
    public static function onHello(array $probe, array $payload, bool $agent_found = false, bool $tag_waiting = false): void {
        global $DB;

        try {
            if (!self::ensureSchema()) {
                return;
            }
            $owner = self::fromProbekey($probe);
            if ($agent_found) {
                self::attachToAgent($owner['probekeys_id'], $owner['agents_id']);
            }
            $previous_ok = isset($payload['previous_ok']) && (int) $payload['previous_ok'] === 1;
            $agent_up    = isset($payload['agent_up']) && (int) $payload['agent_up'] === 1;
            $sha         = strtolower((string) ($payload['sonde_sha'] ?? ''));
            $has_script  = $sha !== ''
                ? $sha === PluginPrintgestionProbekey::getScriptSha()
                : (int) ($payload['sonde'] ?? 0) >= PluginPrintgestionProbekey::getScriptVersion();
            // Fichiers du PC : le script 3 dit s'il a pu écrire son état ; un ancien script, seulement que son passage
            // précédent s'est terminé (ce qui ne prouvait pas l'écriture).
            $files_ok    = array_key_exists('files_ok', $payload) ? (int) $payload['files_ok'] === 1 : $previous_ok;
            $ids         = [];
            foreach (self::getOpen($owner) as $row) {
                $key = $row['source'] . '/' . $row['code'];
                // Un passage prouve l'installation (script posé, tâche planifiée qui le relance) et la liaison avec GLPI.
                // Le script a joint GLPI : « perl ne joint pas GLPI » n'a plus lieu d'être. Une nouvelle version remise
                // en arrière, refusée ou incomplète reste signalée tant que le PC n'a pas le script du serveur.
                $script_kept = in_array($key, ['lanceur/retour_arriere', 'script/nouvelle_version', 'script/telechargement', 'script/empreinte', 'script/compilation'], true);
                if ($row['source'] === 'serveur'
                    || $row['source'] === 'installation'
                    || $key === 'lanceur/connexion_perl'
                    || ($row['source'] === 'lanceur' && !$script_kept && $previous_ok)
                    || ($key === 'script/exception' && $previous_ok)
                    || ($key === 'script/fichiers' && $files_ok)
                    || ($script_kept && $has_script)
                    || ($row['source'] === 'tag' && !$tag_waiting)
                    || ($row['source'] === 'agent' && $agent_up)) {
                    $ids[] = (int) $row['id'];
                }
            }
            self::closeIds($ids, $owner);
        } catch (Throwable $e) {
            self::fail('Erreurs de sonde non refermées au passage de la sonde.', $e);
        }
    }

    /** Module Perl absent d'après le texte d'une lecture : son nom, ou ''. */
    public static function missingModule(string $error): string {
        if (preg_match('/([A-Za-z][\w:]*) perl module needs to be installed/i', $error, $m)) {
            return $m[1];
        }
        if (preg_match('/Can\'t locate ([\w\/]+)\.pm/i', $error, $m)) {
            return str_replace('/', '::', $m[1]);
        }
        return '';
    }

    /**
     * Relevé reçu (a=status) : les erreurs de relevé se referment. Un module Perl absent du PC (SNMP v3 sans
     * Crypt::Rijndael, par exemple) est une erreur de la sonde, pas de l'imprimante : ouverte tant qu'il manque.
     */
    public static function onStatus(array $probe, array $readings, ?array $reported_modules = null): void {
        try {
            if (!self::ensureSchema()) {
                return;
            }
            $owner   = self::fromProbekey($probe);
            $modules = [];
            $ips     = [];
            if ($reported_modules !== null) {
                // Script 3 : le relevé part en morceaux, le dernier dit les modules absents sur tout le relevé.
                foreach ($reported_modules as $module => $module_ips) {
                    $module = (string) preg_replace('/[^A-Za-z0-9_:]/', '', (string) $module);
                    if ($module !== '') {
                        $modules[$module] = true;
                        foreach ((array) $module_ips as $ip) {
                            $ips[] = (string) $ip;
                        }
                    }
                }
            } else {
                foreach ($readings as $reading) {
                    $module = is_array($reading) ? self::missingModule((string) ($reading['error'] ?? '')) : '';
                    if ($module !== '') {
                        $modules[$module] = true;
                        $ips[] = (string) ($reading['ip'] ?? '?');
                    }
                }
            }
            self::resolve($owner, 'releve', ['absent', 'envoi', 'exception', 'tronque']);
            if ($modules === []) {
                self::resolve($owner, 'releve', ['module']);
                return;
            }
            $names   = implode(', ', array_keys($modules));
            $message = sprintf(__('Module Perl absent du PC de la sonde (%s) : ces imprimantes ne peuvent pas être lues.', 'printgestion'), $names);
            if (isset($modules['Crypt::Rijndael'])) {
                $message .= ' ' . __('SNMP v3 sous Linux : paquet libcrypt-rijndael-perl (Debian, Ubuntu) ou perl-Crypt-Rijndael (Red Hat).', 'printgestion');
            }
            self::raise($owner, 'releve', 'module', $message, sprintf(__('Adresses concernées : %s', 'printgestion'), implode(', ', array_slice(array_unique($ips), 0, 20))));
        } catch (Throwable $e) {
            self::fail('Erreurs du relevé d\'état non mises à jour.', $e);
        }
    }

    /** Compte rendu du fichier d'installation : le script de sonde a-t-il été posé ? */
    public static function fromInstaller(int $entities_id, string $computer, int $agents_id, string $pose, string $cause): void {
        try {
            if ($computer === '' || !self::ensureSchema()) {
                return;
            }
            if ($agents_id <= 0) {
                $agents_id = PluginPrintgestionRaccordement::findAgentByComputer($entities_id, $computer);
            }
            $owner = self::fromComputer($entities_id, $computer, $agents_id);
            if ($pose === 'ok') {
                self::resolve($owner, 'installation');
                return;
            }
            $message = $pose === 'sanscron'
                ? __('Script de sonde posé, mais cron est absent de ce PC : il ne repassera pas tout seul (installer cron ou cronie, puis bouton « Reposer le script de sonde » de sa fiche).', 'printgestion')
                : sprintf(__('Script de sonde non posé par le fichier d\'installation : %s', 'printgestion'), $cause !== '' ? $cause : __('cause dans le journal du PC', 'printgestion'));
            self::raise($owner, 'installation', $pose === 'sanscron' ? 'cron' : 'pose', $message, $cause);
        } catch (Throwable $e) {
            self::fail('Compte rendu d\'installation : erreur de sonde non enregistrée.', $e);
        }
    }

    /** Sonde enregistrée (clé posée) : l'installation a abouti. */
    public static function onEnroll(array $probe): void {
        try {
            if (!self::ensureSchema()) {
                return;
            }
            $owner = self::fromProbekey($probe);
            self::resolve($owner, 'installation');
            // Erreurs notées sur le seul nom du PC avant que GLPI connaisse son agent.
            self::resolve(self::fromComputer((int) $probe['entities_id'], (string) $probe['computer']), 'installation');
        } catch (Throwable $e) {
            self::fail('Enregistrement de la sonde : erreurs d\'installation non refermées.', $e);
        }
    }

    /** Sonde retirée du PC : ses erreurs ouvertes n'ont plus d'objet. */
    public static function closeAll(int $entities_id, string $computer, int $agents_id = 0): void {
        global $DB;

        try {
            if (!self::ensureSchema()) {
                return;
            }
            $computer = PluginPrintgestionProbekey::normalizeComputer($computer);
            $where    = $agents_id > 0
                ? ['agents_id' => $agents_id]
                : ['entities_id' => $entities_id, 'computer' => $computer];
            if ($agents_id <= 0 && $computer === '') {
                return;
            }
            $agents = [$agents_id => true];
            foreach ($DB->request(['SELECT' => ['agents_id'], 'DISTINCT' => true, 'FROM' => self::TABLE, 'WHERE' => $where + ['date_end' => null]]) as $row) {
                $agents[(int) $row['agents_id']] = true;
            }
            $DB->update(self::TABLE, ['date_end' => self::now(), 'date_mod' => self::now()], $where + ['date_end' => null]);
            foreach (array_keys($agents) as $id) {
                self::syncView((int) $id);
            }
        } catch (Throwable $e) {
            self::fail('Sonde retirée : ses erreurs ouvertes ne sont pas refermées.', $e);
        }
    }

    /** Agent supprimé et sa sonde retirée : son historique d'erreurs part avec lui. */
    public static function forgetAgent(int $agents_id): void {
        global $DB;

        if ($agents_id <= 0 || !self::ensureSchema()) {
            return;
        }
        $DB->delete(self::TABLE, ['agents_id' => $agents_id]);
    }

    // ── Veilleurs de GLPI ──────────────────────────────────────────────────────

    /**
     * Ce que le PC ne peut pas dire, constaté ici (tâche des raccordements) : sans nouvelles depuis plusieurs jours,
     * installeur envoyé sans compte rendu, relevé demandé et jamais reçu. Puis l'historique ancien part.
     *
     * @return array ['opened' => int]
     */
    public static function watch(): array {
        global $DB;

        $done = ['opened' => 0];
        if (!self::ensureSchema()) {
            return $done;
        }
        $keys  = PluginPrintgestionProbekey::getTable();
        $now   = time();
        $stale = date('Y-m-d H:i:s', $now - PluginPrintgestionProbekey::STALE_DAYS * DAY_TIMESTAMP);
        $once  = ['once' => true];

        // Le début de chaque erreur est l'heure du fait (dernier contact, envoi de l'installeur, demande du relevé) : la
        // page de la sonde dit « depuis le … » sans date écrite dans le texte.
        foreach ($DB->request(['FROM' => $keys, 'WHERE' => ['last_contact' => ['<', $stale]]]) as $row) {
            if (self::raise(self::fromProbekey($row), 'serveur', 'silence',
                sprintf(__('Sans nouvelles du PC depuis plus de %d jours : PC éteint, tâche planifiée supprimée, ou GLPI injoignable depuis ce PC.', 'printgestion'), PluginPrintgestionProbekey::STALE_DAYS),
                '', $once + ['begin' => (int) strtotime((string) $row['last_contact'])])) {
                $done['opened']++;
            }
        }
        foreach ($DB->request(['FROM' => $keys, 'WHERE' => [
            'update_state' => PluginPrintgestionProbekey::STATE_SENT,
            'update_date'  => ['<', date('Y-m-d H:i:s', $now - self::UPDATE_SILENCE)],
        ]]) as $row) {
            if (self::raise(self::fromProbekey($row), 'maj', 'sans_compte_rendu',
                sprintf(__('Installeur %s envoyé à la sonde, toujours sans compte rendu deux heures après : installation bloquée, ou PC éteint pendant l\'installation (constaté par GLPI).', 'printgestion'), (string) ($row['update_to'] ?? '?')),
                '', $once + ['begin' => (int) strtotime((string) $row['update_date'])])) {
                $done['opened']++;
            }
        }
        foreach ($DB->request(['FROM' => $keys, 'WHERE' => [
            'agents_id'    => ['>', 0],
            'last_contact' => ['>=', $stale],
            'status_asked' => ['<', date('Y-m-d H:i:s', $now - self::STATUS_SILENCE)],
            'OR'           => [['status_date' => null], ['status_date' => ['<', new \Glpi\DBAL\QueryExpression($DB::quoteName('status_asked'))]]],
        ]]) as $row) {
            if (self::raise(self::fromProbekey($row), 'releve', 'absent',
                __('Relevé d\'état demandé à la sonde, jamais reçu une heure après : il s\'arrête sur le PC avant d\'être envoyé (constaté par GLPI).', 'printgestion'),
                '', $once + ['begin' => (int) strtotime((string) $row['status_asked'])])) {
                $done['opened']++;
            }
        }
        // Erreurs notées sur le seul nom du PC (installation signalée avant que GLPI connaisse l'agent) : rattachées à
        // l'agent dès qu'il est connu, pour paraître sur sa ligne.
        // En roulement : les moins récemment essayées d'abord, et une erreur qui ne trouve pas son agent repasse en fin de
        // file (date_mod) ; aucune ne bloque les autres.
        $tried = [];
        foreach ($DB->request([
            'SELECT'  => ['entities_id', 'computer', 'MAX' => 'date_mod AS tried'],
            'FROM'    => self::TABLE,
            'WHERE'   => ['agents_id' => 0, 'probekeys_id' => 0, 'date_end' => null],
            'GROUPBY' => ['entities_id', 'computer'],
            'ORDER'   => ['tried ASC'],
            'LIMIT'   => 200,
        ]) as $row) {
            $where     = ['agents_id' => 0, 'probekeys_id' => 0, 'entities_id' => (int) $row['entities_id'], 'computer' => (string) $row['computer']];
            $agents_id = PluginPrintgestionRaccordement::findAgentByComputer((int) $row['entities_id'], (string) $row['computer']);
            if ($agents_id > 0) {
                $DB->update(self::TABLE, ['agents_id' => $agents_id, 'date_mod' => self::now()], $where);
                self::syncView($agents_id);
            } else {
                $tried[] = $where;
            }
        }
        foreach ($tried as $where) {
            $DB->update(self::TABLE, ['date_mod' => self::now()], $where + ['date_end' => null]);
        }
        // Clé sans agent et sans nouvelles depuis ORPHAN_KEY_DAYS jours (PC retiré, agent supprimé de GLPI) : retirée,
        // ses erreurs refermées. Un PC qui reviendrait se réinstalle avec le fichier d'installation de l'entité.
        foreach ($DB->request(['FROM' => $keys, 'WHERE' => [
            'agents_id'    => 0,
            'last_contact' => ['<', date('Y-m-d H:i:s', $now - self::ORPHAN_KEY_DAYS * DAY_TIMESTAMP)],
        ], 'LIMIT' => 200]) as $row) {
            $DB->update(self::TABLE, ['date_end' => self::now(), 'date_mod' => self::now()], ['probekeys_id' => (int) $row['id'], 'date_end' => null]);
            $DB->delete($keys, ['id' => (int) $row['id']]);
            PluginPrintgestionLogger::info('probeevent', sprintf('Clé de la sonde %1$s (entité %2$d) retirée : sans agent dans GLPI et sans nouvelles depuis %3$d jours.',
                (string) $row['computer'], (int) $row['entities_id'], self::ORPHAN_KEY_DAYS));
        }
        // Installeur toujours en attente de compte rendu ? Plus de mise à jour en cours : l'alerte n'a plus d'objet.
        foreach ($DB->request([
            'SELECT'    => ['e.id', 'e.agents_id', 'e.computer', 'e.probekeys_id'],
            'FROM'      => self::TABLE . ' AS e',
            'LEFT JOIN' => [$keys . ' AS k' => ['ON' => ['e' => 'probekeys_id', 'k' => 'id']]],
            'WHERE'     => [
                'e.source'   => 'maj',
                'e.code'     => 'sans_compte_rendu',
                'e.date_end' => null,
                'OR'         => [['k.id' => null], ['NOT' => ['k.update_state' => PluginPrintgestionProbekey::STATE_SENT]]],
            ],
        ]) as $row) {
            self::closeIds([(int) $row['id']], ['agents_id' => (int) $row['agents_id'], 'computer' => (string) $row['computer']]);
        }
        // Historique ancien : par paquets (PluginPrintgestionPurge), un rattrapage ne bloque pas la table.
        PluginPrintgestionPurge::deleteInBatches(self::TABLE, ['date_end' => ['<', date('Y-m-d H:i:s', $now - self::RETENTION_DAYS * DAY_TIMESTAMP)]], 'probeevent');
        return $done;
    }

    // ── Vue des sondes, écrans ─────────────────────────────────────────────────

    public static function getSourceLabels(): array {
        return [
            'installation' => __('Installation', 'printgestion'),
            'lanceur'      => __('Lanceur du script', 'printgestion'),
            'script'       => __('Script de sonde', 'printgestion'),
            'agent'        => __('GLPI Agent', 'printgestion'),
            'maj'          => __('Mise à jour de l\'agent', 'printgestion'),
            'releve'       => __('Relevé d\'état', 'printgestion'),
            'connexion'    => __('Connexion à GLPI', 'printgestion'),
            'tag'          => __('TAG de GLPI Agent', 'printgestion'),
            'serveur'      => __('Surveillance par GLPI', 'printgestion'),
        ];
    }

    /** « Où : pourquoi », en une ligne. */
    public static function summarize(array $row): string {
        return (self::getSourceLabels()[(string) $row['source']] ?? (string) $row['source']) . ' : ' . (string) $row['message'];
    }

    /** Erreurs ouvertes par agent : agents_id => lignes, les plus récentes d'abord. */
    public static function getOpenByAgents(array $agents_ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $agents_ids))));
        if ($ids === [] || !self::ensureSchema()) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request([
                'FROM'  => self::TABLE,
                'WHERE' => ['agents_id' => $chunk, 'date_end' => null],
                'ORDER' => ['date_last DESC'],
            ]) as $row) {
                $out[(int) $row['agents_id']][] = $row;
            }
        }
        return $out;
    }

    /** Toutes les erreurs ouvertes (périmètre donné), par agent : pour la vue des sondes et l'onglet Alertes. */
    public static function getAllOpen(?array $entities = null): array {
        global $DB;

        if (!self::ensureSchema()) {
            return [];
        }
        $where = ['agents_id' => ['>', 0], 'date_end' => null];
        if ($entities !== null) {
            $where['entities_id'] = array_values(array_map('intval', $entities)) ?: [-1];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => ['date_last DESC']]) as $row) {
            $out[(int) $row['agents_id']][] = $row;
        }
        return $out;
    }

    /**
     * Erreurs ouvertes des sondes que GLPI n'a pas encore rattachées à un agent (agent jamais inventorié, nom ou deviceid
     * qui ne correspondent pas, agent supprimé) : souvent celles qui ont le plus besoin d'aide. Une entrée par clé, ou
     * par nom du PC dans l'entité quand l'installation a échoué avant la clé.
     *
     * @return array[] ['probekeys_id', 'entities_id', 'computer', 'events' => lignes, les plus récentes d'abord]
     */
    public static function getOpenWithoutAgent(?array $entities = null): array {
        global $DB;

        if (!self::ensureSchema()) {
            return [];
        }
        $where = ['agents_id' => 0, 'date_end' => null];
        if ($entities !== null) {
            $where['entities_id'] = array_values(array_map('intval', $entities)) ?: [-1];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => ['date_last DESC'], 'LIMIT' => 2000]) as $row) {
            $key = (int) $row['probekeys_id'] > 0 ? 'k' . (int) $row['probekeys_id'] : 'c' . (int) $row['entities_id'] . '|' . mb_strtolower((string) $row['computer']);
            $out[$key] ??= ['probekeys_id' => (int) $row['probekeys_id'], 'entities_id' => (int) $row['entities_id'], 'computer' => (string) $row['computer'], 'events' => []];
            $out[$key]['events'][] = $row;
        }
        return array_values($out);
    }

    /** Ce que la vue des sondes retient d'un agent : erreur rencontrée ou non, et en une ligne. */
    public static function viewFields(array $open): array {
        if ($open === []) {
            return ['probe_error' => 0, 'probe_error_label' => null];
        }
        $label = self::summarize($open[0]);
        if (count($open) > 1) {
            $label .= ' ' . sprintf(__('(et %d autre(s))', 'printgestion'), count($open) - 1);
        }
        return ['probe_error' => 1, 'probe_error_label' => mb_substr($label, 0, 255)];
    }

    /** Vue des sondes (colonne « Erreurs de la sonde ») mise à jour tout de suite, sans attendre son recalcul. */
    public static function syncView(int $agents_id): void {
        global $DB;

        if ($agents_id <= 0) {
            return;
        }
        try {
            $open = self::getOpenByAgents([$agents_id])[$agents_id] ?? [];
            $DB->update(PluginPrintgestionAgentview::getTable(), self::viewFields($open), ['agents_id' => $agents_id]);
        } catch (Throwable $e) {
            self::fail('Vue des sondes non mise à jour après une erreur de sonde.', $e);
        }
    }

    /** Historique d'une sonde (douze mois), les plus récentes d'abord. */
    public static function getHistory(int $agents_id, int $limit = 200): array {
        global $DB;

        if ($agents_id <= 0 || !self::ensureSchema()) {
            return [];
        }
        return iterator_to_array($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['agents_id' => $agents_id],
            'ORDER' => ['date_last DESC', 'id DESC'],
            'LIMIT' => $limit,
        ]), false);
    }

    /**
     * Carte « Erreurs de la sonde » de la page d'une sonde : ce qui ne va pas maintenant (où, pourquoi, depuis quand),
     * puis l'historique replié.
     */
    public static function showForAgent(int $agents_id): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        // Les erreurs ouvertes à part, toutes : une erreur qui revient souvent ne pousse jamais une erreur ouverte plus
        // ancienne hors de la carte. L'historique, lui, est borné.
        $open    = self::getOpenByAgents([$agents_id])[$agents_id] ?? [];
        $closed  = array_values(array_filter(self::getHistory($agents_id), static fn(array $row): bool => $row['date_end'] !== null));
        $rows    = array_merge($open, $closed);
        $sources = self::getSourceLabels();
        echo "<div class='card mb-3' id='pg-probe-errors'><div class='card-header d-flex align-items-center gap-2'><h3 class='card-title mb-0'>" . $esc(__('Erreurs de la sonde', 'printgestion')) . "</h3>";
        if ($open !== []) {
            echo "<span class='badge bg-red text-red-fg'>" . $esc(__('Erreur rencontrée', 'printgestion')) . "</span>";
        }
        echo "<div class='ms-auto'>" . PluginPrintgestionUi::infoButton(__('Erreurs de la sonde', 'printgestion'),
            '<p>' . $esc(__('Tout ce qui empêche la sonde de faire son travail : installation, lanceur du script, script de sonde, GLPI Agent, mise à jour de l\'agent, relevé d\'état, connexion à GLPI. Le PC envoie chaque erreur au passage suivant, même après une coupure ; ce que le PC ne peut pas dire (PC éteint, tâche supprimée), GLPI le constate lui-même.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('Une erreur se referme d\'elle-même quand sa cause disparaît. Les erreurs des imprimantes, elles, sont dans l\'onglet « Erreurs et alertes » de chaque imprimante.', 'printgestion')) . '</p>', true) . "</div>";
        echo "</div><div class='card-body'>";
        if ($rows === []) {
            echo "<p class='text-muted mb-0'><i class='ti ti-circle-check text-success me-1'></i>" . $esc(__('Aucune erreur signalée par cette sonde ni constatée par GLPI.', 'printgestion')) . "</p></div></div>";
            return;
        }
        if ($open === []) {
            echo "<p class='text-muted mb-2'><i class='ti ti-circle-check text-success me-1'></i>" . $esc(__('Aucune erreur en cours.', 'printgestion')) . "</p>";
        }
        foreach ($open as $row) {
            $since = sprintf(__('depuis le %s', 'printgestion'), Html::convDateTime((string) $row['date_begin']));
            if ((int) $row['occurrences'] > 1) {
                $since .= ', ' . sprintf(__('%1$d fois, dernière le %2$s', 'printgestion'), (int) $row['occurrences'], Html::convDateTime((string) $row['date_last']));
            }
            echo "<div class='d-flex align-items-start gap-2 py-2 border-start border-3 border-danger ps-2 mb-2'><i class='ti ti-alert-octagon text-danger fs-2'></i><div>"
                . "<div><strong>" . $esc($sources[(string) $row['source']] ?? (string) $row['source']) . "</strong> : " . $esc($row['message'])
                . (trim((string) $row['details']) !== '' ? PluginPrintgestionUi::hint((string) $row['details']) : '') . "</div>"
                . "<div class='text-muted small'>" . $esc($since) . "</div></div></div>";
        }
        if ($closed !== []) {
            $entries = [];
            foreach ($closed as $row) {
                $entries[] = [
                    'begin'  => Html::convDateTime((string) $row['date_begin']),
                    'end'    => Html::convDateTime((string) $row['date_end']),
                    'where'  => $sources[(string) $row['source']] ?? (string) $row['source'],
                    'why'    => $esc($row['message']) . (trim((string) $row['details']) !== '' ? PluginPrintgestionUi::hint((string) $row['details']) : ''),
                    'count'  => (int) $row['occurrences'],
                ];
            }
            echo "<details class='mt-2'><summary class='text-muted'>" . $esc(sprintf(__('Historique : %d erreur(s) refermée(s) sur douze mois', 'printgestion'), count($closed))) . "</summary><div class='mt-2'>"
                . PluginPrintgestionUi::datatable([
                    'begin' => __('Début', 'printgestion'),
                    'end'   => __('Refermée le', 'printgestion'),
                    'where' => __('Où', 'printgestion'),
                    'why'   => __('Pourquoi', 'printgestion'),
                    'count' => __('Fois', 'printgestion'),
                ], $entries, ['why' => 'raw_html', 'count' => 'integer'])
                . "</div></details>";
        }
        echo "</div></div>";
    }

    private static function fail(string $message, Throwable $e): void {
        try {
            PluginPrintgestionLogger::error('probeevent', $message, $e);
        } catch (Throwable $ignored) {
            // Le journal lui-même est en panne : rien de plus à faire, et surtout ne rien casser.
        }
    }

    static function uninstall(Migration $migration) {
        return true;
    }
}
