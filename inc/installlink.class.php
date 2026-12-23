<?php
/**
 * PluginPrintgestionInstalllink — lien de téléchargement du fichier d'installation, donné à un client.
 *
 * Le technicien crée le lien depuis l'onglet « Déploiement Agent » de l'entité, pour une adresse mail, et GLPI l'y envoie
 * tout de suite. Le client l'ouvre sans compte GLPI (front/installlink.php), reçoit un code à cette adresse, et ce code
 * débloque le téléchargement : un lien transféré ou ouvert par un robot ne donne jamais le fichier, qui peut porter
 * l'authentification des agents. Sept jours, un seul PC, comme un fichier téléchargé dans GLPI.
 *
 * Le plugin n'écrit jamais la clé du lien : ni dans ses tables (son empreinte seulement), ni au journal, ni dans le
 * fichier. Elle n'est que dans le corps du mail, dans la file d'attente de GLPI : chiffrée par GLPI 12, en clair sous
 * GLPI 11, d'où son effacement dès que le mail est parti (eraseSentMails()). Les clés du fichier
 * (PluginPrintgestionAgenttoken) en sont dérivées, une par système et par usage : le fichier peut être retéléchargé avec
 * les mêmes, sans qu'une copie de la base permette de les retrouver.
 *
 * Tout ce qui se compte (codes envoyés, essais, fichiers) se compte sur la ligne du lien par une écriture conditionnelle
 * (UPDATE … WHERE <valeur lue>), avant de répondre : des demandes simultanées ne donnent pas un essai de plus.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionInstalllink extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    /** Événements de notification (PluginPrintgestionNotify::getCircuits()) : le code, et le lien lui-même. */
    const EVENT      = 'installlink_code';
    const EVENT_LINK = 'installlink_send';

    /** Code : quinze minutes, cinq essais ; une minute entre deux envois, dix envois par lien. */
    const CODE_TTL   = 900;
    const CODE_TRIES = 5;
    const CODE_WAIT  = 60;
    const CODES_MAX  = 10;

    /** Temps laissé pour télécharger après un bon code. */
    const UNLOCK_TTL = HOUR_TIMESTAMP;

    /** Fichiers fabriqués, au plus, pour un lien : de quoi recommencer, pas de quoi charger le serveur. */
    const DOWNLOADS_MAX = 30;

    /** Liens montrés dans l'onglet de l'entité : les derniers, sur trente jours. */
    const LIST_MAX  = 10;
    const LIST_DAYS = 30;

    /** Adresses d'imprimantes, une fois jointes par « , » comme dans le fichier : sous les 4 000 du compte rendu, dans une URL. */
    const IPS_MAX = 3500;

    /** Adresses complètes des liens créés pendant cette session : la seule fois où elles existent en clair. */
    const SESSION_KEY = 'plugin_printgestion_installlinks';

    const STATE_OPEN      = 'open';
    const STATE_REDO      = 'redo';
    const STATE_EXPIRED   = 'expired';
    const STATE_CANCELLED = 'cancelled';
    const STATE_INSTALLED = 'installed';

    /** Les seuls fichiers qu'un lien peut rendre : jamais un fichier de retrait ni une archive. */
    const BUILDERS = [
        'windows' => 'buildWindowsSingleFile',
        'linux'   => 'buildLinuxSingleFile',
        'macos'   => 'buildMacosSingleFile',
    ];

    static function getTypeName($nb = 0) {
        return _n('Lien d\'installation', 'Liens d\'installation', $nb, 'printgestion');
    }

    // ── Clés et état : règles sans base (testées par la CI) ───────────────────

    /**
     * Clé d'un fichier, propre à chaque usage et à chaque système ; la clé du lien ne s'en déduit pas. Le secret du serveur
     * entre dans le calcul : qui n'a que le lien, sans le code reçu par mail, ne peut pas la retrouver.
     */
    public static function deriveKey(string $token, string $usage, string $platform): string {
        return substr(hash_hmac('sha256', 'printgestion|' . $usage . '|' . $platform . '|' . $token, self::serverSecret()), 0, PluginPrintgestionAgenttoken::LENGTH);
    }

    /** La clé de sécurité de GLPI (config/glpicrypt.key). Sans elle, aucun lien : rien n'en protégerait les fichiers. */
    private static function serverSecret(): string {
        $secret = (string) (new GLPIKey())->get();
        if ($secret === '') {
            throw new RuntimeException('Clé de sécurité de GLPI absente ou illisible (config/glpicrypt.key).');
        }
        return $secret;
    }

    /** Empreinte d'un code, faite avec la clé du lien, que la base n'a pas : seule, celle de 6 chiffres se retrouve. */
    private static function hashCode(string $token, string $code): string {
        return hash_hmac('sha256', 'code|' . $code, $token);
    }

    /** $ready : l'entité porte encore le TAG du lien, et au moins un installeur est prêt. */
    public static function getState(array $row, int $now, bool $ready): string {
        return match (true) {
            !empty($row['date_cancel'])       => self::STATE_CANCELLED,
            !empty($row['date_installed'])    => self::STATE_INSTALLED,
            (int) $row['expires_at'] <= $now  => self::STATE_EXPIRED,
            !$ready                           => self::STATE_REDO,
            default                           => self::STATE_OPEN,
        };
    }

    /** Un code est-il en attente de saisie ? */
    public static function isCodePending(array $row, int $now): bool {
        return !empty($row['code_hash']) && (int) $row['code_expires'] > $now && (int) $row['code_tries'] < self::CODE_TRIES;
    }

    /** Le téléchargement est-il débloqué par ce jeton, rendu après un bon code ? */
    public static function isUnlocked(array $row, string $unlock, int $now): bool {
        return !empty($row['unlock_hash']) && (int) $row['unlock_expires'] > $now
            && hash_equals((string) $row['unlock_hash'], hash('sha256', $unlock));
    }

    /** « c•••••t@example.org » : le client reconnaît son adresse, celui qui ne l'a pas n'apprend rien. */
    public static function maskEmail(string $email): string {
        [$name, $domain] = explode('@', $email, 2) + [1 => ''];
        return mb_substr($name, 0, 1) . '•••••' . (mb_strlen($name) > 2 ? mb_substr($name, -1) : '') . '@' . $domain;
    }

    /**
     * Raison d'un mail non parti, gardée et montrée. Un serveur mail peut citer l'adresse qu'il refuse : toute suite de
     * chiffres et de lettres qui pourrait être la clé du lien, même coupée, est retirée.
     */
    public static function cleanMailError(string $error): string {
        $error = (string) preg_replace(['/[a-f0-9]{16,}/i', '/\s+/'], ['…', ' '], mb_scrub($error, 'UTF-8'));
        return mb_strimwidth(rtrim(trim($error), '.'), 0, 255, '…', 'UTF-8');
    }

    /** L'entité porte-t-elle encore le TAG du lien ? */
    private static function hasLinkTag(array $row, Entity $entity): bool {
        return strcasecmp(trim((string) $entity->fields['tag']), (string) $row['tag']) === 0;
    }

    /** Date lisible par un client, qui n'a pas de format de date réglé dans GLPI. */
    private static function formatDate(int $time): string {
        return vsprintf(__('%1$s à %2$s', 'printgestion'), explode(' ', PluginPrintgestionAgenttoken::localDate($time)));
    }

    // ── Création, envoi, annulation (technicien) ──────────────────────────────

    /** Adresse de la page du client. */
    public static function getURL(string $token): string {
        global $CFG_GLPI;

        return rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/') . '/plugins/printgestion/front/installlink.php?t=' . $token;
    }

    /** Ce qui empêche GLPI d'envoyer le code, ou une chaîne vide. Sans code, pas de lien. */
    public static function getMailBlocker(): string {
        global $CFG_GLPI;

        if ((int) ($CFG_GLPI['use_notifications'] ?? 0) !== 1 || (int) ($CFG_GLPI['notifications_mailing'] ?? 0) !== 1) {
            return __('Le client reçoit un code par mail : les notifications par mail sont désactivées dans GLPI (Configuration → Notifications).', 'printgestion');
        }
        if (!PluginPrintgestionNotify::isActive(self::class, self::EVENT)) {
            return __('Le client reçoit un code par mail : la notification « Print Gestion - Code du lien d\'installation » est absente ou inactive (Configuration → Notifications).', 'printgestion');
        }
        return '';
    }

    /**
     * Crée un lien et ses neuf clés (trois systèmes, trois usages), puis l'envoie au client. Les droits sont vérifiés par
     * l'appelant.
     *
     * @return array ['ok' => bool (lien créé et mail parti), 'message' => string]
     */
    public static function createFor(Entity $entity, string $email, string $ips): array {
        $refuse = static fn(string $message): array => ['ok' => false, 'message' => $message];
        $email  = trim($email);
        $list   = preg_split('/[\s,;]+/', $ips, -1, PREG_SPLIT_NO_EMPTY);
        $ips    = implode("\n", $list);
        if (strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return $refuse(__('Adresse mail du client absente ou incorrecte : c\'est elle qui reçoit le lien et le code.', 'printgestion'));
        }
        if (strlen(implode(', ', $list)) > self::IPS_MAX) {
            return $refuse(sprintf(__('Liste d\'adresses trop longue (%d caractères au plus) : regroupez-les en plages.', 'printgestion'), self::IPS_MAX));
        }
        if ($ips !== '' && ($errors = PluginPrintgestionRaccordement::parseIps($ips)['errors']) !== []) {
            return $refuse(implode(' ', $errors));
        }
        if (self::getReadyPlatforms($entity) === []) {
            return $refuse(implode(' ', PluginPrintgestionAgentdeploy::getPackageBlockers($entity)));
        }
        $blocker = self::getMailBlocker();
        if ($blocker !== '') {
            return $refuse($blocker);
        }

        // Le compte rendu du PC arrivera sans session : sa ligne est créée maintenant (voir Agenttoken::createBundle()).
        PluginPrintgestionAgentreport::ensureStore();
        self::ensureTable();
        $entities_id = (int) $entity->getID();
        $tag         = trim((string) $entity->fields['tag']);
        $token       = PluginPrintgestionAgenttoken::newToken();
        $expires     = time() + PluginPrintgestionAgenttoken::TTL;
        try {
            $keys = self::getKeys($token, $tag, $ips);
        } catch (RuntimeException $e) {
            PluginPrintgestionLogger::error('installlink', 'Lien non créé.', $e);
            return $refuse(__('Lien non créé : la clé de sécurité de GLPI est absente ou illisible (config/glpicrypt.key).', 'printgestion'));
        }
        $link        = new self();
        $id          = (int) $link->add([
            'entities_id' => $entities_id,
            'tag'         => $tag,
            'token_hash'  => hash('sha256', $token),
            'email'       => $email,
            'ips'         => $ips === '' ? null : $ips,
            'expires_at'  => $expires,
            'users_id'    => (int) Session::getLoginUserID(),
            // Remplacé par le résultat de l'envoi ; reste si un serveur mail muet fait arrêter la requête.
            'mail_error'  => __('envoi interrompu', 'printgestion'),
            '_no_message' => true,
        ]);
        if ($id <= 0 || !PluginPrintgestionAgenttoken::writeBundle('L' . $id, $entities_id, $expires, $keys, $id)) {
            if ($id > 0) {
                $link->delete(['id' => $id], true);
            }
            return $refuse(__('Lien non créé : écriture en base impossible (détail dans le journal printgestion).', 'printgestion'));
        }
        $_SESSION[self::SESSION_KEY][$id] = self::getURL($token);
        self::history($entities_id, sprintf(
            __('Lien d\'installation créé pour %1$s (TAG « %2$s »), valable jusqu\'au %3$s, pour un seul PC.', 'printgestion'),
            $email,
            $tag,
            Html::convDateTime(date('Y-m-d H:i:s', $expires))
        ));
        return self::sendLink($id, $entity);
    }

    /**
     * Envoie le lien à son client, tout de suite (notification native installlink_send), et note le résultat sur sa
     * ligne. Un mail qui ne part pas n'annule rien : le lien se copie, ou se renvoie.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    private static function sendLink(int $id, Entity $entity): array {
        global $DB;

        $link = new self();
        $link->getFromDB($id);
        $email = (string) $link->fields['email'];
        $sent  = PluginPrintgestionNotify::raise($link, self::EVENT_LINK, [
            'entities_id' => (int) $link->fields['entities_id'],
            'recipients'  => [['email' => $email, 'usertype' => NotificationTarget::EXTERNAL_USER]],
            'link'        => (string) $_SESSION[self::SESSION_KEY][$id],
            'client'      => (string) $entity->fields['name'],
            'expires'     => self::formatDate((int) $link->fields['expires_at']),
        ]);
        self::eraseSentMails(['items_id' => $id]);
        $now   = date('Y-m-d H:i:s');
        $error = $sent['ok'] ? '' : self::cleanMailError((string) $sent['error']);
        $DB->update(
            self::getTable(),
            ['date_mod' => $now] + ($sent['ok'] ? ['date_mail' => $now, 'mail_error' => null] : ['mail_error' => $error]),
            ['id' => $id]
        );
        if ($sent['ok']) {
            return ['ok' => true, 'message' => sprintf(__('Lien envoyé à %s.', 'printgestion'), $email)];
        }
        PluginPrintgestionLogger::warning('installlink', sprintf('Mail du lien d\'installation %1$d non parti : %2$s.', $id, $error));
        return ['ok' => false, 'message' => __('Le mail n\'est pas parti. Le lien est prêt : copiez-le ou renvoyez-le.', 'printgestion')];
    }

    /**
     * Vide le corps des mails de lien déjà partis : GLPI garde trente jours une ligne envoyée dans sa file d'attente, et
     * GLPI 11 y écrit le corps en clair. Un mail encore à envoyer n'est pas touché.
     */
    private static function eraseSentMails(array $where = []): void {
        global $DB;

        $DB->update(
            'glpi_queuednotifications',
            ['body_text' => null, 'body_html' => null],
            ['itemtype' => self::class, 'event' => self::EVENT_LINK, 'NOT' => ['sent_time' => null]] + $where
        );
    }

    /**
     * Renvoie le mail d'un lien quand le premier n'est pas parti : lien encore ouvert, et son adresse encore dans la
     * session de son créateur (elle n'existe nulle part ailleurs).
     *
     * @return array comme cancel()
     */
    public static function resend(int $id): array {
        $link = new self();
        if ($id <= 0 || !$link->getFromDB($id) || !Session::haveAccessToEntity((int) $link->fields['entities_id'])) {
            return ['ok' => false, 'message' => __('Lien introuvable.', 'printgestion'), 'entities_id' => null];
        }
        $entities_id = (int) $link->fields['entities_id'];
        $entity      = new Entity();
        $refusal     = match (true) {
            !$entity->getFromDB($entities_id) || self::getState($link->fields, time(), self::hasLinkTag($link->fields, $entity)) !== self::STATE_OPEN
                => __('Ce lien ne sert plus : créez-en un autre.', 'printgestion'),
            empty($link->fields['mail_error'])       => __('Ce mail est déjà parti.', 'printgestion'),
            empty($_SESSION[self::SESSION_KEY][$id]) => __('GLPI ne garde pas le lien : annulez-le et créez-en un autre.', 'printgestion'),
            default                                  => '',
        };
        return ($refusal !== '' ? ['ok' => false, 'message' => $refusal] : self::sendLink($id, $entity)) + ['entities_id' => $entities_id];
    }

    /** Les neuf clés d'un lien, pour Agenttoken::writeBundle(). Aucune version figée : le fichier est fait au téléchargement. */
    private static function getKeys(string $token, string $tag, string $ips): array {
        $keys = [];
        foreach (PluginPrintgestionAgentdeploy::PLATFORM_ASSETS as $platform => $assets) {
            $keys[] = [
                'usage'    => PluginPrintgestionAgenttoken::USAGE_PULL,
                'platform' => $platform,
                'max_uses' => PluginPrintgestionAgenttoken::PULL_MAX,
                'data'     => ['tag' => $tag, 'assets' => array_fill_keys($assets, ['version' => '', 'sha256' => ''])],
            ];
            $keys[] = ['usage' => PluginPrintgestionAgenttoken::USAGE_REPORT, 'platform' => $platform, 'data' => ['tag' => $tag, 'ips' => $ips]];
            $keys[] = ['usage' => PluginPrintgestionAgenttoken::USAGE_ENROLL, 'platform' => $platform, 'data' => []];
        }
        return array_map(static fn(array $key): array => $key + ['token' => self::deriveKey($token, $key['usage'], $key['platform'])], $keys);
    }

    /**
     * Annule un lien et tous ses fichiers, déjà téléchargés compris. L'entité est relue en base, jamais prise du
     * formulaire : sinon on toucherait au lien d'un autre client.
     *
     * @return array ['ok' => bool, 'message' => string, 'entities_id' => ?int (null : lien hors de portée)]
     */
    public static function cancel(int $id): array {
        global $DB;

        $link = new self();
        if ($id <= 0 || !$link->getFromDB($id) || !Session::haveAccessToEntity((int) $link->fields['entities_id'])) {
            return ['ok' => false, 'message' => __('Lien introuvable.', 'printgestion'), 'entities_id' => null];
        }
        $entities_id = (int) $link->fields['entities_id'];
        if (self::getState($link->fields, time(), true) !== self::STATE_OPEN) {
            return ['ok' => false, 'message' => __('Ce lien est déjà terminé : rien à annuler.', 'printgestion'), 'entities_id' => $entities_id];
        }
        // Les clés d'abord : si la suite échouait, les fichiers seraient quand même morts et le lien encore annulable.
        PluginPrintgestionAgenttoken::cancelLink($id);
        $now = date('Y-m-d H:i:s');
        $DB->update(
            self::getTable(),
            ['date_cancel' => $now, 'users_id_cancel' => (int) Session::getLoginUserID(), 'code_hash' => null, 'unlock_hash' => null, 'date_mod' => $now],
            ['id' => $id, 'date_cancel' => null]
        );
        if ($DB->getAffectedRows() === 1) {
            self::history($entities_id, sprintf(__('Lien d\'installation de %s annulé.', 'printgestion'), (string) $link->fields['email']));
        }
        unset($_SESSION[self::SESSION_KEY][$id]);
        return ['ok' => true, 'message' => __('Lien annulé : la page et les fichiers déjà téléchargés ne marchent plus.', 'printgestion'), 'entities_id' => $entities_id];
    }

    /** Un fichier a-t-il déjà été rendu, donc un code vérifié ? Avant, aucune clé du lien ne vaut (Agenttoken::find()). */
    public static function isServed(int $id): bool {
        return (int) (self::reload($id)['downloads'] ?? 0) > 0;
    }

    /** Compte rendu d'installation reçu avec une clé de ce lien : le PC est installé, le lien a fini son travail. */
    public static function markInstalled(int $id, string $computer): void {
        global $DB;

        $row = self::reload($id);
        if ($row === null) {
            return;
        }
        $computer = PluginPrintgestionProbekey::normalizeComputer($computer);
        $now      = date('Y-m-d H:i:s');
        $DB->update(
            self::getTable(),
            ['date_installed' => $now, 'computer' => $computer, 'code_hash' => null, 'unlock_hash' => null, 'date_mod' => $now],
            ['id' => $id, 'date_installed' => null]
        );
        if ($DB->getAffectedRows() === 1) {
            self::history((int) $row['entities_id'], sprintf(__('Installation faite sur « %1$s » avec le lien de %2$s.', 'printgestion'), $computer, (string) $row['email']));
        }
    }

    /** Historique de l'entité : jamais une clé ni un code. Une trace manquante n'arrête rien. */
    private static function history(int $entities_id, string $message): void {
        try {
            Log::history($entities_id, Entity::class, [0, '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::warning('installlink', 'Historique de l\'entité non écrit pour un lien d\'installation.', $e);
        }
    }

    private static function ensureTable(): void {
        PluginPrintgestionSchema::createIfMissing(self::getTable());
    }

    private static function reload(int $id): ?array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    /** Systèmes dont le fichier peut être fait maintenant pour cette entité. */
    private static function getReadyPlatforms(Entity $entity): array {
        return array_values(array_filter(
            array_keys(self::BUILDERS),
            static fn(string $platform): bool => PluginPrintgestionAgentdeploy::getPackageBlockers($entity, $platform) === []
        ));
    }

    /** Efface les liens finis depuis longtemps, comme leurs clés (tâche quotidienne du plugin). */
    public static function purge(): int {
        // Envoi interrompu (serveur mail muet) : GLPI a pu envoyer le mail plus tard, de lui-même.
        self::eraseSentMails();
        return PluginPrintgestionPurge::deleteInBatches(
            self::getTable(),
            ['expires_at' => ['<', time() - PluginPrintgestionAgenttoken::KEEP_DAYS * DAY_TIMESTAMP]],
            'installlink'
        );
    }

    // ── Onglet « Déploiement Agent » de l'entité, bloc 2 ──────────────────────

    /**
     * Bouton « Partager un lien… » et son petit formulaire. Grisé, avec la raison, quand le code ne pourrait pas partir
     * ou qu'aucun fichier n'est prêt ($ready ; la raison est alors déjà écrite au-dessus des boutons).
     */
    public static function getShareButton(int $entities_id, bool $ready): string {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $label  = __('Partager un lien…', 'printgestion');
        $reason = $ready ? self::getMailBlocker() : '';
        if (!$ready || $reason !== '') {
            return "<span><button type='button' class='btn btn-outline-primary' disabled><i class='ti ti-link me-1'></i>" . $esc($label) . '</button>'
                . PluginPrintgestionUi::hint($reason) . '</span>';
        }
        $form = "<form method='post' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/installlink.form.php') . "'>"
            . Html::hidden('entities_id', ['value' => $entities_id])
            . "<label class='form-label' for='pg-lien-mail'>" . $esc(__('Adresse mail du client', 'printgestion')) . '</label>'
            . "<input type='email' class='form-control' id='pg-lien-mail' name='email' maxlength='255' required autocomplete='off'>"
            . "<div class='form-text mb-3'>" . $esc(__('Elle reçoit le lien, puis le code qui débloque le téléchargement.', 'printgestion')) . '</div>'
            . "<label class='form-label' for='pg-lien-ips'>" . $esc(__('Adresses des imprimantes (facultatif)', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Une par ligne, une plage (192.168.1.30-35) ou un réseau (192.168.1.0/24). Proposées d\'avance dans la fenêtre d\'installation.', 'printgestion')) . '</label>'
            . "<textarea class='form-control mb-3' id='pg-lien-ips' name='ips' rows='2' maxlength='" . self::IPS_MAX . "'></textarea>"
            . "<button type='submit' name='add' value='1' data-pg-submit-once='1' class='btn btn-primary'><i class='ti ti-send me-1'></i>" . $esc(__('Envoyer le lien', 'printgestion')) . '</button>'
            . Html::closeForm(false);
        return '<span>' . PluginPrintgestionUi::modalButton($label, __('Partager un lien avec le client', 'printgestion'), $form, ['icon' => 'ti ti-link', 'class' => 'btn btn-outline-primary', 'size' => ''])
            . PluginPrintgestionUi::hint(__('Les messageries bloquent souvent ce fichier en pièce jointe : le lien l\'évite.', 'printgestion')) . '</span>';
    }

    /** Les derniers liens de l'entité et leur état ; rien s'il n'y en a pas. */
    public static function getListHtml(Entity $entity): string {
        global $DB;

        if (!$DB->tableExists(self::getTable())) {
            return '';
        }
        $html = '';
        foreach ($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['entities_id' => (int) $entity->getID(), 'date_creation' => ['>', date('Y-m-d H:i:s', time() - self::LIST_DAYS * DAY_TIMESTAMP)]],
            'ORDER' => ['id DESC'],
            'LIMIT' => self::LIST_MAX,
        ]) as $row) {
            $html .= self::getRowHtml($row, $entity);
        }
        return $html === '' ? '' : "<div class='list-group list-group-flush mb-2'>" . $html . '</div>';
    }

    private static function getRowHtml(array $row, Entity $entity): string {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id      = (int) $row['id'];
        $state   = self::getState($row, time(), self::hasLinkTag($row, $entity));
        $date    = static fn($value): string => Html::convDateTime((string) $value);
        $expires = $date(date('Y-m-d H:i:s', (int) $row['expires_at']));
        [$level, $label] = match (true) {
            $state === self::STATE_CANCELLED => ['info', sprintf(__('Annulé le %s', 'printgestion'), $date($row['date_cancel']))],
            $state === self::STATE_INSTALLED => ['ok', sprintf(__('Installé sur %1$s le %2$s', 'printgestion'), (string) $row['computer'], $date($row['date_installed']))],
            $state === self::STATE_EXPIRED   => ['info', sprintf(__('Expiré le %s', 'printgestion'), $expires)],
            $state === self::STATE_REDO      => ['warning', __('À refaire : le TAG de l\'entité a changé', 'printgestion')],
            !empty($row['date_download'])    => ['info', sprintf(__('Téléchargé le %1$s, valable jusqu\'au %2$s', 'printgestion'), $date($row['date_download']), $expires)],
            default                          => ['info', sprintf(__('En attente, valable jusqu\'au %s', 'printgestion'), $expires)],
        };
        $url   = $state === self::STATE_OPEN ? (string) ($_SESSION[self::SESSION_KEY][$id] ?? '') : '';
        $error = (string) ($row['mail_error'] ?? '');
        if ($error !== '' && in_array($state, [self::STATE_OPEN, self::STATE_REDO], true)) {
            // Lien fini (annulé, expiré, installé) : la raison d'un mail non parti ne sert plus.
            $label .= '. ' . __('Mail non parti', 'printgestion');
            $level  = 'warning';
        } elseif ($error === '' && !empty($row['date_mail'])) {
            $label .= '. ' . sprintf(__('Mail envoyé le %s', 'printgestion'), $date($row['date_mail']));
        }
        $form   = static fn(string $button): string => "<form method='post' class='d-inline' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/installlink.form.php') . "'>"
            . Html::hidden('id', ['value' => $id]) . $button . Html::closeForm(false);
        // Raison du serveur mail, longue et technique : en bulle.
        $action = $level === 'warning' && $error !== '' ? "<span class='me-2'>" . PluginPrintgestionUi::hint($error) . '</span>' : '';
        if ($url !== '' && $error !== '') {
            $action .= $form("<button type='submit' name='resend' value='1' data-pg-submit-once='1' class='btn btn-sm btn-outline-primary me-1'>"
                . "<i class='ti ti-send me-1'></i>" . $esc(__('Renvoyer', 'printgestion')) . '</button>');
        }
        if ($state === self::STATE_OPEN || $state === self::STATE_REDO) {
            $action .= $form("<button type='submit' name='cancel' value='1' data-pg-submit-once='1' class='btn btn-sm btn-ghost-secondary' onclick=\"return confirm(" . $esc(json_encode(__('Annuler ce lien ? La page et les fichiers déjà téléchargés ne marcheront plus.', 'printgestion'))) . ");\">"
                . "<i class='ti ti-x me-1'></i>" . $esc(__('Annuler', 'printgestion')) . '</button>');
        }
        $html = PluginPrintgestionUi::statusRow($level, (string) $row['email'] . ' — ' . $label, $action);
        if ($url !== '') {
            // Champ « copier » natif de GLPI (js/clipboard.js) : le clic copie et l'icône le confirme.
            $html .= "<div class='list-group-item px-0 pt-0 border-0 d-flex align-items-center gap-2'>"
                . "<div class='copy_to_clipboard_wrapper pg-copy flex-fill'><input type='text' readonly class='form-control form-control-sm' id='pg-lien-{$id}' value='" . $esc($url) . "' aria-label='" . $esc(__('Lien à donner au client', 'printgestion')) . "'></div>"
                . "<button type='button' class='btn btn-sm btn-outline-primary' onclick=\"document.getElementById('pg-lien-{$id}').click();\"><i class='ti ti-copy me-1'></i>" . $esc(__('Copier le lien', 'printgestion')) . '</button>'
                . PluginPrintgestionUi::hint(__('Affiché pendant votre session seulement : GLPI ne garde pas le lien.', 'printgestion')) . '</div>';
        }
        return $html;
    }

    // ── Page du client (front/installlink.php) ────────────────────────────────

    /**
     * Répond à la page du client. Une simple ouverture (GET) n'a aucun effet : les robots des messageries ouvrent les
     * liens avant leur destinataire. Seuls les boutons agissent, par POST.
     *
     * @return array ['status' => int, 'html' => string], ou ['file' => ['content', 'filename']]
     */
    public static function respond(string $token, bool $posted, array $post): array {
        $page  = static fn(string $view, array $data = [], int $status = 200): array => ['status' => $status, 'html' => self::renderPage($view, $data)];
        $field = static fn(string $name): string => is_string($post[$name] ?? null) ? $post[$name] : '';
        $row   = self::findByToken($token);
        if ($row === null) {
            return $page('unknown', [], 404);
        }
        $entity = new Entity();
        $ready  = $entity->getFromDB((int) $row['entities_id']) && self::hasLinkTag($row, $entity)
            ? self::getReadyPlatforms($entity)
            : [];
        $data   = [
            'token'     => $token,
            'client'    => (string) ($entity->fields['name'] ?? ''),
            'expires'   => self::formatDate((int) $row['expires_at']),
            'installed' => empty($row['date_installed']) ? '' : self::formatDate((int) strtotime((string) $row['date_installed'])),
            'email'     => self::maskEmail((string) $row['email']),
            'ready'     => $ready,
        ];
        $state = self::getState($row, time(), $ready !== []);
        if ($state === self::STATE_REDO) {
            PluginPrintgestionLogger::info('installlink', sprintf('Lien d\'installation %1$d ouvert, rien n\'est rendu : TAG ou déploiement de l\'entité %2$d changé.', (int) $row['id'], (int) $row['entities_id']));
        }
        if ($state !== self::STATE_OPEN) {
            return $page($state, $data);
        }

        switch ($posted ? $field('do') : '') {
            case 'code':
                $data['message'] = self::sendCode($row, $token);
                break;
            case 'verify':
                [$unlock, $data['message']] = self::verifyCode($row, $token, $field('code'));
                if ($unlock !== '') {
                    return $page('download', ['unlock' => $unlock] + $data);
                }
                break;
            case 'file':
                $platform = $field('os');
                if (!isset(self::BUILDERS[$platform]) || !self::isUnlocked($row, $field('unlock'), time())) {
                    $data['message'] = ['error', __('Le temps de téléchargement est passé : demandez un nouveau code.', 'printgestion')];
                    break;
                }
                $file = in_array($platform, $ready, true) ? self::buildFile($row, $token, $entity, $platform) : null;
                if ($file !== null) {
                    return ['file' => $file];
                }
                $data['message'] = ['error', __('Le fichier n\'a pas pu être préparé. Appelez votre technicien.', 'printgestion')];
                return $page('download', ['unlock' => $field('unlock')] + $data);
        }
        $row = self::reload((int) $row['id']) ?? $row;
        return $page(self::isCodePending($row, time()) ? 'code' : 'start', $data);
    }

    private static function findByToken(string $token): ?array {
        global $DB;

        if (!PluginPrintgestionAgenttoken::isWellFormed($token)) {
            return null;
        }
        self::ensureTable();
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['token_hash' => hash('sha256', $token)], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    /**
     * Envoie un nouveau code, qui remplace le précédent. La place est prise avant l'envoi, sur le compteur lu : deux
     * demandes simultanées ne font partir qu'un mail.
     *
     * @return array [niveau, message] pour la page
     */
    private static function sendCode(array $row, string $token): array {
        global $DB;

        $now = time();
        if ((int) $row['codes_sent'] >= self::CODES_MAX) {
            return ['error', __('Trop de codes demandés pour ce lien. Appelez votre technicien.', 'printgestion')];
        }
        $wait = (int) $row['code_last'] + self::CODE_WAIT - $now;
        if ($wait > 0) {
            return ['info', sprintf(__('Un code vient d\'être envoyé. Pour en recevoir un autre, attendez %d secondes.', 'printgestion'), $wait)];
        }
        $id   = (int) $row['id'];
        $code = sprintf('%06d', random_int(0, 999999));
        $hash = self::hashCode($token, $code);
        $DB->update(
            self::getTable(),
            ['code_hash' => $hash, 'code_expires' => $now + self::CODE_TTL, 'code_tries' => 0, 'code_last' => $now, 'codes_sent' => (int) $row['codes_sent'] + 1],
            ['id' => $id, 'codes_sent' => (int) $row['codes_sent'], 'code_last' => (int) $row['code_last'], 'date_cancel' => null, 'date_installed' => null]
        );
        if ($DB->getAffectedRows() !== 1) {
            return ['info', __('Un code vient d\'être envoyé.', 'printgestion')];
        }
        $link = new self();
        $link->getFromDB($id);
        $sent = PluginPrintgestionNotify::raise($link, self::EVENT, [
            'entities_id' => (int) $row['entities_id'],
            'recipients'  => [['email' => (string) $row['email'], 'usertype' => NotificationTarget::EXTERNAL_USER]],
            'code'        => $code,
        ]);
        if ($sent['ok']) {
            return ['ok', __('Code envoyé. Regardez aussi dans les courriers indésirables.', 'printgestion')];
        }
        // Personne n'a ce code : annulé, pas compté, et une nouvelle demande est possible tout de suite.
        $DB->update(
            self::getTable(),
            ['code_hash' => null, 'code_expires' => 0, 'code_last' => 0, 'codes_sent' => (int) $row['codes_sent']],
            ['id' => $id, 'code_hash' => $hash]
        );
        PluginPrintgestionLogger::warning('installlink', sprintf('Code du lien d\'installation %1$d non envoyé : %2$s.', $id, (string) $sent['error']));
        return ['error', __('Le code n\'est pas parti. Réessayez ou appelez votre technicien.', 'printgestion')];
    }

    /**
     * Compare un code saisi à celui qui est en attente. L'essai est compté avant la comparaison, et un seul par valeur
     * lue du compteur : envoyer cent codes à la fois ne donne pas cent essais.
     *
     * Un code accepté vaut encore jusqu'à sa fin ou son dernier essai : sur un double-clic ou une page rechargée, le
     * navigateur n'affiche que la dernière réponse, et c'est elle qui doit débloquer.
     *
     * @return array [jeton de déblocage ('' : refusé), [niveau, message]]
     */
    private static function verifyCode(array $row, string $token, string $input): array {
        global $DB;

        $refuse = static fn(string $message): array => ['', ['error', $message]];
        $code   = (string) preg_replace('/\s+/', '', $input);
        if (preg_match('/^\d{6}$/D', $code) !== 1) {
            return $refuse(__('Le code a 6 chiffres.', 'printgestion'));
        }
        for ($try = 0; $try < PluginPrintgestionAgenttoken::WRITE_TRIES; $try++) {
            if ($row === null || !self::isCodePending($row, time())) {
                return $refuse((int) ($row['code_tries'] ?? 0) >= self::CODE_TRIES
                    ? __('Trop d\'essais. Demandez un nouveau code.', 'printgestion')
                    : __('Ce code n\'est plus valable. Demandez-en un nouveau.', 'printgestion'));
            }
            $id    = (int) $row['id'];
            $tries = (int) $row['code_tries'] + 1;
            $DB->update(self::getTable(), ['code_tries' => $tries], ['id' => $id, 'code_hash' => $row['code_hash'], 'code_tries' => $tries - 1]);
            if ($DB->getAffectedRows() !== 1) {
                $row = self::reload($id);
                continue; // un autre essai, ou un nouveau code, est passé entre la lecture et l'écriture
            }
            if (!hash_equals((string) $row['code_hash'], self::hashCode($token, $code))) {
                $left = self::CODE_TRIES - $tries;
                return $refuse($left > 0
                    ? sprintf(_n('Code faux. Il reste %d essai.', 'Code faux. Il reste %d essais.', $left, 'printgestion'), $left)
                    : __('Trop d\'essais. Demandez un nouveau code.', 'printgestion'));
            }
            $unlock = PluginPrintgestionAgenttoken::newToken();
            $DB->update(
                self::getTable(),
                ['unlock_hash' => hash('sha256', $unlock), 'unlock_expires' => time() + self::UNLOCK_TTL],
                // « code_tries » : une demande plus récente a déjà posé, ou va poser, son propre déblocage.
                ['id' => $id, 'code_hash' => $row['code_hash'], 'code_tries' => $tries, 'date_cancel' => null]
            );
            if ($DB->getAffectedRows() === 1) {
                return [$unlock, ['ok', __('Code accepté.', 'printgestion')]];
            }
            break;
        }
        return $refuse(__('Le code n\'a pas pu être vérifié. Réessayez.', 'printgestion'));
    }

    /** Le fichier d'un système, avec les clés du lien, ou null (raison au journal). Compté avant d'être rendu. */
    private static function buildFile(array $row, string $token, Entity $entity, string $platform): ?array {
        global $DB;

        $id     = (int) $row['id'];
        $refuse = static function (string $reason) use ($id, $platform): null {
            PluginPrintgestionLogger::warning('installlink', sprintf('Lien d\'installation %1$d, fichier %2$s non rendu : %3$s.', $id, $platform, $reason));
            return null;
        };
        if ((int) $row['downloads'] >= self::DOWNLOADS_MAX) {
            return $refuse(sprintf('%d fichiers déjà rendus', self::DOWNLOADS_MAX));
        }
        $keys = ['expires' => (int) $row['expires_at'], 'ips' => (string) ($row['ips'] ?? '')];
        foreach ([PluginPrintgestionAgenttoken::USAGE_PULL, PluginPrintgestionAgenttoken::USAGE_REPORT, PluginPrintgestionAgenttoken::USAGE_ENROLL] as $usage) {
            $keys[$usage] = self::deriveKey($token, $usage, $platform);
        }
        $package = PluginPrintgestionAgentdeploy::{self::BUILDERS[$platform]}($entity, $keys);
        if (empty($package['ok'])) {
            return $refuse(implode(' ', (array) ($package['errors'] ?? [])));
        }
        $now = date('Y-m-d H:i:s');
        for ($try = 0; $try < PluginPrintgestionAgenttoken::WRITE_TRIES && $row !== null && (int) $row['downloads'] < self::DOWNLOADS_MAX; $try++) {
            $DB->update(
                self::getTable(),
                ['downloads' => (int) $row['downloads'] + 1, 'platform' => $platform, 'date_download' => $row['date_download'] ?? $now, 'date_mod' => $now],
                ['id' => $id, 'downloads' => (int) $row['downloads'], 'date_cancel' => null, 'date_installed' => null]
            );
            if ($DB->getAffectedRows() === 1) {
                if ((int) $row['downloads'] === 0) {
                    self::history((int) $row['entities_id'], sprintf(
                        __('Fichier d\'installation (%1$s) téléchargé avec le lien de %2$s.', 'printgestion'),
                        PluginPrintgestionAgentdeploy::getPlatforms()[$platform],
                        (string) $row['email']
                    ));
                }
                return ['content' => (string) $package['content'], 'filename' => (string) $package['filename']];
            }
            $row = self::reload($id);
        }
        return $refuse('lien annulé, terminé ou trop utilisé entre-temps');
    }

    /**
     * La page que le client voit : autonome (aucun élément de GLPI, il n'est pas connecté), sans script. Elle ne montre ni
     * TAG, ni arborescence, ni adresse d'imprimante.
     *
     * @param string $view 'start' (demander un code), 'code' (le saisir), 'download' (fichier débloqué), un état fini du
     *                     lien (STATE_*), 'unknown' ou 'trouble' (erreur du serveur)
     * @param array  $data token, client, expires, installed, email (masqué), ready (systèmes prêts), unlock,
     *                     message [niveau, texte]
     */
    public static function renderPage(string $view, array $data = []): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $form = static fn(string $do, string $inner): string => "<form method='post' action='installlink.php?t=" . $esc(rawurlencode((string) $data['token'])) . "' autocomplete='off'>"
            . "<input type='hidden' name='do' value='" . $do . "'>" . $inner . '</form>';
        $title = __('Installation du suivi de vos imprimantes', 'printgestion');
        $body  = '';

        if (in_array($view, ['start', 'code', 'download'], true)) {
            $body .= "<p class='lead'>" . $esc($data['client']) . "</p><p class='muted'>" . $esc(sprintf(__('Lien valable jusqu\'au %s, pour un seul PC.', 'printgestion'), $data['expires'])) . '</p>';
            if (self::isMobile()) {
                $body .= "<div class='info'>" . $esc(__('Ouvrez ce lien sur le PC qui restera allumé, sur le réseau des imprimantes.', 'printgestion')) . '</div>';
            } else {
                if (isset($data['message'])) {
                    $body .= "<div class='" . $data['message'][0] . "' role='status'>" . $esc($data['message'][1]) . '</div>';
                }
                $body .= match ($view) {
                    'start'    => '<p>' . $esc(__('Ouvrez cette page sur le PC qui restera allumé, sur le réseau des imprimantes.', 'printgestion')) . '</p>'
                        . $form('code', '<button>' . $esc(__('Recevoir mon code', 'printgestion')) . '</button>')
                        . "<p class='muted'>" . $esc(sprintf(__('Le code part à %s.', 'printgestion'), $data['email'])) . '</p>',
                    'code'     => $form('verify', "<label for='code'>" . $esc(sprintf(__('Code reçu à %s', 'printgestion'), $data['email'])) . '</label>'
                            . "<input id='code' name='code' type='text' inputmode='numeric' autocomplete='one-time-code' maxlength='7' required autofocus>"
                            . "<p class='muted'>" . $esc(__('Il est valable 15 minutes.', 'printgestion')) . '</p>'
                            . '<button>' . $esc(__('Valider', 'printgestion')) . '</button>')
                        . $form('code', "<button class='second'>" . $esc(__('Recevoir un autre code', 'printgestion')) . '</button>'),
                    'download' => self::renderDownload($data, $form),
                };
            }
        } else {
            $again = ' ' . __('Demandez un nouveau lien à votre technicien.', 'printgestion');
            [$class, $text] = match ($view) {
                self::STATE_INSTALLED => ['ok', sprintf(__('L\'installation a été faite le %s. Vous n\'avez plus rien à faire.', 'printgestion'), $data['installed'])],
                self::STATE_EXPIRED   => ['info', sprintf(__('Ce lien a expiré le %s.', 'printgestion'), $data['expires']) . $again],
                self::STATE_CANCELLED => ['info', __('Ce lien a été annulé.', 'printgestion') . $again],
                self::STATE_REDO      => ['info', __('Ce lien n\'est plus à jour.', 'printgestion') . $again],
                'trouble'             => ['error', __('La page ne répond pas pour le moment. Réessayez dans quelques minutes.', 'printgestion')],
                default               => ['info', __('Ce lien n\'est pas reconnu. Vérifiez qu\'il est complet.', 'printgestion') . $again],
            };
            $body .= "<div class='" . $class . "'>" . $esc($text) . '</div>';
        }

        // Un guillemet ou un « ? » ne passe pas seul à la ligne suivante.
        $body = str_replace(['« ', ' »', ' ?'], ["«\u{A0}", "\u{A0}»", "\u{A0}?"], $body);
        return "<!doctype html><html lang='fr'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width, initial-scale=1'>"
            . "<meta name='robots' content='noindex, nofollow'><title>" . $esc($title) . '</title><style>'
            . 'body{margin:0;background:#f3f4f6;color:#1f2937;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,Arial,sans-serif}'
            . 'main{max-width:560px;margin:0 auto;padding:16px}.card{background:#fff;border-radius:10px;padding:22px;box-shadow:0 1px 3px rgba(0,0,0,.12)}'
            . 'h1{font-size:22px;margin:0 0 14px;color:#1d4ed8}.lead{font-size:18px;font-weight:600;margin:0}.muted{color:#6b7280}.small{font-size:14px;margin-top:22px}'
            . 'p{margin:0 0 12px}label{display:block;margin:12px 0 4px;font-weight:600}ol{margin:16px 0 0;padding-left:22px}li{margin:0 0 8px}'
            . 'input[type=text]{width:100%;box-sizing:border-box;padding:10px;border:1px solid #d1d5db;border-radius:6px;font:inherit;font-size:24px;letter-spacing:6px;text-align:center}'
            . 'button{margin:8px 0 12px;width:100%;padding:12px;border:0;border-radius:6px;background:#2563eb;color:#fff;font:inherit;font-weight:600;cursor:pointer}'
            . 'button.second{background:#fff;color:#2563eb;border:1px solid #bfdbfe}'
            . 'details{border-top:1px solid #e5e7eb;margin-top:16px;padding-top:12px}summary{cursor:pointer;color:#374151}details>*:not(summary){margin-top:12px}'
            . '.ok,.info,.error{padding:12px;border-radius:6px;margin:0 0 12px;border:1px solid}'
            . '.ok{background:#f0fdf4;border-color:#bbf7d0;color:#166534}.info{background:#eff6ff;border-color:#bfdbfe;color:#1e40af}.error{background:#fef2f2;border-color:#fecaca;color:#991b1b}'
            . "</style></head><body><main><div class='card'><h1>" . $esc($title) . '</h1>' . $body
            . "<p class='muted small'>" . $esc(__('Vous n\'attendiez pas ce lien ? N\'installez rien.', 'printgestion')) . '</p></div></main></body></html>';
    }

    /** Fichier du système de ce PC et ses étapes ; les autres systèmes repliés, chacun avec les siennes. */
    private static function renderDownload(array $data, Closure $form): string {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $labels = PluginPrintgestionAgentdeploy::getPlatforms();
        $block  = static fn(string $platform): string => $form('file', "<input type='hidden' name='unlock' value='" . $esc($data['unlock']) . "'><input type='hidden' name='os' value='" . $platform . "'>"
                . '<button>' . $esc(sprintf(__('Télécharger pour %s', 'printgestion'), $labels[$platform])) . '</button>')
            . '<ol><li>' . implode('</li><li>', array_map($esc, self::getSteps($platform))) . '</li></ol>';

        $mine = PluginPrintgestionAgentdeploy::getVisitorPlatform();
        $html = in_array($mine, $data['ready'], true)
            ? $block($mine)
            : "<div class='info'>" . $esc(sprintf(__('Pas de fichier prêt pour %s. Appelez votre technicien.', 'printgestion'), $labels[$mine])) . '</div>';
        if ($mine === 'windows') {
            $html .= '<details><summary>' . $esc(__('Windows bloque le fichier ?', 'printgestion')) . '</summary><p>'
                . $esc(__('Ne changez aucun réglage de protection : appelez votre technicien, il finira avec vous.', 'printgestion')) . '</p></details>';
        }
        foreach (array_diff($data['ready'], [$mine]) as $platform) {
            $html .= '<details><summary>' . $esc(sprintf(__('Le PC est sous %s', 'printgestion'), $labels[$platform])) . '</summary><div>' . $block($platform) . '</div></details>';
        }
        return $html;
    }

    /** Ce que le client fait du fichier, dans l'ordre. Le début du nom du fichier suffit à le reconnaître. */
    private static function getSteps(string $platform): array {
        if ($platform === 'windows') {
            $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
            return [
                match (true) {
                    str_contains($agent, 'Edg/')    => __('Edge peut retenir le fichier INSTALLER-GLPI-AGENT… : dans la liste des téléchargements, bouton « … », puis « Conserver », « Afficher plus » et « Conserver quand même ». Seulement pour ce fichier.', 'printgestion'),
                    str_contains($agent, 'Chrome/') => __('Chrome peut retenir le fichier INSTALLER-GLPI-AGENT… : dans la liste des téléchargements, choisissez « Conserver ». Seulement pour ce fichier.', 'printgestion'),
                    default                         => __('Si le navigateur retient le fichier INSTALLER-GLPI-AGENT…, choisissez de le conserver. Seulement ce fichier.', 'printgestion'),
                },
                __('Ouvrez le fichier. Windows demande une confirmation : « Exécuter », puis « Oui ».', 'printgestion'),
                __('Le mot de passe d\'un administrateur du PC peut être demandé.', 'printgestion'),
                __('Dans la fenêtre qui s\'ouvre, cliquez sur « Suivant », puis sur « Installer » à la dernière page.', 'printgestion'),
            ];
        }
        return array_merge(
            $platform === 'macos'
                ? [__('Ne double-cliquez pas sur le fichier. Ouvrez Terminal (Applications, puis Utilitaires).', 'printgestion')]
                : [__('Ouvrez un terminal.', 'printgestion')],
            [
                __('Tapez « sudo sh » puis une espace, sans valider.', 'printgestion'),
                __('Glissez le fichier installer-glpi-agent… dans la fenêtre, puis appuyez sur Entrée.', 'printgestion'),
                __('Tapez le mot de passe administrateur, puis Entrée : rien ne s\'affiche pendant la saisie, c\'est normal.', 'printgestion'),
            ]
        );
    }

    /** Téléphone ou tablette : le fichier n'y servirait à rien. */
    private static function isMobile(): bool {
        return preg_match('/Android|iPhone|iPad|iPod|Windows Phone|Mobile/i', (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')) === 1;
    }
}
