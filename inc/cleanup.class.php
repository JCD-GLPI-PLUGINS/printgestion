<?php

/**
 * Ce que Print Gestion avait créé pour un objet part avec lui.
 *
 * Branché sur le hook natif `item_purge` : que la suppression vienne de la liste des sondes, de la tâche native
 * « Cleanoldagents », de la fiche d'une imprimante ou du fichier de retrait lancé sur un PC, le nettoyage est le
 * même. Avant, ces lignes restaient en base, rattachées à un identifiant qui n'existait plus.
 *
 * Ce qui n'est **pas** touché, volontairement : les expéditions et les lignes de demandes d'envoi. Elles racontent
 * ce qui a été livré à un client, avec leurs documents et leurs numéros de suivi ; elles gardent leur valeur quand
 * le matériel n'est plus là, et une comptabilité ne s'efface pas parce qu'une imprimante s'en va.
 */
class PluginPrintgestionCleanup
{
    /**
     * Une sonde supprimée : ses réglages, ses alertes, le suivi de sa version, et ses raccordements — avec leurs adresses et leur journal,
     * par `Raccordement::cleanDBonPurge()`, puisqu'on passe par la classe et non par la table.
     */
    public static function forAgent(CommonDBTM $agent): void
    {
        global $DB;

        $id = (int) $agent->getID();
        if ($id <= 0) {
            return;
        }
        try {
            $DB->delete(PluginPrintgestionAgentsetting::getTable(), ['agents_id' => $id]);
            $DB->delete(PluginPrintgestionAgentalert::getTable(), ['agents_id' => $id]);
            if ($DB->tableExists(PluginPrintgestionAgentversion::TABLE)) {
                $DB->delete(PluginPrintgestionAgentversion::TABLE, ['agents_id' => $id]);
            }
            $racc = new PluginPrintgestionRaccordement();
            foreach ($racc->find(['agents_id' => $id]) as $row) {
                $racc->delete(['id' => (int) $row['id']], true);
            }
            // 1.0.3 : la clé de son script de sonde et ses erreurs restent, détachées de l'agent. Le nettoyage natif des
            // agents anciens purge justement un agent arrêté depuis longtemps : si le PC revient, son script retrouve le
            // nouvel agent au passage suivant, sans réinstallation. Une clé sans agent qui ne donne plus de nouvelles
            // pendant trente jours est retirée par le veilleur (PluginPrintgestionProbeevent::watch()).
            PluginPrintgestionProbekey::detachAgent($id);
            PluginPrintgestionProbeevent::detachAgent($id);
            PluginPrintgestionAutoticket::forgetItem(Agent::class, $id);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cleanup', sprintf('Sonde %d supprimée : ses éléments Print Gestion n\'ont pas tous été effacés.', $id), $e);
        }
    }

    /**
     * Une imprimante supprimée : tout ce que le plugin a relevé ou calculé sur elle.
     *
     * Les tables matérialisées (vue des alertes, coût à la page) sont refaites par leurs tâches automatiques ; on
     * les vide quand même tout de suite, sinon la liste montrerait une imprimante qui n'existe plus jusqu'au
     * prochain passage.
     *
     * @return int nombre de lignes effacées, pour le compte rendu
     */
    public static function forPrinter(CommonDBTM $printer): int
    {
        global $DB;

        $id = (int) $printer->getID();
        if ($id <= 0) {
            return 0;
        }
        // Ticket automatique en cours sur elle : l'épisode se termine, le ticket reste tel quel.
        PluginPrintgestionAutoticket::forgetItem(Printer::class, $id);
        $efface = 0;
        foreach ([
            PluginPrintgestionAlert::getTable(),
            'glpi_plugin_printgestion_alert_snoozes',
            PluginPrintgestionAlertview::getTable(),
            PluginPrintgestionBilling::getTable(),
            PluginPrintgestionCartridgehistory::getTable(),
            'glpi_plugin_printgestion_historical_yields',
            'glpi_plugin_printgestion_printer_thresholds',
            PluginPrintgestionPrinterrate::getTable(),
            PluginPrintgestionPrinterrate::HISTORY_TABLE,
            PluginPrintgestionTonerreading::getTable(),
            // beta5 : transferts d'alertes et relevés demandés au client pour cette imprimante.
            'glpi_plugin_printgestion_alerttransfers',
            'glpi_plugin_printgestion_readingrequests',
            // 1.0.3 : erreurs et alertes, état courant, consommables ajoutés par le relevé de la sonde.
            PluginPrintgestionPrinterstatus::EVENTS,
            PluginPrintgestionPrinterstatus::STATES,
            PluginPrintgestionCartridgefill::TABLE,
        ] as $table) {
            try {
                if (!$DB->tableExists($table)) {
                    continue;
                }
                $DB->delete($table, ['printers_id' => $id]);
                $efface += (int) $DB->getAffectedRows();
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('cleanup', sprintf('Imprimante %1$d supprimée : la table %2$s n\'a pas été nettoyée.', $id, $table), $e);
            }
        }
        return $efface;
    }

    /** Une cartouche supprimée : ses emplacements liés (onglet Print Gestion) et ses capacités par modèle. */
    public static function forCartridgeItem(CommonDBTM $cartridge): void
    {
        global $DB;

        $id = (int) $cartridge->getID();
        if ($id <= 0) {
            return;
        }
        foreach (['glpi_plugin_printgestion_cartridge_snmp', PluginPrintgestionCompatimport::TABLE_CAPACITIES] as $table) {
            try {
                if ($DB->tableExists($table)) {
                    $DB->delete($table, ['cartridgeitems_id' => $id]);
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('cleanup', sprintf('Cartouche %1$d supprimée : la table %2$s n\'a pas été nettoyée.', $id, $table), $e);
            }
        }
    }

    /** Un modèle d'imprimante supprimé : les capacités de cartouches notées pour lui. */
    public static function forPrinterModel(CommonDBTM $model): void
    {
        global $DB;

        $id = (int) $model->getID();
        if ($id <= 0) {
            return;
        }
        try {
            if ($DB->tableExists(PluginPrintgestionCompatimport::TABLE_CAPACITIES)) {
                $DB->delete(PluginPrintgestionCompatimport::TABLE_CAPACITIES, ['printermodels_id' => $id]);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cleanup', sprintf('Modèle d\'imprimante %d supprimé : ses capacités de cartouches n\'ont pas été effacées.', $id), $e);
        }
    }

    /** Un utilisateur supprimé : l'ordre de ses cartes d'accueil. Les traces de ce qu'il a fait (relevés, demandes) restent. */
    public static function forUser(CommonDBTM $user): void
    {
        global $DB;

        $id = (int) $user->getID();
        if ($id <= 0) {
            return;
        }
        try {
            if ($DB->tableExists(PluginPrintgestionHubpref::TABLE)) {
                $DB->delete(PluginPrintgestionHubpref::TABLE, ['users_id' => $id]);
            }
            if ($DB->tableExists(PluginPrintgestionUserpref::TABLE)) {
                $DB->delete(PluginPrintgestionUserpref::TABLE, ['users_id' => $id]);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cleanup', sprintf('Utilisateur %d supprimé : l\'ordre de ses cartes d\'accueil n\'a pas été effacé.', $id), $e);
        }
    }
}
