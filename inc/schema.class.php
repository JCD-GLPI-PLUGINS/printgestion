<?php
/**
 * PluginPrintgestionSchema — schéma de la 1.0.0.
 *
 * La 1.0.0 s'installe sur une base vierge du plugin ; elle n'a pas de chemin de mise à jour : une base qui porte
 * une autre version est refusée avec le message qui dit de désinstaller d'abord. Les CREATE TABLE et les lignes de
 * référence ci-dessous n'ont pas été écrits à la main ni reconstruits en relisant l'ancienne chaîne de migrations :
 * ils ont été relevés sur une base installée par cette chaîne puis générés, et le relevé d'une installation neuve
 * rendait zéro écart avec celui de l'ancien chemin. Les scripts de relevé, de génération et de comparaison
 * (tests/securite/, harnais retiré du dépôt) restent consultables dans l'historique git.
 *
 * Jeu de caractères, collation et signe des clés sont ceux que GLPI décide (DBConnection), remplis à l'installation.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionSchema {

    const VERSION        = '1.0.0';
    const CONFIG_CONTEXT = 'plugin:printgestion';
    const CONFIG_KEY     = 'schema_version';

    /** Tables d'anciennes versions, jamais créées par la 1.0.0 : supprimées à la désinstallation si elles existent. */
    const LEGACY_TABLES = [
        'glpi_plugin_printgestion_sageclients',
        'glpi_plugin_printgestion_entitysageclients',
        'glpi_plugin_printgestion_snmp_rules',
        'glpi_plugin_printgestion_table_prefs',
        'glpi_plugin_printgestion_alertviews',
        'glpi_plugin_printgestion_billingviews',
        'glpi_plugin_printgestion_alerts_view',
    ];

    /** CREATE TABLE de chaque table (jalons __CHARSET__, __COLLATION__, __KEY_SIGN__ remplis par GLPI) ; relevé, jamais réécrit à la main. */
    const TABLES = [
        'glpi_plugin_printgestion_agentalerts' => 'CREATE TABLE `glpi_plugin_printgestion_agentalerts` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `type` enum(\'agent_silent\',\'printer_silent\',\'probe_error\') NOT NULL,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `reason` varchar(30) NULL DEFAULT NULL,
            `date_begin` timestamp NULL DEFAULT NULL,
            `date_notified` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `open_lock` tinyint GENERATED ALWAYS AS (if(`date_end` is null,1,NULL)) STORED,
            PRIMARY KEY (`id`),
            KEY `agents_id` (`agents_id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_end` (`date_end`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `printers_id` (`printers_id`),
            UNIQUE KEY `uniq_open_alert` (`type`, `agents_id`, `printers_id`, `open_lock`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_agentsettings' => 'CREATE TABLE `glpi_plugin_printgestion_agentsettings` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `auto_update` tinyint NOT NULL DEFAULT 1,
            `target_version` varchar(20) NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `agents_id` (`agents_id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_alert_snoozes' => 'CREATE TABLE `glpi_plugin_printgestion_alert_snoozes` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL,
            `toner_property` varchar(255) NOT NULL,
            `snooze_until` timestamp NOT NULL,
            `users_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `date_creation` timestamp NOT NULL DEFAULT current_timestamp(),
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `until_replaced` tinyint NOT NULL DEFAULT 0,
            `level_ref` int NULL DEFAULT NULL,
            `cleared_since` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `printers_id` (`printers_id`),
            KEY `snooze_until` (`snooze_until`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_alerts' => 'CREATE TABLE `glpi_plugin_printgestion_alerts` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `toner_property` varchar(255) NULL DEFAULT NULL,
            `level_percent` int NULL DEFAULT NULL,
            `estimated_days` int NULL DEFAULT NULL,
            `alert_type` enum(\'low_toner\',\'no_install_reminder\',\'contract_expiry\',\'wrong_printer\',\'early_install\') NOT NULL,
            `date_alert` timestamp NOT NULL DEFAULT current_timestamp(),
            `mail_sent` tinyint NOT NULL DEFAULT 0,
            `is_resolved` tinyint NOT NULL DEFAULT 0,
            `intended_printers_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `detected_printers_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `expeditions_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `alert_type` (`alert_type`),
            KEY `entities_id` (`entities_id`),
            KEY `expeditions_id` (`expeditions_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `is_resolved` (`is_resolved`),
            KEY `printers_id` (`printers_id`),
            KEY `type_date` (`alert_type`, `date_alert`),
            KEY `type_resolved` (`alert_type`, `is_resolved`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_alertview' => 'CREATE TABLE `glpi_plugin_printgestion_alertview` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `toner_property` varchar(255) NULL DEFAULT NULL,
            `toner_color` varchar(20) NULL DEFAULT NULL,
            `level_percent` int NOT NULL DEFAULT 0,
            `days_remaining` int NULL DEFAULT NULL,
            `status` enum(\'ok\',\'watch\',\'critical\') NOT NULL DEFAULT \'ok\',
            `cartridge_label` varchar(255) NULL DEFAULT NULL,
            `has_expedition` tinyint NOT NULL DEFAULT 0,
            `is_snoozed` tinyint NOT NULL DEFAULT 0,
            `is_estimate` tinyint NOT NULL DEFAULT 0,
            `date_compute` timestamp NULL DEFAULT NULL,
            `lock_reason` varchar(20) NULL DEFAULT NULL,
            `lock_message` text NULL DEFAULT NULL,
            `ref_error` text NULL DEFAULT NULL,
            `level_suspect` tinyint NOT NULL DEFAULT 0,
            `expedition_statut` varchar(20) NULL DEFAULT NULL,
            `transfer_info` varchar(255) NULL DEFAULT NULL,
            `estimate_source` varchar(20) NULL DEFAULT NULL,
            `readings_age` int NULL DEFAULT NULL,
            `last_install` timestamp NULL DEFAULT NULL,
            `printer_levels` text NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `printers_id` (`printers_id`),
            KEY `status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // beta5 : « Transférer » une alerte à la planification, au technicien ou aux deux (mail au groupe) : qui, quand,
        // à qui, avec quel mot. La dernière se lit sur la ligne d'Alertes toner (alertview.transfer_info).
        'glpi_plugin_printgestion_alerttransfers' => 'CREATE TABLE `glpi_plugin_printgestion_alerttransfers` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `toner_property` varchar(255) NOT NULL DEFAULT \'\',
            `roles` varchar(50) NOT NULL DEFAULT \'\',
            `comment` text NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `printers_id` (`printers_id`, `toner_property`),
            KEY `date_creation` (`date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // beta5 : envois programmés des compteurs d'un client (Facturation) : tous les N mois, imprimantes décochées,
        // destinataires (utilisateurs GLPI et adresses), prochain envoi.
        'glpi_plugin_printgestion_billingschedules' => 'CREATE TABLE `glpi_plugin_printgestion_billingschedules` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 1,
            `months` tinyint NOT NULL DEFAULT 1,
            `printers_excluded` text NULL DEFAULT NULL,
            `users` text NULL DEFAULT NULL,
            `emails` text NULL DEFAULT NULL,
            `is_active` tinyint NOT NULL DEFAULT 1,
            `date_next` date NULL DEFAULT NULL,
            `anchor_day` tinyint NOT NULL DEFAULT 0,
            `date_last` timestamp NULL DEFAULT NULL,
            `last_result` varchar(255) NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_active` (`is_active`, `date_next`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // beta5 : relevé demandé au client par mail (imprimante sans sonde) : une clé par demande (seule son empreinte
        // est gardée), envoi, expiration, réponse, alerte « à appeler » si rien ne vient.
        'glpi_plugin_printgestion_readingrequests' => 'CREATE TABLE `glpi_plugin_printgestion_readingrequests` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `token_hash` char(64) NOT NULL DEFAULT \'\',
            `emails` text NULL DEFAULT NULL,
            `date_sent` timestamp NULL DEFAULT NULL,
            `date_expire` timestamp NULL DEFAULT NULL,
            `date_answered` timestamp NULL DEFAULT NULL,
            `date_alerted` timestamp NULL DEFAULT NULL,
            `batch_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `warnings` text NULL DEFAULT NULL,
            `date_warned` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `token_hash` (`token_hash`),
            KEY `printers_id` (`printers_id`, `date_sent`),
            KEY `date_answered` (`date_answered`, `date_alerted`),
            KEY `batch_id` (`batch_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // Vue « état de la collecte » : une ligne par imprimante (Collectview::rebuild), lue par le moteur natif.
        'glpi_plugin_printgestion_collectviews' => 'CREATE TABLE `glpi_plugin_printgestion_collectviews` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `state` varchar(20) NOT NULL DEFAULT \'no_inventory\',
            `last_inventory` timestamp NULL DEFAULT NULL,
            `last_discovery` timestamp NULL DEFAULT NULL,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_manual` tinyint NOT NULL DEFAULT 0,
            `date_compute` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `printers_id` (`printers_id`),
            KEY `entities_id` (`entities_id`),
            KEY `state` (`state`),
            KEY `agents_id` (`agents_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // Vue « sonde » : une ligne par agent (Agentview::rebuild), lue par le moteur natif.
        'glpi_plugin_printgestion_agentviews' => 'CREATE TABLE `glpi_plugin_printgestion_agentviews` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_probe` tinyint NOT NULL DEFAULT 0,
            `is_silent` tinyint NOT NULL DEFAULT 0,
            `compliance` varchar(20) NULL DEFAULT NULL,
            `target_version` varchar(20) NULL DEFAULT NULL,
            `version_status` varchar(20) NULL DEFAULT NULL,
            `printers_count` int NOT NULL DEFAULT 0,
            `update_declared` varchar(20) NULL DEFAULT NULL,
            `last_network_inventory` timestamp NULL DEFAULT NULL,
            `date_compute` timestamp NULL DEFAULT NULL,
            `probe_error` tinyint NOT NULL DEFAULT 0,
            `probe_error_label` varchar(255) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `agents_id` (`agents_id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_probe` (`is_probe`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // Relevés manuels : la trace de chaque saisie (les valeurs elles-mêmes sont dans les tables natives).
        'glpi_plugin_printgestion_manualreadings' => 'CREATE TABLE `glpi_plugin_printgestion_manualreadings` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `reading_date` date NULL DEFAULT NULL,
            `levels` text NULL DEFAULT NULL,
            `counters` text NULL DEFAULT NULL,
            `total_pages` int NULL DEFAULT NULL,
            `color_pages` int NULL DEFAULT NULL,
            `comment` text NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `superseded` tinyint NOT NULL DEFAULT 0,
            `superseded_date` timestamp NULL DEFAULT NULL,
            `source` varchar(10) NOT NULL DEFAULT \'technician\',
            `warnings` text NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `printers_id` (`printers_id`),
            KEY `reading_date` (`reading_date`),
            KEY `entities_id` (`entities_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // Ordre des cartes de l'accueil, une ligne par utilisateur qui les a rangées (créée à la première lecture).
        'glpi_plugin_printgestion_hubprefs' => 'CREATE TABLE `glpi_plugin_printgestion_hubprefs` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `card_order` text NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // 1.0.5 : clés des fichiers d'installation (empreintes seulement) et liens de téléchargement donnés aux clients.
        'glpi_plugin_printgestion_installkeys' => 'CREATE TABLE `glpi_plugin_printgestion_installkeys` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `key_hash` char(64) NOT NULL,
            `bundle` varchar(40) NOT NULL DEFAULT \'\',
            `key_usage` varchar(10) NOT NULL DEFAULT \'\',
            `platform` varchar(10) NOT NULL DEFAULT \'\',
            `installlinks_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `data` text NULL DEFAULT NULL,
            `computer` varchar(255) NULL DEFAULT NULL,
            `uses` int NOT NULL DEFAULT 0,
            `max_uses` int NOT NULL DEFAULT 1,
            `expires_at` bigint NOT NULL DEFAULT 0,
            `created_at` bigint NOT NULL DEFAULT 0,
            `date_served` timestamp NULL DEFAULT NULL,
            `date_used` timestamp NULL DEFAULT NULL,
            `date_cancel` timestamp NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `bundle` (`bundle`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `expires_at` (`expires_at`),
            KEY `installlinks_id` (`installlinks_id`),
            KEY `users_id` (`users_id`),
            UNIQUE KEY `key_hash` (`key_hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_installlinks' => 'CREATE TABLE `glpi_plugin_printgestion_installlinks` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `tag` varchar(100) NOT NULL DEFAULT \'\',
            `token_hash` char(64) NOT NULL,
            `email` varchar(255) NOT NULL DEFAULT \'\',
            `date_mail` timestamp NULL DEFAULT NULL,
            `mail_error` varchar(255) NULL DEFAULT NULL,
            `ips` text NULL DEFAULT NULL,
            `expires_at` bigint NOT NULL DEFAULT 0,
            `code_hash` char(64) NULL DEFAULT NULL,
            `code_expires` bigint NOT NULL DEFAULT 0,
            `code_tries` int NOT NULL DEFAULT 0,
            `code_last` bigint NOT NULL DEFAULT 0,
            `codes_sent` int NOT NULL DEFAULT 0,
            `unlock_hash` char(64) NULL DEFAULT NULL,
            `unlock_expires` bigint NOT NULL DEFAULT 0,
            `downloads` int NOT NULL DEFAULT 0,
            `date_download` timestamp NULL DEFAULT NULL,
            `date_installed` timestamp NULL DEFAULT NULL,
            `date_cancel` timestamp NULL DEFAULT NULL,
            `platform` varchar(10) NOT NULL DEFAULT \'\',
            `computer` varchar(255) NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `users_id_cancel` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `expires_at` (`expires_at`),
            KEY `is_recursive` (`is_recursive`),
            KEY `users_id` (`users_id`),
            KEY `users_id_cancel` (`users_id_cancel`),
            UNIQUE KEY `token_hash` (`token_hash`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // beta6 : préférences personnelles (Mes préférences → Print Gestion) : ce que l'utilisateur masque pour lui-même.
        'glpi_plugin_printgestion_userprefs' => 'CREATE TABLE `glpi_plugin_printgestion_userprefs` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `hide_alerts` tinyint NOT NULL DEFAULT 0,
            `hide_demandes` tinyint NOT NULL DEFAULT 0,
            `hide_ordertoday` tinyint NOT NULL DEFAULT 0,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // Version de GLPI Agent de chaque sonde et son dernier changement, pour vérifier qu'elle relève encore après
        // une mise à jour (Agentversion::track(), créée au premier calcul de la vue des sondes).
        'glpi_plugin_printgestion_agentversions' => 'CREATE TABLE `glpi_plugin_printgestion_agentversions` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `version` varchar(20) NULL DEFAULT NULL,
            `previous_version` varchar(20) NULL DEFAULT NULL,
            `date_change` timestamp NULL DEFAULT NULL,
            `inventory_before` timestamp NULL DEFAULT NULL,
            `date_confirmed` timestamp NULL DEFAULT NULL,
            `date_warned` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `agents_id` (`agents_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_billing' => 'CREATE TABLE `glpi_plugin_printgestion_billing` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `contracts_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `period_start` date NOT NULL,
            `period_end` date NOT NULL,
            `pages_nb` int NOT NULL DEFAULT 0,
            `pages_color` int NOT NULL DEFAULT 0,
            `rate_nb` decimal(10,6) NOT NULL DEFAULT 0.000000,
            `rate_color` decimal(10,6) NOT NULL DEFAULT 0.000000,
            `total_cost` decimal(10,2) NOT NULL DEFAULT 0.00,
            `generated_at` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `printers_id` (`printers_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_billing_view' => 'CREATE TABLE `glpi_plugin_printgestion_billing_view` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `view_mode` enum(\'printer\',\'client\') NOT NULL DEFAULT \'printer\',
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `printer_name` varchar(255) NULL DEFAULT NULL,
            `entity_name` varchar(255) NULL DEFAULT NULL,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `contract_name` varchar(255) NULL DEFAULT NULL,
            `printers_count` int NULL DEFAULT NULL,
            `pages_nb` int NOT NULL DEFAULT 0,
            `pages_color` int NOT NULL DEFAULT 0,
            `rate_nb` decimal(14,6) NOT NULL DEFAULT 0.000000,
            `rate_color` decimal(14,6) NOT NULL DEFAULT 0.000000,
            `contract_price` decimal(16,2) NOT NULL DEFAULT 0.00,
            `total_cost` decimal(16,2) NOT NULL DEFAULT 0.00,
            `period_start` date NULL DEFAULT NULL,
            `period_end` date NULL DEFAULT NULL,
            `date_compute` timestamp NULL DEFAULT NULL,
            `flags` varchar(255) NULL DEFAULT NULL,
            `flags_text` text NULL DEFAULT NULL,
            `last_reading` date NULL DEFAULT NULL,
            `contractfees_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `printers_id` (`printers_id`),
            KEY `users_id` (`users_id`),
            KEY `view_mode` (`view_mode`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_cartridge_history' => 'CREATE TABLE `glpi_plugin_printgestion_cartridge_history` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `cartridgeitems_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `cartridgetypes_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `toner_property` varchar(255) NULL DEFAULT NULL,
            `toner_color` enum(\'black\',\'cyan\',\'magenta\',\'yellow\',\'other\') NOT NULL DEFAULT \'black\',
            `level_at_install` int NULL DEFAULT NULL,
            `level_at_removal` int NULL DEFAULT NULL,
            `date_install` timestamp NULL DEFAULT NULL,
            `date_removal` timestamp NULL DEFAULT NULL,
            `pages_printed` int NULL DEFAULT NULL,
            `printer_counter_at_install` int NULL DEFAULT NULL,
            `printer_counter_at_removal` int NULL DEFAULT NULL,
            `is_detected` tinyint NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `idx_slot_install` (`printers_id`, `toner_property`, `is_detected`, `date_install`),
            KEY `is_recursive` (`is_recursive`),
            KEY `printers_id` (`printers_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_cartridge_snmp' => 'CREATE TABLE `glpi_plugin_printgestion_cartridge_snmp` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `cartridgeitems_id` int __KEY_SIGN__ NOT NULL,
            `snmp_property` varchar(255) NOT NULL,
            PRIMARY KEY (`id`),
            KEY `snmp_property` (`snmp_property`),
            UNIQUE KEY `uniq_binding` (`cartridgeitems_id`, `snmp_property`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // beta4 : capacité (pages) d'un consommable sur un modèle d'imprimante, importée du fichier fournisseur des
        // consommables compatibles ou corrigée à la main (is_manual : un nouvel import ne la remplace pas) ; sert
        // d'estimation tant qu'aucun cycle n'a été mesuré.
        'glpi_plugin_printgestion_cartridgecapacities' => 'CREATE TABLE `glpi_plugin_printgestion_cartridgecapacities` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `cartridgeitems_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `printermodels_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `pages` int NOT NULL DEFAULT 0,
            `is_manual` tinyint NOT NULL DEFAULT 0,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `cartridge_model` (`cartridgeitems_id`, `printermodels_id`),
            KEY `printermodels_id` (`printermodels_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_collectfrequencies' => 'CREATE TABLE `glpi_plugin_printgestion_collectfrequencies` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `frequency` varchar(10) NOT NULL DEFAULT \'daily\',
            `modifier` smallint unsigned NOT NULL DEFAULT 1,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            UNIQUE KEY `entities_id` (`entities_id`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_configs' => 'CREATE TABLE `glpi_plugin_printgestion_configs` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `group_planif` int __KEY_SIGN__ NULL DEFAULT NULL,
            `group_achat` int __KEY_SIGN__ NULL DEFAULT NULL,
            `group_commercial` int __KEY_SIGN__ NULL DEFAULT NULL,
            `mode_planif` enum(\'group\',\'emails\') NOT NULL DEFAULT \'group\',
            `mode_achat` enum(\'group\',\'emails\') NOT NULL DEFAULT \'group\',
            `mode_commercial` enum(\'group\',\'emails\') NOT NULL DEFAULT \'group\',
            `emails_planif` text NULL DEFAULT NULL,
            `emails_achat` text NULL DEFAULT NULL,
            `emails_commercial` text NULL DEFAULT NULL,
            `threshold_days` int NOT NULL DEFAULT 30,
            `threshold_level` int NOT NULL DEFAULT 15,
            `reminder_days` int NOT NULL DEFAULT 7,
            `reminder_recipients` enum(\'planif\',\'commercial\',\'both\') NOT NULL DEFAULT \'both\',
            `detection_delta` int NOT NULL DEFAULT 20,
            `gabarit_planif` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_planif_group` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_achat` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_commercial` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_rappel` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_courtoisie` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_suivi` int __KEY_SIGN__ NULL DEFAULT NULL,
            `wrong_printer_lookback_days` int NOT NULL DEFAULT 30,
            `default_pages_per_cartridge` int NOT NULL DEFAULT 5000,
            `enable_contrats` tinyint NOT NULL DEFAULT 1,
            `enable_toner` tinyint NOT NULL DEFAULT 1,
            `enable_cout` tinyint NOT NULL DEFAULT 1,
            `guard_days` int NOT NULL DEFAULT 5,
            `guard_bypass_level` int NOT NULL DEFAULT 10,
            `guard_ticket_days` int NOT NULL DEFAULT 10,
            `consumables_contracttypes` text NULL DEFAULT NULL,
            `gesconso_separator` varchar(20) NOT NULL DEFAULT \' # \',
            `gesconso_designation_max` int NOT NULL DEFAULT 69,
            `silent_days` int NOT NULL DEFAULT 3,
            `demande_reminder_days` int NOT NULL DEFAULT 2,
            `enable_deploiement` tinyint NOT NULL DEFAULT 1,
            `enable_sage` tinyint NOT NULL DEFAULT 1,
            `agent_version` varchar(20) NULL DEFAULT NULL,
            `agent_httpd_trust` varchar(255) NULL DEFAULT NULL,
            `agent_latest_version` varchar(20) NULL DEFAULT NULL,
            `agent_latest_source` varchar(10) NULL DEFAULT NULL,
            `agent_latest_checked` timestamp NULL DEFAULT NULL,
            `agent_update_default` tinyint NOT NULL DEFAULT 1,
            `agent_update_target` varchar(20) NULL DEFAULT NULL,
            `agent_probe_states_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `gls_client_id` varchar(255) NULL DEFAULT NULL,
            `gls_client_secret` varchar(255) NULL DEFAULT NULL,
            `gls_secret_date` timestamp NULL DEFAULT NULL,
            `mbe_username` varchar(255) NULL DEFAULT NULL,
            `mbe_passphrase` varchar(255) NULL DEFAULT NULL,
            `mbe_secret_date` timestamp NULL DEFAULT NULL,
            `enable_miseenservice` tinyint NOT NULL DEFAULT 1,
            `install_reminder` tinyint NOT NULL DEFAULT 1,
            `threshold_days_critical` int NOT NULL DEFAULT 7,
            `state_alerts` tinyint NOT NULL DEFAULT 1,
            `install_resets` tinyint NOT NULL DEFAULT 1,
            `suspect_no_auto` tinyint NOT NULL DEFAULT 1,
            `state_install_detect` tinyint NOT NULL DEFAULT 1,
            `default_color_pages_per_cartridge` int NOT NULL DEFAULT 0,
            `model_yield_min_cycles` int NOT NULL DEFAULT 2,
            `readings_stale_days` int NOT NULL DEFAULT 7,
            `early_install_alert` tinyint NOT NULL DEFAULT 1,
            `mute_guard` tinyint NOT NULL DEFAULT 1,
            `mute_auto_clear` tinyint NOT NULL DEFAULT 1,
            `resend_followups` tinyint NOT NULL DEFAULT 1,
            `courtesy_queued` tinyint NOT NULL DEFAULT 1,
            `delivery_date_tolerance_days` int NOT NULL DEFAULT 1,
            `orphan_slot_days` int NOT NULL DEFAULT 14,
            `public_tracking_max` int NOT NULL DEFAULT 150,
            `snooze_replaced_max_days` int NOT NULL DEFAULT 90,
            `companion_level` int NOT NULL DEFAULT 25,
            `group_technicien` int __KEY_SIGN__ NULL DEFAULT NULL,
            `mode_technicien` enum(\'group\',\'emails\') NOT NULL DEFAULT \'group\',
            `emails_technicien` text NULL DEFAULT NULL,
            `gabarit_transfert` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_compteurs` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_releve_client` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_releve_relance` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_lien_code` int __KEY_SIGN__ NULL DEFAULT NULL,
            `gabarit_lien` int __KEY_SIGN__ NULL DEFAULT NULL,
            `enable_clientreading` tinyint NOT NULL DEFAULT 0,
            `clientreading_days` int NOT NULL DEFAULT 30,
            `clientreading_alert_days` int NOT NULL DEFAULT 7,
            `auto_raccordement` tinyint NOT NULL DEFAULT 1,
            `autoticket_settings` text NULL DEFAULT NULL,
            `enable_prioalerts` tinyint NOT NULL DEFAULT 1,
            `enable_ordertoday` tinyint NOT NULL DEFAULT 1,
            `printer_block_hours` int NOT NULL DEFAULT 4,
            `printer_jam_hours` int NOT NULL DEFAULT 24,
            `billing_skip_partial` tinyint NOT NULL DEFAULT 1,
            `billing_reset_segments` tinyint NOT NULL DEFAULT 1,
            `billing_jump_factor` int NOT NULL DEFAULT 5,
            `billing_jump_min_pages` int NOT NULL DEFAULT 1000,
            `billing_require_color` tinyint NOT NULL DEFAULT 1,
            `billing_split_entity` tinyint NOT NULL DEFAULT 1,
            `billing_prorate_price` tinyint NOT NULL DEFAULT 1,
            `billing_show_unread` tinyint NOT NULL DEFAULT 1,
            `billing_catchup_max` int NOT NULL DEFAULT 12,
            `clientreading_day` int NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_contractrates' => 'CREATE TABLE `glpi_plugin_printgestion_contractrates` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `type_cout` enum(\'nb\',\'color\',\'both\') NOT NULL DEFAULT \'both\',
            `rate` decimal(10,6) NOT NULL DEFAULT 0.000000,
            `actif` tinyint NOT NULL DEFAULT 1,
            `date_creation` timestamp NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `date_start` date NULL DEFAULT NULL,
            `date_end` date NULL DEFAULT NULL,
            `closed_by` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `contracts_id` (`contracts_id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // 1.0.8 : forfaits mensuels d'un contrat ; version_of : le forfait dont la ligne est un changement de montant (0 : le forfait).
        'glpi_plugin_printgestion_contractfees' => 'CREATE TABLE `glpi_plugin_printgestion_contractfees` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `version_of` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `name` varchar(255) NOT NULL DEFAULT \'\',
            `amount` decimal(10,2) NOT NULL DEFAULT 0.00,
            `date_start` date NOT NULL,
            `date_end` date NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `contracts_id` (`contracts_id`),
            KEY `version_of` (`version_of`),
            KEY `users_id` (`users_id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_demandelines' => 'CREATE TABLE `glpi_plugin_printgestion_demandelines` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `plugin_printgestion_demandes_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `toner_property` varchar(255) NOT NULL DEFAULT \'\',
            `cartridgeitems_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `quantity` int NOT NULL DEFAULT 1,
            `unit_price` decimal(20,4) NULL DEFAULT NULL,
            `is_under_contract` tinyint NOT NULL DEFAULT 0,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `level_at_proposal` int NULL DEFAULT NULL,
            `estimated_days` int NULL DEFAULT NULL,
            `statut` enum(\'proposed\',\'validated\',\'exported\',\'shipped\',\'delivered\',\'installed\',\'cancelled\') NOT NULL DEFAULT \'proposed\',
            `expeditions_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `active_lock` tinyint GENERATED ALWAYS AS (if(`statut` in (\'proposed\',\'validated\'),1,NULL)) STORED,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `locations_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_reproposable` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `cartridgeitems_id` (`cartridgeitems_id`),
            KEY `contracts_id` (`contracts_id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `expeditions_id` (`expeditions_id`),
            KEY `idx_slot_statut` (`printers_id`, `toner_property`, `statut`),
            KEY `is_recursive` (`is_recursive`),
            KEY `plugin_printgestion_demandes_id` (`plugin_printgestion_demandes_id`),
            KEY `statut` (`statut`),
            UNIQUE KEY `uniq_active_slot` (`printers_id`, `toner_property`, `active_lock`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_demandes' => 'CREATE TABLE `glpi_plugin_printgestion_demandes` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `name` varchar(255) NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `locations_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `statut` enum(\'proposed\',\'validated\',\'exported\',\'shipped\',\'delivered\',\'installed\',\'cancelled\') NOT NULL DEFAULT \'proposed\',
            `delivery_mode` enum(\'direct\',\'technician\') NOT NULL DEFAULT \'direct\',
            `contact` varchar(255) NULL DEFAULT NULL,
            `delivery_comment` text NULL DEFAULT NULL,
            `users_id_validate` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_validate` timestamp NULL DEFAULT NULL,
            `users_id_cancel` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_cancel` timestamp NULL DEFAULT NULL,
            `cancel_reason` text NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `proposal_lock` tinyint GENERATED ALWAYS AS (if(`statut` = \'proposed\',1,NULL)) STORED,
            `date_last_reminder` timestamp NULL DEFAULT NULL,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `locations_id` (`locations_id`),
            KEY `statut` (`statut`),
            UNIQUE KEY `uniq_open_proposal` (`entities_id`, `locations_id`, `proposal_lock`),
            KEY `users_id_cancel` (`users_id_cancel`),
            KEY `users_id_validate` (`users_id_validate`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_expedition_bls' => 'CREATE TABLE `glpi_plugin_printgestion_expedition_bls` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `expeditions_id` int __KEY_SIGN__ NOT NULL,
            `bl_surveys_id` int __KEY_SIGN__ NOT NULL,
            `date_creation` timestamp NOT NULL DEFAULT current_timestamp(),
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `bl_surveys_id` (`bl_surveys_id`),
            KEY `entities_id` (`entities_id`),
            KEY `expeditions_id` (`expeditions_id`),
            KEY `is_recursive` (`is_recursive`),
            UNIQUE KEY `uniq_exp_bl` (`expeditions_id`, `bl_surveys_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_expeditions' => 'CREATE TABLE `glpi_plugin_printgestion_expeditions` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `toner_property` varchar(255) NULL DEFAULT NULL,
            `toner_color` enum(\'black\',\'cyan\',\'magenta\',\'yellow\',\'other\') NULL DEFAULT NULL,
            `statut` enum(\'pending\',\'shipped\',\'transit\',\'delivered\',\'installed\',\'cancelled\') NOT NULL DEFAULT \'pending\',
            `transport_number` varchar(255) NULL DEFAULT NULL,
            `transport_carrier` enum(\'ups\',\'gls\',\'chronopost\',\'other\') NULL DEFAULT NULL,
            `bl_surveys_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `users_id_tech` int __KEY_SIGN__ NULL DEFAULT NULL,
            `users_id_planif` int __KEY_SIGN__ NULL DEFAULT NULL,
            `level_at_alert` int NULL DEFAULT NULL,
            `estimated_days` int NULL DEFAULT NULL,
            `date_alert` timestamp NULL DEFAULT NULL,
            `date_shipped` timestamp NULL DEFAULT NULL,
            `date_delivered` timestamp NULL DEFAULT NULL,
            `date_installed` timestamp NULL DEFAULT NULL,
            `notes` text NULL DEFAULT NULL,
            `group_id` varchar(36) NULL DEFAULT NULL,
            `active_lock` tinyint GENERATED ALWAYS AS (if(`statut` in (\'installed\',\'cancelled\'),NULL,1)) STORED,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `tracking_key` varchar(32) NULL DEFAULT NULL,
            `tracking_suffix` varchar(8) NULL DEFAULT NULL,
            `tracking_status` varchar(32) NULL DEFAULT NULL,
            `tracking_label` varchar(255) NULL DEFAULT NULL,
            `tracking_event_datetime` varchar(40) NULL DEFAULT NULL,
            `tracking_event_place` varchar(255) NULL DEFAULT NULL,
            `tracking_checked_at` timestamp NULL DEFAULT NULL,
            `tracking_failures` int NOT NULL DEFAULT 0,
            `tracking_state` varchar(16) NOT NULL DEFAULT \'\',
            `tracking_parcels` text NULL DEFAULT NULL,
            `tracking_warning` varchar(255) NULL DEFAULT NULL,
            `public_checked_at` timestamp NULL DEFAULT NULL,
            `public_misses` int NOT NULL DEFAULT 0,
            `public_next_at` timestamp NULL DEFAULT NULL,
            `slot_missing_since` timestamp NULL DEFAULT NULL,
            `mbe_master_tracking` varchar(32) NULL DEFAULT NULL,
            `locations_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `bl_surveys_id` (`bl_surveys_id`),
            KEY `entities_id` (`entities_id`),
            KEY `group_id` (`group_id`),
            KEY `idx_slot_statut` (`printers_id`, `toner_property`, `statut`),
            KEY `is_recursive` (`is_recursive`),
            KEY `printers_id` (`printers_id`),
            KEY `statut_date_shipped` (`statut`, `date_shipped`),
            UNIQUE KEY `uniq_active_slot` (`printers_id`, `toner_property`, `active_lock`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_historical_yields' => 'CREATE TABLE `glpi_plugin_printgestion_historical_yields` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL,
            `property_name` varchar(255) NOT NULL,
            `yield_per_percent` decimal(10,2) NOT NULL DEFAULT 0.00,
            `cycle_pages` int NOT NULL DEFAULT 0,
            `cycle_start_date` timestamp NULL DEFAULT NULL,
            `cycle_end_date` timestamp NULL DEFAULT NULL,
            `counter` varchar(10) NULL DEFAULT NULL,
            `date_creation` timestamp NOT NULL DEFAULT current_timestamp(),
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `lookup` (`printers_id`, `property_name`, `date_creation`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_printer_thresholds' => 'CREATE TABLE `glpi_plugin_printgestion_printer_thresholds` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL,
            `threshold_level` int NULL DEFAULT NULL,
            `threshold_days` int NULL DEFAULT NULL,
            `pages_per_cartridge` int NULL DEFAULT NULL,
            `threshold_days_critical` int NULL DEFAULT NULL,
            `date_mod` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            UNIQUE KEY `printers_id` (`printers_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_priority_mutes' => 'CREATE TABLE `glpi_plugin_printgestion_priority_mutes` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `kind` varchar(32) NOT NULL DEFAULT \'\',
            `expeditions_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `mute_until` timestamp NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `toner_status` varchar(10) NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_alert` (`kind`, `expeditions_id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `mute_until` (`mute_until`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_printerrates' => 'CREATE TABLE `glpi_plugin_printgestion_printerrates` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `rate_nb` decimal(10,6) NULL DEFAULT NULL,
            `rate_color` decimal(10,6) NULL DEFAULT NULL,
            `contract_price` decimal(10,2) NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `date_start` date NULL DEFAULT NULL,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            UNIQUE KEY `printers_id` (`printers_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // Tarifs propres d'une imprimante qui ne sont plus en vigueur : du … au …, pour refacturer une période passée
        // aux tarifs de l'époque (le tarif en vigueur reste dans printerrates).
        'glpi_plugin_printgestion_printerratehistories' => 'CREATE TABLE `glpi_plugin_printgestion_printerratehistories` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `rate_nb` decimal(10,6) NULL DEFAULT NULL,
            `rate_color` decimal(10,6) NULL DEFAULT NULL,
            `contract_price` decimal(10,2) NULL DEFAULT NULL,
            `date_start` date NULL DEFAULT NULL,
            `date_end` date NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `printers_id` (`printers_id`, `date_start`),
            KEY `entities_id` (`entities_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_purchaseorders' => 'CREATE TABLE `glpi_plugin_printgestion_purchaseorders` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `group_id` char(36) NOT NULL,
            `source` varchar(10) NOT NULL,
            `documents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `nb_lines` int NOT NULL DEFAULT 0,
            `mail_rows` longtext NOT NULL,
            `status` varchar(10) NOT NULL DEFAULT \'pending\',
            `attempts` int NOT NULL DEFAULT 0,
            `last_error` text NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_last_attempt` timestamp NULL DEFAULT NULL,
            `date_sent` timestamp NULL DEFAULT NULL,
            `date_notified` timestamp NULL DEFAULT NULL,
            `send_planif` tinyint NOT NULL DEFAULT 0,
            `send_courtesy` tinyint NOT NULL DEFAULT 0,
            `followups_sent` timestamp NULL DEFAULT NULL,
            `courtesy_done` text NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `date_creation` (`date_creation`),
            KEY `documents_id` (`documents_id`),
            UNIQUE KEY `group_id` (`group_id`),
            KEY `status` (`status`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_raccordementips' => 'CREATE TABLE `glpi_plugin_printgestion_raccordementips` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `plugin_printgestion_raccordements_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `ip` varchar(15) NOT NULL DEFAULT \'\',
            `ip_num` int unsigned NOT NULL DEFAULT 0,
            `locations_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `comment` text NULL DEFAULT NULL,
            `contracts_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `result` enum(\'pending\',\'waiting_discovery\',\'waiting_inventory\',\'found\',\'no_levels\',\'no_snmp\',\'not_printer\',\'wrong_entity\') NOT NULL DEFAULT \'pending\',
            `itemtype` varchar(100) NULL DEFAULT NULL,
            `items_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `items_entities_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `date_check` timestamp NULL DEFAULT NULL,
            `applied_items_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_applied` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `contracts_id` (`contracts_id`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `locations_id` (`locations_id`),
            KEY `result` (`result`),
            UNIQUE KEY `uniq_ip` (`plugin_printgestion_raccordements_id`, `ip_num`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_raccordementlogs' => 'CREATE TABLE `glpi_plugin_printgestion_raccordementlogs` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `plugin_printgestion_raccordements_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date` timestamp NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `step` tinyint NOT NULL DEFAULT 0,
            `level` enum(\'info\',\'success\',\'warning\',\'error\') NOT NULL DEFAULT \'info\',
            `message` text NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `raccordement_date` (`plugin_printgestion_raccordements_id`, `date`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_raccordements' => 'CREATE TABLE `glpi_plugin_printgestion_raccordements` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `status` enum(\'open\',\'configured\',\'triggered\',\'closed\',\'abandoned\') NOT NULL DEFAULT \'open\',
            `snmpcredentials_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `ipranges` text NULL DEFAULT NULL,
            `discovery_tasks` text NULL DEFAULT NULL,
            `inventory_tasks` text NULL DEFAULT NULL,
            `created_items` text NULL DEFAULT NULL,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `date_configured` timestamp NULL DEFAULT NULL,
            `date_triggered` timestamp NULL DEFAULT NULL,
            `date_inventory_prepared` timestamp NULL DEFAULT NULL,
            `date_verified` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `agents_id` (`agents_id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `status` (`status`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_sagearticles' => 'CREATE TABLE `glpi_plugin_printgestion_sagearticles` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `ref` varchar(255) NOT NULL DEFAULT \'\',
            `label` varchar(255) NULL DEFAULT NULL,
            `is_in_last_import` tinyint NOT NULL DEFAULT 1,
            `date_import` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `is_in_last_import` (`is_in_last_import`),
            UNIQUE KEY `ref` (`ref`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_sagedeliveries' => 'CREATE TABLE `glpi_plugin_printgestion_sagedeliveries` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `client_code` varchar(255) NOT NULL DEFAULT \'\',
            `address_key` varchar(255) NOT NULL DEFAULT \'\',
            `label` varchar(255) NOT NULL DEFAULT \'\',
            `address` text NULL DEFAULT NULL,
            `postcode` varchar(255) NULL DEFAULT NULL,
            `town` varchar(255) NULL DEFAULT NULL,
            `is_in_last_import` tinyint NOT NULL DEFAULT 1,
            `date_import` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `address_key` (`address_key`),
            UNIQUE KEY `client_address` (`client_code`, `address_key`),
            KEY `is_in_last_import` (`is_in_last_import`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_sageimports' => 'CREATE TABLE `glpi_plugin_printgestion_sageimports` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `type` enum(\'clients\',\'deliveries\',\'articles\',\'compat\') NOT NULL,
            `filename` varchar(255) NOT NULL DEFAULT \'\',
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `nb_created` int NOT NULL DEFAULT 0,
            `nb_updated` int NOT NULL DEFAULT 0,
            `nb_unchanged` int NOT NULL DEFAULT 0,
            `nb_absent` int NOT NULL DEFAULT 0,
            `nb_linked` int NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `date_creation` (`date_creation`),
            KEY `type` (`type`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_snmp_mapping' => 'CREATE TABLE `glpi_plugin_printgestion_snmp_mapping` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `snmp_property` varchar(255) NOT NULL,
            `cartridgeitemtypes_id` int __KEY_SIGN__ NULL DEFAULT NULL,
            `toner_color` enum(\'black\',\'cyan\',\'magenta\',\'yellow\',\'other\') NOT NULL DEFAULT \'black\',
            `manufacturer` varchar(255) NULL DEFAULT NULL COMMENT \'legacy, non utilisé\',
            `cartridge_type` varchar(100) NULL DEFAULT NULL COMMENT \'legacy, non utilisé\',
            PRIMARY KEY (`id`),
            KEY `cartridgeitemtypes_id` (`cartridgeitemtypes_id`),
            UNIQUE KEY `uniq_snmp_property` (`snmp_property`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_snmprules' => 'CREATE TABLE `glpi_plugin_printgestion_snmprules` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `manufacturers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `property_pattern` varchar(255) NOT NULL DEFAULT \'\',
            `action` enum(\'ignore\',\'invert\') NOT NULL DEFAULT \'ignore\',
            `comment` varchar(255) NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `manufacturers_id` (`manufacturers_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_toner_overrides' => 'CREATE TABLE `glpi_plugin_printgestion_toner_overrides` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `toner_property` varchar(255) NOT NULL DEFAULT \'\',
            `level_suspect` tinyint NOT NULL DEFAULT 0,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_mod` timestamp NULL DEFAULT NULL,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            UNIQUE KEY `printer_toner` (`printers_id`, `toner_property`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // 1.0.3 : sondes qui parlent à GLPI (clé, mise à jour, relevé), erreurs et alertes des imprimantes, consommables
        // que l'agent ne range pas.
        'glpi_plugin_printgestion_probekeys' => 'CREATE TABLE `glpi_plugin_printgestion_probekeys` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `computer` varchar(255) NOT NULL DEFAULT \'\',
            `platform` varchar(10) NOT NULL DEFAULT \'\',
            `asset` varchar(20) NOT NULL DEFAULT \'\',
            `key_hash` char(64) NOT NULL,
            `auto_update` tinyint NOT NULL DEFAULT 1,
            `update_now` tinyint NOT NULL DEFAULT 0,
            `sonde_version` int NOT NULL DEFAULT 0,
            `agent_version` varchar(20) NULL DEFAULT NULL,
            `last_contact` timestamp NULL DEFAULT NULL,
            `last_ip` varchar(45) NULL DEFAULT NULL,
            `check_date` timestamp NULL DEFAULT NULL,
            `update_state` varchar(20) NULL DEFAULT NULL,
            `update_message` varchar(255) NULL DEFAULT NULL,
            `update_from` varchar(20) NULL DEFAULT NULL,
            `update_to` varchar(20) NULL DEFAULT NULL,
            `update_date` timestamp NULL DEFAULT NULL,
            `status_date` timestamp NULL DEFAULT NULL,
            `status_printers` int NOT NULL DEFAULT 0,
            `status_read` int NOT NULL DEFAULT 0,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `status_asked` timestamp NULL DEFAULT NULL,
            `sonde_sha` char(64) NULL DEFAULT NULL,
            `sonde_due_sha` char(64) NULL DEFAULT NULL,
            `sonde_old_since` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `key_hash` (`key_hash`),
            KEY `agents_id` (`agents_id`),
            KEY `computer` (`computer`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `last_contact` (`last_contact`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_printerevents' => 'CREATE TABLE `glpi_plugin_printgestion_printerevents` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `signature` varchar(64) NOT NULL DEFAULT \'\',
            `source` varchar(10) NOT NULL DEFAULT \'\',
            `category` varchar(20) NOT NULL DEFAULT \'\',
            `code` int NOT NULL DEFAULT 0,
            `alert_group` int NULL DEFAULT NULL,
            `severity` int NULL DEFAULT NULL,
            `training` int NULL DEFAULT NULL,
            `location` int NULL DEFAULT NULL,
            `label` varchar(255) NOT NULL DEFAULT \'\',
            `description` varchar(255) NULL DEFAULT NULL,
            `console` varchar(255) NULL DEFAULT NULL,
            `date_begin` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `date_seen` timestamp NULL DEFAULT NULL,
            `date_alert` timestamp NULL DEFAULT NULL,
            `open_lock` tinyint GENERATED ALWAYS AS (if(`date_end` is null,1,NULL)) STORED,
            `date_solved` timestamp NULL DEFAULT NULL,
            `users_id_solved` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `agents_id` (`agents_id`),
            KEY `category` (`category`),
            KEY `date_end` (`date_end`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `printer_begin` (`printers_id`, `date_begin`),
            UNIQUE KEY `uniq_open_event` (`printers_id`, `signature`, `open_lock`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_printerstates' => 'CREATE TABLE `glpi_plugin_printgestion_printerstates` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_reading` timestamp NULL DEFAULT NULL,
            `date_answer` timestamp NULL DEFAULT NULL,
            `answered` tinyint NOT NULL DEFAULT 0,
            `error` varchar(255) NULL DEFAULT NULL,
            `hr_printer` int NULL DEFAULT NULL,
            `hr_device` int NULL DEFAULT NULL,
            `hr_errors` varchar(16) NULL DEFAULT NULL,
            `console` varchar(500) NULL DEFAULT NULL,
            `supplies_hash` varchar(40) NULL DEFAULT NULL,
            `service_since` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `printers_id` (`printers_id`),
            KEY `agents_id` (`agents_id`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_cartridgefills' => 'CREATE TABLE `glpi_plugin_printgestion_cartridgefills` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `printers_cartridgeinfos_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `property` varchar(255) NOT NULL DEFAULT \'\',
            `description` varchar(255) NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `printers_cartridgeinfos_id` (`printers_cartridgeinfos_id`),
            UNIQUE KEY `printer_property` (`printers_id`, `property`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        // 1.0.3 : erreurs des sondes (PC, script, lanceur, mise à jour, relevé, veilleurs de GLPI) — jamais celles des
        // imprimantes — et imprimantes que les sondes ne doivent plus remonter (règle d'import native par imprimante).
        'glpi_plugin_printgestion_probeevents' => 'CREATE TABLE `glpi_plugin_printgestion_probeevents` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `probekeys_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `computer` varchar(255) NOT NULL DEFAULT \'\',
            `source` varchar(20) NOT NULL DEFAULT \'\',
            `code` varchar(40) NOT NULL DEFAULT \'\',
            `message` varchar(255) NOT NULL DEFAULT \'\',
            `details` text NULL DEFAULT NULL,
            `occurrences` int NOT NULL DEFAULT 1,
            `date_begin` timestamp NULL DEFAULT NULL,
            `date_last` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `agents_open` (`agents_id`, `date_end`),
            KEY `computer` (`entities_id`, `computer`),
            KEY `date_creation` (`date_creation`),
            KEY `date_end` (`date_end`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `probekeys_id` (`probekeys_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_tagrenames' => 'CREATE TABLE `glpi_plugin_printgestion_tagrenames` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `old_tag` varchar(255) NOT NULL DEFAULT \'\',
            `new_tag` varchar(255) NOT NULL DEFAULT \'\',
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_end` timestamp NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `agents_id` (`agents_id`),
            KEY `old_tag` (`old_tag`),
            KEY `users_id` (`users_id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_printerexclusions' => 'CREATE TABLE `glpi_plugin_printgestion_printerexclusions` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `name` varchar(255) NOT NULL DEFAULT \'\',
            `serial` varchar(255) NOT NULL DEFAULT \'\',
            `mac` varchar(255) NOT NULL DEFAULT \'\',
            `rules_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `printers_id` (`printers_id`),
            KEY `date_creation` (`date_creation`),
            KEY `date_mod` (`date_mod`),
            KEY `entities_id` (`entities_id`),
            KEY `is_recursive` (`is_recursive`),
            KEY `rules_id` (`rules_id`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_errorfrequencies' => 'CREATE TABLE `glpi_plugin_printgestion_errorfrequencies` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `hours` smallint unsigned NOT NULL DEFAULT 1,
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `entities_id` (`entities_id`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_probecommands' => 'CREATE TABLE `glpi_plugin_printgestion_probecommands` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            `probekeys_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `agents_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `command` varchar(20) NOT NULL DEFAULT \'\',
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `status` varchar(10) NOT NULL DEFAULT \'pending\',
            `users_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `output` mediumtext NULL DEFAULT NULL,
            `error` varchar(255) NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_sent` timestamp NULL DEFAULT NULL,
            `date_done` timestamp NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `agents_id` (`agents_id`),
            KEY `date_creation` (`date_creation`),
            KEY `entities_id` (`entities_id`),
            KEY `printers_id` (`printers_id`),
            KEY `probekeys_status` (`probekeys_id`, `status`),
            KEY `users_id` (`users_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_autotickets' => 'CREATE TABLE `glpi_plugin_printgestion_autotickets` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `subject` varchar(60) NOT NULL DEFAULT \'\',
            `itemtype` varchar(100) NOT NULL DEFAULT \'\',
            `items_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `tickets_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `problems` text NULL DEFAULT NULL,
            `date_creation` timestamp NULL DEFAULT NULL,
            `date_end` timestamp NULL DEFAULT NULL,
            `end_action` varchar(20) NULL DEFAULT NULL,
            `date_mod` timestamp NULL DEFAULT NULL,
            `open_lock` tinyint GENERATED ALWAYS AS (if(`date_end` is null,1,NULL)) STORED,
            PRIMARY KEY (`id`),
            KEY `date_end` (`date_end`),
            KEY `entities_id` (`entities_id`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `tickets_id` (`tickets_id`),
            UNIQUE KEY `uniq_open_subject` (`subject`, `open_lock`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
        'glpi_plugin_printgestion_toner_readings' => 'CREATE TABLE `glpi_plugin_printgestion_toner_readings` (
            `id` int __KEY_SIGN__ NOT NULL AUTO_INCREMENT,
            `printers_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `property_name` varchar(255) NOT NULL,
            `level_percent` int NOT NULL DEFAULT 0,
            `reading_date` timestamp NOT NULL DEFAULT current_timestamp(),
            `total_pages` int NOT NULL DEFAULT 0,
            `bw_pages` int NOT NULL DEFAULT 0,
            `color_pages` int NOT NULL DEFAULT 0,
            `is_suspect` tinyint NOT NULL DEFAULT 0,
            `source` varchar(10) NOT NULL DEFAULT \'snmp\',
            `entities_id` int __KEY_SIGN__ NOT NULL DEFAULT 0,
            `is_recursive` tinyint NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            KEY `idx_lookup` (`printers_id`, `property_name`, `reading_date`),
            KEY `is_recursive` (`is_recursive`),
            KEY `printers_id` (`printers_id`),
            KEY `reading_date` (`reading_date`),
            UNIQUE KEY `uniq_daily` (`printers_id`, `property_name`, `reading_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=__CHARSET__ COLLATE=__COLLATION__ ROW_FORMAT=DYNAMIC',
    ];

    /** Lignes de référence posées à l'installation (les identifiants de gabarits sont remplis ensuite par hook.php). */
    const SEEDS = [
        'glpi_plugin_printgestion_configs' => [
            ['agent_httpd_trust' => null, 'agent_latest_checked' => null, 'agent_latest_source' => null, 'agent_latest_version' => null, 'agent_probe_states_id' => '0', 'agent_update_default' => '1', 'agent_update_target' => null, 'agent_version' => null, 'consumables_contracttypes' => null, 'default_pages_per_cartridge' => '5000', 'demande_reminder_days' => '2', 'detection_delta' => '20', 'emails_achat' => null, 'emails_commercial' => null, 'emails_planif' => null, 'enable_contrats' => '1', 'enable_cout' => '1', 'enable_deploiement' => '1', 'enable_sage' => '1', 'enable_toner' => '1', 'gabarit_achat' => null, 'gabarit_commercial' => null, 'gabarit_courtoisie' => null, 'gabarit_planif' => null, 'gabarit_planif_group' => null, 'gabarit_rappel' => null, 'gesconso_designation_max' => '69', 'gesconso_separator' => ' # ', 'gls_client_id' => null, 'gls_client_secret' => null, 'gls_secret_date' => null, 'group_achat' => null, 'group_commercial' => null, 'group_planif' => null, 'guard_bypass_level' => '10', 'guard_days' => '5', 'guard_ticket_days' => '10', 'id' => '1', 'mbe_passphrase' => null, 'mbe_secret_date' => null, 'mbe_username' => null, 'mode_achat' => 'group', 'mode_commercial' => 'group', 'mode_planif' => 'group', 'printer_block_hours' => '4', 'reminder_days' => '7', 'reminder_recipients' => 'both', 'silent_days' => '3', 'threshold_days' => '30', 'threshold_level' => '15', 'wrong_printer_lookback_days' => '30'],
        ],
        'glpi_plugin_printgestion_snmp_mapping' => [
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '1', 'manufacturer' => null, 'snmp_property' => 'tonerblack', 'toner_color' => 'black'],
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '2', 'manufacturer' => null, 'snmp_property' => 'tonercyan', 'toner_color' => 'cyan'],
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '3', 'manufacturer' => null, 'snmp_property' => 'tonermagenta', 'toner_color' => 'magenta'],
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '4', 'manufacturer' => null, 'snmp_property' => 'toneryellow', 'toner_color' => 'yellow'],
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '5', 'manufacturer' => null, 'snmp_property' => 'fuserkit', 'toner_color' => 'other'],
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '6', 'manufacturer' => null, 'snmp_property' => 'transferkit', 'toner_color' => 'other'],
            ['cartridge_type' => null, 'cartridgeitemtypes_id' => null, 'id' => '7', 'manufacturer' => null, 'snmp_property' => 'maintenancekit', 'toner_color' => 'other'],
        ],
    ];

    /** Version de schéma enregistrée en base, null si aucune. */
    public static function getInstalledVersion(): ?string {
        $value = Config::getConfigurationValue(self::CONFIG_CONTEXT, self::CONFIG_KEY);
        return ($value === null || $value === '') ? null : (string) $value;
    }

    /**
     * Pourquoi l'installation ne peut pas avoir lieu : une base qui porte une autre version du plugin, ou une
     * installation antérieure au versionnement. Chaîne vide quand la base est vierge du plugin, ou déjà en 1.0.0
     * (réinstallation à l'identique, sans effet).
     */
    public static function refusal(): string {
        global $DB;

        $installed = self::getInstalledVersion();
        if ($installed !== null && $installed !== self::VERSION) {
            return sprintf(
                __('Print Gestion %1$s s\'installe sur une base vierge du plugin ; cette base porte la version %2$s. Désinstallez d\'abord le plugin (Configuration → Plugins → Désinstaller), puis installez-le.', 'printgestion'),
                self::VERSION,
                $installed
            );
        }
        if ($installed === null && $DB->tableExists('glpi_plugin_printgestion_configs')) {
            return sprintf(
                __('Print Gestion %s s\'installe sur une base vierge du plugin ; cette base porte une installation antérieure sans numéro de version. Désinstallez d\'abord le plugin (Configuration → Plugins → Désinstaller), puis installez-le.', 'printgestion'),
                self::VERSION
            );
        }
        return '';
    }

    /** Crée les tables absentes, pose les lignes de référence, enregistre la version. Sans effet sur une base déjà en 1.0.0. */
    public static function install(): void {
        global $DB;

        $replacements = [
            '__CHARSET__'   => DBConnection::getDefaultCharset(),
            '__COLLATION__' => DBConnection::getDefaultCollation(),
            '__KEY_SIGN__'  => DBConnection::getDefaultPrimaryKeySignOption(),
        ];
        foreach (self::TABLES as $table => $sql) {
            if ($DB->tableExists($table)) {
                continue;
            }
            if ($DB->doQuery(strtr($sql, $replacements)) === false) {
                throw new RuntimeException(sprintf('Print Gestion : création de la table %s en échec : %s', $table, $DB->error()));
            }
        }
        foreach (self::SEEDS as $table => $rows) {
            if (countElementsInTable($table) > 0) {
                continue;
            }
            foreach ($rows as $row) {
                $DB->insert($table, $row);
            }
        }
        Config::setConfigurationValues(self::CONFIG_CONTEXT, [self::CONFIG_KEY => self::VERSION]);
    }

    /**
     * Crée une table du plugin si elle manque : une vue ajoutée après l'installation existe dès qu'on en a besoin,
     * sans attendre un passage par « Mettre à jour » dans la liste des plugins.
     */
    public static function createIfMissing(string $table): void {
        global $DB;

        if (!isset(self::TABLES[$table]) || $DB->tableExists($table)) {
            return;
        }
        $replacements = [
            '__CHARSET__'   => DBConnection::getDefaultCharset(),
            '__COLLATION__' => DBConnection::getDefaultCollation(),
            '__KEY_SIGN__'  => DBConnection::getDefaultPrimaryKeySignOption(),
        ];
        if ($DB->doQuery(strtr(self::TABLES[$table], $replacements)) === false) {
            throw new RuntimeException(sprintf('Print Gestion : création de la table %s en échec : %s', $table, $DB->error()));
        }
    }

    /** Ajoute une colonne à une table du plugin si elle manque (vue enrichie après sa création). */
    public static function ensureColumn(string $table, string $column, string $definition): void {
        global $DB;

        if (!$DB->tableExists($table) || $DB->fieldExists($table, $column, false)) {
            return;
        }
        if ($DB->doQuery('ALTER TABLE ' . $DB::quoteName($table) . ' ADD COLUMN ' . $DB::quoteName($column) . ' ' . $definition) === false) {
            throw new RuntimeException(sprintf('Print Gestion : ajout de la colonne %s.%s en échec : %s', $table, $column, $DB->error()));
        }
    }

    /**
     * Redéfinit une colonne énumérée qui ne connaît pas encore une valeur (type d'import ajouté après l'installation) :
     * $definition est la définition complète, valeurs existantes comprises. Sans effet si la valeur y est déjà.
     */
    public static function ensureEnumValue(string $table, string $column, string $value, string $definition): void {
        global $DB;

        if (!$DB->tableExists($table) || !$DB->fieldExists($table, $column, false)) {
            return;
        }
        $type = (string) ($DB->listFields($table, false)[$column]['Type'] ?? '');
        if (str_contains($type, "'" . $value . "'")) {
            return;
        }
        if ($DB->doQuery('ALTER TABLE ' . $DB::quoteName($table) . ' MODIFY COLUMN ' . $DB::quoteName($column) . ' ' . $definition) === false) {
            throw new RuntimeException(sprintf('Print Gestion : valeur « %s » non ajoutée à la colonne %s.%s : %s', $value, $table, $column, $DB->error()));
        }
    }

    /**
     * 1.0.3 (suite) : tables arrivées après la première publication de ce numéro. Chacune est aussi dans TABLES
     * (installation neuve) ; sur une base déjà en 1.0.3, ensureLate() la crée à la première requête : ni « Mettre à
     * jour » ni réinstallation forcée.
     */
    const LATE_TABLES = [
        // Sondes : erreurs, imprimantes exclues.
        'glpi_plugin_printgestion_probeevents',
        'glpi_plugin_printgestion_printerexclusions',

        // — sondes, commandes à distance, tickets automatiques —
        'glpi_plugin_printgestion_errorfrequencies',
        'glpi_plugin_printgestion_probecommands',
        'glpi_plugin_printgestion_autotickets',
        // 1.0.5 : TAG d'une entité changé, à porter aux sondes.
        'glpi_plugin_printgestion_tagrenames',

        // — toner → livraison —

        // — facturation —
        'glpi_plugin_printgestion_printerratehistories',
        // 1.0.8 : forfaits mensuels d'un contrat.
        'glpi_plugin_printgestion_contractfees',

    ];

    /**
     * Colonnes arrivées après la première publication de ce numéro : [table, colonne, définition]. Chacune est aussi
     * dans le CREATE TABLE de TABLES ; ensureLate() l'ajoute sur une base déjà en 1.0.3.
     */
    const LATE_COLUMNS = [
        // 1.0.6 : délai d'un bourrage ou d'un capot ouvert ; depuis quand l'imprimante demande une intervention.
        ['glpi_plugin_printgestion_configs', 'printer_jam_hours', 'int NOT NULL DEFAULT 24'],
        ['glpi_plugin_printgestion_printerstates', 'service_since', 'timestamp NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_probekeys', 'status_asked', 'timestamp NULL DEFAULT NULL'],
        // 1.0.5 : script de sonde du PC — son empreinte, celle du script que le serveur lui propose, et depuis quand.
        ['glpi_plugin_printgestion_probekeys', 'sonde_sha', 'char(64) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_probekeys', 'sonde_due_sha', 'char(64) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_probekeys', 'sonde_old_since', 'timestamp NULL DEFAULT NULL'],
        // 1.0.5 : TAG changé pour une seule sonde (0 : toutes celles de l'entité), et quand son PC l'a pris.
        ['glpi_plugin_printgestion_tagrenames', 'agents_id', 'int unsigned NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_tagrenames', 'date_end', 'timestamp NULL DEFAULT NULL'],
        // 1.0.6 : mail du lien d'installation — parti quand, ou pourquoi il n'est pas parti.
        ['glpi_plugin_printgestion_installlinks', 'date_mail', 'timestamp NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_installlinks', 'mail_error', 'varchar(255) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_agentviews', 'probe_error', 'tinyint NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_agentviews', 'probe_error_label', 'varchar(255) NULL DEFAULT NULL'],

        // — sondes, commandes à distance, tickets automatiques —
        ['glpi_plugin_printgestion_printerstates', 'supplies_hash', 'varchar(40) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_configs', 'autoticket_settings', 'text NULL DEFAULT NULL'],
        // Historique d'une imprimante : ligne marquée « Solutionné », quand et par qui.
        ['glpi_plugin_printgestion_printerevents', 'date_solved', 'timestamp NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_printerevents', 'users_id_solved', 'int unsigned NOT NULL DEFAULT 0'],

        // — toner → livraison —
        // Réglages de l'audit toner → livraison (chacun son interrupteur ou son seuil, valeur par défaut corrigée).
        ['glpi_plugin_printgestion_configs', 'state_alerts', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'install_resets', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'suspect_no_auto', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'state_install_detect', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'default_color_pages_per_cartridge', 'int NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_configs', 'model_yield_min_cycles', 'int NOT NULL DEFAULT 2'],
        ['glpi_plugin_printgestion_configs', 'readings_stale_days', 'int NOT NULL DEFAULT 7'],
        ['glpi_plugin_printgestion_configs', 'early_install_alert', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'mute_guard', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'mute_auto_clear', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'resend_followups', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'courtesy_queued', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'delivery_date_tolerance_days', 'int NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'orphan_slot_days', 'int NOT NULL DEFAULT 14'],
        ['glpi_plugin_printgestion_configs', 'public_tracking_max', 'int NOT NULL DEFAULT 150'],
        ['glpi_plugin_printgestion_configs', 'snooze_replaced_max_days', 'int NOT NULL DEFAULT 90'],
        ['glpi_plugin_printgestion_configs', 'companion_level', 'int NOT NULL DEFAULT 25'],
        // Base de l'estimation (mesurée, cycle précédent, modèle, capacité, défaut, état) et relevés arrêtés.
        ['glpi_plugin_printgestion_alertview', 'estimate_source', 'varchar(20) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_alertview', 'readings_age', 'int NULL DEFAULT NULL'],
        // 1.0.6 : dernier changement de cartouche de chaque toner (« Changé le »).
        ['glpi_plugin_printgestion_alertview', 'last_install', 'timestamp NULL DEFAULT NULL'],
        // 1.0.6 : tous les toners de l'imprimante, sur chacune de ses lignes (mini-jauges).
        ['glpi_plugin_printgestion_alertview', 'printer_levels', 'text NULL DEFAULT NULL'],
        // Compteur sur lequel le rendement d'un cycle a été mesuré (bw, color, total).
        ['glpi_plugin_printgestion_historical_yields', 'counter', 'varchar(10) NULL DEFAULT NULL'],
        // Mails qui suivent une commande : choix cochés à la commande, envoyés une seule fois, contacts servis.
        ['glpi_plugin_printgestion_purchaseorders', 'send_planif', 'tinyint NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_purchaseorders', 'send_courtesy', 'tinyint NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_purchaseorders', 'followups_sent', 'timestamp NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_purchaseorders', 'courtesy_done', 'text NULL DEFAULT NULL'],
        // Suivi : constat douteux d'un transporteur, et rythme des pages de suivi publiques par colis.
        ['glpi_plugin_printgestion_expeditions', 'tracking_warning', 'varchar(255) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_expeditions', 'public_checked_at', 'timestamp NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_expeditions', 'public_misses', 'int NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_expeditions', 'public_next_at', 'timestamp NULL DEFAULT NULL'],
        // Emplacement absent de l'inventaire depuis : un envoi n'est rattaché ou clos qu'après une absence continue.
        ['glpi_plugin_printgestion_expeditions', 'slot_missing_since', 'timestamp NULL DEFAULT NULL'],
        // Masquage d'une alerte : état du toner au moment du masquage (levé s'il devient critique).
        ['glpi_plugin_printgestion_priority_mutes', 'toner_status', 'varchar(10) NULL DEFAULT NULL'],
        // 1.0.6 : « Ne plus alerter jusqu'au remplacement » — niveau à la mise en veille (vide : toner sans pourcentage),
        // et depuis quand l'imprimante ne dit plus ce toner vide ni presque vide.
        ['glpi_plugin_printgestion_alert_snoozes', 'until_replaced', 'tinyint NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_alert_snoozes', 'level_ref', 'int NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_alert_snoozes', 'cleared_since', 'timestamp NULL DEFAULT NULL'],

        // — facturation —
        // Réglages du coût à la page (relevés partiels, remises à zéro, sauts, prorata, rattrapage des envois).
        ['glpi_plugin_printgestion_configs', 'billing_skip_partial', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'billing_reset_segments', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'billing_jump_factor', 'int NOT NULL DEFAULT 5'],
        ['glpi_plugin_printgestion_configs', 'billing_jump_min_pages', 'int NOT NULL DEFAULT 1000'],
        ['glpi_plugin_printgestion_configs', 'billing_require_color', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'billing_split_entity', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'billing_prorate_price', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'billing_show_unread', 'tinyint NOT NULL DEFAULT 1'],
        ['glpi_plugin_printgestion_configs', 'billing_catchup_max', 'int NOT NULL DEFAULT 12'],
        ['glpi_plugin_printgestion_configs', 'clientreading_day', 'int NOT NULL DEFAULT 0'],
        // Jour du mois d'une série d'envois programmés (le 31 reste le 31 après un mois court) ; 0 = celui de date_next.
        ['glpi_plugin_printgestion_billingschedules', 'anchor_day', 'tinyint NOT NULL DEFAULT 0'],
        // Tarifs datés : contrat (du … au …) et imprimante (en vigueur depuis le …).
        ['glpi_plugin_printgestion_contractrates', 'date_start', 'date NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_contractrates', 'date_end', 'date NULL DEFAULT NULL'],
        // Tarif qui en a arrêté un autre : supprimer le nouveau rouvre celui-là, et lui seul.
        ['glpi_plugin_printgestion_contractrates', 'closed_by', 'int unsigned NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_printerrates', 'date_start', 'date NULL DEFAULT NULL'],
        // 1.0.8 : contrat choisi pour le coût à la page d'une imprimante liée à plusieurs (0 : choix automatique).
        ['glpi_plugin_printgestion_printerrates', 'contracts_id', 'int unsigned NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_printerratehistories', 'contracts_id', 'int unsigned NOT NULL DEFAULT 0'],
        // Lignes à vérifier et dernier relevé, sur l'écran Facturation.
        ['glpi_plugin_printgestion_billing_view', 'flags', 'varchar(255) NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_billing_view', 'flags_text', 'text NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_billing_view', 'last_reading', 'date NULL DEFAULT NULL'],
        // 1.0.8 : ligne d'un forfait de contrat (0 : ligne d'une imprimante ou d'un client).
        ['glpi_plugin_printgestion_billing_view', 'contractfees_id', 'int unsigned NOT NULL DEFAULT 0'],
        // Relevés manuels : origine (technicien, client) et anomalies signalées à la saisie.
        ['glpi_plugin_printgestion_manualreadings', 'source', "varchar(10) NOT NULL DEFAULT 'technician'"],
        ['glpi_plugin_printgestion_manualreadings', 'warnings', 'text NULL DEFAULT NULL'],
        // Relevés demandés : un mail par contact (lot), anomalies de la réponse et leur signalement.
        // Clé d'une autre ligne de la table : non signée, comme les clés que GLPI 11 et 12 créent.
        ['glpi_plugin_printgestion_readingrequests', 'batch_id', 'int unsigned NOT NULL DEFAULT 0'],
        ['glpi_plugin_printgestion_readingrequests', 'warnings', 'text NULL DEFAULT NULL'],
        ['glpi_plugin_printgestion_readingrequests', 'date_warned', 'timestamp NULL DEFAULT NULL'],

    ];

    /**
     * Valeurs ajoutées à une colonne énumérée après la première publication de ce numéro : [table, colonne, valeur,
     * définition complète] (ensureEnumValue()). Chacune est aussi dans le CREATE TABLE de TABLES.
     */
    const LATE_ENUMS = [
        ['glpi_plugin_printgestion_agentalerts', 'type', 'probe_error', "enum('agent_silent','printer_silent','probe_error') NOT NULL"],
        ['glpi_plugin_printgestion_alerts', 'alert_type', 'early_install', "enum('low_toner','no_install_reminder','contract_expiry','wrong_printer','early_install') NOT NULL"],
    ];

    /**
     * Clé du cache de ensureLate() : propre à la base, au contenu des listes et aux reprises de données (une liste ou une
     * reprise qui change revérifie).
     */
    public static function getLateCacheKey(): string {
        global $DB;
        return 'printgestion_schema_late_' . md5(((string) ($DB->dbdefault ?? '')) . '|' . json_encode([self::LATE_TABLES, self::LATE_COLUMNS, self::LATE_ENUMS, self::LATE_DATA_STEPS]));
    }

    /** Résultat de ensureLate() pour la requête en cours. */
    private static ?bool $late_ok = null;

    /** Contrôle en cours dans cette requête (une reprise qui rappellerait ensureLate() ne le relance pas). */
    private static bool $late_running = false;

    /**
     * Contrôle refait tous les sept jours, plus un délai tiré au hasard jusqu'à un jour : jamais toutes les requêtes ni
     * tous les serveurs à la même minute. Verrou du contrôle, et attente d'un contrôle en cours quand aucun repère
     * n'existe (secondes).
     */
    const LATE_RECHECK = 604800;
    const LATE_JITTER  = 86400;
    /** Une reprise de données a échoué : contrôle refait après ce délai (secondes), pas une semaine plus tard. */
    const LATE_RETRY   = 900;
    const LATE_LOCK    = 'schema_late';
    const LATE_WAIT    = 5;

    /** État du repère du contrôle (lateMarkerState()). */
    const LATE_FRESH  = 'fresh';
    const LATE_STALE  = 'stale';
    const LATE_ABSENT = 'absent';

    /**
     * État du repère gardé dans le cache, sans cache : à jour, à revérifier (un seul le fait, les autres continuent), ou
     * absent. Le repère de l'ancien format (1, posé pour une journée) compte comme à jour jusqu'à son expiration.
     *
     * @param mixed $marker ['checked' => int, 'next' => int], 1, ou rien
     */
    public static function lateMarkerState($marker, int $now): string {
        if ($marker === 1) {
            return self::LATE_FRESH;
        }
        if (!is_array($marker) || (int) ($marker['next'] ?? 0) <= 0) {
            return self::LATE_ABSENT;
        }
        // Horloge reculée de plus d'un jour : revérifier.
        if ($now >= (int) $marker['next'] || $now < (int) ($marker['checked'] ?? 0) - self::LATE_JITTER) {
            return self::LATE_STALE;
        }
        return self::LATE_FRESH;
    }

    /** Repère gardé du dernier contrôle réussi, ou null. */
    private static function readLateMarker(string $key) {
        global $GLPI_CACHE;

        try {
            return isset($GLPI_CACHE) ? $GLPI_CACHE->get($key) : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Pose ce qui manque de LATE_TABLES et LATE_COLUMNS. Appelée à l'initialisation du plugin (une lecture du cache
     * par requête une fois tout posé) et à l'installation. La clé du cache dépend de la base : une base restaurée ou
     * changée est revérifiée. Faux si quelque chose manque encore (droits de la base) : journalisé, le reste marche.
     *
     * Gros parc : un seul contrôle à la fois (verrou). Repère à revérifier (tous les sept jours environ) : la requête qui
     * prend le verrou revérifie, les autres continuent sur le contrôle précédent. Repère absent (cache vidé, nouvelle
     * version) : les autres attendent le contrôle en cours, LATE_WAIT secondes au plus, puis font sans les tables de la
     * 1.0.3 pour cette requête (faux). Fini l'expiration quotidienne qui faisait tout revérifier par toute une vague de
     * sondes à la fois.
     *
     * @param bool $force revérifier la base, sans lire le cache (installation)
     */
    public static function ensureLate(bool $force = false): bool {
        global $GLPI_CACHE, $DB;

        if (!$force && self::$late_ok !== null) {
            return self::$late_ok;
        }
        if (self::$late_running) {
            return true;
        }
        $key   = self::getLateCacheKey();
        $state = self::LATE_ABSENT;
        if (!$force) {
            $state = self::lateMarkerState(self::readLateMarker($key), time());
            if ($state === self::LATE_FRESH) {
                return self::$late_ok = true;
            }
        }
        $locked = (bool) $DB->getLock('printgestion_' . self::LATE_LOCK);
        if (!$locked && !$force) {
            if ($state === self::LATE_STALE) {
                // Contrôle en cours ailleurs ; la base était complète au précédent.
                return self::$late_ok = true;
            }
            $deadline = microtime(true) + self::LATE_WAIT;
            while (microtime(true) < $deadline) {
                usleep(100000);
                if (self::lateMarkerState(self::readLateMarker($key), time()) !== self::LATE_ABSENT) {
                    return self::$late_ok = true;
                }
            }
            return self::$late_ok = false;
        }
        self::$late_running = true;
        try {
            // Contrôle fini par une autre requête entre la lecture du repère et la prise du verrou.
            if (!$force && self::lateMarkerState(self::readLateMarker($key), time()) === self::LATE_FRESH) {
                return self::$late_ok = true;
            }
            foreach (self::LATE_TABLES as $table) {
                self::createIfMissing($table);
            }
            foreach (self::LATE_COLUMNS as [$table, $column, $definition]) {
                self::ensureColumn($table, $column, $definition);
            }
            foreach (self::LATE_ENUMS as [$table, $column, $value, $definition]) {
                self::ensureEnumValue($table, $column, $value, $definition);
            }
            self::ensureIndexes();
            $complete      = self::lateData();
            self::$late_ok = true;
            try {
                if (isset($GLPI_CACHE)) {
                    $now = time();
                    $next = $now + ($complete ? self::LATE_RECHECK + random_int(0, self::LATE_JITTER) : self::LATE_RETRY);
                    $GLPI_CACHE->set($key, ['checked' => $now, 'next' => $next], 4 * self::LATE_RECHECK);
                }
            } catch (Throwable $e) {
                // Sans cache : revérifié à la requête suivante.
            }
        } catch (Throwable $e) {
            self::$late_ok = false;
            if (class_exists('PluginPrintgestionLogger')) {
                PluginPrintgestionLogger::error('schema', 'Tables ou colonnes de la 1.0.3 non posées : vérifier les droits de la base.', $e);
            }
        } finally {
            self::$late_running = false;
            if ($locked) {
                $DB->releaseLock('printgestion_' . self::LATE_LOCK);
            }
        }
        return self::$late_ok;
    }

    /** Reprises de données déjà faites sur cette base (configuration du plugin) : identifiants séparés par des virgules. */
    const LATE_DATA_KEY = 'late_data_done';

    /** Reprises de lateData(), dans l'ordre : comptées dans la clé du contrôle (une reprise nouvelle est jouée tout de suite). */
    const LATE_DATA_STEPS = ['level_tag', 'default_templates', 'probe_error_notification', 'autotickets_task', 'grouped_probe_templates', 'alert_columns', 'link_mail_style', 'mail_style'];

    /**
     * Ce qu'une installation pose et qu'une base déjà en 1.0.3 n'a pas encore : gabarits de mail à jour (balise du
     * niveau, textes par défaut changés et jamais modifiés), notification des sondes en erreur (inactive, comme les
     * autres), tâche des tickets automatiques. Chaque reprise est jouée une seule fois par base (repère dans la
     * configuration du plugin, effacé à la désinstallation) et non à chaque fin du cache de ensureLate() : une
     * notification que l'administrateur a supprimée ne revient pas. Une reprise en échec est journalisée et refaite au
     * contrôle suivant (LATE_RETRY), sans empêcher les autres ni le reste du plugin.
     *
     * @return bool faux si une reprise a échoué
     */
    private static function lateData(): bool {
        $done  = array_values(array_filter(explode(',', (string) (Config::getConfigurationValue(self::CONFIG_CONTEXT, self::LATE_DATA_KEY) ?? ''))));
        // Textes d'origine jamais modifiés par l'administrateur : remplacés par ceux d'aujourd'hui.
        $refresh_templates = static function (): void {
            PluginPrintgestionNotify::upgradeTemplates();
        };
        $steps = [
            'level_tag' => [
                'balise du niveau des gabarits',
                static function (): void {
                    PluginPrintgestionNotify::upgradeLevelTag();
                },
            ],
            'default_templates' => [
                'textes par défaut des gabarits',
                $refresh_templates,
            ],
            'probe_error_notification' => [
                'notification des sondes en erreur',
                static function (): void {
                    PluginPrintgestionNotificationTargetAgentalert::install();
                },
            ],
            'autotickets_task' => [
                'tâche des tickets automatiques',
                static function (): void {
                    CronTask::Register(PluginPrintgestionAutoticket::class, 'PrintgestionAutoTickets', 5 * MINUTE_TIMESTAMP, ['state' => CronTask::STATE_WAITING]);
                },
            ],
            // Gros parc : gabarits des sondes muettes et en erreur, une notification par entité (liste des sondes).
            'grouped_probe_templates' => [
                'gabarits des sondes groupées par entité',
                $refresh_templates,
            ],
            // 1.0.6 : nouvelles colonnes d'« Alertes toner » dans les vues globales déjà en base, remplies par un recalcul.
            'alert_columns' => [
                'colonnes d\'Alertes toner',
                static function (): void {
                    self::upgradeAlertColumns();
                    if (countElementsInTable('glpi_plugin_printgestion_alertview') > 0) {
                        PluginPrintgestionAlertview::requestRebuild();
                    }
                },
            ],
            // 1.0.6 : mails du lien d'installation et de son code, à l'habillage des mails de signature.
            'link_mail_style' => [
                'habillage des mails du lien d\'installation',
                $refresh_templates,
            ],
            // 1.0.7 : une seule présentation pour tous les mails du plugin.
            'mail_style' => [
                'présentation des mails',
                $refresh_templates,
            ],
        ];
        $changed  = false;
        $complete = true;
        foreach ($steps as $id => [$label, $step]) {
            if (in_array($id, $done, true)) {
                continue;
            }
            try {
                $step();
                $done[]  = $id;
                $changed = true;
            } catch (Throwable $e) {
                $complete = false;
                if (class_exists('PluginPrintgestionLogger')) {
                    PluginPrintgestionLogger::error('schema', sprintf('Reprise de la 1.0.3 non faite (%s) : refaite dans %d minutes.', $label, intdiv(self::LATE_RETRY, 60)), $e);
                }
            }
        }
        if ($changed) {
            Config::setConfigurationValues(self::CONFIG_CONTEXT, [self::LATE_DATA_KEY => implode(',', $done)]);
        }
        return $complete;
    }

    /**
     * Index à ajouter sur une base déjà installée : nom => [table, colonnes]. Ils figurent aussi dans les CREATE TABLE
     * (installation neuve) ; ensureIndexes() les pose ailleurs, à « Mettre à jour » (ou plugin:install --force).
     * Chacun sert une requête fréquente sur un gros parc (2 500 imprimantes) : voir DOC_TECHNIQUE, « Performances ».
     */
    const INDEXES = [
        // Expéditions par statut (envois en cours, retards de livraison et de pose) : sans lui, la table entière.
        'statut_date_shipped' => ['glpi_plugin_printgestion_expeditions', ['statut', 'date_shipped']],
        // Lignes de demande par statut (suivi des expéditions, passage complet).
        'statut'              => ['glpi_plugin_printgestion_demandelines', ['statut']],
        // Alertes par type et état (« mauvaise imprimante » non résolues), et anti-doublon des mails (24 h).
        'type_resolved'       => ['glpi_plugin_printgestion_alerts', ['alert_type', 'is_resolved']],
        'type_date'           => ['glpi_plugin_printgestion_alerts', ['alert_type', 'date_alert']],
        'expeditions_id'      => ['glpi_plugin_printgestion_alerts', ['expeditions_id']],
        // Demandes de relevé d'un même envoi (un mail par contact, 1.0.3).
        'batch_id'            => ['glpi_plugin_printgestion_readingrequests', ['batch_id']],
    ];

    /** Pose les index de INDEXES qui manquent (sans effet sur ceux déjà là). */
    public static function ensureIndexes(): void {
        global $DB;

        $utils = new DbUtils();
        foreach (self::INDEXES as $name => [$table, $columns]) {
            if (!$DB->tableExists($table) || $utils->isIndex($table, $name)) {
                continue;
            }
            $sql = 'ALTER TABLE ' . $DB::quoteName($table) . ' ADD KEY ' . $DB::quoteName($name)
                . ' (' . implode(', ', array_map([$DB, 'quoteName'], $columns)) . ')';
            if ($DB->doQuery($sql) === false) {
                throw new RuntimeException(sprintf('Print Gestion : ajout de l\'index %s.%s en échec : %s', $table, $name, $DB->error()));
            }
        }
    }

    /**
     * Insère des lignes par paquets (un INSERT de $chunk lignes au lieu d'un par ligne) : même résultat que
     * $DB->insert() ligne à ligne, valeurs échappées par DBmysql::quoteValue(). Toutes les lignes ont les mêmes clés.
     */
    public static function insertBulk(string $table, array $rows, int $chunk = 500): void {
        global $DB;

        $rows = array_values($rows);
        if (empty($rows)) {
            return;
        }
        $columns = array_keys($rows[0]);
        $head    = 'INSERT INTO ' . $DB::quoteName($table) . ' (' . implode(', ', array_map([$DB, 'quoteName'], $columns)) . ') VALUES ';
        foreach (array_chunk($rows, max(1, $chunk)) as $part) {
            $values = [];
            foreach ($part as $row) {
                $values[] = '(' . implode(', ', array_map(static fn(string $column) => $DB::quoteValue($row[$column] ?? null), $columns)) . ')';
            }
            if ($DB->doQuery($head . implode(', ', $values)) === false) {
                throw new RuntimeException(sprintf('Print Gestion : insertion groupée dans %s en échec : %s', $table, $DB->error()));
            }
        }
    }

    /**
     * Colonnes affichées par défaut dans les tableaux natifs du plugin (vue globale des préférences d'affichage de
     * GLPI, utilisateur 0), dans l'ordre. Sans elles, un tri ou un filtre (rechargement AJAX du tableau) ne gardait que
     * le nom et l'entité : les colonnes passées à Search::showList() ne valent que pour le premier affichage. Chacun
     * peut ensuite les changer (« Sélectionner les colonnes à afficher », vue globale ou personnelle).
     */
    const DISPLAY_PREFERENCES = [
        // Toner, niveau, tous les toners, jours restants, changé le, cartouche, statut, pris en charge.
        'PluginPrintgestionAlertview'  => [2, 4, 19, 5, 20, 3, 6, 11],
        'PluginPrintgestionExpedition' => [2, 3, 5, 6, 7, 10, 11, 12],
        'PluginPrintgestionDemande'    => [7, 3, 4, 13, 121],
        'PluginPrintgestionContract'   => [20, 7, 9001],
        'PluginPrintgestionRaccordement' => [2, 3, 4, 9, 10, 6, 5],
        // Envois programmés des compteurs : client, cadence, imprimantes, destinataires, prochain et dernier envoi, résultat, actif.
        'PluginPrintgestionBillingschedule' => [2, 3, 4, 5, 6, 7, 8, 9],
        // Alertes d'imprimantes : modèle, nature, situation, début, durée, état (imprimante et client toujours en tête).
        'PluginPrintgestionPrinterevent' => [2, 3, 4, 5, 6, 7],
    ];

    /**
     * Pose les colonnes par défaut d'un tableau quand sa vue globale n'en a encore aucune : jamais par-dessus un choix
     * déjà fait (vue globale réglée à la main).
     */
    public static function installDisplayPreferences(): void {
        global $DB;

        foreach (self::DISPLAY_PREFERENCES as $itemtype => $columns) {
            if (countElementsInTable(DisplayPreference::getTable(), ['itemtype' => $itemtype, 'users_id' => 0]) > 0) {
                continue;
            }
            foreach (array_values($columns) as $rank => $num) {
                $DB->insert(DisplayPreference::getTable(), [
                    'itemtype'  => $itemtype,
                    'num'       => $num,
                    'rank'      => $rank + 1,
                    'users_id'  => 0,
                    'interface' => 'central',
                ]);
            }
        }
    }

    /** Colonnes par défaut d'« Alertes toner » avant la 1.0.6. */
    const ALERT_COLUMNS_BEFORE = [2, 3, 4, 5, 6, 11, 16, 13, 15];

    /**
     * Vue globale d'« Alertes toner » d'avant la 1.0.6 : jamais changée, elle prend les nouvelles colonnes par défaut ; réglée
     * à la main, elle garde ses colonnes, « Tous les toners » et « Changé le » s'ajoutent après « Niveau ».
     */
    public static function upgradedAlertColumns(array $columns): array {
        if ($columns === self::ALERT_COLUMNS_BEFORE) {
            return self::DISPLAY_PREFERENCES['PluginPrintgestionAlertview'];
        }
        $level = array_search(4, $columns, true);
        array_splice($columns, $level === false ? count($columns) : $level + 1, 0, array_values(array_diff([19, 20], $columns)));
        return $columns;
    }

    /** Reprise des vues globales d'« Alertes toner » (jouée une fois, lateData()) ; les vues personnelles ne sont pas touchées. */
    private static function upgradeAlertColumns(): void {
        global $DB;

        $table = DisplayPreference::getTable();
        $view  = ['itemtype' => 'PluginPrintgestionAlertview', 'users_id' => 0];
        $views = [];
        foreach ($DB->request(['SELECT' => ['id', 'num', 'interface'], 'FROM' => $table, 'WHERE' => $view, 'ORDER' => ['rank', 'id']]) as $row) {
            $views[(string) $row['interface']][(int) $row['num']] = (int) $row['id'];
        }
        foreach ($views as $interface => $ids) {
            $columns = self::upgradedAlertColumns(array_keys($ids));
            foreach ($columns as $rank => $num) {
                if (isset($ids[$num])) {
                    $DB->update($table, ['rank' => $rank + 1], ['id' => $ids[$num]]);
                } else {
                    $DB->insert($table, $view + ['num' => $num, 'rank' => $rank + 1, 'interface' => $interface]);
                }
            }
            $removed = array_diff_key($ids, array_flip($columns));
            if (!empty($removed)) {
                $DB->delete($table, ['id' => array_values($removed)]);
            }
        }
    }

    /** Définition d'une clé étrangère GLPI (`xxx_id`), signe des clés décidé par GLPI. */
    public static function foreignKeyDefinition(): string {
        return 'int ' . DBConnection::getDefaultPrimaryKeySignOption() . ' NOT NULL DEFAULT 0';
    }

    /** Toutes les tables (vivantes et anciennes) et le contexte de configuration du plugin. */
    public static function uninstall(): void {
        global $DB;

        foreach (array_merge(array_reverse(array_keys(self::TABLES)), self::LEGACY_TABLES) as $table) {
            $DB->dropTable($table, true);
        }
        // Tous les réglages du contexte du plugin, par la classe Config : ceux qu'elle connaît, un par un.
        Config::deleteConfigurationValues(self::CONFIG_CONTEXT, array_keys(Config::getConfigurationValues(self::CONFIG_CONTEXT)));
    }
}
