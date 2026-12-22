<?php
/**
 * PluginPrintgestionReminder — tâches cron GLPI (pattern plugin Gestion).
 *
 * 4 tâches :
 *   - PrintgestionSnapshotReadings : snapshot + détection changements cartouches
 *   - PrintgestionCheckAlerts      : calcul alertes intelligent + envoi mails + rappels installation
 *   - PrintgestionTrackingUpdate   : (Phase 3) maj suivi transporteurs + BL plugin Gestion
 *   - PrintgestionProposeDemandes  : demandes d'envoi proposées à partir des alertes
 *                                    (enregistrée désactivée)
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionReminder extends CommonGLPI {

    static string $rightname = 'plugin_printgestion_dashboard';

    static function getTypeName($nb = 0) {
        return _n('Tâche cron Print Gestion', 'Tâches cron Print Gestion', $nb, 'printgestion');
    }

    static function cronInfo($name) {
        switch ($name) {
            case 'PrintgestionSnapshotReadings':
                return ['description' => __('Print Gestion - Snapshot relevés toner + détection cartouches', 'printgestion')];
            case 'PrintgestionCheckAlerts':
                return ['description' => __('Print Gestion - Calcul et envoi des alertes toner', 'printgestion')];
            case 'PrintgestionTrackingUpdate':
                return ['description' => __('Print Gestion - Suivi des colis GLS (et rattrapage des BL signés du plugin Gestion)', 'printgestion')];
            case 'PrintgestionProposeDemandes':
                return ['description' => __('Print Gestion - Proposition des demandes d\'envoi à partir des alertes toner', 'printgestion')];
            case 'PrintgestionTemoinCron':
                return ['description' => __('Print Gestion - Témoin du cron système : date son passage, pour repérer une panne du cron et ne pas compter ses trous comme des sondes muettes (mode CLI seulement)', 'printgestion')];
            case 'PrintgestionRebuildAlerts':
                return ['description' => __('Print Gestion - Couverture des sondes tenue à jour (toutes les 10 min), ligne des relevés d\'état de la demi-heure, recalculs demandés depuis les écrans (alertes toner, sondes et imprimantes collectées)', 'printgestion')];
        }
        return [];
    }

    /**
     * Cron 1 : snapshot SNMP + détection changements cartouches + bootstrap natif.
     */
    static function cronPrintgestionSnapshotReadings(?CronTask $task = null) {
        // Journal des raccordements au-delà d'un an : effacé par paquets, que le module des alertes soit allumé ou non
        // (les raccordements sont ceux du module Déploiement Agent).
        try {
            $purged = PluginPrintgestionPurge::purgeRaccordementLogs();
            if ($task !== null && $purged > 0) {
                $task->log(sprintf('Journal des raccordements : %1$d ligne(s) de plus de %2$d jours effacée(s).', $purged, PluginPrintgestionPurge::RACCORDEMENT_LOG_DAYS));
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('raccordement', 'Purge du journal des raccordements interrompue, reprise au prochain passage.', $e);
        }
        // Clés et liens des fichiers d'installation finis depuis longtemps.
        try {
            $purged = PluginPrintgestionInstalllink::purge() + PluginPrintgestionAgenttoken::purge();
            if ($task !== null && $purged > 0) {
                $task->log(sprintf('Fichiers d\'installation : %1$d clé(s) ou lien(s) finis depuis %2$d jours effacé(s).', $purged, PluginPrintgestionAgenttoken::KEEP_DAYS));
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('agenttoken', 'Purge des clés d\'installation interrompue, reprise au prochain passage.', $e);
        }
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return 0; // module désactivé → aucune ressource consommée
        }
        $inserted   = PluginPrintgestionTonerreading::snapshotAllPrinters();
        $bootstrap  = PluginPrintgestionCartridgehistory::bootstrapNativeCartridges();
        $detected   = PluginPrintgestionCartridgehistory::detectChanges();
        // Toners sans pourcentage : la pose d'une cartouche livrée se voit à l'état qui se lève (réglage
        // state_install_detect), aucune hausse de niveau ne la montrerait.
        try {
            $detected += PluginPrintgestionCartridgehistory::detectStateInstalls();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cartouches', 'Poses des toners sans pourcentage non revues.', $e);
        }
        // Envois en cours sur un emplacement que l'imprimante ne remonte plus (renommé par l'inventaire) : rattachés
        // à celui qui l'a remplacé, sinon clos (réglage orphan_slot_days).
        $orphans = ['attached' => 0, 'closed' => 0];
        try {
            $orphans = PluginPrintgestionExpedition::reconcileOrphanSlots();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('expedition', 'Envois sur un emplacement disparu non repris.', $e);
        }
        // Rattrapage : un modèle d'imprimante sans cartouche reprend celles de sa famille (créé pendant que le plugin
        // était désactivé, ou avant l'import des consommables). L'essentiel se fait à la création du modèle.
        $inherited = 0;
        try {
            $inherited = PluginPrintgestionCompatimport::inheritAllModels();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('consommables', 'Passe quotidienne : cartouches des familles de modèles non reprises.', $e);
        }

        if ($task !== null) {
            $task->addVolume($inserted + $bootstrap + $detected + $inherited);
            $task->log("Snapshots: {$inserted} — Bootstrap natif: {$bootstrap} — Changements: {$detected} — Modèles complétés par leur famille: {$inherited}"
                . " — Envois rattachés à un emplacement renommé : {$orphans['attached']} — clos (emplacement disparu) : {$orphans['closed']}");
        }

        // Purge au-delà de Tonerreading::RETENTION_DAYS (400 j : graphique des cartouches sur l'année)
        PluginPrintgestionTonerreading::purgeOld();

        return ($inserted > 0 || $bootstrap > 0 || $detected > 0) ? 1 : 0;
    }

    /**
     * Cron 2 : calcul alertes + envoi mails + rappels installation. Aucune réattribution
     * automatique « mauvaise imprimante » : elle reste une décision humaine.
     */
    static function cronPrintgestionCheckAlerts(?CronTask $task = null) {
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return 0; // module désactivé
        }
        // BL signés du plugin Gestion → expéditions livrées. Ici, dans la tâche horaire, et non dans celle des
        // transporteurs : c'est du SQL local, sans réseau ni quota, rien ne justifie de lui imposer la cadence des
        // appels aux transporteurs. Les écrans Expéditions et Alertes le font déjà à leur ouverture ; ce passage
        // garantit une heure au pire, y compris là où personne n'ouvre d'écran.
        $delivered = PluginPrintgestionTracking::onGestionBlSigned();

        // Ce qui change les envois et les demandes d'abord (rappels, avancement des demandes, commandes non
        // transmises) : le calcul des alertes qui suit le voit, et le recalcul complet de la vue sert toutes les
        // demandes de recalcul faites avant lui — la tâche minute ne refait pas aussitôt le même calcul complet.
        $reminders_sent = PluginPrintgestionExpedition::sendInstallReminders();
        // Avancement des expéditions (poses détectées, réattributions) → demandes d'envoi.
        PluginPrintgestionDemande::syncFromExpeditions();
        // Commandes enregistrées mais non transmises aux Achats depuis plus de STALE_HOURS heures : notification.
        $not_sent = PluginPrintgestionPurchaseorder::notifyStale();
        if ($task !== null && $delivered > 0) {
            $task->log(sprintf('BL signés repris : %d expédition(s) passée(s) en « livrée ».', $delivered));
        }
        if ($task !== null && $not_sent['stale'] > 0) {
            $task->log(sprintf(
                'Commandes non transmises aux Achats depuis plus de %d h : %d — notifiées : %d — non notifiées : %d',
                PluginPrintgestionPurchaseorder::STALE_HOURS,
                $not_sent['stale'],
                $not_sent['notified'],
                $not_sent['errors']
            ));
        }
        // Relance native des demandes qui traînent (proposées ou validées non exportées).
        $demande_reminders = PluginPrintgestionDemande::sendReminders();
        if ($task !== null && $demande_reminders > 0) {
            $task->log("Relances de demandes d'envoi : {$demande_reminders}");
        }

        // Un seul calcul des alertes pour tout le passage : mails « toner bas » puis vue des alertes. Un relevé
        // manuel rendu caduc par l'inventaire est retiré avant, comme le fait le recalcul de la vue. Plus de
        // invalidateCache() ici : il posait une demande de recalcul que la tâche minute servait aussitôt, un second
        // calcul complet à chaque heure ; le recalcul ci-dessous sert les demandes faites avant le calcul.
        PluginPrintgestionManualreading::supersedeByInventory();
        $rows_started = microtime(true);
        $alert_rows   = PluginPrintgestionAlert::listAll(null, false);
        $rows_seconds = microtime(true) - $rows_started;
        $alerts_sent  = PluginPrintgestionAlert::sendPendingAlerts($alert_rows);
        // Matérialise les alertes pour le tableau Search natif (Phase 3).
        $materialized = PluginPrintgestionAlertview::rebuild(null, $alert_rows, $rows_seconds);
        unset($alert_rows);
        // Alertes masquées devenues sans objet (problème réglé, plus récent, toner devenu critique) : démasquées,
        // d'après la vue qui vient d'être recalculée.
        $unmuted = 0;
        try {
            $unmuted = PluginPrintgestionPrioritymute::cleanup();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('alertes', 'Masquages des alertes non revus.', $e);
        }
        if ($task !== null && $unmuted > 0) {
            $task->log(sprintf('Alertes démasquées (problème réglé ou changé, toner critique) : %d', $unmuted));
        }
        // Vues « Sondes » et « Imprimantes collectées » (état de la collecte, sondes) : même cadence.
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            PluginPrintgestionCollectview::rebuild();
        }

        if ($task !== null) {
            $task->addVolume($alerts_sent + $reminders_sent);
            $task->log("Alertes: {$alerts_sent} — Rappels: {$reminders_sent}");
        }

        return ($alerts_sent > 0 || $reminders_sent > 0) ? 1 : 0;
    }

    /**
     * Recalcul des alertes demandé depuis l'écran : la demande est posée par la page (Alertview::requestRebuild()),
     * le calcul se fait ici, hors de toute page. Sans demande, la tâche ne lit qu'une clé de cache.
     *
     * Gros parc (même numéro, aucune tâche nouvelle à enregistrer) : cette tâche de chaque minute tient aussi à jour la
     * couverture des sondes (PluginPrintgestionAgentalert::preheatCoverage(), recalculée toutes les 10 minutes ou après
     * un changement), pour que ni les sondes ni les écrans ne la calculent pendant une vague ; et elle écrit la ligne
     * des relevés d'état de la demi-heure écoulée (PluginPrintgestionLogger::flushStatusWave()).
     */
    static function cronPrintgestionRebuildAlerts(?CronTask $task = null) {
        $result = 0;
        $error  = false;
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            try {
                $started = microtime(true);
                $probes  = PluginPrintgestionAgentalert::preheatCoverage();
                if ($probes !== null) {
                    $result = 1;
                    if ($task !== null) {
                        $task->log(sprintf('Couverture des sondes recalculée : %1$d sonde(s), %2$.1f s.', $probes, microtime(true) - $started));
                    }
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('agentalert', 'Couverture des sondes non recalculée par la tâche de chaque minute : refaite au passage suivant.', $e);
            }
            PluginPrintgestionLogger::flushStatusWave();
            // Vues « Sondes » et « Imprimantes collectées » demandées par leur écran : servies ici, après la couverture
            // (dont elles partent), avant le test du module des alertes, dont elles ne dépendent pas. Jamais dans la page.
            $views = null;
            try {
                $views = PluginPrintgestionCollectview::processRequest();
            } catch (Throwable $e) {
                $error = true;
                PluginPrintgestionLogger::error('collectview', 'Recalcul demandé des vues Sondes et Imprimantes collectées interrompu : les écrans gardent le calcul précédent.', $e);
            }
            if ($views !== null) {
                $result = 1;
                if ($task !== null) {
                    $task->addVolume($views);
                    $task->log(sprintf('Sondes et imprimantes collectées recalculées à la demande : %d imprimante(s).', $views));
                }
            }
        }
        if ($error) {
            $result = -1;
        }
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return $result;
        }
        $done = PluginPrintgestionAlertview::processRequest();
        if ($done === null) {
            return $result;
        }
        if ($task !== null) {
            $task->addVolume($done);
            $task->log(sprintf('Alertes recalculées à la demande : %d toner(s).', $done));
        }
        return $error ? -1 : 1;
    }

    /**
     * Témoin du cron système. Née en mode CLI, sans autre mode possible, toutes les minutes : sans cron système
     * elle ne tourne jamais et ne coûte rien ; avec, sa dernière exécution prouve en quelques minutes que le cron
     * système passe (carte « Santé de la configuration »). Elle note aussi son passage dans le cache GLPI, ce qui date
     * les pannes du cron (délai de grâce des alertes d'imprimantes muettes) ; rien d'autre.
     */
    static function cronPrintgestionTemoinCron(?CronTask $task = null) {
        // Gros parc : un trou de plus d'une heure depuis le passage précédent est une panne du cron, notée pour le délai
        // de grâce des alertes d'imprimantes muettes (PluginPrintgestionAgentalert::noteCronHeartbeat()).
        $outage = null;
        try {
            $outage = PluginPrintgestionAgentalert::noteCronHeartbeat();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cron', 'Passage du témoin du cron non noté.', $e);
        }
        if ($task !== null) {
            $task->log(__('Passage du cron système constaté.', 'printgestion'));
            if ($outage !== null) {
                $task->log(sprintf(
                    __('Reprise après une panne du cron (%1$s → %2$s) : nouvelles alertes d\'imprimantes muettes retenues jusqu\'au %3$s.', 'printgestion'),
                    date('Y-m-d H:i', (int) $outage['start']),
                    date('Y-m-d H:i', (int) $outage['end']),
                    date('Y-m-d H:i', PluginPrintgestionAgentalert::getCronGraceUntil($outage))
                ));
            }
        }
        return 1;
    }

    /**
     * Cron 3 : les suivis transporteur, GLS puis MBE puis les pages de suivi publiques, et le rattrapage des BL signés
     * du plugin Gestion.
     *
     * L'ordre compte. GLS passe d'abord et range ce que le transporteur a publié sur l'expédition ; MBE passe ensuite
     * et **relit ce statut** pour recouper le sien, qui reste `WAITING_DELIVERY` des jours après une remise déjà
     * faite. Le double contrôle ne coûte donc aucun appel de plus : il lit ce que le passage précédent vient d'écrire.
     * Les pages de suivi publiques d'UPS et de GLS passent en dernier, en plus : elles ne lisent que les expéditions
     * encore parties et non livrées après les trois autres sources, et sont la seule lecture d'UPS lui-même.
     *
     * Le passage en « livrée » sur BL signé ne dépend pas de ce cron : le plugin Gestion appelle Print Gestion
     * directement à la signature. Le rattrapage reste pour ce qu'aucun clic ne déclenche — BL importé déjà signé,
     * `signed` basculé directement en base, appel direct en échec.
     *
     * Cadence : deux passages par jour suffisent aux deux suivis (fréquence enregistrée à douze heures). GLS s'en
     * tient à son quota, MBE garde en plus son propre délai minimal entre deux passages : remettre la tâche à l'heure
     * dans GLPI n'épuise pas le quota MBE de 500 appels par jour.
     */
    static function cronPrintgestionTrackingUpdate(?CronTask $task = null) {
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return 0; // module désactivé
        }

        // 1. Dernier filet pour les BL signés : les écrans les reprennent à leur ouverture, et la tâche horaire
        //    les rattrape déjà. Ce passage ne sert qu'à ne rien laisser derrière.
        $updates = PluginPrintgestionTracking::onGestionBlSigned();

        // 2. Suivi des colis GLS : range ce que GLS publie, et constate une remise au destinataire (DELIVERED).
        $gls = PluginPrintgestionGlstracking::poll($task);

        // 3. Suivi MBE : apparie ce qui ne l'est pas (par n° de BL, puis par n° transporteur), lit son statut et le
        //    recoupe avec celui que GLS vient d'écrire.
        $mbe = PluginPrintgestionMbetracking::poll($task);

        // 4. En plus, pour ne rien oublier : les pages de suivi publiques d'UPS et de GLS France, pour ce qui reste
        //    parti et non livré après les trois passages ci-dessus. Une remise au destinataire y est constatée.
        //    Jamais d'échec de la tâche à cause d'elle : les trois passages ci-dessus ont fait leur travail.
        $public = ['checked' => 0, 'delivered' => 0];
        try {
            $public = PluginPrintgestionPublictracking::poll($task);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('suivi_public', 'Vérification par les pages de suivi publiques interrompue : reprise au prochain passage de la tâche.', $e);
        }

        if ($task !== null) {
            $task->log(sprintf(
                'BL signés rattrapés : %d — livraisons constatées : %d par GLS, %d par MBE, %d par les pages de suivi publiques.',
                $updates,
                $gls['delivered'],
                $mbe['delivered'],
                $public['delivered']
            ));
        }
        return ($updates + $gls['checked'] + $mbe['checked'] + $mbe['matched'] + $public['checked']) > 0 ? 1 : 0;
    }

    /**
     * Cron 4 : demandes d'envoi PROPOSÉES à partir des alertes toner, regroupées par
     * client et site de livraison (PluginPrintgestionDemande::proposeFromAlerts()).
     * Enregistrée désactivée : une ligne proposée bloque la commande de sa cartouche
     * depuis l'écran des alertes jusqu'à son export ou son annulation — à activer une
     * fois l'export des demandes validées en service.
     * Un groupe en échec termine la tâche en erreur (exception), jamais en succès.
     */
    static function cronPrintgestionProposeDemandes(?CronTask $task = null) {
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return 0; // module désactivé
        }
        $stats = PluginPrintgestionDemande::proposeFromAlerts();

        if ($task !== null) {
            $task->addVolume($stats['lines_added']);
            $task->log(sprintf(
                'Demandes créées : %d — Lignes proposées : %d (dont référence non résolue : %d) — Écartés (annulés < %d j) : %d — Écartés (niveau figé ou relevés arrêtés) : %d — À surveiller en attente : %d — Groupes en échec : %d',
                $stats['demandes_created'],
                $stats['lines_added'],
                $stats['unresolved'],
                PluginPrintgestionDemande::RECENT_CANCEL_DAYS,
                $stats['recently_cancelled'],
                $stats['suspect'] ?? 0,
                $stats['deferred'],
                $stats['failed_groups']
            ));
        }

        // Un groupe en échec n'est jamais un passage normal : les groupes réussis restent enregistrés (une
        // transaction par groupe), mais la tâche se termine en « Erreur d'exécution », avec la notification
        // native d'erreur de tâche. Détail de chaque groupe dans le journal printgestion.
        if ($stats['failed_groups'] > 0) {
            throw new RuntimeException(sprintf(
                'Proposition des demandes d\'envoi : %d groupe(s) client/site en échec, aucune ligne créée pour eux (détail : journal printgestion). %d ligne(s) proposée(s) pour les autres groupes.',
                $stats['failed_groups'],
                $stats['lines_added']
            ));
        }

        return $stats['lines_added'] > 0 ? 1 : 0;
    }

    /**
     * Tâches automatiques que le plugin enregistre dans GLPI, dans l'ordre de l'installation. Une seule liste, pour
     * install() et pour la carte « Santé de la configuration » : une version qui ajoute une tâche ne la crée qu'à
     * « Mettre à jour » du plugin, et la carte signale celle qui manque (vécu : PrintgestionRaccordements, jamais
     * créée en production), puis l'enregistre sur demande (registerMissing()).
     *
     * @return array[] ['itemtype' => string, 'name' => string, 'frequency' => int, 'options' => array (options de
     *                 CronTask::Register)]
     */
    public static function getCronTaskDefinitions(): array {
        return [
            [
                'itemtype'  => self::class,
                'name'      => 'PrintgestionSnapshotReadings',
                'frequency' => DAY_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            [
                'itemtype'  => self::class,
                'name'      => 'PrintgestionCheckAlerts',
                'frequency' => HOUR_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            [
                'itemtype'  => self::class,
                'name'      => 'PrintgestionTrackingUpdate',
                // Valeur initiale seulement, ensuite réglée dans GLPI : deux passages par jour suffisent aux deux suivis
                // (GLS et MBE), et le quota MBE de 500 appels par jour ne supporterait pas un passage horaire.
                'frequency' => 12 * HOUR_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Recalcul des alertes demandé depuis l'écran (« Recalculer maintenant », « Rafraîchir », première
            // visite) : chaque minute, ne fait rien sans demande. Le calcul ne tourne jamais pendant une page. Tient
            // aussi à jour la couverture des sondes (toutes les 10 minutes), la ligne des relevés d'état, et sert les vues
            // « Sondes » et « Imprimantes collectées » (PluginPrintgestionCollectview::processRequest()).
            [
                'itemtype'  => self::class,
                'name'      => 'PrintgestionRebuildAlerts',
                'frequency' => MINUTE_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Témoin du cron système : CLI seulement (aucune bascule possible), chaque minute.
            [
                'itemtype'  => self::class,
                'name'      => 'PrintgestionTemoinCron',
                'frequency' => MINUTE_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING, 'mode' => CronTask::MODE_EXTERNAL, 'allowmode' => CronTask::MODE_EXTERNAL],
            ],
            // Horaire, enregistrée DÉSACTIVÉE (voir cronPrintgestionProposeDemandes).
            // Register() ne modifie pas une tâche existante : l'état choisi par
            // l'administrateur est conservé aux mises à jour.
            [
                'itemtype'  => self::class,
                'name'      => 'PrintgestionProposeDemandes',
                'frequency' => HOUR_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_DISABLE],
            ],
            // Déploiement Agent : dernière version de GLPI Agent publiée sur GitHub.
            [
                'itemtype'  => 'PluginPrintgestionAgentsetting',
                'name'      => 'PrintgestionCheckAgentVersion',
                'frequency' => WEEK_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Déploiement Agent : sondes sans contact et imprimantes qui ne remontent plus.
            [
                'itemtype'  => 'PluginPrintgestionAgentalert',
                'name'      => 'PrintgestionSilentProbes',
                'frequency' => DAY_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Déploiement Agent : fréquence des relevés d'imprimantes par entité (tâches GLPI Inventory).
            [
                'itemtype'  => 'PluginPrintgestionCollectfrequency',
                'name'      => 'PrintgestionCollectSchedule',
                'frequency' => 15 * MINUTE_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Déploiement Agent : raccordements lancés — découverte terminée, relevé des niveaux à préparer.
            // Sans elle, cette suite n'arrivait que si quelqu'un ouvrait l'écran du raccordement.
            [
                'itemtype'  => 'PluginPrintgestionRaccordement',
                'name'      => 'PrintgestionRaccordements',
                'frequency' => 10 * MINUTE_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Facturation : envois programmés des compteurs d'un client (un passage par jour, ne fait rien sans envoi dû).
            [
                'itemtype'  => 'PluginPrintgestionBillingschedule',
                'name'      => 'PrintgestionBillingReports',
                'frequency' => DAY_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // Relevé demandé au client pour les imprimantes sans sonde, et alerte « à appeler » sans réponse : une fois
            // par jour, en journée (on n'écrit pas à un client la nuit). Ne fait rien tant que le réglage est coupé.
            [
                'itemtype'  => 'PluginPrintgestionReadingrequest',
                'name'      => 'PrintgestionClientReadings',
                'frequency' => DAY_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING, 'hourmin' => 8, 'hourmax' => 18],
            ],
            // Contrôle de l'entité des données techniques : enregistrée aussi par Entityscope::install() — mêmes
            // réglages, CronTask::Register ne crée jamais deux fois la même tâche. Listée ici pour que la carte de
            // santé la signale et la recrée si elle manque.
            [
                'itemtype'  => 'PluginPrintgestionEntityscope',
                'name'      => 'PrintgestionEntityScope',
                'frequency' => DAY_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
            // 1.0.3 : tickets automatiques des imprimantes et des sondes en difficulté, toutes les cinq minutes ; ne fait
            // rien tant que le réglage « Créer les tickets automatiquement » est coupé.
            [
                'itemtype'  => 'PluginPrintgestionAutoticket',
                'name'      => 'PrintgestionAutoTickets',
                'frequency' => 5 * MINUTE_TIMESTAMP,
                'options'   => ['state' => CronTask::STATE_WAITING],
            ],
        ];
    }

    /**
     * Enregistre dans GLPI celles de getCronTaskDefinitions() qui n'y sont pas, avec les réglages de l'installation.
     * Une tâche déjà présente n'est jamais touchée — ni son état, ni son mode, ni sa fréquence : CronTask::Register
     * s'arrête sur une tâche existante et renvoie faux. Le mode d'une tâche créée est celui que GLPI donne à toute
     * nouvelle tâche (CLI si GLPI_SYSTEM_CRON est déclaré, Interne sinon), sauf le témoin, né en CLI.
     *
     * @return int nombre de tâches enregistrées
     */
    public static function registerMissing(): int {
        $done = 0;
        foreach (self::getCronTaskDefinitions() as $task) {
            if (CronTask::Register($task['itemtype'], $task['name'], $task['frequency'], $task['options'])) {
                $done++;
            }
        }
        return $done;
    }

    /**
     * Enregistre les crons à l'installation du plugin : la même liste que la carte de santé (getCronTaskDefinitions()).
     */
    static function install(Migration $migration) {
        self::registerMissing();
        return true;
    }

    static function uninstall(Migration $migration) {
        foreach (['PrintgestionSnapshotReadings', 'PrintgestionCheckAlerts', 'PrintgestionTrackingUpdate', 'PrintgestionProposeDemandes', 'PrintgestionRebuildAlerts'] as $cron) {
            $task = new CronTask();
            if ($task->getFromDBbyName(self::class, $cron)) {
                $task->delete(['id' => $task->getID()]);
            }
        }
        return true;
    }
}
