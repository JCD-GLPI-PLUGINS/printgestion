<?php
/**
 * Menu clic droit léger par-dessus les tableaux natifs de GLPI (alertes toner, alertes d'imprimantes, demandes d'envoi,
 * expéditions, facturation) — sans toucher au cœur de GLPI.
 *
 * Trois sortes d'entrées :
 *   - « native » : coche la ligne et ouvre la fenêtre « Actions » de GLPI avec l'action déjà choisie. C'est la même
 *     action de masse que par les cases (mêmes sous-formulaires, mêmes droits, même traitement) : rien n'est
 *     dupliqué. Si GLPI changeait son balisage, la ligne resterait cochée et le bouton « Actions » apparaîtrait ;
 *   - « lien » : ouvre une fiche (imprimante, cartouche, expédition, demande) à l'adresse fabriquée ici, jamais
 *     par le navigateur ;
 *   - « plugin » : signale l'action au script de l'écran (fenêtres « Modifier expédition », « Associer des BL »).
 *
 * La ligne se reconnaît par sa case native (`item[Type][id]`), ou par le marqueur posé dans la colonne de statut
 * quand l'utilisateur n'a aucune action de masse (lecture seule). Le contexte des lignes affichées (adresses,
 * expédition en cours, cartouche résolue, ce qui est possible) est lu à l'affichage du tableau, par paquets de
 * MAX_ROWS (`ajax/rowcontext.php`), dans le périmètre de l'utilisateur seulement : une ligne d'un autre client n'existe
 * pas.
 */
class PluginPrintgestionContextmenu {

    /** Lignes lues par appel AJAX ; une page plus longue est lue en plusieurs appels. */
    const MAX_ROWS = 200;

    const MARKER_CLASS = 'pg-ctx-row-marker';

    /** Types pris en charge, avec le module qui les porte. */
    private static function getFeatures(): array {
        return [
            'PluginPrintgestionAlertview'    => 'toner',
            'PluginPrintgestionDemande'      => 'toner',
            'PluginPrintgestionExpedition'   => 'toner',
            'PluginPrintgestionPriorityalert' => 'toner',
            'PluginPrintgestionBillingview'  => 'cout',
            'PluginPrintgestionRaccordement' => 'deploiement',
            'Agent'                          => 'deploiement',
            'PluginPrintgestionSonde'        => 'deploiement',
            'PluginPrintgestionPrintercollect' => 'deploiement',
            'PluginPrintgestionPrinterevent' => 'deploiement',
        ];
    }

    public static function isSupported(string $itemtype): bool {
        return isset(self::getFeatures()[$itemtype]);
    }

    /** Lecture de l'écran qui porte ce tableau : même droit que la page elle-même. */
    public static function canRead(string $itemtype): bool {
        $feature = self::getFeatures()[$itemtype] ?? '';
        if ($feature === '' || !PluginPrintgestionConfig::isFeatureEnabled($feature)) {
            return false;
        }
        switch ($itemtype) {
            case 'PluginPrintgestionAlertview':
                return Session::haveRight('plugin_printgestion_dashboard', READ);
            case 'PluginPrintgestionDemande':
                return PluginPrintgestionDemande::canView();
            case 'PluginPrintgestionExpedition':
                return Session::haveRight('plugin_printgestion_expedition', READ);
            case 'PluginPrintgestionPriorityalert':
                // Cartes des parties « Envois » et « Sondes » (Déploiement) de l'onglet.
                return Session::haveRight('plugin_printgestion_expedition', READ)
                    || Session::haveRight('plugin_printgestion_deploiement', READ);
            case 'PluginPrintgestionPrinterevent':
                return PluginPrintgestionPrinterevent::canView();
            case 'PluginPrintgestionBillingview':
                return Session::haveRight('plugin_printgestion_billing', READ);
            case 'PluginPrintgestionRaccordement':
            case 'Agent':
            case 'PluginPrintgestionSonde':
            case 'PluginPrintgestionPrintercollect':
                // Sondes et imprimantes collectées : montrées par le plugin avec le droit Déploiement.
                return Session::haveRight('plugin_printgestion_deploiement', READ);
        }
        return false;
    }

    /** Fichier Gesconso d'une commande : mêmes droits que son téléchargement (Purchaseorder::canDownload()). */
    private static function canDownloadGesconso(): bool {
        return Session::haveRight('plugin_printgestion_expedition', READ)
            || Session::haveRight('plugin_printgestion_validation', READ);
    }

    /** Adresse de téléchargement du fichier Gesconso, par lot d'expéditions : group_id => URL. */
    private static function getGesconsoUrls(array $group_ids): array {
        if (!self::canDownloadGesconso()) {
            return [];
        }
        return array_map(
            [PluginPrintgestionPurchaseorder::class, 'getDownloadURL'],
            PluginPrintgestionPurchaseorder::getIdsForGroups($group_ids)
        );
    }

    /** Liaison BL du plugin Gestion : déduite de son état, jamais réglée ; une erreur la désactive pour l'écran. */
    private static function isBlEnabled(): bool {
        try {
            return PluginPrintgestionTracking::isGestionLinkActive();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error(
                'Contextmenu::isBlEnabled',
                "Lecture de l'état du plugin Gestion impossible : liaison BL absente du menu.",
                $e
            );
            return false;
        }
    }

    /**
     * Sous-menus du clic droit (comme ceux de Windows : une entrée « › » qui s'ouvre au survol) : ils gardent le menu
     * court. Clé => [libellé, icône].
     */
    private static function getGroups(): array {
        return [
            'transfer' => [__('Transférer', 'printgestion'), 'ti ti-share-3'],
            'alert'    => [__('Alerte', 'printgestion'), 'ti ti-bell'],
            'shipment' => [__('Envoi en cours', 'printgestion'), 'ti ti-truck'],
            'printer'  => [__('Imprimante', 'printgestion'), 'ti ti-printer'],
            'status'   => [__('Changer le statut', 'printgestion'), 'ti ti-arrows-exchange'],
            'open'     => [__('Ouvrir', 'printgestion'), 'ti ti-external-link'],
            'mute'     => [__('Ne plus alerter', 'printgestion'), 'ti ti-bell-off'],
            'mute-printer' => [__('Ne plus alerter pour cette imprimante', 'printgestion'), 'ti ti-bell-off'],
        ];
    }

    /**
     * Entrées du menu pour un type, déjà filtrées par les droits de l'utilisateur : ce qu'il ne peut pas faire
     * n'est pas rendu puis caché, il n'arrive pas dans sa page.
     *
     * Chaque entrée : key, icon, label, kind (native | link | plugin), puis action (clé de l'action de masse),
     * field (champ du contexte qui porte l'adresse) ou event (nom signalé au script de l'écran), require (champ du
     * contexte qui doit être vrai pour que l'entrée s'affiche) et group (sous-menu, getGroups() ; vide = premier
     * niveau). Un sous-menu s'affiche à la place de sa première entrée, et seulement s'il a une entrée à montrer.
     */
    public static function getItems(string $itemtype): array {
        $sep   = MassiveAction::CLASS_ACTION_SEPARATOR;
        $items = [];
        $add   = static function (array $item, string $group = '') use (&$items): void {
            $items[] = $item + ['group' => $group];
        };
        // « Ne plus alerter » : mêmes durées pour les cartes et pour les imprimantes.
        $mute  = static function (string $group) use ($add): void {
            foreach ([3, 7, 15, 30] as $days) {
                $add(['key' => 'mute-' . $days, 'icon' => 'ti ti-clock-pause', 'label' => sprintf(__('Pendant %d jours', 'printgestion'), $days),
                      'kind' => 'plugin', 'event' => 'pa-mute-' . $days, 'require' => 'can_mute'], $group);
            }
            $add(['key' => 'mute-custom', 'icon' => 'ti ti-calendar', 'label' => __('Autre durée…', 'printgestion'),
                  'kind' => 'plugin', 'event' => 'pa-mute-custom', 'require' => 'can_mute'], $group);
            // Jamais sur une commande en souffrance (sans nouvelles, en retard, posée avant l'envoi) : le toner pourrait se
            // vider sans carte ni mail. Le serveur le refuse aussi.
            $add(['key' => 'mute-forever', 'icon' => 'ti ti-bell-off', 'label' => __('Définitivement', 'printgestion'),
                  'kind' => 'plugin', 'event' => 'pa-mute-forever', 'require' => 'can_mute_forever'], $group);
        };
        switch ($itemtype) {
            case 'PluginPrintgestionAlertview':
                if (Session::haveRight('plugin_printgestion_validation', UPDATE)) {
                    $add(['key' => 'order', 'icon' => 'ti ti-shopping-cart', 'label' => __('Commander…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_order', 'require' => 'can_order']);
                    // Seulement si le circuit des demandes d'envoi sert (un seul chemin de commande sinon).
                    if (PluginPrintgestionUserpref::isShown('demandes')) {
                        $add(['key' => 'to-demande', 'icon' => 'ti ti-clipboard-plus', 'label' => __('Mettre en demande d\'envoi…', 'printgestion'),
                              'kind' => 'native', 'action' => $itemtype . $sep . 'pg_to_demande', 'require' => 'can_to_demande']);
                    }
                }
                if (PluginPrintgestionDemande::canView()) {
                    $add(['key' => 'open-demande', 'icon' => 'ti ti-clipboard-text', 'label' => __('Ouvrir la demande d\'envoi en cours', 'printgestion'),
                          'kind' => 'link', 'field' => 'demande_url', 'require' => 'has_demande']);
                }
                // Commentaires (notes natives de l'imprimante) : fenêtre pour qui peut écrire, onglet de la fiche pour qui peut lire.
                $notes = PluginPrintgestionPrinternote::getMenuItem($itemtype);
                if ($notes !== null) {
                    $add($notes);
                }
                if (Session::haveRight('plugin_printgestion_dashboard', UPDATE)) {
                    // Transférer l'alerte par mail : à la planification, au technicien, ou aux deux (groupes réglés dans
                    // Configuration → Print Gestion → Rôles & notifications).
                    $add(['key' => 'transfer-planif', 'icon' => 'ti ti-truck', 'label' => __('À la planification…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_transfer_planif', 'require' => ''], 'transfer');
                    $add(['key' => 'transfer-tech', 'icon' => 'ti ti-tool', 'label' => __('Au technicien…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_transfer_tech', 'require' => ''], 'transfer');
                    $add(['key' => 'transfer-both', 'icon' => 'ti ti-users', 'label' => __('Aux deux…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_transfer_both', 'require' => ''], 'transfer');
                    $add(['key' => 'snooze-replaced', 'icon' => 'ti ti-bell-check', 'label' => __('Ne plus alerter jusqu\'au remplacement', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_snooze_replaced', 'require' => 'can_snooze_replaced'], 'alert');
                    $add(['key' => 'snooze', 'icon' => 'ti ti-bell-off', 'label' => __('Ne plus alerter pendant…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_snooze', 'require' => 'can_snooze'], 'alert');
                    $add(['key' => 'unsnooze', 'icon' => 'ti ti-bell', 'label' => __('Réactiver les alertes', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_unsnooze', 'require' => 'can_unsnooze'], 'alert');
                    $add(['key' => 'thresholds', 'icon' => 'ti ti-adjustments', 'label' => __('Seuils d\'alerte de l\'imprimante…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_thresholds', 'require' => ''], 'alert');
                    $add(['key' => 'suspect', 'icon' => 'ti ti-snowflake', 'label' => __('Niveau figé suspect…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_suspect', 'require' => ''], 'alert');
                }
                if (Session::haveRight('plugin_printgestion_expedition', READ)) {
                    $add(['key' => 'open-expedition', 'icon' => 'ti ti-truck', 'label' => __('Ouvrir l\'expédition en cours', 'printgestion'),
                          'kind' => 'link', 'field' => 'expedition_url', 'require' => 'has_expedition'], 'shipment');
                }
                if (Session::haveRight('plugin_printgestion_expedition', UPDATE)) {
                    $add(['key' => 'edit-expedition', 'icon' => 'ti ti-pencil', 'label' => __('Modifier l\'expédition en cours…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'edit-expedition', 'require' => 'has_expedition'], 'shipment');
                    if (self::isBlEnabled()) {
                        $add(['key' => 'link-bl', 'icon' => 'ti ti-file-text', 'label' => __('Associer des BL (plugin Gestion)…', 'printgestion'),
                              'kind' => 'plugin', 'event' => 'link-bl', 'require' => 'has_expedition'], 'shipment');
                    }
                }
                if (self::canDownloadGesconso()) {
                    $add(['key' => 'download-gesconso', 'icon' => 'ti ti-file-spreadsheet', 'label' => __('Télécharger le fichier Gesconso', 'printgestion'),
                          'kind' => 'link', 'field' => 'gesconso_url', 'require' => 'has_gesconso'], 'shipment');
                }
                if (Session::haveRight('plugin_printgestion_expedition', UPDATE)) {
                    $add(['key' => 'cancel-shipment', 'icon' => 'ti ti-truck-off', 'label' => __('Annuler l\'envoi en cours…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_cancel_shipment', 'require' => 'has_expedition'], 'shipment');
                }
                if (PluginPrintgestionTonerchart::canView()) {
                    $add(['key' => 'toner-chart', 'icon' => 'ti ti-chart-line', 'label' => __('Historique des cartouches…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'toner-chart', 'require' => 'printers_id']);
                }
                if (Printer::canView()) {
                    $add(['key' => 'open-printer', 'icon' => 'ti ti-printer', 'label' => __('Ouvrir la fiche imprimante', 'printgestion'),
                          'kind' => 'link', 'field' => 'printer_url', 'require' => ''], 'printer');
                }
                if (PluginPrintgestionConfig::isFeatureEnabled('toner') && Session::haveRight('plugin_printgestion_dashboard', READ) && Printer::canView()) {
                    $add(['key' => 'open-thresholds', 'icon' => 'ti ti-adjustments-horizontal', 'label' => __('Ouvrir les seuils d\'alerte de l\'imprimante', 'printgestion'),
                          'kind' => 'link', 'field' => 'thresholds_url', 'require' => ''], 'printer');
                }
                if (Session::haveRight('plugin_printgestion_dashboard', UPDATE) && Printer::canView()) {
                    $add(['key' => 'manual-reading', 'icon' => 'ti ti-pencil-plus', 'label' => __('Saisir un relevé manuel…', 'printgestion'),
                          'kind' => 'link', 'field' => 'manual_url', 'require' => ''], 'printer');
                }
                if (CartridgeItem::canView()) {
                    $add(['key' => 'open-cartridge', 'icon' => 'ti ti-box', 'label' => __('Voir le stock de la cartouche', 'printgestion'),
                          'kind' => 'link', 'field' => 'cartridge_url', 'require' => 'has_cartridge'], 'printer');
                }
                break;

            case 'PluginPrintgestionDemande':
                $add(['key' => 'open-demande', 'icon' => 'ti ti-clipboard-text', 'label' => __('Ouvrir la demande', 'printgestion'),
                      'kind' => 'link', 'field' => 'demande_url', 'require' => '']);
                if (PluginPrintgestionDemande::canUpdate()) {
                    $add(['key' => 'validate', 'icon' => 'ti ti-check', 'label' => __('Valider', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_validate', 'require' => 'can_validate']);
                    $add(['key' => 'export', 'icon' => 'ti ti-file-export', 'label' => __('Exporter vers les Achats…', 'printgestion'),
                          'kind' => 'link', 'field' => 'export_url', 'require' => 'can_export']);
                    $add(['key' => 'unvalidate', 'icon' => 'ti ti-arrow-back-up', 'label' => __('Repasser à valider…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_unvalidate', 'require' => 'can_unvalidate'], 'status');
                    $add(['key' => 'reopen', 'icon' => 'ti ti-restore', 'label' => __('Rouvrir la demande…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_reopen', 'require' => 'can_reopen'], 'status');
                    $add(['key' => 'cancel', 'icon' => 'ti ti-x', 'label' => __('Annuler…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_cancel', 'require' => 'can_cancel'], 'status');
                }
                break;

            case 'PluginPrintgestionExpedition':
                $add(['key' => 'open-expedition', 'icon' => 'ti ti-truck', 'label' => __('Ouvrir l\'expédition', 'printgestion'),
                      'kind' => 'link', 'field' => 'expedition_url', 'require' => '']);
                $add(['key' => 'track', 'icon' => 'ti ti-map-pin', 'label' => __('Suivre le colis (site du transporteur)', 'printgestion'),
                      'kind' => 'link', 'field' => 'tracking_url', 'require' => 'has_tracking_url', 'blank' => true]);
                if (Session::haveRight('plugin_printgestion_expedition', UPDATE)) {
                    // Commande encore « En attente » : comment elle part, chacun son entrée.
                    $add(['key' => 'ship-stock', 'icon' => 'ti ti-truck', 'label' => __('Expédiée depuis notre stock…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'ship-stock', 'require' => 'is_pending']);
                    $add(['key' => 'direct', 'icon' => 'ti ti-building-warehouse', 'label' => __('Livrée en direct par le grossiste', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_direct', 'require' => 'is_pending']);
                    $add(['key' => 'edit-expedition', 'icon' => 'ti ti-pencil', 'label' => __('Modifier expédition…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'edit-expedition', 'require' => '']);
                    if (self::isBlEnabled()) {
                        $add(['key' => 'link-bl', 'icon' => 'ti ti-file-text', 'label' => __('Associer des BL (plugin Gestion)…', 'printgestion'),
                              'kind' => 'plugin', 'event' => 'link-bl', 'require' => '']);
                    }
                    $add(['key' => 'delivered', 'icon' => 'ti ti-package', 'label' => __('Marquer livrée', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_delivered', 'require' => 'can_deliver'], 'status');
                    $add(['key' => 'installed', 'icon' => 'ti ti-circle-check', 'label' => __('Marquer posée', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_installed', 'require' => 'can_install'], 'status');
                    $add(['key' => 'reship', 'icon' => 'ti ti-truck-return', 'label' => __('Colis revenu : réexpédier…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_reship', 'require' => 'can_reship'], 'status');
                    if (PluginPrintgestionDemande::canUpdate()) {
                        $add(['key' => 'requeue', 'icon' => 'ti ti-clipboard-plus', 'label' => __('Remettre en demande d\'envoi…', 'printgestion'),
                              'kind' => 'native', 'action' => $itemtype . $sep . 'pg_requeue', 'require' => 'can_requeue'], 'status');
                    }
                    $add(['key' => 'reopen-expedition', 'icon' => 'ti ti-restore', 'label' => __('Rouvrir l\'expédition annulée…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_reopen', 'require' => 'can_reopen'], 'status');
                    $add(['key' => 'cancel-expedition', 'icon' => 'ti ti-truck-off', 'label' => __('Annuler l\'expédition…', 'printgestion'),
                          'kind' => 'native', 'action' => $itemtype . $sep . 'pg_cancel', 'require' => 'can_cancel'], 'status');
                }
                if (Printer::canView()) {
                    $add(['key' => 'open-printer', 'icon' => 'ti ti-printer', 'label' => __('La fiche imprimante', 'printgestion'),
                          'kind' => 'link', 'field' => 'printer_url', 'require' => ''], 'open');
                }
                if (PluginPrintgestionDemande::canView()) {
                    $add(['key' => 'open-demande', 'icon' => 'ti ti-clipboard-text', 'label' => __('La demande d\'envoi', 'printgestion'),
                          'kind' => 'link', 'field' => 'demande_url', 'require' => 'has_demande'], 'open');
                }
                if (self::canDownloadGesconso()) {
                    $add(['key' => 'download-gesconso', 'icon' => 'ti ti-file-spreadsheet', 'label' => __('Le fichier Gesconso (télécharger)', 'printgestion'),
                          'kind' => 'link', 'field' => 'gesconso_url', 'require' => 'has_gesconso'], 'open');
                }
                break;

            case 'PluginPrintgestionPriorityalert':
                // 1.0.3 : les cartes de sonde en difficulté passent par ce même menu ; chaque entrée ne s'affiche que sur
                // les cartes qui la permettent (require).
                if (Session::haveRight('plugin_printgestion_expedition', UPDATE) || Session::haveRight('plugin_printgestion_deploiement', UPDATE)) {
                    $mute('mute');
                }
                if (Session::haveRight('plugin_printgestion_expedition', UPDATE)) {
                    $add(['key' => 'reassign', 'icon' => 'ti ti-arrows-exchange', 'label' => __('Réattribuer à l\'imprimante détectée…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-reassign', 'require' => 'is_wrong_printer']);
                    $add(['key' => 'ignore', 'icon' => 'ti ti-x', 'label' => __('Ignorer cette alerte', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-ignore', 'require' => 'is_wrong_printer']);
                    $add(['key' => 'delivered', 'icon' => 'ti ti-package', 'label' => __('Marquer livrée', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-delivered', 'require' => 'can_deliver']);
                    // Commande encore « En attente » : comment elle part, chacun son entrée.
                    $add(['key' => 'ship-stock', 'icon' => 'ti ti-truck', 'label' => __('Expédiée depuis notre stock…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'ship-stock', 'require' => 'is_pending']);
                    $add(['key' => 'direct', 'icon' => 'ti ti-building-warehouse', 'label' => __('Livrée en direct par le grossiste…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-direct', 'require' => 'is_pending']);
                    $add(['key' => 'installed', 'icon' => 'ti ti-circle-check', 'label' => __('Marquer posée…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-installed', 'require' => 'can_install']);
                    $add(['key' => 'edit-expedition', 'icon' => 'ti ti-pencil', 'label' => __('Modifier l\'expédition…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'edit-expedition', 'require' => 'is_expedition']);
                    if (PluginPrintgestionDemande::canUpdate()) {
                        $add(['key' => 'requeue', 'icon' => 'ti ti-clipboard-plus', 'label' => __('Remettre en demande d\'envoi…', 'printgestion'),
                              'kind' => 'plugin', 'event' => 'pa-requeue', 'require' => 'can_requeue'], 'status');
                    }
                    $add(['key' => 'cancel-expedition', 'icon' => 'ti ti-truck-off', 'label' => __('Annuler l\'expédition…', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-cancel', 'require' => 'can_cancel'], 'status');
                }
                $add(['key' => 'open-expedition', 'icon' => 'ti ti-truck', 'label' => __('L\'expédition', 'printgestion'),
                      'kind' => 'link', 'field' => 'expedition_url', 'require' => 'is_expedition'], 'open');
                $add(['key' => 'expedition-list', 'icon' => 'ti ti-list-search', 'label' => __('Dans le tableau Expéditions (toutes les actions)', 'printgestion'),
                      'kind' => 'link', 'field' => 'expedition_list_url', 'require' => 'is_expedition'], 'open');
                if (Printer::canView()) {
                    $add(['key' => 'open-printer', 'icon' => 'ti ti-printer', 'label' => __('La fiche imprimante', 'printgestion'),
                          'kind' => 'link', 'field' => 'printer_url', 'require' => 'has_printer'], 'open');
                }
                $add(['key' => 'open-probe', 'icon' => 'ti ti-robot', 'label' => __('La sonde', 'printgestion'),
                      'kind' => 'link', 'field' => 'probe_url', 'require' => 'is_probe'], 'open');
                $add(['key' => 'track', 'icon' => 'ti ti-map-pin', 'label' => __('Le suivi du colis (site du transporteur)', 'printgestion'),
                      'kind' => 'link', 'field' => 'tracking_url', 'require' => 'has_tracking_url', 'blank' => true], 'open');
                break;

            case 'PluginPrintgestionPrinterevent':
                // Liste des alertes d'imprimantes (1.0.6) : une entrée n'apparaît que si elle a un effet sur la ligne.
                if (Session::haveRight('plugin_printgestion_dashboard', UPDATE)) {
                    $add(['key' => 'solve', 'icon' => 'ti ti-check', 'label' => __('Solutionné', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-solve', 'require' => 'can_solve']);
                    $add(['key' => 'reopen', 'icon' => 'ti ti-arrow-back-up', 'label' => __('Remettre en cours', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-reopen', 'require' => 'can_reopen']);
                    $add(['key' => 'unmute', 'icon' => 'ti ti-bell', 'label' => __('Réactiver', 'printgestion'),
                          'kind' => 'plugin', 'event' => 'pa-unmute', 'require' => 'can_unmute']);
                    $mute('mute-printer');
                }
                if (Printer::canView()) {
                    $add(['key' => 'open-printer', 'icon' => 'ti ti-printer', 'label' => __('La fiche imprimante', 'printgestion'),
                          'kind' => 'link', 'field' => 'printer_url', 'require' => 'has_printer'], 'open');
                    $add(['key' => 'open-events', 'icon' => 'ti ti-alert-octagon', 'label' => __('Ses erreurs et alertes', 'printgestion'),
                          'kind' => 'link', 'field' => 'events_url', 'require' => 'has_printer'], 'open');
                }
                if (Session::haveRight('plugin_printgestion_deploiement', READ)) {
                    $add(['key' => 'open-probe', 'icon' => 'ti ti-robot', 'label' => __('La sonde', 'printgestion'),
                          'kind' => 'link', 'field' => 'probe_url', 'require' => 'has_probe'], 'open');
                }
                break;

            case 'PluginPrintgestionBillingview':
                if (Printer::canView()) {
                    $items[] = ['key' => 'open-printer', 'icon' => 'ti ti-printer', 'label' => __('Ouvrir la fiche imprimante', 'printgestion'),
                                'kind' => 'link', 'field' => 'printer_url', 'require' => 'has_printer'];
                    $items[] = ['key' => 'open-costs', 'icon' => 'ti ti-coin-euro', 'label' => __('Coût page de l\'imprimante', 'printgestion'),
                                'kind' => 'link', 'field' => 'costs_url', 'require' => 'has_printer'];
                }
                $notes = PluginPrintgestionPrinternote::getMenuItem($itemtype);
                if ($notes !== null) {
                    $items[] = $notes;
                }
                if (PluginPrintgestionTonerchart::canView()) {
                    $items[] = ['key' => 'toner-chart', 'icon' => 'ti ti-chart-line', 'label' => __('Historique des cartouches…', 'printgestion'),
                                'kind' => 'plugin', 'event' => 'toner-chart', 'require' => 'has_printer'];
                }
                // Même action que « Actions → Exporter en Excel » : le fichier des lignes sélectionnées.
                if (Session::haveRight('plugin_printgestion_billing', CREATE)) {
                    $items[] = ['key' => 'export-excel', 'icon' => 'ti ti-file-spreadsheet', 'label' => __('Exporter en Excel', 'printgestion'),
                                'kind' => 'native', 'action' => $itemtype . $sep . 'pg_export_excel', 'require' => ''];
                }
                break;

            case 'PluginPrintgestionRaccordement':
                $items[] = ['key' => 'open-raccordement', 'icon' => 'ti ti-plug-connected', 'label' => __('Ouvrir le raccordement', 'printgestion'),
                            'kind' => 'link', 'field' => 'raccordement_url', 'require' => ''];
                $items[] = ['key' => 'open-agent', 'icon' => 'ti ti-robot', 'label' => __('Ouvrir la sonde', 'printgestion'),
                            'kind' => 'link', 'field' => 'agent_url', 'require' => 'has_agent'];
                break;

            case 'Agent':
            case 'PluginPrintgestionSonde':
                $items[] = ['key' => 'open-agent', 'icon' => 'ti ti-robot', 'label' => __('Ouvrir la sonde', 'printgestion'),
                            'kind' => 'link', 'field' => 'agent_url', 'require' => ''];
                $items[] = ['key' => 'open-raccordement', 'icon' => 'ti ti-plug-connected', 'label' => __('Reprendre le raccordement en cours', 'printgestion'),
                            'kind' => 'link', 'field' => 'raccordement_url', 'require' => 'has_open_raccordement'];
                $items[] = ['key' => 'history', 'icon' => 'ti ti-history', 'label' => __('Historique des raccordements de cette sonde', 'printgestion'),
                            'kind' => 'link', 'field' => 'history_url', 'require' => 'has_raccordements'];
                break;

            case 'PluginPrintgestionPrintercollect':
                if (Printer::canView()) {
                    $items[] = ['key' => 'open-printer', 'icon' => 'ti ti-printer', 'label' => __('Ouvrir la fiche imprimante', 'printgestion'),
                                'kind' => 'link', 'field' => 'printer_url', 'require' => ''];
                }
                $items[] = ['key' => 'open-agent', 'icon' => 'ti ti-robot', 'label' => __('Ouvrir la sonde qui la relève', 'printgestion'),
                            'kind' => 'link', 'field' => 'agent_url', 'require' => 'has_agent'];
                if (Session::haveRight('plugin_printgestion_dashboard', UPDATE) && Printer::canView()) {
                    $items[] = ['key' => 'manual-reading', 'icon' => 'ti ti-pencil-plus', 'label' => __('Saisir un relevé manuel…', 'printgestion'),
                                'kind' => 'link', 'field' => 'manual_url', 'require' => ''];
                }
                // 1.0.3 : une imprimante que les sondes ne doivent plus remonter (règle d'import, corbeille).
                if (Session::haveRight('plugin_printgestion_deploiement', UPDATE) && Printer::canDelete()) {
                    $items[] = ['key' => 'exclude', 'icon' => 'ti ti-eye-off', 'label' => __('Ne plus remonter…', 'printgestion'),
                                'kind' => 'link', 'field' => 'exclude_url', 'require' => ''];
                }
                break;
        }
        return $items;
    }

    /**
     * Marqueur caché posé dans une colonne du tableau natif : il porte l'identité de la ligne quand la case native
     * manque (utilisateur sans action de masse). Toujours présent, il ne dépend pas des droits.
     */
    public static function rowMarker(string $itemtype, int $id): string {
        if ($id <= 0) {
            return '';
        }
        return "<span class='" . self::MARKER_CLASS . "' data-itemtype='" . htmlspecialchars($itemtype, ENT_QUOTES, 'UTF-8')
            . "' data-id='" . $id . "' hidden></span>";
    }

    /** Menu, configuration (bloc de données, jamais un script fabriqué) et script, pour le tableau natif de ce type. */
    public static function render(string $itemtype): void {
        if (!self::isSupported($itemtype) || !self::canRead($itemtype)) {
            return;
        }
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $items = self::getItems($itemtype);
        if (empty($items)) {
            return;
        }
        $link = static fn(array $item): string => "<a href='#' class='d-block px-3 py-2 text-decoration-none text-body' data-pc-action='" . $esc($item['key']) . "'"
            . ($item['require'] !== '' ? " data-pc-require='" . $esc($item['require']) . "'" : '') . ">"
            . "<i class='" . $esc($item['icon']) . " me-2'></i>" . $esc($item['label']) . "</a>\n";
        // Sous-menus : rendus à la place de leur première entrée, avec toutes leurs entrées.
        $groups   = self::getGroups();
        $rendered = [];
        $html     = '';
        foreach ($items as $item) {
            $group = (string) ($item['group'] ?? '');
            if ($group === '' || !isset($groups[$group])) {
                $html .= $link($item);
                continue;
            }
            if (isset($rendered[$group])) {
                continue;
            }
            $rendered[$group] = true;
            [$label, $icon]   = $groups[$group];
            $html .= "<div class='pc-sub' data-pc-group='" . $esc($group) . "'>"
                . "<div class='pc-sub-trigger px-3 py-2 text-body' role='button' aria-haspopup='true'><i class='" . $esc($icon) . " me-2'></i>" . $esc($label)
                . "<i class='ti ti-chevron-right pc-chevron'></i></div>"
                . "<div class='pc-submenu shadow border rounded bg-white'>\n";
            foreach ($items as $child) {
                if ((string) ($child['group'] ?? '') === $group) {
                    $html .= $link($child);
                }
            }
            $html .= "</div></div>\n";
        }
        $html .= "<div class='px-3 py-2 text-muted small' data-pc-empty data-pc-loading='" . $esc(__('Chargement…', 'printgestion')) . "' style='display:none'>" . $esc(__('Aucune action pour cette ligne', 'printgestion')) . "</div>\n";

        echo "<div id='pc-ctx-menu' class='shadow border rounded bg-white' style='position:absolute;display:none;z-index:9999;min-width:260px;padding:4px 0'>\n"
            . $html . "</div>\n"
            . "<style>#pc-ctx-menu a:hover, #pc-ctx-menu .pc-sub-trigger:hover, #pc-ctx-menu .pc-sub.pc-open > .pc-sub-trigger { background:#f1f3f5; }"
            . " #pc-ctx-menu .pc-sub { position:relative; }"
            . " #pc-ctx-menu .pc-sub-trigger { display:flex; align-items:center; cursor:default; user-select:none; }"
            . " #pc-ctx-menu .pc-chevron { margin-left:auto; padding-left:16px; }"
            . " #pc-ctx-menu .pc-submenu { position:absolute; top:-5px; left:100%; display:none; min-width:260px; padding:4px 0; white-space:nowrap; }"
            . " #pc-ctx-menu .pc-sub.pc-open > .pc-submenu { display:block; }"
            . " #pc-ctx-menu .pc-sub.pc-left > .pc-submenu { left:auto; right:100%; }"
            . " tr.pg-ctx-row { cursor: context-menu; }</style>\n";

        $config = [
            'itemtype' => $itemtype,
            'ajax'     => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/rowcontext.php',
            'max'      => self::MAX_ROWS,
            'items'    => array_map(static fn(array $item): array => [
                'key'     => $item['key'],
                'kind'    => $item['kind'],
                'action'  => $item['action'] ?? '',
                'field'   => $item['field'] ?? '',
                'event'   => $item['event'] ?? '',
                'require' => $item['require'],
                'blank'   => !empty($item['blank']),
            ], $items),
        ];
        echo PluginPrintgestionUi::jsonData('pg-ctx-config', $config, 'PG_CTX_CONFIG') . "\n";
        echo self::getScript();
    }

    /** Script du menu : lecture des lignes, contexte, entrées, action native / lien / signal au script de l'écran. */
    private static function getScript(): string {
        return <<<'JS'
<script>
(function () {
  // Gardé d'un chargement à l'autre : un onglet AJAX rejoue ce script, le menu de l'affichage précédent s'en va.
  var shared = window.PG_CTX = window.PG_CTX || {};
  if (shared.menu) { shared.menu.remove(); shared.menu = null; }
  var cfg  = window.PG_CTX_CONFIG;
  var menu = document.getElementById('pc-ctx-menu');
  if (!cfg || !menu) { return; }
  // Sous <body> : placé dans la page entière. Dans le volet du menu de gauche (position: relative), le décalage du
  // volet s'ajoutait à celui du pointeur et le menu s'ouvrait loin de la ligne.
  document.body.appendChild(menu);
  shared.menu = menu;
  var ctx      = {};
  var asked    = {};
  var current  = null;
  var pending  = false;

  // Identité d'une ligne : la case native, le marqueur de la colonne de statut (lecture seule), ou les attributs
  // data-itemtype / data-id des tableaux du plugin (onglet de l'entité).
  function rowId(tr) {
    var boxes = tr.querySelectorAll('input.massive_action_checkbox');
    for (var i = 0; i < boxes.length; i++) {
      var m = /^item\[(.+)\]\[(\d+)\]$/.exec(boxes[i].getAttribute('name') || '');
      if (m && m[1] === cfg.itemtype) { return parseInt(m[2], 10); }
    }
    var marks = tr.querySelectorAll('.pg-ctx-row-marker');
    for (var j = 0; j < marks.length; j++) {
      if (marks[j].getAttribute('data-itemtype') === cfg.itemtype) { return parseInt(marks[j].getAttribute('data-id'), 10) || 0; }
    }
    if (tr.getAttribute('data-itemtype') === cfg.itemtype) { return parseInt(tr.getAttribute('data-id'), 10) || 0; }
    return 0;
  }

  // Lignes affichées : marquées, puis leur contexte lu (seules les inconnues sont demandées), par paquets de cfg.max :
  // au-delà, le serveur ne répond pas pour les lignes de trop et leur menu restait vide.
  function load() {
    var ids = [];
    // Lignes des tableaux, et cartes portant data-itemtype / data-id (onglet « Alertes »).
    var rows = document.querySelectorAll('[data-glpi-search-container] tbody tr, .pg-datatable tbody tr, .pg-ctx-card');
    for (var i = 0; i < rows.length; i++) {
      var id = rowId(rows[i]);
      if (id > 0) {
        rows[i].classList.add('pg-ctx-row');
        rows[i].setAttribute('data-pg-ctx-id', String(id));
        if (!Object.prototype.hasOwnProperty.call(asked, id) && ids.indexOf(id) < 0) { ids.push(id); }
      }
    }
    if (!ids.length || pending) { return; }
    pending = true;
    ids = ids.slice(0, cfg.max);
    ids.forEach(function (id) { asked[id] = true; });
    var read = false;
    fetch(cfg.ajax + '?itemtype=' + encodeURIComponent(cfg.itemtype) + '&ids=' + ids.join(','), {
      credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (data) {
        if (data && data.ok && data.rows) {
          read = true;
          for (var k in data.rows) { if (Object.prototype.hasOwnProperty.call(data.rows, k)) { ctx[k] = data.rows[k]; } }
        }
      })
      .catch(function () { /* sans contexte, seules les entrées sans condition restent */ })
      .then(function () {
        pending = false;
        // Paquet suivant, ou lignes arrivées pendant la lecture. Lecture ratée : redemandée au prochain affichage du
        // tableau, jamais en boucle.
        if (read) { load(); } else { ids.forEach(function (id) { delete asked[id]; }); }
        // Menu ouvert avant la réponse : complété sur place.
        if (current && menu.style.display === 'block') { onContext(current.at); }
      });
  }

  // Sous-menus (comme Windows) : ouvert au survol de son entrée « › », à gauche s'il dépasserait le bord droit,
  // remonté s'il dépasserait le bas ; fermé dès qu'on survole une autre entrée du premier niveau.
  function closeSubs(except) {
    var open = menu.querySelectorAll('.pc-sub.pc-open');
    for (var i = 0; i < open.length; i++) { if (open[i] !== except) { open[i].classList.remove('pc-open'); } }
  }
  function openSub(sub) {
    closeSubs(sub);
    if (sub.classList.contains('pc-open')) { return; }
    var panel = sub.querySelector('.pc-submenu');
    sub.classList.remove('pc-left');
    panel.style.top = '';
    sub.classList.add('pc-open');
    var r = panel.getBoundingClientRect(), margin = 4;
    if (r.right > window.innerWidth - margin) { sub.classList.add('pc-left'); }
    if (r.bottom > window.innerHeight - margin) { panel.style.top = (-5 - Math.min(r.top - margin, r.bottom - window.innerHeight + margin)) + 'px'; }
  }
  menu.addEventListener('mouseover', function (e) {
    var sub = e.target.closest('.pc-sub');
    if (sub) { openSub(sub); } else if (e.target.closest('a[data-pc-action]')) { closeSubs(null); }
  });

  function hide() { closeSubs(null); menu.style.display = 'none'; }

  function onContext(e) {
    var tr = e.target.closest('.pg-ctx-row');
    if (!tr) { return; }
    var id = parseInt(tr.getAttribute('data-pg-ctx-id'), 10);
    if (!id) { return; }
    e.preventDefault();
    current = { tr: tr, id: id, at: { target: tr, clientX: e.clientX, clientY: e.clientY, preventDefault: function () {} } };
    var c = Object.prototype.hasOwnProperty.call(ctx, id) ? ctx[id] : null;
    var shown = 0;
    var links = menu.querySelectorAll('a[data-pc-action]');
    for (var i = 0; i < links.length; i++) {
      var req = links[i].getAttribute('data-pc-require');
      var ok  = !req || (c !== null && !!c[req]);
      // « d-block » de Bootstrap pose display:block !important : la priorité est nécessaire pour cacher.
      links[i].style.setProperty('display', ok ? 'block' : 'none', 'important');
      if (ok) { shown++; }
    }
    // Un sous-menu ne s'affiche que s'il a au moins une entrée possible pour cette ligne.
    closeSubs(null);
    var subs = menu.querySelectorAll('.pc-sub');
    for (var s = 0; s < subs.length; s++) {
      var inner = subs[s].querySelectorAll('a[data-pc-action]'), any = false;
      for (var t = 0; t < inner.length; t++) { if (inner[t].style.getPropertyValue('display') !== 'none') { any = true; break; } }
      subs[s].style.display = any ? '' : 'none';
    }
    var empty = menu.querySelector('[data-pc-empty]');
    if (empty) {
      // Ligne pas encore lue : « Chargement… », et non « Aucune action ».
      var waiting = c === null && pending;
      if (!empty.hasAttribute('data-pc-none')) { empty.setAttribute('data-pc-none', empty.textContent); }
      empty.textContent = empty.getAttribute(waiting ? 'data-pc-loading' : 'data-pc-none');
      empty.style.display = waiting || !shown ? 'block' : 'none';
    }
    // Affiché d'abord pour connaître sa taille, puis placé dans la fenêtre : à gauche du pointeur s'il dépasserait
    // le bord droit, au-dessus s'il dépasserait le bas, et jamais au-delà du bord gauche ou du haut.
    menu.style.visibility = 'hidden';
    menu.style.display = 'block';
    var w = menu.offsetWidth, h = menu.offsetHeight, margin = 4;
    var x = e.clientX + w > window.innerWidth - margin ? e.clientX - w : e.clientX;
    var y = e.clientY + h > window.innerHeight - margin ? e.clientY - h : e.clientY;
    x = Math.max(margin, Math.min(x, window.innerWidth - w - margin));
    y = Math.max(margin, Math.min(y, window.innerHeight - h - margin));
    menu.style.left = (x + window.scrollX) + 'px';
    menu.style.top  = (y + window.scrollY) + 'px';
    menu.style.visibility = '';
  }

  // Un seul jeu d'écouteurs sur le document, même quand un onglet AJAX recharge ce script : ils appellent la
  // dernière instance (menu et configuration du contenu affiché).
  shared.onContext = onContext;
  shared.hide      = hide;
  shared.run       = function (b) {
    var tr = b.closest('.pg-ctx-row'), key = b.getAttribute('data-pg-ctx-run');
    var item = cfg.items.filter(function (entry) { return entry.key === key && entry.kind === 'native'; })[0];
    if (tr && item) { nativeAction(tr, item.action); }
  };
  if (!shared.bound) {
    shared.bound = true;
    document.addEventListener('contextmenu', function (e) { shared.onContext(e); });
    document.addEventListener('click', function (e) { if (!e.target.closest('#pc-ctx-menu')) { shared.hide(); } });
    // Bouton « ⋯ » d'une carte ou d'une ligne : le même menu, ouvert sous le bouton (écran tactile, souris sans clic droit).
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-pg-ctx-open]');
      if (!b) { return; }
      var r = b.getBoundingClientRect();
      shared.onContext({ target: b, clientX: r.left, clientY: r.bottom, preventDefault: function () {} });
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { shared.hide(); } });
    // Cellule cliquable d'une ligne (« Commentaire ») : la même fenêtre que l'entrée du clic droit.
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-pg-ctx-run]');
      if (b) { e.preventDefault(); shared.run(b); }
    });
  }

  // Action native : cette ligne seule cochée, fenêtre « Actions » de GLPI ouverte, action déjà choisie.
  function nativeAction(tr, actionKey) {
    var box = null;
    var boxes = tr.querySelectorAll('input.massive_action_checkbox');
    for (var i = 0; i < boxes.length; i++) {
      var m = /^item\[(.+)\]\[(\d+)\]$/.exec(boxes[i].getAttribute('name') || '');
      if (m && m[1] === cfg.itemtype) { box = boxes[i]; break; }
    }
    if (!box) { return; }
    var others = document.querySelectorAll('input.massive_action_checkbox:checked');
    for (var j = 0; j < others.length; j++) {
      if (others[j] !== box) { others[j].checked = false; others[j].dispatchEvent(new Event('change', { bubbles: true })); }
    }
    box.checked = true;
    box.dispatchEvent(new Event('change', { bubbles: true }));
    var btn = document.querySelector('.massiveactions-control a[role="button"]');
    if (!btn) { return; }
    // GLPI réutilise la fenêtre et recharge son contenu à chaque ouverture : l'ancien menu déroulant reste affiché
    // le temps du chargement. Marqué ici, il n'est jamais pris pour le nouveau (le choix serait aussitôt écrasé).
    var olds = document.querySelectorAll('select[name="massiveaction"]');
    for (var o = 0; o < olds.length; o++) { olds[o].setAttribute('data-pg-old', '1'); }
    btn.click();
    // La fenêtre charge son formulaire en AJAX : on attend le nouveau menu déroulant des actions, puis on choisit.
    var tries = 0;
    var timer = setInterval(function () {
      var sel = document.querySelector('.modal.show select[name="massiveaction"]:not([data-pg-old])');
      if (sel) {
        clearInterval(timer);
        var found = false;
        for (var k = 0; k < sel.options.length; k++) { if (sel.options[k].value === actionKey) { found = true; break; } }
        if (!found) { return; }
        // GLPI branche son écouteur (chargement du sous-formulaire) au « document prêt », juste après l'insertion :
        // on lui laisse ce temps avant de choisir.
        setTimeout(function () {
          sel.value = actionKey;
          if (window.jQuery) { window.jQuery(sel).trigger('change'); } else { sel.dispatchEvent(new Event('change', { bubbles: true })); }
        }, 150);
      } else if (++tries > 100) {
        clearInterval(timer);
      }
    }, 100);
  }

  menu.addEventListener('click', function (e) {
    // Écran tactile, sans survol : un appui sur l'entrée « › » ouvre ou ferme son sous-menu.
    var trigger = e.target.closest('.pc-sub-trigger');
    if (trigger) {
      var sub = trigger.parentNode;
      if (sub.classList.contains('pc-open')) { sub.classList.remove('pc-open'); } else { openSub(sub); }
      return;
    }
    var a = e.target.closest('a[data-pc-action]');
    if (!a || !current) { return; }
    e.preventDefault();
    hide();
    var key = a.getAttribute('data-pc-action');
    var item = null;
    for (var i = 0; i < cfg.items.length; i++) { if (cfg.items[i].key === key) { item = cfg.items[i]; break; } }
    if (!item) { return; }
    var c = Object.prototype.hasOwnProperty.call(ctx, current.id) ? ctx[current.id] : {};
    if (item.kind === 'link') {
      var url = c[item.field];
      // Site extérieur (suivi du transporteur) : nouvel onglet, sans accès à cette page.
      if (url) { if (item.blank) { window.open(url, '_blank', 'noopener'); } else { window.location.href = url; } }
    } else if (item.kind === 'native') {
      nativeAction(current.tr, item.action);
    } else if (item.kind === 'plugin') {
      document.dispatchEvent(new CustomEvent('pg:contextmenu', { detail: { action: item.event, itemtype: cfg.itemtype, id: current.id, context: c } }));
    }
  });

  function init() {
    load();
    var cont = document.querySelector('[data-glpi-search-container]');
    if (cont && window.MutationObserver) {
      // Tri, pagination, recherche : le tableau natif se recharge en AJAX, les lignes sont relues.
      new MutationObserver(function () { load(); }).observe(cont, { childList: true, subtree: true });
    }
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
</script>
JS;
    }

    // ── Contexte des lignes ───────────────────────────────────────────────

    /**
     * Contexte des lignes demandées, dans le périmètre de l'utilisateur : id => champs. Une ligne absente du
     * résultat n'existe pas pour lui (autre client, imprimante supprimée) : le menu n'en dit rien de plus.
     */
    public static function getContext(string $itemtype, array $ids): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
        if (empty($ids) || !self::isSupported($itemtype) || !self::canRead($itemtype)) {
            return [];
        }
        $ids = array_slice($ids, 0, self::MAX_ROWS);
        switch ($itemtype) {
            case 'PluginPrintgestionAlertview':
                return self::alertContext($ids);
            case 'PluginPrintgestionDemande':
                return self::demandeContext($ids);
            case 'PluginPrintgestionExpedition':
                return self::expeditionContext($ids);
            case 'PluginPrintgestionPriorityalert':
                return self::priorityContext($ids);
            case 'PluginPrintgestionBillingview':
                return self::billingContext($ids);
            case 'PluginPrintgestionRaccordement':
                return self::raccordementContext($ids);
            case 'Agent':
            case 'PluginPrintgestionSonde':
                return self::agentContext($ids);
            case 'PluginPrintgestionPrintercollect':
                return self::printercollectContext($ids);
            case 'PluginPrintgestionPrinterevent':
                return self::printereventContext($ids);
        }
        return [];
    }

    /** Alertes d'imprimantes : la fiche, la sonde, et ce qui a un effet sur chaque ligne (Printerevent::getAllowedActions()). */
    private static function printereventContext(array $ids): array {
        global $DB;

        $rows  = PluginPrintgestionPrinterevent::readRows($ids);
        $muted = array_flip(PluginPrintgestionPrinterevent::getMutedPrinters());
        $write = Session::haveRight('plugin_printgestion_dashboard', UPDATE);
        // Profil limité à « ses » imprimantes : seule la fiche dit s'il y a accès. Sinon l'entité suffit, sans lecture.
        $all    = Session::haveRight(Printer::$rightname, READ);
        $access = [];
        $agents = array_values(array_unique(array_filter(array_map(static fn(array $row): int => (int) $row['agents_id'], $rows))));
        $probes = [];
        if ($agents !== [] && Session::haveRight('plugin_printgestion_deploiement', READ)) {
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => 'glpi_agents',
                'WHERE'  => array_merge(['id' => $agents], getEntitiesRestrictCriteria('glpi_agents', '', '', true)),
            ]) as $agent) {
                $probes[(int) $agent['id']] = true;
            }
        }
        $out = [];
        foreach ($rows as $id => $row) {
            $printers_id = (int) $row['printers_id'];
            $agents_id   = (int) $row['agents_id'];
            $access[$printers_id] ??= $all
                ? Session::haveAccessToEntity((int) $row['printer_entity'], (bool) $row['printer_recursive'])
                : PluginPrintgestionSecurity::canAccessPrinter($printers_id);
            $printer = $access[$printers_id];
            $can     = PluginPrintgestionPrinterevent::getAllowedActions($row, isset($muted[$printers_id]));
            // Nature et objet attendus par ajax/printer_status_action.php, comme pour les cartes : l'imprimante.
            $out[$id] = [
                'kind'             => 'printer_error',
                'expedition_id'    => $printers_id,
                'printer_url'      => $printer ? Printer::getFormURLWithID($printers_id) : '',
                'events_url'       => $printer ? PluginPrintgestionPrinterevent::getPrinterEventsURL($printers_id) : '',
                'probe_url'        => isset($probes[$agents_id]) ? PluginPrintgestionAgentsetting::getPageURL($agents_id) : '',
                'has_printer'      => $printer,
                'has_probe'        => isset($probes[$agents_id]),
                'can_solve'        => $write && $printer && $can['solve'],
                'can_reopen'       => $write && $printer && $can['reopen'],
                'can_unmute'       => $write && $printer && $can['unmute'],
                'can_mute'         => $write && $printer && $can['mute'],
                'can_mute_forever' => $write && $printer && $can['mute'],
            ];
        }
        return $out;
    }

    /** Imprimantes de la vue « Imprimantes collectées » : la fiche, et la sonde qui les relève. */
    private static function printercollectContext(array $ids): array {
        global $DB;

        $view = PluginPrintgestionCollectview::getTable();
        $out  = [];
        foreach ($DB->request([
            'SELECT'    => ['glpi_printers.id AS id', $view . '.agents_id AS agents_id'],
            'FROM'      => 'glpi_printers',
            'LEFT JOIN' => [$view => ['ON' => [$view => 'printers_id', 'glpi_printers' => 'id']]],
            'WHERE'     => array_merge(
                ['glpi_printers.id' => $ids, 'glpi_printers.is_deleted' => 0],
                getEntitiesRestrictCriteria('glpi_printers', '', '', true)
            ),
        ]) as $row) {
            $agents_id             = (int) ($row['agents_id'] ?? 0);
            $out[(int) $row['id']] = [
                'printer_url' => Printer::getFormURLWithID((int) $row['id']),
                'manual_url'  => Printer::getFormURLWithID((int) $row['id']) . '&forcetab=' . urlencode('Cartridge$1'),
                'exclude_url' => PluginPrintgestionPrinterexclusion::getPageURL((int) $row['id']),
                'agent_url'   => $agents_id > 0 ? PluginPrintgestionAgentsetting::getPageURL($agents_id) : '',
                'has_agent'   => $agents_id > 0,
            ];
        }
        return $out;
    }

    private static function raccordementContext(array $ids): array {
        global $DB;

        $table = PluginPrintgestionRaccordement::getTable();
        $out   = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'agents_id'],
            'FROM'   => $table,
            'WHERE'  => array_merge(['id' => $ids], getEntitiesRestrictCriteria($table, '', '', false)),
        ]) as $row) {
            $agents_id             = (int) $row['agents_id'];
            $out[(int) $row['id']] = [
                'raccordement_url' => PluginPrintgestionRaccordement::getPageURL((int) $row['id']),
                'agent_url'        => $agents_id > 0 ? PluginPrintgestionAgentsetting::getPageURL($agents_id) : '',
                'has_agent'        => $agents_id > 0,
            ];
        }
        return $out;
    }

    /** Sondes de l'onglet Déploiement Agent d'une entité : la sonde, son dernier raccordement, son historique. */
    private static function agentContext(array $ids): array {
        global $DB;

        $table = Agent::getTable();
        $rows  = iterator_to_array($DB->request([
            'SELECT' => ['id', 'entities_id'],
            'FROM'   => $table,
            'WHERE'  => array_merge(['id' => $ids], getEntitiesRestrictCriteria($table, '', '', true)),
        ]), false);
        // Dernier raccordement de chaque sonde, dans le périmètre de l'utilisateur.
        $last  = [];
        $count = [];
        if (!empty($rows)) {
            $racc_table = PluginPrintgestionRaccordement::getTable();
            foreach ($DB->request([
                'SELECT' => ['id', 'agents_id', 'status'],
                'FROM'   => $racc_table,
                'WHERE'  => array_merge(
                    ['agents_id' => array_map(static fn(array $r): int => (int) $r['id'], $rows)],
                    getEntitiesRestrictCriteria($racc_table, '', '', false)
                ),
                'ORDER'  => ['id DESC'],
            ]) as $racc) {
                $agents_id         = (int) $racc['agents_id'];
                $count[$agents_id] = ($count[$agents_id] ?? 0) + 1;
                if (!isset($last[$agents_id])) {
                    $last[$agents_id] = $racc;
                }
            }
        }
        $open_statuses = [
            PluginPrintgestionRaccordement::STATUS_OPEN,
            PluginPrintgestionRaccordement::STATUS_CONFIGURED,
            PluginPrintgestionRaccordement::STATUS_TRIGGERED,
        ];
        $out = [];
        foreach ($rows as $row) {
            $agents_id = (int) $row['id'];
            $racc      = $last[$agents_id] ?? null;
            $open      = $racc !== null && in_array((string) $racc['status'], $open_statuses, true);
            $out[$agents_id] = [
                'agent_url'             => PluginPrintgestionAgentsetting::getPageURL($agents_id),
                'raccordement_url'      => $open ? PluginPrintgestionRaccordement::getPageURL((int) $racc['id']) : '',
                'has_open_raccordement' => $open,
                'history_url'           => PluginPrintgestionRaccordement::getListURL(null, $agents_id),
                'has_raccordements'     => ($count[$agents_id] ?? 0) > 0,
            ];
        }
        return $out;
    }

    /** Expéditions en cours (verrou actif) des imprimantes données : « imprimante|toner » => ligne. */
    private static function getOpenExpeditions(array $printer_ids): array {
        global $DB;

        if (empty($printer_ids)) {
            return [];
        }
        $open = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'printers_id', 'toner_property', 'statut', 'transport_carrier', 'transport_number', 'group_id'],
            'FROM'   => PluginPrintgestionExpedition::getTable(),
            'WHERE'  => ['printers_id' => $printer_ids, 'active_lock' => 1],
        ]) as $row) {
            $open[(int) $row['printers_id'] . '|' . (string) $row['toner_property']] = $row;
        }
        return $open;
    }

    private static function alertContext(array $ids): array {
        global $DB;

        $table = PluginPrintgestionAlertview::getTable();
        $rows  = iterator_to_array($DB->request([
            'SELECT'     => [
                $table . '.id AS id',
                $table . '.printers_id AS printers_id',
                $table . '.toner_property AS property',
                $table . '.level_percent AS level',
                $table . '.days_remaining AS days',
                $table . '.status AS status',
                $table . '.cartridge_label AS cartridge',
                $table . '.is_snoozed AS is_snoozed',
                $table . '.lock_reason AS lock_reason',
                $table . '.ref_error AS ref_error',
                'glpi_printers.name AS printer_name',
                'glpi_entities.completename AS entity_name',
            ],
            'FROM'       => $table,
            'INNER JOIN' => ['glpi_printers' => ['ON' => ['glpi_printers' => 'id', $table => 'printers_id']]],
            'LEFT JOIN'  => ['glpi_entities' => ['ON' => ['glpi_entities' => 'id', $table => 'entities_id']]],
            'WHERE'      => array_merge(
                [$table . '.id' => $ids, 'glpi_printers.is_deleted' => 0],
                getEntitiesRestrictCriteria($table, '', '', false)
            ),
        ]), false);
        $open          = self::getOpenExpeditions(array_values(array_unique(array_map(static fn(array $r): int => (int) $r['printers_id'], $rows))));
        $gesconso      = self::getGesconsoUrls(array_column($open, 'group_id'));
        $can_cartridge = CartridgeItem::canView();
        if ($can_cartridge) {
            // Cartouches des lignes affichées résolues en quelques requêtes (et non quatre par ligne).
            PluginPrintgestionSnmpmapping::preloadResolutions(array_map(
                static fn(array $r) => [(int) $r['printers_id'], (string) $r['property']],
                array_filter($rows, static fn(array $r) => (string) ($r['ref_error'] ?? '') === '')
            ));
        }
        // Lignes de demande d'envoi ouvertes (proposées ou validées) des imprimantes affichées : "imprimante|toner" => demande.
        $open_lines = [];
        if (!empty($rows)) {
            foreach ($DB->request([
                'SELECT' => ['printers_id', 'toner_property', 'plugin_printgestion_demandes_id'],
                'FROM'   => PluginPrintgestionDemandeline::getTable(),
                'WHERE'  => [
                    'printers_id' => array_values(array_unique(array_map(static fn(array $r): int => (int) $r['printers_id'], $rows))),
                    'statut'      => PluginPrintgestionDemande::OPEN_STATUSES,
                ],
            ]) as $line) {
                $open_lines[(int) $line['printers_id'] . '|' . (string) $line['toner_property']] = (int) $line['plugin_printgestion_demandes_id'];
            }
        }
        $out           = [];
        foreach ($rows as $row) {
            $printers_id = (int) $row['printers_id'];
            $property    = (string) $row['property'];
            $exp         = $open[$printers_id . '|' . $property] ?? null;
            // Ni envoi ni demande en cours, ni attente de remplacement : tout cela est refusé aussi par le serveur.
            $is_free     = $exp === null && !isset($open_lines[$printers_id . '|' . $property])
                && (string) $row['lock_reason'] !== PluginPrintgestionGuard::REASON_SNOOZED;
            // La cartouche n'est cherchée que si la référence est résolue (sinon l'alerte le dit déjà) et si
            // l'utilisateur peut ouvrir une cartouche.
            $cartridge_id = 0;
            if ($can_cartridge && (string) ($row['ref_error'] ?? '') === '') {
                $cartridge_id = PluginPrintgestionSnmpmapping::resolveCartridgeItemForSnmp($printers_id, $property);
            }
            $out[(int) $row['id']] = [
                'printers_id'    => $printers_id,
                'printer_name'   => (string) $row['printer_name'],
                'entity_name'    => (string) ($row['entity_name'] ?? ''),
                'property'       => $property,
                'property_label' => PluginPrintgestionManualreading::labelFor($property),
                'level'          => $row['level'],
                'days'           => $row['days'],
                'cartridge'      => (string) ($row['cartridge'] ?? ''),
                'printer_url'    => Printer::getFormURLWithID($printers_id),
                'manual_url'     => Printer::getFormURLWithID($printers_id) . '&forcetab=' . urlencode('Cartridge$1'),
                // Onglet « Seuils d'alerte » de la fiche imprimante (seuils propres à cette imprimante).
                'thresholds_url' => Printer::getFormURLWithID($printers_id) . '&forcetab=' . urlencode('PluginPrintgestionPrinterThresholdsTab$1'),
                'cartridge_url'  => $cartridge_id > 0 ? CartridgeItem::getFormURLWithID($cartridge_id) : '',
                'expedition_id'  => $exp !== null ? (int) $exp['id'] : 0,
                'expedition_url' => $exp !== null ? PluginPrintgestionExpedition::getFormURLWithID((int) $exp['id']) : '',
                'exp_statut'     => $exp !== null ? (string) $exp['statut'] : '',
                'exp_carrier'    => $exp !== null ? (string) ($exp['transport_carrier'] ?? '') : '',
                'exp_tracking'   => $exp !== null ? (string) ($exp['transport_number'] ?? '') : '',
                // Commander : toner en alerte, sans envoi ni demande d'envoi en cours (le serveur le refuserait).
                'can_order'      => (string) $row['status'] !== PluginPrintgestionAlert::STATUS_OK && $exp === null && !isset($open_lines[$printers_id . '|' . $property]),
                // Mise en demande : aussi pour un toner pas encore critique ; jamais avec un envoi en cours.
                'can_to_demande' => $is_free,
                // Demande d'envoi où ce toner est déjà (ligne proposée ou validée).
                'demande_url'    => isset($open_lines[$printers_id . '|' . $property]) ? PluginPrintgestionDemande::getFormURLWithID($open_lines[$printers_id . '|' . $property]) : '',
                'has_demande'    => isset($open_lines[$printers_id . '|' . $property]),
                'can_snooze_replaced' => $is_free,
                'can_snooze'     => empty($row['is_snoozed']),
                'can_unsnooze'   => !empty($row['is_snoozed']),
                'has_expedition' => $exp !== null,
                'has_cartridge'  => $cartridge_id > 0,
                // Fichier de la commande en cours pour ce toner (expédition ouverte).
                'gesconso_url'   => $exp !== null ? ($gesconso[(string) $exp['group_id']] ?? '') : '',
                'has_gesconso'   => $exp !== null && isset($gesconso[(string) $exp['group_id']]),
                // Notes de l'imprimante (vide sans le droit de les lire).
                'notes_url'      => PluginPrintgestionPrinternote::getTabURL($printers_id),
            ];
        }
        return $out;
    }

    private static function demandeContext(array $ids): array {
        global $DB;

        $table = PluginPrintgestionDemande::getTable();
        $out   = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'statut'],
            'FROM'   => $table,
            'WHERE'  => array_merge(['id' => $ids], getEntitiesRestrictCriteria($table, '', '', true)),
        ]) as $row) {
            $statut             = (string) $row['statut'];
            $out[(int) $row['id']] = [
                'name'         => (string) $row['name'],
                'statut'       => $statut,
                'demande_url'  => PluginPrintgestionDemande::getFormURLWithID((int) $row['id']),
                'can_validate'   => $statut === PluginPrintgestionDemande::STATUS_PROPOSED,
                'can_cancel'     => in_array($statut, PluginPrintgestionDemande::OPEN_STATUSES, true),
                'can_unvalidate' => $statut === PluginPrintgestionDemande::STATUS_VALIDATED,
                'can_reopen'     => $statut === PluginPrintgestionDemande::STATUS_CANCELLED,
                // Export d'une demande validée : la page d'export native du plugin (contrôles, puis envoi aux Achats).
                'can_export'     => $statut === PluginPrintgestionDemande::STATUS_VALIDATED,
                'export_url'     => PLUGIN_PRINTGESTION_WEBDIR . '/front/demande.export.php?' . http_build_query(['demandes' => [(int) $row['id']]]),
            ];
        }
        return $out;
    }

    private static function expeditionContext(array $ids): array {
        global $DB;

        $table = PluginPrintgestionExpedition::getTable();
        $rows  = iterator_to_array($DB->request([
            'SELECT'     => [
                $table . '.id AS id',
                $table . '.printers_id AS printers_id',
                $table . '.toner_property AS property',
                $table . '.statut AS statut',
                $table . '.transport_carrier AS carrier',
                $table . '.transport_number AS tracking',
                $table . '.group_id AS group_id',
                'glpi_printers.name AS printer_name',
                'glpi_entities.completename AS entity_name',
            ],
            'FROM'       => $table,
            'INNER JOIN' => ['glpi_printers' => ['ON' => ['glpi_printers' => 'id', $table => 'printers_id']]],
            'LEFT JOIN'  => ['glpi_entities' => ['ON' => ['glpi_entities' => 'id', $table => 'entities_id']]],
            'WHERE'      => array_merge(
                [$table . '.id' => $ids, 'glpi_printers.is_deleted' => 0],
                getEntitiesRestrictCriteria($table, '', '', true)
            ),
        ]), false);
        // Demande d'envoi d'origine : la ligne de demande qui porte cette expédition, s'il y en a une.
        $demandes = [];
        if (!empty($rows)) {
            foreach ($DB->request([
                'SELECT' => ['expeditions_id', 'plugin_printgestion_demandes_id'],
                'FROM'   => PluginPrintgestionDemandeline::getTable(),
                'WHERE'  => ['expeditions_id' => array_map(static fn(array $r): int => (int) $r['id'], $rows)],
            ]) as $line) {
                $demandes[(int) $line['expeditions_id']] = (int) $line['plugin_printgestion_demandes_id'];
            }
        }
        $gesconso = self::getGesconsoUrls(array_column($rows, 'group_id'));
        $out      = [];
        foreach ($rows as $row) {
            $id          = (int) $row['id'];
            $printers_id = (int) $row['printers_id'];
            $demande     = $demandes[$id] ?? 0;
            $file_url    = $gesconso[(string) ($row['group_id'] ?? '')] ?? '';
            $out[$id]    = [
                'printers_id'    => $printers_id,
                'printer_name'   => (string) $row['printer_name'],
                'entity_name'    => (string) ($row['entity_name'] ?? ''),
                'property'       => (string) $row['property'],
                'property_label' => PluginPrintgestionManualreading::labelFor((string) $row['property']),
                'expedition_id'  => $id,
                'expedition_url' => PluginPrintgestionExpedition::getFormURLWithID($id),
                'printer_url'    => Printer::getFormURLWithID($printers_id),
                'exp_statut'     => (string) $row['statut'],
                'is_pending'     => (string) $row['statut'] === PluginPrintgestionExpedition::STATUS_PENDING,
                'can_cancel'     => !in_array((string) $row['statut'], [PluginPrintgestionExpedition::STATUS_INSTALLED, PluginPrintgestionExpedition::STATUS_CANCELLED], true),
                'can_reship'     => in_array((string) $row['statut'], PluginPrintgestionExpedition::RESHIP_STATUSES, true),
                'can_requeue'    => (string) $row['statut'] !== PluginPrintgestionExpedition::STATUS_INSTALLED,
                'can_reopen'     => (string) $row['statut'] === PluginPrintgestionExpedition::STATUS_CANCELLED,
                'exp_carrier'    => (string) ($row['carrier'] ?? ''),
                'exp_tracking'   => (string) ($row['tracking'] ?? ''),
                'demande_url'    => $demande > 0 ? PluginPrintgestionDemande::getFormURLWithID($demande) : '',
                'has_demande'    => $demande > 0,
                'gesconso_url'   => $file_url,
                'has_gesconso'   => $file_url !== '',
                'can_deliver'    => in_array((string) $row['statut'], PluginPrintgestionDelivery::FROM_STATUSES, true),
                'can_install'    => in_array((string) $row['statut'], PluginPrintgestionExpedition::ACTIVE_STATUSES, true),
                'tracking_url'   => PluginPrintgestionExpedition::getCarrierTrackingUrl((string) ($row['carrier'] ?? ''), (string) ($row['tracking'] ?? '')),
                // Le tableau Expéditions filtré sur cet envoi : toutes ses actions (clic droit, « Actions »).
                'expedition_list_url' => PluginPrintgestionExpedition::getSearchURL() . '?' . http_build_query([
                    'criteria' => [['field' => 1, 'searchtype' => 'contains', 'value' => '^' . $id . '$']],
                ]),
            ];
            $out[$id]['has_tracking_url'] = $out[$id]['tracking_url'] !== '';
        }
        return $out;
    }

    /**
     * Cartes de l'onglet « Alertes » : identifiant = expédition × 10 + type (Priorityalert::cardId()). Le contexte de
     * l'expédition (expeditionContext(), même périmètre), plus le type et, pour « mauvaise imprimante », l'alerte.
     */
    private static function priorityContext(array $ids): array {
        global $DB;

        $cards  = [];
        $probes = [];
        foreach ($ids as $id) {
            [$kind, $expeditions_id] = PluginPrintgestionPriorityalert::decodeCardId((int) $id);
            if ($kind === '' || $expeditions_id <= 0) {
                continue;
            }
            // 1.0.3 : l'identifiant d'une carte de sonde est l'agent.
            if ($kind === PluginPrintgestionPriorityalert::PROBE_KIND) {
                $probes[(int) $id] = $expeditions_id;
            } else {
                $cards[(int) $id] = [$kind, $expeditions_id];
            }
        }
        // Pas d'expédition parmi les cartes demandées (seulement des sondes) : rien à lire.
        $expeditions = empty($cards) ? [] : self::expeditionContext(array_values(array_unique(array_column($cards, 1))));
        $wrong       = [];
        if (!empty($expeditions)) {
            foreach ($DB->request([
                'SELECT' => ['id', 'expeditions_id'],
                'FROM'   => 'glpi_plugin_printgestion_alerts',
                'WHERE'  => ['alert_type' => 'wrong_printer', 'is_resolved' => 0, 'expeditions_id' => array_keys($expeditions)],
            ]) as $alert) {
                $wrong[(int) $alert['expeditions_id']] = (int) $alert['id'];
            }
        }
        $out = [];
        foreach ($cards as $id => [$kind, $expeditions_id]) {
            if (!isset($expeditions[$expeditions_id])) {
                continue; // hors périmètre ou imprimante supprimée
            }
            $out[$id] = $expeditions[$expeditions_id] + [
                'kind'             => $kind,
                'is_wrong_printer' => $kind === 'wrong_printer' && isset($wrong[$expeditions_id]),
                'is_expedition'    => true,
                'has_printer'      => true,
                'can_mute'         => Session::haveRight('plugin_printgestion_expedition', UPDATE),
                'can_mute_forever' => Session::haveRight('plugin_printgestion_expedition', UPDATE) && PluginPrintgestionPrioritymute::allowsForever($kind),
            ];
        }
        $agent = new Agent();
        foreach ($probes as $id => $agents_id) {
            if (Session::haveRight('plugin_printgestion_deploiement', READ)
                && $agent->getFromDB($agents_id) && Session::haveAccessToEntity((int) $agent->fields['entities_id'])) {
                $out[$id] = [
                    'kind'          => PluginPrintgestionPriorityalert::PROBE_KIND,
                    'expedition_id' => $agents_id,
                    'probe_url'     => PluginPrintgestionAgentsetting::getPageURL($agents_id),
                    'is_probe'      => true,
                    'can_mute'      => Session::haveRight('plugin_printgestion_deploiement', UPDATE),
                    'can_mute_forever' => Session::haveRight('plugin_printgestion_deploiement', UPDATE),
                ];
            }
        }
        return $out;
    }

    private static function billingContext(array $ids): array {
        global $DB;

        // La vue de facturation est calculée par utilisateur : ses lignes à lui, rien d'autre.
        $rows = iterator_to_array($DB->request([
            'SELECT' => ['id', 'printers_id'],
            'FROM'   => PluginPrintgestionBillingview::getTable(),
            'WHERE'  => ['id' => $ids, 'users_id' => (int) Session::getLoginUserID()],
        ]), false);
        // Une ligne peut concerner une imprimante partie chez un autre client : accès lu d'un coup pour toute la page.
        $printer_ids = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'printers_id')))));
        $accessible  = [];
        if ($printer_ids !== []) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name'],
                'FROM'   => 'glpi_printers',
                'WHERE'  => array_merge(['id' => $printer_ids], PluginPrintgestionSecurity::getPrinterCriteria()),
            ]) as $row) {
                $accessible[(int) $row['id']] = (string) $row['name'];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $printers_id = isset($accessible[(int) $row['printers_id']]) ? (int) $row['printers_id'] : 0;
            $out[(int) $row['id']] = [
                'printers_id' => $printers_id,
                // Titre de la fenêtre « Historique des cartouches » ; aucun toner en particulier.
                'printer_name' => $accessible[$printers_id] ?? '',
                'property'    => '',
                'printer_url' => $printers_id > 0 ? Printer::getFormURLWithID($printers_id) : '',
                // Onglet « Coût page » de la fiche imprimante (tarif propre à l'imprimante).
                'costs_url'   => $printers_id > 0 ? Printer::getFormURLWithID($printers_id) . '&forcetab=' . urlencode('PluginPrintgestionPrinterCostsTab$1') : '',
                'has_printer' => $printers_id > 0,
                'notes_url'   => PluginPrintgestionPrinternote::getTabURL($printers_id),
            ];
        }
        return $out;
    }
}
