<?php
/**
 * Print Gestion — plugin GLPI de gestion de flotte d'impression.
 * Copyright (C) 2026 JCD Groupe — Auteur : Joris Reinert.
 * Licence GPL v3+ : texte intégral dans le fichier LICENSE à la racine du plugin.
 */
/**
 * Print Gestion — Plugin GLPI 12 de gestion de flotte d'impression
 * JCD Groupe — Joris Reinert
 */

// À incrémenter à chaque nouvelle étape de schéma (inc/schema.class.php) ou nouvelle
// tâche automatique : GLPI ne rejoue l'installation (schéma, enregistrement des
// tâches) que si cette version change. La 1.0.0 s'installe sur une base vierge du plugin.
// La 1.1.0 est le portage pour GLPI 12 (la série 1.0.x reste celle de GLPI 11) : même schéma,
// PluginPrintgestionSchema::VERSION reste donc 1.0.0 et « Mettre à jour » ne touche à aucune table.
define('PLUGIN_PRINTGESTION_VERSION', '1.0.8');
$_SESSION['PLUGIN_PRINTGESTION_VERSION'] = PLUGIN_PRINTGESTION_VERSION;

define('PLUGIN_PRINTGESTION_MIN_GLPI', '12.0.0');
define('PLUGIN_PRINTGESTION_MAX_GLPI', '12.0.99'); // porté sur GLPI 12.0.0 ; les séries suivantes ne sont pas testées

// Chemins web : en GLPI 11, les ressources d'un plugin sont toutes servies sous /plugins/
// (Plugin::getWebDir() est déprécié). Fichier inclus depuis une méthode de GLPI :
// $CFG_GLPI n'est accessible qu'avec « global ».
global $CFG_GLPI;
define('PLUGIN_PRINTGESTION_WEBDIR',         ($CFG_GLPI['root_doc'] ?? '') . '/plugins/printgestion');
define('PLUGIN_PRINTGESTION_DIR',            Plugin::getPhpDir('printgestion'));
define('PLUGIN_PRINTGESTION_NOTFULL_DIR',    Plugin::getPhpDir('printgestion', false));
define('PLUGIN_PRINTGESTION_NOTFULL_WEBDIR', 'plugins/printgestion');

function plugin_init_printgestion() {
    global $PLUGIN_HOOKS, $CFG_GLPI, $DB;


    // Colonnes chiffrées avec GLPIKey (PluginPrintgestionConfig::SECRET_FIELDS) : déclarées pour que la commande
    // glpi:security:change_key les rechiffre avec la nouvelle clé. Jusqu'ici la liste nommait trois colonnes qui
    // n'existent pas (api_ups, api_gls, api_chronopost) : la commande aurait échoué et le secret GLS serait resté
    // chiffré avec l'ancienne clé.
    $PLUGIN_HOOKS['secured_fields']['printgestion'] = [
        'glpi_plugin_printgestion_configs.gls_client_secret',
        'glpi_plugin_printgestion_configs.mbe_username',
        'glpi_plugin_printgestion_configs.mbe_passphrase',
    ];
    $PLUGIN_HOOKS['change_profile']['printgestion'] = [PluginPrintgestionProfile::class, 'initProfile'];

    $plugin = new Plugin();
    if ($plugin->isInstalled('printgestion') && $plugin->isActivated('printgestion')) {
        // 1.0.3 : tables et colonnes arrivées après la première publication du numéro, posées à la première requête
        // sur une base déjà à jour (une lecture du cache par requête une fois tout posé).
        PluginPrintgestionSchema::ensureLate();
        // Entité des données client : suit l'imprimante ou le contrat quand il change d'entité
        // (fiche ou transfert), quels que soient les modules actifs.
        $PLUGIN_HOOKS['item_update']['printgestion'] = [
            'Printer'  => [PluginPrintgestionEntityscope::class, 'onPrinterUpdate'],
            'Contract' => [PluginPrintgestionEntityscope::class, 'onContractUpdate'],
        ];
        // Un objet supprimé emporte ce que le plugin avait créé pour lui, qu'on le supprime dans GLPI ou depuis
        // le PC avec le fichier de retrait. Les expéditions et les demandes d'envoi, elles, restent.
        $PLUGIN_HOOKS['item_purge']['printgestion'] = [
            'Agent'         => [PluginPrintgestionCleanup::class, 'forAgent'],
            'Printer'       => [PluginPrintgestionCleanup::class, 'forPrinter'],
            'Contract'      => [PluginPrintgestionContractfee::class, 'forContract'],
            'User'          => [PluginPrintgestionCleanup::class, 'forUser'],
            'CartridgeItem' => [PluginPrintgestionCleanup::class, 'forCartridgeItem'],
            'PrinterModel'  => [PluginPrintgestionCleanup::class, 'forPrinterModel'],
        ];
        // 1.0.3 : une imprimante exclue (« Ne plus remonter ») restaurée depuis la corbeille remonte de nouveau : sa
        // règle d'import est retirée. La purger, elle, garde la règle.
        $PLUGIN_HOOKS['item_restore']['printgestion'] = [
            'Printer' => [PluginPrintgestionPrinterexclusion::class, 'onPrinterRestore'],
        ];
        // 1.0.4 : sauf quand une autre fiche, hors corbeille, porte son numéro de série (doublon) : restauration refusée.
        $PLUGIN_HOOKS['pre_item_restore']['printgestion'] = [
            'Printer' => [PluginPrintgestionPrinterexclusion::class, 'onPrinterPreRestore'],
        ];
        // Imprimante saisie à la main reprise par l'inventaire (même numéro de série) : ce qui a été saisi (nom,
        // lieu de livraison, modèle, fabricant, n° d'inventaire, contact) est gardé par des verrous natifs, au lieu
        // d'être écrasé par les valeurs SNMP au premier passage. Quels que soient les modules actifs.
        $PLUGIN_HOOKS['pre_item_update']['printgestion'] = [
            'Printer' => [PluginPrintgestionInventorylink::class, 'keepManualFields'],
        ];
        // Modèle d'imprimante créé (par l'inventaire, le plus souvent) : il reprend les cartouches compatibles et les
        // capacités des modèles de sa famille (E77830 = E778), au lieu de rester « sans référence ».
        $PLUGIN_HOOKS['item_add']['printgestion'] = [
            'PrinterModel' => [PluginPrintgestionCompatimport::class, 'onModelAdded'],
        ];
        // Coût à la page : ce qui change un calcul déjà en cache — imprimante liée à un contrat ou déliée, dates d'un
        // contrat, imprimante ou contrat à la corbeille, transfert vers un autre client — le refait au prochain
        // affichage, sans attendre la fin du cache de 10 minutes.
        $PLUGIN_HOOKS['item_add']['printgestion']['Contract_Item']   = [PluginPrintgestionBilling::class, 'onContractItemChange'];
        $PLUGIN_HOOKS['item_purge']['printgestion']['Contract_Item'] = [PluginPrintgestionBilling::class, 'onContractItemChange'];
        $PLUGIN_HOOKS['pre_item_update']['printgestion']['Contract'] = [PluginPrintgestionBilling::class, 'onContractPreUpdate'];
        $PLUGIN_HOOKS['item_delete']['printgestion']['Printer']      = [PluginPrintgestionBilling::class, 'onItemDelete'];
        $PLUGIN_HOOKS['item_delete']['printgestion']['Contract']     = [PluginPrintgestionBilling::class, 'onItemDelete'];
        $PLUGIN_HOOKS['item_restore']['printgestion']['Contract']    = [PluginPrintgestionBilling::class, 'onItemDelete'];
        // Facturation d'abord (PluginPrintgestionProbemove::onTransfer l'appelle), puis l'avertissement du PC de sonde.
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::ITEM_TRANSFER]['printgestion'] = [PluginPrintgestionProbemove::class, 'onTransfer'];
        // « Déplacer vers… » sur les agents et les sondes : plugin_printgestion_MassiveActions() dans hook.php.
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::USE_MASSIVE_ACTION]['printgestion'] = true;

        // GLPI Inventory installé, mis à jour ou activé : ce que Print Gestion lui emprunte (tables, colonnes,
        // classes) est revérifié, message à l'administrateur sur la page suivante — rouge si quelque chose a bougé.
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::POST_PLUGIN_INSTALL]['printgestion'] = [PluginPrintgestionDependencies::class, 'onPluginInstall'];
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::POST_PLUGIN_ENABLE]['printgestion']  = [PluginPrintgestionDependencies::class, 'onPluginEnable'];
        // Après l'initialisation de TOUS les plugins : GLPI ne rend les classes d'un plugin chargeables qu'à son
        // initialisation, et GLPI Inventory peut passer après Print Gestion (ses classes paraîtraient disparues).
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::POST_INIT]['printgestion'] = [PluginPrintgestionDependencies::class, 'afterNeighbourChange'];

        // Schéma versionné (inc/schema.class.php) : les migrations sont jouées par
        // plugin_printgestion_install(), lors de l'installation ou du « Mettre à
        // jour » que GLPI propose dès que PLUGIN_PRINTGESTION_VERSION change.

        // La table matérialisée du « coût à la page » porte un nom NON
        // conventionnel (`..._billing_view`, avec underscore) : getItemTypeForTable()
        // en déduirait « Billing_View » et ne retrouverait pas la classe
        // PluginPrintgestionBillingview → null → TypeError dans le moteur Search
        // (SQLProvider::giveItem). On enregistre donc explicitement la correspondance
        // table ↔ itemtype (alertview, sans underscore, se mappe nativement).
        $CFG_GLPI['glpiitemtypetables']['glpi_plugin_printgestion_billing_view'] = 'PluginPrintgestionBillingview';
        $CFG_GLPI['glpitablesitemtype']['PluginPrintgestionBillingview']        = 'glpi_plugin_printgestion_billing_view';

        // Fichiers Gesconso archivés en Documents natifs (expéditions, demandes) et
        // notifications natives des demandes : déclarés hors session aussi, pour les tâches
        // automatiques qui émettent ces notifications.
        Plugin::registerClass('PluginPrintgestionExpedition', ['document_types' => true, 'notificationtemplates_types' => true]);
        Plugin::registerClass('PluginPrintgestionDemande', [
            'document_types'              => true,
            'notificationtemplates_types' => true,
        ]);
        // Déploiement Agent : notifications des alertes de sondes, réglages et action dans « Agent cleanup »
        // (lus par la tâche native Cleanoldagents, hors session) et cartes du tableau de bord.
        Plugin::registerClass('PluginPrintgestionAgentalert', ['notificationtemplates_types' => true]);
        // Commandes : notifications natives (Achats, planification, courtoisie, non transmise), fichier Gesconso
        // archivé rattaché en document ; alertes toner : notification native (information commerciale).
        Plugin::registerClass('PluginPrintgestionPurchaseorder', ['document_types' => true, 'notificationtemplates_types' => true]);
        Plugin::registerClass('PluginPrintgestionAlert', ['notificationtemplates_types' => true]);
        // Envoi programmé des compteurs : notification native, fichier Excel de la période rattaché en document.
        // Relevé demandé au client (imprimante sans sonde) : notifications natives (demande, relance « à appeler »).
        Plugin::registerClass('PluginPrintgestionBillingschedule', ['document_types' => true, 'notificationtemplates_types' => true]);
        Plugin::registerClass('PluginPrintgestionReadingrequest', ['notificationtemplates_types' => true]);
        // 1.0.5 : le code envoyé au client qui ouvre un lien de téléchargement de l'installeur.
        Plugin::registerClass('PluginPrintgestionInstalllink', ['notificationtemplates_types' => true]);
        // Interrupteur du module « Mise en service » : colonne créée dès la première requête (et pas seulement quand
        // le menu se construit), pour que la configuration l'affiche et l'enregistre à sa vraie valeur.
        PluginPrintgestionConfig::isFeatureEnabled('miseenservice');
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::STALE_AGENT_CONFIG]['printgestion'] = PluginPrintgestionAgentalert::getStaleAgentHook();
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::DASHBOARD_CARDS]['printgestion']    = [PluginPrintgestionAgentalert::class, 'getDashboardCards'];
            // PC d'une sonde : inventaire allégé à la réception (pas de logiciels). Déclaré hors session : c'est
            // l'agent qui appelle. GLPI passe l'inventaire en objet et cherche le hook par classe : stdClass.
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::PRE_INVENTORY]['printgestion'] = ['stdClass' => [PluginPrintgestionProbe::class, 'filterInventory']];
            // 1.0.5 : TAG d'une entité changé (PluginPrintgestionTagrename) : retenu, pour que ses sondes reçoivent le
            // nouveau ; d'ici là, un équipement qui arrive avec l'ancien est encore rangé dans l'entité (règles
            // d'affectation). Déclaré hors session.
            $PLUGIN_HOOKS['item_update']['printgestion']['Entity'] = [PluginPrintgestionTagrename::class, 'onEntityUpdate'];
            $PLUGIN_HOOKS['use_rules']['printgestion']             = ['RuleImportEntity'];
            // 1.0.2 : critère « Découverte réseau par une sonde Print Gestion » des règles d'import d'équipements — les
            // découvertes des sondes n'importent que les imprimantes (PluginPrintgestionProbefilter). Interrupteur coupé :
            // le plugin n'entre pas du tout dans l'import des équipements. Déclaré hors session : c'est l'agent qui
            // appelle. Fonctions dans hook.php, dont deux OBLIGATOIRES pour tout plugin déclaré ici :
            // ruleImportAsset_addGlobalCriteria et ruleImportAsset_getSqlRestriction — sans elles, GLPI perdrait ses
            // critères globaux ou échouerait (erreur 500) sur chaque import, pour tous les agents.
            if (PluginPrintgestionProbefilter::isSettingOn()) {
                $PLUGIN_HOOKS['use_rules']['printgestion'][] = 'RuleImportAsset';
            }
            // 1.0.3 : consommables que l'agent ne range pas, ajoutés par le relevé de la sonde dans l'onglet natif
            // « Cartouches » (PluginPrintgestionCartridgefill). L'inventaire efface ce que l'agent n'envoie pas : ces
            // lignes-là en sont protégées ; et si l'agent se met à les remonter, sa valeur l'emporte. Hors session :
            // c'est l'inventaire de l'agent qui appelle.
            $PLUGIN_HOOKS['pre_item_purge']['printgestion'] = [
                'Printer_CartridgeInfo' => [PluginPrintgestionCartridgefill::class, 'protectFromInventory'],
            ];
            $PLUGIN_HOOKS['pre_item_update']['printgestion']['Printer_CartridgeInfo'] = [PluginPrintgestionCartridgefill::class, 'releaseOnUpdate'];
            // 1.0.4 : clé de sonde enregistrée avant le premier inventaire du PC : rattachée à son agent dès que GLPI le
            // crée ou le met à jour, sans attendre le passage suivant du script. Hors session : c'est l'agent qui appelle.
            $PLUGIN_HOOKS['item_add']['printgestion']['Agent']    = [PluginPrintgestionProbekey::class, 'onAgentChange'];
            $PLUGIN_HOOKS['item_update']['printgestion']['Agent'] = [PluginPrintgestionProbekey::class, 'onAgentChange'];
        }

        if (Session::getLoginUserID()) {
            // Droit « Mise en service » : ligne créée et accordée une fois, rechargé dans la session — une fois par
            // session. Pas « si la session l'ignore » : à la connexion, initProfile (change_profile) crée la ligne à 0
            // et la met en session avant tout, l'attribution ne serait jamais faite.
            // Drapeau posé après le succès ; trois essais au plus par session, pour ne pas réessayer à chaque page.
            if (empty($_SESSION['plugin_printgestion_miseenservice_checked'])
                && (int) ($_SESSION['plugin_printgestion_miseenservice_tries'] ?? 0) < 3) {
                $_SESSION['plugin_printgestion_miseenservice_tries'] = (int) ($_SESSION['plugin_printgestion_miseenservice_tries'] ?? 0) + 1;
                try {
                    PluginPrintgestionProfile::ensureMiseEnServiceRight();
                    $_SESSION['plugin_printgestion_miseenservice_checked'] = true;
                } catch (Throwable $e) {
                    PluginPrintgestionLogger::error('profile', 'Droit « Mise en service » non préparé.', $e);
                }
            }
            // Onglets toujours présents (admin).
            Plugin::registerClass('PluginPrintgestionProfile', ['addtabon' => 'Profile']);
            Plugin::registerClass('PluginPrintgestionConfig',  ['addtabon' => 'Config']);
            // Préférences personnelles : onglet « Print Gestion » de « Mes préférences » (ce que chacun affiche).
            Plugin::registerClass('PluginPrintgestionUserpref', ['addtabon' => 'Preference']);

            // Onglets natifs gated par interrupteur de module (désactivé = non chargé).
            // Contrats : pas d'onglet à lui, les tarifs et les forfaits sont dans l'onglet natif « Coûts » (PRE_SHOW_TAB plus bas).
            if (PluginPrintgestionConfig::isFeatureEnabled('cout')) {
                Plugin::registerClass('PluginPrintgestionPrinterCostsTab', ['addtabon' => 'Printer']); // coûts imprimante
            }
            if (PluginPrintgestionConfig::isFeatureEnabled('toner')) {
                Plugin::registerClass('PluginPrintgestionCartridgesnmp', ['addtabon' => 'CartridgeItem']); // binding SNMP
                Plugin::registerClass('PluginPrintgestionPrinterThresholdsTab', ['addtabon' => 'Printer']); // seuils d'alerte
            }
            if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
                Plugin::registerClass('PluginPrintgestionAgentdeploy', ['addtabon' => 'Entity']); // Déploiement Agent
                Plugin::registerClass('PluginPrintgestionAgentsetting', ['addtabon' => 'Agent']); // conformité, mise à jour
                // 1.0.3 : erreurs et alertes relevées par la sonde (droit Alertes toner en lecture, revérifié).
                Plugin::registerClass('PluginPrintgestionPrinterstatus', ['addtabon' => 'Printer']);
            }
            // Dans la carte native « Informations d'inventaire » d'une imprimante : la sonde responsable (module
            // Déploiement) et le repère de la carte du relevé manuel (module toner) ; droits revérifiés à l'affichage.
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::AUTOINVENTORY_INFORMATION]['printgestion'] = ['Printer' => 'plugin_printgestion_printer_probe_card'];
            // Sous la fiche d'une imprimante : la sonde responsable (module Déploiement) et la carte du relevé manuel
            // (module toner) ; chaque carte revérifie son module et ses droits.
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::POST_ITEM_FORM]['printgestion'] = 'plugin_printgestion_printer_probe_form';
            // En tête de la fiche d'un ordinateur qui porte une sonde : bandeau « PC sonde » (module et droit
            // revérifiés à l'affichage).
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::PRE_ITEM_FORM]['printgestion'] = [PluginPrintgestionProbe::class, 'showComputerBanner'];

            // Relevé manuel : bouton dans les onglets natifs « Cartouches » et « Compteurs de pages » d'une
            // imprimante, par le hook officiel autour du contenu d'un onglet (droits revérifiés à l'affichage).
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::POST_SHOW_TAB]['printgestion'] = 'plugin_printgestion_post_show_tab';
            // Historique des cartouches (graphique) : bouton en haut de l'onglet natif « Cartouches » d'une imprimante.
            // Coût à la page et forfaits : en haut de l'onglet natif « Coûts » d'un contrat.
            $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::PRE_SHOW_TAB]['printgestion'] = 'plugin_printgestion_pre_show_tab';

            // Jeton anti-cache (beta) : à incrémenter à chaque modif de public/css|js.
            $cb = '?b=23';
            $PLUGIN_HOOKS['add_css']['printgestion']        = ['public/css/printgestion.css' . $cb];
            $PLUGIN_HOOKS['add_javascript']['printgestion'] = ['public/js/printgestion.js' . $cb];
        }

        // Restriction « contrats liés à ≥1 imprimante » pour l'itemtype dédié.
        // (Voir plugin_printgestion_addDefaultWhere plus bas.)

        // Menu « Print Gestion » : visible si ≥1 onglet accessible (feature ∧ droit).
        if (PluginPrintgestionMenu::canView()) {
            $PLUGIN_HOOKS['menu_toadd']['printgestion'] = ['management' => PluginPrintgestionMenu::class];
        }

        $PLUGIN_HOOKS['config_page']['printgestion'] =
            '../../front/config.form.php?forcetab=' . urlencode('PluginPrintgestionConfig$1');
    }
}

/**
 * Default WHERE de l'itemtype dédié PluginPrintgestionContract (recherche des
 * contrats d'impression) : restreint aux contrats liés à ≥1 imprimante existante.
 * Appelé automatiquement par GLPI (Hooks::AUTO_ADD_DEFAULT_WHERE) pour les
 * itemtypes de plugin. WHERE EXISTS → aucun doublon, n'impacte pas Contract natif.
 */
function plugin_printgestion_addDefaultWhere($itemtype) {
    // Contrats d'impression : restreint aux contrats liés à ≥1 imprimante.
    if ($itemtype === 'PluginPrintgestionContract') {
        return 'EXISTS ('
            . 'SELECT 1 FROM `glpi_contracts_items` AS `pg_ci`'
            . ' INNER JOIN `glpi_printers` AS `pg_p` ON `pg_p`.`id` = `pg_ci`.`items_id`'
            . ' WHERE `pg_ci`.`contracts_id` = `glpi_contracts`.`id`'
            . " AND `pg_ci`.`itemtype` = 'Printer'"
            . ' AND `pg_p`.`is_deleted` = 0'
            . ' AND `pg_p`.`is_template` = 0'
            . ')';
    }

    // Coût à la page (table matérialisée par utilisateur) : on isole les lignes
    // de l'utilisateur courant ET la vue courante (imprimante|client, stockée en
    // session). La restriction d'entité est ajoutée nativement (isEntityAssign).
    if ($itemtype === 'PluginPrintgestionBillingview') {
        $uid  = (int) Session::getLoginUserID();
        $view = $_SESSION['plugin_printgestion_billing_view'] ?? 'printer';
        if (!in_array($view, ['printer', 'client'], true)) {
            $view = 'printer';
        }
        return '`glpi_plugin_printgestion_billing_view`.`users_id` = ' . $uid
            . " AND `glpi_plugin_printgestion_billing_view`.`view_mode` = '" . $view . "'";
    }

    // Expéditions : le moteur de recherche restreint nativement sur leur entities_id, figée à la
    // création ; seconde barrière explicite sur la même entité. Jamais l'entité actuelle de
    // l'imprimante : une imprimante transférée ne fait pas passer l'historique commercial au nouveau client.
    if ($itemtype === 'PluginPrintgestionExpedition') {
        return trim((string) getEntitiesRestrictRequest('', 'glpi_plugin_printgestion_expeditions', '', '', true));
    }

    // Alertes d'imprimantes : jamais une imprimante à la corbeille. Pas d'alias ni de colonne sans préfixe ailleurs que
    // dans la sous-requête : GLPI 12 ne paginerait plus en SQL. L'entité est restreinte nativement.
    if ($itemtype === 'PluginPrintgestionPrinterevent') {
        return '`glpi_plugin_printgestion_printerevents`.`printers_id` IN (SELECT `id` FROM `glpi_printers` WHERE `is_deleted` = 0)';
    }

    return '';
}

/**
 * Amorçage du plugin, joué par GLPI avant l'ouverture de la session (PostBootListener\BootPlugins, prioritaire sur
 * SessionStart) : c'est le seul moment où l'on peut déclarer une page joignable sans être connecté.
 *
 * La première : front/agentpull.php, par où le fichier unique d'installation vient chercher le MSI officiel avec
 * sa clé temporaire. Le PC d'un client n'a aucun compte GLPI ; sans cette déclaration, GLPI le renverrait vers
 * l'écran de connexion et le fichier unique ne pourrait rien télécharger. Le contrôle d'accès est la clé
 * elle-même (PluginPrintgestionAgenttoken) : un seul PC, sept jours, et rien d'autre au bout que le binaire public de
 * GLPI Agent.
 */
function plugin_printgestion_boot() {
    if (class_exists(\Glpi\Http\SessionManager::class)) {
        // Aller chercher l'installeur officiel, et dire ce qui a été fait du PC. Rien d'autre.
        \Glpi\Http\SessionManager::registerPluginStatelessPath('printgestion', '#^/front/agentpull\.php$#');
        \Glpi\Http\SessionManager::registerPluginStatelessPath('printgestion', '#^/front/agentreport\.php$#');
        // Suivi de la découverte pendant l'installation : combien d'imprimantes, et leurs noms. Dix minutes.
        \Glpi\Http\SessionManager::registerPluginStatelessPath('printgestion', '#^/front/agentprogress\.php$#');
        // 1.0.3 : le script de sonde — sa consigne de mise à jour, ses relevés d'état, ses comptes rendus. Sa clé propre
        // (PluginPrintgestionProbekey) est le seul contrôle d'accès.
        \Glpi\Http\SessionManager::registerPluginStatelessPath('printgestion', '#^/front/probe\.php$#');
        // Relevé saisi par le client d'une imprimante sans sonde, depuis le lien de son mail : sa clé personnelle est
        // le seul contrôle d'accès (PluginPrintgestionReadingrequest), elle n'ouvre que la saisie de cette imprimante.
        \Glpi\Http\SessionManager::registerPluginStatelessPath('printgestion', '#^/front/clientreading\.php$#');
        // 1.0.5 : lien de téléchargement donné à un client. La clé du lien ouvre la page ; le fichier, lui, demande en
        // plus un code envoyé à l'adresse choisie par le technicien (PluginPrintgestionInstalllink).
        \Glpi\Http\SessionManager::registerPluginStatelessPath('printgestion', '#^/front/installlink\.php$#');
    }
}

function plugin_version_printgestion() {
    return [
        'name'         => 'Print Gestion — Gestion flotte impression',
        'version'      => PLUGIN_PRINTGESTION_VERSION,
        'author'       => 'REINERT Joris',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://jcd-glpi-plugins.github.io/printgestion/',
        // Vérifié par GLPI avant l'installation (Plugin::checkVersions) : version de GLPI, version de PHP, extensions.
        // PhpSpreadsheet (fichiers Gesconso, imports Sage) est fourni par GLPI lui-même : rien à déclarer.
        // GLPI Inventory n'est pas déclaré en dépendance dure : les modules contrats, toner et coût fonctionnent sans lui ;
        // la collecte le demande, et la carte « Santé de la configuration » le dit.
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_PRINTGESTION_MIN_GLPI,
                'max' => PLUGIN_PRINTGESTION_MAX_GLPI,
            ],
            'php'  => [
                'min'  => '8.2',
                'exts' => [
                    // Facultative, comme pour GLPI : sans elle, seuls les paquets de sonde et la lecture des fichiers
                    // xlsx/ods s'arrêtent, avec un message. Obligatoire, elle faisait DÉSACTIVER le plugin par GLPI à
                    // chaque `bin/console` lancé avec un PHP en ligne de commande dépourvu de zip (prod, 02/11/2026).
                    'zip'      => ['required' => false],  // archives ZIP des paquets de sonde, fichiers xlsx
                    'mbstring' => ['required' => true],   // chaînes multioctets (codes, désignations, imports)
                    'intl'     => ['required' => true],   // normalisation sans accent des en-têtes et libellés (Transliterator)
                ],
            ],
        ],
    ];
}

function plugin_printgestion_check_prerequisites() {
    return true;
}

function plugin_printgestion_check_config() {
    return true;
}
