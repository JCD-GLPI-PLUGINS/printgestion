<?php
/**
 * Print Gestion — hook.php
 * Install / uninstall : délègue aux classes inc/*.class.php (pattern plugin Gestion).
 */

function plugin_printgestion_install() {
    // Chargement explicite des classes utiles à l'installation : l'ordre
    // d'exécution ne dépend plus de l'ordre alphabétique des fichiers de inc/.
    foreach (['schema', 'config', 'mailtemplate', 'snmpmapping', 'reminder', 'profile', 'notificationtargetdemande', 'agentsetting', 'agentalert', 'notificationtargetagentalert', 'purchaseorder', 'notificationtargetpurchaseorder', 'logger', 'entityscope', 'alertview', 'dependencies'] as $name) {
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
    // beta3 : forfait mensuel propre à une imprimante, et son montant sur la période dans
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

    // Gabarits de mail du plugin (un texte modifié n'est jamais réécrit), puis les notifications natives de ses circuits (idempotent).
    PluginPrintgestionNotify::ensureSchema();
    plugin_printgestion_create_templates();
    PluginPrintgestionNotify::install();

    // Notifications natives des demandes d'envoi (créées inactives, idempotent).
    PluginPrintgestionNotificationTargetDemande::install();

    // Notifications natives des alertes de sondes (créées inactives, idempotent).
    PluginPrintgestionNotificationTargetAgentalert::install();

    // Notification native des commandes non transmises aux Achats (créée active, idempotent).
    PluginPrintgestionNotificationTargetPurchaseorder::install();

    // Modèle supprimé ou vidé : remis avec le texte du plugin et relié à sa notification.
    PluginPrintgestionNotify::repairTemplates();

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
 * Valeur d'une ligne de mail qui peut être vide : la balise, sinon $empty (condition native des modèles de GLPI). Pas de
 * ligne creuse, et le modèle reste entier quand il est retouché dans l'éditeur.
 */
function plugin_printgestion_mail_value(string $tag, string $empty): string {
    return "##IF{$tag}####{$tag}####ENDIF{$tag}####ELSE{$tag}##{$empty}##ENDELSE{$tag}##";
}

/**
 * Les modèles de mail du plugin (pur, sans BDD) : nom, sujet, texte, empreintes des textes livrés avant. Seule source des
 * textes ; PluginPrintgestionNotify::mailDefs() y ajoute ce qui est en base. Clé « gabarit_* » : champ de la configuration
 * où create_templates() range le numéro du modèle ; les autres clés sont l'événement notifié (modèle créé par sa cible).
 *
 * « previous » : PluginPrintgestionMailtemplate::fingerprint() de CHAQUE texte livré un jour. Changer un texte : y ajouter
 * l'empreinte de l'ancien, sinon les bases déjà installées le gardent.
 */
function plugin_printgestion_template_definitions(): array {
    $m     = PluginPrintgestionMailtemplate::class;
    $hello = $m::p('Bonjour,');
    $bye   = $m::p('Cordialement,');
    // Partie absente quand la balise est vide (condition native des modèles de GLPI).
    $if    = static fn(string $tag, string $html): string => "##IF{$tag}##{$html}##ENDIF{$tag}##";
    $list  = static fn(string $loop, string $line): string => $m::block(
        "<ul style=\"margin:0;padding-left:20px\">##FOREACH{$loop}##<li style=\"margin:0 0 4px\">{$line}</li>##ENDFOREACH{$loop}##</ul>"
    );
    // « N/A » : l'imprimante n'a pas encore d'estimation.
    $days = '##IFprintgestion.days=N/A##Non estimé##ENDIFprintgestion.days####ELSEprintgestion.days####printgestion.days## jours##ENDELSEprintgestion.days##';
    // Demandes d'envoi : la demande, ses lignes, le bouton.
    $demande = $m::rows([
        ['Demande', '##demande.name## (n° ##demande.id##)'],
        ['Statut', '##demande.status##'],
        ['Client', '##demande.entity##'],
        ['Livraison', '##demande.deliverymode####IFdemande.site##, ##demande.site####ENDIFdemande.site##'],
    ])
        . $list('lines', '##line.printer## — ##line.toner## — ##line.cartridge## × ##line.quantity## (##line.contract##)')
        . $m::button('Ouvrir la demande', '##demande.url##');

    return [
        'gabarit_planif' => [
            'name'     => 'Print Gestion - Expédition cartouche',
            'subject'  => '[Print Gestion] Cartouche à expédier — ##printgestion.client## · ##printgestion.printer##',
            'html'     => $m::frame('Cartouche à expédier', $m::rows([
                ['Client', '##printgestion.client##'],
                ['Imprimante', '##printgestion.printer##'],
                ['Toner', '##printgestion.toner##, ##printgestion.levelpercent##'],
                ['Temps restant', $days],
                ['Cartouche', '##printgestion.cartridge##'],
                ['Contrat', plugin_printgestion_mail_value('printgestion.contract', 'Aucun')],
            ])
                . $m::p('Après l\'envoi, mettez à jour le statut dans GLPI.')),
            'previous' => ['8c8e8045814f13ab12d79d362e308976b0b00475', 'd3041659ac5cd72c309c8a6ed77cb31a6ad48ba0'],
        ],
        'gabarit_planif_group' => [
            'name'     => 'Print Gestion - Expédition cartouches groupée',
            'subject'  => '[Print Gestion] Cartouches à expédier (##printgestion.count##) — ##printgestion.client##',
            'html'     => $m::frame('Cartouches à expédier', $m::rows([
                ['Client', '##printgestion.client##'],
                ['Imprimante', '##printgestion.printer##'],
                ['Cartouches à préparer', '##printgestion.count##'],
            ])
                . $if('printgestion.contract', $m::p('Contrat : ##printgestion.contract##'))
                . $m::block('##printgestion.cartridges_list##')
                . $m::p('Le détail (code client, adresse de livraison, référence article) est dans le <b>fichier Gesconso joint</b>.')
                . $m::p('Après les envois, mettez à jour le statut dans GLPI.')),
            'previous' => ['756906074ec586c5c86872274362e78c20672a79', '12b8a375a8e72795e14a84c374f49c7861f6d2dc'],
        ],
        'gabarit_achat' => [
            'name'     => 'Print Gestion - Commande cartouches (Achats)',
            'subject'  => '[Print Gestion] Commande cartouches — ##printgestion.count## référence(s)',
            'html'     => $m::frame('Cartouches à commander', $hello
                . $m::p('##IFprintgestion.count=1##<b>1 référence</b> est##ENDIFprintgestion.count####ELSEprintgestion.count##<b>##printgestion.count## références</b> sont##ENDELSEprintgestion.count## à commander pour ##printgestion.client##.')
                . $m::p('Le détail est dans le <b>fichier Gesconso joint</b>, prêt à importer.')
                . $m::p('Merci de passer la commande dans Sage.')),
            'previous' => ['601370fb3b5a1cc59879f0e5a7c6ee1cd11079cb'],
        ],
        'gabarit_commercial' => [
            'name'     => 'Print Gestion - Information client toner',
            'subject'  => '[Print Gestion] Alerte toner — ##printgestion.client##',
            'html'     => $m::frame('Alerte toner', $m::rows([
                ['Client', '##printgestion.client##'],
                ['Imprimante', '##printgestion.printer##'],
                ['Toner', '##printgestion.toner##, ##printgestion.levelpercent##'],
                ['Temps restant', $days],
            ])
                // La liste n'est remplie que pour plusieurs alertes.
                . $if('printgestion.cartridges_list', $m::block('##printgestion.cartridges_list##'))),
            'previous' => ['44626d3994c3c34353be34f9f565d605c321ea8a', 'b6c4ffccec53ed517051504c78cf9c9dccc48f68'],
        ],
        'gabarit_suivi' => [
            'name'     => 'Print Gestion - Suivi de colis (commercial)',
            'subject'  => '[Print Gestion] Cartouche expédiée — ##printgestion.client## · ##printgestion.printer##',
            'html'     => $m::frame('Cartouche expédiée', $m::rows([
                ['Client', '##printgestion.client##'],
                ['Imprimante', '##printgestion.printer##'],
                ['Toner', '##printgestion.toner##'],
                ['Transporteur', plugin_printgestion_mail_value('printgestion.carrier', 'Non renseigné')],
                ['Numéro de suivi', plugin_printgestion_mail_value('printgestion.tracking', 'Non renseigné')],
            ])
                . $m::p('La cartouche est partie. Le suivi du colis est dans GLPI : Print Gestion → Expéditions.')),
            'previous' => ['f0aa1523e60be58dcc570db4ccbb3129e9a52b7e'],
        ],
        'gabarit_rappel' => [
            'name'     => 'Print Gestion - Rappel installation cartouche',
            'subject'  => '[Print Gestion] Rappel — ##printgestion.count## cartouche(s) expédiée(s) non installée(s)',
            'html'     => $m::frame('Cartouches non installées', $m::p('Ces cartouches sont parties, mais leur installation n\'est pas encore détectée :')
                . $m::block('##printgestion.cartridges_list##')
                . $m::p('Merci de vérifier l\'installation chez le client.')),
            'previous' => ['d4445ec1d68a17f5d269636676c5b4fe8398bd72'],
        ],
        'gabarit_courtoisie' => [
            'name'     => 'Print Gestion - Courtoisie client (cartouche en route)',
            'subject'  => 'Cartouche(s) en cours d\'envoi pour votre parc d\'impression',
            'html'     => $m::frame('Cartouches en cours d\'envoi', $hello
                . $m::p('Des cartouches vont être expédiées pour :')
                . $m::block('##printgestion.printers_list##')
                . $m::p('Merci de les installer dès réception.')
                . $bye),
            'previous' => ['0932a9b7ae03ba4b3cdec360082b8ac4cf395602'],
        ],
        // Alerte transférée à la planification ou au technicien (clic droit « Transférer ») : une seule, son détail ;
        // plusieurs, leur liste.
        'gabarit_transfert' => [
            'name'     => 'Print Gestion - Alerte transférée',
            'subject'  => '[Print Gestion] À prendre en charge — ##printgestion.client## · ##printgestion.printer##',
            'html'     => $m::frame('Alerte transférée', '##IFprintgestion.count=1##'
                . $m::p('<b>##printgestion.author##</b> vous transmet cette alerte :')
                . $m::rows([
                    ['Client', '##printgestion.client##'],
                    ['Imprimante', '##printgestion.printer##'],
                    ['Lieu', '##printgestion.location##'],
                    ['Consommable', '##printgestion.toner##, ##printgestion.levelpercent##'],
                    ['Temps restant', $days],
                    ['Cartouche', '##printgestion.cartridge##'],
                ])
                . '##ENDIFprintgestion.count####ELSEprintgestion.count##'
                . $m::p('<b>##printgestion.author##</b> vous transmet ces alertes :')
                . $m::block('##printgestion.cartridges_list##')
                . '##ENDELSEprintgestion.count##'
                // « — » : pas de message.
                . '##IFprintgestion.comment=—####ENDIFprintgestion.comment####ELSEprintgestion.comment##' . $m::rows([['Message', '##printgestion.comment##']]) . '##ENDELSEprintgestion.comment##'),
            'previous' => ['873e54943f36f07bee72d29a1f18fdf31b540b3d', '6c94b21ac2fab7a562d55e93b1c66dbe1b9f13ef'],
        ],
        // Compteurs d'un client envoyés à date fixe (Coût à la page → Envois programmés), fichier Excel joint.
        'gabarit_compteurs' => [
            'name'     => 'Print Gestion - Compteurs programmés',
            'subject'  => '[Print Gestion] Compteurs ##printgestion.client## — ##printgestion.period##',
            'html'     => $m::frame('Compteurs de la période', $hello
                . $m::p('Voici les compteurs de la période, dans le <b>fichier Excel joint</b>.')
                . $m::rows([
                    ['Client', '##printgestion.client##'],
                    ['Période', '##printgestion.period##'],
                    ['Imprimantes', '##printgestion.count##'],
                ])
                . $m::block('##printgestion.printers_list##')
                . $m::p('Le fichier donne les pages et le coût de chaque imprimante. Les relevés de début et de fin de période sont dans la feuille « Compteurs ».')
                . $bye
                . $m::small('Envoi automatique, réglé dans Print Gestion → Coût à la page → Envois programmés.')),
            'previous' => ['30286ca14f6c9d14cc0944019fbf12864a81b931', 'c84bf5c6c82c35a73dfed1c5014e75c8c0767b99'],
        ],
        // Relevé demandé au client (imprimante sans sonde) : un mail par contact, un seul lien de saisie, sans compte.
        'gabarit_releve_client' => [
            'name'     => 'Print Gestion - Relevé demandé au client',
            'subject'  => 'Relevé de compteurs : ##printgestion.printer##',
            'html'     => $m::frame('Relevé de vos imprimantes', $hello
                . $m::p('Nous avons besoin du compteur de pages et du niveau des cartouches de :')
                . $m::block('##printgestion.printers_list##')
                . $m::button('Saisir le relevé', '##printgestion.link##')
                . $m::small('Ces chiffres figurent sur la page d\'état de chaque imprimante.'), $m::linkFoot('##printgestion.link##')),
            'previous' => ['4cd2fc1bcd32ee08c7f87e7ba194956cc6af3a6d', '05fa2acc0952d8046801a49058d6881ba27c88d9'],
        ],
        // Relevés demandés restés sans réponse, et relevés reçus avec une anomalie à vérifier avant de facturer.
        'gabarit_releve_relance' => [
            'name'     => 'Print Gestion - Relevé client sans réponse',
            'subject'  => '[Print Gestion] ##printgestion.count## relevé(s) client à suivre',
            'html'     => $m::frame('Relevés clients à suivre', $m::p('Ces relevés demandés aux clients sont à suivre :')
                . $m::block('##printgestion.printers_list##')
                . $m::p('<b>Sans réponse :</b> appelez le client, puis saisissez le relevé (fiche de l\'imprimante → Saisir un relevé manuel).')
                . $m::p('<b>Avec une anomalie :</b> vérifiez le relevé avant de facturer.')
                . $m::small('Sans relevé fiable, les alertes toner et les compteurs de facturation de ces imprimantes ne sont pas justes.')),
            'previous' => ['b70efd72144d2111942ab14ff0262f7ca6d58d16', '1810f74e4586598364a9516b0dc1dcda2ab4a0d8'],
        ],
        // Code demandé sur la page d'un lien de téléchargement. Jamais dans le sujet : GLPI l'écrit dans son journal des mails.
        'gabarit_lien_code' => [
            'name'     => 'Print Gestion - Code du lien d\'installation',
            'subject'  => 'Votre code de téléchargement',
            'html'     => $m::frame('Votre code de téléchargement', $m::p('Voici le code à saisir sur la page d\'installation :')
                . $m::code('##printgestion.code##')
                . $m::small('Code valable 15 minutes. Si vous n\'avez rien demandé, ignorez ce message.')),
            'previous' => ['54b86b1eaca057dda57fe27a8ffed021dda1fa8e', '7749de67a8a4e4ea0bc1d20755276566e3a65439'],
        ],
        // Lien de téléchargement envoyé au client. Jamais dans le sujet, comme le code.
        'gabarit_lien' => [
            'name'     => 'Print Gestion - Lien d\'installation',
            'subject'  => 'Installation du suivi de vos imprimantes',
            'html'     => $m::frame('Installation du suivi de vos imprimantes', $hello
                . $m::p('Ce lien installe le suivi de vos imprimantes :')
                . $m::strong('##printgestion.client##')
                . $m::p('Ouvrez-le sur le PC qui restera allumé, sur le réseau des imprimantes.')
                . $m::button('Ouvrir la page d\'installation', '##printgestion.link##')
                . $m::small('Valable jusqu\'au ##printgestion.expires##, pour un seul PC. Un code vous sera ensuite envoyé à cette adresse. Le mot de passe administrateur du PC peut être demandé.'),
                'Vous n\'attendiez pas ce lien ? N\'installez rien.<br>' . $m::linkFoot('##printgestion.link##')),
            'previous' => ['ff036e1d13aa5f5bf87ecbe59ab2d6193d9578dd', 'a02ac8dcffa40c332fcba69bc1bc3f5dc43a3b1e'],
        ],
        'demande_proposed' => [
            'name'     => 'Print Gestion - Demande d\'envoi proposée',
            'subject'  => '[Print Gestion] Demande d\'envoi à valider — ##demande.entity## (##demande.lines.count## ligne(s))',
            'html'     => $m::frame('Demande d\'envoi à valider', $m::p('Cette demande de consommables vient des alertes toner. Elle attend votre validation.') . $demande),
            'previous' => ['aedc1792a5a0a19dce849c0ae82fce56668f6739'],
        ],
        'demande_stale' => [
            'name'     => 'Print Gestion - Demande d\'envoi en attente',
            'subject'  => '[Print Gestion] Relance : demande n° ##demande.id## ##demande.status## depuis ##demande.days## jour(s)',
            'html'     => $m::frame('Demande d\'envoi en attente', $m::p('Cette demande attend depuis <b>##demande.days## jour(s)</b>. Tant qu\'elle n\'est ni exportée ni annulée, ses cartouches ne peuvent pas être commandées.') . $demande),
            'previous' => ['038a01951543649359ad5afbc4e7f4ad237bc989'],
        ],
        'demande_exported' => [
            'name'     => 'Print Gestion - Demande d\'envoi exportée',
            'subject'  => '[Print Gestion] Demande n° ##demande.id## envoyée aux Achats — ##demande.entity##',
            'html'     => $m::frame('Demande envoyée aux Achats', $m::p('Cette demande est partie aux Achats. Le fichier Gesconso est archivé sur la demande.') . $demande),
            'previous' => ['2c1bf33c3cd315efcfbcd3df8a5d58277f4de39e'],
        ],
        // Alertes de sondes : une notification par entité, ou un résumé de plusieurs entités.
        'agent_silent' => [
            'name'     => 'Print Gestion - Sonde GLPI Agent sans contact',
            'subject'  => '[Print Gestion] ##probes.count## sonde(s) sans contact : ##alert.entity##',
            'html'     => $m::frame('Sondes sans contact', $m::p('Ces sondes de <b>##alert.entity##</b> ne contactent plus GLPI (seuil : ##alert.days## jours) :')
                . $list('probes', '<a href="##probe.url##">##probe.name##</a> (##probe.entity##) — PC hôte ##probe.host## — dernier contact : ##probe.lastcontact## — GLPI Agent ##probe.version##')
                . $if('probes.more', $m::p('##probes.more##'))
                . $m::p('Tant qu\'une sonde ne contacte pas GLPI, les imprimantes de son site ne sont plus relevées et aucune alerte toner ne part.')
                . $m::p('Causes habituelles : PC éteint, remplacé ou débranché du réseau, service GLPI Agent arrêté, accès au serveur GLPI bloqué. Plusieurs sondes à la fois : cherchez une cause commune (fermeture, coupure réseau).')),
            'previous' => ['be1e73dbecbf497b77e261a484300b3767081996', 'aff978ea3399cb96ed772d497696b6afd5b0a7c6'],
        ],
        'printer_silent' => [
            'name'     => 'Print Gestion - Imprimantes qui ne remontent plus',
            'subject'  => '[Print Gestion] ##printers.count## imprimante(s) ne remontent plus : ##alert.entity##',
            'html'     => $m::frame('Imprimantes qui ne remontent plus', $m::p('Chez <b>##alert.entity##</b>, ces imprimantes ne remontent plus alors que leur sonde contacte GLPI (seuil : ##alert.days## jours) :')
                . $list('printers', '<a href="##printer.url##">##printer.name##</a>##IFprinter.ip## (##printer.ip##)##ENDIFprinter.ip## — ##printer.entity## — ##printer.reason## — dernier inventaire réseau : ##printer.lastinventory## — sonde ##printer.probe##')
                . $if('printers.more', $m::p('##printers.more##'))
                . $m::p('Causes habituelles : imprimante éteinte ou remplacée, adresse IP changée, SNMP désactivé ou communauté modifiée. Une imprimante qui ne remonte plus ne déclenche aucune alerte toner.')
                . $m::button('Contrôle de la remontée', '##collect.url##')),
            'previous' => ['3d358bf0ae0f3594328342a2c74609b7a637f2b3', '69fc688c8b57119a4a32225e7dfce8a1d36ab5af'],
        ],
        'probe_error' => [
            'name'     => 'Print Gestion - Erreur rencontrée sur une sonde',
            'subject'  => '[Print Gestion] ##probes.count## sonde(s) en erreur : ##alert.entity##',
            'html'     => $m::frame('Sondes en erreur', $m::p('Ces sondes de <b>##alert.entity##</b> sont en « Erreur rencontrée » :')
                . $list('errors', '<b>##error.probe##</b> — ##error.where## : ##error.why## (depuis le ##error.since##)')
                . $if('errors.more', $m::p('##errors.more##'))
                . $m::p('Une erreur se referme d\'elle-même quand sa cause disparaît. La page de chaque sonde dit où, pourquoi et depuis quand, avec le détail technique :')
                . $list('probes', '<a href="##probe.url##">##probe.name##</a> (##probe.entity##)')
                . $if('probes.more', $m::p('##probes.more##'))),
            'previous' => ['89083d4483afc123fa12a65e988e56bd1c99e816', '5d4ce0962219843833e1c98ab3fcff1acc37ebb8'],
        ],
        'purchaseorder_not_sent' => [
            'name'     => 'Print Gestion - Commande non transmise aux Achats',
            'subject'  => '[Print Gestion] Commande non transmise aux Achats depuis ##order.hours## h (##order.lines## ligne(s))',
            'html'     => $m::frame('Commande non transmise aux Achats', $m::p('Cette commande de cartouches est enregistrée dans GLPI, mais elle n\'a pas été transmise aux Achats.')
                . $m::p('Ses cartouches restent verrouillées : sans renvoi, elles ne seront ni commandées ni proposées à nouveau.')
                . $m::rows([
                    ['Enregistrée le', '##order.date##'],
                    ['Par', '##order.author##'],
                    ['Origine', '##order.source##, ##order.lines## ligne(s)'],
                    ['Tentatives d\'envoi', '##order.attempts##'],
                    ['Dernière erreur', plugin_printgestion_mail_value('order.error', 'Aucune')],
                ])
                . $m::p('Dans l\'écran Expéditions, cliquez sur « Renvoyer aux Achats ».')
                . $m::button('Ouvrir les expéditions', '##order.url##')),
            'previous' => ['310f23c2f9fa1b1cb2d1b6747d02ea123b602606'],
        ],
    ];
}

/**
 * Modèles du plugin encore dans un texte livré avant, jamais modifiés par l'administrateur : ils reçoivent le texte actuel,
 * sur place. Un modèle retouché n'est jamais réécrit. Appelée par « Mettre à jour » (plugin_printgestion_create_templates())
 * et avant l'envoi des relevés demandés.
 *
 * @return int modèles mis à jour
 */
function plugin_printgestion_upgrade_default_templates(): int {
    return PluginPrintgestionNotify::upgradeTemplates();
}

/**
 * Crée les gabarits de notifications par défaut (pattern plugin Gestion), seulement ceux qui manquent, puis met à jour
 * ceux jamais modifiés : un texte de l'administrateur n'est jamais réécrit. Les IDs sont stockés dans glpi_plugin_printgestion_configs (id=1).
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
        if (!isset($types[$config_field])) {
            continue; // modèle d'un événement, créé par sa cible avec sa notification
        }
        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_notificationtemplates',
            'WHERE'  => ['name' => $tpl['name'], 'comment' => 'Created by plugin printgestion'],
            'LIMIT'  => 1,
        ])->current();

        if (is_array($existing) && !empty($existing['id'])) {
            // Gabarit existant : un texte modifié par l'administrateur n'est jamais réécrit, seul l'identifiant est repris
            // dans la configuration (texte d'origine : plus bas). Un gabarit supprimé est recréé avec le texte par défaut.
            $tpl_id = (int)$existing['id'];
            // Type d'objet : celui du circuit (anciennes versions : 'Printer', puis 'Ticket' faute de cible).
            $DB->update('glpi_notificationtemplates', ['itemtype' => $types[$config_field]], ['id' => $tpl_id, 'NOT' => ['itemtype' => $types[$config_field]]]);
            $config_updates[$config_field] = $tpl_id;
            continue;
        }

        $tpl_id = PluginPrintgestionMailtemplate::create($tpl['name'], $types[$config_field], PluginPrintgestionNotify::COMMENT, $tpl + ['text' => PluginPrintgestionMailtemplate::text($tpl['html'])]);
        if ($tpl_id > 0) {
            $config_updates[$config_field] = $tpl_id;
        }
    }

    if (!empty($config_updates)) {
        $DB->update('glpi_plugin_printgestion_configs', $config_updates, ['id' => 1]);
    }
    // Gabarits encore dans un texte livré avant : le texte actuel, pour tous les modèles du plugin.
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
 * (droits et module revérifiés par PluginPrintgestionTonerchart) ; en haut de l'onglet natif « Coûts » d'un contrat, le coût
 * à la page et les forfaits mensuels (droits et module revérifiés par PluginPrintgestionContractrate).
 */
function plugin_printgestion_pre_show_tab($params): void {
    $item    = is_array($params) ? ($params['item'] ?? null) : null;
    $options = is_array($params) ? (array) ($params['options'] ?? []) : [];
    if ($item instanceof Printer && (string) ($options['itemtype'] ?? '') === 'Cartridge') {
        PluginPrintgestionTonerchart::renderButton($item);
    }
    if ($item instanceof Contract && (string) ($options['itemtype'] ?? '') === 'ContractCost') {
        PluginPrintgestionContractrate::showInCosts($item);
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
