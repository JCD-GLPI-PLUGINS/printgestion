<?php
/**
 * PluginPrintgestionNotify — les mails du plugin sont des notifications natives de GLPI.
 *
 * Chaque circuit (alerte toner, commande aux Achats, planification, courtoisie client, suivi de colis, rappel
 * d'installation) est un événement d'un objet du plugin : sa notification, son gabarit et ses destinataires se
 * règlent dans Configuration → Notifications, comme pour tout GLPI (NotificationTarget, NotificationTemplate,
 * QueuedNotification). Ce que le plugin garde, parce que ses écrans en dépendent :
 *   - ses rôles (Planification, Achats, Commercial), proposés comme destinataires « Rôle … (Print Gestion) » et
 *     résolus au moment de l'envoi depuis Configuration → Print Gestion → Rôles & notifications ;
 *   - l'envoi immédiat, avec un résultat connu de l'appelant : les messages passent par la file d'attente native,
 *     partent tout de suite (getEventsToSendImmediately()) et raise() relit la file juste après ;
 *   - le renvoi à la main : un message que GLPI n'a pas pu remettre est retiré de la file — elle le renverrait
 *     d'elle-même plus tard, et une commande partirait deux fois — et l'appelant garde sa commande « non
 *     transmise », son alerte « non envoyée », son rappel pour le prochain passage ;
 *   - la pièce jointe par les documents natifs : le fichier Gesconso archivé est un Document rattaché à la
 *     commande, la notification l'attache (attach_documents) ;
 *   - le regroupement par passage (alerte toner, rappel) : un événement sur un objet vide, la liste en option,
 *     comme les alertes de cartouches de GLPI (NotificationTargetCartridgeItem).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionNotify {

    /** Destinataires spécifiques du plugin (Notification::USER_TYPE) : identifiants réservés au plugin. */
    const ROLE_PLANIF     = 7311;
    const ROLE_ACHAT      = 7312;
    const ROLE_COMMERCIAL = 7313;
    const PRINTER_USER    = 7314;
    /** beta5 : rôle Technicien (groupe réglé dans la configuration, comme les trois autres). */
    const ROLE_TECHNICIEN = 7315;
    /** beta5 : rôles choisis au moment du transfert d'une alerte ($options['roles']). */
    const TRANSFER_ROLES  = 7316;
    /** beta5 : destinataires passés par l'appelant ($options['recipients']) : envoi programmé, contact d'un relevé. */
    const GIVEN_RECIPIENTS = 7317;

    const ROLES = [
        self::ROLE_PLANIF     => 'planif',
        self::ROLE_ACHAT      => 'achat',
        self::ROLE_COMMERCIAL => 'commercial',
        self::ROLE_TECHNICIEN => 'technicien',
    ];

    const COMMENT = 'Created by plugin printgestion';

    /** @var array<int, string[]> langues des gabarits d'une notification, par identifiant de notification */
    private static array $languages = [];

    /**
     * Mails dont le modèle se choisit dans la configuration du plugin : événement → balise sans laquelle le mail ne sert
     * à rien au client (setTemplate() refuse un modèle qui ne la porte pas).
     */
    const CHOSEN_TEMPLATES = [
        'installlink_send' => '##printgestion.link##',
        'installlink_code' => '##printgestion.code##',
    ];

    /** Gabarit (champ de configuration) → objet dont il notifie les événements. */
    public static function getTemplateTypes(): array {
        return [
            'gabarit_planif'       => PluginPrintgestionPurchaseorder::class,
            'gabarit_planif_group' => PluginPrintgestionPurchaseorder::class,
            'gabarit_achat'        => PluginPrintgestionPurchaseorder::class,
            'gabarit_courtoisie'   => PluginPrintgestionPurchaseorder::class,
            'gabarit_commercial'   => PluginPrintgestionAlert::class,
            'gabarit_suivi'        => PluginPrintgestionExpedition::class,
            'gabarit_rappel'       => PluginPrintgestionExpedition::class,
            'gabarit_transfert'      => PluginPrintgestionAlert::class,
            'gabarit_compteurs'      => PluginPrintgestionBillingschedule::class,
            'gabarit_releve_client'  => PluginPrintgestionReadingrequest::class,
            'gabarit_releve_relance' => PluginPrintgestionReadingrequest::class,
            'gabarit_lien_code'      => PluginPrintgestionInstalllink::class,
            'gabarit_lien'           => PluginPrintgestionInstalllink::class,
        ];
    }

    /**
     * Les modèles de mail du plugin (textes : hook.php), avec leur numéro en base, dans l'ordre de hook.php. « id » : le
     * modèle que sa notification emploie s'il vient du plugin (celui d'origine ou sa copie), sinon celui d'origine, 0 s'il
     * n'y en a plus. « ids » : tous ses exemplaires, une base peut en avoir plusieurs du même nom.
     *
     * @return array<string,array> clé de plugin_printgestion_template_definitions() => modèle (PluginPrintgestionMailtemplate)
     */
    public static function mailDefs(): array {
        global $DB;

        if (!function_exists('plugin_printgestion_template_definitions')) {
            include_once dirname(__DIR__) . '/hook.php';
        }
        $defs   = plugin_printgestion_template_definitions();
        $names  = array_column($defs, 'name');
        $events = [];
        foreach (self::getCircuits() as $event => $circuit) {
            $events[$circuit['gabarits'][0]] = $event;
        }
        // Les autres modèles portent le nom de leur événement.
        $events += array_combine(array_keys($defs), array_keys($defs));
        $own = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['comment' => self::COMMENT], 'ORDER' => ['id']]) as $row) {
            $own[(int) $row['id']] = (string) $row['name'];
        }
        // Modèle employé par la notification de chaque événement : celle qui envoie d'abord.
        $used = [];
        foreach ($DB->request([
            'SELECT'     => ['n.event', 'n.itemtype', 'nt.notificationtemplates_id'],
            'FROM'       => 'glpi_notifications AS n',
            'INNER JOIN' => ['glpi_notifications_notificationtemplates AS nt' => ['ON' => ['nt' => 'notifications_id', 'n' => 'id']]],
            'WHERE'      => ['n.event' => array_values($events), 'nt.mode' => Notification_NotificationTemplate::MODE_MAIL],
            'ORDER'      => ['n.is_active DESC', 'n.id', 'nt.id'],
        ]) as $row) {
            if (str_starts_with((string) $row['itemtype'], 'PluginPrintgestion')) {
                $used[(string) $row['event']] ??= (int) $row['notificationtemplates_id'];
            }
        }
        foreach ($defs as $key => $def) {
            $ids    = array_keys($own, $def['name'], true);
            $chosen = $used[$events[$key]] ?? 0;
            // Une copie choisie compte ; le modèle d'un autre mail du plugin, non.
            if (isset($own[$chosen]) && !in_array($chosen, $ids, true) && !in_array($own[$chosen], $names, true)) {
                $ids[] = $chosen;
            }
            $defs[$key] += [
                'id'    => in_array($chosen, $ids, true) ? $chosen : ($ids[0] ?? 0),
                'ids'   => $ids,
                'label' => str_replace('Print Gestion - ', '', $def['name']),
                'text'  => PluginPrintgestionMailtemplate::text($def['html']),
            ];
        }
        return $defs;
    }

    /**
     * Chaque modèle encore dans un texte livré avant reçoit le texte actuel, sur place ; un modèle modifié par
     * l'administrateur garde le sien. Sans effet une fois fait. Toutes les traductions sont lues : GLPI envoie d'abord
     * celle de la langue du destinataire.
     *
     * @return int traductions mises à jour
     */
    public static function upgradeTemplates(): int {
        global $DB;

        $updated = 0;
        foreach (self::mailDefs() as $def) {
            if ($def['ids'] === []) {
                continue;
            }
            foreach ($DB->request(['FROM' => 'glpi_notificationtemplatetranslations', 'WHERE' => ['notificationtemplates_id' => $def['ids']], 'ORDER' => ['id']]) as $row) {
                $print = PluginPrintgestionMailtemplate::fingerprint((string) $row['subject'], (string) $row['content_html']);
                if (in_array($print, $def['previous'], true) && (new NotificationTemplateTranslation())->update([
                    'id'           => (int) $row['id'],
                    'subject'      => $def['subject'],
                    'content_html' => $def['html'],
                    'content_text' => $def['text'],
                ])) {
                    $updated++;
                }
            }
        }
        return $updated;
    }

    /**
     * Un mail du plugin part toujours avec un texte : un modèle supprimé (GLPI retire alors son lien avec la notification)
     * est recréé avec le texte du plugin et relié ; un modèle du plugin entièrement vidé reprend ce texte. Un modèle qui
     * a encore un texte, un modèle de l'administrateur et l'état actif ou non de la notification ne changent pas.
     *
     * @param string $event événement qui va être envoyé, vide pour tous (« Mettre à jour »)
     */
    public static function repairTemplates(string $event = ''): void {
        global $DB;

        try {
            $broken = [];
            $ready  = [];
            foreach ($DB->request([
                'SELECT'    => ['n.id', 'n.event', 'n.itemtype', 'nt.mode', 'nt.notificationtemplates_id', 't.content_html', 't.content_text'],
                'FROM'      => 'glpi_notifications AS n',
                'LEFT JOIN' => [
                    'glpi_notifications_notificationtemplates AS nt' => ['ON' => ['nt' => 'notifications_id', 'n' => 'id']],
                    'glpi_notificationtemplatetranslations AS t'     => ['ON' => ['t' => 'notificationtemplates_id', 'nt' => 'notificationtemplates_id']],
                ],
                'WHERE'     => ['n.itemtype' => ['LIKE', 'PluginPrintgestion%']] + ($event === '' ? [] : ['n.event' => $event]),
            ]) as $row) {
                // Une notification sans mail mais avec un autre mode (navigateur) est un choix : elle reste ainsi.
                if (trim($row['content_html'] . $row['content_text']) !== '' || !in_array($row['mode'], [null, Notification_NotificationTemplate::MODE_MAIL], true)) {
                    $ready[(int) $row['id']] = true;
                }
                $broken[(int) $row['id']] = $row;
            }
            $broken = array_diff_key($broken, $ready);
            if ($broken === []) {
                return;
            }
            $defs     = self::mailDefs();
            $circuits = self::getCircuits();
            foreach ($broken as $notifications_id => $row) {
                $def    = $defs[$circuits[$row['event']]['gabarits'][0] ?? $row['event']] ?? null;
                $linked = (int) $row['notificationtemplates_id'];
                if ($def === null || ($linked > 0 && !in_array($linked, $def['ids'], true))) {
                    continue;
                }
                $templates_id = $linked ?: ($def['id'] ?: PluginPrintgestionMailtemplate::create($def['name'], $row['itemtype'], self::COMMENT, $def));
                if ($templates_id <= 0) {
                    continue;
                }
                $text = PluginPrintgestionMailtemplate::translation($templates_id);
                if ($text === null) {
                    (new NotificationTemplateTranslation())->add([
                        'notificationtemplates_id' => $templates_id,
                        'language'                 => '',
                        'subject'                  => $def['subject'],
                        'content_html'             => $def['html'],
                        'content_text'             => $def['text'],
                    ]);
                } elseif (trim($text['content_html'] . $text['content_text']) === '') {
                    PluginPrintgestionMailtemplate::write(['id' => $templates_id] + $def);
                }
                if ($linked <= 0) {
                    (new Notification_NotificationTemplate())->add([
                        'notifications_id'         => $notifications_id,
                        'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
                        'notificationtemplates_id' => $templates_id,
                    ]);
                }
                PluginPrintgestionLogger::info('notifications', sprintf('Modèle du mail « %s » absent ou vide : remis avec le texte du plugin.', $def['label']));
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::warning('notifications', 'Modèles des mails non vérifiés : ' . $e->getMessage());
        }
    }

    /**
     * Les circuits : événement → objet, nom de la notification, gabarits par ordre de préférence (le premier
     * choisi dans la configuration), destinataires posés à la création, pièces jointes. Un circuit était actif
     * quand son gabarit était choisi : la notification est créée dans le même état.
     */
    public static function getCircuits(): array {
        $author = PluginPrintgestionNotificationTargetPurchaseorder::AUTHOR;
        return [
            'toner_alert' => [
                'itemtype' => PluginPrintgestionAlert::class,
                'name'     => 'Print Gestion - Alerte toner (commercial)',
                'label'    => __('Alerte toner : information commerciale, un mail par passage de la tâche', 'printgestion'),
                'gabarits' => ['gabarit_commercial'],
                'targets'  => [self::ROLE_COMMERCIAL],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
            ],
            'purchaseorder_sent' => [
                'itemtype' => PluginPrintgestionPurchaseorder::class,
                'name'     => 'Print Gestion - Commande aux Achats',
                'label'    => __('Commande aux Achats, fichier Gesconso joint, auteur en copie', 'printgestion'),
                'gabarits' => ['gabarit_achat'],
                'targets'  => [self::ROLE_ACHAT, $author],
                'attach'   => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'always'   => true,
            ],
            'purchaseorder_planif' => [
                'itemtype' => PluginPrintgestionPurchaseorder::class,
                'name'     => 'Print Gestion - Cartouche à expédier (planification)',
                'label'    => __('Cartouche à expédier : planification, auteur en copie (une seule cartouche)', 'printgestion'),
                'gabarits' => ['gabarit_planif'],
                'targets'  => [self::ROLE_PLANIF, $author],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
            ],
            'purchaseorder_planif_group' => [
                'itemtype' => PluginPrintgestionPurchaseorder::class,
                'name'     => 'Print Gestion - Cartouches à expédier, envoi groupé (planification)',
                'label'    => __('Cartouches à expédier : planification, auteur en copie, fichier Gesconso joint (plusieurs cartouches)', 'printgestion'),
                'gabarits' => ['gabarit_planif_group', 'gabarit_planif'],
                'targets'  => [self::ROLE_PLANIF, $author],
                'attach'   => NotificationSetting::ATTACH_ALL_DOCUMENTS,
            ],
            'purchaseorder_courtesy' => [
                'itemtype' => PluginPrintgestionPurchaseorder::class,
                'name'     => 'Print Gestion - Courtoisie client',
                'label'    => __('Courtoisie client : cartouche(s) en cours d\'envoi, au contact de chaque imprimante (lieu de livraison, utilisateur, entité)', 'printgestion'),
                'gabarits' => ['gabarit_courtoisie'],
                'targets'  => [self::PRINTER_USER],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
            ],
            'expedition_shipped' => [
                'itemtype'    => PluginPrintgestionExpedition::class,
                'name'        => 'Print Gestion - Suivi de colis (commercial)',
                'label'       => __('Expédition partie : transporteur et numéro de suivi au commercial', 'printgestion'),
                'gabarits'    => ['gabarit_suivi'],
                'active_from' => 'gabarit_commercial',
                'targets'     => [self::ROLE_COMMERCIAL],
                'attach'      => NotificationSetting::ATTACH_NO_DOCUMENT,
            ],
            'expedition_reminder' => [
                'itemtype' => PluginPrintgestionExpedition::class,
                'name'     => 'Print Gestion - Rappel installation cartouche',
                'label'    => __('Rappel : cartouches expédiées non installées, un mail par passage de la tâche', 'printgestion'),
                'gabarits' => ['gabarit_rappel'],
                'targets'  => 'reminder',
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
            ],
            // beta5. Actives à la création : chacune ne part que sur un geste (transfert) ou un réglage (envoi
            // programmé, relevé par le client coupé par défaut) ; pour en couper une, la désactiver.
            'alert_transfer' => [
                'itemtype' => PluginPrintgestionAlert::class,
                'name'     => 'Print Gestion - Alerte transférée',
                'label'    => __('Alerte transférée à la planification ou au technicien (clic droit « Transférer »)', 'printgestion'),
                'gabarits' => ['gabarit_transfert'],
                'targets'  => [self::TRANSFER_ROLES],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
                'always'   => true,
            ],
            'billing_report' => [
                'itemtype' => PluginPrintgestionBillingschedule::class,
                'name'     => 'Print Gestion - Compteurs programmés',
                'label'    => __('Compteurs d\'un client envoyés à date fixe, fichier Excel joint (Coût à la page → Envois programmés)', 'printgestion'),
                'gabarits' => ['gabarit_compteurs'],
                'targets'  => [self::GIVEN_RECIPIENTS],
                'attach'   => NotificationSetting::ATTACH_ALL_DOCUMENTS,
                'always'   => true,
            ],
            'clientreading_request' => [
                'itemtype' => PluginPrintgestionReadingrequest::class,
                'name'     => 'Print Gestion - Relevé demandé au client',
                'label'    => __('Relevé demandé au contact d\'une imprimante sans sonde, avec son lien de saisie', 'printgestion'),
                'gabarits' => ['gabarit_releve_client'],
                'targets'  => [self::GIVEN_RECIPIENTS],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
                'always'   => true,
            ],
            'clientreading_overdue' => [
                'itemtype' => PluginPrintgestionReadingrequest::class,
                'name'     => 'Print Gestion - Relevé client sans réponse',
                'label'    => __('Relevés demandés restés sans réponse : les clients à appeler, un mail par passage', 'printgestion'),
                'gabarits' => ['gabarit_releve_relance'],
                'targets'  => [self::ROLE_COMMERCIAL],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
                'always'   => true,
            ],
            // 1.0.5 : sans ce mail, aucun lien de téléchargement ne peut être créé (Installlink::getMailBlocker()).
            'installlink_code' => [
                'itemtype' => PluginPrintgestionInstalllink::class,
                'name'     => 'Print Gestion - Code du lien d\'installation',
                'label'    => __('Code à 6 chiffres envoyé au client qui ouvre un lien de téléchargement de l\'installeur', 'printgestion'),
                'gabarits' => ['gabarit_lien_code'],
                'targets'  => [self::GIVEN_RECIPIENTS],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
                'always'   => true,
            ],
            // 1.0.6 : le lien part de GLPI. Coupée, le lien est créé quand même, à copier.
            'installlink_send' => [
                'itemtype' => PluginPrintgestionInstalllink::class,
                'name'     => 'Print Gestion - Lien d\'installation',
                'label'    => __('Lien de téléchargement de l\'installeur envoyé au client (bouton « Partager un lien… »)', 'printgestion'),
                'gabarits' => ['gabarit_lien'],
                'targets'  => [self::GIVEN_RECIPIENTS],
                'attach'   => NotificationSetting::ATTACH_NO_DOCUMENT,
                'always'   => true,
            ],
        ];
    }

    /** Libellé d'un circuit, pour les messages. */
    public static function getLabel(string $event): string {
        return (string) (self::getCircuits()[$event]['label'] ?? $event);
    }

    /** Vrai si la notification de ce circuit existe et est active. */
    public static function isActive(string $itemtype, string $event): bool {
        self::ensureInstalled();
        return countElementsInTable('glpi_notifications', ['itemtype' => $itemtype, 'event' => $event, 'is_active' => 1]) > 0;
    }

    /** @var bool|null vérification faite pour cette requête */
    private static ?bool $installed = null;

    /**
     * Les notifications des circuits sont créées par « Mettre à jour » (plugin_printgestion_install()). Si le plugin
     * a été mis à jour par copie des fichiers sans passer par l'écran des plugins, aucune n'existe encore : même
     * geste à la première utilisation, une fois, idempotent — une commande ne doit pas partir en « non transmise »
     * faute de notification. Une notification supprimée ensuite par l'administrateur n'est pas recréée ici
     * (seulement par « Mettre à jour ») : pour couper un circuit, la désactiver.
     */
    private static function ensureInstalled(): void {
        if (self::$installed !== null) {
            return;
        }
        self::$installed = true;
        try {
            if (countElementsInTable('glpi_notifications', ['comment' => self::COMMENT, 'event' => array_keys(self::getCircuits())]) > 0) {
                return;
            }
            // hook.php (gabarits et leurs définitions) n'est pas chargé en navigation ordinaire : sans lui, la création
            // sautait sans rien dire. Chargement natif, include_once (Plugin::includeHook).
            Plugin::includeHook('printgestion');
            self::ensureSchema();
            plugin_printgestion_create_templates();
            self::install();
            $created = countElementsInTable('glpi_notifications', ['comment' => self::COMMENT, 'event' => array_keys(self::getCircuits())]);
            if ($created > 0) {
                PluginPrintgestionLogger::info('notifications', sprintf('Notifications natives des circuits mail créées à la première utilisation (plugin mis à jour sans « Mettre à jour ») : %d.', $created));
            } else {
                PluginPrintgestionLogger::warning('notifications', 'Notifications natives des circuits mail NON créées (voir les avertissements précédents) : relancer « Mettre à jour » du plugin.');
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('notifications', 'Notifications natives des circuits mail non créées.', $e);
        }
    }

    // ── Destinataires ─────────────────────────────────────────────────────────

    /** Les quatre rôles du plugin, proposés comme destinataires de la notification. */
    public static function addRoleTargets(NotificationTarget $target): void {
        $target->addTarget(self::ROLE_PLANIF, __('Rôle Planification (Print Gestion)', 'printgestion'));
        $target->addTarget(self::ROLE_ACHAT, __('Rôle Achats (Print Gestion)', 'printgestion'));
        $target->addTarget(self::ROLE_COMMERCIAL, __('Rôle Commercial (Print Gestion)', 'printgestion'));
        $target->addTarget(self::ROLE_TECHNICIEN, __('Rôle Technicien (Print Gestion)', 'printgestion'));
    }

    /**
     * Destinataires d'une cible spécifique du plugin : les utilisateurs d'un rôle, ou les contacts des imprimantes
     * passés en option (courtoisie : $options['recipients'], Expedition::resolveCourtesyRecipients()).
     */
    public static function addSpecificRecipients(NotificationTarget $target, array $data, array $options): void {
        $items_id         = (int) ($data['items_id'] ?? 0);
        $notifications_id = (int) ($data['notifications_id'] ?? 0);
        if (isset(self::ROLES[$items_id])) {
            foreach (PluginPrintgestionAlert::resolveUsersForRole(self::ROLES[$items_id]) as $user) {
                self::addUser($target, $user, $notifications_id);
            }
            return;
        }
        if ($items_id === self::PRINTER_USER || $items_id === self::GIVEN_RECIPIENTS) {
            foreach ((array) ($options['recipients'] ?? []) as $user) {
                self::addUser($target, (array) $user, $notifications_id);
            }
            return;
        }
        if ($items_id === self::TRANSFER_ROLES) {
            // Rôles cochés au transfert : seuls les rôles connus, jamais une adresse venue du formulaire.
            foreach (array_intersect(self::ROLES, (array) ($options['roles'] ?? [])) as $role) {
                foreach (PluginPrintgestionAlert::resolveUsersForRole($role) as $user) {
                    self::addUser($target, $user, $notifications_id);
                }
            }
        }
    }

    /**
     * Ajoute un destinataire par son adresse, sans le filtre d'entité que GLPI applique aux destinataires donnés par
     * identifiant : les rôles du plugin sont une liste d'adresses réglée par l'administrateur, comme avant. Type
     * « utilisateur GLPI » (liens vers GLPI, pièces jointes) par défaut ; une adresse lue hors des utilisateurs GLPI
     * (commentaire d'un lieu, messagerie d'une entité) arrive avec le type « externe » dans $user['usertype'].
     */
    public static function addUser(NotificationTarget $target, array $user, int $notifications_id): void {
        $email = trim((string) ($user['email'] ?? ''));
        if ($email === '') {
            return;
        }
        $target->addToRecipientsList([
            'email'    => $email,
            'name'     => (string) ($user['name'] ?? ''),
            'language' => self::pickLanguage($notifications_id, (string) ($user['language'] ?? '')),
            'usertype' => (int) ($user['usertype'] ?? NotificationTarget::GLPI_USER),
        ]);
    }

    /**
     * Langue du destinataire si son gabarit la connaît (ou possède une traduction par défaut), sinon la première
     * traduction disponible : un destinataire dont la langue n'a pas de traduction recevait le gabarit français,
     * il continue de le recevoir.
     */
    public static function pickLanguage(int $notifications_id, string $preferred): string {
        global $DB, $CFG_GLPI;

        if ($preferred === '') {
            $preferred = (string) ($CFG_GLPI['language'] ?? 'fr_FR');
        }
        if (!isset(self::$languages[$notifications_id])) {
            $languages = [];
            foreach ($DB->request([
                'SELECT'     => ['t.language'],
                'FROM'       => 'glpi_notificationtemplatetranslations AS t',
                'INNER JOIN' => [
                    'glpi_notifications_notificationtemplates AS nt' => ['ON' => ['nt' => 'notificationtemplates_id', 't' => 'notificationtemplates_id']],
                ],
                'WHERE'      => ['nt.notifications_id' => $notifications_id, 'nt.mode' => Notification_NotificationTemplate::MODE_MAIL],
                'ORDER'      => ['t.id'],
            ]) as $row) {
                $languages[] = (string) $row['language'];
            }
            self::$languages[$notifications_id] = $languages;
        }
        $languages = self::$languages[$notifications_id];
        if ($languages === [] || in_array($preferred, $languages, true) || in_array('', $languages, true)) {
            return $preferred;
        }
        return $languages[0];
    }

    // ── Balises ───────────────────────────────────────────────────────────────

    /** Balises du plugin : les mêmes que les gabarits ont toujours connues. */
    public static function getTagLabels(): array {
        return [
            'printgestion.printer'         => _n('Imprimante', 'Imprimantes', 1, 'printgestion'),
            'printgestion.client'          => __('Client (entité)', 'printgestion'),
            'printgestion.toner'           => __('Toner', 'printgestion'),
            'printgestion.level'           => __('Niveau (%)', 'printgestion'),
            'printgestion.levelpercent'    => __('Niveau avec son « % » (« niveau non chiffré » quand l\'imprimante ne donne qu\'un état)', 'printgestion'),
            'printgestion.days'            => __('Jours restants', 'printgestion'),
            'printgestion.cartridge'       => __('Cartouche', 'printgestion'),
            'printgestion.stock'           => __('Stock (toujours vide, gardé pour les gabarits existants)', 'printgestion'),
            'printgestion.contract'        => __('Contrat', 'printgestion'),
            'printgestion.carrier'         => __('Transporteur', 'printgestion'),
            'printgestion.tracking'        => __('Numéro de suivi', 'printgestion'),
            'printgestion.cartridges_list' => __('Liste détaillée des cartouches (HTML)', 'printgestion'),
            'printgestion.printers_list'   => __('Liste des imprimantes (HTML)', 'printgestion'),
            'printgestion.count'           => __('Nombre', 'printgestion'),
            'printgestion.location'        => __('Lieu de l\'imprimante', 'printgestion'),
            'printgestion.comment'         => __('Message de la personne qui transfère', 'printgestion'),
            'printgestion.author'          => __('Auteur de l\'action', 'printgestion'),
            'printgestion.period'          => __('Période des compteurs', 'printgestion'),
            'printgestion.link'            => __('Lien donné au client (saisie du relevé, téléchargement de l\'installeur)', 'printgestion'),
            'printgestion.expires'         => __('Date de fin du lien de téléchargement', 'printgestion'),
            'printgestion.code'            => __('Code de téléchargement de l\'installeur (15 minutes)', 'printgestion'),
            'printgestion.glpi_url'        => __('URL de GLPI', 'printgestion'),
        ];
    }

    /** Toutes les balises à vide (une balise non fournie ressort vide), l'URL de GLPI renseignée. */
    public static function getDefaultTags(): array {
        global $CFG_GLPI;

        $tags = [];
        foreach (array_keys(self::getTagLabels()) as $tag) {
            $tags['##' . $tag . '##'] = '';
        }
        $tags['##printgestion.glpi_url##'] = (string) ($CFG_GLPI['url_base'] ?? '');
        return $tags;
    }

    /** Déclare les balises du plugin dans l'onglet « Balises disponibles » du gabarit. */
    public static function addTags(NotificationTarget $target): void {
        foreach (self::getTagLabels() as $tag => $label) {
            $target->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true, 'lang' => false]);
        }
    }

    /** Liste HTML détaillée, plafonnée : chaque valeur est échappée ici, la liste est rendue telle quelle. */
    public static function htmlList(array $lines, int $hidden = 0, string $more = ''): string {
        $item = '<li style="margin:0 0 4px">';
        $list = '<ul style="margin:0;padding-left:20px">';
        foreach ($lines as $line) {
            $list .= $item . $line . '</li>';
        }
        if ($hidden > 0) {
            $list .= $item . htmlspecialchars($more !== '' ? $more : sprintf(__('… et %d autres', 'printgestion'), $hidden), ENT_QUOTES, 'UTF-8') . '</li>';
        }
        return $list . '</ul>';
    }

    // ── Émission ──────────────────────────────────────────────────────────────

    /**
     * Émet un événement et dit s'il est parti. Les messages sont envoyés tout de suite (file d'attente native,
     * envoi immédiat) ; la file est relue juste après : un message parti porte sa date d'envoi, un message que
     * GLPI n'a pas pu remettre est retiré de la file — elle le renverrait d'elle-même, et l'appelant renvoie déjà
     * lui-même (« Renvoyer aux Achats », prochain passage de la tâche) — et l'erreur du serveur mail est rendue.
     *
     * @return array ['ok' => bool, 'sent' => int, 'delivered' => string[] (adresses servies), 'refused' => string[] (adresses dont le
     *                message n'est pas parti), 'error' => string,
     *                'reason' => ''|'disabled'|'inactive'|'no_recipient'|'failed'|'exception']
     */
    public static function raise(CommonDBTM $item, string $event, array $options = []): array {
        global $DB, $CFG_GLPI;

        $out      = ['ok' => false, 'sent' => 0, 'delivered' => [], 'refused' => [], 'error' => '', 'reason' => ''];
        $itemtype = $item::class;
        // Événement envoyé par la file d'attente de GLPI (pas tout de suite) : ce qui est mis en file est parti pour
        // nous, la tâche queuednotification l'envoie et le renvoie au besoin — rien n'est retiré de la file.
        $queued = !empty($options['queued']);
        if ((int) ($CFG_GLPI['use_notifications'] ?? 0) !== 1 || (int) ($CFG_GLPI['notifications_mailing'] ?? 0) !== 1) {
            $out['reason'] = 'disabled';
            $out['error']  = __('notifications par mail désactivées dans GLPI (Configuration → Notifications)', 'printgestion');
            return $out;
        }
        if (!self::isActive($itemtype, $event)) {
            $out['reason'] = 'inactive';
            $out['error']  = sprintf(__('notification « %s » inactive (Configuration → Notifications)', 'printgestion'), self::getLabel($event));
            return $out;
        }
        self::repairTemplates($event);
        $before   = (int) ($DB->request(['SELECT' => ['MAX' => 'id AS max_id'], 'FROM' => 'glpi_queuednotifications'])->current()['max_id'] ?? 0);
        $messages = count($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
        try {
            NotificationEvent::raiseEvent($event, $item, $options);
        } catch (Throwable $e) {
            // Le lien ou le code d'un client n'entre jamais au journal : l'erreur y est dite sans la requête qu'elle cite.
            $private = $item instanceof PluginPrintgestionInstalllink;
            PluginPrintgestionLogger::error(
                'notifications',
                sprintf('Événement %s (%s) : erreur pendant l\'émission.', $event, $itemtype) . ($private ? ' ' . self::describeError($e) : ''),
                $private ? null : $e
            );
            $out['reason'] = 'exception';
            $out['error']  = __('erreur technique pendant l\'émission (détail dans le journal printgestion)', 'printgestion');
        }
        $errors  = self::takeErrorMessages($messages);
        $pending = [];
        // Seulement les messages de CET objet : deux commandes émises en même temps (deux pages) ne relisent ni ne
        // retirent jamais le message de l'autre, encore en cours d'envoi.
        foreach ($DB->request([
            'SELECT' => ['id', 'sent_time', 'recipient'],
            'FROM'   => 'glpi_queuednotifications',
            // Les mails seulement : une notification du navigateur suit son propre circuit, ni comptée ni retirée.
            'WHERE'  => ['id' => ['>', $before], 'itemtype' => $itemtype, 'items_id' => max(0, (int) $item->getID()), 'event' => $event,
                'mode' => Notification_NotificationTemplate::MODE_MAIL],
        ]) as $row) {
            if ($row['sent_time'] !== null || $queued) {
                $out['sent']++;
                $out['delivered'][] = (string) ($row['recipient'] ?? '');
            } else {
                $pending[]        = (int) $row['id'];
                $out['refused'][] = (string) ($row['recipient'] ?? '');
            }
        }
        if ($out['sent'] === 0 && $pending === []) {
            if ($out['error'] === '') {
                $out['reason'] = 'no_recipient';
                $out['error']  = sprintf(__('notification « %s » sans destinataire', 'printgestion'), self::getLabel($event));
            }
            return $out;
        }
        if ($pending !== []) {
            $queue = new QueuedNotification();
            foreach ($pending as $id) {
                $queue->delete(['id' => $id], true);
            }
            if ($out['error'] === '') {
                $out['reason'] = 'failed';
                $out['error']  = $errors !== []
                    ? implode(' ; ', array_unique($errors))
                    : __('échec d\'envoi (détail dans files/_log/mail-error.log)', 'printgestion');
            }
            return $out;
        }
        $out['ok'] = true;
        return $out;
    }

    /**
     * Une erreur pour le journal, sans la requête SQL que GLPI ajoute à son message : à l'insertion dans la file d'attente,
     * elle contient tout le corps du mail (en clair sous GLPI 11).
     */
    private static function describeError(Throwable $e): string {
        $message = explode(' in SQL query', $e->getMessage(), 2)[0];
        return sprintf('%s : %s (%s:%d)', get_class($e), PluginPrintgestionInstalllink::cleanMailError($message), $e->getFile(), $e->getLine());
    }

    /**
     * Balise « toner » d'un mail : son nom lisible, et pour un toner que l'imprimante ne chiffre pas, ce qu'elle en
     * dit (« Toner noir, presque vide selon l'imprimante »).
     */
    public static function tonerText(string $property, ?string $state): string {
        $label = PluginPrintgestionManualreading::labelFor($property);
        return match ($state) {
            PluginPrintgestionAlert::STATE_EMPTY => sprintf(__('%s, vide selon l\'imprimante', 'printgestion'), $label),
            PluginPrintgestionAlert::STATE_LOW   => sprintf(__('%s, presque vide selon l\'imprimante', 'printgestion'), $label),
            default                              => $label,
        };
    }

    /**
     * Balise « niveau avec son % » d'après la balise « niveau » déjà remplie : « 45 % », « niveau non chiffré » pour un
     * toner qui ne donne qu'un état (« ? »), sinon la valeur telle quelle. Les gabarits du plugin l'emploient depuis la
     * 1.0.3 : « ##printgestion.level##% » écrivait « ?% » pour un toner sans pourcentage.
     */
    public static function withLevelPercent(array $tags): array {
        $level = (string) ($tags['##printgestion.level##'] ?? '');
        $tags['##printgestion.levelpercent##'] = match (true) {
            $level === '?'                       => __('niveau non chiffré', 'printgestion'),
            preg_match('/^\d+$/', $level) === 1 => $level . ' %',
            default                              => $level,
        };
        return $tags;
    }

    /**
     * Gabarits du plugin déjà en base, y compris ceux que l'administrateur a modifiés : la seule balise
     * « ##printgestion.level##% » y devient « ##printgestion.levelpercent## » (même sens, mais « niveau non chiffré »
     * au lieu de « ?% »). Rien d'autre n'est touché ; idempotent, joué une fois par base (PluginPrintgestionSchema).
     *
     * @return int traductions de gabarits modifiées
     */
    public static function upgradeLevelTag(): int {
        global $DB;

        $templates = array_column(iterator_to_array($DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_notificationtemplates',
            'WHERE'  => ['itemtype' => ['LIKE', 'PluginPrintgestion%']],
        ]), false), 'id');
        if ($templates === []) {
            return 0;
        }
        $old  = '##printgestion.level##%';
        $new  = '##printgestion.levelpercent##';
        $done = 0;
        foreach ($DB->request([
            'SELECT' => ['id', 'subject', 'content_text', 'content_html'],
            'FROM'   => 'glpi_notificationtemplatetranslations',
            'WHERE'  => ['notificationtemplates_id' => $templates],
        ]) as $row) {
            $fields = [];
            foreach (['subject', 'content_text', 'content_html'] as $field) {
                $value = (string) ($row[$field] ?? '');
                if (str_contains($value, $old)) {
                    $fields[$field] = str_replace($old, $new, $value);
                }
            }
            if ($fields !== [] && $DB->update('glpi_notificationtemplatetranslations', $fields, ['id' => (int) $row['id']])) {
                $done++;
            }
        }
        return $done;
    }

    /** Balise « niveau » d'un mail : le pourcentage, « ? » quand l'imprimante n'en donne pas (jamais vide, jamais 0 inventé). */
    public static function levelText($level): string {
        return $level === null || $level === '' || (int) $level < 0 ? '?' : (string) (int) $level;
    }

    /** Erreurs d'envoi que GLPI a posées en message de session pendant l'émission : reprises, retirées. */
    private static function takeErrorMessages(int $known): array {
        $all = $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? [];
        if (!is_array($all) || count($all) <= $known) {
            return [];
        }
        $_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] = array_slice($all, 0, $known);
        $out = [];
        foreach (array_slice($all, $known) as $message) {
            $text = trim(html_entity_decode(strip_tags(preg_replace('#<br\s*/?>#i', ' — ', (string) $message)), ENT_QUOTES, 'UTF-8'));
            if ($text !== '') {
                $out[] = $text;
            }
        }
        return $out;
    }

    /** Rattache un document à l'objet s'il ne l'est pas déjà : c'est ce lien que la notification attache. */
    public static function ensureDocumentLink(CommonDBTM $item, int $documents_id): void {
        if ($documents_id <= 0 || (int) $item->getID() <= 0) {
            return;
        }
        $criteria = ['documents_id' => $documents_id, 'itemtype' => $item::class, 'items_id' => (int) $item->getID()];
        if (countElementsInTable('glpi_documents_items', $criteria) > 0) {
            return;
        }
        (new Document_Item())->add($criteria);
    }

    // ── Configuration : état des circuits ─────────────────────────────────────

    /** Notification d'un circuit (id, nom, active) et son gabarit de mail, celle qui envoie d'abord ; null si elle est absente. */
    private static function findNotification(string $itemtype, string $event): ?array {
        global $DB;

        $row = $DB->request([
            'SELECT'    => ['n.id', 'n.name', 'n.is_active', 't.id AS templates_id', 't.name AS template'],
            'FROM'      => 'glpi_notifications AS n',
            'LEFT JOIN' => [
                'glpi_notifications_notificationtemplates AS nt' => [
                    'ON' => ['nt' => 'notifications_id', 'n' => 'id', ['AND' => ['nt.mode' => Notification_NotificationTemplate::MODE_MAIL]]],
                ],
                'glpi_notificationtemplates AS t' => ['ON' => ['t' => 'id', 'nt' => 'notificationtemplates_id']],
            ],
            'WHERE'     => ['n.itemtype' => $itemtype, 'n.event' => $event],
            'ORDER'     => ['n.is_active DESC', 'n.id', 'nt.id'],
            'LIMIT'     => 1,
        ])->current();
        return is_array($row) ? $row : null;
    }

    /** Pourquoi cette personne ne peut pas changer le modèle de cette notification (droits natifs de GLPI), ou une chaîne vide. */
    public static function getTemplateLock(int $notifications_id): string {
        if (!Notification::canUpdate() || !NotificationTemplate::canView()) {
            return __('Votre profil ne peut pas modifier les notifications de GLPI.', 'printgestion');
        }
        return (new Notification())->can($notifications_id, UPDATE) ? '' : __('Pour le changer, se placer sur l\'entité racine.', 'printgestion');
    }

    /**
     * Relie la notification d'un mail de CHOSEN_TEMPLATES à un autre modèle, par l'enregistrement natif de GLPI (son
     * onglet « Gabarits » montre le même choix). GLPI accepte plusieurs modèles de mail sur une notification et n'en
     * envoie qu'un : il ne reste ici que celui choisi. Rend la raison d'un refus, ou une chaîne vide.
     */
    public static function setTemplate(string $event, int $templates_id): string {
        global $DB;

        $circuit = isset(self::CHOSEN_TEMPLATES[$event]) ? self::getCircuits()[$event] : null;
        $row     = $circuit === null ? null : self::findNotification($circuit['itemtype'], $event);
        if ($row === null) {
            return __('Modèle non enregistré : la notification est absente. Relancer « Mettre à jour » du plugin.', 'printgestion');
        }
        if ((int) $row['templates_id'] === $templates_id) {
            return '';
        }
        $lock = self::getTemplateLock((int) $row['id']);
        if ($lock !== '') {
            return __('Modèle non enregistré.', 'printgestion') . ' ' . $lock;
        }
        $refusal = self::getTemplateRefusal($event, $templates_id);
        if ($refusal !== '') {
            return $refusal;
        }
        $mail  = ['notifications_id' => (int) $row['id'], 'mode' => Notification_NotificationTemplate::MODE_MAIL];
        $links = [];
        foreach ($DB->request(['FROM' => 'glpi_notifications_notificationtemplates', 'WHERE' => $mail, 'ORDER' => ['id']]) as $link) {
            $links[(int) $link['id']] = (int) $link['notificationtemplates_id'];
        }
        try {
            $link = new Notification_NotificationTemplate();
            $kept = (int) array_search($templates_id, $links, true);
            if ($kept > 0) {
                $done = true;
            } elseif ($links !== []) {
                $kept = array_key_first($links);
                $done = $link->update(['id' => $kept, 'notificationtemplates_id' => $templates_id]);
            } else {
                $done = $link->add($mail + ['notificationtemplates_id' => $templates_id]) > 0;
            }
            foreach (array_keys($links) as $id) {
                if ($done && $id !== $kept) {
                    $done = $link->delete(['id' => $id]);
                }
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::warning('notifications', 'Modèle du mail non enregistré : ' . $e->getMessage());
            $done = false;
        }
        return $done ? '' : __('Modèle non enregistré : recharger la page, puis réessayer.', 'printgestion');
    }

    /** Pourquoi ce modèle ne convient pas à ce mail (type, texte absent, balise absente), ou une chaîne vide. */
    private static function getTemplateRefusal(string $event, int $templates_id): string {
        global $DB;

        $template = $DB->request(['FROM' => 'glpi_notificationtemplates', 'WHERE' => ['id' => $templates_id]])->current();
        if (!is_array($template) || $template['itemtype'] !== self::getCircuits()[$event]['itemtype']) {
            return __('Modèle non enregistré : il n\'existe plus, ou n\'est pas du type « Lien d\'installation ».', 'printgestion');
        }
        $texts = [];
        foreach ($DB->request(['FROM' => 'glpi_notificationtemplatetranslations', 'WHERE' => ['notificationtemplates_id' => $templates_id]]) as $row) {
            // Le client lit le HTML ; le texte seul si le HTML est vide.
            $texts[] = trim((string) $row['content_html']) !== '' ? (string) $row['content_html'] : (string) $row['content_text'];
        }
        if ($texts === []) {
            return sprintf(__('Modèle « %s » non enregistré : il n\'a pas encore de texte (onglet « Traductions de modèle »).', 'printgestion'), $template['name']);
        }
        foreach ($texts as $text) {
            if (!str_contains($text, self::CHOSEN_TEMPLATES[$event])) {
                return sprintf(__('Modèle « %1$s » non enregistré : la balise %2$s manque dans son texte.', 'printgestion'), $template['name'], self::CHOSEN_TEMPLATES[$event]);
            }
        }
        return '';
    }

    /** Pour chaque circuit : sa notification (id, nom, active), son gabarit, ses destinataires en clair. */
    public static function describeCircuits(): array {
        global $DB;

        self::ensureInstalled();
        $out       = [];
        $instances = [];
        foreach (self::getCircuits() as $event => $circuit) {
            $row     = self::findNotification($circuit['itemtype'], $event);
            $targets = [];
            if ($row !== null) {
                if (!array_key_exists($circuit['itemtype'], $instances)) {
                    $instances[$circuit['itemtype']] = NotificationTarget::getInstanceByType($circuit['itemtype'], $event);
                }
                $labels = $instances[$circuit['itemtype']] ? $instances[$circuit['itemtype']]->notification_targets_labels : [];
                foreach ($DB->request(['FROM' => 'glpi_notificationtargets', 'WHERE' => ['notifications_id' => (int) $row['id']], 'ORDER' => ['id']]) as $target) {
                    $label     = $labels[(int) $target['type']][(int) $target['items_id']] ?? sprintf('%d/%d', (int) $target['type'], (int) $target['items_id']);
                    $targets[] = ((int) ($target['is_exclusion'] ?? 0) === 1 ? '− ' : '') . $label;
                }
            }
            $out[$event] = ['label' => $circuit['label'], 'notification' => $row, 'targets' => $targets];
        }
        return $out;
    }

    // ── Installation ──────────────────────────────────────────────────────────

    /** Colonnes des gabarits arrivés après coup (suivi de colis, code d'un lien, lien) : avant leur création, qui les écrit. */
    public static function ensureSchema(): void {
        foreach (['gabarit_suivi', 'gabarit_lien_code', 'gabarit_lien'] as $column) {
            PluginPrintgestionSchema::ensureColumn(
                'glpi_plugin_printgestion_configs',
                $column,
                'int ' . DBConnection::getDefaultPrimaryKeySignOption() . ' NULL DEFAULT NULL'
            );
        }
    }

    /**
     * Crée, si elles manquent, les notifications des circuits (idempotent, jamais modifiées ensuite) : gabarit
     * choisi dans la configuration (sinon le gabarit par défaut du même nom), même état actif qu'avant (gabarit
     * choisi = circuit actif), destinataires d'avant (rôles du plugin, auteur, usager de l'imprimante).
     */
    public static function install(): void {
        global $DB;

        $cfg = $DB->request(['FROM' => 'glpi_plugin_printgestion_configs', 'WHERE' => ['id' => 1]])->current();
        if (!is_array($cfg) || !function_exists('plugin_printgestion_template_definitions')) {
            return;
        }
        $definitions = plugin_printgestion_template_definitions();
        foreach (self::getCircuits() as $event => $circuit) {
            if (countElementsInTable('glpi_notifications', ['itemtype' => $circuit['itemtype'], 'event' => $event]) > 0) {
                continue;
            }
            $templates_id = 0;
            $active       = !empty($circuit['always']);
            foreach ($circuit['gabarits'] as $field) {
                $configured = (int) ($cfg[$field] ?? 0);
                $found      = self::findTemplate($configured, (string) ($definitions[$field]['name'] ?? ''));
                if ($found > 0 && $templates_id === 0) {
                    $templates_id = $found;
                }
                if ($configured > 0) {
                    $active = true;
                }
            }
            if (isset($circuit['active_from']) && (int) ($cfg[$circuit['active_from']] ?? 0) > 0) {
                $active = true;
            }
            if ($templates_id <= 0) {
                PluginPrintgestionLogger::warning('notifications', sprintf('Notification « %s » non créée : gabarit introuvable.', $circuit['name']));
                continue;
            }
            if ($event === 'expedition_shipped') {
                // Le suivi de colis partait avec le gabarit « Information client toner » : s'il a été personnalisé,
                // le nouveau gabarit de suivi reprend ce texte, et rien ne change pour le commercial.
                self::copyCustomizedTemplate((int) ($cfg['gabarit_commercial'] ?? 0), $templates_id, (array) ($definitions['gabarit_commercial'] ?? []));
            }
            $notifications_id = (int) (new Notification())->add([
                'name'             => $circuit['name'],
                'entities_id'      => 0,
                'itemtype'         => $circuit['itemtype'],
                'event'            => $event,
                'comment'          => self::COMMENT,
                'is_recursive'     => 1,
                'is_active'        => $active ? 1 : 0,
                'attach_documents' => $circuit['attach'],
            ]);
            if ($notifications_id <= 0) {
                continue;
            }
            (new Notification_NotificationTemplate())->add([
                'notifications_id'         => $notifications_id,
                'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
                'notificationtemplates_id' => $templates_id,
            ]);
            $targets = $circuit['targets'] === 'reminder'
                ? self::getReminderTargets((string) ($cfg['reminder_recipients'] ?? 'both'))
                : $circuit['targets'];
            foreach ($targets as $items_id) {
                (new NotificationTarget())->add(['notifications_id' => $notifications_id, 'type' => Notification::USER_TYPE, 'items_id' => (int) $items_id]);
            }
        }
    }

    /** Gabarit choisi dans la configuration s'il existe encore, sinon celui du plugin qui porte ce nom. */
    private static function findTemplate(int $configured, string $name): int {
        global $DB;

        if ($configured > 0 && countElementsInTable('glpi_notificationtemplates', ['id' => $configured]) > 0) {
            return $configured;
        }
        if ($name === '') {
            return 0;
        }
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_notificationtemplates',
            'WHERE'  => ['name' => $name, 'comment' => self::COMMENT],
            'ORDER'  => ['id'],
            'LIMIT'  => 1,
        ])->current();
        return is_array($row) ? (int) $row['id'] : 0;
    }

    /** Destinataires du rappel d'installation, tels que réglés avant (planification, commercial, les deux). */
    private static function getReminderTargets(string $mode): array {
        return match ($mode) {
            'planif'     => [self::ROLE_PLANIF],
            'commercial' => [self::ROLE_COMMERCIAL],
            default      => [self::ROLE_PLANIF, self::ROLE_COMMERCIAL],
        };
    }

    /** Copie la traduction d'un gabarit personnalisé (différent de son texte par défaut) dans un autre gabarit. */
    private static function copyCustomizedTemplate(int $from, int $to, array $definition): void {
        global $DB;

        if ($from <= 0 || $to <= 0 || $from === $to || $definition === []) {
            return;
        }
        $source = $DB->request([
            'FROM'  => 'glpi_notificationtemplatetranslations',
            'WHERE' => ['notificationtemplates_id' => $from],
            'ORDER' => ['language DESC'],
            'LIMIT' => 1,
        ])->current();
        if (!is_array($source)) {
            return;
        }
        $same = (string) $source['subject'] === (string) ($definition['subject'] ?? '')
            && (string) $source['content_html'] === (string) ($definition['html'] ?? '');
        if ($same) {
            return;
        }
        $DB->update(
            'glpi_notificationtemplatetranslations',
            ['subject' => $source['subject'], 'content_text' => $source['content_text'], 'content_html' => $source['content_html']],
            ['notificationtemplates_id' => $to]
        );
    }
}
