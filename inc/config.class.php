<?php
/**
 * PluginPrintgestionConfig — configuration singleton id=1 (pattern plugin Gestion).
 * Gère aussi l'installation/désinstallation des tables annexes du plugin.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionConfig extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_config';

    /**
     * Identifiant du formulaire de configuration. Le sien, pas « main-form » que GLPI donne déjà au sien : deux
     * éléments du même id dans une page est une erreur, et le JS de GLPI cible `#main-form` par endroits. Il sert
     * aussi à rattacher le bouton « Enregistrer » par l'attribut form=.
     */
    const FORM_ID = 'pg-config-form';

    /** Colonnes chiffrées avec GLPIKey (déclarées au hook secured_fields dans setup.php). */
    /**
     * Colonnes chiffrées (GLPIKey) : le secret client GLS et la passphrase MBE, jamais réaffichés ; l'identifiant
     * MBE, chiffré au repos mais réaffiché dans le formulaire (ce n'est pas un secret).
     */
    const SECRET_FIELDS = ['gls_client_secret', 'mbe_username', 'mbe_passphrase'];
    /** Jamais rendues par l'API REST (même chiffrées) : GLPI les retire de la réponse via unsetUndisclosedFields(). */
    public static array $undisclosedFields = ['gls_client_id', 'gls_client_secret', 'mbe_username', 'mbe_passphrase'];

    static private $_instance = null;

    /**
     * Valeur déchiffrée d'une clé API enregistrée. Chaîne vide si aucune clé, ou si
     * elle est indéchiffrable (GLPIKey signale alors lui-même l'échec).
     */
    public static function getSecret(string $field): string {
        if (!in_array($field, self::SECRET_FIELDS, true)) {
            throw new InvalidArgumentException(sprintf('Champ secret inconnu : %s', $field));
        }
        $stored = (string)(self::getInstance()->fields[$field] ?? '');
        if ($stored === '') {
            return '';
        }
        return (string)(new GLPIKey())->decrypt($stored);
    }

    function __construct() {
        global $DB;
        if ($DB->tableExists($this->getTable())) {
            $this->getFromDB(1);
        }
    }

    static function getInstance() {
        if (!isset(self::$_instance)) {
            global $DB;
            self::$_instance = new self();
            // Résilience : si la table config n'existe pas (plugin non installé /
            // désinstallation en cours), getFromDB() lèverait une erreur SQL → on
            // retombe sur une config vide pour ne pas casser plugin_init / les pages.
            if (!$DB->tableExists(self::getTable()) || !self::$_instance->getFromDB(1)) {
                self::$_instance->getEmpty();
            }
        }
        return self::$_instance;
    }

    /**
     * Alerte « cartouche envoyée mais toujours pas changée » (expédiée ou livrée, pose non détectée après le délai de
     * rappel) : son alerte dans l'onglet Alertes et le mail de rappel. Allumée par défaut, comme avant l'interrupteur.
     */
    public static function isInstallReminderEnabled(): bool {
        return (int) (self::getInstance()->fields['install_reminder'] ?? 1) === 1;
    }

    // — toner → livraison —

    /**
     * Réglages de l'audit toner → livraison : colonne => [défaut, minimum, maximum]. Minimum 0 et maximum 1 : un
     * interrupteur. Les défauts sont ceux qui corrigent ; une colonne absente (base pas encore complétée) vaut le défaut.
     */
    const TONER_SETTINGS = [
        'state_alerts'                      => [1, 0, 1],
        'install_resets'                    => [1, 0, 1],
        'suspect_no_auto'                   => [1, 0, 1],
        'state_install_detect'              => [1, 0, 1],
        'default_color_pages_per_cartridge' => [0, 0, 1000000],
        'model_yield_min_cycles'            => [2, 0, 50],
        'readings_stale_days'               => [7, 0, 365],
        'early_install_alert'               => [1, 0, 1],
        'mute_guard'                        => [1, 0, 1],
        'mute_auto_clear'                   => [1, 0, 1],
        'snooze_replaced_max_days'          => [90, 15, 365],
        'resend_followups'                  => [1, 0, 1],
        'courtesy_queued'                   => [1, 0, 1],
        'delivery_date_tolerance_days'      => [1, 0, 30],
        'orphan_slot_days'                  => [14, 0, 365],
        'public_tracking_max'               => [150, 10, 2000],
        'companion_level'                   => [25, 0, 60],
    ];

    /** Valeur d'un réglage de TONER_SETTINGS, ramenée dans ses bornes. */
    public static function getTonerSetting(string $field): int {
        [$default, $min, $max] = self::TONER_SETTINGS[$field];
        $value = self::getInstance()->fields[$field] ?? null;
        return ($value === null || $value === '') ? $default : max($min, min($max, (int) $value));
    }

    /** Valeurs postées de TONER_SETTINGS, bornées ; un réglage absent du formulaire garde sa valeur. */
    public static function readTonerSettings(array $post): array {
        $out = [];
        foreach (self::TONER_SETTINGS as $field => [, $min, $max]) {
            if (array_key_exists($field, $post)) {
                $out[$field] = max($min, min($max, (int) $post[$field]));
            }
        }
        return $out;
    }

    /** Affiche un champ des réglages avec les composants de formulaire de GLPI. */
    public static function configField(string $type, string $name, mixed $value, string $label, array $options = []): void
    {
        \Glpi\Application\View\TemplateRenderer::getInstance()->display('@printgestion/config_field.html.twig', [
            'type' => $type, 'name' => $name, 'value' => $value, 'label' => $label, 'options' => $options,
        ]);
    }

    /** Carte « Fiabilité des alertes et des envois ». */
    private static function showTonerSettingsCard(): void
    {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $switch = static function (string $field, string $label, string $tip): void {
            self::configField('checkbox', $field, self::getTonerSetting($field), $label, [
                'id' => 'pg-' . str_replace('_', '-', $field), 'helper' => $tip,
            ]);
        };
        $number = static function (string $field, string $label, string $tip): void {
            [, $min, $max] = self::TONER_SETTINGS[$field];
            self::configField('number', $field, self::getTonerSetting($field), $label, [
                'min' => $min, 'max' => $max, 'helper' => $tip,
            ]);
        };

        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . $esc(__('Fiabilité des alertes et des envois', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<h5 class='mb-2'>" . $esc(__('Estimation', 'printgestion')) . "</h5><div class='row g-3 mb-3'>";
        $switch('state_alerts', __('Toner sans pourcentage', 'printgestion'),
            __('Toner que l\'imprimante ne chiffre pas (OK, WARNING, -1, -2, -3) : son état vient de l\'inventaire (WARNING = presque vide, pour un toner seulement : un bac de récupération ou un tambour en WARNING a un niveau inconnu) et des alertes de l\'imprimante (toner presque vide, toner vide). « Presque vide » le met à surveiller, « vide » le met en critique ; sans l\'un ni l\'autre, il n\'a pas d\'alerte. Il se commande comme les autres.', 'printgestion'));
        $switch('install_resets', __('Une pose remet le toner à zéro', 'printgestion'),
            __('Pose détectée ou confirmée (« Marquer posée ») : le cycle de la cartouche repart de la pose, même sans hausse de niveau (puce figée), et une alerte coupée par « Ne plus alerter pendant… » est réactivée.', 'printgestion'));
        $switch('suspect_no_auto', __('Estimation douteuse : ni mail ni proposition', 'printgestion'),
            __('Un toner au niveau figé suspect, ou dont les relevés sont arrêtés, reste visible dans les alertes avec son marqueur, mais ne part ni dans le mail « toner bas » ni dans les demandes d\'envoi proposées automatiquement : quelqu\'un vérifie d\'abord.', 'printgestion'));
        $switch('state_install_detect', __('Pose d\'un toner sans pourcentage', 'printgestion'),
            __('Toner sans pourcentage, cartouche livrée : quand l\'imprimante ne le dit plus presque vide ni vide (inventaire ou relevé de la sonde après la livraison), la pose est constatée comme une hausse de niveau. Jamais avant la livraison.', 'printgestion'));
        $number('default_color_pages_per_cartridge', __('Rendement couleur par défaut', 'printgestion'),
            __('Pages couleur par cartouche cyan, magenta ou jaune, quand rien d\'autre n\'est connu. Comme le rendement par défaut : sert seulement à repérer un niveau figé. 0 = le rendement par défaut.', 'printgestion'));
        $number('model_yield_min_cycles', __('Rendement du modèle (cycles mini)', 'printgestion'),
            __('Imprimante neuve, sans mesure ni historique : rendement moyen des imprimantes du même modèle, dès ce nombre de cartouches mesurées. 0 = jamais.', 'printgestion'));
        $number('readings_stale_days', __('Relevés arrêtés après (jours)', 'printgestion'),
            __('Sans inventaire depuis ce nombre de jours, l\'alerte le dit (« relevés arrêtés depuis N j ») et l\'estimation continue au dernier rythme connu. 0 = jamais signalé.', 'printgestion'));
        echo "</div>";

        echo "<h5 class='mb-2'>" . $esc(__('Envois et suivi', 'printgestion')) . "</h5><div class='row g-3'>";
        $switch('early_install_alert', __('Pose avant l\'envoi', 'printgestion'),
            __('Cartouche posée alors que la commande est encore en attente : la commande est gardée et une alerte « cartouche posée avant l\'envoi » laisse le technicien la garder ou l\'annuler. Éteint : la commande est close comme posée.', 'printgestion'));
        $switch('mute_guard', __('Masquage borné des commandes', 'printgestion'),
            __('« Définitivement » refusé sur « Commande sans nouvelles », « Livraison en retard » et « Cartouche posée avant l\'envoi » ; le masquage de ces cartes tombe quand le toner devient critique (s\'il ne l\'était pas déjà au masquage).', 'printgestion'));
        $switch('mute_auto_clear', __('Masquage levé quand c\'est réglé', 'printgestion'),
            __('Une alerte masquée dont le problème est réglé perd son masquage : un nouveau problème sur la même expédition, imprimante ou sonde s\'affiche.', 'printgestion'));
        $number('snooze_replaced_max_days', __('En attente de remplacement, au plus (jours)', 'printgestion'),
            __('« Ne plus alerter jusqu\'au remplacement » : l\'alerte revient pour la prochaine cartouche. Pendant ce temps, ce toner ne peut pas être commandé. Si aucun remplacement n\'est constaté, l\'alerte revient après ce nombre de jours.', 'printgestion'));
        $switch('resend_followups', __('« Renvoyer aux Achats » complet', 'printgestion'),
            __('Après un renvoi réussi, les mails cochés à la commande (planification, courtoisie client) partent, une seule fois.', 'printgestion'));
        $switch('courtesy_queued', __('Courtoisie par la file de GLPI', 'printgestion'),
            __('Les mails de courtoisie partent par la file d\'attente des notifications (tâche queuednotification) et non pendant la page : une grosse commande ne s\'arrête pas à mi-chemin, chaque contact servi est noté.', 'printgestion'));
        $number('delivery_date_tolerance_days', __('Livraison avant départ (jours)', 'printgestion'),
            __('Un transporteur qui annonce une livraison plus de N jours avant le départ enregistré (ancien numéro recopié) : rien n\'est constaté, l\'expédition est signalée.', 'printgestion'));
        $number('orphan_slot_days', __('Emplacement disparu (jours)', 'printgestion'),
            __('Envoi en cours sur un emplacement que l\'imprimante ne remonte plus depuis N jours : rattaché à l\'emplacement de même couleur qui l\'a remplacé, sinon clos (journal). 0 = jamais.', 'printgestion'));
        $number('public_tracking_max', __('Suivi public : colis par passage', 'printgestion'),
            __('Colis lus sur les pages de suivi d\'UPS et de GLS à chaque passage, les plus récents et les moins lus d\'abord ; un numéro inconnu est relu de moins en moins souvent.', 'printgestion'));
        echo "</div></div></div>";
    }

    static function getTypeName($nb = 0) {
        return __('Print Gestion', 'printgestion');
    }

    /**
     * Types de contrat natifs (ContractType) paramétrés « consommables inclus » :
     * une ligne de commande est sous contrat si l'imprimante a un contrat en cours
     * de l'un de ces types. Liste vide = rien n'est sous contrat.
     */
    public static function getConsumablesContractTypes(): array {
        $raw = (string)(self::getInstance()->fields['consumables_contracttypes'] ?? '');
        $ids = array_filter(
            array_map('intval', preg_split('/[,;\s]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: []),
            static fn(int $id) => $id > 0
        );
        return array_values(array_unique($ids));
    }

    /**
     * Interrupteur de feature. Permet de n'activer que ce qu'on utilise
     * (menu + onglets + crons du domaine désactivés sinon → pas de ressources
     * gaspillées). Features : 'contrats' | 'toner' | 'cout'.
     * Défaut activé (1) si la colonne n'existe pas encore (install en cours).
     */
    static function isFeatureEnabled(string $feature): bool {
        global $DB;
        // Table config absente (plugin non installé / uninstall en cours) → aucune
        // feature active : évite que plugin_init interroge des tables supprimées.
        if (!$DB->tableExists(self::getTable())) {
            return false;
        }
        // Fermé par défaut : une colonne absente ou un nom de module mal orthographié désactive le module, il ne
        // l'ouvre jamais en silence. Les colonnes existent avec la valeur 1 dès l'installation (schéma de référence).
        $cfg = self::getInstance();
        $col = 'enable_' . $feature;
        if ($feature === 'miseenservice' && !array_key_exists($col, $cfg->fields) && !self::$miseenservice_column_failed) {
            self::ensureMiseEnServiceColumn($cfg);
        }
        return (int) ($cfg->fields[$col] ?? 0) === 1;
    }

    /**
     * Interrupteur du module « Mise en service », sur une base installée avant lui (version du plugin inchangée,
     * pas de « Mettre à jour ») : colonne ajoutée une fois, allumée comme l'était « Gestion contractuelle », dont la
     * page faisait partie — rien ne change pour l'utilisateur.
     */
    /** Ajout de la colonne déjà tenté sans succès dans cette requête : on ne réessaie pas à chaque appel. */
    private static bool $miseenservice_column_failed = false;

    private static function ensureMiseEnServiceColumn(self $cfg): void {
        global $DB;

        try {
            PluginPrintgestionSchema::ensureColumn(self::getTable(), 'enable_miseenservice', 'tinyint NOT NULL DEFAULT 1');
            $DB->update(self::getTable(), ['enable_miseenservice' => (int) ($cfg->fields['enable_contrats'] ?? 1) === 1 ? 1 : 0], ['id' => (int) $cfg->getID()]);
            $cfg->getFromDB((int) $cfg->getID());
        } catch (Throwable $e) {
            self::$miseenservice_column_failed = true;
            PluginPrintgestionLogger::error('config', 'Interrupteur du module « Mise en service » non créé.', $e);
        }
    }

    /**
     * Icône de l'onglet. Onglet « Print Gestion » de la configuration de GLPI : l'icône du plugin, la même que son menu.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui vaut « fa-empty-icon » et que
     * createTabEntry() remplace alors par rien.
     */
    static function getIcon() {
        return 'ti ti-printer';
    }

    function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) {
        if ($item->getType() == 'Config') {
            return self::createTabEntry(__('Print Gestion', 'printgestion'));
        }
        return '';
    }

    static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
        if ($item->getType() == 'Config') {
            self::showConfigForm();
        }
        return true;
    }

    /** Tables et contexte de configuration : PluginPrintgestionSchema. */
    static function uninstall(Migration $migration) {
        PluginPrintgestionSchema::uninstall();
        return true;
    }

    // ─────────────────────────────────────────────────────────────
    //  FORMULAIRE DE CONFIGURATION
    // ─────────────────────────────────────────────────────────────

    /** Marque le début d'une partie du formulaire (clé d'un onglet de buildConfigTabs(), '' : toujours visible). */
    private static function startConfigPart(string $key): void {
        echo '<!--pg-part:' . $key . '-->';
    }

    /**
     * Les blocs du formulaire rangés par onglet. Un seul formulaire, un seul « Enregistrer » : les autres onglets sont
     * cachés mais toujours là, et partent avec lui — une case absente voudrait dire « coupé ». Un onglet sans bloc
     * (module coupé) n'apparaît pas. Le choix de l'onglet est fait par printgestion.js, qui s'en souvient.
     */
    private static function buildConfigTabs(string $html): string {
        $tabs = [
            'general'       => [__('Général', 'printgestion'), 'ti ti-settings'],
            'contrats'      => [__('Contrats', 'printgestion'), 'ti ti-file-text'],
            'toner'         => [__('Toner', 'printgestion'), 'ti ti-droplet'],
            'envois'        => [__('Envois', 'printgestion'), 'ti ti-package'],
            'transporteurs' => [__('Transporteurs', 'printgestion'), 'ti ti-truck'],
            'notifications' => [__('Notifications', 'printgestion'), 'ti ti-bell'],
            'collecte'      => [__('Collecte', 'printgestion'), 'ti ti-access-point'],
            'facturation'   => [__('Facturation', 'printgestion'), 'ti ti-currency-euro'],
        ];
        $parts = preg_split('/<!--pg-part:([a-z]*)-->/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $body  = (string) array_shift($parts);
        $found = [];
        foreach (array_chunk($parts, 2) as [$key, $part]) {
            if (!isset($tabs[$key]) || trim((string) $part) === '') {
                $body .= $part;
                continue;
            }
            $found[$key] = true;
            $body .= "<div class='pg-config-pane' data-pg-pane='{$key}'" . ($key !== 'general' ? ' hidden' : '') . ">{$part}</div>";
        }
        $nav = '';
        foreach (array_intersect_key($tabs, $found) as $key => [$label, $icon]) {
            $nav .= "<li class='nav-item'><button type='button' class='nav-link" . ($key === 'general' ? ' active' : '') . "' data-pg-config-tab='{$key}'>"
                . "<i class='{$icon} me-1'></i>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</button></li>";
        }
        return "<div class='card mb-3'><div class='card-body py-2 px-3'><ul class='nav nav-tabs nav-bordered printgestion-tabs border-0 flex-wrap mb-0' id='pg-config-tabs'>{$nav}</ul></div></div>"
            . $body . "<script>if (window.pgConfigTabs) { window.pgConfigTabs(); }</script>";
    }

    static function showConfigForm() {
        global $CFG_GLPI;

        if (!Session::haveRight(self::$rightname, READ)) {
            return false;
        }

        $canedit = Session::haveRight(self::$rightname, UPDATE);
        $config  = self::getInstance();

        ob_start();

        // En tête : état réel de l'environnement (contrôles automatiques, journal du plugin compris).
        self::startConfigPart('general');
        PluginPrintgestionConfighealth::showCard($canedit);

        $escape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

        // ── Seuils ────────────────────────────────────────────────
        // Helper : rend un label avec icône d'info et tooltip
        $label_with_tip = function (string $label, string $tip): string {
            $tip_esc = htmlspecialchars($tip, ENT_QUOTES, 'UTF-8');
            return "<label class='form-label'>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                . " <i class='fa-solid fa-circle-info text-muted ms-1' data-bs-toggle='tooltip'"
                . " title=\"{$tip_esc}\"></i></label>";
        };


        // ── Activation des modules (interrupteurs de features) ────────
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Activation des modules', 'printgestion') . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted mb-3'>"
            . __("Désactivez les modules non utilisés : leur menu, leurs onglets et leurs tâches planifiées ne seront pas chargés (aucune ressource consommée).", 'printgestion')
            . "</p>";
        echo "<div class='row'>";
        $feature_toggle = static function (string $feature, string $label) use ($config): void {
            $name = 'enable_' . $feature;
            self::configField('checkbox', $name, $config->fields[$name] ?? 1, $label, ['id' => $name]);
        };
        $feature_toggle('contrats', __('Gestion contractuelle', 'printgestion'));
        $feature_toggle('miseenservice', __('Mise en service', 'printgestion'));
        $feature_toggle('toner', __('Gestion toner & expéditions', 'printgestion'));
        $feature_toggle('cout', __('Coût à la page', 'printgestion'));
        $feature_toggle('deploiement', __('Collecte SNMP / Déploiement Agent', 'printgestion'));
        $feature_toggle('sage', __('Référentiel Sage', 'printgestion'));
        echo "</div></div></div>";

        self::startConfigPart('contrats');
        PluginPrintgestionContractalert::showConfigCard();


        self::startConfigPart('toner');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __("Seuils d'alerte", 'printgestion') . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>" . $escape(__('Ce qui fait passer un toner « à surveiller » puis « critique », l\'estimation des jours restants, la détection d\'une cartouche changée.', 'printgestion')) . "</p>";
        echo "<div class='row'>";

        self::configField('number', 'threshold_days', (int)($config->fields['threshold_days'] ?? 30), __('À surveiller sous (jours restants)', 'printgestion'), [
            'min' => 0, 'helper' => sprintf(__("Nombre de jours restants estimés en-dessous duquel un toner passe en statut « À surveiller ». Les jours restants ne sont montrés, et ne comptent, qu'après %d jours de relevés : avant, seul le pourcentage décide.", 'printgestion'), PluginPrintgestionAlert::RELIABLE_DAYS),
        ]);

        self::configField('number', 'threshold_level', (int)($config->fields['threshold_level'] ?? 15), __('Critique sous (%)', 'printgestion'), [
            'min' => 0, 'max' => 100, 'helper' => sprintf(__("Pourcentage de toner en-dessous duquel une cartouche passe en statut « Critique ». Quand les jours restants sont fiables (au moins %d jours de relevés, consommation mesurée sur l'imprimante), ce sont eux qui décident : le pourcentage n'est plus qu'un filet de sécurité à %d %%. Un pourcentage saisi sur l'imprimante elle-même est toujours respecté.", 'printgestion'), PluginPrintgestionAlert::RELIABLE_DAYS, PluginPrintgestionAlert::SAFETY_LEVEL),
        ]);

        self::configField('number', 'threshold_days_critical', (int)($config->fields['threshold_days_critical'] ?? PluginPrintgestionAlert::DEFAULT_DAYS_CRITICAL), __('Critique sous (jours restants)', 'printgestion'), [
            'min' => 0, 'helper' => __("Nombre de jours restants estimés en-dessous duquel un toner passe en statut « Critique », quel que soit son pourcentage. Réglable aussi imprimante par imprimante (onglet « Seuils d'alerte » de la fiche, ou action « Seuils d'alerte… » du tableau des alertes).", 'printgestion'),
        ]);

        self::configField('number', 'companion_level', self::getTonerSetting('companion_level'), __('Bientôt à commander sous (%)', 'printgestion'), [
            'min' => self::TONER_SETTINGS['companion_level'][1], 'max' => self::TONER_SETTINGS['companion_level'][2],
            'helper' => sprintf(__("À ce pourcentage ou moins, ou en alerte, un toner est proposé, case décochée, quand vous commandez un autre toner de la même imprimante : un seul envoi pour les deux. S'il lui reste plus de %d jours, il n'est pas proposé. Sans jours restants fiables, il passe aussi « À surveiller » à l'écran, sans mail ni demande d'envoi automatique. 0 = rien de tout cela.", 'printgestion'), PluginPrintgestionAlertview::COMPANION_MAX_DAYS),
        ]);

        self::configField('number', 'reminder_days', max(1, (int)($config->fields['reminder_days'] ?? 7)), __('Délai rappel (jours)', 'printgestion'), [
            'min' => 1, 'helper' => __("Nombre de jours après l'envoi d'une cartouche avant de déclencher un rappel automatique (mail + alerte dashboard) si l'installation n'a pas été détectée. Permet d'éviter les cartouches expédiées mais jamais posées. Sert aussi à « Commande sans nouvelles » (onglet Alertes) : une commande toujours « En attente » après ce délai, ni expédiée depuis notre stock ni livrée en direct par le grossiste.", 'printgestion'),
        ]);

        self::configField('checkbox', 'install_reminder', self::isInstallReminderEnabled(), __('Alerte « toujours pas changée »', 'printgestion'), [
            'id' => 'pg-install-reminder', 'helper' => __('Signale une cartouche dont la pose reste non détectée après le délai de rappel.', 'printgestion'),
        ]);

        self::configField('number', 'detection_delta', (int)($config->fields['detection_delta'] ?? 20), __('Delta détection cartouche (%)', 'printgestion'), [
            'min' => 1, 'max' => 100, 'helper' => __("Hausse minimale de niveau toner (en %) entre deux relevés SNMP pour considérer qu'une cartouche a été physiquement remplacée. Ex: 20 signifie qu'une hausse de +20 points (ex: 5% → 80%) déclenche la détection.", 'printgestion'),
        ]);

        self::configField('number', 'wrong_printer_lookback_days', (int)($config->fields['wrong_printer_lookback_days'] ?? 30), __("Fenêtre détection mauvaise imprimante (jours)", 'printgestion'), [
            'min' => 1, 'helper' => __("Pose détectée sur une imprimante qui n'attendait aucun envoi : le plugin cherche dans les N jours précédents un envoi déjà parti (expédié, en transit ou livré) pour une autre imprimante du même site, même référence de cartouche. Il le signale alors en « mauvaise imprimante » sur l'écran Expéditions, à vérifier et confirmer : aucune réattribution automatique.", 'printgestion'),
        ]);

        self::configField('number', 'default_pages_per_cartridge', (int)($config->fields['default_pages_per_cartridge'] ?? 5000), __('Rendement par défaut (pages/cartouche)', 'printgestion'), [
            'min' => 100, 'helper' => __("Pages imprimables avec une cartouche, quand rien d'autre n'est connu. Ne donne jamais de jours restants : sert seulement à repérer un niveau figé. La vraie consommation est mesurée dès que le niveau a baissé de 3 points.", 'printgestion'),
        ]);


        echo "</div></div></div>";

        // ── Anti-double-envoi ─────────────────────────────────────
        self::startConfigPart('envois');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Anti-double-envoi', 'printgestion') . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . __("Un envoi en cours (commandé, expédié, livré mais non posé) bloque toujours une nouvelle commande pour la même machine et le même toner, sans limite de durée. Les réglages ci-dessous ajoutent deux verrous temporaires, contournables en cas de consommation anormale.", 'printgestion')
            . "</p>";
        echo "<div class='row'>";

        self::configField('number', 'guard_days', (int)($config->fields['guard_days'] ?? 5), __('Garde après pose (jours)', 'printgestion'), [
            'min' => 0, 'max' => 365, 'helper' => __("Après une pose détectée ou confirmée sur une machine et un toner, aucune nouvelle commande n'est proposée pendant ce nombre de jours — y compris quand la cartouche a été posée sur une autre machine que prévu. Protège contre une fausse détection ou un niveau qui oscille. 0 = garde désactivée.", 'printgestion'),
        ]);

        self::configField('number', 'guard_bypass_level', (int)($config->fields['guard_bypass_level'] ?? 10), __('Seuil de contournement (%)', 'printgestion'), [
            'min' => 0, 'max' => 100, 'helper' => __("Pendant la garde ou malgré un ticket récent, une commande reste possible si le niveau mesuré du toner est inférieur ou égal à ce seuil (consommation anormale). Ne s'applique jamais à un envoi en cours non posé.", 'printgestion'),
        ]);

        self::configField('number', 'guard_ticket_days', (int)($config->fields['guard_ticket_days'] ?? 10), __('Ticket récent (jours)', 'printgestion'), [
            'min' => 0, 'max' => 365, 'helper' => __("Aucune nouvelle commande si un ticket non résolu lié à la machine a été ouvert il y a moins de ce nombre de jours. 0 = verrou désactivé.", 'printgestion'),
        ]);

        echo "</div></div></div>";

        // — toner → livraison — : estimation, envois et suivi.
        self::startConfigPart('envois');
        self::showTonerSettingsCard();

        // ── Contrats : consommables inclus (sous contrat / hors contrat) ──
        self::startConfigPart('contrats');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Contrats — consommables inclus', 'printgestion') . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . __("Une ligne de commande est « sous contrat » (prix 0) si l'imprimante est liée à un contrat en cours dont le type figure ci-dessous. Sinon elle est « hors contrat » : le prix reste vide, jamais 0. Contrat en cours : date de début atteinte, puis reconduction tacite ou date de fin (début + durée) postérieure à aujourd'hui ; si plusieurs contrats sont en cours, le plus récemment commencé est retenu.", 'printgestion')
            . "</p>";
        echo "<div class='row'><div class='col-md-8'>"
            . $label_with_tip(
                __('Types de contrat « consommables inclus »', 'printgestion'),
                __("Types de contrat GLPI (Configuration → Intitulés → Types de contrat) pour lesquels les consommables sont fournis sans facturation. Aucun type sélectionné : toutes les lignes sont hors contrat.", 'printgestion')
            );
        Dropdown::show('ContractType', [
            'name'     => 'consumables_contracttypes',
            'multiple' => true,
            'value'    => self::getConsumablesContractTypes(),
            'width'    => '100%',
        ]);
        echo "</div></div>";
        echo "</div></div>";

        // ── Fichier Gesconso (commande aux Achats) ───────────────
        self::startConfigPart('envois');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Fichier Gesconso (commande aux Achats)', 'printgestion') . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . __("Colonne Designation : n° de série, lieu et libellé de la cartouche, séparés par le séparateur ci-dessous (espaces compris). Au-delà de la longueur maximale, la désignation est tronquée et un avertissement est affiché.", 'printgestion')
            . "</p>";
        echo "<div class='row'>";
        echo "<div class='col-md-4'>"
            . $label_with_tip(
                __('Séparateur de la désignation', 'printgestion'),
                __("Espaces compris. Le fichier réel importé dans Gesconso utilise « # » entouré d'un espace de chaque côté.", 'printgestion')
            );
        echo "<input type='text' class='form-control' name='gesconso_separator' maxlength='20' value='"
            . htmlspecialchars(PluginPrintgestionGesconso::getSeparator(), ENT_QUOTES, 'UTF-8') . "'></div>";
        echo "<div class='col-md-4'>"
            . $label_with_tip(
                __('Longueur maximale de la désignation', 'printgestion'),
                __("69 par défaut (limite usuelle de Sage ; 67 caractères ont été importés avec succès).", 'printgestion')
            );
        echo "<input type='number' min='10' max='255' class='form-control' name='gesconso_designation_max' value='"
            . PluginPrintgestionGesconso::getDesignationMax() . "'></div>";
        echo "</div></div></div>";

        // ── Lecture des niveaux SNMP : règles par constructeur ────
        self::startConfigPart('toner');
        PluginPrintgestionSnmprule::showConfigCard();

        // ── Notifications natives des demandes d'envoi ───────────
        self::startConfigPart('notifications');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Notifications natives des demandes d\'envoi', 'printgestion') . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . __("Événements GLPI « Demande d'envoi proposée », « en attente (relance) » et « exportée vers les Achats » (Configuration → Notifications, type Demande d'envoi) : créés inactifs, à activer après avoir choisi les destinataires (profil ou groupe des valideurs, Achats…).", 'printgestion')
            . " <a href='" . htmlspecialchars(Notification::getSearchURL(), ENT_QUOTES, 'UTF-8') . "'>" . __('Ouvrir les notifications', 'printgestion') . "</a></p>";
        echo "<div class='row'><div class='col-md-4'>"
            . $label_with_tip(
                __('Relance d\'une demande en attente (jours)', 'printgestion'),
                __("Une demande proposée non validée, ou validée non exportée, depuis ce nombre de jours déclenche l'événement de relance, au plus une fois par période. 0 = relance désactivée.", 'printgestion')
            );
        echo "<input type='number' min='0' max='90' class='form-control' name='demande_reminder_days' value='"
            . (int)($config->fields['demande_reminder_days'] ?? 2) . "'></div></div>";
        echo "</div></div>";

        // Active les tooltips Bootstrap sur les icônes d'info
        echo "<script>
(function() {
  if (typeof bootstrap !== 'undefined' && bootstrap.Tooltip) {
    document.querySelectorAll('[data-bs-toggle=\"tooltip\"]').forEach(function(el) {
      new bootstrap.Tooltip(el);
    });
  }
})();
</script>";


        // ── Card : Rôles & notifications ──────────────────────────
        // Les mails du plugin sont des notifications natives (Configuration → Notifications) : gabarit, activation
        // et destinataires s'y règlent. Les quatre rôles sont proposés là-bas comme destinataires
        // « Rôle … (Print Gestion) » ; c'est ici qu'on dit qui les compose.
        $roles = [
            'planif'     => __('Planification (expédition cartouche)', 'printgestion'),
            'achat'      => __('Achats (commande de cartouches)', 'printgestion'),
            'commercial' => __('Commercial (information client)', 'printgestion'),
            // beta5 : destinataire du clic droit « Transférer › Au technicien » d'Alertes toner.
            'technicien' => __('Technicien (alertes transférées)', 'printgestion'),
        ];

        echo "<div class='card mb-3'><div class='card-header'>"
            . "<h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>" . __('Rôles & notifications', 'printgestion') . "</h3>"
            . "<a class='btn btn-sm btn-outline-primary' href='" . htmlspecialchars(Notification::getSearchURL(), ENT_QUOTES, 'UTF-8') . "'>"
            . "<i class='ti ti-bell me-1'></i>" . __('Ouvrir les notifications', 'printgestion') . "</a>"
            . "</div><div class='card-body'>";

        echo "<div class='alert alert-info py-2 mb-3'>"
            . "<i class='fa-solid fa-circle-info me-1'></i>"
            . __("Les mails du plugin sont des notifications natives de GLPI : modèle, activation et destinataires se règlent dans Configuration → Notifications, où les quatre rôles ci-dessous sont proposés comme destinataires « Rôle … (Print Gestion) ». L'accès aux dashboards reste réglé par les droits de profil (Administration → Profils → Print Gestion).", 'printgestion')
            . "</div>";

        // Les quatre rôles : qui les compose (groupe GLPI ou utilisateurs directs), adresses résolues
        foreach ($roles as $role => $label) {
            $mode        = (string)($config->fields['mode_' . $role] ?? 'group');
            $group_value = (int)($config->fields['group_' . $role] ?? 0);
            // NB: la colonne emails_X stocke en CSV des IDs d'utilisateurs GLPI et des adresses tapées, mêlés
            $chosen      = self::splitRoleRecipients($config->fields['emails_' . $role] ?? '');

            $use_users = ($mode === 'emails'); // 'emails' = legacy name, signifie "users directs"
            $group_div = "printgestion-{$role}-group";
            $users_div = "printgestion-{$role}-users";
            $switch_id = "printgestion-{$role}-switch";
            $resolved  = PluginPrintgestionAlert::resolveRecipientsForRole($role);

            echo "<div class='mb-4 pb-3 border-bottom'>";
            echo "<h5 class='mb-2'>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</h5>";

            // Destinataires : label + switch + panneau dynamique
            echo "<div class='row align-items-start'><div class='col-md-4'><label class='form-label mb-0'>"
                . __('Destinataires', 'printgestion') . "</label></div><div class='col-md-8'>";

            echo "<div class='form-check mb-2'>";
            echo "<input type='hidden' name='mode_{$role}' value='" . ($use_users ? 'emails' : 'group') . "' id='mode_{$role}_hidden'>";
            echo "<input class='form-check-input' type='checkbox' id='{$switch_id}'"
                . ($use_users ? ' checked' : '')
                . " onchange=\"printgestionToggleMode('{$role}', this.checked)\">";
            echo "<label class='form-check-label' for='{$switch_id}'>"
                . __('Utiliser des utilisateurs ou des adresses directes (sinon : groupe GLPI)', 'printgestion') . "</label>";
            echo "</div>";

            // Panneau : groupe GLPI
            echo "<div id='{$group_div}' style='display:" . ($use_users ? 'none' : 'block') . "'>";
            Group::dropdown([
                'name'                => 'group_' . $role,
                'value'               => $group_value,
                'display_emptychoice' => true,
                'emptylabel'          => '-----',
            ]);
            echo "<small class='text-muted d-block mt-1'>"
                . __('Les emails par défaut de tous les utilisateurs du groupe seront utilisés.', 'printgestion')
                . "</small>";
            echo "</div>";

            // Panneau : utilisateurs GLPI et adresses tapées, dans le même champ (comme le demandeur d'un ticket)
            echo "<div id='{$users_div}' style='display:" . ($use_users ? 'block' : 'none') . "'>";
            echo self::renderRoleRecipientsField($role, $chosen);
            echo "<small class='text-muted d-block mt-1'>"
                . __('Choisir des utilisateurs GLPI (leur email par défaut sera utilisé) ou taper une adresse puis Entrée.', 'printgestion')
                . "</small>";
            echo "</div>";

            // Adresses résolues avec la configuration ENREGISTRÉE (enregistrer avant de vérifier).
            echo "<small class='d-block mt-2'>" . __('Adresses résolues :', 'printgestion') . ' '
                . (empty($resolved)
                    ? "<span class='text-danger'>" . __('aucune', 'printgestion') . "</span>"
                    : "<span class='text-success'>" . htmlspecialchars(implode(', ', $resolved), ENT_QUOTES, 'UTF-8') . "</span>")
                . "</small>";

            // Achats et Planification reçoivent le fichier Gesconso : GLPI ne le joint à une adresse qui n'est celle
            // d'aucun utilisateur que si son propre réglage le permet. Dit ici, jamais changé par le plugin.
            $without = $use_users && in_array($role, ['achat', 'planif'], true)
                ? PluginPrintgestionBillingschedule::addressesWithoutAttachment(['emails' => implode(',', $chosen['emails']['valid'])])
                : [];
            if ($without !== []) {
                echo "<small class='d-block mt-1'><i class='ti ti-alert-triangle text-orange me-1' aria-hidden='true'></i>"
                    . htmlspecialchars(sprintf(__('Fichier Gesconso non joint pour %s', 'printgestion'), implode(', ', $without)), ENT_QUOTES, 'UTF-8') . ' '
                    . PluginPrintgestionUi::hint(sprintf(
                        __('Le mail part bien, mais GLPI ne joint pas de fichier à une adresse qui n\'est celle d\'aucun utilisateur. Pour le joindre : mettre à « Oui » « %1$s » (Configuration → Notifications → %2$s). Ce réglage vaut pour toutes les notifications de GLPI.', 'printgestion'),
                        __('Add documents into notifications sent to anonymous users'),
                        NotificationMailingSetting::getTypeName()
                    ))
                    . "</small>";
            }

            echo "</div></div>"; // row
            echo "</div>"; // rôle
        }

        // Les circuits : la notification de chacun, son état, son gabarit, ses destinataires — lus dans GLPI.
        $circuits = PluginPrintgestionNotify::describeCircuits();
        echo self::renderTemplateChoices($circuits);
        echo "<h5 class='mb-2'>" . __('Notifications du plugin', 'printgestion') . "</h5>";
        echo "<p class='text-muted small'>" . __('Chaque envoi du plugin est une notification native : cliquer sur son nom pour changer le modèle ou les destinataires. L\'interrupteur l\'active ou la coupe, enregistré tout de suite. Le fichier Gesconso joint aux commandes est le document archivé de la commande.', 'printgestion') . "</p>";
        $entries = [];
        foreach ($circuits as $event => $circuit) {
            $n         = $circuit['notification'];
            $entries[] = [
                'circuit'      => $circuit['label'],
                'notification' => $n === null
                    ? "<span class='text-danger'>" . __('absente : relancer « Mettre à jour » du plugin', 'printgestion') . "</span>"
                    : "<a href='" . htmlspecialchars(Notification::getFormURLWithID((int) $n['id']), ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars((string) $n['name'], ENT_QUOTES, 'UTF-8') . "</a>",
                'state'        => $n === null ? '' : self::renderNotificationSwitch($event, $n),
                'template'     => $n === null || empty($n['templates_id'])
                    ? '—'
                    : "<a href='" . htmlspecialchars(NotificationTemplate::getFormURLWithID((int) $n['templates_id']), ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars((string) $n['template'], ENT_QUOTES, 'UTF-8') . "</a>",
                'targets'      => $circuit['targets'] === []
                    ? "<span class='text-danger'>" . __('aucun destinataire', 'printgestion') . "</span>"
                    : htmlspecialchars(implode(', ', $circuit['targets']), ENT_QUOTES, 'UTF-8'),
            ];
        }
        echo "<div data-pg-noclick='1'>" . PluginPrintgestionUi::datatable([
            'circuit'      => __('Circuit', 'printgestion'),
            'notification' => __('Notification', 'printgestion'),
            'state'        => __('État', 'printgestion'),
            'template'     => __('Modèle', 'printgestion'),
            'targets'      => __('Destinataires', 'printgestion'),
        ], $entries, ['notification' => 'raw_html', 'state' => 'raw_html', 'template' => 'raw_html', 'targets' => 'raw_html']) . "</div>";

        echo "</div></div>"; // fin card Rôles & notifications

        // ── Card : Mapping SNMP → Cartouches GLPI ─────────────────

        // ── JS : toggle switch entre panneau groupe / panneau users ─
        echo <<<'HTML'
<script>
function printgestionToggleMode(role, useUsers) {
    var g = document.getElementById('printgestion-' + role + '-group');
    var u = document.getElementById('printgestion-' + role + '-users');
    var h = document.getElementById('mode_' + role + '_hidden');
    if (g) g.style.display = useUsers ? 'none' : 'block';
    if (u) u.style.display = useUsers ? 'block' : 'none';
    if (h) h.value = useUsers ? 'emails' : 'group';
}
// Interrupteurs du tableau des notifications : enregistrés tout de suite, sans recharger la page ni perdre la saisie en
// cours. L'écran montre toujours l'état que GLPI a enregistré. Ici et non dans printgestion.js, que le navigateur garde
// en cache d'une copie du plugin à l'autre : l'interrupteur bougerait sans rien enregistrer.
(function () {
    document.querySelectorAll('input[data-pg-notification]').forEach(function (input) {
        var show = function (on) {
            input.checked = on;
            var label = input.parentElement.querySelector('.form-check-label');
            if (label) { label.textContent = input.getAttribute(on ? 'data-pg-on' : 'data-pg-off'); }
        };
        input.addEventListener('change', function () {
            var wanted = input.checked;
            var headers = { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8', 'X-Requested-With': 'XMLHttpRequest' };
            var csrf = document.querySelector('meta[property="glpi:csrf_token"]'); // GLPI 11 ; absent de GLPI 12
            if (csrf) { headers['X-Glpi-Csrf-Token'] = csrf.content; }
            input.disabled = true;
            fetch(input.getAttribute('data-pg-url'), {
                method: 'POST',
                credentials: 'same-origin',
                headers: headers,
                body: 'id=' + encodeURIComponent(input.getAttribute('data-pg-notification'))
                    + '&event=' + encodeURIComponent(input.getAttribute('data-pg-event'))
                    + '&active=' + (wanted ? '1' : '0')
            }).then(function (response) {
                return response.json();
            }).then(function (data) {
                if (!data || data.ok !== true) { throw new Error('refused'); }
                show(data.active === true);
            }).catch(function () {
                show(!wanted);
                if (typeof glpi_toast_error === 'function') { glpi_toast_error(input.getAttribute('data-pg-error')); }
            }).then(function () {
                input.disabled = false;
            });
        });
    });
})();
(function () {
    var $ = window.jQuery;
    if (!$ || !$.fn.select2) { return; }
    var isEmail = function (text) { return /^[^\s@,;]+@[^\s@,;]+\.[^\s@,;]{2,}$/.test(text); };
    document.querySelectorAll('select[data-pg-recipients]').forEach(function (field) {
        var picking = false;
        $(field).select2({
            width: '100%',
            multiple: true,
            tags: true,
            tokenSeparators: [',', ';', ' '],
            placeholder: field.getAttribute('data-pg-placeholder'),
            createTag: function (params) {
                var term = (params.term || '').trim();
                return isEmail(term) ? { id: term, text: term } : null;
            },
            ajax: {
                url: field.getAttribute('data-pg-url'),
                type: 'POST',
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        searchText: params.term || '', right: 'all', entity_restrict: -1, display_emptychoice: 0,
                        page: params.page || 1, page_limit: 20, _idor_token: field.getAttribute('data-pg-token')
                    };
                },
                processResults: function (data) {
                    var found = ((data && data.results) || []).filter(function (r) { return parseInt(r.id, 10) > 0; })
                        .map(function (r) { return { id: String(r.id), text: r.text }; });
                    return { results: found, pagination: { more: found.length >= 20 } };
                }
            }
        });
        // Adresse tapée puis clic ailleurs (sur « Sauvegarder », par exemple) sans Entrée : gardée, pas effacée.
        $(field).on('select2:selecting', function () { picking = true; });
        $(field).on('select2:closing', function () {
            var box = $(field).next('.select2-container').find('.select2-search__field');
            var term = String(box.val() || '').trim();
            var known = Array.prototype.some.call(field.options, function (o) { return o.selected && o.value.toLowerCase() === term.toLowerCase(); });
            if (!picking && isEmail(term) && !known) {
                box.val('');
                field.add(new Option(term, term, true, true));
                $(field).trigger('change');
            }
            picking = false;
        });
    });
})();
</script>
HTML;

        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

        // ── Liaison avec le plugin Gestion (un BL signé vaut preuve de livraison) ──
        // Carte absente d'un GLPI qui n'a pas le plugin Gestion : un réglage qui ne peut rien régler n'a pas à
        // occuper l'écran. Plugin présent mais désactivé : la carte le dit, et l'interrupteur reste réglable.
        self::startConfigPart('envois');
        if (PluginPrintgestionTracking::isGestionPresent()) {
            $link_on     = PluginPrintgestionTracking::isGestionLinkEnabled();
            $link_usable = PluginPrintgestionTracking::isGestionUsable();
            echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
                . $esc(__('Liaison avec le plugin Gestion', 'printgestion')) . "</h3></div><div class='card-body'>";
            echo "<p class='text-muted small mb-3'>"
                . $esc(__('Un BL signé dans le plugin Gestion vaut preuve de livraison : l\'expédition qui porte ce BL passe « livrée » à la seconde où il est signé. C\'est aussi cette liaison qui permet d\'associer des BL à une expédition. Le passage en « livrée » ne clôt pas l\'envoi : seule la pose de la cartouche, vue par un relevé, le clôt.', 'printgestion'))
                . "</p>";
            // Le témoin caché distingue « décochée » de « carte absente » : sans lui, un écran sans cette carte
            // (plugin Gestion retiré) couperait la liaison au premier enregistrement.
            echo "<input type='hidden' name='gestion_link_posted' value='1'><div class='row'>";
            self::configField('checkbox', 'enable_gestion_link', $link_on, __('Activer', 'printgestion'), [
                'id' => 'enable_gestion_link', 'helper' => __('Un bon de livraison signé permet de confirmer la livraison.', 'printgestion'),
            ]);
            echo "</div>";
            // L'état réel sous l'interrupteur : ce que la position de l'interrupteur ne peut pas dire à elle seule.
            if (!$link_usable) {
                echo "<p class='text-warning mb-0'><i class='ti ti-alert-triangle me-1'></i>"
                    . $esc(__('Le plugin Gestion est là mais inutilisable en l\'état (plugin désactivé, module « Bons de livraison » coupé dans ses réglages, ou table des BL absente) : rien ne remontera tant qu\'il n\'est pas actif, interrupteur sur « activée » ou non.', 'printgestion')) . "</p>";
            } elseif (!$link_on) {
                echo "<p class='text-muted mb-0'>"
                    . $esc(__('Coupée : aucun BL signé ne fera passer une expédition en « livrée », et l\'association de BL à une expédition est refusée. Les expéditions déjà livrées le restent.', 'printgestion')) . "</p>";
            } else {
                echo "<p class='text-muted mb-0'>"
                    . $esc(__('Active : le plugin Gestion est actif et sa table des BL est là. Le passage en « livrée » part à la signature, sans attendre ; la tâche automatique de Print Gestion rattrape ensuite ce qu\'aucun clic n\'a déclenché (BL importé déjà signé, par exemple).', 'printgestion')) . "</p>";
            }
            echo "</div></div>";
        }

        self::startConfigPart('toner');
        // ── beta6 : ce que le module Toner montre à tout le monde ; chacun affine dans « Mes préférences » ──
        if (self::isFeatureEnabled('toner')) {
            $pg_e = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
            echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>" . $pg_e(__('Écrans du module Toner', 'printgestion')) . "</h3></div><div class='card-body'>";
            foreach ([
                'enable_prioalerts' => [__('Onglet « Alertes »', 'printgestion'), __('Livraisons en retard, commandes sans nouvelles, cartouches pas posées. Coupé : l\'onglet disparaît pour tout le monde.', 'printgestion')],
                'enable_ordertoday' => [__('Bouton « Commande du jour »', 'printgestion'), __('En haut des alertes toner : toutes les cartouches critiques prêtes, en une commande. Coupé : il disparaît pour tout le monde.', 'printgestion')],
            ] as $column => [$label, $hint]) {
                $on = (int) ($config->fields[$column] ?? 1) === 1;
                echo "<div class='form-check mb-3'><input type='hidden' name='{$column}' value='0'>"
                    . "<input type='checkbox' class='form-check-input' id='pg-{$column}' name='{$column}' value='1'" . ($on ? ' checked' : '') . ">"
                    . "<label class='form-check-label' for='pg-{$column}'>" . $pg_e($label) . "</label>"
                    . "<div class='form-hint'>" . $pg_e($hint) . "</div></div>";
            }
            echo "<p class='text-muted small mb-0'>" . $pg_e(__('Ce qui est allumé ici, chaque utilisateur peut le masquer pour lui-même : Mes préférences → Print Gestion.', 'printgestion')) . "</p></div></div>";
        }

        self::startConfigPart('envois');
        // ── Proposition automatique des demandes d'envoi ──
        // Un choix de fonctionnement, pas une correction : sa place est ici, avec un interrupteur, et non dans la
        // carte de santé qui ne montre que ce qui est cassé. Absente si le module Toner est coupé (l'automatisation
        // n'aurait rien à proposer) ou si la tâche n'est pas enregistrée.
        $propose = self::isFeatureEnabled('toner') ? PluginPrintgestionConfighealth::getProposeTask() : null;
        if ($propose !== null) {
            $propose_on = (int) $propose['state'] !== CronTask::STATE_DISABLE;
            echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
                . $esc(__('Proposition automatique des demandes d\'envoi', 'printgestion')) . "</h3></div><div class='card-body'>";
            echo "<p class='text-muted small mb-3'>"
                . $esc(__('Coupée, rien ne change à ce qui existe : les commandes se font depuis l\'écran Alertes, en cochant des toners puis « Actions → Commander ». Activée, le plugin fait ce travail tout seul chaque heure — une demande par client et par site de livraison, une ligne par cartouche en alerte, au statut « Proposée ». Il ne commande rien et n\'envoie rien : il remplit l\'écran des demandes, que quelqu\'un valide puis exporte aux Achats.', 'printgestion'))
                . "</p>";
            echo "<p class='text-muted small mb-3'>"
                . $esc(__('Ce qu\'il faut savoir avant d\'activer : une ligne proposée bloque la commande de sa cartouche depuis l\'écran Alertes jusqu\'à son export ou son annulation. Le travail se déplace donc des Alertes vers les Demandes — à n\'activer qu\'une fois le flux d\'export en service et suivi, sinon les commandes se bloquent sans que personne les débloque.', 'printgestion'))
                . "</p>";
            // Le témoin caché distingue « décochée » de « carte absente » (module Toner coupé, tâche absente).
            echo "<input type='hidden' name='propose_posted' value='1'><div class='row'>";
            self::configField('checkbox', 'enable_propose', $propose_on, __('Activer', 'printgestion'), [
                'id' => 'enable_propose', 'helper' => __('Crée des propositions à valider avant tout envoi.', 'printgestion'),
            ]);
            echo "</div>";
            if ($propose_on) {
                echo "<p class='text-muted mb-0'>"
                    . $esc(__('La couper arrête les nouvelles propositions, mais n\'efface pas celles déjà faites : elles gardent leur verrou jusqu\'à leur export ou leur annulation.', 'printgestion')) . "</p>";
            } else {
                echo "<p class='text-muted mb-0'>"
                    . $esc(__('Coupée : aucune demande n\'est proposée toute seule. Les demandes déjà proposées, s\'il en reste, gardent leur verrou jusqu\'à leur export ou leur annulation.', 'printgestion')) . "</p>";
            }
            echo "</div></div>";
        }


        // ── Suivi GLS (identifiant client et secret, rien d'autre : les URL sont des constantes du code) ──
        $gls_id     = (string) ($config->fields['gls_client_id'] ?? '');
        $gls_set    = (string) ($config->fields['gls_client_secret'] ?? '') !== '';
        $gls_date   = (string) ($config->fields['gls_secret_date'] ?? '');
        self::startConfigPart('transporteurs');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . $esc(__('Suivi GLS', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . $esc(__('Identifiant client et secret de l\'API GLS (Piste et Trace). Des clés saisies et un dernier appel réussi : le suivi est actif, sans interrupteur. Sans clés, les expéditions GLS s\'affichent comme aujourd\'hui, transporteur et numéro saisis à la main. Le secret est enregistré chiffré et jamais réaffiché.', 'printgestion'))
            . "</p>";
        echo "<div class='row'>";
        self::configField('text', 'gls_client_id', $gls_id, __('Client ID', 'printgestion'), [
            'maxlength' => 255, 'additional_attributes' => ['autocomplete' => 'off'],
        ]);
        ob_start();
        if ($gls_set) {
            // Jamais réaffiché, même partiellement : un état et un bouton « Remplacer » qui dévoile le champ de saisie.
            echo "<div class='d-flex align-items-center gap-2' id='pg-gls-secret-set'><code>••••••••</code> <span class='text-muted small'>"
                . $esc($gls_date !== '' ? sprintf(__('défini le %s', 'printgestion'), Html::convDate($gls_date)) : __('défini', 'printgestion')) . "</span>"
                . "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"document.getElementById('pg-gls-secret-set').classList.add('d-none'); document.getElementById('pg-gls-secret-input').classList.remove('d-none');\">"
                . $esc(__('Remplacer', 'printgestion')) . "</button></div>";
        }
        $secret_status = ob_get_clean();
        self::configField('password', 'gls_client_secret', '', __('Client Secret', 'printgestion'), [
            'id' => 'pg-gls-secret-input', 'maxlength' => 255, 'clearable' => false,
            'input_addclass' => $gls_set ? 'd-none' : '', 'add_field_html' => $secret_status,
            'additional_attributes' => ['autocomplete' => 'new-password'],
            'helper' => __('Laissez vide pour conserver la valeur enregistrée.', 'printgestion'),
        ]);
        echo "</div>";
        if ($gls_set || $gls_id !== '') {
            echo "<button type='submit' name='clear_gls' value='1' class='btn btn-sm btn-outline-danger' formnovalidate onclick=\"return confirm(" . $esc(json_encode(__('Retirer l\'identifiant et le secret GLS ? Les suivis déjà collectés restent en place.', 'printgestion'))) . ");\">"
                . "<i class='ti ti-trash me-1'></i>" . $esc(__('Retirer les clés', 'printgestion')) . "</button>";
        }
        // Demande un jeton et le jette : « connexion établie » ou l'erreur, jamais le jeton.
        $manque = [];
        if ($gls_id === '') {
            $manque[] = __('le Client ID', 'printgestion');
        }
        if (!$gls_set) {
            $manque[] = __('le Client Secret', 'printgestion');
        }
        self::showConnectionTest('test_gls', $manque);
        echo "</div></div>";

        // ── MBE, intermédiaire de transport (identifiant et passphrase, rien d'autre : adresse et système sont des constantes) ──
        $mbe_user = PluginPrintgestionMbeclient::getUsername();
        $mbe_set  = (string) ($config->fields['mbe_passphrase'] ?? '') !== '';
        $mbe_date = (string) ($config->fields['mbe_secret_date'] ?? '');
        $mbe_max  = PluginPrintgestionMbeclient::MAX_CREDENTIAL_LENGTH;
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . $esc(__('MBE (intermédiaire de transport)', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . $esc(__('Identifiant et passphrase de l\'API MBE France (e-link, SOAP). MBE n\'est pas un transporteur : c\'est l\'intermédiaire par lequel les cartouches du stock partent chez le client, confiées à GLS ou à UPS ; le transporteur et son numéro se saisissent comme aujourd\'hui. Avec des identifiants, Print Gestion retrouve chez MBE l\'expédition qui porte le numéro de BL de la commande (ou son numéro transporteur) et lit son statut de livraison : une expédition remise passe « livrée ». Deux passages par jour, 500 appels par jour au plus. MBE seul ne suffit pas et le plugin ne s\'y fie jamais seul : son statut reste « en attente de livraison » plusieurs jours après une remise, donc il est toujours recoupé avec ce que GLS a publié. Sans identifiants, rien n\'est appelé et rien ne change. La passphrase API n\'est pas forcément le mot de passe de la console MBE.', 'printgestion'))
            . "</p>";
        echo "<div class='row mb-2 align-items-center'><div class='col-md-4'>" . $esc(__('Adresse et système', 'printgestion')) . "</div><div class='col-md-5'>"
            . "<code>" . $esc(PluginPrintgestionMbeclient::ENDPOINT) . "</code> <span class='text-muted small'>"
            . $esc(sprintf(__('SOAP 1.1, système %s : fixés dans le code, pas un réglage.', 'printgestion'), PluginPrintgestionMbeclient::SYSTEM)) . "</span></div></div>";
        echo "<div class='row'>";
        self::configField('text', 'mbe_username', $mbe_user, __('Identifiant API', 'printgestion'), [
            'maxlength' => $mbe_max, 'additional_attributes' => ['autocomplete' => 'off'],
        ]);
        ob_start();
        if ($mbe_set) {
            // Jamais réaffichée, même partiellement : un état et un bouton « Remplacer » qui dévoile le champ de saisie.
            echo "<div class='d-flex align-items-center gap-2' id='pg-mbe-secret-set'><code>••••••••</code> <span class='text-muted small'>"
                . $esc($mbe_date !== '' ? sprintf(__('définie le %s', 'printgestion'), Html::convDate($mbe_date)) : __('définie', 'printgestion')) . "</span>"
                . "<button type='button' class='btn btn-sm btn-outline-secondary' onclick=\"document.getElementById('pg-mbe-secret-set').classList.add('d-none'); document.getElementById('pg-mbe-secret-input').classList.remove('d-none');\">"
                . $esc(__('Remplacer', 'printgestion')) . "</button></div>";
        }
        $secret_status = ob_get_clean();
        self::configField('password', 'mbe_passphrase', '', __('Passphrase API', 'printgestion'), [
            'id' => 'pg-mbe-secret-input', 'maxlength' => $mbe_max, 'clearable' => false,
            'input_addclass' => $mbe_set ? 'd-none' : '', 'add_field_html' => $secret_status,
            'additional_attributes' => ['autocomplete' => 'new-password'],
            'helper' => __('Laissez vide pour conserver la valeur enregistrée.', 'printgestion'),
        ]);
        echo "</div>";
        if ($mbe_set || $mbe_user !== '') {
            echo "<button type='submit' name='clear_mbe' value='1' class='btn btn-sm btn-outline-danger' formnovalidate onclick=\"return confirm(" . $esc(json_encode(__('Retirer l\'identifiant et la passphrase MBE ? Plus aucun appel MBE ensuite.', 'printgestion'))) . ");\">"
                . "<i class='ti ti-trash me-1'></i>" . $esc(__('Retirer les identifiants', 'printgestion')) . "</button>";
        }
        // Lit la liste des sept derniers jours, page 1, et la jette : « connexion établie » ou l'erreur, jamais un
        // identifiant. C'est aussi le seul contrôle qui prouve que la lecture du XML de MBE fonctionne pour de vrai.
        $manque = [];
        if ($mbe_user === '') {
            $manque[] = __('l\'identifiant API', 'printgestion');
        }
        if (!$mbe_set) {
            $manque[] = __('la passphrase API', 'printgestion');
        }
        self::showConnectionTest('test_mbe', $manque);
        echo "</div></div>";

        // ── Pages de suivi publiques d'UPS et de GLS France (aucune clé : un interrupteur et un test) ──
        $public_on = PluginPrintgestionPublictracking::isEnabled();
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . $esc(__('Vérification par les pages de suivi publiques (UPS, GLS)', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<p class='text-muted small mb-3'>"
            . $esc(__('En plus de l\'API GLS, de MBE et du BL signé, sans rien remplacer : pour chaque expédition UPS ou GLS partie et pas encore livrée, Print Gestion lit ce qu\'affichent les pages de suivi d\'UPS et de GLS France, comme le ferait le destinataire. Une remise au destinataire fait passer l\'expédition « livrée » ; un dépôt en point relais ou en UPS Access Point, un retour à l\'expéditeur ou une anomalie ne la font pas passer. Aucune clé à saisir, et c\'est la seule lecture d\'UPS lui-même. Dans la tâche de suivi, une fois par heure au plus, pour les expéditions parties depuis 30 jours au plus.', 'printgestion'))
            . "</p>";
        echo "<p class='text-muted small mb-3'>"
            . $esc(__('Ces pages ne sont pas des API publiées : UPS ou GLS peuvent les changer sans prévenir, et la page UPS est gardée par un filtre anti-robots qui peut refuser l\'accès. Rien n\'est alors conclu : le transporteur est laissé de côté quelques heures et la carte Santé le signale.', 'printgestion'))
            . "</p>";
        // Le témoin caché distingue « décochée » de « carte absente », comme pour la liaison avec le plugin Gestion.
        echo "<input type='hidden' name='public_tracking_posted' value='1'><div class='row'>";
        self::configField('checkbox', 'enable_public_tracking', $public_on, __('Activer', 'printgestion'), [
            'id' => 'enable_public_tracking', 'helper' => __('Consulte les pages de suivi publiques pour les expéditions.', 'printgestion'),
        ]);
        echo "</div>";
        // Un numéro UPS et un code GLS inventés, que chacun dit inconnus : la page est jointe et sa réponse comprise.
        self::showConnectionTest('test_public', []);
        echo "</div></div>";
        // 1.0.2 : un second « </div></div> » fermait ici le bloc du formulaire : tout ce qui suit (Collecte SNMP, relevé
        // demandé au client, règles SNMP…) était hors du formulaire, et « Sauvegarder » ne l'envoyait pas.


        self::startConfigPart('collecte');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>" . $escape(__('Collecte SNMP', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<div class='row'>";
        echo "<div class='col-md-4'>"
            . $label_with_tip(
                __('Imprimante muette après (jours)', 'printgestion'),
                __("Sans inventaire depuis ce nombre de jours, une imprimante (ou l'agent qui l'inventorie) est signalée muette dans l'onglet « Imprimantes collectées » : elle ne peut plus déclencher d'alerte toner.", 'printgestion')
            );
        echo "<input type='number' min='1' max='365' class='form-control' name='silent_days' value='"
            . PluginPrintgestionCollect::getSilentDays() . "'>";
        // Réglage natif voisin, affiché et jamais redéfini : GLPI nettoie (supprime) un agent sans contact après ce délai.
        // L'alerte « sonde muette » doit arriver avant : seuil du plugin plus court que le délai natif.
        $stale_days = (int) Config::getConfigurationValue('inventory', 'stale_agents_delay');
        $inventory_url = $CFG_GLPI['root_doc'] . '/front/inventory.conf.php';
        echo "<div class='form-hint'>" . ($stale_days > 0
            ? sprintf(htmlspecialchars(__('GLPI nettoie un agent sans contact après %1$d jours (%2$s). Ce seuil doit rester plus court.', 'printgestion'), ENT_QUOTES, 'UTF-8'),
                $stale_days, "<a href='" . htmlspecialchars($inventory_url, ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars(__('Administration → Inventaire, nettoyage des agents', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</a>")
            : sprintf(htmlspecialchars(__('GLPI ne nettoie pas les agents sans contact (%s).', 'printgestion'), ENT_QUOTES, 'UTF-8'),
                "<a href='" . htmlspecialchars($inventory_url, ENT_QUOTES, 'UTF-8') . "'>" . htmlspecialchars(__('Administration → Inventaire, nettoyage des agents', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</a>")) . "</div>";
        if ($stale_days > 0 && PluginPrintgestionCollect::getSilentDays() >= $stale_days) {
            echo "<div class='alert alert-warning mt-2 mb-0'>" . htmlspecialchars(sprintf(
                __('Seuil de %1$d jours ≥ délai de nettoyage de GLPI (%2$d jours) : l\'alerte « sonde muette » arriverait après que GLPI a supprimé l\'agent — et une sonde éteinte pendant des congés serait effacée avant d\'être signalée. Baisser ce seuil, ou allonger le délai dans GLPI.', 'printgestion'),
                PluginPrintgestionCollect::getSilentDays(),
                $stale_days
            ), ENT_QUOTES, 'UTF-8') . "</div>";
        }
        echo "</div>";
        // Délais avant l'alerte d'une imprimante arrêtée ; en deçà, la situation reste dans son historique. Le papier, le bac
        // de sortie et la pause n'alertent jamais (PluginPrintgestionPrinterstatus).
        foreach ([
            ['printer_jam_hours', PluginPrintgestionPrinterstatus::getJamHours(), __('Bourrage ou capot : alerte après (h)', 'printgestion'),
                __('Le client s\'en occupe d\'habitude dans la journée. Dégagé avant : aucune alerte, la ligne reste dans l\'historique de l\'imprimante.', 'printgestion')],
            ['printer_block_hours', PluginPrintgestionPrinterstatus::getBlockHours(), __('Imprimante bloquée : alerte après (h)', 'printgestion'),
                __('Pièce absente, ou message critique que Print Gestion ne connaît pas. Une panne ou un entretien dû alerte tout de suite ; le papier et le bac de sortie plein, jamais.', 'printgestion')],
        ] as [$field, $hours, $label, $tip]) {
            echo "<div class='col-md-4'>" . $label_with_tip($label, $tip)
                . "<input type='number' min='1' max='720' class='form-control' name='" . $field . "' value='" . (int) $hours . "'></div>";
        }

        echo "</div>";
        // beta5 : raccordement sans saisie. Le témoin caché distingue « décochée » de « non envoyée ».
        $auto_racc = (int) ($config->fields['auto_raccordement'] ?? 1) === 1;
        echo "<div class='row'>";
        self::configField('checkbox', 'auto_raccordement', $auto_racc, __('Raccordement sans saisie', 'printgestion'), ['id' => 'pg-auto-raccordement']);
        echo "</div>";
        echo "<div class='form-hint'>" . $escape(__('Quand une sonde est installée sans qu\'aucune adresse d\'imprimante soit saisie, GLPI balaie de lui-même le réseau du poste (254 adresses au plus, communauté SNMP « public ») et crée le raccordement. Les imprimantes trouvées n\'ont plus qu\'à recevoir leur lieu et leur contrat. Coupé : sans adresse saisie, rien n\'est créé, comme avant.', 'printgestion')) . "</div>";
        // 1.0.2 : découvertes des sondes limitées aux imprimantes (règle d'import gérée par le plugin). Même témoin
        // caché que la liaison Gestion : un formulaire rendu sans ce bloc ne coupe rien.
        $probe_status = PluginPrintgestionProbefilter::getStatus();
        echo "<input type='hidden' name='probe_filter_posted' value='1'>";
        echo "<div class='row'>";
        self::configField('checkbox', 'probe_filter', $probe_status['setting'], __('Sondes : importer uniquement les imprimantes', 'printgestion'), ['id' => 'pg-probe-filter']);
        echo "</div>";
        echo "<div class='form-hint'>" . $escape(__('Ce qu\'une sonde trouve en balayant le réseau n\'entre dans GLPI que si c\'est une imprimante. Coupé : GLPI importe comme avant.', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Un PC sans agent, un téléphone, une box ou un switch croisé par une sonde n\'est pas créé. Une règle d\'import de GLPI, gérée par Print Gestion, en tête de liste. Pas concernés : les agents installés autrement, l\'inventaire du PC sonde lui-même et le relevé des équipements déjà dans GLPI. Rien n\'est supprimé : ce qui a été créé avant reste dans le parc.', 'printgestion'))
            . "</div>";
        $probe_icon = $probe_status['ok'] ? 'ti-circle-check text-green' : 'ti-alert-triangle text-orange';
        echo "<div class='small mt-1'><i class='ti " . $probe_icon . " me-1'></i>" . $escape(PluginPrintgestionProbefilter::describeStatus($probe_status))
            . " <a href='" . $escape(RuleImportAsset::getSearchURL()) . "'>" . $escape(__('Règles d\'import', 'printgestion')) . "</a></div>";
        if (PluginPrintgestionProbefilter::canRepair($probe_status) && Session::haveRight('config', UPDATE)) {
            echo "<button type='submit' name='probe_filter_repair' value='1' data-pg-submit-once='1' class='btn btn-sm btn-outline-primary mt-2' formnovalidate>"
                . "<i class='ti ti-tool me-1'></i>" . $escape(__('Remettre la règle en état', 'printgestion')) . "</button>";
        }
        echo "<p class='text-muted small mt-3 mb-0'><i class='ti ti-arrow-right me-1'></i><a href='" . $escape(PluginPrintgestionAgentdeploy::getPageURL('reglages')) . "'>"
            . $escape(__('Réglages des sondes : page « Installeur GLPI Agent », « Réglages »', 'printgestion')) . "</a></p>";
        echo "</div></div>";

        // beta5 : relevé demandé au client par mail, pour les imprimantes sans sonde. Coupé par défaut : aucun mail ne
        // part chez un client sans que ce soit voulu.
        if (self::isFeatureEnabled('toner')) {
            $cr_on = (int) ($config->fields['enable_clientreading'] ?? 0) === 1;
            echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>" . $escape(__('Relevé demandé au client (imprimantes sans sonde)', 'printgestion')) . "</h3></div><div class='card-body'>";
            echo "<p class='text-muted small mb-3'>" . $escape(__('Pour une imprimante sous contrat que personne ne relève (ni sonde, ni relevé récent), le plugin envoie un mail au contact de son lieu, avec un lien pour saisir le compteur et les niveaux, sans compte GLPI. Le relevé reçu vaut un relevé manuel. Sans réponse, les personnes de la notification « Relevé client sans réponse » sont prévenues : c\'est le moment d\'appeler ; une imprimante sans aucun contact connu leur est signalée tout de suite. Les mails partent en journée, du lundi au vendredi (tâche automatique PrintgestionClientReadings, plage 8 h – 18 h).', 'printgestion')) . "</p>";
            echo "<div class='row'>";
            self::configField('checkbox', 'enable_clientreading', $cr_on, __('Activer les demandes de relevé', 'printgestion'), ['id' => 'pg-clientreading']);
            echo "</div>";
            echo "<div class='row'><div class='col-md-4'>"
                . $label_with_tip(__('Demander un relevé tous les (jours)', 'printgestion'), __('Délai depuis le dernier relevé connu de l\'imprimante (ou depuis la dernière demande) avant d\'envoyer un nouveau mail à son contact.', 'printgestion'))
                . "<input type='number' min='7' max='365' class='form-control' name='clientreading_days' value='" . (int) ($config->fields['clientreading_days'] ?? 30) . "'></div>";
            echo "<div class='col-md-4'>"
                . $label_with_tip(__('Sans réponse après (jours) : prévenir', 'printgestion'), __('Un relevé demandé et toujours pas reçu après ce délai est signalé une fois, par mail, aux destinataires de la notification « Relevé client sans réponse » (rôle Commercial par défaut, à changer dans Configuration → Notifications).', 'printgestion'))
                . "<input type='number' min='1' max='90' class='form-control' name='clientreading_alert_days' value='" . (int) ($config->fields['clientreading_alert_days'] ?? 7) . "'></div>";
            // Coût à la page : un jour fixe fait arriver les compteurs avant la facturation du mois.
            echo "<div class='col-md-4'>"
                . $label_with_tip(__('Jour du mois des demandes', 'printgestion'), __('Les demandes partent à partir de ce jour du mois (1 à 28), une fois par échéance, au premier passage de la tâche en semaine : le 25, les compteurs arrivent avant la facturation. 0 : dès que l\'intervalle est écoulé.', 'printgestion'))
                . "<input type='number' min='0' max='28' class='form-control' name='clientreading_day' value='" . (int) ($config->fields['clientreading_day'] ?? 0) . "'></div></div>";
            echo "</div></div>";
        }

        // 1.0.3 : tickets GLPI automatiques des imprimantes et des sondes en difficulté (réglages à part, même formulaire).
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            PluginPrintgestionAutoticket::showConfigCard($canedit);
        }

        // Coût à la page : ce qui protège une facture.
        self::startConfigPart('facturation');
        if (self::isFeatureEnabled('cout')) {
            PluginPrintgestionBilling::showConfigCard((array) $config->fields);
        }

        self::startConfigPart('general');
        self::showOrphansCard();
        self::startConfigPart('toner');
        self::showSnmpMappingCard();
        // Une seule fenêtre pour les deux tests de connexion, rendue en fin de formulaire, hors des onglets.
        self::startConfigPart('');
        self::showTestModal();

        $html = self::buildConfigTabs((string) ob_get_clean());
        if (!$canedit) {
            // Lecture seule réelle : champs, listes, zones de texte et boutons d'envoi désactivés ; les boutons
            // « type=button » (chevrons, fenêtres d'information) restent utilisables.
            $html = (string) preg_replace('/<(input|select|textarea)\b(?![^>]*\bdisabled\b)/i', '<$1 disabled', $html);
            $html = (string) preg_replace('/<button\b(?![^>]*type=[\'"]button[\'"])(?![^>]*\bdisabled\b)/i', '<button disabled', $html);
        }
        \Glpi\Application\View\TemplateRenderer::getInstance()->display('@printgestion/config.html.twig', [
            'content' => $html,
            'canedit' => $canedit,
            'form_id' => self::FORM_ID,
            'action' => $config->getFormURL(),
            'id' => $config->getID(),
            'with_csrf' => false,
        ]);
        // Modèles de mails : l'état de chacun, et de quoi reprendre le texte du plugin. Formulaire à part, sous celui de la
        // page ; il suit l'onglet « Notifications », d'où le second appel (le premier est passé avant lui).
        $card = $canedit ? PluginPrintgestionMailtemplate::card(PluginPrintgestionNotify::mailDefs(), $config->getFormURL()) : '';
        if ($card !== '') {
            echo "<div class='container-fluid pg-config-pane' data-pg-pane='notifications' hidden>{$card}</div>"
                . "<script>if (window.pgConfigTabs) { window.pgConfigTabs(); }</script>";
        }
        return true;
    }

    /**
     * Destinataires d'un rôle tels qu'ils sont enregistrés ou envoyés par le formulaire : identifiants d'utilisateurs de
     * GLPI et adresses tapées, mêlés.
     *
     * @param array|string|null $raw liste, ou CSV de la colonne emails_X
     * @return array ['users' => int[], 'emails' => ['valid' => string[], 'invalid' => string[]]]
     */
    public static function splitRoleRecipients($raw): array {
        return PluginPrintgestionBillingschedule::splitRecipients(
            is_array($raw) ? $raw : (preg_split('/[,;\s]+/u', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [])
        );
    }

    /**
     * Champ des destinataires directs d'un rôle : recherche parmi les utilisateurs de GLPI (point d'entrée natif
     * ajax/getDropdownUsers.php, avec son jeton), ou adresse tapée. Mis en forme par le script de la carte.
     */
    private static function renderRoleRecipientsField(string $role, array $chosen): string {
        global $CFG_GLPI;

        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = "<select multiple class='form-select' name='emails_" . $esc($role) . "[]' data-pg-recipients='1'"
            . " aria-label='" . $esc(__('Destinataires', 'printgestion')) . "'"
            . " data-pg-url='" . $esc(($CFG_GLPI['root_doc'] ?? '') . '/ajax/getDropdownUsers.php') . "'"
            . " data-pg-token='" . $esc(Session::getNewIDORToken(User::class, ['right' => 'all', 'entity_restrict' => -1])) . "'"
            . " data-pg-placeholder='" . $esc(__('Nom d\'un utilisateur ou adresse de messagerie', 'printgestion')) . "'>";
        foreach ($chosen['users'] as $users_id) {
            $html .= "<option value='" . (int) $users_id . "' selected>" . $esc(getUserName((int) $users_id)) . '</option>';
        }
        foreach ($chosen['emails']['valid'] as $email) {
            $html .= "<option value='" . $esc($email) . "' selected>" . $esc($email) . '</option>';
        }
        return $html . '</select>';
    }

    /**
     * État d'une notification du plugin : un interrupteur enregistré tout de suite (ajax/notification_state.php) pour
     * qui a le droit natif de la modifier, sinon l'état seul. Sans « name » : jamais envoyé avec le formulaire.
     */
    private static function renderNotificationSwitch(string $event, array $row): string {
        $on     = (int) $row['is_active'] === 1;
        $labels = [__('Inactive', 'printgestion'), __('Active', 'printgestion')];
        if (!self::canUpdate() || !(new Notification())->can((int) $row['id'], UPDATE)) {
            return $on
                ? "<span class='badge bg-green text-green-fg'>" . $labels[1] . '</span>'
                : "<span class='badge bg-secondary text-secondary-fg'>" . $labels[0] . '</span>';
        }
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        return "<label class='form-check form-switch mb-0 text-nowrap'>"
            . "<input type='checkbox' class='form-check-input' role='switch'" . ($on ? ' checked' : '')
            . " aria-label='" . $esc($row['name']) . "' data-track-changes=''"
            . " data-pg-notification='" . (int) $row['id'] . "' data-pg-event='" . $esc($event) . "'"
            . " data-pg-url='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/ajax/notification_state.php') . "'"
            . " data-pg-on='" . $esc($labels[1]) . "' data-pg-off='" . $esc($labels[0]) . "'"
            . " data-pg-error='" . $esc(__('État non enregistré : recharger la page, puis réessayer.', 'printgestion')) . "'>"
            . "<span class='form-check-label'>" . $esc($labels[$on ? 1 : 0]) . '</span></label>';
    }

    /**
     * Modèles des deux mails du lien d'installation (le lien, le code à 6 chiffres), choisis dans une liste et enregistrés
     * avec le formulaire. Le choix vit sur la notification de GLPI (Notify::setTemplate()) : le champ caché dit ce que
     * l'écran montrait, pour qu'une page restée ouverte ne défasse pas un choix fait ailleurs depuis. Rien sans le module
     * des sondes. Sans droit de modifier la notification : le nom du modèle, et pourquoi.
     */
    private static function renderTemplateChoices(array $circuits): string {
        if (!self::isFeatureEnabled('deploiement')) {
            return '';
        }
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $labels = [
            'installlink_send' => __('Modèle du mail du lien', 'printgestion'),
            'installlink_code' => __('Modèle du mail du code à 6 chiffres', 'printgestion'),
        ];
        $html = '';
        foreach ($labels as $event => $label) {
            $row = $circuits[$event]['notification'] ?? null;
            if ($row === null) {
                continue; // le tableau « Notifications du plugin » dit quoi faire
            }
            $current = (int) $row['templates_id'];
            $html   .= "<div class='col-md-6'><label class='form-label mb-1'>" . $esc($label) . PluginPrintgestionUi::hint(sprintf(
                __('Pour en créer un : Configuration → Notifications → Modèles de notifications, ouvrir le modèle d\'origine, Actions → « Clôner ». Puis changer le texte de la copie, onglet « Traductions de modèle », en y laissant la balise %s.', 'printgestion'),
                PluginPrintgestionNotify::CHOSEN_TEMPLATES[$event]
            )) . '</label>';
            $lock = PluginPrintgestionNotify::getTemplateLock((int) $row['id']);
            if ($lock === '') {
                $html .= Dropdown::show(NotificationTemplate::class, [
                    'name'                => 'template_' . $event,
                    'value'               => $current,
                    'condition'           => ['itemtype' => PluginPrintgestionInstalllink::class],
                    'display_emptychoice' => $current === 0,
                    'width'               => '100%',
                    'display'             => false,
                ]) . "<input type='hidden' name='template_shown_{$event}' value='{$current}'>";
            } else {
                $html .= '<div>' . $esc($row['template'] ?? '—') . PluginPrintgestionUi::hint($lock) . '</div>';
            }
            $html .= '</div>';
        }
        return $html === '' ? '' : "<h5 class='mb-2'>" . __('Mails du lien d\'installation', 'printgestion') . "</h5><div class='row g-3 mb-4 pb-3 border-bottom'>{$html}</div>";
    }

    /**
     * Bouton « Tester la connexion » d'une intégration, **toujours affiché et toujours actif**.
     *
     * Toujours affiché : un bouton absent tant que les clés ne sont pas enregistrées laisse croire qu'il n'y a rien à
     * tester, et on cherche longtemps. Toujours actif : un bouton désactivé est délavé par le thème au point de
     * disparaître sur fond blanc — cliqué sans clés, celui-ci répond « non saisis », ce qui se lit et ne dépend
     * d'aucun style.
     *
     * Une ligne dit ce qui manque encore, et pourquoi saisir ne suffit pas : le test appelle l'API avec ce qui est
     * **enregistré**, jamais avec ce qui est affiché à l'écran.
     *
     * Pas de `data-pg-submit-once` ici, et c'est important : cet attribut fait que le formulaire QUI LE CONTIENT ne
     * part qu'une fois et que ses boutons d'envoi reçoivent la classe `disabled` — sur laquelle Bootstrap coupe les
     * clics. Tant que ce bouton n'existait qu'avec des clés enregistrées, le grand formulaire de configuration n'était
     * pas concerné ; permanent, il y soumettrait « Enregistrer » tout entier. Un test de connexion est un appel court,
     * il n'a pas besoin de ce garde-fou — le formulaire de configuration, lui, a besoin de partir à chaque clic.
     *
     * @param string   $action nom du bouton posté (test_gls, test_mbe)
     * @param string[] $manque ce qui n'est pas encore enregistré, déjà rédigé (« le Client ID », « le secret »…)
     */
    protected static function showConnectionTest(string $action, array $manque): void {
        global $CFG_GLPI;

        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        // Reste un bouton d'envoi : sans JS (ou sans Bootstrap), le formulaire part et config.form.php rend le
        // résultat en message, comme avant. `data-pg-test` dit au JS qu'il peut faire mieux — appeler en AJAX et
        // afficher la réponse dans une fenêtre, sans recharger la page ni perdre la saisie en cours.
        //
        // L'adresse et les deux phrases d'attente et d'échec sont posées ici : le JS ne fabrique aucun texte
        // affiché, il n'a pas accès aux traductions.
        echo "<button type='submit' name='" . $esc($action) . "' value='1' data-pg-test='" . $esc($action) . "'"
            . " data-pg-test-url='" . $esc($CFG_GLPI['root_doc'] . '/plugins/printgestion/ajax/test_connection.php') . "'"
            . " data-pg-test-wait='" . $esc(__('Appel en cours…', 'printgestion')) . "'"
            . " data-pg-test-error='" . $esc(__('Le test n\'a pas abouti : GLPI n\'a pas répondu. Réessayer, ou recharger la page.', 'printgestion')) . "'"
            . " data-pg-test-http='" . $esc(__('Réponse inattendue de GLPI (ce n\'est pas le transporteur qui a répondu)', 'printgestion')) . "'"
            . " class='btn btn-sm btn-outline-primary ms-1' formnovalidate><i class='ti ti-plug-connected me-1'></i>"
            . $esc(__('Tester la connexion', 'printgestion')) . "</button>";
        if (!empty($manque)) {
            $liste = count($manque) > 1
                ? implode(', ', array_slice($manque, 0, -1)) . ' ' . __('et', 'printgestion') . ' ' . end($manque)
                : $manque[0];
            echo "<div class='text-muted small mt-2'><i class='ti ti-info-circle me-1'></i>" . $esc(sprintf(
                __('Encore à enregistrer : %s. Le test appelle l\'API avec ce qui est en base, jamais avec ce qui est saisi à l\'écran.', 'printgestion'),
                $liste
            )) . "</div>";
        }
    }

    /**
     * Fenêtre unique où s'affiche le résultat d'un test de connexion. Rendue une seule fois pour les deux
     * intégrations : c'est le JS qui la remplit et l'ouvre, le titre et le corps changent selon le test.
     */
    protected static function showTestModal(): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        echo "<div class='modal fade' id='pg-test-modal' tabindex='-1' aria-hidden='true'>"
            . "<div class='modal-dialog modal-dialog-centered'><div class='modal-content'>"
            . "<div class='modal-header'><h5 class='modal-title' id='pg-test-modal-title'>"
            . $esc(__('Test de connexion', 'printgestion')) . "</h5>"
            . "<button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='" . $esc(__('Fermer', 'printgestion')) . "'></button></div>"
            . "<div class='modal-body' id='pg-test-modal-body'></div>"
            . "<div class='modal-footer'><button type='button' class='btn btn-outline-secondary' data-bs-dismiss='modal'>"
            . $esc(__('Fermer', 'printgestion')) . "</button></div>"
            . "</div></div></div>";
    }

    /**
     * Lignes orphelines (objet de rattachement purgé, entité indéterminée) : restées à l'entité racine, non
     * récursives, donc invisibles des comptes clients. Listées ici pour qu'un administrateur tranche ; le
     * plugin ne les supprime ni ne les rattache d'office. Affiché aux seuls comptes qui voient la racine.
     */
    protected static function showOrphansCard(): void {
        if (!Session::haveAccessToEntity(0)) {
            return;
        }
        $orphans = PluginPrintgestionEntityscope::findOrphans();
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Lignes sans objet de rattachement', 'printgestion') . "</h3></div><div class='card-body'>";
        if (empty($orphans)) {
            echo "<p class='text-muted mb-0'>" . __('Aucune : toutes les lignes ont une entité déterminée.', 'printgestion') . "</p>";
        } else {
            echo "<p class='text-muted small'>"
                . __('Imprimante, expédition, demande ou contrat purgé et entité impossible à retrouver : ces lignes restent à l\'entité racine, invisibles des comptes clients. À trancher par un administrateur (voir la documentation de maintenance, « Lignes sans objet de rattachement »).', 'printgestion')
                . "</p>";
            // Texte brut : le gabarit échappe lui-même. Le nombre reste en texte, sans séparateur de milliers (comme avant).
            $entries = [];
            foreach ($orphans as $table => $orphan) {
                $entries[] = [
                    'table' => $table,
                    'count' => (string) (int) $orphan['count'],
                    'ids'   => '#' . implode(', #', $orphan['ids']) . ($orphan['count'] > count($orphan['ids']) ? '…' : ''),
                ];
            }
            echo PluginPrintgestionUi::datatable([
                'table' => __('Table', 'printgestion'),
                'count' => __('Lignes', 'printgestion'),
                'ids'   => __('Identifiants', 'printgestion'),
            ], $entries);
        }
        echo "</div></div>";
    }

    /**
     * Carte éditable "Mapping SNMP → Cartouches GLPI" — édition inline.
     *
     * Une ligne par propriété SNMP unique (pas de doublon constructeur).
     * Chaque ligne est un mini-formulaire avec dropdown type + couleur + Save + Delete.
     * Ligne d'ajout en bas du tableau.
     */
    protected static function showSnmpMappingCard(): void {
        global $DB;

        echo "<div class='card mb-3'>";
        echo "<div class='card-header'><h3 class='card-title'><i class='ti ti-settings me-2' aria-hidden='true'></i>"
            . __('Mapping SNMP → Cartouches GLPI (fallback)', 'printgestion') . "</h3></div>";
        echo "<div class='card-body'>";

        // Bandeau info TOUJOURS visible
        echo "<div class='alert alert-info py-2 mb-2'>"
            . "<i class='fa-solid fa-lightbulb me-1'></i>"
            . __("<strong>Méthode recommandée</strong> : associe directement les propriétés SNMP "
                . "depuis la fiche de chaque cartouche (onglet <strong>Print Gestion</strong> après avoir "
                . "déclaré les modèles d'imprimantes compatibles). Plus simple et sans créer de types. "
                . "Cette section ici reste utile uniquement comme fallback basé sur les types GLPI.", 'printgestion')
            . "</div>";

        // Bouton toggle : flèche qui replie/déploie le tableau en dessous
        echo "<div class='text-center mb-2'>";
        echo "<button type='button' class='btn btn-sm btn-outline-secondary' "
            . "data-bs-toggle='collapse' data-bs-target='#printgestion-mapping-collapse' "
            . "aria-expanded='false' aria-controls='printgestion-mapping-collapse' "
            . "id='printgestion-mapping-toggle' data-label-show='" . htmlspecialchars(__('Afficher le tableau', 'printgestion'), ENT_QUOTES, 'UTF-8')
            . "' data-label-hide='" . htmlspecialchars(__('Masquer le tableau', 'printgestion'), ENT_QUOTES, 'UTF-8') . "'>";
        echo "<i class='fa-solid fa-chevron-down me-1'></i>";
        echo "<span class='printgestion-toggle-label'>" . __('Afficher le tableau', 'printgestion') . "</span>";
        echo "</button>";
        echo "</div>";

        // Section repliable : contient tout le tableau + bouton "Ajouter une ligne"
        echo "<div class='collapse' id='printgestion-mapping-collapse'>";

        echo "<p class='text-muted small mb-3'>"
            . __("Une ligne par propriété SNMP. Modifie plusieurs lignes, coche celles à supprimer, "
                . "ajoute-en de nouvelles via <strong>+ Ajouter une ligne</strong>, puis clique "
                . "<strong>Sauvegarder</strong> en bas de page. La couleur est déduite automatiquement du nom.", 'printgestion')
            . "</p>";

        // Liste des types pour la template JS (plain <select> sur les new rows)
        $cartridge_types = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => 'glpi_cartridgeitemtypes',
            'ORDER'  => ['name'],
        ]) as $t) {
            $cartridge_types[(int)$t['id']] = (string)$t['name'];
        }

        // Pré-charge les lignes pour pouvoir émettre les hidden inputs AVANT le <table>
        // (les <input> directement dans <tbody> sans <td> sont déplacés hors du
        // form par les parseurs HTML des navigateurs → pas envoyés au POST).
        $mapping_rows = [];
        foreach ($DB->request([
            'FROM'  => 'glpi_plugin_printgestion_snmp_mapping',
            'ORDER' => ['snmp_property'],
        ]) as $m) {
            $mapping_rows[] = $m;
        }

        // NB: on n'ouvre PAS de <form> ici. Toute la section est rendue à l'intérieur
        // du form principal ouvert par showFormHeader() plus haut dans showConfigForm().
        // Le bouton "Save" natif de showFormButtons() en bas de page déclenchera le POST
        // vers front/config.form.php qui traitera aussi ce batch mapping.
        echo Html::hidden('snmp_mapping_batch', ['value' => '1']);

        // Enumération des IDs à traiter (DOIT être hors du <table> pour survivre
        // au parsing DOM du navigateur)
        foreach ($mapping_rows as $m) {
            echo Html::hidden('existing_ids[]', ['value' => (int)$m['id']]);
        }

        echo "<table class='table table-sm table-hover align-middle' id='printgestion-mapping-table'>";
        echo "<thead><tr class='noHover'>";
        echo "<th style='width:50%'>" . __('Propriété SNMP', 'printgestion') . "</th>";
        echo "<th style='width:40%'>" . __('Type cartouche GLPI', 'printgestion') . "</th>";
        echo "<th style='width:10%'>" . __('Supprimer', 'printgestion') . "</th>";
        echo "</tr></thead><tbody id='printgestion-existing-rows'>";

        $has_rows = !empty($mapping_rows);
        foreach ($mapping_rows as $m) {
            $id  = (int)$m['id'];
            $prop = htmlspecialchars((string)$m['snmp_property'], ENT_QUOTES, 'UTF-8');
            $current_type = (int)($m['cartridgeitemtypes_id'] ?? 0);

            echo "<tr id='row-{$id}' data-row-id='{$id}'>";
            echo "<td><span class='row-property'>{$prop}</span></td>";
            echo "<td>";
            // Dropdown natif GLPI — nom FLAT (pas de syntaxe tableau) +
            // rand numérique unique par ligne pour éviter les collisions de DOM ID
            Dropdown::show('CartridgeItemType', [
                'name'                => "existing_type_{$id}",
                'value'               => $current_type,
                'display_emptychoice' => true,
                'emptylabel'          => '-----',
                'rand'                => $id + 100000,
            ]);
            echo "</td>";
            echo "<td>";
            echo "<div class='form-check'>";
            echo "<input type='checkbox' class='form-check-input' name='delete[{$id}]' value='1' "
                . "id='del-{$id}' onchange=\"printgestionToggleDelete({$id}, this.checked)\">";
            echo "<label class='form-check-label small text-danger' for='del-{$id}'>"
                . "<i class='fa-solid fa-trash'></i></label>";
            echo "</div>";
            echo "</td>";
            echo "</tr>";
        }

        if (!$has_rows) {
            echo "<tr id='printgestion-empty-row'><td colspan='3' class='text-muted text-center'>"
                . __('Aucun mapping défini', 'printgestion') . "</td></tr>";
        }

        echo "</tbody>";
        echo "<tbody id='printgestion-new-rows'></tbody>";
        echo "</table>";

        // Seul le bouton "Ajouter une ligne" reste — la sauvegarde passe par
        // le bouton Save natif GLPI en bas de page (showFormButtons)
        echo "<div class='mt-3'>";
        echo "<button type='button' class='btn btn-sm btn-outline-primary' onclick='printgestionAddMappingRow()'>"
            . "<i class='fa-solid fa-plus'></i> " . __('Ajouter une ligne', 'printgestion') . "</button>";
        echo "<span class='text-muted small ms-2'>"
            . __('Les modifications seront enregistrées avec le bouton Sauvegarder en bas de page.', 'printgestion')
            . "</span>";
        echo "</div>";

        // Template <select> caché pour les nouvelles lignes clonées via JS.
        // Les nouvelles lignes utilisent un <select> natif HTML (pas Dropdown::show)
        // parce qu'on ne peut pas cloner un select2 initialisé côté JS sans casser
        // son binding ajax. Ce n'est pas moche : les options sont chargées à l'avance.
        $tpl_options = "<option value=''>-----</option>";
        foreach ($cartridge_types as $tid => $tlabel) {
            $tpl_options .= "<option value='{$tid}'>"
                . htmlspecialchars($tlabel, ENT_QUOTES, 'UTF-8') . "</option>";
        }
        echo "<template id='printgestion-mapping-template'>";
        echo "<select name='__PLACEHOLDER__' class='form-select'>{$tpl_options}</select>";
        echo "</template>";

        echo <<<'HTML'
<script>
let printgestionNewRowIdx = 0;

function printgestionToggleDelete(rowId, checked) {
    const tr = document.getElementById('row-' + rowId);
    if (!tr) return;
    tr.style.textDecoration = checked ? 'line-through' : '';
    tr.style.opacity = checked ? '0.5' : '';
}

function printgestionAddMappingRow() {
    const tbody = document.getElementById('printgestion-new-rows');
    const idx   = printgestionNewRowIdx++;

    // Récupère le HTML du <select> depuis le <template> et renomme le placeholder
    const tpl = document.getElementById('printgestion-mapping-template');
    const selectHtml = tpl.innerHTML.replace(
        '__PLACEHOLDER__',
        'new[' + idx + '][cartridgeitemtypes_id]'
    );

    const tr = document.createElement('tr');
    tr.className = 'table-warning';
    tr.innerHTML =
        '<td><input type="text" class="form-control" ' +
            'name="new[' + idx + '][snmp_property]" ' +
            'placeholder="tonerblack, drumcyan, fuserkit, …" required></td>' +
        '<td>' + selectHtml + '</td>' +
        '<td><button type="button" class="btn btn-sm btn-outline-danger" ' +
            'onclick="this.closest(\'tr\').remove()">' +
            '<i class="fa-solid fa-xmark"></i></button></td>';
    tbody.appendChild(tr);

    // Cache l'éventuelle ligne "Aucun mapping défini"
    const empty = document.getElementById('printgestion-empty-row');
    if (empty) empty.style.display = 'none';
}

// Rotation du chevron + libellé au toggle du collapse.
// Exécution immédiate (pas DOMContentLoaded) car ce script est injecté via AJAX
// dans l'onglet Config, le DOMContentLoaded a déjà été tiré avant l'injection.
// Les éléments HTML sont juste au-dessus dans le flux → déjà disponibles ici.
(function() {
    const collapseEl = document.getElementById('printgestion-mapping-collapse');
    const toggleBtn  = document.getElementById('printgestion-mapping-toggle');
    if (!collapseEl || !toggleBtn) return;
    const chevron = toggleBtn.querySelector('.fa-chevron-down, .fa-chevron-up');
    const label   = toggleBtn.querySelector('.printgestion-toggle-label');
    collapseEl.addEventListener('show.bs.collapse', function() {
        if (chevron) { chevron.classList.remove('fa-chevron-down'); chevron.classList.add('fa-chevron-up'); }
        if (label)   { label.textContent = toggleBtn.dataset.labelHide; }
    });
    collapseEl.addEventListener('hide.bs.collapse', function() {
        if (chevron) { chevron.classList.remove('fa-chevron-up'); chevron.classList.add('fa-chevron-down'); }
        if (label)   { label.textContent = toggleBtn.dataset.labelShow; }
    });
})();
</script>
HTML;

        // Ferme : collapse, card-body, card
        echo "</div></div></div>";
    }
}
