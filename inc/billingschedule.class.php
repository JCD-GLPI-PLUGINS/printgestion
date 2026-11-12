<?php
/**
 * PluginPrintgestionBillingschedule — envoi programmé des compteurs d'un client (Facturation → Envois programmés).
 *
 * Le commercial n'a plus à ouvrir GLPI pour sortir les compteurs d'un client : un envoi programmé lui adresse, tous
 * les N mois, le fichier Excel de la Facturation pour ce client — les mêmes chiffres que l'écran, plus une feuille
 * « Compteurs » (relevés de début et de fin de période). Chaque envoi porte sur les N mois entiers qui précèdent le
 * mois de l'envoi : programmé le 1er décembre tous les mois, il envoie novembre ; le 1er janvier tous les trois mois,
 * le quatrième trimestre.
 *
 * Ce qui se règle, par envoi : le client (son entité et ses sous-entités), la cadence, la date du prochain envoi, les
 * imprimantes (toutes celles du client sous contrat en cours, sauf celles décochées — une imprimante ajoutée ensuite
 * entre d'elle-même dans le rapport), les destinataires (utilisateurs GLPI et adresses libres), actif ou non.
 *
 * Le mail est une notification native (« Print Gestion - Compteurs programmés », gabarit et état réglables dans
 * Configuration → Notifications) ; le fichier est un Document natif rattaché à l'envoi, remplacé à chaque période.
 * La tâche automatique PrintgestionBillingReports passe une fois par jour ; un envoi en échec (serveur de messagerie)
 * garde sa date et repart au passage suivant.
 */

use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBillingschedule extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_billing';

    /** Cadences proposées, en mois. */
    const MONTHS = [1, 2, 3, 6, 12];

    /** Marque des documents créés par l'envoi : seuls ceux-là sont remplacés à l'envoi suivant. */
    const DOCUMENT_COMMENT = 'Print Gestion - compteurs programmés';

    /** Imprimantes détaillées dans le corps du mail ; au-delà, « … et N autres » (tout est dans le fichier). */
    const MAIL_LIST_MAX = 30;

    /**
     * Critères du rapport : les imprimantes liées à un contrat en cours, y compris celles sans compteur ou sans page
     * sur la période — une ligne à zéro dit au commercial qu'un relevé manque, son absence ne dirait rien.
     */
    const FILTERS = ['contract' => true, 'counter' => false, 'activity' => false];

    static function getTypeName($nb = 0) {
        return _n('Envoi programmé des compteurs', 'Envois programmés des compteurs', $nb, 'printgestion');
    }

    static function getIcon() {
        return 'ti ti-mail-forward';
    }

    /** Créer, modifier, supprimer, envoyer : le droit de l'export Excel (Coût à la page, Créer). */
    public static function canManage(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('cout') && Session::haveRight(self::$rightname, CREATE);
    }

    public static function getPageURL(array $params = []): string {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/billingschedule.php' . ($params !== [] ? '?' . http_build_query($params) : '');
    }

    // ── Règles sans base de données (testées seules : .github/ci/test_schedule.php) ──────────────

    /** Cadence valide, sinon un mois. */
    public static function normalizeMonths($months): int {
        return in_array((int) $months, self::MONTHS, true) ? (int) $months : 1;
    }

    /** « Tous les mois », « Tous les 3 mois (trimestre) »… */
    public static function cadenceLabel(int $months): string {
        return match ($months) {
            1       => __('Tous les mois', 'printgestion'),
            3       => __('Tous les 3 mois (trimestre)', 'printgestion'),
            12      => __('Tous les ans', 'printgestion'),
            default => sprintf(__('Tous les %d mois', 'printgestion'), $months),
        };
    }

    /**
     * Période d'un envoi fait à la date donnée : les N mois entiers qui précèdent le mois de cette date.
     * Le 1er (ou le 15) décembre 2026, un mois : du 01/11/2026 au 30/11/2026 ; trois mois : du 01/09 au 30/11.
     *
     * @return array ['start' => Y-m-d, 'end' => Y-m-d]
     */
    public static function periodFor(int $months, string $reference): array {
        $months = self::normalizeMonths($months);
        $first  = (new DateTimeImmutable($reference))->modify('first day of this month')->setTime(0, 0);
        return [
            'start' => $first->modify('-' . $months . ' months')->format('Y-m-d'),
            'end'   => $first->modify('-1 day')->format('Y-m-d'),
        ];
    }

    /** Clé de trimestre (« q2026-4 ») si la période est exactement un trimestre civil, sinon « custom ». */
    public static function periodKey(string $start, string $end): string {
        $s = new DateTimeImmutable($start);
        $e = new DateTimeImmutable($end);
        $aligned = (int) $s->format('j') === 1 && ((int) $s->format('n') - 1) % 3 === 0
            && $s->modify('+3 months')->modify('-1 day')->format('Y-m-d') === $e->format('Y-m-d');
        return $aligned ? PluginPrintgestionPeriod::quarterKey((int) $s->format('Y'), (int) ceil((int) $s->format('n') / 3)) : 'custom';
    }

    /**
     * Date de l'envoi suivant : la date prévue avancée de N mois autant de fois qu'il faut pour dépasser aujourd'hui
     * (un envoi resté en attente plusieurs périodes ne part qu'une fois, pour la dernière période entière). Le jour
     * du mois est gardé, ramené au dernier jour quand le mois est plus court.
     */
    public static function nextDate(string $date_next, int $months, string $today): string {
        $months = self::normalizeMonths($months);
        $date   = new DateTimeImmutable($date_next);
        $day    = (int) $date->format('j');
        $guard  = 0;
        do {
            $target = $date->modify('first day of this month')->modify('+' . $months . ' months');
            $date   = $target->setDate((int) $target->format('Y'), (int) $target->format('n'), min($day, (int) $target->format('t')));
        } while ($date->format('Y-m-d') <= $today && ++$guard < 600);
        return $date->format('Y-m-d');
    }

    /**
     * Adresses saisies à la main, séparées par des virgules, des points-virgules, des espaces ou des retours à la
     * ligne : valides (une fois chacune) et refusées.
     *
     * @return array ['valid' => string[], 'invalid' => string[]]
     */
    public static function parseEmails(string $raw): array {
        $out = ['valid' => [], 'invalid' => []];
        foreach (preg_split('/[\s,;]+/u', trim($raw)) ?: [] as $email) {
            if ($email === '') {
                continue;
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && mb_strlen($email) <= 200) {
                // Une même adresse écrite deux fois (casse différente) : la première forme saisie est gardée.
                $out['valid'][strtolower($email)] ??= $email;
            } else {
                $out['invalid'][] = $email;
            }
        }
        $out['valid'] = array_values($out['valid']);
        return $out;
    }

    /** Liste d'identifiants gardée en texte (imprimantes décochées, utilisateurs) : entiers positifs, une fois chacun. */
    public static function parseIds($raw): array {
        $list = is_array($raw) ? $raw : (preg_split('/[,;\s]+/', (string) $raw) ?: []);
        return array_values(array_unique(array_filter(array_map('intval', $list), static fn(int $id) => $id > 0)));
    }

    /** Nom de fichier du rapport : « Compteurs_MAIRIEEXEMPLE_2026-10-01_2026-10-31.xlsx ». */
    public static function buildFilename(string $client, string $start, string $end): string {
        // Sans accent (extension intl, exigée par le plugin), puis tout ce qui n'est ni lettre ni chiffre en tiret.
        $plain = function_exists('transliterator_transliterate') ? transliterator_transliterate('Any-Latin; Latin-ASCII', $client) : $client;
        $slug  = (string) preg_replace('/[^A-Za-z0-9]+/', '-', is_string($plain) ? $plain : $client);
        $slug = trim(substr($slug, 0, 40), '-');
        return 'Compteurs_' . ($slug !== '' ? $slug : 'client') . '_' . $start . '_' . $end . '.xlsx';
    }

    // ── Lecture ────────────────────────────────────────────────────────────────

    /** Entités du client d'un envoi : la sienne et ses sous-entités. */
    public static function entitiesOf(int $entities_id): array {
        return array_values(array_map('intval', getSonsOf('glpi_entities', $entities_id)));
    }

    /**
     * Imprimantes du client proposées à la coche : celles liées à un contrat en cours (la règle de l'écran
     * Facturation), avec leur site ; et le nombre de celles qui n'en ont pas, pour le dire.
     *
     * @return array ['printers' => [id => ['name', 'serial', 'entity', 'contract']], 'without_contract' => int]
     */
    public static function printersOf(int $entities_id): array {
        global $DB;

        $out   = ['printers' => [], 'without_contract' => 0];
        $found = [];
        foreach ($DB->request([
            'SELECT'    => ['p.id', 'p.name', 'p.serial', 'e.completename AS entity'],
            'FROM'      => 'glpi_printers AS p',
            'LEFT JOIN' => ['glpi_entities AS e' => ['ON' => ['p' => 'entities_id', 'e' => 'id']]],
            'WHERE'     => ['p.is_deleted' => 0, 'p.is_template' => 0, 'p.entities_id' => self::entitiesOf($entities_id)],
            'ORDER'     => ['e.completename', 'p.name'],
        ]) as $row) {
            $found[(int) $row['id']] = $row;
        }
        if ($found === []) {
            return $out;
        }
        PluginPrintgestionContractrate::preloadLinkedContracts(array_keys($found));
        try {
            foreach ($found as $id => $row) {
                $contracts_id = PluginPrintgestionContractrate::getContractIdForPrinter($id);
                if ($contracts_id <= 0) {
                    $out['without_contract']++;
                    continue;
                }
                $out['printers'][$id] = [
                    'name'     => (string) $row['name'],
                    'serial'   => (string) ($row['serial'] ?? ''),
                    'entity'   => (string) ($row['entity'] ?? ''),
                    'contract' => (string) Dropdown::getDropdownName('glpi_contracts', $contracts_id),
                ];
            }
        } finally {
            PluginPrintgestionContractrate::clearLinkedContracts();
        }
        return $out;
    }

    /**
     * Destinataires d'un envoi : les utilisateurs GLPI choisis, à leur adresse par défaut, puis les adresses libres.
     * Une adresse libre qui est celle d'un utilisateur GLPI n'est comptée qu'une fois.
     */
    public static function recipientsOf(array $fields): array {
        $recipients = PluginPrintgestionAlert::resolveUsers(self::parseIds($fields['users'] ?? ''));
        $known      = array_flip(array_map(static fn(array $user) => strtolower((string) $user['email']), $recipients));
        foreach (self::parseEmails((string) ($fields['emails'] ?? ''))['valid'] as $email) {
            if (!isset($known[strtolower($email)])) {
                $recipients[] = ['email' => $email, 'name' => '', 'language' => '', 'usertype' => NotificationTarget::EXTERNAL_USER];
            }
        }
        return $recipients;
    }

    /**
     * GLPI ne joint un document qu'aux destinataires qui sont des utilisateurs GLPI, sauf si « joindre les documents
     * aux notifications pour les anonymes » est activé : les adresses libres qui recevraient le mail sans le fichier.
     */
    public static function addressesWithoutAttachment(array $fields): array {
        global $CFG_GLPI;

        if (!empty($CFG_GLPI['attach_documents_to_notifications_for_anonymous'])) {
            return [];
        }
        $out = [];
        foreach (self::parseEmails((string) ($fields['emails'] ?? ''))['valid'] as $email) {
            if (!(new User())->getFromDBbyEmail($email)) {
                $out[] = $email;
            }
        }
        return $out;
    }

    // ── Enregistrement ─────────────────────────────────────────────────────────

    /**
     * Crée ou modifie un envoi programmé, après contrôle : client du périmètre de l'utilisateur, cadence connue, date
     * à venir, au moins un destinataire et une imprimante.
     *
     * @param array $input entities_id, months, date_next, users (ids), emails (texte), printers (ids cochés),
     *                     printers_listed (ids proposés), is_active
     * @return array ['ok' => bool, 'id' => int, 'errors' => string[], 'warnings' => string[]]
     */
    public static function saveFromForm(array $input, int $id = 0): array {
        global $DB;

        $errors   = [];
        $warnings = [];
        $schedule = new self();
        if ($id > 0 && !$schedule->getFromDB($id)) {
            return ['ok' => false, 'id' => 0, 'errors' => [__('Envoi programmé introuvable.', 'printgestion')], 'warnings' => []];
        }
        $entities_id = $id > 0 ? (int) $schedule->fields['entities_id'] : (int) ($input['entities_id'] ?? -1);
        if ($entities_id < 0 || !Session::haveAccessToEntity($entities_id) || !(new Entity())->getFromDB($entities_id)) {
            return ['ok' => false, 'id' => 0, 'errors' => [__('Client hors de votre périmètre.', 'printgestion')], 'warnings' => []];
        }
        $months = (int) ($input['months'] ?? 0);
        if (!in_array($months, self::MONTHS, true)) {
            $errors[] = __('Cadence inconnue.', 'printgestion');
        }
        $date_next = (string) ($input['date_next'] ?? '');
        $valid     = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date_next) === 1 && checkdate((int) substr($date_next, 5, 2), (int) substr($date_next, 8, 2), (int) substr($date_next, 0, 4));
        if (!$valid) {
            $errors[] = __('Date du prochain envoi : une date valide.', 'printgestion');
        } elseif ($date_next < date('Y-m-d') && ($id <= 0 || $date_next !== (string) $schedule->fields['date_next'])) {
            $errors[] = __('Date du prochain envoi : aujourd\'hui ou plus tard.', 'printgestion');
        }

        $users  = self::parseIds($input['users'] ?? []);
        $emails = self::parseEmails((string) ($input['emails'] ?? ''));
        foreach ($emails['invalid'] as $bad) {
            $errors[] = sprintf(__('Adresse refusée : %s.', 'printgestion'), $bad);
        }
        $fields = ['users' => implode(',', $users), 'emails' => implode(', ', $emails['valid'])];
        if (self::recipientsOf($fields) === []) {
            $errors[] = __('Aucun destinataire : choisir au moins un utilisateur ayant une adresse de messagerie, ou saisir une adresse.', 'printgestion');
        }

        // Décochées = proposées − cochées, parmi les imprimantes du client seulement : rien de ce qui vient du
        // formulaire n'entre sans appartenir à ce client.
        $offered  = array_keys(self::printersOf($entities_id)['printers']);
        $listed   = array_intersect(self::parseIds($input['printers_listed'] ?? ''), $offered);
        $checked  = array_intersect(self::parseIds($input['printers'] ?? []), $offered);
        $excluded = array_values(array_diff($listed, $checked));
        if ($offered !== [] && array_diff($offered, $excluded) === []) {
            $errors[] = __('Aucune imprimante cochée : le rapport serait vide.', 'printgestion');
        }
        if ($offered === []) {
            $warnings[] = __('Ce client n\'a aucune imprimante liée à un contrat en cours : rien ne partira tant qu\'il n\'y en a pas.', 'printgestion');
        }
        if ($errors !== []) {
            return ['ok' => false, 'id' => $id, 'errors' => $errors, 'warnings' => $warnings];
        }

        $now = date('Y-m-d H:i:s');
        $row = [
            'entities_id'       => $entities_id,
            'is_recursive'      => 1,
            'months'            => $months,
            'printers_excluded' => implode(',', $excluded),
            'users'             => $fields['users'],
            'emails'            => $fields['emails'],
            'is_active'         => empty($input['is_active']) ? 0 : 1,
            'date_next'         => $date_next,
            'date_mod'          => $now,
        ];
        if ($id > 0) {
            $DB->update(self::getTable(), $row, ['id' => $id]);
        } else {
            $DB->insert(self::getTable(), $row + ['users_id' => (int) Session::getLoginUserID(), 'date_creation' => $now]);
            $id = (int) $DB->insertId();
        }
        $without = self::addressesWithoutAttachment($fields);
        if ($without !== []) {
            $warnings[] = sprintf(
                __('%s : cette adresse n\'est pas celle d\'un utilisateur GLPI. GLPI ne lui joindra le fichier Excel que si « Joindre les documents aux notifications pour les utilisateurs anonymes » est activé (Configuration → Notifications → Configuration des notifications) ; sinon, la choisir parmi les utilisateurs.', 'printgestion'),
                implode(', ', $without)
            );
        }
        PluginPrintgestionLogger::info('compteurs', sprintf(
            'Envoi programmé #%1$d enregistré par %2$s : entité %3$d, tous les %4$d mois, prochain envoi le %5$s, %6$d imprimante(s) décochée(s), %7$s.',
            $id,
            getUserName((int) Session::getLoginUserID()),
            $entities_id,
            $months,
            $date_next,
            count($excluded),
            $row['is_active'] ? 'actif' : 'en pause'
        ));
        return ['ok' => true, 'id' => $id, 'errors' => [], 'warnings' => $warnings];
    }

    /** Supprime un envoi programmé et le dernier fichier qu'il a produit. */
    public static function remove(int $id): bool {
        global $DB;

        $schedule = new self();
        if (!$schedule->getFromDB($id) || !Session::haveAccessToEntity((int) $schedule->fields['entities_id'])) {
            return false;
        }
        self::dropDocuments($id);
        $DB->delete(self::getTable(), ['id' => $id]);
        PluginPrintgestionLogger::info('compteurs', sprintf('Envoi programmé #%1$d supprimé par %2$s.', $id, getUserName((int) Session::getLoginUserID())));
        return true;
    }

    // ── Envoi ──────────────────────────────────────────────────────────────────

    /**
     * Retire les fichiers des périodes précédentes : la notification joint tous les documents rattachés à l'envoi,
     * il n'en reste donc qu'un, celui de la période. Un document créé par l'envoi et rattaché à lui seul est supprimé ;
     * tout autre document (rattaché à la main) est seulement détaché.
     */
    private static function dropDocuments(int $id): void {
        global $DB;

        foreach ($DB->request([
            'SELECT'    => ['di.id', 'di.documents_id', 'd.comment'],
            'FROM'      => 'glpi_documents_items AS di',
            'LEFT JOIN' => ['glpi_documents AS d' => ['ON' => ['d' => 'id', 'di' => 'documents_id']]],
            'WHERE'     => ['di.itemtype' => self::class, 'di.items_id' => $id],
        ]) as $row) {
            $documents_id = (int) $row['documents_id'];
            if ((string) $row['comment'] === self::DOCUMENT_COMMENT
                && countElementsInTable('glpi_documents_items', ['documents_id' => $documents_id]) === 1) {
                (new Document())->delete(['id' => $documents_id], true);
            } else {
                (new Document_Item())->delete(['id' => (int) $row['id']], true);
            }
        }
    }

    /** Écrit le classeur, l'archive en Document natif dans l'entité du client et le rattache à l'envoi. */
    private static function attachWorkbook(self $schedule, \PhpOffice\PhpSpreadsheet\Spreadsheet $spreadsheet, string $filename): int {
        if (!Document::isValidDoc($filename)) {
            throw new RuntimeException(__('le type de document .xlsx n\'est pas autorisé dans GLPI (Configuration → Intitulés → Types de document)', 'printgestion'));
        }
        $prefix  = bin2hex(random_bytes(8)) . '_';
        $tmpname = $prefix . $filename;
        (new Xlsx($spreadsheet))->save(GLPI_TMP_DIR . '/' . $tmpname);

        $document     = new Document();
        $documents_id = (int) $document->add([
            'name'                    => $filename,
            'entities_id'             => (int) $schedule->fields['entities_id'],
            'is_recursive'            => 0,
            'comment'                 => self::DOCUMENT_COMMENT,
            '_filename'               => [$tmpname],
            '_prefix_filename'        => [$prefix],
            '_only_if_upload_succeed' => 1,
        ]);
        if ($documents_id <= 0) {
            @unlink(GLPI_TMP_DIR . '/' . $tmpname);
            throw new RuntimeException(__('fichier Excel non archivé par GLPI', 'printgestion'));
        }
        PluginPrintgestionNotify::ensureDocumentLink($schedule, $documents_id);
        return $documents_id;
    }

    /**
     * Envoie le rapport d'un envoi programmé pour la période qui précède la date de référence.
     *
     * @param bool $manual « Envoyer maintenant » : même rapport, la date du prochain envoi ne bouge pas
     * @return array ['ok' => bool, 'sent' => int, 'message' => string, 'period' => string]
     */
    public static function send(int $id, ?string $today = null, bool $manual = false): array {
        global $DB;

        $today    = $today ?? date('Y-m-d');
        $schedule = new self();
        if (!$schedule->getFromDB($id)) {
            return ['ok' => false, 'sent' => 0, 'message' => __('Envoi programmé introuvable.', 'printgestion'), 'period' => ''];
        }
        $fields = $schedule->fields;
        $months = self::normalizeMonths($fields['months']);
        $entity = new Entity();
        if (!$entity->getFromDB((int) $fields['entities_id'])) {
            // Le client n'existe plus : l'envoi n'a plus d'objet.
            self::dropDocuments($id);
            $DB->delete(self::getTable(), ['id' => $id]);
            PluginPrintgestionLogger::warning('compteurs', sprintf('Envoi programmé #%1$d supprimé : son entité %2$d n\'existe plus.', $id, (int) $fields['entities_id']));
            return ['ok' => false, 'sent' => 0, 'message' => __('Client supprimé : envoi programmé retiré.', 'printgestion'), 'period' => ''];
        }
        $client = (string) $entity->fields['completename'];
        $period = self::periodFor($months, $today);
        $label  = PluginPrintgestionPeriod::exportLabel(self::periodKey($period['start'], $period['end']), $period['start'], $period['end']);
        $done   = static function (bool $ok, int $sent, string $message, bool $advance) use ($DB, $id, $fields, $months, $today, $manual, $label): array {
            $update = ['last_result' => mb_substr($message, 0, 250), 'date_last' => date('Y-m-d H:i:s')];
            if ($advance && !$manual) {
                $update['date_next'] = self::nextDate((string) $fields['date_next'], $months, $today);
            }
            $DB->update(self::getTable(), $update, ['id' => $id]);
            return ['ok' => $ok, 'sent' => $sent, 'message' => $message, 'period' => $label];
        };

        $recipients = self::recipientsOf($fields);
        if ($recipients === []) {
            return $done(false, 0, __('Non envoyé : aucun destinataire n\'a d\'adresse de messagerie.', 'printgestion'), false);
        }
        $excluded = array_flip(self::parseIds($fields['printers_excluded'] ?? ''));
        $rows     = array_values(array_filter(
            PluginPrintgestionBilling::computeForPeriod($period['start'], $period['end'], null, self::FILTERS, self::entitiesOf((int) $fields['entities_id'])),
            static fn(array $row) => !isset($excluded[(int) $row['printers_id']])
        ));
        if ($rows === []) {
            // Rien à compter (plus de contrat en cours, tout décoché) : pas de mail vide, la période est passée.
            return $done(true, 0, sprintf(__('Rien envoyé : aucune imprimante sous contrat à compter (%s).', 'printgestion'), $label), true);
        }

        try {
            $spreadsheet = PluginPrintgestionBillingexport::build($rows, 'printer', $label);
            PluginPrintgestionBillingexport::addCountersSheet($spreadsheet, $rows, $label);
            self::dropDocuments($id);
            self::attachWorkbook($schedule, $spreadsheet, self::buildFilename((string) $entity->fields['name'], $period['start'], $period['end']));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('compteurs', sprintf('Envoi programmé #%d : fichier Excel non préparé.', $id), $e);
            return $done(false, 0, sprintf(__('Non envoyé : %s.', 'printgestion'), $e instanceof RuntimeException ? $e->getMessage() : __('fichier Excel non préparé (détail dans le journal printgestion)', 'printgestion')), false);
        }

        $result = PluginPrintgestionNotify::raise($schedule, 'billing_report', [
            'recipients' => $recipients,
            'rows'       => $rows,
            'period'     => PluginPrintgestionPeriod::describe($period['start'], $period['end']),
            'client'     => $client,
        ]);
        if (!$result['ok']) {
            PluginPrintgestionLogger::warning('compteurs', sprintf('Envoi programmé #%1$d (%2$s, %3$s) non parti : %4$s.', $id, $client, $label, $result['error']));
            return $done(false, 0, sprintf(__('Non envoyé : %s.', 'printgestion'), $result['error']), false);
        }
        PluginPrintgestionLogger::info('compteurs', sprintf(
            'Envoi programmé #%1$d : compteurs de %2$s (%3$s, %4$d imprimante(s)) envoyés à %5$d destinataire(s)%6$s.',
            $id,
            $client,
            $label,
            count($rows),
            $result['sent'],
            $manual ? ' — envoi à la demande' : ''
        ));
        return $done(true, (int) $result['sent'], sprintf(
            __('Envoyé à %1$d destinataire(s) : %2$d imprimante(s), %3$s.', 'printgestion'),
            $result['sent'],
            count($rows),
            $label
        ), true);
    }

    // ── Tâche automatique ──────────────────────────────────────────────────────

    static function cronInfo($name) {
        if ($name === 'PrintgestionBillingReports') {
            return ['description' => __('Print Gestion - Envois programmés des compteurs (Facturation)', 'printgestion')];
        }
        return [];
    }

    /** Une fois par jour : les envois actifs dont la date est atteinte. Un envoi en échec garde sa date. */
    static function cronPrintgestionBillingReports(?CronTask $task = null) {
        global $DB;

        if (!PluginPrintgestionConfig::isFeatureEnabled('cout') || !$DB->tableExists(self::getTable())) {
            return 0;
        }
        $today  = date('Y-m-d');
        $sent   = 0;
        $failed = 0;
        $due    = iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['is_active' => 1, 'date_next' => ['<=', $today]],
            'ORDER'  => ['id'],
        ]), false);
        foreach ($due as $row) {
            try {
                $result = self::send((int) $row['id'], $today);
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('compteurs', sprintf('Envoi programmé #%d interrompu.', (int) $row['id']), $e);
                $result = ['ok' => false, 'sent' => 0];
            }
            if (!$result['ok']) {
                $failed++;
            } elseif ($result['sent'] > 0) {
                $sent++;
            }
        }
        if ($task !== null && $due !== []) {
            $task->addVolume($sent);
            $task->log(sprintf('Envois programmés à faire : %d — partis : %d — en échec (repris au prochain passage) : %d', count($due), $sent, $failed));
        }
        return $sent > 0 ? 1 : 0;
    }

    // ── Écran ──────────────────────────────────────────────────────────────────

    /** Envois programmés des clients du périmètre de l'utilisateur, par client. */
    public static function listForSession(): array {
        global $DB;

        if (!$DB->tableExists(self::getTable())) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['s.*', 'e.completename AS client'],
            'FROM'      => self::getTable() . ' AS s',
            'LEFT JOIN' => ['glpi_entities AS e' => ['ON' => ['s' => 'entities_id', 'e' => 'id']]],
            'WHERE'     => getEntitiesRestrictCriteria('s', 'entities_id', '', false),
            'ORDER'     => ['e.completename', 's.id'],
        ]) as $row) {
            $out[] = $row;
        }
        return $out;
    }

    /** Nombre d'envois actifs visibles : le compteur du bouton de l'écran Facturation. */
    public static function countActive(): int {
        return count(array_filter(self::listForSession(), static fn(array $row) => (int) $row['is_active'] === 1));
    }

    /** L'écran : la liste des envois, puis le formulaire (nouvel envoi, ou celui qu'on modifie). */
    public static function showPage(array $get): void {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $manage = self::canManage();
        $rows   = self::listForSession();

        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='" . self::getIcon() . " me-2'></i>"
            . $esc(__('Envois programmés des compteurs', 'printgestion')) . "</h3></div>";
        echo "<div class='card-body'><p class='text-muted mb-3'>" . $esc(__('Chaque envoi adresse à ses destinataires, à date fixe, le fichier Excel des compteurs d\'un client : les mêmes chiffres que cet écran, plus une feuille « Compteurs » (relevés de début et de fin de période). Il porte sur les mois entiers qui précèdent le mois de l\'envoi.', 'printgestion')) . "</p>";
        if ($rows === []) {
            echo "<div class='alert alert-info mb-0'>" . $esc(__('Aucun envoi programmé pour le moment.', 'printgestion')) . "</div>";
        } else {
            echo "<div class='table-responsive'><table class='table table-hover align-middle mb-0'><thead><tr>";
            foreach ([__('Client', 'printgestion'), __('Destinataires', 'printgestion'), __('Prochain envoi', 'printgestion'), __('Dernier envoi', 'printgestion'), ''] as $head) {
                echo '<th>' . $esc($head) . '</th>';
            }
            echo "</tr></thead><tbody>";
            foreach ($rows as $row) {
                $id         = (int) $row['id'];
                $months     = self::normalizeMonths($row['months']);
                $offered    = array_keys(self::printersOf((int) $row['entities_id'])['printers']);
                $kept       = count(array_diff($offered, self::parseIds($row['printers_excluded'] ?? '')));
                $recipients = array_map(static fn(array $r) => (string) ($r['name'] !== '' ? $r['name'] : $r['email']), self::recipientsOf($row));
                $period     = self::periodFor($months, (string) $row['date_next']);
                // Cinq colonnes : la cadence, le nombre d'imprimantes et l'état tiennent sous le nom du client.
                $state = (int) $row['is_active'] === 1
                    ? "<span class='badge bg-success-lt'>" . $esc(__('Actif', 'printgestion')) . '</span>'
                    : "<span class='badge bg-secondary-lt'>" . $esc(__('En pause', 'printgestion')) . '</span>';
                echo "<tr><td><strong>" . $esc($row['client'] ?? '') . "</strong><div class='text-muted small'>"
                    . $esc(self::cadenceLabel($months) . ' · ' . sprintf(_n('%1$d imprimante sur %2$d', '%1$d imprimantes sur %2$d', $kept, 'printgestion'), $kept, count($offered)))
                    . ' ' . $state . '</div></td>';
                echo '<td>' . ($recipients === [] ? "<span class='text-danger'>" . $esc(__('aucun', 'printgestion')) . '</span>' : $esc(implode(', ', $recipients))) . '</td>';
                echo "<td class='text-nowrap'>" . $esc(Html::convDate((string) $row['date_next'])) . "<div class='text-muted small'>" . $esc(PluginPrintgestionPeriod::describe($period['start'], $period['end'])) . '</div></td>';
                echo '<td>' . ($row['date_last'] ? $esc(Html::convDateTime((string) $row['date_last'])) . "<div class='text-muted small'>" . $esc((string) $row['last_result']) . '</div>' : "<span class='text-muted'>" . $esc(__('jamais', 'printgestion')) . '</span>') . '</td>';
                echo "<td class='text-end text-nowrap'>";
                if ($manage) {
                    echo "<a class='btn btn-sm btn-outline-secondary me-1' href='" . $esc(self::getPageURL(['id' => $id])) . "'><i class='ti ti-pencil me-1'></i>" . $esc(__('Modifier', 'printgestion')) . '</a>';
                    echo "<form method='post' action='" . $esc(self::getPageURL()) . "' class='d-inline'>"
                        . "<input type='hidden' name='id' value='{$id}'>"
                        . "<button type='submit' name='send_now' value='1' class='btn btn-sm btn-outline-primary me-1' title='"
                        . $esc(__('Envoie tout de suite le rapport de la dernière période entière, sans changer la date du prochain envoi', 'printgestion')) . "'>"
                        . "<i class='ti ti-send me-1'></i>" . $esc(__('Envoyer maintenant', 'printgestion')) . '</button>';
                    Html::closeForm();
                    echo "<form method='post' action='" . $esc(self::getPageURL()) . "' class='d-inline' onsubmit=\"return confirm('"
                        . $esc(__('Supprimer cet envoi programmé ?', 'printgestion')) . "');\">"
                        . "<input type='hidden' name='id' value='{$id}'>"
                        . "<button type='submit' name='delete' value='1' class='btn btn-sm btn-outline-danger'><i class='ti ti-trash me-1'></i>"
                        . $esc(__('Supprimer', 'printgestion')) . '</button>';
                    Html::closeForm();
                }
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div></div>';

        if (!$manage) {
            return;
        }
        $id          = (int) ($get['id'] ?? 0);
        $entities_id = isset($get['entities_id']) && $get['entities_id'] !== '' ? (int) $get['entities_id'] : -1;
        $schedule    = new self();
        if ($id > 0 && $schedule->getFromDB($id) && Session::haveAccessToEntity((int) $schedule->fields['entities_id'])) {
            self::showScheduleForm($schedule->fields);
        } elseif ($entities_id >= 0 && Session::haveAccessToEntity($entities_id) && (new Entity())->getFromDB($entities_id)) {
            self::showScheduleForm([
                'id'                => 0,
                'entities_id'       => $entities_id,
                'months'            => 1,
                'printers_excluded' => '',
                'users'             => '',
                'emails'            => '',
                'is_active'         => 1,
                'date_next'         => (new DateTimeImmutable('first day of next month'))->format('Y-m-d'),
            ]);
        } else {
            // Premier pas : le client. Ses imprimantes s'affichent ensuite, à cocher.
            echo "<form method='get' action='" . $esc(self::getPageURL()) . "' class='card mb-3'><div class='card-header'><h3 class='card-title'>"
                . "<i class='ti ti-plus me-2'></i>" . $esc(__('Nouvel envoi programmé', 'printgestion')) . "</h3></div><div class='card-body'>";
            echo "<div class='row g-3 align-items-end'><div class='col-md-5'><label class='form-label mb-1'>" . $esc(__('Client', 'printgestion')) . '</label>';
            Entity::dropdown(['name' => 'entities_id', 'value' => -1, 'display_emptychoice' => true, 'width' => '100%']);
            echo "</div><div class='col-md-4'><button type='submit' class='btn btn-primary'><i class='ti ti-arrow-right me-1'></i>"
                . $esc(__('Choisir ses imprimantes', 'printgestion')) . '</button></div></div></div></form>';
        }
    }

    /** Formulaire d'un envoi : cadence, date, destinataires, imprimantes à cocher. */
    private static function showScheduleForm(array $fields): void {
        $esc         = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id          = (int) $fields['id'];
        $entities_id = (int) $fields['entities_id'];
        $months      = self::normalizeMonths($fields['months']);
        $offer       = self::printersOf($entities_id);
        $excluded    = array_flip(self::parseIds($fields['printers_excluded'] ?? ''));
        $client      = (string) Dropdown::getDropdownName('glpi_entities', $entities_id);

        echo "<form method='post' action='" . $esc(self::getPageURL()) . "' class='card mb-3' id='pg-schedule-form'>";
        echo "<div class='card-header'><h3 class='card-title'><i class='ti ti-" . ($id > 0 ? 'pencil' : 'plus') . " me-2'></i>"
            . $esc(sprintf($id > 0 ? __('Envoi programmé de %s', 'printgestion') : __('Nouvel envoi programmé pour %s', 'printgestion'), $client)) . "</h3></div>";
        echo "<div class='card-body'>";
        echo "<input type='hidden' name='id' value='{$id}'><input type='hidden' name='entities_id' value='{$entities_id}'>";

        echo "<div class='row g-3'>";
        echo "<div class='col-md-3'><label class='form-label mb-1'>" . $esc(__('Cadence', 'printgestion')) . '</label>';
        Dropdown::showFromArray('months', array_combine(self::MONTHS, array_map([self::class, 'cadenceLabel'], self::MONTHS)), ['value' => $months, 'width' => '100%']);
        echo '</div>';
        echo "<div class='col-md-3'><label class='form-label mb-1' for='pg-schedule-date'>" . $esc(__('Prochain envoi', 'printgestion')) . '</label>'
            . "<input type='date' class='form-control' id='pg-schedule-date' name='date_next' value='" . $esc($fields['date_next']) . "' required></div>";
        echo "<div class='col-md-6'><label class='form-label mb-1'>" . $esc(__('Période de ce prochain envoi', 'printgestion')) . '</label>'
            . "<div class='form-control-plaintext fw-bold' id='pg-schedule-period'></div>"
            . "<small class='text-muted'>" . $esc(__('Les mois entiers qui précèdent le mois de l\'envoi. Pour des trimestres civils : le 1er janvier, avril, juillet ou octobre, tous les 3 mois.', 'printgestion')) . '</small></div>';

        echo "<div class='col-md-6'><label class='form-label mb-1'>" . $esc(__('Destinataires : utilisateurs GLPI', 'printgestion')) . '</label>';
        User::dropdown([
            'name'                => 'users',
            'value'               => self::parseIds($fields['users'] ?? ''),
            'multiple'            => true,
            'right'               => 'all',
            'display_emptychoice' => false,
            'width'               => '100%',
        ]);
        echo "<small class='text-muted d-block mt-1'>" . $esc(__('Le commercial du client, et qui d\'autre doit recevoir le fichier. Leur adresse par défaut est utilisée.', 'printgestion')) . '</small></div>';
        echo "<div class='col-md-6'><label class='form-label mb-1' for='pg-schedule-emails'>" . $esc(__('Autres adresses (facultatif)', 'printgestion')) . '</label>'
            . "<input type='text' class='form-control' id='pg-schedule-emails' name='emails' value='" . $esc($fields['emails'] ?? '') . "' placeholder='prenom.nom@exemple.fr, …'>"
            . "<small class='text-muted d-block mt-1'>" . $esc(__('Séparées par des virgules. Une adresse qui n\'est pas celle d\'un utilisateur GLPI ne reçoit le fichier joint que si GLPI l\'autorise (message à l\'enregistrement).', 'printgestion')) . '</small></div>';

        echo "<div class='col-12'><div class='form-check form-switch'><input type='hidden' name='is_active' value='0'>"
            . "<input type='checkbox' class='form-check-input' id='pg-schedule-active' name='is_active' value='1'" . (!empty($fields['is_active']) ? ' checked' : '') . '>'
            . "<label class='form-check-label' for='pg-schedule-active'>" . $esc(__('Envoi actif (décoché : en pause, rien ne part)', 'printgestion')) . '</label></div></div>';
        echo '</div>';

        echo "<h4 class='mt-4 mb-2'>" . $esc(__('Imprimantes du rapport', 'printgestion')) . '</h4>';
        if ($offer['printers'] === []) {
            echo "<div class='alert alert-warning'>" . $esc(__('Ce client n\'a aucune imprimante liée à un contrat en cours : le rapport serait vide. L\'envoi peut être enregistré, il partira dès qu\'une imprimante sera sous contrat.', 'printgestion')) . '</div>';
        } else {
            echo "<p class='text-muted mb-2'>" . $esc(__('Toutes les imprimantes du client liées à un contrat en cours. Décocher celles qui ne doivent pas figurer dans le rapport ; une imprimante ajoutée plus tard au client y entre d\'elle-même.', 'printgestion'))
                . " <a href='#' data-pg-check='1'>" . $esc(__('Tout cocher', 'printgestion')) . "</a> · <a href='#' data-pg-check='0'>" . $esc(__('Tout décocher', 'printgestion')) . '</a></p>';
            echo "<input type='hidden' name='printers_listed' value='" . $esc(implode(',', array_keys($offer['printers']))) . "'>";
            echo "<div class='table-responsive' style='max-height:420px;overflow:auto'><table class='table table-sm table-hover align-middle mb-0'><thead><tr><th style='width:40px'></th>";
            foreach ([__('Imprimante', 'printgestion'), __('N° de série', 'printgestion'), __('Site', 'printgestion'), __('Contrat', 'printgestion')] as $head) {
                echo '<th>' . $esc($head) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($offer['printers'] as $printers_id => $printer) {
                echo "<tr><td><input type='checkbox' class='form-check-input' name='printers[]' value='" . (int) $printers_id . "' id='pg-sp-" . (int) $printers_id . "'"
                    . (isset($excluded[$printers_id]) ? '' : ' checked') . "></td>"
                    . "<td><label class='mb-0' for='pg-sp-" . (int) $printers_id . "'>" . $esc($printer['name']) . '</label></td>'
                    . '<td>' . $esc($printer['serial']) . '</td><td>' . $esc($printer['entity']) . '</td><td>' . $esc($printer['contract']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($offer['without_contract'] > 0) {
            echo "<p class='text-muted small mt-2 mb-0'>" . $esc(sprintf(
                _n('%d imprimante de ce client n\'a pas de contrat en cours : elle n\'est pas dans le rapport.', '%d imprimantes de ce client n\'ont pas de contrat en cours : elles ne sont pas dans le rapport.', $offer['without_contract'], 'printgestion'),
                $offer['without_contract']
            )) . '</p>';
        }
        echo '</div>';
        echo "<div class='card-footer d-flex gap-2'><button type='submit' name='save' value='1' class='btn btn-primary'><i class='ti ti-device-floppy me-1'></i>"
            . $esc(__('Enregistrer', 'printgestion')) . "</button><a class='btn btn-outline-secondary' href='" . $esc(self::getPageURL()) . "'>" . $esc(__('Annuler', 'printgestion')) . '</a></div>';
        Html::closeForm();

        // Période du prochain envoi, recalculée quand la date ou la cadence change : la même règle que periodFor().
        echo <<<HTML
<script>
(function () {
  var form = document.getElementById('pg-schedule-form');
  if (!form) { return; }
  var dateEl = document.getElementById('pg-schedule-date');
  var out = document.getElementById('pg-schedule-period');
  function fr(d) { return ('0' + d.getDate()).slice(-2) + '/' + ('0' + (d.getMonth() + 1)).slice(-2) + '/' + d.getFullYear(); }
  function sync() {
    var months = parseInt((form.querySelector('[name=months]') || {}).value || '1', 10);
    var parts = (dateEl.value || '').split('-');
    if (parts.length !== 3) { out.textContent = '—'; return; }
    var first = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, 1);
    var start = new Date(first.getFullYear(), first.getMonth() - months, 1);
    var end = new Date(first.getFullYear(), first.getMonth(), 0);
    out.textContent = 'du ' + fr(start) + ' au ' + fr(end);
  }
  dateEl.addEventListener('change', sync);
  var monthsEl = form.querySelector('[name=months]');
  if (monthsEl) {
    monthsEl.addEventListener('change', sync);
    if (typeof jQuery !== 'undefined') { jQuery(monthsEl).on('change', sync); }
  }
  form.querySelectorAll('[data-pg-check]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      event.preventDefault();
      var on = link.getAttribute('data-pg-check') === '1';
      form.querySelectorAll('input[name="printers[]"]').forEach(function (box) { box.checked = on; });
    });
  });
  sync();
})();
</script>
HTML;
    }

    static function install(Migration $migration) {
        return true;
    }

    static function uninstall(Migration $migration) {
        $task = new CronTask();
        if ($task->getFromDBbyName(self::class, 'PrintgestionBillingReports')) {
            $task->delete(['id' => $task->getID()]);
        }
        return true;
    }
}
