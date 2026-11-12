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
 * demandes, délai avant l'alerte. Seules sont concernées les imprimantes sans sonde liées à un contrat en cours.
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
            foreach (array_keys($found) as $printers_id) {
                if (PluginPrintgestionContractrate::getContractIdForPrinter($printers_id) <= 0) {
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
        return array_filter($found, static fn(array $row) => self::isDue(
            $requests[(int) $row['id']] ?? null,
            $readings[(int) $row['id']]['date'] ?? null,
            $days,
            $now
        ));
    }

    /**
     * Écrit aux contacts des imprimantes à relever (le contact du mail de courtoisie : lieu de livraison, utilisateur
     * de la fiche, entité). Sans contact connu, la demande est notée quand même, sans adresse : elle part aussitôt
     * dans la liste « à appeler ».
     *
     * @return array ['due' => int, 'sent' => int, 'no_contact' => int, 'failed' => int, 'left' => int]
     */
    public static function sendRequests(?string $now = null): array {
        global $DB;

        $now   = $now ?? date('Y-m-d H:i:s');
        $stats = ['due' => 0, 'sent' => 0, 'no_contact' => 0, 'failed' => 0, 'left' => 0];
        $due   = self::getDuePrinters($now);
        $stats['due']  = count($due);
        $stats['left'] = max(0, count($due) - self::RUN_MAX);
        $expire        = date('Y-m-d H:i:s', strtotime($now) + self::getDays() * DAY_TIMESTAMP);

        foreach (array_slice($due, 0, self::RUN_MAX, true) as $printers_id => $printer) {
            $contact = PluginPrintgestionExpedition::resolveCourtesyRecipients((int) $printers_id);
            $token   = bin2hex(random_bytes(24));
            $emails  = implode(', ', array_map(static fn(array $r) => (string) $r['email'], $contact['recipients']));
            $DB->insert(self::getTable(), [
                'printers_id' => (int) $printers_id,
                'token_hash'  => self::hashToken($token),
                'emails'      => $emails,
                'date_sent'   => $now,
                'date_expire' => $expire,
            ]);
            $id = (int) $DB->insertId();
            if ($contact['recipients'] === []) {
                $stats['no_contact']++;
                continue;
            }
            $request = new self();
            $request->getFromDB($id);
            $sent = PluginPrintgestionNotify::raise($request, 'clientreading_request', [
                'entities_id' => 0,
                'recipients'  => $contact['recipients'],
                'printer'     => (string) $printer['name'],
                'location'    => (int) $printer['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $printer['locations_id']) : '',
                'link'        => self::getURL($token),
            ]);
            if ($sent['ok']) {
                $stats['sent']++;
                continue;
            }
            // Mail non parti : la demande n'a pas eu lieu, elle sera refaite au prochain passage.
            $DB->delete(self::getTable(), ['id' => $id]);
            $stats['failed']++;
            PluginPrintgestionLogger::warning('releve_client', sprintf('Imprimante %1$d (%2$s) : demande de relevé non partie : %3$s.', (int) $printers_id, (string) $printer['name'], $sent['error']));
            if (in_array($sent['reason'], ['disabled', 'inactive'], true)) {
                // Notifications coupées : inutile d'essayer les suivantes.
                break;
            }
        }
        return $stats;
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
                'printer'  => (string) $row['printer'],
                'client'   => (string) ($row['client'] ?? ''),
                'location' => (int) $row['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $row['locations_id']) : '',
                'emails'   => (string) ($row['emails'] ?? ''),
                'days'     => max(0, (int) floor((strtotime($now) - strtotime((string) $row['date_sent'])) / DAY_TIMESTAMP)),
            ];
        }
        $out = ['overdue' => count($items), 'notified' => false, 'error' => ''];
        if ($items === []) {
            return $out;
        }
        $sent = PluginPrintgestionNotify::raise(new self(), 'clientreading_overdue', ['entities_id' => 0, 'items' => array_values($items)]);
        if (!$sent['ok']) {
            // Personne n'a été prévenu : les demandes restent à signaler au prochain passage.
            $out['error'] = (string) $sent['error'];
            PluginPrintgestionLogger::warning('releve_client', sprintf('%1$d relevé(s) client sans réponse non signalé(s) : %2$s.', count($items), $sent['error']));
            return $out;
        }
        $DB->update(self::getTable(), ['date_alerted' => $now], ['id' => array_keys($items)]);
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
        $DB->delete(self::getTable(), ['date_sent' => ['<', date('Y-m-d H:i:s', strtotime($now) - self::RETENTION_DAYS * DAY_TIMESTAMP)]]);

        if ($task !== null) {
            $task->addVolume($requests['sent']);
            $task->log(sprintf(
                'Imprimantes sans sonde à relever : %1$d — demandes envoyées : %2$d — sans contact connu : %3$d — non parties : %4$d — reportées au prochain passage : %5$d — closes (relevé reçu autrement) : %6$d — sans réponse signalées : %7$d%8$s',
                $requests['due'],
                $requests['sent'],
                $requests['no_contact'],
                $requests['failed'],
                $requests['left'],
                $closed,
                $overdue['notified'] ? $overdue['overdue'] : 0,
                $overdue['error'] !== '' ? ' (non signalées : ' . $overdue['error'] . ')' : ''
            ));
        }
        return ($requests['sent'] > 0 || $overdue['notified']) ? 1 : 0;
    }

    // ── Page du client (sans compte GLPI) ──────────────────────────────────────

    /**
     * Demande que cette clé ouvre encore : connue, non expirée, pas déjà répondue, imprimante toujours là.
     *
     * @return array|null ['request' => ligne, 'printer' => Printer, 'state' => 'open'|'answered'|'expired']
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
        $printer = new Printer();
        if (!$printer->getFromDB((int) $row['printers_id']) || !empty($printer->fields['is_deleted'])) {
            return null;
        }
        $now   = $now ?? date('Y-m-d H:i:s');
        $state = $row['date_answered'] !== null ? 'answered' : ((string) $row['date_expire'] < $now ? 'expired' : 'open');
        return ['request' => $row, 'printer' => $printer, 'state' => $state];
    }

    /**
     * Enregistre ce que le client a saisi : un relevé manuel comme un autre, marqué comme venant de lui, puis la
     * demande est close (une seule saisie par lien).
     *
     * @return array ['ok' => bool, 'errors' => string[]]
     */
    public static function answer(array $found, array $input): array {
        global $DB;

        /** @var Printer $printer */
        $printer = $found['printer'];
        $note    = mb_substr(trim((string) ($input['comment'] ?? '')), 0, 500);
        $result  = PluginPrintgestionManualreading::record($printer, [
            'levels'   => (array) ($input['levels'] ?? []),
            'counters' => array_intersect_key((array) ($input['counters'] ?? []), array_flip(['total_pages', 'color_pages'])),
            'comment'  => __('Relevé saisi par le client (lien du mail).', 'printgestion') . ($note !== '' ? ' ' . $note : ''),
        ]);
        if (!$result['ok']) {
            return ['ok' => false, 'errors' => $result['errors']];
        }
        $DB->update(self::getTable(), ['date_answered' => date('Y-m-d H:i:s')], ['id' => (int) $found['request']['id']]);
        PluginPrintgestionLogger::info('releve_client', sprintf(
            'Imprimante %1$d (%2$s) : relevé saisi par le client depuis le lien du mail (demande %3$d).',
            (int) $printer->getID(),
            (string) $printer->fields['name'],
            (int) $found['request']['id']
        ));
        return ['ok' => true, 'errors' => []];
    }

    /**
     * La page que le client voit : autonome (aucun élément de GLPI, il n'est pas connecté), lisible sur téléphone.
     *
     * @param string $state  'open' (formulaire), 'done' (merci), 'answered', 'expired', 'unknown'
     * @param array  $errors messages à corriger (formulaire rendu avec ce qui a été saisi)
     */
    public static function renderPage(string $state, ?array $found = null, string $token = '', array $errors = [], array $input = []): string {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $title = __('Relevé de votre imprimante', 'printgestion');
        $body  = '';

        if ($state === 'open' && $found !== null) {
            /** @var Printer $printer */
            $printer  = $found['printer'];
            $location = (int) $printer->fields['locations_id'] > 0 ? (string) Dropdown::getDropdownName('glpi_locations', (int) $printer->fields['locations_id']) : '';
            $slots    = PluginPrintgestionManualreading::getSlots($printer);
            $color    = !empty(array_filter($slots, static fn(array $slot) => in_array($slot['color'], ['cyan', 'magenta', 'yellow'], true)));

            $body .= "<p class='lead'>" . $esc(sprintf(__('Imprimante %s', 'printgestion'), (string) $printer->fields['name'])) . '</p>';
            $body .= "<p class='muted'>" . $esc(implode(' · ', array_filter([
                (string) $printer->fields['serial'] !== '' ? sprintf(__('N° de série %s', 'printgestion'), (string) $printer->fields['serial']) : '',
                $location,
            ]))) . '</p>';
            $body .= '<p>' . $esc(__('Le compteur de pages et le niveau des cartouches se lisent sur l\'écran de l\'imprimante (menu Informations, État ou Rapports) ou sur sa page de configuration imprimée. Remplissez ce que vous avez : tout est facultatif, mais il faut au moins une valeur.', 'printgestion')) . '</p>';
            foreach ($errors as $error) {
                $body .= "<div class='error'>" . $esc($error) . '</div>';
            }
            $value = static fn(string $group, string $key) => $esc((string) ($input[$group][$key] ?? ''));
            $body .= "<form method='post' action='clientreading.php' autocomplete='off'><input type='hidden' name='t' value='" . $esc($token) . "'>";
            $body .= '<h2>' . $esc(__('Compteurs de pages', 'printgestion')) . '</h2>';
            $body .= "<label for='c-total'>" . $esc(__('Compteur total de pages', 'printgestion')) . "</label>"
                . "<input id='c-total' type='text' inputmode='numeric' pattern='[0-9]*' maxlength='9' name='counters[total_pages]' value='" . $value('counters', 'total_pages') . "'>";
            if ($color) {
                $body .= "<label for='c-color'>" . $esc(__('Dont pages en couleur', 'printgestion')) . "</label>"
                    . "<input id='c-color' type='text' inputmode='numeric' pattern='[0-9]*' maxlength='9' name='counters[color_pages]' value='" . $value('counters', 'color_pages') . "'>";
            }
            $body .= '<h2>' . $esc(__('Niveau des consommables (en %)', 'printgestion')) . '</h2>';
            foreach ($slots as $property => $slot) {
                $id    = 'l-' . preg_replace('/[^a-z0-9]/', '', strtolower((string) $property));
                $body .= "<label for='{$id}'>" . $esc($slot['label'])
                    . ($slot['current'] !== null ? " <span class='muted'>" . $esc(sprintf(__('(dernier relevé : %d %%)', 'printgestion'), (int) $slot['current'])) . '</span>' : '') . '</label>'
                    . "<input id='{$id}' type='text' inputmode='numeric' pattern='[0-9]*' maxlength='3' name='levels[" . $esc($property) . "]' value='" . $value('levels', (string) $property) . "' placeholder='0 – 100'>";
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
            . '.muted{color:#6b7280;font-weight:400}p{margin:0 0 12px}label{display:block;margin:12px 0 4px;font-weight:600}'
            . 'input[type=text],textarea{width:100%;box-sizing:border-box;padding:10px;border:1px solid #d1d5db;border-radius:6px;font:inherit}'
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
