<?php
/**
 * PluginPrintgestionLogger — journal applicatif du plugin.
 *
 * Écrit dans files/_log/printgestion.log via Toolbox::logInFile(), en écriture
 * forcée (même si la journalisation fichier globale de GLPI est désactivée) :
 * une erreur interceptée doit toujours laisser une trace exploitable, jamais un
 * catch muet.
 *
 * Toolbox::logInFile() absorbe un échec d'écriture (dossier non inscriptible, disque plein) et renvoie
 * seulement false : l'échec est donc vérifié ici, et la ligne part alors dans le journal d'erreurs natif de
 * PHP (journal du serveur web, ou sortie d'erreur en ligne de commande). Carte « Journal du plugin » de la
 * configuration : état du fichier et écriture de test relue.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionLogger {

    const LOG_NAME = 'printgestion';

    /** Erreur : l'opération n'a pas abouti. */
    public static function error(string $context, string $message, ?Throwable $e = null): void {
        self::write('ERREUR', $context, $message, $e);
    }

    /** Avertissement : opération dégradée mais poursuivie. */
    public static function warning(string $context, string $message, ?Throwable $e = null): void {
        self::write('AVERTISSEMENT', $context, $message, $e);
    }

    /**
     * Information : l'opération a abouti, mais elle mérite une trace. Réservé à ce qui se demande après coup — qui
     * a récupéré l'installeur, quand, depuis quelle adresse. Pas un journal de fonctionnement : le reste du plugin
     * n'écrit que ses échecs. Ce qui se répète sur un gros parc passe par throttled() (une ligne par clé et par
     * période) ou par une ligne de synthèse (statusReceived(), une ligne par vague de relevés).
     */
    public static function info(string $context, string $message): void {
        self::write('INFO', $context, $message, null);
    }

    /** Au-delà, un traitement long est journalisé en avertissement : c'est lui qu'on cherche quand GLPI rame. */
    const SLOW_SECONDS = 30;

    /**
     * Durée d'un traitement long (recalcul, analyse, export) : une ligne INFO par passage, AVERTISSEMENT au-delà de
     * SLOW_SECONDS. Seule exception à la règle « le plugin n'écrit que ses échecs » : sans elle, rien ne dit après
     * coup quel traitement a occupé le serveur, ni combien de temps.
     *
     * @param float  $started microtime(true) au début du traitement
     * @param string $detail  volume et origine (« 412 toners, demandé par Joris »)
     */
    public static function duration(string $context, string $what, float $started, string $detail = ''): void {
        $seconds = microtime(true) - $started;
        $message = sprintf('%s : %.1f s%s', $what, $seconds, $detail !== '' ? ' — ' . $detail : '');
        if ($seconds >= self::SLOW_SECONDS) {
            self::warning($context, $message . sprintf(' (plus de %d s)', self::SLOW_SECONDS));
            return;
        }
        self::info($context, $message);
    }

    /**
     * Verrou de base de données (GET_LOCK, sans attente) : un traitement lourd ne tourne jamais deux fois en même
     * temps (tâche horaire et demande manuelle, deux onglets). Libéré par releaseLock(), ou à la fin de la connexion.
     */
    public static function lock(string $name): bool {
        global $DB;
        return (bool) $DB->getLock('printgestion_' . $name);
    }

    public static function releaseLock(string $name): void {
        global $DB;
        $DB->releaseLock('printgestion_' . $name);
    }

    /**
     * Verrou pris avec une attente courte : GET_LOCK ne patiente pas (délai 0, GLPI 11 et 12), on réessaie donc toutes
     * les 50 ms jusqu'à $seconds. Pour une écriture de quelques millisecondes (compteur, file) : jamais pour un calcul.
     */
    public static function lockWait(string $name, float $seconds): bool {
        $deadline = microtime(true) + max(0.0, $seconds);
        while (true) {
            if (self::lock($name)) {
                return true;
            }
            if (microtime(true) >= $deadline) {
                return false;
            }
            usleep(50000);
        }
    }

    // ── Lignes limitées : une par clé et par période ──────────────────────────

    /** Préfixe des entrées du cache GLPI qui comptent les lignes tues. */
    const THROTTLE_KEY = 'printgestion_log_throttle_';

    /**
     * Ligne écrite au plus une fois par période pour une même clé (refus répétés d'une même sonde, quota atteint…) : les
     * suivantes de la période sont seulement comptées, et leur nombre accompagne la ligne suivante. Sans cache GLPI
     * utilisable, la ligne est écrite comme avant.
     *
     * @param string $level  'error', 'warning' ou 'info'
     * @param string $key    ce qui se répète (« refus-<clé> », « quota-installeurs »…), avec le contexte
     * @param int    $period secondes (une heure par défaut)
     * @return bool vrai si la ligne a été écrite
     */
    public static function throttled(string $level, string $context, string $key, string $message, int $period = 3600): bool {
        global $GLPI_CACHE;

        $cache_key = self::THROTTLE_KEY . md5($context . '|' . $key);
        $state     = null;
        $cache_ok  = isset($GLPI_CACHE);
        if ($cache_ok) {
            try {
                $state = $GLPI_CACHE->get($cache_key);
            } catch (Throwable $e) {
                $cache_ok = false;
            }
        }
        $decision = self::throttleDecision(is_array($state) ? $state : null, time(), max(1, $period));
        if ($cache_ok) {
            try {
                // Gardé au-delà de la période : le nombre de lignes tues est dit avec la ligne suivante, même tardive.
                $GLPI_CACHE->set($cache_key, $decision['state'], max(2 * $period, 7 * 86400));
            } catch (Throwable $e) {
                // Sans cache : la ligne suivante sera écrite, comme avant.
            }
        }
        if (!$decision['write']) {
            return false;
        }
        if ($decision['suppressed'] > 0) {
            $message .= sprintf(' (%d ligne(s) semblable(s) non écrite(s) depuis le %s)', $decision['suppressed'], date('Y-m-d H:i', $decision['since']));
        }
        match ($level) {
            'error'   => self::error($context, $message),
            'warning' => self::warning($context, $message),
            default   => self::info($context, $message),
        };
        return true;
    }

    /**
     * Décision de throttled(), sans cache : écrire si rien n'a été écrit pour cette clé depuis $period secondes (ou si
     * l'horloge a reculé), sinon compter la ligne tue.
     *
     * @param ?array $state ['since' => int (dernière ligne écrite), 'count' => int (lignes tues depuis)]
     * @return array ['write' => bool, 'suppressed' => int (lignes tues à dire), 'since' => int, 'state' => array à garder]
     */
    public static function throttleDecision(?array $state, int $now, int $period): array {
        $since = (int) ($state['since'] ?? 0);
        $count = max(0, (int) ($state['count'] ?? 0));
        if ($since <= 0 || $now < $since || $now - $since >= $period) {
            return ['write' => true, 'suppressed' => $since > 0 ? $count : 0, 'since' => $since, 'state' => ['since' => $now, 'count' => 0]];
        }
        return ['write' => false, 'suppressed' => 0, 'since' => $since, 'state' => ['since' => $since, 'count' => $count + 1]];
    }

    // ── Relevés d'état des sondes : une ligne par vague ───────────────────────

    /** Vague en cours (cache GLPI), sa durée (les sondes passent toutes les 30 minutes) et le verrou de son compteur. */
    const WAVE_KEY     = 'printgestion_status_wave';
    const WAVE_SECONDS = 1800;
    const WAVE_LOCK    = 'status_wave';

    /** Texte de la sonde quand le budget de temps du relevé est dépassé (script 3) : imprimante pas essayée. */
    const SKIPPED_TEXT = 'temps du releve depasse, imprimante non lue';

    /**
     * Morceau de relevé d'état reçu d'une sonde (front/probe.php). Plus de ligne par relevé : les relevés complets
     * ($totals, dernier morceau) sont comptés dans la vague de la demi-heure, écrite en une ligne quand la demi-heure
     * change (relevé suivant ou tâche de chaque minute, flushStatusWave()). Ce qui sort de l'ordinaire garde sa ligne,
     * limitée : imprimantes écartées (une ligne par sonde et par heure), imprimantes non lues faute de temps (une
     * ligne par sonde et par jour).
     *
     * @param array  $probe   ligne de la clé de sonde (id, computer)
     * @param array  $summary PluginPrintgestionPrinterstatus::receive() de ce morceau
     * @param ?array $totals  dernier morceau : ['total', 'read', 'seconds', 'parts'] ; null pour un morceau intermédiaire
     */
    public static function statusReceived(array $probe, array $summary, ?array $totals): void {
        $computer = self::cleanName((string) ($probe['computer'] ?? ''));
        $keys_id  = (int) ($probe['id'] ?? 0);
        $refused  = (int) ($summary['refused'] ?? 0);
        $skipped  = (int) ($summary['skipped'] ?? 0);
        if ($refused > 0) {
            self::throttled('info', 'probe', 'refused-' . $keys_id, sprintf(
                'Sonde %1$s : %2$d imprimante(s) écartée(s) du relevé (hors de ce que GLPI lui confie, ou fiche supprimée).',
                $computer,
                $refused
            ), 3600);
        }
        if ($skipped > 0) {
            self::throttled('warning', 'probe', 'skipped-' . $keys_id, sprintf(
                'Sonde %1$s : %2$d imprimante(s) non lue(s), temps du relevé dépassé sur le PC ; leurs erreurs et alertes sont gardées, elles passent en tête au relevé suivant.',
                $computer,
                $skipped
            ), 86400);
        }
        if ($totals === null) {
            // Morceau intermédiaire : ses écarts comptent dans la vague (rare), le relevé lui-même avec le dernier morceau.
            if ($refused + $skipped > 0) {
                self::addStatusToWave(['refused' => $refused, 'skipped' => $skipped]);
            }
            return;
        }
        $add = [
            'posts'        => 1,
            'printers'     => max(0, (int) ($totals['total'] ?? 0)),
            'read'         => max(0, (int) ($totals['read'] ?? 0)),
            'refused'      => $refused,
            'skipped'      => $skipped,
            'partial'      => (int) ($totals['read'] ?? 0) < (int) ($totals['total'] ?? 0) ? 1 : 0,
            'slowest'      => max(0, (int) ($totals['seconds'] ?? 0)),
            'slowest_name' => $computer,
        ];
        self::addStatusToWave($add);
    }

    /** Nom de PC pour une ligne du journal : jamais de retour à la ligne ni de texte arbitraire. */
    private static function cleanName(string $name): string {
        return mb_substr((string) preg_replace('/[^\p{L}\p{N}._ -]/u', '?', $name), 0, 60);
    }

    /** Début de la demi-heure de $time. */
    public static function waveWindow(int $time): int {
        return $time - ($time % self::WAVE_SECONDS);
    }

    /**
     * Ajoute un relevé à la vague gardée, sans cache : une vague d'une autre demi-heure est rendue pour être écrite, et
     * une nouvelle commence.
     *
     * @return array ['flush' => ?array (vague terminée à écrire), 'wave' => array (vague à garder)]
     */
    public static function mergeWave(?array $wave, int $window, array $add): array {
        $flush = null;
        if ($wave !== null && (int) ($wave['window'] ?? 0) !== $window) {
            $flush = (int) ($wave['posts'] ?? 0) > 0 ? $wave : null;
            $wave  = null;
        }
        $wave ??= ['window' => $window, 'posts' => 0, 'printers' => 0, 'read' => 0, 'refused' => 0, 'skipped' => 0, 'partial' => 0, 'slowest' => 0, 'slowest_name' => ''];
        foreach (['posts', 'printers', 'read', 'refused', 'skipped', 'partial'] as $field) {
            $wave[$field] = (int) ($wave[$field] ?? 0) + (int) ($add[$field] ?? 0);
        }
        if ((int) ($add['slowest'] ?? 0) > (int) $wave['slowest']) {
            $wave['slowest']      = (int) $add['slowest'];
            $wave['slowest_name'] = (string) ($add['slowest_name'] ?? '');
        }
        return ['flush' => $flush, 'wave' => $wave];
    }

    /** Ligne d'une vague terminée. */
    public static function formatWave(array $wave): string {
        $start = (int) $wave['window'];
        $extra = '';
        if ((int) $wave['refused'] > 0) {
            $extra .= sprintf(', %d écartée(s)', (int) $wave['refused']);
        }
        if ((int) $wave['skipped'] > 0) {
            $extra .= sprintf(', %d non lue(s) faute de temps', (int) $wave['skipped']);
        }
        if ((int) $wave['partial'] > 0) {
            $extra .= sprintf(' ; %d relevé(s) incomplet(s)', (int) $wave['partial']);
        }
        return sprintf(
            'Relevés d\'état reçus entre %1$s et %2$s : %3$d sonde(s), %4$d imprimante(s) lue(s) sur %5$d%6$s ; le plus long : %7$s, %8$d s sur le PC.',
            date('Y-m-d H:i', $start),
            date('H:i', $start + self::WAVE_SECONDS),
            (int) $wave['posts'],
            (int) $wave['read'],
            (int) $wave['printers'],
            $extra,
            (string) $wave['slowest_name'] !== '' ? (string) $wave['slowest_name'] : '?',
            (int) $wave['slowest']
        );
    }

    private static function addStatusToWave(array $add): void {
        global $GLPI_CACHE;

        if (!isset($GLPI_CACHE)) {
            return;
        }
        // Écriture de quelques millisecondes : 300 relevés par vague se suivent sans s'écraser. Verrou introuvable en
        // 0,3 s (base très chargée) : ce relevé manque au total de la vague, rien d'autre.
        if (!self::lockWait(self::WAVE_LOCK, 0.3)) {
            return;
        }
        $flush = null;
        try {
            $state  = $GLPI_CACHE->get(self::WAVE_KEY);
            $merged = self::mergeWave(is_array($state) ? $state : null, self::waveWindow(time()), $add);
            $GLPI_CACHE->set(self::WAVE_KEY, $merged['wave'], 4 * self::WAVE_SECONDS);
            $flush = $merged['flush'];
        } catch (Throwable $e) {
            self::warning('probe', 'Vague des relevés d\'état non comptée (cache GLPI).', $e);
        } finally {
            self::releaseLock(self::WAVE_LOCK);
        }
        if ($flush !== null) {
            self::info('probe', self::formatWave($flush));
        }
    }

    /**
     * Tâche de chaque minute (PrintgestionRebuildAlerts) : écrit la vague de la demi-heure écoulée, même si plus aucun
     * relevé n'arrive. Rien si la vague gardée est celle de la demi-heure en cours.
     */
    public static function flushStatusWave(): void {
        global $GLPI_CACHE;

        if (!isset($GLPI_CACHE)) {
            return;
        }
        // Lecture sans verrou d'abord : rien à écrire la plupart des minutes, et alors aucune requête.
        try {
            $state = $GLPI_CACHE->get(self::WAVE_KEY);
        } catch (Throwable $e) {
            return;
        }
        if (!is_array($state) || (int) ($state['window'] ?? 0) >= self::waveWindow(time()) || !self::lock(self::WAVE_LOCK)) {
            return;
        }
        $flush = null;
        try {
            $state = $GLPI_CACHE->get(self::WAVE_KEY);
            if (is_array($state) && (int) ($state['window'] ?? 0) < self::waveWindow(time())) {
                $GLPI_CACHE->delete(self::WAVE_KEY);
                $flush = (int) ($state['posts'] ?? 0) > 0 ? $state : null;
            }
        } catch (Throwable $e) {
            self::warning('probe', 'Vague des relevés d\'état non écrite (cache GLPI).', $e);
        } finally {
            self::releaseLock(self::WAVE_LOCK);
        }
        if ($flush !== null) {
            self::info('probe', self::formatWave($flush));
        }
    }

    // ── Rotation : journaux circulaires natifs ────────────────────────────────

    /**
     * Rotation du journal : la tâche native « circularlogs » de GLPI (créée désactivée par l'installation de GLPI 11 et
     * 12) renomme chaque nuit les fichiers de files/_log en .AAAAMMJJ.bak et efface les archives de plus de N jours. Le
     * plugin n'a pas de rotation à lui.
     *
     * @return array ['found' => bool, 'id' => int, 'active' => bool, 'days' => int, 'lastrun' => ?string,
     *               'archives' => int, 'archives_size' => int]
     */
    public static function getRotationStatus(): array {
        $status = ['found' => false, 'id' => 0, 'active' => false, 'days' => 0, 'lastrun' => null, 'archives' => 0, 'archives_size' => 0];
        $task   = new CronTask();
        if ($task->getFromDBbyName('CronTask', 'circularlogs')) {
            $status['found']   = true;
            $status['id']      = (int) $task->getID();
            $status['active']  = (int) $task->fields['state'] !== CronTask::STATE_DISABLE;
            $status['days']    = (int) $task->fields['param'];
            $status['lastrun'] = !empty($task->fields['lastrun']) ? (string) $task->fields['lastrun'] : null;
        }
        foreach (glob(GLPI_LOG_DIR . '/' . self::LOG_NAME . '.log.*.bak') ?: [] as $file) {
            $status['archives']++;
            $status['archives_size'] += (int) @filesize($file);
        }
        return $status;
    }

    /** Ligne « Rotation » de la carte Santé (HTML échappé), avec le lien vers la tâche native quand elle est coupée. */
    public static function describeRotation(): string {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rotation = self::getRotationStatus();
        if (!$rotation['found']) {
            return $esc(__('Rotation : tâche native « circularlogs » introuvable ; le fichier grossit sans limite (rotation du serveur, logrotate, à prévoir).', 'printgestion'));
        }
        $link = "<a href='" . $esc(CronTask::getFormURLWithID($rotation['id'])) . "'>" . $esc(__('Tâche « circularlogs »', 'printgestion')) . "</a>";
        if (!$rotation['active']) {
            return "<i class='ti ti-info-circle me-1' aria-hidden='true'></i>"
                . $esc(__('Rotation : la tâche native qui archive les journaux est désactivée, le fichier grossit sans limite (sauf rotation par le serveur).', 'printgestion'))
                . ' ' . $link;
        }
        $text = sprintf(
            __('Rotation : tâche native active, archives gardées %1$d jour(s), dernier passage %2$s ; %3$d archive(s) de ce journal, %4$s octets.', 'printgestion'),
            $rotation['days'],
            $rotation['lastrun'] !== null ? Html::convDateTime($rotation['lastrun']) : __('jamais', 'printgestion'),
            $rotation['archives'],
            number_format($rotation['archives_size'], 0, ',', ' ')
        );
        return $esc($text) . ' ' . $link;
    }

    /** Chemin du fichier journal. */
    public static function getPath(): string {
        return GLPI_LOG_DIR . '/' . self::LOG_NAME . '.log';
    }

    /**
     * État du journal pour la configuration.
     *
     * @return array ['path', 'dir_writable', 'exists', 'writable', 'size', 'modified' (Y-m-d H:i:s ou null)]
     */
    public static function getStatus(): array {
        $path   = self::getPath();
        $exists = is_file($path);
        return [
            'path'         => $path,
            'dir_writable' => is_dir(GLPI_LOG_DIR) && is_writable(GLPI_LOG_DIR),
            'exists'       => $exists,
            'writable'     => $exists ? is_writable($path) : (is_dir(GLPI_LOG_DIR) && is_writable(GLPI_LOG_DIR)),
            'size'         => $exists ? (int) filesize($path) : 0,
            'modified'     => $exists ? date('Y-m-d H:i:s', (int) filemtime($path)) : null,
        ];
    }

    /**
     * Écrit une entrée de test et la relit dans le fichier : preuve que le journal fonctionne réellement sur
     * ce serveur (droits du dossier, disque), pas seulement qu'aucune erreur n'a eu lieu.
     */
    public static function writeTestEntry(string $author): bool {
        $marker = 'test-' . bin2hex(random_bytes(6));
        if (!self::write('INFO', 'journal', sprintf('Entrée de test écrite par %s (%s).', $author, $marker), null)) {
            return false;
        }
        clearstatcache(true, self::getPath());
        $size = is_file(self::getPath()) ? (int) filesize(self::getPath()) : 0;
        if ($size === 0) {
            return false;
        }
        $handle = fopen(self::getPath(), 'rb');
        if ($handle === false) {
            return false;
        }
        fseek($handle, max(0, $size - 4096));
        $tail = (string) fread($handle, 4096);
        fclose($handle);
        return str_contains($tail, $marker);
    }

    private static function write(string $level, string $context, string $message, ?Throwable $e): bool {
        $line = sprintf('[%s] %s : %s', $level, $context, $message);
        if ($e !== null) {
            $line .= sprintf(
                ' — %s : %s (%s:%d)',
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            );
        }
        if (Toolbox::logInFile(self::LOG_NAME, $line . "\n", true, false)) {
            return true;
        }
        // Fichier du plugin non inscriptible : la trace ne doit pas disparaître en silence.
        \error_log('[printgestion] journal ' . self::getPath() . ' non inscriptible — ' . $line);
        return false;
    }
}
