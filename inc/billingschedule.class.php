<?php
/**
 * PluginPrintgestionBillingschedule — envoi programmé des compteurs d'un client (Coût à la page → Envois programmés).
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
     * (réglage « périodes rattrapées » à 0 : un envoi resté en attente plusieurs périodes ne part qu'une fois, pour la
     * dernière période entière). Le jour du mois est gardé, ramené au dernier jour quand le mois est plus court.
     *
     * @param ?int $day jour de la série (anchor_day) ; à défaut, celui de la date prévue
     */
    public static function nextDate(string $date_next, int $months, string $today, ?int $day = null): string {
        $months = self::normalizeMonths($months);
        $date   = $date_next;
        $day    = $day ?: (int) substr($date_next, 8, 2);
        $guard  = 0;
        do {
            $date = self::stepDate($date, $months, $day);
        } while ($date <= $today && ++$guard < 600);
        return $date;
    }

    /** La date prévue avancée une fois de N mois, jour du mois gardé (ramené au dernier jour d'un mois plus court). */
    public static function stepDate(string $date_next, int $months, ?int $day = null): string {
        $months = self::normalizeMonths($months);
        $date   = new DateTimeImmutable($date_next);
        $day    = $day ?? (int) $date->format('j');
        $target = $date->modify('first day of this month')->modify('+' . $months . ' months');
        return $target->setDate((int) $target->format('Y'), (int) $target->format('n'), min($day, (int) $target->format('t')))->format('Y-m-d');
    }

    /**
     * Envois en retard à rattraper, du plus ancien au plus récent : la date prévue, puis chaque échéance suivante
     * jusqu'à aujourd'hui, $max au plus (une tâche arrêtée trois mois envoie octobre, novembre et décembre, pas
     * seulement décembre). Chacune donne sa période (periodFor()).
     */
    public static function missedDates(string $date_next, int $months, string $today, int $max, ?int $day = null): array {
        $out  = [];
        $date = $date_next;
        $day  = $day ?: (int) substr($date_next, 8, 2);
        while ($date <= $today && count($out) < max(1, $max)) {
            $out[] = $date;
            // Le jour prévu (le 31) est gardé d'une échéance à l'autre, même après un mois court.
            $date  = self::stepDate($date, $months, $day);
        }
        return $out;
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

    /**
     * Ce que le champ « Destinataires » envoie : des identifiants d'utilisateurs de GLPI et des adresses tapées, mêlés.
     *
     * @return array ['users' => int[], 'emails' => ['valid' => string[], 'invalid' => string[]]]
     */
    public static function splitRecipients($values): array {
        $users = [];
        $typed = [];
        foreach ((array) $values as $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value === '') {
                continue;
            }
            if (ctype_digit($value)) {
                $users[] = (int) $value;
            } else {
                $typed[] = $value;
            }
        }
        return ['users' => self::parseIds($users), 'emails' => self::parseEmails(implode(' ', $typed))];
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
     * L'utilisateur voit-il le client ET toutes ses sous-entités ? L'envoi part avec les compteurs de toutes : un accès
     * à la seule entité parente ne suffit pas pour le créer, le modifier ou l'envoyer.
     */
    public static function canAccessClient(int $entities_id): bool {
        if ($entities_id < 0 || !Session::haveAccessToEntity($entities_id)) {
            return false;
        }
        foreach (self::entitiesOf($entities_id) as $son) {
            if (!Session::haveAccessToEntity($son)) {
                return false;
            }
        }
        return true;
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
            'SELECT'    => ['p.id', 'p.name', 'p.serial', 'p.entities_id', 'e.completename AS entity'],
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
                $contracts_id = PluginPrintgestionContractrate::getContractIdForPrinter($id, null, null, (int) $row['entities_id']);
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
     * aux notifications pour les anonymes » est activé : les adresses qui recevraient le mail sans le fichier. Un utilisateur
     * choisi dont l'adresse est aussi sur un autre compte n'y est qu'à côté d'une adresse libre : seul, send() s'en charge. Son adresse,
     * tapée en plus, n'est pas une adresse libre (recipientsOf()).
     */
    public static function addressesWithoutAttachment(array $fields): array {
        global $CFG_GLPI;

        if (!empty($CFG_GLPI['attach_documents_to_notifications_for_anonymous'])) {
            return [];
        }
        $users = array_map('strtolower', array_column(PluginPrintgestionAlert::resolveUsers(self::parseIds($fields['users'] ?? '')), 'email'));
        $free  = self::unknownToGlpi(array_values(array_filter(self::parseEmails((string) ($fields['emails'] ?? ''))['valid'],
            static fn(string $email): bool => !in_array(strtolower($email), $users, true))));
        return $free === [] ? [] : array_merge($free, self::sharedAddresses($fields));
    }

    /** Adresses que GLPI ne rattache pas à un seul utilisateur (aucun, ou plusieurs). */
    private static function unknownToGlpi(array $emails): array {
        return array_values(array_filter($emails, static fn(string $email): bool => !(new User())->getFromDBbyEmail($email)));
    }

    /** Utilisateurs choisis dont l'adresse est aussi celle d'un autre compte (compte normal et compte d'administration). */
    private static function sharedAddresses(array $fields): array {
        return self::unknownToGlpi(array_column(PluginPrintgestionAlert::resolveUsers(self::parseIds($fields['users'] ?? '')), 'email'));
    }

    // ── Enregistrement ─────────────────────────────────────────────────────────

    /**
     * Crée ou modifie un envoi programmé, après contrôle : client du périmètre de l'utilisateur, cadence connue, date
     * à venir, au moins un destinataire et une imprimante.
     *
     * @param array $input entities_id, months, date_next, recipients (identifiants et adresses mêlés), printers (ids cochés),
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
        if ($entities_id < 0 || !(new Entity())->getFromDB($entities_id) || !Session::haveAccessToEntity($entities_id)) {
            return ['ok' => false, 'id' => 0, 'errors' => [__('Client hors de votre périmètre.', 'printgestion')], 'warnings' => []];
        }
        if (!self::canAccessClient($entities_id)) {
            return ['ok' => false, 'id' => $id, 'errors' => [__('Client hors de votre périmètre : l\'envoi compte aussi ses sous-entités, qui doivent toutes être visibles pour vous (vue récursive de l\'entité).', 'printgestion')], 'warnings' => []];
        }
        $months = (int) ($input['months'] ?? 0);
        if (!in_array($months, self::MONTHS, true)) {
            $errors[] = __('Cadence inconnue.', 'printgestion');
        }
        $date_next = (string) ($input['date_next'] ?? '');
        if ($id > 0 && $date_next !== '' && $date_next === explode('|', (string) ($input['shown'] ?? ''))[0]) {
            // Date laissée telle qu'affichée : celle d'aujourd'hui reste, un envoi parti entre-temps l'a peut-être avancée.
            $date_next = (string) $schedule->fields['date_next'];
        }
        $valid     = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date_next) === 1 && checkdate((int) substr($date_next, 5, 2), (int) substr($date_next, 8, 2), (int) substr($date_next, 0, 4));
        if (!$valid) {
            $errors[] = __('Date du prochain envoi : une date valide.', 'printgestion');
        } elseif ($date_next < date('Y-m-d') && ($id <= 0 || $date_next !== (string) $schedule->fields['date_next'])) {
            $errors[] = __('Date du prochain envoi : aujourd\'hui ou plus tard.', 'printgestion');
        }

        $chosen = self::splitRecipients($input['recipients'] ?? []);
        $users  = $chosen['users'];
        $emails = $chosen['emails'];
        // Utilisateur choisi sans adresse de messagerie : il ne recevrait rien, autant le dire tout de suite.
        $known = array_map(static fn(array $user) => (int) $user['users_id'], PluginPrintgestionAlert::resolveUsers($users));
        foreach (array_diff($users, $known) as $without) {
            $warnings[] = sprintf(__('%s n\'a pas d\'adresse de messagerie dans GLPI : il ne recevra pas l\'envoi.', 'printgestion'), getUserName((int) $without));
        }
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
        // Décochée avant et plus proposée (retirée de son contrat) : elle le reste, ses derniers jours ne reviennent pas.
        $hidden   = $id > 0 ? array_diff(self::parseIds($schedule->fields['printers_excluded'] ?? ''), $offered) : [];
        $excluded = array_values(array_merge(array_diff($listed, $checked), $hidden));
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
            // Visible des seules personnes qui voient l'entité du client (pas de ses sous-entités vers le haut).
            'is_recursive'      => 0,
            'months'            => $months,
            'printers_excluded' => implode(',', $excluded),
            'users'             => $fields['users'],
            'emails'            => $fields['emails'],
            'is_active'         => empty($input['is_active']) ? 0 : 1,
            'date_next'         => $date_next,
            'date_mod'          => $now,
        ];
        if ($DB->fieldExists(self::getTable(), 'anchor_day')) {
            // Jour choisi pour la série : gardé après un mois plus court (le 31 redevient le 31 en mars). Un envoi
            // modifié sans toucher à sa date garde le sien (enregistré le 28/02 d'une série du 31, il reste du 31).
            $row['anchor_day'] = $id > 0 && $date_next === (string) $schedule->fields['date_next']
                ? self::anchorDay($schedule->fields)
                : (int) substr($date_next, 8, 2);
        }
        if ($id > 0) {
            if ($date_next === (string) $schedule->fields['date_next']) {
                // Date pas touchée : pas réécrite, un envoi en cours est peut-être en train de l'avancer.
                unset($row['date_next']);
                if ((int) ($schedule->fields['anchor_day'] ?? 0) > 0) {
                    unset($row['anchor_day']);
                }
            }
            $DB->update(self::getTable(), $row, ['id' => $id]);
        } else {
            $DB->insert(self::getTable(), $row + ['users_id' => (int) Session::getLoginUserID(), 'date_creation' => $now]);
            $id = (int) $DB->insertId();
        }
        $warnings = array_merge($warnings, PluginPrintgestionContractfee::scheduleNotes(array_values(array_diff($offered, $excluded)), $excluded, self::entitiesOf($entities_id),
            countElementsInTable(self::getTable(), ['entities_id' => $entities_id, 'id' => ['<>', $id]]) > 0));
        $without  = self::addressesWithoutAttachment($fields);
        if ($without !== []) {
            $warnings[] = sprintf(
                __('%s : cette adresse n\'est pas celle d\'un utilisateur GLPI, ou elle est sur plusieurs comptes. GLPI ne lui joindra le fichier Excel que si « Joindre les documents aux notifications pour les utilisateurs anonymes » est activé (Configuration → Notifications → Configuration des notifications) ; sinon, la choisir parmi les utilisateurs.', 'printgestion'),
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

    /**
     * Jour du mois de la série d'un envoi : celui choisi à l'enregistrement (anchor_day), sinon celui de sa date prévue
     * (envoi enregistré avant la colonne). Le 31 reste le 31 : 31/01, 28/02, 31/03, d'un passage de la tâche à l'autre.
     */
    public static function anchorDay(array $fields): int {
        $day = (int) ($fields['anchor_day'] ?? 0);
        return $day >= 1 && $day <= 31 ? $day : (int) substr((string) ($fields['date_next'] ?? ''), 8, 2);
    }

    /** Un envoi purgé (liste native, bouton « Supprimer ») emporte le dernier fichier qu'il a produit. */
    public function cleanDBonPurge() {
        self::dropDocuments((int) $this->getID());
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

    /** Imprimantes d'un rapport : une seule fois celle qui a plusieurs lignes (client, contrat ou tarif changé en cours de période). */
    public static function countPrinters(array $rows): int {
        return count(array_unique(array_filter(array_map('intval', array_column($rows, 'printers_id')))));
    }

    /** « 2 imprimante(s) », « 2 imprimante(s) et 1 forfait(s) » : ce que le rapport contient. */
    public static function describeContent(array $rows): string {
        $printers = sprintf(__('%d imprimante(s)', 'printgestion'), self::countPrinters($rows));
        $fees     = [];
        foreach (array_filter($rows, [PluginPrintgestionContractfee::class, 'isLine']) as $row) {
            // Un montant changé en cours de période fait deux lignes : un seul forfait.
            $fees[$row['contracts_id'] . '|' . ($row['fee_root'] ?? $row['contractfees_id'])] = true;
        }
        return $fees === [] ? $printers : sprintf(__('%1$s et %2$d forfait(s)', 'printgestion'), $printers, count($fees));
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
     * @param ?string $today  date de référence de la période : aujourd'hui, ou l'échéance manquée qu'on rattrape
     * @param bool    $manual envoi à la demande : même rapport, la date du prochain envoi ne bouge pas (voir sendNow())
     * @param bool    $step   rattrapage : envoi parti, la date avance d'une échéance seulement (la suivante est peut-être
     *                        en retard aussi) ; sinon elle saute après aujourd'hui
     * @param ?string $next   rattrapage : l'échéance suivante, calculée avec le jour prévu d'origine (un envoi du 31 reste
     *                        le 31 après février)
     * @return array ['ok' => bool, 'sent' => int, 'message' => string, 'period' => string, 'missing' => string[] (absent : personne)]
     */
    public static function send(int $id, ?string $today = null, bool $manual = false, bool $step = false, ?string $next = null): array {
        global $DB, $CFG_GLPI;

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
        $done   = static function (bool $ok, int $sent, string $message, bool $advance) use ($DB, $id, $fields, $months, $today, $manual, $step, $next, $label): array {
            if ($advance && !$manual) {
                // Date changée dans la fiche pendant l'envoi : c'est elle qui reste.
                $DB->update(self::getTable(), ['date_next' => $step
                    ? ($next ?? self::stepDate((string) $fields['date_next'], $months, self::anchorDay($fields)))
                    : self::nextDate((string) $fields['date_next'], $months, $today, self::anchorDay($fields))], ['id' => $id, 'date_next' => $fields['date_next']]);
            }
            $DB->update(self::getTable(), ['last_result' => mb_substr($message, 0, 250), 'date_last' => date('Y-m-d H:i:s')], ['id' => $id]);
            return ['ok' => $ok, 'sent' => $sent, 'message' => $message, 'period' => $label];
        };

        $recipients = self::recipientsOf($fields);
        if ($recipients === []) {
            return $done(false, 0, __('Non envoyé : aucun destinataire n\'a d\'adresse de messagerie.', 'printgestion'), false);
        }
        $rows = PluginPrintgestionContractfee::withoutPrinters(
            PluginPrintgestionBilling::computeForPeriod($period['start'], $period['end'], null, self::FILTERS, self::entitiesOf((int) $fields['entities_id'])),
            self::parseIds($fields['printers_excluded'] ?? '')
        );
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

        $without = self::addressesWithoutAttachment($fields);
        $attach  = $CFG_GLPI['attach_documents_to_notifications_for_anonymous'] ?? 0;
        if ($without === [] && self::sharedAddresses($fields) !== []) {
            // Que des utilisateurs de GLPI, dont un a son adresse sur deux comptes : GLPI le prend pour un inconnu et ne joindrait
            // rien. Le temps de cet envoi seulement.
            $CFG_GLPI['attach_documents_to_notifications_for_anonymous'] = 1;
        }
        try {
            $result = PluginPrintgestionNotify::raise($schedule, 'billing_report', [
                'recipients' => $recipients,
                'rows'       => $rows,
                'period'     => PluginPrintgestionPeriod::describe($period['start'], $period['end']),
                'client'     => $client,
            ]);
        } finally {
            $CFG_GLPI['attach_documents_to_notifications_for_anonymous'] = $attach;
        }
        $note = $without === [] ? '' : ' ' . sprintf(__('Fichier non joint pour %s.', 'printgestion'), self::shortList($without));
        // Ceux qui n'ont rien reçu : adresse refusée, ou message jamais préparé (erreur après le premier).
        $missing = [];
        foreach (array_merge($result['refused'], array_column($recipients, 'email')) as $email) {
            if (!in_array(strtolower((string) $email), array_map('strtolower', $result['delivered']), true)) {
                $missing[strtolower((string) $email)] ??= (string) $email;
            }
        }
        $missing = array_values($missing);
        if ((int) $result['sent'] > 0 && $missing !== []) {
            // Parti pour les uns, pas pour les autres : recommencer enverrait le même rapport chaque jour aux premiers et
            // bloquerait les périodes suivantes. La date avance ; la carte de santé garde le manque en vue (isProblem()).
            PluginPrintgestionLogger::warning('compteurs', sprintf('Envoi programmé #%1$d (%2$s, %3$s) : parti pour %4$d destinataire(s), pas parti pour %5$s : %6$s.',
                $id, $client, $label, $result['sent'], implode(', ', $missing), $result['error'] !== '' ? $result['error'] : 'écarté par GLPI'));
            return $done(true, (int) $result['sent'], sprintf(__('Envoyé à %1$d destinataire(s) sur %2$d, pas parti pour %3$s : %4$s, %5$s.', 'printgestion'),
                $result['sent'], $result['sent'] + count($missing), self::shortList($missing), self::describeContent($rows), $label) . $note, true) + ['missing' => $missing];
        }
        // Parti au moins une fois pour chacun : c'est envoyé, même si un second message à la même adresse a été refusé.
        if ((int) $result['sent'] === 0) {
            PluginPrintgestionLogger::warning('compteurs', sprintf('Envoi programmé #%1$d (%2$s, %3$s) non parti : %4$s.', $id, $client, $label, $result['error']));
            return $done(false, 0, sprintf(__('Non envoyé : %s.', 'printgestion'), $result['error']), false);
        }
        PluginPrintgestionLogger::info('compteurs', sprintf(
            'Envoi programmé #%1$d : compteurs de %2$s (%3$s, %4$s) envoyés à %5$d destinataire(s)%6$s.',
            $id,
            $client,
            $label,
            self::describeContent($rows),
            $result['sent'],
            $manual ? ' — envoi à la demande' : ''
        ));
        return $done(true, (int) $result['sent'], sprintf(
            __('Envoyé à %1$d destinataire(s) : %2$s, %3$s.', 'printgestion'),
            $result['sent'],
            self::describeContent($rows),
            $label
        ) . $note, true);
    }

    /** « a@x.fr, b@x.fr… » : deux adresses au plus, le résultat tient dans sa colonne. */
    private static function shortList(array $emails): string {
        return implode(', ', array_slice($emails, 0, 2)) . (count($emails) > 2 ? '…' : '');
    }

    /**
     * Manque d'un passage d'avant : « pas parti pour x : octobre ». Gardé tant que le retard n'est pas soldé (l'échéance suivante était
     * déjà atteinte ce jour-là) ; quand elle arrive à son heure, il a eu tout ce temps pour être vu.
     */
    public static function unsettled(array $row): string {
        $result = (string) ($row['last_result'] ?? '');
        $at     = mb_strpos($result, __('pas parti pour', 'printgestion'));
        return $at === false || (string) $row['date_next'] > substr((string) ($row['date_last'] ?? ''), 0, 10) ? '' : mb_substr($result, $at);
    }

    /** Deux phrases dans les 250 caractères du résultat : la première se raccourcit, la seconde reste lisible. */
    public static function joinResults(string $first, string $second): string {
        $room = max(60, 249 - mb_strlen($second));
        return mb_substr((mb_strlen($first) > $room ? mb_substr($first, 0, $room - 1) . '…' : $first) . ' ' . $second, 0, 250);
    }

    /** Résultat à regarder : rien n'est parti, ou un destinataire n'a rien reçu (mêmes mots que send() et sendDue()). */
    public static function isProblem(string $result): bool {
        return str_starts_with($result, __('Non envoyé', 'printgestion')) || str_contains($result, __('pas parti pour', 'printgestion'));
    }

    /** Envoi actif dont la date est atteinte, relu en base ; null sinon. */
    private static function dueRow(int $id, string $today): ?array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]])->current();
        return is_array($row) && self::isDue($row, $today) ? $row : null;
    }

    /** Envoi actif, date atteinte ? */
    public static function isDue(array $row, string $today): bool {
        return !empty($row['is_active']) && (string) ($row['date_next'] ?? '') !== '' && (string) $row['date_next'] <= $today;
    }

    /** Un envoi à la fois : la tâche et « Envoyer maintenant » ne font jamais partir la même période en même temps. null : déjà en cours. */
    private static function exclusively(int $id, callable $work): ?array {
        $lock = 'billing_schedule_' . $id;
        if (!PluginPrintgestionLogger::lock($lock)) {
            return null;
        }
        try {
            return $work();
        } finally {
            PluginPrintgestionLogger::releaseLock($lock);
        }
    }

    /** « Envoyer maintenant » cliqué sur une fiche dont les champs ne sont pas ceux de la base (modifiée sans l'enregistrer) ? */
    public static function hasUnsavedChanges(array $input, array $fields): bool {
        if (!isset($input['months'])) {
            return false;
        }
        $sorted = static function (array $list): array {
            sort($list);
            return $list;
        };
        $chosen = self::splitRecipients($input['recipients'] ?? []);
        $listed = self::parseIds($input['printers_listed'] ?? '');
        $lower  = static fn(array $emails): array => $sorted(array_map('strtolower', $emails));
        // Date et pause comparées à ce que la page affichait : changées par la tâche ou un collègue, changedSince() le dira.
        [$date, $active] = explode('|', (string) ($input['shown'] ?? self::shownState($fields))) + ['', ''];
        return (int) $input['months'] !== self::normalizeMonths($fields['months'])
            || empty($input['is_active']) !== empty($active)
            || (string) ($input['date_next'] ?? '') !== $date
            || $sorted($chosen['users']) !== $sorted(self::parseIds($fields['users'] ?? ''))
            || $lower(array_merge($chosen['emails']['valid'], $chosen['emails']['invalid'])) !== $lower(self::parseEmails((string) ($fields['emails'] ?? ''))['valid'])
            || $sorted(array_diff($listed, self::parseIds($input['printers'] ?? []))) !== $sorted(array_intersect($listed, self::parseIds($fields['printers_excluded'] ?? '')));
    }

    /**
     * Mois de référence de la dernière période entière d'une série (periodFor()). Tous les trois mois, prochain envoi en janvier : en
     * décembre, le troisième trimestre, pas septembre à novembre, dont une partie est déjà partie et l'autre repartirait en janvier.
     */
    public static function lastReference(string $date_next, int $months, string $today): string {
        $months = self::normalizeMonths($months);
        $first  = (new DateTimeImmutable($date_next))->modify('first day of this month');
        $index  = static fn(DateTimeImmutable $date): int => 12 * (int) $date->format('Y') + (int) $date->format('n');
        $steps  = (int) floor(($index(new DateTimeImmutable($today)) - $index($first)) / $months);
        return $first->modify(sprintf('%+d months', $steps * $months))->format('Y-m-d');
    }

    /** Ce qu'une page affiche d'un envoi, renvoyé avec le geste : sa date, s'il est actif, son dernier passage. */
    public static function shownState(array $fields): string {
        return implode('|', [(string) ($fields['date_next'] ?? ''), empty($fields['is_active']) ? '0' : '1', (string) ($fields['date_last'] ?? '')]);
    }

    /** Pourquoi rien ne part : l'envoi n'est plus celui que la page affichait. Vide : rien n'a changé, ou seulement un échec de plus. */
    private static function changedSince(int $id, string $shown): string {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]])->current();
        if (!is_array($row) || $shown === self::shownState($row)) {
            return '';
        }
        [$date, $active] = array_pad(explode('|', $shown), 2, '');
        if ($active === '1' && empty($row['is_active'])) {
            return __('Envoi mis en pause entre-temps : rien de plus n\'est parti.', 'printgestion');
        }
        $last = (string) ($row['last_result'] ?? '');
        if ($date === (string) $row['date_next'] && $active === (empty($row['is_active']) ? '0' : '1') && str_starts_with($last, __('Non envoyé', 'printgestion'))) {
            return '';
        }
        return trim(__('Cet envoi a changé depuis l\'affichage de la page : rien de plus n\'est parti.', 'printgestion')
            . ($last === '' ? '' : ' ' . sprintf(__('Dernier résultat, le %1$s : %2$s', 'printgestion'), Html::convDateTime((string) $row['date_last']), $last)));
    }

    /**
     * « Envoyer maintenant ». Date déjà atteinte (échec, tâche arrêtée) : ce que la tâche ferait, chaque période manquée part et
     * la date avance — sinon la tâche renverrait la même période le lendemain. Autrement, la dernière période entière de la série part
     * (lastReference()), sans toucher à la date.
     *
     * @param ?string $shown ce que la page affichait de cet envoi (shownState()) : s'il a changé depuis (tâche passée, second clic, pause),
     *                       rien ne part et le message le dit
     * @return array liste de résultats de send(), une période chacun ('skipped' : rien n'a été fait)
     */
    public static function sendNow(int $id, ?string $shown = null): array {
        // Messages d'information de GLPI sur le fichier (« Document copié », « Fichier supprimé ») : le résultat suffit.
        $infos = $_SESSION['MESSAGE_AFTER_REDIRECT'][INFO] ?? null;
        $only  = static fn(string $message): array => [['ok' => false, 'sent' => 0, 'message' => $message, 'period' => '', 'skipped' => true]];
        try {
            return self::exclusively($id, static function () use ($id, $shown, $only): array {
                $today    = date('Y-m-d');
                $changed  = $shown === null ? '' : self::changedSince($id, $shown);
                $schedule = new self();
                return match (true) {
                    $changed !== ''                    => $only($changed),
                    self::dueRow($id, $today) !== null => self::sendDue($id, $today),
                    default                            => [self::send($id, $schedule->getFromDB($id)
                        ? self::lastReference((string) $schedule->fields['date_next'], (int) $schedule->fields['months'], $today) : null, true)],
                };
            }) ?? $only(__('Cet envoi est déjà en cours : attendez son résultat.', 'printgestion'));
        } finally {
            unset($_SESSION['MESSAGE_AFTER_REDIRECT'][INFO]);
            if ($infos !== null) {
                $_SESSION['MESSAGE_AFTER_REDIRECT'][INFO] = $infos;
            }
        }
    }

    /**
     * Les périodes dues d'un envoi dont la date est atteinte, de la plus ancienne à la plus récente, jusqu'au premier échec : les
     * suivantes attendent, jamais un trou. « Périodes rattrapées par passage » à 0 : la dernière échéance atteinte seulement.
     * La fiche est relue avant chaque période : mise en pause ou changée de date entre-temps, l'envoi s'arrête là.
     *
     * @return array liste de résultats de send()
     */
    private static function sendDue(int $id, string $today): array {
        global $DB;

        $max    = (int) PluginPrintgestionBilling::getSettings()['catchup_max'];
        $out    = [];
        $before = null;
        while (count($out) < max(1, $max) && ($row = self::dueRow($id, $today)) !== null) {
            $before ??= self::unsettled($row);
            // Jour de la série gardé d'une échéance à l'autre et d'un passage à l'autre : chaque envoi range comme date suivante
            // l'échéance d'après de la même série (31/01, 28/02, 31/03…), pas la date d'avant avancée d'un mois.
            $day    = self::anchorDay($row);
            $months = (int) $row['months'];
            $dates  = self::missedDates((string) $row['date_next'], $months, $today, $max > 0 ? 1 : PHP_INT_MAX, $day);
            $date   = (string) end($dates);
            try {
                $result = self::send($id, $date, false, true, self::stepDate($date, $months, $day));
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('compteurs', sprintf('Envoi programmé #%d interrompu.', $id), $e);
                $result = ['ok' => false, 'sent' => 0, 'period' => '', 'message' => __('Non envoyé : erreur technique (détail dans le journal printgestion).', 'printgestion')];
                $DB->update(self::getTable(), ['last_result' => $result['message'], 'date_last' => date('Y-m-d H:i:s')], ['id' => $id]);
            }
            $out[] = $result;
            if (!$result['ok']) {
                break;
            }
        }
        // Le résultat gardé est celui de la dernière période partie ; un manque des précédentes, ou d'un passage d'avant, s'y ajoute.
        $partial = count($out) < 2 ? [] : array_filter($out, static fn(array $result): bool => ($result['missing'] ?? []) !== []);
        if ($partial !== [] || (string) $before !== '') {
            $last = end($out);
            $text = $last['message'];
            if ($partial !== []) {
                $missed = sprintf(__('Rattrapage de %1$d périodes, pas parti pour %2$s : %3$s.', 'printgestion'), count($out),
                    self::shortList(array_values(array_unique(array_merge(...array_column($partial, 'missing'))))), implode(', ', array_column($partial, 'period')));
                $text = $last['ok'] ? $missed : self::joinResults($text, $missed);
            }
            $text = (string) $before === '' ? $text : self::joinResults($text, sprintf(__('Avant : %s', 'printgestion'), $before));
            $DB->update(self::getTable(), ['last_result' => mb_substr($text, 0, 250)], ['id' => $id]);
        }
        return $out;
    }

    // ── Tâche automatique ──────────────────────────────────────────────────────

    static function cronInfo($name) {
        if ($name === 'PrintgestionBillingReports') {
            return ['description' => __('Print Gestion - Envois programmés des compteurs (Facturation)', 'printgestion')];
        }
        return [];
    }

    /**
     * Une fois par jour : les envois actifs dont la date est atteinte. Un envoi en retard de plusieurs échéances (tâche
     * arrêtée, serveur de messagerie en panne) envoie chaque période manquée, de la plus ancienne à la plus récente,
     * au plus « périodes rattrapées par passage » (réglage, 12 par défaut ; 0 : seulement la dernière, comme avant).
     * Un envoi en échec garde sa date : il reprend là au passage suivant.
     */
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
            // Relu et envoyé sous verrou : « Envoyer maintenant » a pu passer pendant l'envoi des précédents. En cours là-bas : il s'en charge.
            foreach (self::exclusively((int) $row['id'], static fn(): array => self::sendDue((int) $row['id'], $today)) ?? [] as $result) {
                $failed += $result['ok'] ? 0 : 1;
                $sent   += $result['ok'] && $result['sent'] > 0 ? 1 : 0;
            }
        }
        if ($task !== null && $due !== []) {
            $task->addVolume($sent);
            $task->log(sprintf('Envois programmés à faire : %d — partis : %d — en échec (repris au prochain passage) : %d', count($due), $sent, $failed));
        }
        return $sent > 0 ? 1 : 0;
    }

    // ── Liste native (Coût à la page → Envois programmés) ──────────────────────

    /** Créer, modifier, supprimer : le droit de l'export Excel, le seul que ce module connaisse au-delà de la lecture. */
    public static function canCreate(): bool {
        return self::canManage();
    }

    public static function canUpdate(): bool {
        return self::canManage();
    }

    public static function canDelete(): bool {
        return self::canManage();
    }

    public static function canPurge(): bool {
        return self::canManage();
    }

    /** Tri, pagination et recherche natifs reviennent à l'écran du plugin, pas à une page générique. */
    static function getSearchURL($full = true) {
        return ($full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR) . '/front/billingschedule.php';
    }

    /**
     * Le menu de GLPI est gardé en session : s'il date d'avant cet écran (pas d'entrée « Envois programmés », donc pas
     * de bouton « + Ajouter »), il est refait une fois. À appeler avant Html::header().
     */
    public static function refreshMenuOnce(): void {
        if (isset($_SESSION['glpimenu']) && !isset($_SESSION['glpimenu']['management']['content']['pluginprintgestionmenu']['options']['co_sched'])) {
            unset($_SESSION['glpimenu']);
        }
    }

    static function getFormURL($full = true) {
        return ($full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR) . '/front/billingschedule.form.php';
    }

    /** @var array<int, array|null> envois déjà lus pour les colonnes calculées de la liste */
    private static array $rows = [];

    private static function rowOf(int $id): ?array {
        global $DB;

        if (!array_key_exists($id, self::$rows)) {
            $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]])->current();
            self::$rows[$id] = is_array($row) ? $row : null;
        }
        return self::$rows[$id];
    }

    /**
     * Colonnes du tableau natif. Le client (lien vers la fiche), les imprimantes et les destinataires sont calculés à
     * partir du numéro de la ligne (trois options sur le champ « id », distinguées à l'affichage par leur numéro).
     */
    public function rawSearchOptions() {
        $table = self::getTable();
        $calc  = ['datatype' => 'specific', 'nosearch' => true, 'massiveaction' => false, 'computation' => 'TABLE.`id`'];
        return [
            ['id' => 'common', 'name' => self::getTypeName(Session::getPluralNumber())],
            ['id' => '2', 'table' => $table, 'field' => 'id', 'name' => __('Client', 'printgestion')] + $calc,
            ['id' => '80', 'table' => 'glpi_entities', 'field' => 'completename', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
            ['id' => '3', 'table' => $table, 'field' => 'months', 'name' => __('Cadence', 'printgestion'), 'datatype' => 'specific',
             'searchtype' => ['equals', 'notequals']],
            ['id' => '4', 'table' => $table, 'field' => 'id', 'name' => __('Imprimantes', 'printgestion'), 'nosort' => true] + $calc,
            ['id' => '5', 'table' => $table, 'field' => 'id', 'name' => __('Destinataires', 'printgestion'), 'nosort' => true] + $calc,
            ['id' => '6', 'table' => $table, 'field' => 'date_next', 'name' => __('Prochain envoi', 'printgestion'), 'datatype' => 'date'],
            ['id' => '7', 'table' => $table, 'field' => 'date_last', 'name' => __('Dernier envoi', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false],
            ['id' => '8', 'table' => $table, 'field' => 'last_result', 'name' => __('Résultat du dernier envoi', 'printgestion'), 'datatype' => 'string', 'massiveaction' => false],
            ['id' => '9', 'table' => $table, 'field' => 'is_active', 'name' => __('Actif', 'printgestion'), 'datatype' => 'bool'],
        ];
    }

    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if ($field === 'months') {
            return $esc(self::cadenceLabel(self::normalizeMonths($values[$field] ?? 1)));
        }
        if ($field === 'id') {
            $row = self::rowOf((int) ($values[$field] ?? 0));
            if ($row === null) {
                return '';
            }
            switch ((int) ($options['searchopt']['id'] ?? 0)) {
                case 4:
                    $offered = array_keys(self::printersOf((int) $row['entities_id'])['printers']);
                    return $esc(sprintf(__('%1$d sur %2$d', 'printgestion'), count(array_diff($offered, self::parseIds($row['printers_excluded'] ?? ''))), count($offered)));
                case 5:
                    $names = array_map(static fn(array $r) => (string) ($r['name'] !== '' ? $r['name'] : $r['email']), self::recipientsOf($row));
                    return $names === [] ? "<span class='text-danger'>" . $esc(__('aucun', 'printgestion')) . '</span>' : $esc(implode(', ', $names));
                default:
                    return "<a href='" . $esc(self::getFormURL() . '?id=' . (int) $row['id']) . "'>"
                        . $esc(Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id'])) . '</a>';
            }
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'months') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray($name, array_combine(self::MONTHS, array_map([self::class, 'cadenceLabel'], self::MONTHS)), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /**
     * Actions du tableau : « Modifier » (actif, cadence, prochain envoi), « Envoyer maintenant », la suppression. Le
     * fichier joint est géré par l'envoi lui-même : pas d'ajout ni de retrait de document à la main.
     */
    public function getForbiddenStandardMassiveAction() {
        return array_merge(parent::getForbiddenStandardMassiveAction(), [
            'clone', 'add_transfer_list', 'amend_comment', 'add_note',
            'Document_Item' . MassiveAction::CLASS_ACTION_SEPARATOR . 'add',
            'Document_Item' . MassiveAction::CLASS_ACTION_SEPARATOR . 'remove',
        ]);
    }

    /** « Modifier » en lot : seuls l'état, la cadence et la date du prochain envoi, valeurs contrôlées comme dans la fiche. */
    public function prepareInputForUpdate($input) {
        $clean = ['id' => $input['id'] ?? 0];
        $deny  = static function (string $message): bool {
            Session::addMessageAfterRedirect(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), false, ERROR);
            return false;
        };
        if (isset($input['is_active'])) {
            $clean['is_active'] = empty($input['is_active']) ? 0 : 1;
        }
        if (isset($input['months'])) {
            if (!in_array((int) $input['months'], self::MONTHS, true)) {
                return $deny(__('Cadence inconnue.', 'printgestion'));
            }
            $clean['months'] = (int) $input['months'];
        }
        if (isset($input['date_next'])) {
            $date = substr((string) $input['date_next'], 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1 || $date < date('Y-m-d')) {
                return $deny(__('Date du prochain envoi : aujourd\'hui ou plus tard.', 'printgestion'));
            }
            $clean['date_next'] = $date;
            if ($date !== (string) ($this->fields['date_next'] ?? '') && array_key_exists('anchor_day', $this->fields)) {
                // Nouvelle date, nouveau jour de la série, comme dans la fiche : sinon les envois suivants reviennent à l'ancien.
                $clean['anchor_day'] = (int) substr($date, 8, 2);
            }
        }
        return $clean;
    }

    function getSpecificMassiveActions($checkitem = null) {
        $actions = parent::getSpecificMassiveActions($checkitem);
        if (self::canManage()) {
            $actions[__CLASS__ . MassiveAction::CLASS_ACTION_SEPARATOR . 'pg_send_now']
                = "<i class='ti ti-send me-1'></i>" . __('Envoyer maintenant', 'printgestion');
        }
        return $actions;
    }

    static function showMassiveActionsSubForm(MassiveAction $ma) {
        if ($ma->getAction() !== 'pg_send_now') {
            return parent::showMassiveActionsSubForm($ma);
        }
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $names = [];
        foreach ($ma->getItems()[self::class] ?? [] as $id) {
            $schedule = new self();
            if ($schedule->getFromDB((int) $id) && self::canAccessClient((int) $schedule->fields['entities_id'])) {
                $names[(int) self::isDue($schedule->fields, date('Y-m-d'))][] = Dropdown::getDropdownName('glpi_entities', (int) $schedule->fields['entities_id']);
                echo "<input type='hidden' name='shown[" . (int) $id . "]' value='" . $esc(self::shownState($schedule->fields)) . "'>";
            }
        }
        foreach ([
            1 => __('En retard : les périodes manquées partent, et la date avance.', 'printgestion'),
            0 => __('La dernière période entière part tout de suite, la date du prochain envoi ne change pas.', 'printgestion'),
        ] as $late => $text) {
            if (isset($names[$late])) {
                echo "<p class='text-start mb-2'>" . $esc($text) . '<br><strong>' . $esc(implode(', ', array_slice($names[$late], 0, 10)) . (count($names[$late]) > 10 ? '…' : '')) . '</strong></p>';
            }
        }
        echo Html::submit(__('Envoyer', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary', 'data-pg-submit-once' => '1']);
        return true;
    }

    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {
        if ($ma->getAction() !== 'pg_send_now') {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }
        foreach ($ids as $id) {
            if (!self::canManage() || !$item->getFromDB($id) || !self::canAccessClient((int) $item->fields['entities_id'])) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            $results = self::sendNow((int) $id, isset($ma->getInput()['shown'][$id]) ? (string) $ma->getInput()['shown'][$id] : null);
            // Pas addMessage() : GLPI l'afficherait en « Erreur », même envoyé. Et avant itemDone(), qui recharge la page au bout de 5 secondes.
            foreach ($results as $result) {
                Session::addMessageAfterRedirect(
                    htmlspecialchars(Dropdown::getDropdownName('glpi_entities', (int) $item->fields['entities_id']) . ' : ' . $result['message'], ENT_QUOTES, 'UTF-8'),
                    false,
                    self::messageLevel($result)
                );
            }
            $ma->itemDone($item->getType(), $id, match (true) {
                isset($results[0]['skipped'])                        => MassiveAction::NO_ACTION,
                in_array(false, array_column($results, 'ok'), true) => MassiveAction::ACTION_KO,
                default                                              => MassiveAction::ACTION_OK,
            });
        }
    }

    /** Couleur du message d'un résultat : envoyé, envoyé sauf une adresse refusée (ou rien à faire), non envoyé. */
    public static function messageLevel(array $result): int {
        if (isset($result['skipped'])) {
            return WARNING;
        }
        return $result['ok'] ? (self::isProblem((string) $result['message']) ? WARNING : INFO) : ERROR;
    }

    /**
     * Le tableau des envois programmés, comme tout tableau de GLPI. « + Ajouter » est le bouton natif de la barre du
     * haut (lien « add » de l'entrée de menu, PluginPrintgestionMenu), comme pour la liste des BL du plugin Gestion.
     */
    public static function showList(): void {
        // Colonnes par défaut posées au premier affichage si « Mettre à jour » est passé avant l'arrivée de cet écran.
        if (countElementsInTable(DisplayPreference::getTable(), ['itemtype' => self::class, 'users_id' => 0]) === 0) {
            PluginPrintgestionSchema::installDisplayPreferences();
        }
        $params           = Search::manageParams(self::class, $_GET);
        $params['target'] = self::getSearchURL();
        if (!isset($_GET['sort'])) {
            $params['sort']  = 6;
            $params['order'] = 'ASC';
        }
        echo "<div class='search_page row'><div class='col search-container' data-glpi-search-container>";
        Search::showList(self::class, $params);
        echo '</div></div>';
    }

    // ── Fiche d'un envoi ───────────────────────────────────────────────────────

    /** Valeurs d'un nouvel envoi ; le client n'est pas encore choisi tant que $entities_id vaut -1. */
    public static function blank(int $entities_id = -1): array {
        return [
            'id'                => 0,
            'entities_id'       => $entities_id,
            'months'            => 1,
            'printers_excluded' => '',
            'users'             => '',
            'emails'            => '',
            'is_active'         => 1,
            'date_next'         => (new DateTimeImmutable('first day of next month'))->format('Y-m-d'),
        ];
    }

    /**
     * Champ « Destinataires » : une liste à saisie libre, comme le demandeur d'un ticket. La recherche interroge les
     * utilisateurs de GLPI (point d'entrée natif ajax/getDropdownUsers.php, avec son jeton) ; une adresse de
     * messagerie tapée devient un destinataire à part entière. Valeurs envoyées : l'identifiant d'un utilisateur, ou
     * l'adresse (splitRecipients()).
     */
    private static function renderRecipientsField(array $fields): string {
        global $CFG_GLPI;

        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = "<select multiple class='form-select' id='pg-schedule-recipients' name='recipients[]'"
            . " data-pg-url='" . $esc(($CFG_GLPI['root_doc'] ?? '') . '/ajax/getDropdownUsers.php') . "'"
            . " data-pg-token='" . $esc(Session::getNewIDORToken(User::class, ['right' => 'all', 'entity_restrict' => -1])) . "'"
            . " data-pg-placeholder='" . $esc(__('Nom d\'un utilisateur ou adresse de messagerie', 'printgestion')) . "'>";
        foreach (self::parseIds($fields['users'] ?? '') as $users_id) {
            $html .= "<option value='" . (int) $users_id . "' selected>" . $esc(getUserName((int) $users_id)) . '</option>';
        }
        foreach (self::parseEmails((string) ($fields['emails'] ?? ''))['valid'] as $email) {
            $html .= "<option value='" . $esc($email) . "' selected>" . $esc($email) . '</option>';
        }
        return $html . '</select>';
    }

    /** Formulaire d'un envoi : client, cadence, date, destinataires, imprimantes à cocher. Peu de texte, exprès. */
    public static function showScheduleForm(array $fields): void {
        $esc         = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id          = (int) $fields['id'];
        $entities_id = (int) $fields['entities_id'];
        $chosen      = $entities_id >= 0;
        $offer       = $chosen ? self::printersOf($entities_id) : ['printers' => [], 'without_contract' => 0];
        $excluded    = array_flip(self::parseIds($fields['printers_excluded'] ?? ''));
        $url         = self::getFormURL();

        echo "<form method='post' action='" . $esc($url) . "' class='card mb-3' id='pg-schedule-form' data-pg-url='" . $esc($url) . "'>";
        echo "<div class='card-header'><h3 class='card-title'><i class='" . self::getIcon() . " me-2'></i>"
            . $esc($id > 0 ? __('Envoi programmé', 'printgestion') : __('Nouvel envoi programmé', 'printgestion')) . '</h3></div>';
        echo "<div class='card-body'><input type='hidden' name='id' value='{$id}'>";

        echo "<div class='row g-3'>";
        echo "<div class='col-md-4'><label class='form-label mb-1'>" . $esc(__('Client', 'printgestion')) . '</label>';
        if ($id > 0) {
            echo "<input type='hidden' name='entities_id' value='{$entities_id}'><div class='form-control-plaintext fw-bold'>"
                . $esc(Dropdown::getDropdownName('glpi_entities', $entities_id)) . '</div>';
        } else {
            Entity::dropdown(['name' => 'entities_id', 'value' => $chosen ? $entities_id : -1, 'display_emptychoice' => true, 'width' => '100%']);
        }
        echo '</div>';
        echo "<div class='col-md-4'><label class='form-label mb-1'>" . $esc(__('Cadence', 'printgestion')) . '</label>';
        Dropdown::showFromArray('months', array_combine(self::MONTHS, array_map([self::class, 'cadenceLabel'], self::MONTHS)),
            ['value' => self::normalizeMonths($fields['months']), 'width' => '100%']);
        echo '</div>';
        echo "<div class='col-md-4'><label class='form-label mb-1' for='pg-schedule-date'>" . $esc(__('Prochain envoi', 'printgestion')) . '</label>'
            . "<input type='date' class='form-control' id='pg-schedule-date' name='date_next' value='" . $esc($fields['date_next']) . "' required>"
            . "<small class='text-muted' id='pg-schedule-period' data-pg-label='" . $esc(__('Période envoyée :', 'printgestion')) . "'></small></div>";
        // Un seul champ, comme le demandeur d'un ticket : un utilisateur de GLPI ou une adresse tapée, plusieurs possibles.
        echo "<div class='col-12'><label class='form-label mb-1' for='pg-schedule-recipients'>" . $esc(__('Destinataires', 'printgestion')) . '</label>'
            . self::renderRecipientsField($fields) . '</div>';
        echo "<div class='col-12'><div class='form-check form-switch mb-0'><input type='hidden' name='is_active' value='0'>"
            . "<input type='checkbox' class='form-check-input' id='pg-schedule-active' name='is_active' value='1'" . (!empty($fields['is_active']) ? ' checked' : '') . '>'
            . "<label class='form-check-label' for='pg-schedule-active'>" . $esc(__('Actif', 'printgestion')) . '</label></div></div>';
        echo '</div>';

        echo "<div class='d-flex align-items-baseline gap-3 mt-4 mb-2'><h4 class='mb-0'>" . $esc(__('Imprimantes', 'printgestion')) . '</h4>';
        if ($offer['printers'] !== []) {
            echo "<a href='#' class='small' data-pg-check='1'>" . $esc(__('Tout cocher', 'printgestion')) . "</a>"
                . "<a href='#' class='small' data-pg-check='0'>" . $esc(__('Tout décocher', 'printgestion')) . '</a>';
        }
        echo '</div>';
        if (!$chosen) {
            echo "<div class='text-muted'>" . $esc(__('Choisir le client pour voir ses imprimantes.', 'printgestion')) . '</div>';
        } elseif ($offer['printers'] === []) {
            echo "<div class='text-muted'>" . $esc(__('Aucune imprimante sous contrat pour ce client.', 'printgestion')) . '</div>';
        } else {
            echo "<input type='hidden' name='printers_listed' value='" . $esc(implode(',', array_keys($offer['printers']))) . "'>";
            echo "<div class='table-responsive' style='max-height:380px;overflow:auto'><table class='table table-sm table-hover align-middle mb-0'><thead><tr><th style='width:40px'></th>";
            foreach ([__('Imprimante', 'printgestion'), __('N° de série', 'printgestion'), __('Site', 'printgestion'), __('Contrat', 'printgestion')] as $head) {
                echo '<th>' . $esc($head) . '</th>';
            }
            echo '</tr></thead><tbody>';
            foreach ($offer['printers'] as $printers_id => $printer) {
                echo "<tr><td><input type='checkbox' class='form-check-input' name='printers[]' value='" . (int) $printers_id . "' id='pg-sp-" . (int) $printers_id . "'"
                    . (isset($excluded[$printers_id]) ? '' : ' checked') . '></td>'
                    . "<td><label class='mb-0' for='pg-sp-" . (int) $printers_id . "'>" . $esc($printer['name']) . '</label></td>'
                    . '<td>' . $esc($printer['serial']) . '</td><td>' . $esc($printer['entity']) . '</td><td>' . $esc($printer['contract']) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($offer['without_contract'] > 0) {
            echo "<div class='text-muted small mt-2'>" . $esc(sprintf(
                _n('%d imprimante sans contrat en cours : absente du rapport, sauf ses pages d\'avant un retrait du contrat.', '%d imprimantes sans contrat en cours : absentes du rapport, sauf leurs pages d\'avant un retrait du contrat.', $offer['without_contract'], 'printgestion'),
                $offer['without_contract']
            )) . '</div>';
        }
        echo '</div>';

        echo "<div class='card-footer d-flex flex-wrap gap-2'>";
        echo "<button type='submit' name='save' value='1' class='btn btn-primary'" . ($chosen ? '' : ' disabled') . "><i class='ti ti-device-floppy me-1'></i>" . $esc(__('Enregistrer', 'printgestion')) . '</button>';
        if ($id > 0) {
            $today  = date('Y-m-d');
            $period = self::periodFor((int) $fields['months'], self::lastReference((string) $fields['date_next'], (int) $fields['months'], $today));
            echo "<input type='hidden' name='shown' value='" . $esc(self::shownState($fields)) . "'>";
            echo "<button type='submit' name='send_now' value='1' data-pg-submit-once='1' class='btn btn-outline-primary' formnovalidate data-pg-unsaved='"
                . $esc(__('Rien n\'est parti : enregistrez d\'abord vos modifications, puis « Envoyer maintenant ».', 'printgestion')) . "' title='"
                . $esc(self::isDue($fields, $today)
                    ? __('En retard : les périodes manquées partent, et la date avance.', 'printgestion')
                    : sprintf(__('Envoie le rapport du %1$s au %2$s. La date du prochain envoi ne change pas.', 'printgestion'), Html::convDate($period['start']), Html::convDate($period['end']))) . "'>"
                . "<i class='ti ti-send me-1'></i>" . $esc(__('Envoyer maintenant', 'printgestion')) . '</button>';
            echo "<button type='submit' name='delete' value='1' class='btn btn-outline-danger' formnovalidate data-pg-confirm-delete='"
                . $esc(__('Supprimer cet envoi programmé ?', 'printgestion')) . "'><i class='ti ti-trash me-1'></i>" . $esc(__('Supprimer', 'printgestion')) . '</button>';
        }
        echo "<a class='btn btn-outline-secondary ms-auto' href='" . $esc(self::getSearchURL()) . "'>" . $esc(__('Retour à la liste', 'printgestion')) . '</a></div>';
        Html::closeForm();

        // Période du prochain envoi (la règle de periodFor()), cases à cocher, rechargement quand le client change.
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
    if (parts.length !== 3) { out.textContent = ''; return; }
    var first = new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, 1);
    var start = new Date(first.getFullYear(), first.getMonth() - months, 1);
    var end = new Date(first.getFullYear(), first.getMonth(), 0);
    out.textContent = out.getAttribute('data-pg-label') + ' ' + fr(start) + ' – ' + fr(end);
  }
  dateEl.addEventListener('change', sync);
  var monthsEl = form.querySelector('[name=months]');
  if (monthsEl && window.jQuery) { window.jQuery(monthsEl).on('change', sync); }
  var clientEl = form.querySelector('select[name=entities_id]');
  if (clientEl && window.jQuery) {
    window.jQuery(clientEl).on('change', function () {
      var value = parseInt(clientEl.value, 10);
      if (!isNaN(value) && value >= 0) { window.location.href = form.getAttribute('data-pg-url') + '?entities_id=' + value; }
    });
  }
  form.querySelectorAll('[data-pg-check]').forEach(function (link) {
    link.addEventListener('click', function (event) {
      event.preventDefault();
      var on = link.getAttribute('data-pg-check') === '1';
      form.querySelectorAll('input[name="printers[]"]').forEach(function (box) { box.checked = on; });
    });
  });
  // Destinataires : recherche parmi les utilisateurs de GLPI, ou adresse tapée (validée par Entrée, virgule ou espace).
  var who = document.getElementById('pg-schedule-recipients');
  if (who && window.jQuery && window.jQuery.fn.select2) {
    window.jQuery(who).select2({
      width: '100%',
      multiple: true,
      tags: true,
      tokenSeparators: [',', ';', ' '],
      placeholder: who.getAttribute('data-pg-placeholder'),
      createTag: function (params) {
        var term = (params.term || '').trim();
        if (!/^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]{2,}$/.test(term)) { return null; }
        return { id: term, text: term };
      },
      ajax: {
        url: who.getAttribute('data-pg-url'),
        type: 'POST',
        dataType: 'json',
        delay: 250,
        data: function (params) {
          return {
            searchText: params.term || '', right: 'all', entity_restrict: -1, display_emptychoice: 0,
            page: params.page || 1, page_limit: 20, _idor_token: who.getAttribute('data-pg-token')
          };
        },
        processResults: function (data, params) {
          var found = ((data && data.results) || []).filter(function (r) { return parseInt(r.id, 10) > 0; })
            .map(function (r) { return { id: String(r.id), text: r.text }; });
          return { results: found, pagination: { more: found.length >= 20 } };
        }
      }
    });
  }
  // « Envoyer maintenant » envoie la fiche enregistrée, pas ce qui vient d'être changé à l'écran : enregistrer d'abord.
  var send = form.querySelector('[data-pg-unsaved]');
  if (send) {
    var state = function () { return new URLSearchParams(new FormData(form)).toString(); };
    var saved = state();
    send.addEventListener('click', function (event) {
      if (state() === saved) { return; }
      event.preventDefault();
      var text = send.getAttribute('data-pg-unsaved');
      if (typeof glpi_toast_warning === 'function') { glpi_toast_warning(text); } else { window.alert(text); }
    });
  }
  var del = form.querySelector('[data-pg-confirm-delete]');
  if (del) {
    del.addEventListener('click', function (event) {
      if (!window.confirm(del.getAttribute('data-pg-confirm-delete'))) { event.preventDefault(); }
    });
  }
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
