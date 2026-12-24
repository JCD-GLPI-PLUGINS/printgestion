<?php
/**
 * PluginPrintgestionReadingrequest — relevé demandé au client par mail, pour les imprimantes sans sonde.
 *
 * Une imprimante sans sonde n'a de compteurs et de niveaux que si quelqu'un les saisit. Plutôt que d'attendre un
 * appel, le plugin écrit lui-même au contact de l'imprimante, à intervalle réglé : le mail porte un lien personnel
 * vers une page de saisie sans compte GLPI (front/clientreading.php). Ce que le client y saisit est enregistré comme
 * un relevé manuel (PluginPrintgestionManualreading::record()) : alertes, jours restants et coût à la page suivent,
 * sans rien d'autre à faire.
 *
 * Le suivi ne repose pas sur la bonne volonté du client : sans relevé N jours après le mail, les personnes prévenues
 * (notification « Print Gestion - Relevé client sans réponse », rôle Commercial par défaut) reçoivent la liste des
 * clients à appeler. Une imprimante dont aucun contact n'est connu y figure tout de suite.
 *
 * Réglages (Configuration → Print Gestion → Collecte) : activé ou non (coupé par défaut), intervalle entre deux
 * demandes, délai avant l'alerte, jour du mois des demandes (0 : dès que l'intervalle est écoulé). Seules sont
 * concernées les imprimantes sans sonde liées à un contrat en cours. Un mail par contact, pour toutes ses imprimantes.
 *
 * Sécurité du lien : une clé aléatoire de 192 bits par demande, dont seule l'empreinte SHA-256 est gardée en base ;
 * elle ne vaut que pour cette imprimante, une seule saisie, jusqu'à la demande suivante. Elle ne donne à lire que le
 * nom, le numéro de série et le lieu de l'imprimante, et n'écrit que des nombres bornés.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionReadingrequest extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_dashboard';

    /** Demandes envoyées par passage de la tâche, au plus : un parc entier activé d'un coup s'étale sur quelques jours. */
    const RUN_MAX = 100;

    /** Lignes détaillées dans le mail « à appeler » ; au-delà, « … et N autres ». */
    const MAIL_LIST_MAX = 40;

    /** Demandes gardées (trace : envoyée, répondue, alertée) avant purge. */
    const RETENTION_DAYS = 400;

    static function getTypeName($nb = 0) {
        return _n('Relevé demandé au client', 'Relevés demandés au client', $nb, 'printgestion');
    }

    // ── Réglages ───────────────────────────────────────────────────────────────

    /** Activé : module toner en service et interrupteur de la configuration (coupé par défaut). */
    public static function isEnabled(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('toner')
            && (int) (PluginPrintgestionConfig::getInstance()->fields['enable_clientreading'] ?? 0) === 1;
    }

    /** Jours entre deux demandes à la même imprimante (7 à 365, 30 par défaut). */
    public static function getDays(): int {
        return max(7, min(365, (int) (PluginPrintgestionConfig::getInstance()->fields['clientreading_days'] ?? 30) ?: 30));
    }

    /** Jours sans relevé après le mail avant de prévenir (1 à 90, 7 par défaut). */
    public static function getAlertDays(): int {
        return max(1, min(90, (int) (PluginPrintgestionConfig::getInstance()->fields['clientreading_alert_days'] ?? 7) ?: 7));
    }

    /**
     * Jour du mois autour duquel partent les demandes (1 à 28) ; 0 : dès que l'intervalle est écoulé, comme avant. Un
     * jour fixe (le 25) fait arriver les compteurs avant la facturation du mois.
     */
    public static function getDay(): int {
        return max(0, min(28, (int) (PluginPrintgestionConfig::getInstance()->fields['clientreading_day'] ?? 0)));
    }

    // ── Règles sans base de données (testées seules : .github/ci/test_schedule.php) ──────────────

    /** Empreinte gardée en base : la clé elle-même n'y est jamais. */
    public static function hashToken(string $token): string {
        return hash('sha256', $token);
    }

    /** Forme d'une clé : 48 caractères hexadécimaux (24 octets aléatoires). */
    public static function isTokenShape(string $token): bool {
        return preg_match('/^[a-f0-9]{48}$/D', $token) === 1;
    }

    /**
     * Faut-il écrire au client ? Oui si ni demande ni relevé n'ont eu lieu depuis N jours : un relevé saisi par un
     * technicien il y a peu rend la demande inutile, une demande récente restée sans réponse n'est pas répétée avant
     * l'intervalle (l'alerte « à appeler » prend le relais).
     *
     * @param string|null $last_request date et heure de la dernière demande, null si aucune
     * @param string|null $last_reading date (et heure) du dernier relevé manuel, null si aucun
     */
    public static function isDue(?string $last_request, ?string $last_reading, int $days, string $now): bool {
        $limit = date('Y-m-d H:i:s', strtotime($now) - $days * DAY_TIMESTAMP);
        return ($last_request === null || $last_request <= $limit)
            && ($last_reading === null || $last_reading <= $limit);
    }

    /**
     * Même question avec un jour du mois fixé ($day, 1 à 28 ; 0 : isDue() seul). La demande part à partir de ce jour
     * (ou au premier passage qui suit : week-end, tâche arrêtée), une fois par échéance : rien depuis ce jour-là, ni
     * demande ni relevé. L'intervalle reste respecté, à une semaine près, pour qu'un envoi parti en retard ne décale
     * pas les suivants (tous les 30 jours le 25 : le 25 de chaque mois, même après un envoi le 27).
     */
    public static function isDueOnDay(?string $last_request, ?string $last_reading, int $days, int $day, string $now): bool {
        if ($day <= 0) {
            return self::isDue($last_request, $last_reading, $days, $now);
        }
        $today  = new DateTimeImmutable(substr($now, 0, 10));
        $target = $today->setDate((int) $today->format('Y'), (int) $today->format('n'), min($day, 28));
        if ($target > $today) {
            // Le jour n'est pas encore venu ce mois-ci : l'échéance en cours est celle du mois d'avant.
            $before = $today->modify('first day of previous month');
            $target = $before->setDate((int) $before->format('Y'), (int) $before->format('n'), min($day, 28));
        }
        $since = $target->format('Y-m-d') . ' 00:00:00';
        return self::isDue($last_request, $last_reading, max(1, $days - 7), $now)
            && ($last_request === null || $last_request < $since)
            && ($last_reading === null || $last_reading < $since);
    }

    /** Adresse de la page de saisie pour une clé. */
    public static function getURL(string $token): string {
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/printgestion/front/clientreading.php?t=' . $token;
    }

    // ── Demandes ───────────────────────────────────────────────────────────────

    /**
     * Imprimantes à qui écrire : sans sonde (aucun inventaire, ni sur la fiche ni par le réseau), liées à un contrat en
     * cours, dont ni la dernière demande ni le dernier relevé n'ont moins de N jours.
     *
     * @return array [printers_id => ['name', 'serial', 'entities_id', 'locations_id']]
     */
    public static function getDuePrinters(string $now): array {
        global $DB;

        $found = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'serial', 'entities_id', 'locations_id'],
            'FROM'   => 'glpi_printers',
            'WHERE'  => ['is_deleted' => 0, 'is_template' => 0, 'last_inventory_update' => null],
            'ORDER'  => ['id'],
        ]) as $row) {
            $found[(int) $row['id']] = $row;
        }
        if ($found === []) {
            return [];
        }
        // Relevée par le réseau sans date sur la fiche : une sonde s'en occupe, on n'écrit pas au client.
        foreach (PluginPrintgestionCollect::getImportDates(array_keys($found)) as $printers_id => $dates) {
            if (!empty($dates['snmp'])) {
                unset($found[(int) $printers_id]);
            }
        }
        PluginPrintgestionContractrate::preloadLinkedContracts(array_keys($found));
        try {
            foreach ($found as $printers_id => $row) {
                if (PluginPrintgestionContractrate::getContractIdForPrinter($printers_id, null, null, (int) $row['entities_id']) <= 0) {
                    unset($found[$printers_id]);
                }
            }
        } finally {
            PluginPrintgestionContractrate::clearLinkedContracts();
        }
        if ($found === []) {
            return [];
        }
        $requests = [];
        foreach (array_chunk(array_keys($found), 500) as $chunk) {
            foreach ($DB->request([
                'SELECT'  => ['printers_id', 'MAX' => 'date_sent AS last'],
                'FROM'    => self::getTable(),
                'WHERE'   => ['printers_id' => $chunk],
                'GROUPBY' => ['printers_id'],
            ]) as $row) {
                $requests[(int) $row['printers_id']] = (string) $row['last'];
            }
        }
        $readings = PluginPrintgestionManualreading::getLastForPrinters(array_keys($found));
        $days     = self::getDays();
        $day      = self::getDay();
        return array_filter($found, static fn(array $row) => self::isDueOnDay(
            $requests[(int) $row['id']] ?? null,
            $readings[(int) $row['id']]['date'] ?? null,
            $days,
            $day,
            $now
        ));
    }

    /** Clé d'un contact : ses adresses, en minuscules et triées — deux imprimantes du même contact, un seul mail. */
    public static function recipientsKey(array $recipients): string {
        $emails = array_map(static fn(array $r) => strtolower(trim((string) ($r['email'] ?? ''))), $recipients);
        $emails = array_values(array_unique(array_filter($emails)));
        sort($emails);
        return implode(';', $emails);
    }

    /**
     * Écrit aux contacts des imprimantes à relever (le contact du mail de courtoisie : lieu de livraison, utilisateur
     * de la fiche, entité). Un seul mail par contact, qui liste toutes ses imprimantes à relever ce jour-là, avec un
     * seul lien : la page de saisie les montre toutes (une demande par imprimante, réunies en lot). Sans contact
     * connu, la demande est notée quand même, sans adresse : elle part aussitôt dans la liste « à appeler ».
     *
     * @return array ['due' => int, 'sent' => int, 'mails' => int, 'no_contact' => int, 'failed' => int, 'left' => int]
     */
    public static function sendRequests(?string $now = null): array {
        global $DB;

        $now   = $now ?? date('Y-m-d H:i:s');
        $stats = ['due' => 0, 'sent' => 0, 'mails' => 0, 'no_contact' => 0, 'failed' => 0, 'left' => 0];
        $due   = self::getDuePrinters($now);
        $stats['due']  = count($due);
        $stats['left'] = max(0, count($due) - self::RUN_MAX);
        $expire        = date('Y-m-d H:i:s', strtotime($now) + self::getDays() * DAY_TIMESTAMP);
        if ($due !== []) {
            // Gabarit d'origine jamais modifié : remplacé par celui qui sait lister plusieurs imprimantes.
            self::upgradeTemplates();
        }

        // Imprimantes réunies par contact (mêmes adresses), dans l'ordre où elles arrivent.
        $groups = [];
        foreach (array_slice($due, 0, self::RUN_MAX, true) as $printers_id => $printer) {
            $contact = PluginPrintgestionExpedition::resolveCourtesyRecipients((int) $printers_id);
            $key     = $contact['recipients'] === [] ? 'none#' . (int) $printers_id : self::recipientsKey($contact['recipients']);
            $groups[$key] ??= ['recipients' => $contact['recipients'], 'printers' => []];
            $groups[$key]['printers'][(int) $printers_id] = $printer;
        }

        foreach ($groups as $group) {
            $token  = bin2hex(random_bytes(24));
            $emails = implode(', ', array_map(static fn(array $r) => (string) $r['email'], $group['recipients']));
            $ids    = [];
            $lines  = [];
            foreach ($group['printers'] as $printers_id => $printer) {
                // La première demande du lot porte la clé envoyée ; les autres, une clé jamais envoyée (unique en base).
                $DB->insert(self::getTable(), [
                    'printers_id' => $printers_id,
                    'token_hash'  => self::hashToken($ids === [] ? $token : bin2hex(random_bytes(24))),
                    'emails'      => $emails,
                    'date_sent'   => $now,
                    'date_expire' => $expire,
                    'batch_id'    => $ids === [] ? 0 : $ids[0],
                ]);
                $ids[]   = (int) $DB->insertId();
                $lines[] = [
                    'printer'  => (string) $printer['name'],
                    'serial'   => (string) ($printer['serial'] ?? ''),
                    'location' => (int) $printer['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $printer['locations_id']) : '',
                ];
            }
            $DB->update(self::getTable(), ['batch_id' => $ids[0]], ['id' => $ids[0]]);
            if ($group['recipients'] === []) {
                $stats['no_contact'] += count($ids);
                continue;
            }
            $request = new self();
            $request->getFromDB($ids[0]);
            $sent = PluginPrintgestionNotify::raise($request, 'clientreading_request', [
                'entities_id' => 0,
                'recipients'  => $group['recipients'],
                'printers'    => $lines,
                'link'        => self::getURL($token),
            ]);
            if ($sent['ok']) {
                $stats['sent'] += count($ids);
                $stats['mails']++;
                continue;
            }
            // Mail non parti : les demandes n'ont pas eu lieu, elles seront refaites au prochain passage.
            $DB->delete(self::getTable(), ['id' => $ids]);
            $stats['failed'] += count($ids);
            PluginPrintgestionLogger::warning('releve_client', sprintf('%1$d imprimante(s) (%2$s) : demande de relevé non partie : %3$s.',
                count($ids), implode(', ', array_column($lines, 'printer')), $sent['error']));
            if (in_array($sent['reason'], ['disabled', 'inactive'], true)) {
                // Notifications coupées : inutile d'essayer les suivantes.
                break;
            }
        }
        return $stats;
    }

    /** Remplace les gabarits d'origine jamais modifiés par leur version actuelle (hook.php, une fois par requête). */
    private static function upgradeTemplates(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            Plugin::includeHook('printgestion');
            if (function_exists('plugin_printgestion_upgrade_default_templates')) {
                plugin_printgestion_upgrade_default_templates();
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('releve_client', 'Gabarits des relevés demandés non mis à jour.', $e);
        }
    }

    /**
     * Demandes en attente devenues sans objet : un relevé a été saisi depuis (par un technicien), une sonde relève
     * maintenant l'imprimante, ou l'imprimante n'existe plus. Elles ne doivent pas finir dans la liste « à appeler ».
     */
    public static function closeAnswered(?string $now = null): int {
        global $DB;

        $now     = $now ?? date('Y-m-d H:i:s');
        $pending = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'printers_id', 'date_sent'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['date_answered' => null, 'date_alerted' => null],
        ]) as $row) {
            $pending[(int) $row['id']] = $row;
        }
        if ($pending === []) {
            return 0;
        }
        $ids      = array_values(array_unique(array_map(static fn(array $row) => (int) $row['printers_id'], $pending)));
        $readings = PluginPrintgestionManualreading::getLastForPrinters($ids);
        $imports  = PluginPrintgestionCollect::getImportDates($ids);
        $alive    = [];
        foreach ($DB->request(['SELECT' => ['id', 'last_inventory_update'], 'FROM' => 'glpi_printers', 'WHERE' => ['id' => $ids, 'is_deleted' => 0]]) as $row) {
            $alive[(int) $row['id']] = !empty($row['last_inventory_update']);
        }
        $closed = [];
        foreach ($pending as $id => $row) {
            $printers_id = (int) $row['printers_id'];
            $probed      = ($alive[$printers_id] ?? false) || !empty($imports[$printers_id]['snmp'] ?? null);
            $read        = isset($readings[$printers_id]) && (string) $readings[$printers_id]['date'] >= substr((string) $row['date_sent'], 0, 10) . ' 00:00:00';
            if (!isset($alive[$printers_id]) || $probed || $read) {
                $closed[] = $id;
            }
        }
        if ($closed !== []) {
            $DB->update(self::getTable(), ['date_answered' => $now], ['id' => $closed]);
        }
        return count($closed);
    }

    /**
     * Demandes restées sans relevé au-delà du délai, ou sans contact à qui écrire : un seul mail, la liste des clients
     * à appeler. Chaque demande n'y figure qu'une fois.
     *
     * @return array ['overdue' => int, 'notified' => bool, 'error' => string]
     */
    public static function sendOverdue(?string $now = null): array {
        global $DB;

        $now   = $now ?? date('Y-m-d H:i:s');
        $limit = date('Y-m-d H:i:s', strtotime($now) - self::getAlertDays() * DAY_TIMESTAMP);
        $items = [];
        foreach ($DB->request([
            'SELECT'     => ['r.id', 'r.emails', 'r.date_sent', 'p.name AS printer', 'p.locations_id', 'e.completename AS client'],
            'FROM'       => self::getTable() . ' AS r',
            'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['r' => 'printers_id', 'p' => 'id']]],
            'LEFT JOIN'  => ['glpi_entities AS e' => ['ON' => ['p' => 'entities_id', 'e' => 'id']]],
            'WHERE'      => [
                'r.date_answered' => null,
                'r.date_alerted'  => null,
                'OR'              => [['r.emails' => ''], ['r.emails' => null], ['r.date_sent' => ['<=', $limit]]],
            ],
            'ORDER'      => ['e.completename', 'p.name'],
        ]) as $row) {
            $items[(int) $row['id']] = [
                'kind'     => 'overdue',
                'printer'  => (string) $row['printer'],
                'client'   => (string) ($row['client'] ?? ''),
                'location' => (int) $row['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $row['locations_id']) : '',
                'emails'   => (string) ($row['emails'] ?? ''),
                'days'     => max(0, (int) floor((strtotime($now) - strtotime((string) $row['date_sent'])) / DAY_TIMESTAMP)),
            ];
        }
        // Relevés reçus du client avec une anomalie (compteur plus bas qu'avant, total incohérent) : dans le même mail,
        // une fois chacun — à vérifier avant de facturer.
        $checks = [];
        foreach ($DB->request([
            'SELECT'     => ['r.id', 'r.warnings', 'r.date_answered', 'p.name AS printer', 'p.locations_id', 'e.completename AS client'],
            'FROM'       => self::getTable() . ' AS r',
            'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['r' => 'printers_id', 'p' => 'id']]],
            'LEFT JOIN'  => ['glpi_entities AS e' => ['ON' => ['p' => 'entities_id', 'e' => 'id']]],
            'WHERE'      => [
                ['NOT' => ['r.warnings' => null]],
                ['NOT' => ['r.date_answered' => null]],
                'r.date_warned' => null,
            ],
            'ORDER'      => ['e.completename', 'p.name'],
        ]) as $row) {
            if (trim((string) $row['warnings']) === '') {
                continue;
            }
            $checks[(int) $row['id']] = [
                'kind'     => 'check',
                'printer'  => (string) $row['printer'],
                'client'   => (string) ($row['client'] ?? ''),
                'location' => (int) $row['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $row['locations_id']) : '',
                'emails'   => '',
                'days'     => 0,
                'answered' => substr((string) $row['date_answered'], 0, 10),
                'warnings' => (string) $row['warnings'],
            ];
        }
        $out = ['overdue' => count($items), 'checks' => count($checks), 'notified' => false, 'error' => ''];
        if ($items === [] && $checks === []) {
            return $out;
        }
        self::upgradeTemplates();
        $sent = PluginPrintgestionNotify::raise(new self(), 'clientreading_overdue', ['entities_id' => 0, 'items' => array_values($items + $checks)]);
        if (!$sent['ok']) {
            // Personne n'a été prévenu : les demandes restent à signaler au prochain passage.
            $out['error'] = (string) $sent['error'];
            PluginPrintgestionLogger::warning('releve_client', sprintf('%1$d relevé(s) client sans réponse et %2$d à vérifier non signalé(s) : %3$s.', count($items), count($checks), $sent['error']));
            return $out;
        }
        if ($items !== []) {
            $DB->update(self::getTable(), ['date_alerted' => $now], ['id' => array_keys($items)]);
        }
        if ($checks !== []) {
            $DB->update(self::getTable(), ['date_warned' => $now], ['id' => array_keys($checks)]);
        }
        $out['notified'] = true;
        return $out;
    }

    // ── Tâche automatique ──────────────────────────────────────────────────────

    static function cronInfo($name) {
        if ($name === 'PrintgestionClientReadings') {
            return ['description' => __('Print Gestion - Relevés demandés aux clients (imprimantes sans sonde) et alerte « à appeler »', 'printgestion')];
        }
        return [];
    }

    /**
     * Une fois par jour, en journée et en semaine (plage horaire de la tâche : 8 h – 18 h) : on n'écrit pas à un
     * client la nuit ni le week-end. Ne fait rien tant que le réglage est coupé.
     */
    static function cronPrintgestionClientReadings(?CronTask $task = null) {
        global $DB;

        if (!self::isEnabled() || !$DB->tableExists(self::getTable())) {
            return 0;
        }
        if ((int) date('N') >= 6) {
            return 0;
        }
        $now      = date('Y-m-d H:i:s');
        $closed   = self::closeAnswered($now);
        $requests = self::sendRequests($now);
        $overdue  = self::sendOverdue($now);
        // Demandes anciennes : par paquets (PluginPrintgestionPurge).
        PluginPrintgestionPurge::deleteInBatches(self::getTable(), ['date_sent' => ['<', date('Y-m-d H:i:s', strtotime($now) - self::RETENTION_DAYS * DAY_TIMESTAMP)]], 'readingrequest');

        if ($task !== null) {
            $task->addVolume($requests['sent']);
            $task->log(sprintf(
                'Imprimantes sans sonde à relever : %1$d — demandes envoyées : %2$d (%9$d mail(s)) — sans contact connu : %3$d — non parties : %4$d — reportées au prochain passage : %5$d — closes (relevé reçu autrement) : %6$d — sans réponse signalées : %7$d — relevés à vérifier signalés : %10$d%8$s',
                $requests['due'],
                $requests['sent'],
                $requests['no_contact'],
                $requests['failed'],
                $requests['left'],
                $closed,
                $overdue['notified'] ? $overdue['overdue'] : 0,
                $overdue['error'] !== '' ? ' (non signalées : ' . $overdue['error'] . ')' : '',
                $requests['mails'],
                $overdue['notified'] ? $overdue['checks'] : 0
            ));
        }
        return ($requests['sent'] > 0 || $overdue['notified']) ? 1 : 0;
    }

    // ── Page du client (sans compte GLPI) ──────────────────────────────────────

    /**
     * Demandes que cette clé ouvre : celle du lien et celles du même lot (un mail pour toutes les imprimantes d'un
     * contact). Connue, imprimantes toujours là ; état du lot : 'open' (au moins une imprimante à saisir), 'answered'
     * (toutes saisies), 'expired'.
     *
     * @return array|null ['request' => ligne du lien, 'printer' => Printer du lien, 'state' => …,
     *                     'rows' => [request_id => ['request' => ligne, 'printer' => Printer, 'open' => bool]]]
     */
    public static function findByToken(string $token, ?string $now = null): ?array {
        global $DB;

        if (!self::isTokenShape($token) || !$DB->tableExists(self::getTable())) {
            return null;
        }
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['token_hash' => self::hashToken($token)], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return null;
        }
        // Le lot : la demande du lien et les autres demandes de la même série (batch_id), dans l'ordre d'envoi.
        $members = [(int) $row['id'] => $row];
        if ((int) ($row['batch_id'] ?? 0) === (int) $row['id']) {
            foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['batch_id' => (int) $row['id']], 'ORDER' => ['id']]) as $other) {
                $members[(int) $other['id']] = $other;
            }
        }
        $rows = [];
        foreach ($members as $id => $member) {
            $printer = new Printer();
            if (!$printer->getFromDB((int) $member['printers_id']) || !empty($printer->fields['is_deleted'])) {
                continue;
            }
            $rows[$id] = ['request' => $member, 'printer' => $printer, 'open' => $member['date_answered'] === null];
        }
        if (!isset($rows[(int) $row['id']]) && $rows === []) {
            return null;
        }
        $now   = $now ?? date('Y-m-d H:i:s');
        $lead  = $rows[(int) $row['id']] ?? reset($rows);
        $state = array_filter($rows, static fn(array $r) => $r['open']) === [] ? 'answered'
            : ((string) $row['date_expire'] < $now ? 'expired' : 'open');
        return ['request' => $lead['request'], 'printer' => $lead['printer'], 'state' => $state, 'rows' => $rows];
    }

    /**
     * Enregistre ce que le client a saisi : un relevé manuel par imprimante remplie, marqué comme venant de lui, à la
     * date qu'il a indiquée ; chaque demande remplie est close (une seule saisie par imprimante). Une imprimante laissée
     * vide reste à saisir avec le même lien. Les anomalies d'un relevé (compteur plus bas qu'avant…) restent avec la
     * demande : la facturation signale la ligne, le commercial est prévenu par le mail « à suivre ».
     *
     * @return array ['ok' => bool, 'errors' => string[], 'saved' => string[] (imprimantes enregistrées)]
     */
    public static function answer(array $found, array $input): array {
        global $DB;

        $note     = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 500);
        $date     = trim((string) ($input['reading_date'] ?? ''));
        $rows     = $found['rows'] ?? [(int) $found['request']['id'] => ['request' => $found['request'], 'printer' => $found['printer'], 'open' => true]];
        $counters = (array) ($input['counters'] ?? []);
        $levels   = (array) ($input['levels'] ?? []);
        // Ancienne page (une imprimante, champs sans numéro de demande) : ses valeurs vont à la demande du lien.
        if (isset($counters['total_pages']) || isset($counters['color_pages'])) {
            $counters = [(int) $found['request']['id'] => $counters];
            $levels   = [(int) $found['request']['id'] => $levels];
        }
        $errors = [];
        $saved  = [];
        foreach ($rows as $id => $entry) {
            if (!$entry['open']) {
                continue;
            }
            $mine_counters = array_intersect_key((array) ($counters[$id] ?? []), array_flip(['total_pages', 'color_pages']));
            $mine_levels   = (array) ($levels[$id] ?? []);
            if (array_filter(array_map('trim', array_map('strval', $mine_counters + $mine_levels)), static fn(string $v) => $v !== '') === []) {
                // Rien de saisi pour cette imprimante : elle attend, le lien reste valable.
                continue;
            }
            /** @var Printer $printer */
            $printer = $entry['printer'];
            $result  = PluginPrintgestionManualreading::record($printer, [
                'levels'       => $mine_levels,
                'counters'     => $mine_counters,
                'comment'      => __('Relevé saisi par le client (lien du mail).', 'printgestion') . ($note !== '' ? ' ' . $note : ''),
                'reading_date' => $date,
                'source'       => 'client',
            ]);
            if (!$result['ok']) {
                foreach ($result['errors'] as $error) {
                    $errors[] = count($rows) > 1 ? sprintf(__('%1$s : %2$s', 'printgestion'), (string) $printer->fields['name'], $error) : $error;
                }
                continue;
            }
            $warnings = (array) ($result['counter_warnings'] ?? []);
            $DB->update(self::getTable(), [
                'date_answered' => date('Y-m-d H:i:s'),
                'warnings'      => $warnings === [] ? null : mb_substr(implode(' ', $warnings), 0, 1000),
            ], ['id' => (int) $id]);
            $saved[] = (string) $printer->fields['name'];
            PluginPrintgestionLogger::info('releve_client', sprintf(
                'Imprimante %1$d (%2$s) : relevé saisi par le client depuis le lien du mail (demande %3$d)%4$s.',
                (int) $printer->getID(),
                (string) $printer->fields['name'],
                (int) $id,
                $warnings !== [] ? ' — à vérifier : ' . implode(' ', $warnings) : ''
            ));
        }
        if ($saved === [] && $errors === []) {
            $errors[] = __('Rien à enregistrer : au moins une valeur.', 'printgestion');
        }
        return ['ok' => $errors === [], 'errors' => $errors, 'saved' => $saved];
    }

    /**
     * La page que le client voit : autonome (aucun élément de GLPI, il n'est pas connecté), lisible sur téléphone. Une
     * section par imprimante du lot encore à saisir, une seule date de relevé pour toutes.
     *
     * @param string $state  'open' (formulaire), 'done' (merci), 'answered', 'expired', 'unknown'
     * @param array  $errors messages à corriger (formulaire rendu avec ce qui a été saisi)
     * @param array  $saved  imprimantes enregistrées à l'instant (les autres restent à saisir)
     */
    public static function renderPage(string $state, ?array $found = null, string $token = '', array $errors = [], array $input = [], array $saved = []): string {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $title = __('Relevé de votre imprimante', 'printgestion');
        $body  = '';

        if ($state === 'open' && $found !== null) {
            $rows  = array_filter($found['rows'] ?? [(int) $found['request']['id'] => ['request' => $found['request'], 'printer' => $found['printer'], 'open' => true]], static fn(array $r) => $r['open']);
            $many  = count($found['rows'] ?? []) > 1;
            $title = $many ? __('Relevé de vos imprimantes', 'printgestion') : $title;
            // Jour du relevé : aujourd'hui (fuseau de GLPI), jamais après.
            $today = PluginPrintgestionManualreading::localToday();
            $value = static fn(string $group, int $id, string $key) => $esc((string) ($input[$group][$id][$key] ?? ''));

            if ($saved !== []) {
                $body .= "<div class='ok'>" . $esc(sprintf(__('Merci, relevé enregistré pour %s.', 'printgestion'), implode(', ', $saved))) . '</div>';
            }
            $body .= '<p>' . $esc(__('Le compteur de pages et le niveau des cartouches se lisent sur l\'écran de l\'imprimante (menu Informations, État ou Rapports) ou sur sa page de configuration imprimée. Remplissez ce que vous avez : il faut au moins une valeur ; une imprimante couleur demande aussi son compteur couleur.', 'printgestion')) . '</p>';
            foreach ($errors as $error) {
                $body .= "<div class='error'>" . $esc($error) . '</div>';
            }
            $body .= "<form method='post' action='clientreading.php' autocomplete='off'><input type='hidden' name='t' value='" . $esc($token) . "'>";
            $body .= "<label for='r-date'>" . $esc(__('Date du relevé', 'printgestion')) . "</label>"
                . "<input id='r-date' type='date' name='reading_date' max='" . $esc($today) . "' value='" . $esc((string) ($input['reading_date'] ?? $today)) . "'>";
            foreach ($rows as $id => $entry) {
                /** @var Printer $printer */
                $printer  = $entry['printer'];
                $id       = (int) $id;
                $location = (int) $printer->fields['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $printer->fields['locations_id']) : '';
                $slots    = PluginPrintgestionManualreading::getSlots($printer);
                // Champ couleur pour toute imprimante couleur : toners cyan, magenta ou jaune connus, ou pages couleur
                // déjà relevées (toners pas inventoriés) — l'enregistrement l'exige alors, le client doit pouvoir le saisir.
                $is_color = PluginPrintgestionManualreading::isColorPrinter($printer);
                $color    = $is_color || !empty(array_filter($slots, static fn(array $slot) => in_array($slot['color'], ['cyan', 'magenta', 'yellow'], true)));
                $required = $is_color && PluginPrintgestionBilling::getSettings()['require_color'];

                $body .= "<section><p class='lead'>" . $esc(sprintf(__('Imprimante %s', 'printgestion'), (string) $printer->fields['name'])) . '</p>';
                $body .= "<p class='muted'>" . $esc(implode(' · ', array_filter([
                    (string) $printer->fields['serial'] !== '' ? sprintf(__('N° de série %s', 'printgestion'), (string) $printer->fields['serial']) : '',
                    $location,
                ]))) . '</p>';
                $body .= '<h2>' . $esc(__('Compteurs de pages', 'printgestion')) . '</h2>';
                $body .= "<label for='c-total-{$id}'>" . $esc(__('Compteur total de pages', 'printgestion')) . "</label>"
                    . "<input id='c-total-{$id}' type='text' inputmode='numeric' pattern='[0-9]*' maxlength='9' name='counters[{$id}][total_pages]' value='" . $value('counters', $id, 'total_pages') . "'>";
                if ($color) {
                    $body .= "<label for='c-color-{$id}'>" . $esc(__('Dont pages en couleur', 'printgestion'))
                        . ($required ? " <span class='muted'>" . $esc(__('(obligatoire avec le compteur total)', 'printgestion')) . '</span>' : '') . "</label>"
                        . "<input id='c-color-{$id}' type='text' inputmode='numeric' pattern='[0-9]*' maxlength='9' name='counters[{$id}][color_pages]' value='" . $value('counters', $id, 'color_pages') . "'>";
                }
                $body .= '<h2>' . $esc(__('Niveau des consommables (en %)', 'printgestion')) . '</h2>';
                foreach ($slots as $property => $slot) {
                    $field = 'l-' . $id . '-' . preg_replace('/[^a-z0-9]/', '', strtolower((string) $property));
                    $body .= "<label for='{$field}'>" . $esc($slot['label'])
                        . ($slot['current'] !== null ? " <span class='muted'>" . $esc(sprintf(__('(dernier relevé : %d %%)', 'printgestion'), (int) $slot['current'])) . '</span>' : '') . '</label>'
                        . "<input id='{$field}' type='text' inputmode='numeric' pattern='[0-9]*' maxlength='3' name='levels[{$id}][" . $esc($property) . "]' value='" . $value('levels', $id, (string) $property) . "' placeholder='0 – 100'>";
                }
                $body .= '</section>';
            }
            $body .= "<label for='comment'>" . $esc(__('Une remarque ? (facultatif)', 'printgestion')) . "</label>"
                . "<textarea id='comment' name='comment' rows='2' maxlength='500'>" . $esc((string) ($input['comment'] ?? '')) . '</textarea>';
            $body .= "<button type='submit'>" . $esc(__('Envoyer le relevé', 'printgestion')) . '</button></form>';
        } elseif ($state === 'done') {
            $body .= "<div class='ok'>" . $esc(__('Merci, votre relevé est enregistré.', 'printgestion')) . '</div>'
                . '<p>' . $esc(__('Vous pouvez fermer cette page.', 'printgestion')) . '</p>';
        } elseif ($state === 'answered') {
            $body .= "<div class='ok'>" . $esc(__('Le relevé de cette imprimante a déjà été saisi. Merci.', 'printgestion')) . '</div>';
        } else {
            $body .= "<div class='error'>" . $esc(__('Ce lien n\'est plus valable. Un nouveau mail vous sera envoyé à la prochaine demande de relevé.', 'printgestion')) . '</div>';
        }

        return "<!doctype html><html lang='fr'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width, initial-scale=1'>"
            . "<meta name='robots' content='noindex, nofollow'><title>" . $esc($title) . '</title><style>'
            . 'body{margin:0;background:#f3f4f6;color:#1f2937;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}'
            . 'main{max-width:560px;margin:0 auto;padding:16px}.card{background:#fff;border-radius:10px;padding:22px;box-shadow:0 1px 3px rgba(0,0,0,.12)}'
            . 'h1{font-size:22px;margin:0 0 14px;color:#166534}h2{font-size:16px;margin:22px 0 4px;color:#374151}.lead{font-size:18px;font-weight:600;margin:0}'
            . 'section{border-top:1px solid #e5e7eb;margin-top:22px;padding-top:16px}'
            . '.muted{color:#6b7280;font-weight:400}p{margin:0 0 12px}label{display:block;margin:12px 0 4px;font-weight:600}'
            . 'input[type=text],input[type=date],textarea{width:100%;box-sizing:border-box;padding:10px;border:1px solid #d1d5db;border-radius:6px;font:inherit}'
            . 'button{margin-top:20px;width:100%;padding:12px;border:0;border-radius:6px;background:#16a34a;color:#fff;font:inherit;font-weight:600;cursor:pointer}'
            . '.error{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:10px 12px;border-radius:6px;margin:0 0 12px}'
            . '.ok{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;padding:12px;border-radius:6px;margin:0 0 12px;font-weight:600}'
            . "</style></head><body><main><div class='card'><h1>" . $esc($title) . '</h1>' . $body . '</div></main></body></html>';
    }

    static function install(Migration $migration) {
        return true;
    }

    static function uninstall(Migration $migration) {
        $task = new CronTask();
        if ($task->getFromDBbyName(self::class, 'PrintgestionClientReadings')) {
            $task->delete(['id' => $task->getID()]);
        }
        return true;
    }
}
