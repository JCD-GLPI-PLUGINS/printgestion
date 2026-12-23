<?php
/**
 * Print Gestion — hook.php
 * Install / uninstall : délègue aux classes inc/*.class.php (pattern plugin Gestion).
 */

function plugin_printgestion_install() {
    // Chargement explicite des classes utiles à l'installation : l'ordre
    // d'exécution ne dépend plus de l'ordre alphabétique des fichiers de inc/.
    foreach (['schema', 'config', 'snmpmapping', 'reminder', 'profile', 'notificationtargetdemande', 'agentsetting', 'agentalert', 'notificationtargetagentalert', 'purchaseorder', 'notificationtargetpurchaseorder', 'logger', 'entityscope', 'alertview', 'dependencies'] as $name) {
        if (!class_exists('PluginPrintgestion' . ucfirst($name), false)) {
            include_once(dirname(__FILE__) . '/inc/' . $name . '.class.php');
        }
    }

    // La 1.0.0 s'installe sur une base vierge du plugin : une autre version en base est refusée, rien n'est touché.
    $refusal = PluginPrintgestionSchema::refusal();
    if ($refusal !== '') {
        Session::addMessageAfterRedirect(htmlspecialchars($refusal, ENT_QUOTES, 'UTF-8'), true, ERROR);
        return false;
    }
    $migration = new Migration(PLUGIN_PRINTGESTION_VERSION);
    // Schéma : tables absentes créées, lignes de référence posées ; une erreur SQL lève une exception,
    // l'installation échoue visiblement.
    PluginPrintgestionSchema::install();
    // 1.0.5 : clés des fichiers d'installation déjà donnés, rangées jusqu'ici dans la configuration : reprises dans leur table.
    PluginPrintgestionAgenttoken::importLegacy();
    // Ajouts de la bêta sur une base installée avant eux (même version de schéma) : lieu de livraison des expéditions
    // et des lignes de demande, interrupteur « toujours pas changée » ; la table des tarifs d'imprimante, nouvelle, est
    // créée par Schema::install() ci-dessus. GLPI désactive le plugin tant que « Mettre à jour » n'a pas été cliqué :
    // aucun code ne tourne sans ces colonnes.
    foreach (['glpi_plugin_printgestion_expeditions', 'glpi_plugin_printgestion_demandelines'] as $table) {
        PluginPrintgestionSchema::ensureColumn($table, 'locations_id', PluginPrintgestionSchema::foreignKeyDefinition());
    }
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_configs', 'install_reminder', 'tinyint NOT NULL DEFAULT 1');
    // Seuil « Critique sous X jours restants » : global et par imprimante.
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_configs', 'threshold_days_critical', 'int NOT NULL DEFAULT 7');
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_printer_thresholds', 'threshold_days_critical', 'int NULL DEFAULT NULL');
    // beta2 : ligne de demande annulée « reproposable tout de suite » (pas de blocage de 30 jours de la proposition).
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_demandelines', 'is_reproposable', 'tinyint NOT NULL DEFAULT 0');
    // beta3 : prix du contrat (forfait mensuel Easy Print) propre à une imprimante, et son montant sur la période dans
    // la table matérialisée de la Facturation.
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_printerrates', 'contract_price', 'decimal(10,2) NULL DEFAULT NULL');
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_billing_view', 'contract_price', 'decimal(16,2) NOT NULL DEFAULT 0.00');
    // beta4 : import des consommables compatibles (fichier fournisseur) dans le journal des imports ; la table des
    // capacités, nouvelle, est créée par Schema::install() ci-dessus.
    PluginPrintgestionSchema::ensureEnumValue(
        'glpi_plugin_printgestion_sageimports',
        'type',
        'compat',
        "enum('clients','deliveries','articles','compat') NOT NULL"
    );
    // beta5 : rôle Technicien et gabarits des nouveaux mails (transfert d'une alerte, compteurs programmés, relevé
    // demandé au client et sa relance), relevé par le client (coupé par défaut), raccordement sans saisie (allumé),
    // dernière alerte transférée sur la ligne d'Alertes toner. Les trois tables nouvelles (transferts, envois
    // programmés, demandes de relevé) sont créées par Schema::install() ci-dessus.
    $key = 'int ' . DBConnection::getDefaultPrimaryKeySignOption() . ' NULL DEFAULT NULL';
    foreach ([
        'group_technicien'         => $key,
        'mode_technicien'          => "enum('group','emails') NOT NULL DEFAULT 'group'",
        'emails_technicien'        => 'text NULL DEFAULT NULL',
        'gabarit_transfert'        => $key,
        'gabarit_compteurs'        => $key,
        'gabarit_releve_client'    => $key,
        'gabarit_releve_relance'   => $key,
        'enable_clientreading'     => 'tinyint NOT NULL DEFAULT 0',
        'clientreading_days'       => 'int NOT NULL DEFAULT 30',
        'clientreading_alert_days' => 'int NOT NULL DEFAULT 7',
        'auto_raccordement'        => 'tinyint NOT NULL DEFAULT 1',
        // beta6 : onglet « Alertes » et bouton « Commande du jour », allumés comme avant ; la table des préférences
        // personnelles (userprefs), nouvelle, est créée par Schema::install() ci-dessus.
        'enable_prioalerts'        => 'tinyint NOT NULL DEFAULT 1',
        'enable_ordertoday'        => 'tinyint NOT NULL DEFAULT 1',
    ] as $column => $definition) {
        PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_configs', $column, $definition);
    }
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_alertview', 'transfer_info', 'varchar(255) NULL DEFAULT NULL');
    // 1.0.3 : seuil « imprimante bloquée » des alertes d'erreurs ; les quatre tables nouvelles (clés des sondes,
    // erreurs des imprimantes, état courant, consommables ajoutés) sont créées par Schema::install() ci-dessus.
    PluginPrintgestionSchema::ensureColumn('glpi_plugin_printgestion_configs', 'printer_block_hours', 'int NOT NULL DEFAULT 4');
    // 1.0.3 (suite) : erreurs des sondes, imprimantes exclues et ce qui a suivi — tables créées par Schema::install()
    // ci-dessus ; colonnes posées ici et, sur une base déjà en 1.0.3, à la première requête (Schema::ensureLate()
    // appelée par plugin_init_printgestion()) : pas besoin de réinstallation.
    // Toutes les tables et colonnes arrivées après la première publication de la 1.0.3 (Schema::LATE_TABLES et
    // LATE_COLUMNS), revérifiées sans lire le cache.
    PluginPrintgestionSchema::ensureLate(true);
    // Index des requêtes fréquentes sur un gros parc, posés s'ils manquent (base installée avant leur ajout).
    PluginPrintgestionSchema::ensureIndexes();
    // Colonnes par défaut des tableaux du plugin (préférences d'affichage natives, vue globale).
    PluginPrintgestionSchema::installDisplayPreferences();

    // Hors schéma, idempotent : enregistrement des tâches automatiques.
    PluginPrintgestionReminder::install($migration);
    PluginPrintgestionEntityscope::install($migration);

    $migration->executeMigration();

    PluginPrintgestionProfile::initProfile();
    // Nouveau niveau « Retirer une sonde » : donné une fois aux profils qui pouvaient déjà supprimer une sonde.
    PluginPrintgestionProfile::grantRemovalRightOnce();
    // Droit du module « Mise en service », accordé une fois aux profils qui pouvaient « Créer print ».
    PluginPrintgestionProfile::ensureMiseEnServiceRight();
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        PluginPrintgestionProfile::createFirstAccess($_SESSION['glpiactiveprofile']['id']);
    }

    // Gabarits de mail du plugin (jamais réécrits), puis les notifications natives de ses circuits (idempotent).
    PluginPrintgestionNotify::ensureSchema();
    plugin_printgestion_create_templates();
    PluginPrintgestionNotify::install();

    // Notifications natives des demandes d'envoi (créées inactives, idempotent).
    PluginPrintgestionNotificationTargetDemande::install();

    // Notifications natives des alertes de sondes (créées inactives, idempotent).
    PluginPrintgestionNotificationTargetAgentalert::install();

    // Notification native des commandes non transmises aux Achats (créée active, idempotent).
    PluginPrintgestionNotificationTargetPurchaseorder::install();

    // Ce que le plugin emprunte à GLPI : tables, colonnes, classes. Une mise à jour de GLPI peut en déplacer une,
    // et le plugin ne tombe alors pas en panne bruyamment — il devient aveugle. L'administrateur l'apprend ici,
    // au moment où il met à jour, et non le jour où un technicien reste devant une fenêtre qui cherche.
    // Jamais bloquant : un élément manquant éteint une partie du plugin, il ne le rend pas inutilisable.
    PluginPrintgestionDependencies::reportAtInstall();

    // 1.0.2 : règle d'import des sondes (imprimantes seulement), posée en tête, allumée selon le réglage.
    PluginPrintgestionProbefilter::install();

    return true;
}

/*
 * Règles d'import d'équipements (crochet use_rules déclaré dans setup.php) : les découvertes des sondes n'importent que
 * les imprimantes. Aucune de ces fonctions ne lève d'exception : GLPI refuserait l'inventaire de l'agent.
 */

/** Critère ajouté par le plugin : « Découverte réseau par une sonde Print Gestion ». */
function plugin_printgestion_getRuleCriteria($params) {
    try {
        return PluginPrintgestionProbefilter::getRuleCriteria(is_array($params) ? $params : []);
    } catch (Throwable $e) {
        return [];
    }
}

/** Aucune action ajoutée : la règle du plugin n'utilise que « Refuser l'import », action native. */
function plugin_printgestion_getRuleActions($params) {
    return [];
}

/**
 * Valeur du critère pour l'équipement que GLPI s'apprête à importer ; pour l'affectation à une entité, ancien TAG
 * traduit en nouveau (1.0.5).
 */
function plugin_printgestion_ruleCollectionPrepareInputDataForProcess($params) {
    try {
        $params = is_array($params) ? $params : [];
        return ($params['rule_itemtype'] ?? '') === 'RuleImportEntity'
            ? PluginPrintgestionTagrename::prepareRuleInput($params)
            : PluginPrintgestionProbefilter::prepareRuleInput($params);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * OBLIGATOIRE dès que le plugin déclare les règles d'import : GLPI remplace ses critères globaux par ce que rend cette
 * fonction. Rendus tels quels — le plugin n'en ajoute aucun.
 */
function plugin_printgestion_ruleImportAsset_addGlobalCriteria($criteria) {
    return is_array($criteria) ? $criteria : [];
}

/**
 * OBLIGATOIRE aussi : GLPI fusionne ce que rend cette fonction dans sa recherche d'un équipement déjà connu
 * (array_merge_recursive, sans vérifier que c'est un tableau). Absente, chaque import qui cherche un équipement
 * échouerait (erreur 500), pour tous les agents. Le plugin n'ajoute aucune restriction, seulement un ordre pour les
 * imprimantes : GLPI cherche aussi dans la corbeille et prend la première fiche trouvée. Quand deux fiches portent le
 * même numéro de série, la fiche active passe avant celle de la corbeille ; sinon l'inventaire écrirait sur l'ancienne,
 * la sortirait de la corbeille, et la bonne fiche ne serait plus relevée.
 */
function plugin_printgestion_ruleImportAsset_getSqlRestriction($params) {
    if (!is_array($params) || ($params['itemtype'] ?? '') !== 'Printer'
        || isset($params['sql_criteria']['ORDER']) || isset($params['sql_criteria']['ORDERBY'])) {
        return [];
    }
    return ['ORDER' => ['glpi_printers.is_deleted ASC', 'glpi_printers.id ASC']];
}

function plugin_printgestion_uninstall() {
    global $DB;

    $migration = new Migration(PLUGIN_PRINTGESTION_VERSION);

    foreach (glob(dirname(__FILE__) . '/inc/*.class.php') as $filepath) {
        if (preg_match('/inc.(.+)\.class\.php/', $filepath, $matches)) {
            $classname = 'PluginPrintgestion' . ucfirst($matches[1]);
            include_once($filepath);
            if (class_exists($classname) && method_exists($classname, 'uninstall')) {
                $classname::uninstall($migration);
            }
        }
    }

    $migration->executeMigration();

    // Tables (vivantes et anciennes) et contexte de configuration du plugin (version, mémos de santé et GLS).
    PluginPrintgestionSchema::uninstall();
    // Tâches automatiques du plugin, toutes : ce que chaque classe n'aurait pas retiré.
    $DB->delete('glpi_crontasks', ['itemtype' => ['LIKE', 'PluginPrintgestion%']]);
    // Préférences d'affichage et recherches enregistrées sur les objets du plugin.
    $DB->delete('glpi_displaypreferences', ['itemtype' => ['LIKE', 'PluginPrintgestion%']]);
    $DB->delete('glpi_savedsearches', ['itemtype' => ['LIKE', 'PluginPrintgestion%']]);
    // Liens documents ↔ objets du plugin ; les documents eux-mêmes (archives Gesconso envoyées aux Achats) restent.
    $DB->delete('glpi_documents_items', ['itemtype' => ['LIKE', 'PluginPrintgestion%']]);
    // Cache : jeton GLS, couverture des sondes, marqueurs de vues.
    global $GLPI_CACHE;
    if (isset($GLPI_CACHE)) {
        foreach (['printgestion_gls_token', 'printgestion_probe_coverage', 'printgestion_probe_coverage_generation',
                  'plugin_printgestion_alertview_stale', 'plugin_printgestion_alertview_request', 'plugin_printgestion_alertview_running',
                  'plugin_printgestion_billing_ver', 'plugin_printgestion_dependencies_pending', 'printgestion_probeevents_schema',
                  PluginPrintgestionSchema::getLateCacheKey()] as $key) {
            $GLPI_CACHE->delete($key);
        }
    }
    // Journal du plugin, installeurs et paquets mis en réserve, fichiers temporaires.
    foreach (glob(GLPI_LOG_DIR . '/printgestion*.log') ?: [] as $file) {
        @unlink($file);
    }
    foreach (glob(GLPI_TMP_DIR . '/printgestion-*') ?: [] as $file) {
        @unlink($file);
    }
    if (is_dir(GLPI_PLUGIN_DOC_DIR . '/printgestion')) {
        Toolbox::deleteDir(GLPI_PLUGIN_DOC_DIR . '/printgestion');
    }
    // Nettoyage droits
    $profileRight = new ProfileRight();
    foreach (PluginPrintgestionProfile::getAllRights() as $right) {
        $profileRight->deleteByCriteria(['name' => $right['field']]);
    }
    PluginPrintgestionProfile::removeRightsFromSession();
    PluginPrintgestionMenu::removeRightsFromSession();

    // Nettoyage gabarits de notification créés par le plugin
    $tpls = $DB->request([
        'SELECT' => ['id'],
        'FROM'   => 'glpi_notificationtemplates',
        'WHERE'  => ['comment' => 'Created by plugin printgestion'],
    ]);
    foreach ($tpls as $tpl) {
        $tpl_id = (int)$tpl['id'];
        $DB->delete('glpi_notificationtemplatetranslations', ['notificationtemplates_id' => $tpl_id]);
        $DB->delete('glpi_notificationtemplates', ['id' => $tpl_id]);
    }

    return true;
}

/**
 * Squelette HTML email-safe (CSS inline) : en-tête coloré + corps + pied de page.
 */
function plugin_printgestion_email_html(string $accent, string $title, string $bodyInner): string {
    return '<div style="margin:0;padding:24px 0;background:#f4f5f7;'
        . 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f5f7;">'
        . '<tr><td align="center">'
        . '<table role="presentation" cellpadding="0" cellspacing="0" '
        . 'style="width:600px;max-width:600px;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e7e9ec;">'
        . '<tr><td style="background:' . $accent . ';padding:22px 28px;">'
        . '<div style="color:#ffffff;font-size:12px;letter-spacing:1.5px;text-transform:uppercase;opacity:0.8;">Print Gestion</div>'
        . '<div style="color:#ffffff;font-size:21px;font-weight:700;margin-top:5px;">' . $title . '</div>'
        . '</td></tr>'
        . '<tr><td style="padding:28px;color:#2c3338;font-size:15px;line-height:1.6;">' . $bodyInner . '</td></tr>'
        . '<tr><td style="padding:16px 28px;background:#f8f9fa;border-top:1px solid #eceef0;color:#9aa0a6;font-size:12px;">'
        . 'Message automatique — Print Gestion · JCD Groupe'
        . '</td></tr>'
        . '</table></td></tr></table></div>';
}

/**
 * Habillage des mails du lien d'installation : celui des mails de signature des plugins Gestion et RP (bandeau aux couleurs
 * du menu de GLPI, carte blanche, pied facultatif). Couleurs en dur : une messagerie ne lit pas les styles de GLPI.
 */
function plugin_printgestion_client_mail_html(string $title, string $inner, string $foot = ''): string {
    return '<div style="background:#f5f7fb;padding:24px 12px;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#1d273b">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #dadfe5;border-radius:8px;overflow:hidden">'
        . '<div style="background:#2f3f64;color:#ffffff;padding:16px 24px;font-size:16px;font-weight:bold">' . $title . '</div>'
        . '<div style="padding:24px">' . $inner . '</div>'
        . ($foot !== '' ? '<div style="padding:14px 24px;background:#f5f7fb;border-top:1px solid #dadfe5;color:#5b6270;font-size:12px">' . $foot . '</div>' : '')
        . '</div></div>';
}

/**
 * Partie texte d'un gabarit, pour les messageries qui n'affichent pas le HTML : une ligne par paragraphe, sinon les
 * phrases se collent (« …téléchargement :558833Il est valable… »).
 */
function plugin_printgestion_email_text(string $html): string {
    $text = html_entity_decode(strip_tags(str_replace(['</p>', '</div>', '</tr>', '</li>', '<br>', '</td>'], ["\n", "\n", "\n", "\n", "\n", ' '], $html)), ENT_QUOTES, 'UTF-8');
    return trim((string) preg_replace('/ *\n\s*/', "\n", $text));
}

/**
 * Tableau d'informations clé/valeur stylé (CSS inline) pour le corps d'un email.
 * @param array $rows Liste de [label, valeur] (la valeur peut contenir des balises ##...##).
 */
function plugin_printgestion_email_rows(array $rows): string {
    $html = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
        . 'style="border-collapse:collapse;margin:6px 0 18px;">';
    foreach ($rows as $r) {
        $html .= '<tr>'
            . '<td style="padding:9px 14px;background:#f8f9fa;border:1px solid #eceef0;'
            . 'font-size:13px;color:#6b7280;width:42%;vertical-align:top;">' . $r[0] . '</td>'
            . '<td style="padding:9px 14px;border:1px solid #eceef0;'
            . 'font-size:14px;color:#1f2937;font-weight:600;">' . $r[1] . '</td>'
            . '</tr>';
    }
    return $html . '</table>';
}

/**
 * Définitions des gabarits par défaut (pur, sans BDD) — partagées entre
 * create_templates() et tools/generate_apercu.php (aperçu HTML).
 */
function plugin_printgestion_template_definitions(): array {
    return [
        'gabarit_planif' => [
            'name'    => 'Print Gestion - Expédition cartouche',
            'subject' => '[Print Gestion] Cartouche à expédier — ##printgestion.client## · ##printgestion.printer##',
            'html'    => plugin_printgestion_email_html('#2563eb', 'Expédition cartouche requise',
                '<p style="margin:0 0 6px;">Une cartouche est à expédier pour le client suivant :</p>'
                . plugin_printgestion_email_rows([
                    ['Client',                '##printgestion.client##'],
                    ['Imprimante',            '##printgestion.printer##'],
                    ['Toner',                 '##printgestion.toner## — ##printgestion.levelpercent##'],
                    ['Temps estimé restant',  '##printgestion.days## jours'],
                    ['Cartouche à envoyer',   '##printgestion.cartridge##'],
                    ['Contrat',               '##printgestion.contract##'],
                ])
                . '<p style="margin:0;color:#4b5563;">Merci de procéder à l\'expédition et de mettre à jour le statut dans GLPI.</p>'
            ),
        ],
        'gabarit_planif_group' => [
            'name'    => 'Print Gestion - Expédition cartouches groupée',
            'subject' => '[Print Gestion] Cartouches à expédier (##printgestion.count##) — ##printgestion.client##',
            'html'    => plugin_printgestion_email_html('#2563eb', 'Expédition de cartouches',
                plugin_printgestion_email_rows([
                    ['Client(s)',     '##printgestion.client##'],
                    ['Imprimante(s)', '##printgestion.printer##'],
                    ['Contrat',       '##printgestion.contract##'],
                ])
                . '<p style="margin:0 0 6px;font-weight:600;color:#1f2937;">Cartouches à préparer (##printgestion.count##) :</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.cartridges_list##</div>'
                . '<p style="margin:0 0 14px;color:#4b5563;">Le détail complet (code client, adresse de livraison, référence article) figure dans le <strong>fichier Gesconso joint</strong>.</p>'
                . '<p style="margin:0;color:#4b5563;">Merci de procéder aux expéditions et de mettre à jour le statut dans GLPI.</p>'
            ),
        ],
        'gabarit_achat' => [
            'name'    => 'Print Gestion - Commande cartouches (Achats)',
            'subject' => '[Print Gestion] Commande cartouches — ##printgestion.count## référence(s)',
            'html'    => plugin_printgestion_email_html('#ea580c', 'Commande cartouche requise',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 14px;"><strong>##printgestion.count## référence(s)</strong> de cartouches sont à commander'
                . ' (client(s) : ##printgestion.client##).</p>'
                . '<p style="margin:0 0 14px;">Le détail complet (code client, adresse de livraison, référence article, quantité, prix) figure dans le '
                . '<strong>fichier Gesconso joint</strong>, prêt à importer.</p>'
                . '<p style="margin:0;color:#4b5563;">Merci de passer commande via Sage.</p>'
            ),
        ],
        'gabarit_commercial' => [
            'name'    => 'Print Gestion - Information client toner',
            'subject' => '[Print Gestion] Alerte toner — ##printgestion.client##',
            'html'    => plugin_printgestion_email_html('#0891b2', 'Information toner client',
                plugin_printgestion_email_rows([
                    ['Client',            '##printgestion.client##'],
                    ['Imprimante',        '##printgestion.printer##'],
                    ['Toner',             '##printgestion.toner## — ##printgestion.levelpercent##'],
                    ['Temps estimé',      '##printgestion.days## jours'],
                    ['Statut expédition', '##printgestion.carrier## ##printgestion.tracking##'],
                ])
                // Liste détaillée — renseignée uniquement par les digests
                // (balise vide sur un envoi unitaire → bloc invisible)
                . '<div style="margin:0;color:#374151;">##printgestion.cartridges_list##</div>'
            ),
        ],
        'gabarit_suivi' => [
            'name'    => 'Print Gestion - Suivi de colis (commercial)',
            'subject' => '[Print Gestion] Cartouche expédiée — ##printgestion.client## · ##printgestion.printer##',
            'html'    => plugin_printgestion_email_html('#0891b2', 'Cartouche expédiée',
                plugin_printgestion_email_rows([
                    ['Client',          '##printgestion.client##'],
                    ['Imprimante',      '##printgestion.printer##'],
                    ['Toner',           '##printgestion.toner##'],
                    ['Transporteur',    '##printgestion.carrier##'],
                    ['Numéro de suivi', '##printgestion.tracking##'],
                ])
                . '<p style="margin:0;color:#4b5563;">La cartouche est partie ; le suivi du colis est visible dans GLPI (Print Gestion → Expéditions).</p>'
            ),
        ],
        'gabarit_rappel' => [
            'name'    => 'Print Gestion - Rappel installation cartouche',
            'subject' => '[Print Gestion] Rappel — ##printgestion.count## cartouche(s) expédiée(s) non installée(s)',
            'html'    => plugin_printgestion_email_html('#dc2626', 'Rappel installation cartouche',
                '<p style="margin:0 0 6px;">Les cartouches suivantes ont été expédiées mais n\'ont pas encore été '
                . 'détectées comme installées :</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.cartridges_list##</div>'
                . '<p style="margin:0;color:#4b5563;">Merci de vérifier l\'installation côté client.</p>'
            ),
        ],
        'gabarit_courtoisie' => [
            'name'    => 'Print Gestion - Courtoisie client (cartouche en route)',
            'subject' => 'Cartouche(s) en cours d\'envoi pour votre parc d\'impression',
            'html'    => plugin_printgestion_email_html('#16a34a', 'Cartouche(s) en cours d\'envoi',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 6px;">Nous vous informons que des cartouches vont être expédiées pour la ou les imprimantes suivantes :</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.printers_list##</div>'
                . '<p style="margin:0 0 14px;">Vous les recevrez prochainement ; merci de procéder à leur installation dès réception.</p>'
                . '<p style="margin:0;color:#4b5563;">Cordialement,</p>'
            ),
        ],
        // beta5 : alerte transférée à la planification ou au technicien depuis Alertes toner (clic droit « Transférer »).
        'gabarit_transfert' => [
            'name'    => 'Print Gestion - Alerte transférée',
            'subject' => '[Print Gestion] À prendre en charge — ##printgestion.client## · ##printgestion.printer##',
            'html'    => plugin_printgestion_email_html('#7c3aed', 'Alerte transférée',
                '<p style="margin:0 0 6px;">##printgestion.author## vous transmet cette alerte :</p>'
                . plugin_printgestion_email_rows([
                    ['Client',               '##printgestion.client##'],
                    ['Imprimante',           '##printgestion.printer##'],
                    ['Lieu',                 '##printgestion.location##'],
                    ['Consommable',          '##printgestion.toner## — ##printgestion.levelpercent##'],
                    ['Temps estimé restant', '##printgestion.days## jours'],
                    ['Cartouche',            '##printgestion.cartridge##'],
                    ['Message',              '##printgestion.comment##'],
                ])
                . '<p style="margin:0;color:#4b5563;">Plusieurs alertes transférées ensemble : ##printgestion.cartridges_list##</p>'
            ),
        ],
        // beta5 : compteurs d'un client envoyés à date fixe (Facturation → Envois programmés), fichier Excel joint.
        'gabarit_compteurs' => [
            'name'    => 'Print Gestion - Compteurs programmés',
            'subject' => '[Print Gestion] Compteurs ##printgestion.client## — ##printgestion.period##',
            'html'    => plugin_printgestion_email_html('#0891b2', 'Compteurs de la période',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 6px;">Voici les compteurs de la période pour le client suivant :</p>'
                . plugin_printgestion_email_rows([
                    ['Client',      '##printgestion.client##'],
                    ['Période',     '##printgestion.period##'],
                    ['Imprimantes', '##printgestion.count##'],
                ])
                . '<p style="margin:0 0 14px;">Le détail par imprimante est dans le <strong>fichier Excel joint</strong> : pages et coût, et les relevés de début et de fin de période dans la feuille « Compteurs ».</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.printers_list##</div>'
                . '<p style="margin:0;color:#4b5563;">Envoi automatique, réglé dans Print Gestion → Coût à la page → Envois programmés.</p>'
            ),
        ],
        // beta5 : relevé demandé au client (imprimante sans sonde), lien de saisie sans compte. Un mail par contact :
        // toutes ses imprimantes à relever, un seul lien.
        'gabarit_releve_client' => [
            'name'    => 'Print Gestion - Relevé demandé au client',
            'subject' => 'Relevé de compteurs : ##printgestion.printer##',
            'html'    => plugin_printgestion_email_html('#16a34a', 'Relevé de vos imprimantes',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 6px;">Pour assurer le suivi de votre matériel d\'impression, nous avons besoin du compteur de pages '
                . 'et du niveau des cartouches de :</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.printers_list##</div>'
                . '<p style="margin:0 0 14px;">Ils figurent sur la page d\'état de chaque imprimante.</p>'
                . '<p style="margin:0 0 18px;"><a href="##printgestion.link##" style="display:inline-block;background:#16a34a;color:#ffffff;'
                . 'padding:11px 22px;border-radius:6px;text-decoration:none;font-weight:600;">Saisir le relevé</a></p>'
                . '<p style="margin:0 0 14px;color:#4b5563;font-size:13px;">Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur : ##printgestion.link##</p>'
                . '<p style="margin:0;color:#4b5563;">Merci, et bonne journée.</p>'
            ),
        ],
        // beta5 : relevés demandés restés sans réponse (les clients à appeler), et relevés reçus avec une anomalie à
        // vérifier avant de facturer.
        'gabarit_releve_relance' => [
            'name'    => 'Print Gestion - Relevé client sans réponse',
            'subject' => '[Print Gestion] ##printgestion.count## relevé(s) client à suivre',
            'html'    => plugin_printgestion_email_html('#dc2626', 'Relevés clients à suivre',
                '<p style="margin:0 0 6px;">Ces relevés demandés aux clients appellent une action. Sans réponse : un appel au client '
                . 'permettra de le saisir (fiche de l\'imprimante → Saisir un relevé manuel). Reçu avec une anomalie : le vérifier avant de facturer.</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.printers_list##</div>'
                . '<p style="margin:0;color:#4b5563;">Sans relevé fiable, ni les alertes toner ni les compteurs de facturation ne sont justes pour elles.</p>'
            ),
        ],
        // 1.0.5 : code demandé sur la page d'un lien de téléchargement. Jamais dans le sujet : GLPI l'écrit dans son
        // journal des mails.
        'gabarit_lien_code' => [
            'name'    => 'Print Gestion - Code du lien d\'installation',
            'subject' => 'Votre code de téléchargement',
            'html'    => plugin_printgestion_client_mail_html('Votre code de téléchargement',
                '<p style="margin:0 0 12px">Voici le code à saisir sur la page d\'installation :</p>'
                . '<p style="margin:0 0 18px;text-align:center;font-size:32px;font-weight:bold;letter-spacing:8px;color:#2f3f64">##printgestion.code##</p>'
                . '<p style="margin:0;color:#5b6270;font-size:13px">Code valable 15 minutes. Si vous n\'avez rien demandé, ignorez ce message.</p>'
            ),
        ],
        // 1.0.6 : lien de téléchargement envoyé au client. Jamais dans le sujet, comme le code.
        'gabarit_lien' => [
            'name'    => 'Print Gestion - Lien d\'installation',
            'subject' => 'Installation du suivi de vos imprimantes',
            'html'    => plugin_printgestion_client_mail_html('Installation du suivi de vos imprimantes',
                '<p style="margin:0 0 12px">Bonjour,</p>'
                . '<p style="margin:0 0 6px">Ce lien installe le suivi de vos imprimantes :</p>'
                . '<p style="margin:0 0 12px;font-size:16px;font-weight:bold">##printgestion.client##</p>'
                . '<p style="margin:0 0 22px">Ouvrez-le sur le PC qui restera allumé, sur le réseau des imprimantes.</p>'
                . '<p style="margin:0 0 22px;text-align:center"><a href="##printgestion.link##" style="display:inline-block;padding:14px 30px;background:#fec95c;color:#1d273b;font-weight:bold;text-decoration:none;border-radius:6px">Ouvrir la page d\'installation</a></p>'
                . '<p style="margin:0;color:#5b6270;font-size:13px">Valable jusqu\'au ##printgestion.expires##, pour un seul PC. Un code vous sera ensuite envoyé à cette adresse. Le mot de passe administrateur du PC peut être demandé.</p>',
                '<p style="margin:0 0 6px">Vous n\'attendiez pas ce lien ? N\'installez rien.</p>'
                . '<p style="margin:0">Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :<br>##printgestion.link##</p>'
            ),
        ],
    ];
}

/**
 * Textes par défaut d'avant de gabarits dont le texte a changé : config_field => [[sujet, html], …]. Un gabarit
 * encore exactement dans l'un de ces états n'a jamais été touché par l'administrateur ; il peut recevoir le texte
 * actuel (plugin_printgestion_upgrade_default_templates()).
 */
function plugin_printgestion_template_previous_definitions(): array {
    return [
        // Jusqu'à la 1.0.3 : une imprimante par mail, lieu entre parenthèses (« (—) » quand il n'y en avait pas).
        'gabarit_releve_client' => [[
            'Relevé de votre imprimante ##printgestion.printer##',
            plugin_printgestion_email_html('#16a34a', 'Relevé de votre imprimante',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 14px;">Pour assurer le suivi de votre imprimante <strong>##printgestion.printer##</strong> (##printgestion.location##), '
                . 'nous avons besoin de son compteur de pages et du niveau de ses cartouches. Ils figurent sur la page d\'état de l\'imprimante.</p>'
                . '<p style="margin:0 0 18px;"><a href="##printgestion.link##" style="display:inline-block;background:#16a34a;color:#ffffff;'
                . 'padding:11px 22px;border-radius:6px;text-decoration:none;font-weight:600;">Saisir le relevé</a></p>'
                . '<p style="margin:0 0 14px;color:#4b5563;font-size:13px;">Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur : ##printgestion.link##</p>'
                . '<p style="margin:0;color:#4b5563;">Merci, et bonne journée.</p>'
            ),
        ]],
        // Jusqu'à la 1.0.3 : les seuls relevés sans réponse.
        'gabarit_releve_relance' => [[
            '[Print Gestion] ##printgestion.count## relevé(s) client sans réponse : à appeler',
            plugin_printgestion_email_html('#dc2626', 'Relevés sans réponse',
                '<p style="margin:0 0 6px;">Ces imprimantes sans sonde n\'ont pas reçu le relevé demandé à leur contact. '
                . 'Un appel au client permettra de le saisir (fiche de l\'imprimante → Saisir un relevé manuel) :</p>'
                . '<div style="margin:0 0 14px;color:#374151;">##printgestion.printers_list##</div>'
                . '<p style="margin:0;color:#4b5563;">Sans relevé, ni les alertes toner ni les compteurs de facturation ne sont à jour pour elles.</p>'
            ),
        ]],
        // 1.0.5 et premiers jours de la 1.0.6 : bandeau bleu « Print Gestion ».
        'gabarit_lien_code' => [[
            'Votre code de téléchargement',
            plugin_printgestion_email_html('#2563eb', 'Votre code de téléchargement',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 6px;">Voici le code à saisir sur la page de téléchargement :</p>'
                . '<p style="margin:0 0 14px;font-size:34px;font-weight:700;letter-spacing:8px;color:#1f2937;">##printgestion.code##</p>'
                . '<p style="margin:0 0 14px;">Il est valable 15 minutes.</p>'
                . '<p style="margin:0;color:#4b5563;">Si vous n\'avez rien demandé, ignorez ce message.</p>'
            ),
        ]],
        'gabarit_lien' => [[
            'Installation du suivi de vos imprimantes',
            plugin_printgestion_email_html('#2563eb', 'Installation du suivi de vos imprimantes',
                '<p style="margin:0 0 14px;">Bonjour,</p>'
                . '<p style="margin:0 0 14px;">Ce lien installe le suivi de vos imprimantes (##printgestion.client##). '
                . 'Ouvrez-le sur le PC qui restera allumé, sur le réseau des imprimantes.</p>'
                . '<p style="margin:0 0 18px;"><a href="##printgestion.link##" style="display:inline-block;background:#2563eb;color:#ffffff;'
                . 'padding:11px 22px;border-radius:6px;text-decoration:none;font-weight:600;">Ouvrir la page d\'installation</a></p>'
                . '<p style="margin:0 0 14px;color:#4b5563;font-size:13px;">Si le bouton ne fonctionne pas, copiez cette adresse dans votre navigateur : ##printgestion.link##</p>'
                . '<p style="margin:0 0 14px;">Un code vous sera ensuite envoyé à cette adresse mail. Le mot de passe administrateur du PC peut être demandé.</p>'
                . '<p style="margin:0 0 14px;">Valable jusqu\'au ##printgestion.expires##, pour un seul PC.</p>'
                . '<p style="margin:0;color:#4b5563;">Vous n\'attendiez pas ce lien ? N\'installez rien.</p>'
            ),
        ]],
    ];
}

/**
 * Gabarits du plugin jamais modifiés par l'administrateur (sujet et texte encore exactement ceux d'une version
 * d'avant) : ils reçoivent le texte actuel. Un gabarit retouché, lui, n'est jamais réécrit. Appelée par « Mettre à
 * jour » (plugin_printgestion_create_templates()) et avant le premier envoi des circuits concernés.
 *
 * @return int gabarits mis à jour
 */
function plugin_printgestion_upgrade_default_templates(): int {
    global $DB;

    $current = plugin_printgestion_template_definitions();
    $updated = 0;
    foreach (plugin_printgestion_template_previous_definitions() as $config_field => $versions) {
        if (!isset($current[$config_field])) {
            continue;
        }
        $tpl = $current[$config_field];
        foreach ($DB->request([
            'SELECT'     => ['tr.id', 'tr.subject', 'tr.content_html'],
            'FROM'       => 'glpi_notificationtemplatetranslations AS tr',
            'INNER JOIN' => ['glpi_notificationtemplates AS t' => ['ON' => ['tr' => 'notificationtemplates_id', 't' => 'id']]],
            'WHERE'      => ['t.name' => $tpl['name'], 't.comment' => 'Created by plugin printgestion', 'tr.language' => 'fr_FR'],
        ]) as $row) {
            foreach ($versions as [$subject, $html]) {
                if ((string) $row['subject'] === $subject && (string) $row['content_html'] === $html) {
                    $DB->update('glpi_notificationtemplatetranslations', [
                        'subject'      => $tpl['subject'],
                        'content_text' => plugin_printgestion_email_text($tpl['html']),
                        'content_html' => $tpl['html'],
                    ], ['id' => (int) $row['id']]);
                    $updated++;
                    break;
                }
            }
        }
    }
    return $updated;
}

/**
 * Crée les gabarits de notifications par défaut (pattern plugin Gestion), seulement ceux qui manquent :
 * un gabarit existant n'est jamais réécrit. Les IDs sont stockés dans glpi_plugin_printgestion_configs (id=1).
 */
function plugin_printgestion_create_templates() {
    global $DB;

    if (!$DB->tableExists('glpi_plugin_printgestion_configs')) {
        return;
    }

    $templates = plugin_printgestion_template_definitions();
    // Objet dont chaque gabarit notifie les événements : c'est ce type que GLPI montre dans « Balises disponibles ».
    $types     = PluginPrintgestionNotify::getTemplateTypes();

    $config_updates = [];

    foreach ($templates as $config_field => $tpl) {
        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_notificationtemplates',
            'WHERE'  => ['name' => $tpl['name'], 'comment' => 'Created by plugin printgestion'],
            'LIMIT'  => 1,
        ])->current();

        if (is_array($existing) && !empty($existing['id'])) {
            // Gabarit existant : jamais réécrit. Sujet et contenu appartiennent à l'administrateur dès l'installation,
            // une mise à jour du plugin ne défait pas ses modifications ; seul l'identifiant est repris dans la
            // configuration. Un gabarit supprimé est recréé avec le texte par défaut.
            $tpl_id = (int)$existing['id'];
            // Type d'objet : celui du circuit (anciennes versions : 'Printer', puis 'Ticket' faute de cible).
            if (isset($types[$config_field])) {
                $DB->update('glpi_notificationtemplates', ['itemtype' => $types[$config_field]], ['id' => $tpl_id, 'NOT' => ['itemtype' => $types[$config_field]]]);
            }
            $config_updates[$config_field] = $tpl_id;
            continue;
        }

        $DB->insert('glpi_notificationtemplates', [
            'name'          => $tpl['name'],
            'itemtype'      => $types[$config_field] ?? 'Ticket',
            'comment'       => 'Created by plugin printgestion',
            'css'           => '',
            'date_creation' => date('Y-m-d H:i:s'),
            'date_mod'      => date('Y-m-d H:i:s'),
        ]);
        $tpl_id = (int)$DB->insertId();

        $DB->insert('glpi_notificationtemplatetranslations', [
            'notificationtemplates_id' => $tpl_id,
            'language'                 => 'fr_FR',
            'subject'                  => $tpl['subject'],
            'content_text'             => plugin_printgestion_email_text($tpl['html']),
            'content_html'             => $tpl['html'],
        ]);

        $config_updates[$config_field] = $tpl_id;
    }

    if (!empty($config_updates)) {
        $DB->update('glpi_plugin_printgestion_configs', $config_updates, ['id' => 1]);
    }
    // Gabarits encore dans leur texte d'origine : le texte actuel (relevés demandés groupés par contact).
    plugin_printgestion_upgrade_default_templates();
}

/**
 * Hook AUTOINVENTORY_INFORMATION (Printer) : sonde responsable dans la carte native « Informations d'inventaire ».
 */
function plugin_printgestion_printer_probe_card($item): void {
    PluginPrintgestionPrinteragent::showInInventoryCard($item);
    // Bloc « Informations d'inventaire manuel » dans la même carte, après la sonde responsable.
    PluginPrintgestionManualreading::showInInventoryCard($item);
}

/**
 * Hook POST_ITEM_FORM : sonde responsable sous le formulaire d'une imprimante, quand la carte native n'est pas
 * affichée à l'utilisateur.
 */
function plugin_printgestion_printer_probe_form($params): void {
    PluginPrintgestionPrinteragent::showAfterForm(is_array($params) ? $params : []);
    // Carte « Informations d'inventaire manuel » : imprimante sans inventaire réseau, ou déjà relevée à la main.
    PluginPrintgestionManualreading::showAfterForm(is_array($params) ? $params : []);
}

/**
 * Hook getAddSearchOptionsNew : les colonnes du plugin sur les Agents (sonde, contact, conformité, imprimantes
 * collectées, mise à jour déclarée, dernier inventaire réseau) et sur les Imprimantes (état de la collecte, dates,
 * sonde), dans les listes natives de GLPI comme dans celles du module. Rien quand le module est éteint, rien
 * pendant une installation ou un retrait du plugin.
 */
function plugin_printgestion_getAddSearchOptionsNew($itemtype) {
    try {
        // Les types dédiés du module (PluginPrintgestionSonde, PluginPrintgestionPrintercollect) les portent déjà dans
        // leurs rawSearchOptions, sans groupe : ici les listes natives seulement.
        if ($itemtype === 'Agent' && PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            return PluginPrintgestionAgentview::getOptionsForAgents();
        }
        if ($itemtype === 'Printer' && PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            return PluginPrintgestionCollectview::getOptionsForPrinters();
        }
    } catch (Throwable $e) {
        // Plugin en cours d'installation ou de retrait : pas de colonne, plutôt qu'une liste native cassée.
    }
    return [];
}

/**
 * Hook use_massive_action : « Déplacer vers… » sur les agents et les sondes du module (droits vérifiés par la classe).
 */
function plugin_printgestion_MassiveActions($itemtype) {
    try {
        return PluginPrintgestionProbemove::getMassiveActions((string) $itemtype);
    } catch (Throwable $e) {
        // Plugin en cours d'installation ou de retrait : pas d'action, plutôt qu'une liste native cassée.
        return [];
    }
}

/**
 * Hook addWhere : filtre « Script de sonde » des listes d'agents (native et du module) et « État » de la liste des alertes
 * d'imprimantes, dont la valeur est calculée. Chaîne vide pour toute autre colonne : le moteur natif continue.
 */
function plugin_printgestion_addWhere($link, $nott, $itemtype, $ID, $val, $searchtype) {
    if ($itemtype === 'PluginPrintgestionPrinterevent' && (int) $ID === PluginPrintgestionPrinterevent::OPTION_STATE) {
        return PluginPrintgestionPrinterevent::stateWhereSql((string) $val, (string) $searchtype, (bool) $nott);
    }
    return (int) $ID === PluginPrintgestionAgentview::OPTION_SCRIPT && in_array($itemtype, ['Agent', 'PluginPrintgestionSonde'], true)
        ? PluginPrintgestionProbekey::scriptWhereSql((string) $val, (string) $searchtype, (bool) $nott)
        : '';
}

/**
 * Hook giveItem : cellules d'« Alertes toner » (barre du niveau, client court, icônes avec bulle). Chaîne vide : GLPI
 * affiche la valeur comme d'habitude.
 */
function plugin_printgestion_giveItem($itemtype, $ID, $data, $num) {
    // Alertes imprimantes : le client court seulement (option 80).
    return $itemtype === 'PluginPrintgestionAlertview' || ($itemtype === 'PluginPrintgestionPrinterevent' && (int) $ID === 80)
        ? PluginPrintgestionTonercell::giveItem((int) $ID, (array) $data, (string) $num)
        : '';
}

/** Hook addOrderBy : « Jours restants » d'« Alertes toner », lignes sans estimation en dernier. Chaîne vide : tri natif. */
function plugin_printgestion_addOrderBy($itemtype, $ID, $order, $key = '') {
    return $itemtype === 'PluginPrintgestionAlertview' && (int) $ID === 5
        ? PluginPrintgestionAlertview::daysOrderSql((string) $order)
        : '';
}

/**
 * Hook POST_SHOW_TAB : sous le contenu natif des onglets « Cartouches » (Cartridge) et « Compteurs de pages »
 * (PrinterLog) d'une imprimante, le bouton « Saisir un relevé manuel » et l'historique des relevés.
 */
/**
 * Hook PRE_SHOW_TAB : bouton « Historique des cartouches » en haut de l'onglet natif « Cartouches » d'une imprimante
 * (droits et module revérifiés par PluginPrintgestionTonerchart).
 */
function plugin_printgestion_pre_show_tab($params): void {
    $item    = is_array($params) ? ($params['item'] ?? null) : null;
    $options = is_array($params) ? (array) ($params['options'] ?? []) : [];
    if ($item instanceof Printer && (string) ($options['itemtype'] ?? '') === 'Cartridge') {
        PluginPrintgestionTonerchart::renderButton($item);
    }
}

function plugin_printgestion_post_show_tab($params): void {
    $item    = is_array($params) ? ($params['item'] ?? null) : null;
    $options = is_array($params) ? (array) ($params['options'] ?? []) : [];
    if ($item instanceof Printer && (int) $item->getID() > 0
        && in_array((string) ($options['itemtype'] ?? ''), ['Cartridge', 'PrinterLog'], true)) {
        PluginPrintgestionManualreading::renderForTab($item);
    }
    // 1.0.3 : sous « Cartouches », ce que le relevé de la sonde a ajouté et ce que veut dire un « WARNING ».
    if ($item instanceof Printer && (int) $item->getID() > 0 && (string) ($options['itemtype'] ?? '') === 'Cartridge'
        && PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
        PluginPrintgestionPrinterstatus::renderCartridgeNote($item);
    }
}
