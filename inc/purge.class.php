<?php
/**
 * PluginPrintgestionPurge — effacement de l'historique par paquets, et purge du journal des raccordements.
 *
 * Une purge en une seule requête passe en régime normal (une journée de lignes). Mais la première après une longue
 * coupure de la tâche, ou après une baisse de la durée de garde, efface des centaines de milliers de lignes d'un coup :
 * verrous longs, gros journal d'annulation, réplication en retard. Ici, chaque paquet est une requête courte — les
 * identifiants d'abord, puis l'écriture par la clé primaire —, validée seule ; au-delà d'une durée par passage, la
 * suite attend le passage suivant de la tâche. DBmysql::delete() et update() n'acceptent pas de LIMIT (GLPI 11 et 12) :
 * d'où la lecture des identifiants avant l'écriture.
 *
 * Le critère est rejoué avec les identifiants : une ligne qui a changé entre la lecture et l'écriture (événement
 * reconfirmé entre-temps) n'est pas touchée.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPurge {

    /** Lignes par paquet : une requête courte, même sur une table de plusieurs millions de lignes. */
    const BATCH = 5000;

    /** Durée maximale d'une purge par passage (secondes) : le reste au passage suivant, sans bloquer la tâche. */
    const TIME_BUDGET = 20.0;

    /** Journal des raccordements : lignes gardées un an. */
    const RACCORDEMENT_LOG_DAYS = 365;

    /** Issue d'un paquet (nextStep()). */
    const STEP_CONTINUE = 'continue';
    const STEP_DONE     = 'done';
    const STEP_BUDGET   = 'budget';
    const STEP_STUCK    = 'stuck';

    /**
     * Suite d'une purge après un paquet : fini (paquet incomplet, plus rien à lire), paquet suivant, arrêt sur la
     * durée (la suite au prochain passage), ou arrêt parce que rien n'a été écrit (le critère ne se referme pas :
     * jamais de boucle sans fin). Sans base : testée par la CI.
     *
     * @param int   $read    identifiants lus dans ce paquet
     * @param int   $written lignes effacées ou modifiées par ce paquet
     * @param int   $batch   taille d'un paquet
     * @param float $elapsed secondes écoulées depuis le début de la purge
     * @param float $budget  durée maximale de la purge
     */
    public static function nextStep(int $read, int $written, int $batch, float $elapsed, float $budget): string {
        if ($read < max(1, $batch)) {
            return self::STEP_DONE;
        }
        if ($written <= 0) {
            return self::STEP_STUCK;
        }
        if ($elapsed >= $budget) {
            return self::STEP_BUDGET;
        }
        return self::STEP_CONTINUE;
    }

    /**
     * Efface les lignes de $table qui répondent à $where, par paquets de $batch.
     *
     * @param string $context rubrique du journal du plugin (printgestion.log), écrite seulement quand la purge
     *                        s'arrête avant la fin (durée dépassée, critère qui ne se referme pas)
     * @return int lignes effacées
     */
    public static function deleteInBatches(string $table, array $where, string $context, int $batch = self::BATCH, float $budget = self::TIME_BUDGET): int {
        return self::run('delete', $table, [], $where, $context, $batch, $budget);
    }

    /**
     * Modifie par paquets les lignes de $table qui répondent à $where. $set doit faire sortir chaque ligne modifiée
     * du critère (date de fin posée sur les lignes « sans date de fin »…) : sinon le même paquet reviendrait — la
     * purge s'arrête alors au premier paquet sans écriture.
     *
     * @return int lignes modifiées
     */
    public static function updateInBatches(string $table, array $set, array $where, string $context, int $batch = self::BATCH, float $budget = self::TIME_BUDGET): int {
        return self::run('update', $table, $set, $where, $context, $batch, $budget);
    }

    private static function run(string $mode, string $table, array $set, array $where, string $context, int $batch, float $budget): int {
        global $DB;

        if (!$DB->tableExists($table)) {
            return 0;
        }
        $batch   = max(1, $batch);
        $started = microtime(true);
        $total   = 0;
        while (true) {
            $ids = [];
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => $batch]) as $row) {
                $ids[] = (int) $row['id'];
            }
            if ($ids === []) {
                break;
            }
            // Critère rejoué avec les identifiants lus (groupe ET imbriqué, même syntaxe en GLPI 11 et 12).
            $criteria = [['id' => $ids], $where];
            if ($mode === 'delete') {
                $DB->delete($table, $criteria);
            } else {
                $DB->update($table, $set, $criteria);
            }
            $written = max(0, (int) $DB->getAffectedRows());
            $total  += $written;
            $step    = self::nextStep(count($ids), $written, $batch, microtime(true) - $started, $budget);
            if ($step === self::STEP_CONTINUE) {
                continue;
            }
            if ($step === self::STEP_BUDGET) {
                PluginPrintgestionLogger::warning($context, sprintf(
                    'Purge de %1$s arrêtée après %2$d s : %3$d ligne(s) traitée(s), la suite au prochain passage de la tâche.',
                    $table,
                    (int) round(microtime(true) - $started),
                    $total
                ));
            } elseif ($step === self::STEP_STUCK) {
                PluginPrintgestionLogger::warning($context, sprintf(
                    'Purge de %1$s arrêtée : %2$d ligne(s) lue(s) mais aucune %3$s. Rien d\'autre n\'est tenté avant le prochain passage.',
                    $table,
                    count($ids),
                    $mode === 'delete' ? 'effacée' : 'modifiée'
                ));
            }
            break;
        }
        return $total;
    }

    /**
     * Journal des raccordements (étapes, vérifications, gestes) : lignes de plus de RACCORDEMENT_LOG_DAYS jours
     * effacées. Le raccordement lui-même, ses adresses et ses compteurs restent ; seul l'historique ancien part.
     * Une fois par jour, par la tâche quotidienne (PluginPrintgestionReminder).
     *
     * @return int lignes effacées
     */
    public static function purgeRaccordementLogs(): int {
        $cutoff  = date('Y-m-d H:i:s', time() - self::RACCORDEMENT_LOG_DAYS * DAY_TIMESTAMP);
        $deleted = self::deleteInBatches(PluginPrintgestionRaccordement::LOGS_TABLE, ['date' => ['<', $cutoff]], 'raccordement');
        if ($deleted > 0) {
            PluginPrintgestionLogger::info('raccordement', sprintf(
                'Journal des raccordements : %1$d ligne(s) de plus de %2$d jours effacée(s).',
                $deleted,
                self::RACCORDEMENT_LOG_DAYS
            ));
        }
        return $deleted;
    }
}
