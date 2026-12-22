<?php
/**
 * PluginPrintgestionProbecommand — commandes lancées depuis GLPI sur le PC d'une sonde (1.0.3), sans rien demander
 * au client : tester une imprimante, en capturer le relevé brut, rapatrier le journal de la sonde, relancer GLPI Agent
 * ou lui faire faire son inventaire tout de suite.
 *
 * Le PC n'écoute rien : c'est lui qui appelle GLPI. Une commande attend donc le passage suivant du script de sonde
 * (trente minutes au plus), qui la reçoit avec sa réponse (a=hello), la joue, puis rend son résultat (a=cmdresult).
 * Liste fermée : le PC ne joue que ces commandes-là, avec les adresses et identifiants SNMP que GLPI connaît pour les
 * imprimantes de cette sonde — jamais une commande ou une adresse venues d'ailleurs.
 *
 * Droits : voir la carte = Collecte SNMP / Déploiement en lecture ; envoyer une commande = en modification.
 * Historique gardé douze mois (qui, quoi, quand, état) ; le résultat lui-même trente jours seulement (une capture
 * contient le nom, le lieu et le numéro de série de l'imprimante). Chaque demande et chaque issue laissent aussi une
 * ligne dans l'onglet Historique natif de l'agent.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbecommand extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    const TABLE = 'glpi_plugin_printgestion_probecommands';

    /** Résultat rendu par le PC, au plus (octets). Une capture complète d'imprimante tient en quelques centaines de Ko. */
    const MAX_OUTPUT = 2097152;

    /** Commandes en attente pour une même sonde, au plus. */
    const MAX_PENDING = 5;

    /** Commande jamais remise au PC au-delà de ce délai (secondes) : expirée (PC éteint, script arrêté). */
    const PENDING_TIMEOUT = 2 * DAY_TIMESTAMP;

    /** Commande remise au PC et sans résultat au-delà de ce délai (secondes) : en échec. */
    const SENT_TIMEOUT = HOUR_TIMESTAMP;

    /** Lignes gardées (jours) : l'historique des commandes d'une sonde, pour comprendre un incident ancien. */
    const RETENTION_DAYS = 365;

    /** Résultat rendu par le PC gardé (jours) : vidé ensuite, la ligne reste. */
    const OUTPUT_DAYS = 30;

    /** Commandes plus anciennes que les dernières, montrées repliées sous la carte, au plus. */
    const HISTORY_ROWS = 200;

    const STATUS_PENDING = 'pending';
    const STATUS_SENT    = 'sent';
    const STATUS_DONE    = 'done';
    const STATUS_FAILED  = 'failed';
    const STATUS_EXPIRED = 'expired';

    /** « Inventaire immédiat » accepté par GLPI Agent et toujours aucun contact reçu au-delà de ce délai (secondes) : dit à l'écran. */
    const CONTACT_DELAY = 10 * MINUTE_TIMESTAMP;

    static function getTypeName($nb = 0) {
        return _n('Commande à distance', 'Commandes à distance', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return self::TABLE;
        }
        return parent::getTable($classname);
    }

    public static function getFormURL($full = true) {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/probecommand.php';
    }

    private static function now(): string {
        return date('Y-m-d H:i:s');
    }

    /**
     * Les commandes : code => [libellé, imprimante à choisir, ce qu'elle fait, extension du fichier de résultat].
     */
    public static function getCommands(): array {
        return [
            'test'          => [__('Tester une imprimante', 'printgestion'), true, __('Lit l\'imprimante tout de suite (état, alertes, écran, consommables), comme le relevé d\'état, avec les identifiants SNMP de GLPI.', 'printgestion'), 'json'],
            'capture'       => [__('Capturer une imprimante', 'printgestion'), true, __('Relevé brut de l\'imprimante (système, Host-Resources, Printer-MIB), en lecture seule, à rejouer dans un simulateur pour reproduire un défaut. Contient son nom, son lieu et son numéro de série : à transmettre, jamais à publier.', 'printgestion'), 'snmprec'],
            'journal'       => [__('Rapatrier le journal', 'printgestion'), false, __('Les dernières lignes du journal de la sonde, ses dernières erreurs de perl, l\'état de GLPI Agent et la fin de son journal.', 'printgestion'), 'txt'],
            'agent_now'     => [__('Inventaire immédiat', 'printgestion'), false, __('Demande à GLPI Agent de contacter GLPI tout de suite (inventaire, tâches de découverte et de relevé), sans attendre son prochain contact.', 'printgestion'), 'txt'],
            'agent_restart' => [__('Relancer GLPI Agent', 'printgestion'), false, __('Redémarre le service GLPI Agent du PC (agent bloqué, configuration changée).', 'printgestion'), 'txt'],
        ];
    }

    public static function getStatusLabels(): array {
        return [
            self::STATUS_PENDING => [__('En attente du prochain passage', 'printgestion'), 'ti ti-clock text-muted'],
            self::STATUS_SENT    => [__('En cours sur le PC', 'printgestion'), 'ti ti-loader text-info'],
            self::STATUS_DONE    => [__('Faite', 'printgestion'), 'ti ti-circle-check text-success'],
            self::STATUS_FAILED  => [__('En échec', 'printgestion'), 'ti ti-alert-circle text-danger'],
            self::STATUS_EXPIRED => [__('Jamais reçue par le PC', 'printgestion'), 'ti ti-clock-off text-warning'],
        ];
    }

    /**
     * « Inventaire immédiat » rendu par le PC : l'agent a-t-il vraiment contacté GLPI ? L'agent accepte la demande même
     * occupé, et ne la joue qu'une fois sa tâche finie : seul son contact, depuis la remise de la commande, fait foi.
     *
     * @param array   $row          status, date_sent, date_done de la commande
     * @param ?string $last_contact dernier contact de l'agent (glpi_agents)
     *
     * @return string 'contact' reçu, 'wait' attendu, 'silent' aucun après CONTACT_DELAY, '' commande pas rendue « faite »
     */
    public static function contactState(array $row, ?string $last_contact, int $now): string {
        if ((string) ($row['status'] ?? '') !== self::STATUS_DONE) {
            return '';
        }
        $done = (int) strtotime((string) ($row['date_done'] ?? ''));
        $sent = (int) strtotime((string) ($row['date_sent'] ?? '')) ?: $done;
        if ($sent <= 0 || ((int) strtotime((string) $last_contact)) >= $sent) {
            return 'contact';
        }
        return $now - max($sent, $done) < self::CONTACT_DELAY ? 'wait' : 'silent';
    }

    /**
     * Ce que l'écran dit d'un « Inventaire immédiat » accepté par l'agent.
     *
     * @return ?array [libellé, icône, bulle], ou null si la commande n'a pas été rendue « faite »
     */
    public static function getContactLabel(array $row, ?string $last_contact, ?int $now = null): ?array {
        return match (self::contactState($row, $last_contact, $now ?? time())) {
            'contact' => [__('Faite', 'printgestion'), 'ti ti-circle-check text-success', ''],
            'wait'    => [__('Acceptée, contact attendu', 'printgestion'), 'ti ti-clock text-info', __('GLPI Agent a accepté la demande. GLPI attend son contact.', 'printgestion')],
            'silent'  => [__('Acceptée, aucun contact reçu', 'printgestion'), 'ti ti-alert-triangle text-warning',
                __('GLPI Agent a accepté la demande mais n\'a pas contacté GLPI depuis : il est sans doute resté sur une tâche. Envoyez « Relancer GLPI Agent », puis « Inventaire immédiat ».', 'printgestion')],
            default   => null,
        };
    }

    // ── Demande, depuis GLPI ───────────────────────────────────────────────────

    /**
     * Demande une commande pour la sonde d'un agent. Droits et entité vérifiés ici.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function request(int $agents_id, string $command, int $printers_id = 0): array {
        global $DB;

        $no = static fn(string $message): array => ['ok' => false, 'message' => $message];
        $commands = self::getCommands();
        if (!isset($commands[$command])) {
            return $no(__('Commande inconnue : rien n\'est envoyé.', 'printgestion'));
        }
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !Session::haveRight(self::$rightname, UPDATE)) {
            return $no(__('Réservé au droit « Collecte SNMP / Déploiement Agent » en modification.', 'printgestion'));
        }
        $agent = new Agent();
        if (!$agent->getFromDB($agents_id) || !Session::haveAccessToEntity((int) $agent->fields['entities_id'])) {
            return $no(__('Sonde introuvable ou hors de vos entités.', 'printgestion'));
        }
        $key = PluginPrintgestionProbekey::getForAgent($agents_id);
        if ($key === null) {
            return $no(__('Cette sonde n\'a pas le script de sonde : posez-le d\'abord (« Poser le script de sonde »).', 'printgestion'));
        }
        if (!PluginPrintgestionSchema::ensureLate()) {
            return $no(__('Commande non enregistrée : table absente (droits de la base).', 'printgestion'));
        }
        if ($commands[$command][1]) {
            if (PluginPrintgestionPrinterstatus::getProbePrinter($agents_id, $printers_id) === null) {
                return $no(__('Cette imprimante n\'est pas suivie par cette sonde, ou n\'a pas d\'adresse IP : rien n\'est envoyé.', 'printgestion'));
            }
        } else {
            $printers_id = 0;
        }
        $waiting = countElementsInTable(self::TABLE, ['probekeys_id' => (int) $key['id'], 'status' => [self::STATUS_PENDING, self::STATUS_SENT]]);
        if ($waiting >= self::MAX_PENDING) {
            return $no(sprintf(__('Déjà %d commandes en attente pour cette sonde : attendez leur résultat.', 'printgestion'), $waiting));
        }
        $ok = $DB->insert(self::TABLE, [
            'entities_id'   => (int) $agent->fields['entities_id'],
            'is_recursive'  => 0,
            'probekeys_id'  => (int) $key['id'],
            'agents_id'     => $agents_id,
            'command'       => $command,
            'printers_id'   => $printers_id,
            'status'        => self::STATUS_PENDING,
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => self::now(),
            'date_mod'      => self::now(),
        ]);
        if (!$ok) {
            return $no(__('Commande non enregistrée.', 'printgestion'));
        }
        $new_id = (int) $DB->insertId();
        PluginPrintgestionLogger::info('probecommand', sprintf('Commande « %1$s » demandée à la sonde %2$s (agent %3$d)%4$s par %5$s.',
            $command, (string) $key['computer'], $agents_id, $printers_id > 0 ? sprintf(', imprimante %d', $printers_id) : '', getUserName((int) Session::getLoginUserID())));
        PluginPrintgestionProbekey::agentHistory($agents_id, sprintf(__('Commande à distance « %1$s » (n° %2$d) demandée%3$s : au prochain passage du script.', 'printgestion'),
            $commands[$command][0], $new_id, $printers_id > 0 ? sprintf(__(', imprimante n° %d', 'printgestion'), $printers_id) : ''));
        return ['ok' => true, 'message' => sprintf(
            __('« %s » partira au prochain passage du script de sonde (trente minutes au plus) ; son résultat s\'affichera ici.', 'printgestion'),
            $commands[$command][0]
        )];
    }

    // ── Remise au PC, résultat ─────────────────────────────────────────────────

    /**
     * Commandes en attente d'une sonde, remises à ce passage (a=hello) : marquées « en cours ». Une commande de plus
     * de PENDING_TIMEOUT n'est jamais remise, même si la tâche qui l'expire (raccordements, toutes les dix minutes)
     * n'est pas encore passée : rien n'est écrit ici pour l'entretien. Jamais d'exception : une commande ne fait pas
     * échouer le passage de la sonde.
     *
     * @param array $probe ligne de la clé de la sonde (agents_id à jour)
     * @return array[] ['id', 'cmd', 'printer' (adresse et identifiants, pour test et capture)]
     */
    public static function takePending(array $probe): array {
        global $DB;

        try {
            if (!PluginPrintgestionSchema::ensureLate() || !$DB->tableExists(self::TABLE)) {
                return [];
            }
            $out = [];
            foreach ($DB->request([
                'FROM'  => self::TABLE,
                'WHERE' => [
                    'probekeys_id'  => (int) $probe['id'],
                    'status'        => self::STATUS_PENDING,
                    'date_creation' => ['>=', date('Y-m-d H:i:s', time() - self::PENDING_TIMEOUT)],
                ],
                'ORDER' => ['id'],
                'LIMIT' => self::MAX_PENDING,
            ]) as $row) {
                $entry = ['id' => (int) $row['id'], 'cmd' => (string) $row['command']];
                $needs = self::getCommands()[(string) $row['command']][1] ?? false;
                if ($needs) {
                    $printer = PluginPrintgestionPrinterstatus::getProbePrinter((int) $probe['agents_id'], (int) $row['printers_id']);
                    if ($printer === null && PluginPrintgestionAgentalert::isCoverageUnknown()) {
                        // Couverture en cours de calcul : commande gardée, remise au passage suivant.
                        continue;
                    }
                    if ($printer === null) {
                        $DB->update(self::TABLE, ['status' => self::STATUS_FAILED, 'error' => __('imprimante plus suivie par cette sonde', 'printgestion'),
                            'date_done' => self::now(), 'date_mod' => self::now()], ['id' => (int) $row['id']]);
                        continue;
                    }
                    $entry['printer'] = $printer;
                }
                $DB->update(self::TABLE, ['status' => self::STATUS_SENT, 'date_sent' => self::now(), 'date_mod' => self::now()], ['id' => (int) $row['id']]);
                $out[] = $entry;
            }
            return $out;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probecommand', 'Commandes à distance non remises à la sonde.', $e);
            return [];
        }
    }

    /**
     * Résultat d'une commande (a=cmdresult) : seulement une commande de cette sonde, remise et sans résultat.
     *
     * @param array $payload id, ok, output (texte), error
     */
    public static function recordResult(array $probe, array $payload): bool {
        global $DB;

        try {
            $id  = (int) ($payload['id'] ?? 0);
            $row = $id > 0 ? $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id, 'probekeys_id' => (int) $probe['id']], 'LIMIT' => 1])->current() : null;
            if (!is_array($row)) {
                return false;
            }
            if ((string) $row['status'] !== self::STATUS_SENT) {
                // Résultat en double ou trop tard : déjà fait, rien à changer.
                return true;
            }
            $output = (string) ($payload['output'] ?? '');
            if (!mb_check_encoding($output, 'UTF-8')) {
                $output = mb_convert_encoding($output, 'UTF-8', 'ISO-8859-1');
            }
            $ok    = !empty($payload['ok']);
            $error = mb_substr(trim((string) preg_replace('/[\r\n\t]+/', ' ', (string) ($payload['error'] ?? ''))), 0, 255);
            $DB->update(self::TABLE, [
                'status'    => $ok ? self::STATUS_DONE : self::STATUS_FAILED,
                'output'    => $output !== '' ? substr($output, 0, self::MAX_OUTPUT) : null,
                'error'     => $ok ? null : ($error !== '' ? $error : __('sans détail', 'printgestion')),
                'date_done' => self::now(),
                'date_mod'  => self::now(),
            ], ['id' => $id]);
            PluginPrintgestionLogger::info('probecommand', sprintf('Commande « %1$s » (#%2$d) de la sonde %3$s : %4$s.',
                (string) $row['command'], $id, (string) $probe['computer'], $ok ? 'faite' : 'en échec — ' . $error));
            PluginPrintgestionProbekey::agentHistory((int) $row['agents_id'], sprintf(__('Commande à distance « %1$s » (n° %2$d) : %3$s', 'printgestion'),
                self::getCommands()[(string) $row['command']][0] ?? (string) $row['command'], $id,
                $ok ? __('faite', 'printgestion') : sprintf(__('en échec — %s', 'printgestion'), $error !== '' ? $error : __('sans détail', 'printgestion'))));
            return true;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probecommand', 'Résultat d\'une commande à distance non enregistré.', $e);
            return false;
        }
    }

    /**
     * Entretien, par la tâche des raccordements (toutes les dix minutes) et jamais au passage d'une sonde : commandes
     * jamais remises (PC éteint) ou sans résultat refermées, avec une ligne dans l'historique de l'agent ; résultats de
     * plus de OUTPUT_DAYS jours vidés ; lignes de plus de RETENTION_DAYS jours effacées.
     */
    public static function expire(): void {
        global $DB;

        $now  = time();
        $done = [self::STATUS_EXPIRED => 0, self::STATUS_FAILED => 0];
        $ends = [
            self::STATUS_EXPIRED => [
                ['status' => self::STATUS_PENDING, 'date_creation' => ['<', date('Y-m-d H:i:s', $now - self::PENDING_TIMEOUT)]],
                [],
                __('jamais reçue par le PC (éteint, ou script arrêté)', 'printgestion'),
            ],
            self::STATUS_FAILED  => [
                ['status' => self::STATUS_SENT, 'date_sent' => ['<', date('Y-m-d H:i:s', $now - self::SENT_TIMEOUT)]],
                ['error' => __('aucun résultat du PC (passage interrompu ?)', 'printgestion')],
                __('aucun résultat du PC (passage interrompu ?)', 'printgestion'),
            ],
        ];
        foreach ($ends as $status => [$where, $extra, $why]) {
            $rows = iterator_to_array($DB->request(['SELECT' => ['id', 'agents_id', 'command'], 'FROM' => self::TABLE, 'WHERE' => $where, 'LIMIT' => 500]), false);
            if ($rows === []) {
                continue;
            }
            $DB->update(self::TABLE, ['status' => $status, 'date_done' => self::now(), 'date_mod' => self::now()] + $extra,
                ['id' => array_map(static fn(array $r): int => (int) $r['id'], $rows)] + $where);
            foreach ($rows as $row) {
                PluginPrintgestionProbekey::agentHistory((int) $row['agents_id'], sprintf(__('Commande à distance « %1$s » (n° %2$d) : %3$s', 'printgestion'),
                    self::getCommands()[(string) $row['command']][0] ?? (string) $row['command'], (int) $row['id'], $why));
            }
            $done[$status] = count($rows);
        }
        if ($done[self::STATUS_EXPIRED] + $done[self::STATUS_FAILED] > 0) {
            PluginPrintgestionLogger::info('probecommand', sprintf('Commandes à distance refermées : %1$d jamais reçue(s) par le PC, %2$d sans résultat.',
                $done[self::STATUS_EXPIRED], $done[self::STATUS_FAILED]));
        }
        $DB->update(self::TABLE, ['output' => null], [
            'date_creation' => ['<', date('Y-m-d H:i:s', $now - self::OUTPUT_DAYS * DAY_TIMESTAMP)],
            'NOT'           => ['output' => null],
        ]);
        $DB->delete(self::TABLE, ['date_creation' => ['<', date('Y-m-d H:i:s', $now - self::RETENTION_DAYS * DAY_TIMESTAMP)]]);
    }

    /**
     * Clés remplacées (fichier d'installation relancé, script reposé, clé adoptée) : les commandes que le même agent
     * attend encore passent à la nouvelle clé. Sinon le PC ne les reçoit jamais, et l'écran les dit en attente.
     */
    public static function moveToKey(array $old_ids, int $new_id, int $agents_id): void {
        global $DB;

        $old_ids = array_values(array_filter(array_map('intval', $old_ids), static fn(int $id): bool => $id > 0 && $id !== $new_id));
        if ($old_ids === [] || $new_id <= 0 || $agents_id <= 0) {
            return;
        }
        try {
            if (PluginPrintgestionSchema::ensureLate()) {
                $DB->update(self::TABLE, ['probekeys_id' => $new_id, 'date_mod' => self::now()],
                    ['probekeys_id' => $old_ids, 'agents_id' => $agents_id, 'status' => [self::STATUS_PENDING, self::STATUS_SENT]]);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probecommand', 'Commandes en attente d\'une clé de sonde remplacée non reprises par la nouvelle.', $e);
        }
    }

    /** La clé de la sonde a suivi son agent dans une autre entité : ses commandes la suivent (historique compris). */
    public static function moveEntity(int $probekeys_id, int $entities_id): void {
        global $DB;

        if ($probekeys_id <= 0) {
            return;
        }
        try {
            if (PluginPrintgestionSchema::ensureLate()) {
                $DB->update(self::TABLE, ['entities_id' => $entities_id, 'date_mod' => self::now()], [
                    'probekeys_id' => $probekeys_id,
                    'NOT'          => ['entities_id' => $entities_id],
                ]);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probecommand', 'Commandes d\'une sonde non déplacées dans l\'entité de son agent.', $e);
        }
    }

    /**
     * Journal rapatrié (commande « journal ») montré du plus récent au plus ancien : chaque partie (« == fichier »)
     * garde son titre en tête et ses lignes retournées. Le fichier téléchargé reste dans l'ordre du PC.
     */
    public static function journalNewestFirst(string $output): string {
        $sections = [];
        $current  = null;
        foreach (preg_split('/\r\n|\n|\r/', $output) as $line) {
            if (str_starts_with($line, '== ')) {
                if ($current !== null) {
                    $sections[] = $current;
                }
                $current = ['title' => $line, 'lines' => []];
                continue;
            }
            if ($current === null) {
                $current = ['title' => null, 'lines' => []];
            }
            if (trim($line) !== '') {
                $current['lines'][] = $line;
            }
        }
        if ($current !== null) {
            $sections[] = $current;
        }
        $out = [];
        foreach ($sections as $section) {
            if ($out !== []) {
                $out[] = '';
            }
            if ($section['title'] !== null) {
                $out[] = $section['title'];
            }
            foreach (array_reverse($section['lines']) as $line) {
                $out[] = $line;
            }
        }
        return implode("\n", $out);
    }

    // ── Écran ──────────────────────────────────────────────────────────────────

    /** Une commande de l'agent, visible par l'utilisateur (entité de la sonde), ou null. */
    public static function getForUser(int $id): ?array {
        global $DB;

        if ($id <= 0 || !PluginPrintgestionSchema::ensureLate()) {
            return null;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!is_array($row) || !Session::haveRight(self::$rightname, READ) || !Session::haveAccessToEntity((int) $row['entities_id'])) {
            return null;
        }
        return $row;
    }

    /** Nom du fichier de résultat d'une commande. */
    public static function getFileName(array $row): string {
        $ext  = self::getCommands()[(string) $row['command']][3] ?? 'txt';
        $name = 'sonde-' . (int) $row['agents_id'] . '-' . (string) $row['command'] . ((int) $row['printers_id'] > 0 ? '-imprimante-' . (int) $row['printers_id'] : '')
            . '-' . date('Ymd-His', (int) strtotime((string) ($row['date_done'] ?? $row['date_creation'])));
        return $name . '.' . $ext;
    }

    /** Imprimantes que la sonde suit, pour la liste du formulaire : printers_id => « nom (adresse) ». */
    private static function getPrinterChoices(int $agents_id): array {
        global $DB;

        $ids = array_keys(PluginPrintgestionAgentalert::getScriptPrinters($agents_id));
        if ($ids === []) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $out[(int) $row['id']] = (string) $row['name'] !== '' ? (string) $row['name'] : sprintf(__('Imprimante n° %d', 'printgestion'), (int) $row['id']);
            }
        }
        natcasesort($out);
        return array_slice($out, 0, 2000, true);
    }

    /** Commandes pas encore rendues (en attente du passage de la sonde, ou parties) : le nombre de l'onglet de la sonde. */
    public static function countWaiting(int $agents_id): int {
        if ($agents_id <= 0 || !PluginPrintgestionSchema::ensureLate()) {
            return 0;
        }
        return countElementsInTable(self::TABLE, ['agents_id' => $agents_id, 'status' => [self::STATUS_PENDING, self::STATUS_SENT]]);
    }

    /** Carte « Commandes à distance » de la page d'une sonde : demander une commande, voir les dernières. */
    public static function showForAgent(int $agents_id): void {
        global $DB;

        if (!PluginPrintgestionSchema::ensureLate()) {
            return;
        }
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $key      = PluginPrintgestionProbekey::getForAgent($agents_id);
        $commands = self::getCommands();
        echo "<div class='card mb-3' id='pg-probe-commands'><div class='card-header d-flex align-items-center gap-2'><h3 class='card-title mb-0'>"
            . $esc(__('Commandes à distance', 'printgestion')) . "</h3><div class='ms-auto'>"
            . PluginPrintgestionUi::infoButton(__('Commandes à distance', 'printgestion'),
                '<p>' . $esc(__('Ce que GLPI peut faire faire au PC de la sonde, sans rien demander au client. Le PC n\'écoute rien : il prend la commande à son passage suivant (trente minutes au plus), la joue, puis rend son résultat ici.', 'printgestion')) . '</p><ul>'
                . implode('', array_map(static fn(array $c): string => '<li><strong>' . $esc($c[0]) . '</strong> : ' . $esc($c[2]) . '</li>', $commands)) . '</ul>', true)
            . "</div></div><div class='card-body'>";
        if ($key === null) {
            echo "<p class='text-muted mb-0'>" . $esc(__('Disponible une fois le script de sonde posé sur ce PC.', 'printgestion')) . "</p></div></div>";
            return;
        }
        if (Session::haveRight(self::$rightname, UPDATE)) {
            $printers = self::getPrinterChoices($agents_id);
            echo "<form method='post' action='" . $esc(self::getFormURL()) . "' class='d-flex flex-wrap gap-2 align-items-end mb-3' data-pg-probe-command='1'>"
                . Html::hidden('agents_id', ['value' => $agents_id]);
            echo "<select class='form-select form-select-sm w-auto' name='command' aria-label='" . $esc(__('Commande', 'printgestion')) . "'>";
            foreach ($commands as $code => [$label, $needs]) {
                if ($needs && $printers === []) {
                    continue;
                }
                echo "<option value='" . $esc($code) . "' data-needs-printer='" . ($needs ? '1' : '0') . "'>" . $esc($label) . "</option>";
            }
            echo "</select>";
            if ($printers !== []) {
                echo "<select class='form-select form-select-sm w-auto' name='printers_id' aria-label='" . $esc(__('Imprimante', 'printgestion')) . "'>";
                foreach ($printers as $id => $name) {
                    echo "<option value='" . (int) $id . "'>" . $esc($name) . "</option>";
                }
                echo "</select>";
            }
            echo "<button type='submit' name='send' value='1' data-pg-submit-once='1' class='btn btn-sm btn-primary'><i class='ti ti-send me-1'></i>" . $esc(__('Envoyer à la sonde', 'printgestion')) . "</button>";
            echo Html::closeForm(false);
            // La liste des imprimantes ne sert qu'aux commandes qui en demandent une.
            echo Html::scriptBlock("(function () {
                var form = document.querySelector('[data-pg-probe-command]');
                if (!form) { return; }
                var command = form.querySelector('[name=command]');
                var printer = form.querySelector('[name=printers_id]');
                var apply = function () {
                    if (!printer) { return; }
                    var option = command.options[command.selectedIndex];
                    var needs = option && option.getAttribute('data-needs-printer') === '1';
                    printer.hidden = !needs;
                    printer.disabled = !needs;
                };
                command.addEventListener('change', apply);
                apply();
            })();");
        }
        $rows = iterator_to_array($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['agents_id' => $agents_id],
            'ORDER' => ['id DESC'],
            'LIMIT' => 10,
        ]), false);
        if ($rows === []) {
            echo "<p class='text-muted mb-0'>" . $esc(__('Aucune commande envoyée à cette sonde ces douze derniers mois.', 'printgestion')) . "</p></div></div>";
            return;
        }
        // Plus anciennes : l'historique (douze mois), replié, sans lire les résultats eux-mêmes.
        $older = iterator_to_array($DB->request([
            'SELECT' => ['id', 'agents_id', 'command', 'printers_id', 'status', 'users_id', 'error', 'date_creation', 'date_sent', 'date_done'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['agents_id' => $agents_id, 'id' => ['<', (int) end($rows)['id']]],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => self::HISTORY_ROWS,
        ]), false);
        $with_output = [];
        if ($older !== []) {
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => self::TABLE,
                'WHERE'  => ['id' => array_map(static fn(array $r): int => (int) $r['id'], $older), 'NOT' => ['output' => null]],
            ]) as $row) {
                $with_output[(int) $row['id']] = true;
            }
        }
        $names = [];
        $ids   = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int) $r['printers_id'], array_merge($rows, $older)))));
        if ($ids !== []) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Printer::getTable(), 'WHERE' => ['id' => $ids]]) as $printer) {
                $names[(int) $printer['id']] = (string) $printer['name'];
            }
        }
        $agent        = $DB->request(['SELECT' => ['last_contact'], 'FROM' => 'glpi_agents', 'WHERE' => ['id' => $agents_id]])->current();
        $last_contact = is_array($agent) ? $agent['last_contact'] : null;
        echo self::renderTable($rows, $names, null, $last_contact);
        if ($older !== []) {
            echo "<details class='mt-2'><summary class='text-muted small'>" . $esc(sprintf(_n('%d commande plus ancienne (douze mois)', '%d commandes plus anciennes (douze mois)', count($older), 'printgestion'), count($older)))
                . PluginPrintgestionUi::hint(sprintf(__('Les résultats sont gardés %d jours, la ligne de la commande douze mois. Chaque demande et chaque issue sont aussi dans l\'onglet Historique de l\'agent.', 'printgestion'), self::OUTPUT_DAYS))
                . "</summary>" . self::renderTable($older, $names, $with_output, $last_contact) . "</details>";
        }
        echo "</div></div>";
    }

    /**
     * Tableau des commandes. $with_output null : lignes complètes, résultat montré (le journal du plus récent au plus
     * ancien) ; sinon lignes sans résultat chargé, avec seulement le lien de téléchargement de ceux qui en ont un.
     * $last_contact : dernier contact de l'agent, qui dit si un « Inventaire immédiat » accepté a eu lieu.
     */
    private static function renderTable(array $rows, array $names, ?array $with_output, ?string $last_contact): string {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $commands = self::getCommands();
        $statuses = self::getStatusLabels();
        $out      = "<div class='table-responsive'><table class='table table-sm table-hover mb-0'><thead><tr>"
            . "<th>" . $esc(__('Demandée le', 'printgestion')) . "</th><th>" . $esc(__('Commande', 'printgestion')) . "</th><th>" . $esc(__('Par', 'printgestion')) . "</th>"
            . "<th>" . $esc(__('État', 'printgestion')) . "</th><th>" . $esc(__('Résultat', 'printgestion')) . "</th></tr></thead><tbody>";
        foreach ($rows as $row) {
            [$status_label, $status_icon] = $statuses[(string) $row['status']] ?? [(string) $row['status'], 'ti ti-help'];
            $status_hint = '';
            if ((string) $row['command'] === 'agent_now' && ($contact = self::getContactLabel($row, $last_contact)) !== null) {
                [$status_label, $status_icon, $status_hint] = $contact;
            }
            $what = $commands[(string) $row['command']][0] ?? (string) $row['command'];
            if ((int) $row['printers_id'] > 0) {
                $what .= ' — ' . ($names[(int) $row['printers_id']] ?? sprintf(__('Imprimante n° %d', 'printgestion'), (int) $row['printers_id']));
            }
            $url      = self::getFormURL() . '?download=' . (int) $row['id'];
            $download = "<a href='" . $esc($url) . "'><i class='ti ti-download me-1'></i>" . $esc(__('Télécharger', 'printgestion')) . "</a>";
            $result   = '';
            if ($with_output === null && (string) ($row['output'] ?? '') !== '') {
                $text = (string) $row['output'];
                if ((string) $row['command'] === 'journal') {
                    // Le plus récent d'abord : c'est ce qu'on vient chercher, et l'aperçu est borné.
                    $text = self::journalNewestFirst($text);
                }
                $result = "<details><summary class='text-primary'>" . $esc(__('Voir', 'printgestion')) . "</summary>"
                    . "<pre class='small border rounded p-2 mt-1 mb-1' style='max-height:20rem;overflow:auto;white-space:pre-wrap'>" . $esc(mb_substr($text, 0, 20000)) . "</pre>"
                    . $download . "</details>";
            } elseif ($with_output !== null && isset($with_output[(int) $row['id']])) {
                $result = $download;
            } elseif ((string) ($row['error'] ?? '') !== '') {
                $result = "<span class='text-danger'>" . $esc((string) $row['error']) . "</span>";
            }
            $out .= "<tr><td class='text-nowrap'>" . $esc(Html::convDateTime((string) $row['date_creation'])) . "</td><td>" . $esc($what) . "</td>"
                . "<td>" . $esc(getUserName((int) $row['users_id'])) . "</td>"
                . "<td class='text-nowrap'><i class='" . $esc($status_icon) . " me-1'></i>" . $esc($status_label) . ($status_hint !== '' ? PluginPrintgestionUi::hint($status_hint) : '') . "</td><td>" . $result . "</td></tr>";
        }
        return $out . "</tbody></table></div>";
    }

    static function uninstall(Migration $migration) {
        return true;
    }
}
