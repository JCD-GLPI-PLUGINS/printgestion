<?php
/**
 * PluginPrintgestionCollectfrequency — fréquence des relevés d'imprimantes par entité (module Collecte SNMP /
 * Déploiement Agent).
 *
 * Pourquoi côté serveur : GLPI Agent installé en service (EXECMODE=1 sous Windows, démon sous Linux et macOS) suit la
 * fréquence d'inventaire globale de GLPI, reçue dans la réponse CONTACT, et le cœur n'offre aucun point d'extension
 * pour la changer agent par agent ; TASK_FREQUENCY et ses modificateurs du MSI ne valent qu'en mode tâche Windows
 * (EXECMODE=2), et aucune clé de conf.d ou de local.cfg ne règle cet intervalle.
 *
 * Fonctionnement : la fréquence d'une entité (héritée de l'entité parente, sinon quotidienne) s'applique aux tâches
 * GLPI Inventory créées ou reprises par l'assistant de raccordement (découverte et inventaire réseau). Après chaque
 * relevé terminé, la date de début de la tâche est repoussée à « fin du relevé + fréquence − un demi-contact » :
 * GLPI Inventory ne prépare aucun job avant cette date et annule ceux qu'un agent demanderait plus tôt. Une fois la
 * date passée, le job part au premier contact de la sonde : jamais plus souvent que la fréquence d'inventaire
 * globale de GLPI.
 * La date de début est écrite directement dans la table de GLPI Inventory : il refuse toute modification d'une tâche
 * active, et la désactiver annule ses jobs préparés. Une tâche avec une date de fin (plage réglée à la main dans GLPI
 * Inventory) n'est pas touchée. Sans la tâche automatique, les tâches restent sans date de début : relevé à chaque
 * contact, jamais moins souvent.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionCollectfrequency extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    /** Unités et bornes des modificateurs (mêmes bornes que TASK_HOURLY_MODIFIER et TASK_DAILY_MODIFIER du MSI). */
    const UNITS = ['hourly' => [1, 23], 'daily' => [1, 365]];

    /**
     * Ce que la fenêtre d'installation propose au technicien, et ce que chaque choix donne des deux côtés.
     *
     * Une seule table pour trois usages : le menu, la fréquence enregistrée dans GLPI (qui replanifie les tâches du
     * plugin voisin **et** fait suivre le seuil « cette imprimante ne remonte plus »), et la planification de la
     * tâche de scan de la ToolBox de l'agent quand GLPI Inventory manque. Un second endroit où lire « tous les
     * combien » finirait par contredire le premier.
     *
     * Six choix seulement : un technicien devant une liste de vingt ne choisit pas, il prend le premier.
     *
     * La cadence du scan local est dans le format de la ToolBox (un nombre, puis s, m, h, d ou w) : la même pour les
     * trois systèmes, là où l'ancien scan fait maison la traduisait en arguments schtasks et en expression cron.
     *
     * code => [unité, multiplicateur, délai ToolBox]
     */
    const INSTALLER_CHOICES = [
        'hourly:1' => ['hourly', 1,  '1h'],
        'hourly:3' => ['hourly', 3,  '3h'],
        'hourly:6' => ['hourly', 6,  '6h'],
        'daily:1'  => ['daily',  1,  '1d'],
        'daily:14' => ['daily',  14, '2w'],
        'daily:30' => ['daily',  30, '30d'],
    ];

    /** Choix par défaut de la fenêtre : celui qui convient à presque tous les parcs. */
    const INSTALLER_DEFAULT = 'daily:1';

    /** Libellés du menu, dans l'ordre d'affichage. */
    public static function getInstallerChoices(): array {
        return [
            'hourly:1' => __('Toutes les heures', 'printgestion'),
            'hourly:3' => __('Toutes les 3 heures', 'printgestion'),
            'hourly:6' => __('Toutes les 6 heures', 'printgestion'),
            'daily:1'  => __('Une fois par jour', 'printgestion'),
            'daily:14' => __('Toutes les 2 semaines', 'printgestion'),
            'daily:30' => __('Une fois par mois', 'printgestion'),
        ];
    }

    /**
     * Un choix de la fenêtre, ou null s'il est inconnu — ce qui vient d'un poste client n'entre jamais sans contrôle.
     *
     * @return ?array ['frequency', 'modifier', 'label', 'toolbox']
     */
    public static function parseInstallerChoice(string $code): ?array {
        if (!isset(self::INSTALLER_CHOICES[$code])) {
            return null;
        }
        [$unite, $facteur, $delai] = self::INSTALLER_CHOICES[$code];
        return [
            'frequency' => $unite,
            'modifier'  => $facteur,
            'label'     => self::getInstallerChoices()[$code],
            'toolbox'   => $delai,
        ];
    }

    const DEFAULT_FREQUENCY = 'daily';
    const DEFAULT_MODIFIER  = 1;

    /** Fréquence effective par entité, calculée une fois par requête. */
    private static array $cache = [];

    /**
     * Fréquences réglées (une ligne par entité qui en a une), lues en une requête pour toute la requête HTTP : une
     * page qui passe par les 300 clients lisait la table 300 fois. entities_id => [frequency, modifier, level].
     */
    private static ?array $settings = null;

    // ── Relevé des erreurs des imprimantes (1.0.3) ────────────────────────────

    /**
     * Rythme du relevé d'état (erreurs, alertes, écran, consommables) que fait le script de sonde, par entité, à côté
     * de la fréquence des relevés d'inventaire : réglé sur l'entité, sinon sur l'entité parente la plus proche, sinon
     * toutes les heures. Le script passe toutes les trente minutes : une heure au plus souvent.
     */
    const ERROR_TABLE         = 'glpi_plugin_printgestion_errorfrequencies';
    const ERROR_CHOICES       = [1, 2, 3, 4, 6, 12, 24];
    const DEFAULT_ERROR_HOURS = 1;

    /** Réglages « erreurs » de toutes les entités, lus une fois par requête : entities_id => ['hours', 'level']. */
    private static ?array $error_settings = null;

    static function getTypeName($nb = 0) {
        return __('Fréquence des relevés', 'printgestion');
    }

    public static function getFormURL($full = true) {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/collectfrequency.php';
    }

    public static function getLabel(string $frequency, int $modifier): string {
        if ($frequency === 'hourly') {
            return $modifier === 1 ? __('toutes les heures', 'printgestion') : sprintf(__('toutes les %d heures', 'printgestion'), $modifier);
        }
        return $modifier === 1 ? __('tous les jours', 'printgestion') : sprintf(__('tous les %d jours', 'printgestion'), $modifier);
    }

    /** Intervalle en heures auquel les agents contactent GLPI (Administration > Inventaire, réglage global). */
    public static function getContactHours(): int {
        $hours = (int) Config::getConfigurationValue('inventory', 'inventory_frequency');
        return $hours > 0 ? $hours : 24;
    }

    /**
     * Fréquence d'une entité : réglée sur elle, sinon sur l'entité parente la plus proche, sinon quotidienne.
     *
     * @return array ['frequency', 'modifier', 'hours', 'source' => entity|parent|default, 'source_entities_id']
     */
    public static function getForEntity(int $entities_id): array {
        global $DB;

        if (isset(self::$cache[$entities_id])) {
            return self::$cache[$entities_id];
        }
        if (self::$settings === null) {
            self::$settings = [];
            foreach ($DB->request([
                'SELECT'     => ['f.entities_id', 'f.frequency', 'f.modifier', 'e.level'],
                'FROM'       => self::getTable() . ' AS f',
                'INNER JOIN' => ['glpi_entities AS e' => ['ON' => ['f' => 'entities_id', 'e' => 'id']]],
            ]) as $setting) {
                self::$settings[(int) $setting['entities_id']] = $setting;
            }
        }
        // Réglage de l'entité, sinon de l'ancêtre le plus proche (niveau le plus profond), comme avant.
        $chain = array_merge([$entities_id], array_map('intval', array_values(getAncestorsOf(Entity::getTable(), $entities_id))));
        $row   = null;
        foreach ($chain as $id) {
            $candidate = self::$settings[$id] ?? null;
            if ($candidate !== null && ($row === null || (int) $candidate['level'] > (int) $row['level'])) {
                $row = $candidate;
            }
        }

        $frequency = is_array($row) && isset(self::UNITS[$row['frequency']]) ? (string) $row['frequency'] : self::DEFAULT_FREQUENCY;
        [$min, $max] = self::UNITS[$frequency];
        $modifier  = is_array($row) ? max($min, min($max, (int) $row['modifier'])) : self::DEFAULT_MODIFIER;
        return self::$cache[$entities_id] = [
            'frequency'          => $frequency,
            'modifier'           => $modifier,
            'hours'              => $frequency === 'hourly' ? $modifier : $modifier * 24,
            'source'             => !is_array($row) ? 'default' : ((int) $row['entities_id'] === $entities_id ? 'entity' : 'parent'),
            'source_entities_id' => is_array($row) ? (int) $row['entities_id'] : 0,
        ];
    }

    public static function getSourceLabel(array $current): string {
        return match ($current['source']) {
            'entity' => __('réglée sur cette entité', 'printgestion'),
            'parent' => sprintf(__('héritée de %s', 'printgestion'), Dropdown::getDropdownName(Entity::getTable(), $current['source_entities_id'])),
            default  => __('valeur par défaut', 'printgestion'),
        };
    }

    /**
     * Rythme du relevé des erreurs d'une entité, en heures, et d'où il vient.
     *
     * @return array ['hours' => int, 'source' => entity|parent|default, 'source_entities_id' => int]
     */
    public static function getErrorSetting(int $entities_id): array {
        global $DB;

        if (self::$error_settings === null) {
            self::$error_settings = [];
            if (PluginPrintgestionSchema::ensureLate() && $DB->tableExists(self::ERROR_TABLE)) {
                foreach ($DB->request([
                    'SELECT'     => ['f.entities_id', 'f.hours', 'e.level'],
                    'FROM'       => self::ERROR_TABLE . ' AS f',
                    'INNER JOIN' => ['glpi_entities AS e' => ['ON' => ['f' => 'entities_id', 'e' => 'id']]],
                ]) as $setting) {
                    self::$error_settings[(int) $setting['entities_id']] = $setting;
                }
            }
        }
        $row = null;
        foreach (array_merge([$entities_id], array_map('intval', array_values(getAncestorsOf(Entity::getTable(), $entities_id)))) as $id) {
            $candidate = self::$error_settings[$id] ?? null;
            if ($candidate !== null && ($row === null || (int) $candidate['level'] > (int) $row['level'])) {
                $row = $candidate;
            }
        }
        $hours = is_array($row) && in_array((int) $row['hours'], self::ERROR_CHOICES, true) ? (int) $row['hours'] : self::DEFAULT_ERROR_HOURS;
        return [
            'hours'              => $hours,
            'source'             => !is_array($row) ? 'default' : ((int) $row['entities_id'] === $entities_id ? 'entity' : 'parent'),
            'source_entities_id' => is_array($row) ? (int) $row['entities_id'] : 0,
        ];
    }

    public static function getErrorHoursForEntity(int $entities_id): int {
        return self::getErrorSetting($entities_id)['hours'];
    }

    public static function getErrorLabel(int $hours): string {
        return $hours === 1 ? __('toutes les heures', 'printgestion') : sprintf(__('toutes les %d heures', 'printgestion'), $hours);
    }

    /**
     * Enregistre le rythme du relevé des erreurs d'une entité (error_hours : un des ERROR_CHOICES, ou inherit), le
     * trace dans l'historique de l'entité. Pris en compte au passage suivant de chaque sonde, sans rien relancer.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function saveErrorForEntity(Entity $entity, array $input): array {
        global $DB;

        $entities_id = (int) $entity->getID();
        $value       = (string) ($input['error_hours'] ?? '');
        if (!PluginPrintgestionSchema::ensureLate() || !$DB->tableExists(self::ERROR_TABLE)) {
            return ['ok' => false, 'message' => __('Réglage non enregistré : table absente (droits de la base).', 'printgestion')];
        }
        if ($value === 'inherit' && $entities_id === 0) {
            return ['ok' => false, 'message' => __('L\'entité racine n\'a pas d\'entité parente.', 'printgestion')];
        }
        if ($value !== 'inherit' && !in_array((int) $value, self::ERROR_CHOICES, true)) {
            return ['ok' => false, 'message' => __('Rythme inconnu : rien n\'est enregistré.', 'printgestion')];
        }
        $before = self::getErrorSetting($entities_id);
        if ($value === 'inherit') {
            $DB->delete(self::ERROR_TABLE, ['entities_id' => $entities_id]);
        } else {
            $DB->updateOrInsert(self::ERROR_TABLE, [
                'entities_id' => $entities_id,
                'hours'       => (int) $value,
                'users_id'    => (int) Session::getLoginUserID(),
                'date_mod'    => date('Y-m-d H:i:s'),
            ], ['entities_id' => $entities_id]);
        }
        self::$error_settings = null;
        $after = self::getErrorSetting($entities_id);
        Log::history($entities_id, Entity::class, [0, '', sprintf(
            __('Relevé des erreurs des imprimantes : %1$s → %2$s (%3$s).', 'printgestion'),
            self::getErrorLabel($before['hours']),
            self::getErrorLabel($after['hours']),
            self::getSourceLabel($after)
        )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        return ['ok' => true, 'message' => sprintf(
            __('Relevé des erreurs des imprimantes de « %1$s » : %2$s (%3$s). Pris en compte au passage suivant de chaque sonde.', 'printgestion'),
            $entity->fields['completename'] ?? $entity->fields['name'],
            self::getErrorLabel($after['hours']),
            self::getSourceLabel($after)
        )];
    }

    /** Seuil « muette » d'une imprimante de l'entité : délai global, porté à la fréquence de l'entité plus un jour. */
    public static function getSilentDaysForEntity(int $entities_id): int {
        return max(PluginPrintgestionCollect::getSilentDays(), (int) ceil(self::getForEntity($entities_id)['hours'] / 24) + 1);
    }

    /** Ligne de la note d'une page des paquets d'installation. */
    public static function getPackageLine(int $entities_id): string {
        $current = self::getForEntity($entities_id);
        return sprintf(
            __('Fréquence des relevés d\'imprimantes de ce client : %s. Elle se règle dans GLPI (onglet « Déploiement Agent » de l\'entité) et se change sans réinstaller l\'agent.', 'printgestion'),
            self::getLabel($current['frequency'], $current['modifier'])
        );
    }

    /** Ligne du journal d'un raccordement. */
    public static function getJournalLine(int $entities_id): string {
        $current = self::getForEntity($entities_id);
        return sprintf(
            __('Fréquence des relevés retenue pour ce site : %1$s (%2$s) ; GLPI contacte les agents toutes les %3$d h.', 'printgestion'),
            self::getLabel($current['frequency'], $current['modifier']),
            self::getSourceLabel($current),
            self::getContactHours()
        );
    }

    /**
     * Enregistre la fréquence d'une entité (frequency : hourly, daily ou inherit ; modifier), la trace dans
     * l'historique de l'entité et le journal des raccordements concernés, puis l'applique aux tâches.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function saveForEntity(Entity $entity, array $input): array {
        global $DB;

        $entities_id = (int) $entity->getID();
        $frequency   = (string) ($input['frequency'] ?? '');
        $modifier    = (int) ($input['modifier'] ?? 0);
        if ($frequency === 'inherit') {
            if ($entities_id === 0) {
                return ['ok' => false, 'message' => __('L\'entité racine n\'a pas d\'entité parente.', 'printgestion')];
            }
        } elseif (!isset(self::UNITS[$frequency])) {
            return ['ok' => false, 'message' => __('Fréquence inconnue : rien n\'est enregistré.', 'printgestion')];
        } elseif ($modifier < self::UNITS[$frequency][0] || $modifier > self::UNITS[$frequency][1]) {
            return ['ok' => false, 'message' => $frequency === 'hourly'
                ? __('Nombre d\'heures entre 1 et 23 : rien n\'est enregistré.', 'printgestion')
                : __('Nombre de jours entre 1 et 365 : rien n\'est enregistré.', 'printgestion')];
        }

        // Raccordements de l'entité et des sous-entités, dont la fréquence effective peut changer.
        $sons   = array_map('intval', array_values(getSonsOf(Entity::getTable(), $entities_id)));
        $raccs  = iterator_to_array($DB->request([
            'SELECT' => ['id', 'entities_id'],
            'FROM'   => PluginPrintgestionRaccordement::getTable(),
            'WHERE'  => ['entities_id' => $sons],
        ]), false);
        $before = [];
        foreach (array_unique(array_merge([$entities_id], array_map('intval', array_column($raccs, 'entities_id')))) as $id) {
            $before[$id] = self::getForEntity($id);
        }

        $row = new self();
        $has = $row->getFromDBByCrit(['entities_id' => $entities_id]);
        if ($frequency === 'inherit') {
            $ok = !$has || $row->delete(['id' => (int) $row->getID()], true);
        } else {
            $values = ['frequency' => $frequency, 'modifier' => $modifier, 'users_id' => (int) Session::getLoginUserID()];
            $ok     = $has
                ? $row->update(['id' => (int) $row->getID()] + $values)
                : $row->add(['entities_id' => $entities_id] + $values) > 0;
        }
        self::$cache    = [];
        self::$settings = null;
        if (!$ok) {
            return ['ok' => false, 'message' => __('Fréquence des relevés non enregistrée.', 'printgestion')];
        }

        $after    = self::getForEntity($entities_id);
        $old      = self::getLabel($before[$entities_id]['frequency'], $before[$entities_id]['modifier']);
        $new      = self::getLabel($after['frequency'], $after['modifier']);
        $user     = getUserName((int) Session::getLoginUserID());
        Log::history($entities_id, Entity::class, [0, '', sprintf(
            __('Fréquence des relevés d\'imprimantes : %1$s → %2$s (%3$s).', 'printgestion'),
            $old,
            $new,
            self::getSourceLabel($after)
        )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        foreach ($raccs as $data) {
            $was = $before[(int) $data['entities_id']];
            $now = self::getForEntity((int) $data['entities_id']);
            if ($was['hours'] === $now['hours'] && $was['source'] === $now['source']) {
                continue;
            }
            $racc = new PluginPrintgestionRaccordement();
            if ($racc->getFromDB((int) $data['id'])) {
                $racc->addLog(3, 'info', sprintf(
                    __('Fréquence des relevés changée par %1$s : %2$s → %3$s (%4$s).', 'printgestion'),
                    $user,
                    self::getLabel($was['frequency'], $was['modifier']),
                    self::getLabel($now['frequency'], $now['modifier']),
                    self::getSourceLabel($now)
                ));
            }
        }
        $stats = self::applySchedule($sons);

        $message = sprintf(__('Fréquence des relevés de « %1$s » : %2$s (%3$s).', 'printgestion'), $entity->fields['completename'] ?? $entity->fields['name'], $new, self::getSourceLabel($after));
        if ($after['hours'] < self::getContactHours()) {
            $message .= ' ' . sprintf(__('GLPI ne contacte les agents que toutes les %d h : les relevés ne seront pas plus fréquents.', 'printgestion'), self::getContactHours());
        }
        if ($stats['running'] > 0) {
            $message .= ' ' . __('Une tâche en cours d\'exécution sera replanifiée à la fin de son relevé.', 'printgestion');
        }
        return ['ok' => true, 'message' => $message];
    }

    // ── Planification des tâches GLPI Inventory ───────────────────────────────

    /**
     * Tâches GLPI Inventory créées ou reprises par l'assistant (tous raccordements), avec leurs jobs.
     *
     * @param ?int[] $entities_ids seulement les tâches de ces entités ; null : toutes
     * @return array tasks_id => ['id', 'name', 'entities_id', 'is_active', 'datetime_start', 'datetime_end', 'jobs' => int[]]
     */
    /**
     * Garde-fou. Ce code écrit directement dans la table des tâches de GLPI Inventory (colonne `datetime_start`,
     * `datetime_end` lue), en contournant le code du plugin voisin, parce que celui-ci refuse toute modification
     * d'une tâche active et annule ses jobs à la désactivation. Une version de GLPI Inventory qui renommerait ces
     * colonnes doit produire une erreur visible — tâche automatique en erreur, journal du plugin, écran —, jamais
     * un silence. À reprendre par une voie du plugin voisin le jour où elle existera.
     *
     * @throws RuntimeException colonnes attendues absentes
     */
    public static function assertInventoryTaskColumns(): void {
        global $DB;
        static $checked = false;

        if ($checked) {
            return;
        }
        $table = PluginGlpiinventoryTask::getTable();
        foreach (['datetime_start', 'datetime_end'] as $column) {
            if (!$DB->fieldExists($table, $column, false)) {  // sans le cache de colonnes de GLPI : une structure qui change doit être vue
                $message = sprintf(
                    __('Fréquence des relevés hors service : la table %1$s de GLPI Inventory n\'a plus la colonne « %2$s » attendue. GLPI Inventory a changé de structure : mettre à jour Print Gestion avant tout relevé périodique.', 'printgestion'),
                    $table,
                    $column
                );
                PluginPrintgestionLogger::error('collectfrequency', $message);
                throw new RuntimeException($message);
            }
        }
        $checked = true;
    }

    public static function getManagedTasks(?array $entities_ids = null): array {
        global $DB;

        if (!PluginPrintgestionCollectsetup::isAvailable()) {
            return [];
        }
        self::assertInventoryTaskColumns();
        $ids = [];
        foreach ($DB->request(['SELECT' => ['discovery_tasks', 'inventory_tasks'], 'FROM' => PluginPrintgestionRaccordement::getTable()]) as $row) {
            foreach (['discovery_tasks', 'inventory_tasks'] as $field) {
                foreach (importArrayFromDB((string) $row[$field]) as $tasks_id) {
                    $ids[(int) $tasks_id] = true;
                }
            }
        }
        unset($ids[0]);
        if (empty($ids)) {
            return [];
        }
        $where = ['id' => array_keys($ids)];
        if ($entities_ids !== null) {
            if (empty($entities_ids)) {
                return [];
            }
            $where['entities_id'] = $entities_ids;
        }
        $tasks = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'is_active', 'datetime_start', 'datetime_end'],
            'FROM'   => PluginGlpiinventoryTask::getTable(),
            'WHERE'  => $where,
            'ORDER'  => ['name'],
        ]) as $row) {
            $tasks[(int) $row['id']] = $row + ['jobs' => []];
        }
        if (!empty($tasks)) {
            foreach ($DB->request([
                'SELECT' => ['id', 'plugin_glpiinventory_tasks_id'],
                'FROM'   => PluginGlpiinventoryTaskjob::getTable(),
                'WHERE'  => ['plugin_glpiinventory_tasks_id' => array_keys($tasks)],
            ]) as $row) {
                $tasks[(int) $row['plugin_glpiinventory_tasks_id']]['jobs'][] = (int) $row['id'];
            }
        }
        return $tasks;
    }

    /**
     * Applique la fréquence de chaque entité à ses tâches : date de début repoussée à « fin du dernier relevé +
     * fréquence − un demi-contact », effacée quand le relevé est dû. Une tâche en cours d'exécution ou avec une date
     * de fin n'est pas touchée. Dernier relevé introuvable (journaux des travaux purgés par GLPI Inventory) : une date
     * de début déjà posée dans le futur est gardée telle quelle.
     *
     * Gros parc : une tâche due sans aucune cible (plage sans équipement, aucune sonde) n'a rien à préparer, et GLPI
     * Inventory la reprenait chaque minute, sans fin (taskscheduler). Vue due, sans travail préparé ni en cours, à
     * deux passages séparés d'au moins IDLE_DELAY, avec un passage du planificateur entre les deux : sa date de début
     * est repoussée d'une période de sa fréquence, deux heures au plus (idleDecision(), idleDeferral()). Une cible
     * ajoutée par un raccordement, « Ramener ici » ou « Relever quand même » la relâche aussitôt (releaseTasks()).
     *
     * Relevé ou découverte demandé à la main (releaseTasks()) : aucune date de début tant que la sonde ne l'a pas rendu.
     * Elle peut n'appeler GLPI que des heures plus tard, et GLPI Inventory annule les travaux préparés d'une tâche dont
     * la date de début est dans le futur (askedDecision()).
     *
     * @param ?int[] $entities_ids seulement les tâches de ces entités ; null : toutes
     * @return array ['tasks', 'deferred' (date posée), 'released' (date effacée), 'running', 'manual', 'idle' (sans
     *               cible, repoussée)]
     */
    public static function applySchedule(?array $entities_ids = null): array {
        global $DB;

        $stats = ['tasks' => 0, 'deferred' => 0, 'released' => 0, 'running' => 0, 'manual' => 0, 'idle' => 0];
        $tasks = self::getManagedTasks($entities_ids);

        // Travaux en cours ou préparés, et fin du dernier relevé de chaque travail, en deux requêtes pour toutes les
        // tâches : ce passage revient toutes les 15 minutes et lisait deux fois par tâche (deux tâches par client).
        $running_jobs  = [];
        $prepared_jobs = [];
        $end_by_job    = [];
        $all_jobs      = array_values(array_unique(array_merge(...array_values(array_map(static fn(array $task) => array_map('intval', (array) $task['jobs']), $tasks)))));
        foreach (array_chunk($all_jobs, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT'   => ['plugin_glpiinventory_taskjobs_id AS jobs_id', 'state'],
                'DISTINCT' => true,
                'FROM'     => PluginGlpiinventoryTaskjobstate::getTable(),
                'WHERE'    => [
                    'plugin_glpiinventory_taskjobs_id' => $chunk,
                    'state'                            => [PluginGlpiinventoryTaskjobstate::PREPARED, PluginGlpiinventoryTaskjobstate::SERVER_HAS_SENT_DATA, PluginGlpiinventoryTaskjobstate::AGENT_HAS_SENT_DATA],
                ],
            ]) as $row) {
                if ((int) $row['state'] === PluginGlpiinventoryTaskjobstate::PREPARED) {
                    $prepared_jobs[(int) $row['jobs_id']] = true;
                } else {
                    $running_jobs[(int) $row['jobs_id']] = true;
                }
            }
            foreach ($DB->request([
                'SELECT'     => [
                    's.plugin_glpiinventory_taskjobs_id AS jobs_id',
                    new \Glpi\DBAL\QueryExpression('MAX(' . $DB->quoteName('l.date') . ') AS ' . $DB->quoteName('last_end')),
                ],
                'FROM'       => PluginGlpiinventoryTaskjoblog::getTable() . ' AS l',
                'INNER JOIN' => [PluginGlpiinventoryTaskjobstate::getTable() . ' AS s' => ['ON' => ['l' => 'plugin_glpiinventory_taskjobstates_id', 's' => 'id']]],
                'WHERE'      => [
                    's.plugin_glpiinventory_taskjobs_id' => $chunk,
                    's.state'                            => [PluginGlpiinventoryTaskjobstate::FINISHED, PluginGlpiinventoryTaskjobstate::IN_ERROR],
                ],
                'GROUPBY'    => ['s.plugin_glpiinventory_taskjobs_id'],
            ]) as $row) {
                if (!empty($row['last_end'])) {
                    $end_by_job[(int) $row['jobs_id']] = (string) $row['last_end'];
                }
            }
        }

        $idle      = self::readIdleTasks();
        $idle_seen = [];
        $asked     = self::readAskedTasks();
        $answered  = [];
        $now       = time();
        $scheduler = false;
        foreach ($tasks as $tasks_id => $task) {
            $stats['tasks']++;
            if ($task['datetime_end'] !== null) {
                $stats['manual']++;
                continue;
            }
            if (empty($task['jobs'])) {
                continue;
            }
            // Relevé transmis à la sonde et pas encore rendu : on attend sa fin.
            $running  = false;
            $prepared = false;
            $last     = ['last_end' => null];
            foreach ($task['jobs'] as $jobs_id) {
                $running  = $running || isset($running_jobs[(int) $jobs_id]);
                $prepared = $prepared || isset($prepared_jobs[(int) $jobs_id]);
                $end      = $end_by_job[(int) $jobs_id] ?? null;
                if ($end !== null && ($last['last_end'] === null || strcmp($end, $last['last_end']) > 0)) {
                    $last['last_end'] = $end;
                }
            }
            if ($running) {
                $stats['running']++;
                continue;
            }

            if (isset($asked[(int) $tasks_id])) {
                $last_end = $last['last_end'] !== null ? (int) strtotime((string) $last['last_end']) : null;
                if (self::askedDecision($asked[(int) $tasks_id], $last_end, $prepared, $now, self::askedMax()) === 'keep') {
                    if ($task['datetime_start'] !== null) {
                        $DB->update(PluginGlpiinventoryTask::getTable(), ['datetime_start' => null], ['id' => $tasks_id]);
                        $stats['released']++;
                    }
                    continue;
                }
                $answered[(int) $tasks_id] = $asked[(int) $tasks_id];
            }

            $desired = null;
            if (!empty($last['last_end'])) {
                // Due AVANT le passage de la sonde qui tombe à l'échéance : elle ne vient chercher ses tâches qu'à son
                // rythme (le contact réglé par GLPI, 24 h par défaut). « Dernier relevé + cadence » tombait juste après
                // son passage — le relevé s'était fait pendant —, et « tous les jours » donnait un relevé tous les deux
                // jours. Une avance d'un contact entier faisait l'inverse dès deux contacts de cadence : « tous les
                // 2 jours » donnait un relevé quotidien. Un demi-contact place la date à mi-chemin entre deux passages :
                // le relevé part au passage le plus proche de l'échéance, avec une demi-période de marge pour un passage
                // en avance ou en retard (cadence 24 h, contact 24 h : à chaque contact ; cadence 48 h : un contact sur
                // deux ; cadence 3 h, contact 1 h : toutes les 3 h).
                $lead = (int) round(self::getContactHours() * HOUR_TIMESTAMP / 2);
                $next = strtotime((string) $last['last_end']) + self::getForEntity((int) $task['entities_id'])['hours'] * HOUR_TIMESTAMP - $lead;
                if ($next > time()) {
                    $desired = date('Y-m-d H:i:s', $next);
                }
            }
            $current = $task['datetime_start'] !== null ? (string) $task['datetime_start'] : null;
            // Date posée ici parce que la tâche n'avait aucune cible : gardée jusqu'à son échéance (sinon « relevé dû »
            // l'effacerait au passage suivant, et GLPI Inventory la reprendrait chaque minute).
            $memo = $idle[(int) $tasks_id] ?? null;
            if ($memo !== null && $current !== null && ($memo['until'] ?? '') === $current && strtotime($current) > $now) {
                $idle_seen[(int) $tasks_id] = $memo;
                continue;
            }
            // Dernier relevé introuvable : GLPI Inventory efface les journaux des travaux au bout de delete_task jours
            // (tâche cleantaskjob, 20 jours par défaut), avant l'échéance d'une cadence plus longue. Une date de début
            // déjà posée dans le futur reste telle quelle : l'effacer ferait partir le relevé avant sa date.
            if (empty($last['last_end']) && $current !== null && strtotime($current) > time()) {
                continue;
            }
            if ($desired === null && ($current === null || strtotime($current) <= time())) {
                // Due : GLPI Inventory la prépare. Rien de préparé, rien en cours, à deux passages de suite séparés par
                // un passage du planificateur : elle n'a aucune cible, sa date de début est repoussée.
                if ((int) $task['is_active'] !== 1) {
                    continue;
                }
                if ($scheduler === false) {
                    $scheduler = self::getSchedulerLastRun();
                }
                $decision = self::idleDecision($prepared, $last['last_end'] !== null ? (int) strtotime((string) $last['last_end']) : null, $memo, $scheduler, $now);
                if ($decision['action'] === 'defer') {
                    $until = date('Y-m-d H:i:s', $now + self::idleDeferral((int) self::getForEntity((int) $task['entities_id'])['hours']));
                    // Écriture directe (voir assertInventoryTaskColumns), comme plus bas.
                    $DB->update(PluginGlpiinventoryTask::getTable(), ['datetime_start' => $until], ['id' => $tasks_id]);
                    $idle_seen[(int) $tasks_id] = ['since' => $decision['since'], 'until' => $until];
                    $stats['idle']++;
                } elseif ($decision['action'] === 'watch') {
                    $idle_seen[(int) $tasks_id] = ['since' => $decision['since'], 'until' => null];
                }
                continue;
            }
            if ($desired !== null && $current !== null && abs(strtotime($desired) - strtotime($current)) < MINUTE_TIMESTAMP) {
                continue;
            }
            // Écriture directe (voir assertInventoryTaskColumns) : GLPI Inventory refuse de modifier une tâche active et
            // annule ses jobs à la désactivation.
            $DB->update(PluginGlpiinventoryTask::getTable(), ['datetime_start' => $desired], ['id' => $tasks_id]);
            $desired === null ? $stats['released']++ : $stats['deferred']++;
        }
        // Mémoire des tâches sans cible : celles de ce passage (les tâches qui ne sont plus concernées s'en vont). Un
        // passage limité à quelques entités garde celle des autres.
        if ($entities_ids !== null) {
            $idle_seen += array_diff_key($idle, $tasks);
        }
        self::writeIdleTasks($idle_seen);
        self::forgetAskedTasks($answered, $entities_ids === null ? $tasks : null);
        return $stats;
    }

    /** Clé de glpi_configs : tâches relancées à la main et pas encore rendues, tasks_id => horodatage de la demande. */
    const ASKED_KEY = 'collect_asked_tasks';

    /** Demande gardée au plus (secondes), ou deux contacts de l'agent s'ils sont plus longs : sonde arrêtée, PC retiré. */
    const ASKED_MAX = 2 * DAY_TIMESTAMP;

    /**
     * Tâche relancée à la main, sans base : 'keep' (la sonde n'a pas encore rendu, aucune date de début), 'drop' (rendue
     * depuis la demande, rien de préparé au bout de IDLE_DELAY, ou demande trop vieille : la fréquence reprend).
     */
    public static function askedDecision(int $asked, ?int $last_end, bool $prepared, int $now, int $max = self::ASKED_MAX): string {
        if (($last_end !== null && $last_end >= $asked) || $asked > $now + MINUTE_TIMESTAMP || $now - $asked >= $max) {
            return 'drop';
        }
        return $prepared || $now - $asked < self::IDLE_DELAY ? 'keep' : 'drop';
    }

    private static function askedMax(): int {
        return max(self::ASKED_MAX, 2 * self::getContactHours() * HOUR_TIMESTAMP);
    }

    /** @return array<int, int> tasks_id => horodatage de la demande */
    private static function readAskedTasks(): array {
        $list = json_decode((string) (Config::getConfigurationValue(PluginPrintgestionSchema::CONFIG_CONTEXT, self::ASKED_KEY) ?? ''), true);
        $out  = [];
        foreach (is_array($list) ? $list : [] as $tasks_id => $asked) {
            if ((int) $tasks_id > 0 && (int) $asked > 0) {
                $out[(int) $tasks_id] = (int) $asked;
            }
        }
        return $out;
    }

    private static function writeAskedTasks(array $list): void {
        Config::setConfigurationValues(PluginPrintgestionSchema::CONFIG_CONTEXT, [self::ASKED_KEY => $list === [] ? '' : (string) json_encode($list)]);
    }

    /**
     * Demandes rendues oubliées ; la liste est relue ici : une tâche redemandée pendant ce passage garde sa nouvelle date.
     *
     * @param array  $answered tasks_id => horodatage de la demande rendue
     * @param ?array $managed  toutes les tâches suivies (celles supprimées sortent aussi de la liste), null si passage partiel
     */
    private static function forgetAskedTasks(array $answered, ?array $managed): void {
        $before = self::readAskedTasks();
        $max    = $before === [] ? 0 : self::askedMax();
        $after  = array_filter($before, static fn(int $asked, int $tasks_id): bool => ($answered[$tasks_id] ?? null) !== $asked && time() - $asked < $max
            && ($managed === null || isset($managed[$tasks_id]) || time() - $asked < self::IDLE_DELAY), ARRAY_FILTER_USE_BOTH);
        if ($after !== $before) {
            self::writeAskedTasks($after);
        }
    }

    /** Attente minimale entre les deux constats d'une tâche due sans rien de préparé (secondes). */
    const IDLE_DELAY = 600;

    /**
     * Report d'une tâche sans cible, au plus (secondes) : une plage qui se peuple ensuite (découverte suivante, fiches
     * ramenées dans l'entité, règles, transfert à la main) est relevée dans les deux heures, pas à la fin d'une
     * période entière de la fréquence (un jour par défaut, jusqu'à un an) ; GLPI Inventory ne la reprend plus chaque
     * minute pour autant.
     */
    const IDLE_DEFER_MAX = 7200;

    /** Report d'une tâche sans cible : une période de la fréquence (une heure au moins), IDLE_DEFER_MAX au plus. */
    public static function idleDeferral(int $frequency_hours): int {
        return min(max(1, $frequency_hours) * 3600, self::IDLE_DEFER_MAX);
    }

    /** Mémoire des tâches dues sans cible (cache GLPI) : tasks_id => ['since' => int, 'until' => ?string]. */
    const IDLE_KEY = 'printgestion_idle_tasks';

    /**
     * Tâche due vue sans travail préparé ni en cours, sans base : 'watch' (premier constat, ou quelque chose a bougé
     * depuis : à revoir), 'defer' (toujours rien, au moins IDLE_DELAY après le premier constat et après un passage du
     * planificateur de GLPI Inventory : aucune cible, date de début à repousser), 'none' (travaux préparés : rien à
     * faire, mémoire oubliée).
     *
     * @param ?int   $last_end  fin du dernier relevé (horodatage) ou null
     * @param ?array $memo      constat précédent ['since' => int, 'until' => ?string] ou null
     * @param ?int   $scheduler dernier passage du planificateur (taskscheduler) ou null s'il n'a jamais tourné
     * @return array ['action' => 'none'|'watch'|'defer', 'since' => int]
     */
    public static function idleDecision(bool $prepared, ?int $last_end, ?array $memo, ?int $scheduler, int $now): array {
        if ($prepared) {
            return ['action' => 'none', 'since' => 0];
        }
        $since = (int) ($memo['since'] ?? 0);
        // Premier constat, ancien report terminé (date échue), ou relevé rendu depuis : on recommence à observer.
        if ($since <= 0 || ($memo['until'] ?? null) !== null || ($last_end !== null && $last_end >= $since) || $since > $now) {
            return ['action' => 'watch', 'since' => $now];
        }
        if ($now - $since >= self::IDLE_DELAY && $scheduler !== null && $scheduler > $since) {
            return ['action' => 'defer', 'since' => $since];
        }
        return ['action' => 'watch', 'since' => $since];
    }

    /** Dernier passage de la tâche « taskscheduler » de GLPI Inventory (horodatage), null si absente ou jamais passée. */
    private static function getSchedulerLastRun(): ?int {
        global $DB;

        $cron = $DB->request([
            'SELECT' => ['lastrun'],
            'FROM'   => CronTask::getTable(),
            'WHERE'  => ['itemtype' => 'PluginGlpiinventoryTask', 'name' => 'taskscheduler'],
            'LIMIT'  => 1,
        ])->current();
        return is_array($cron) && !empty($cron['lastrun']) ? (int) strtotime((string) $cron['lastrun']) : null;
    }

    private static function readIdleTasks(): array {
        global $GLPI_CACHE;

        try {
            $idle = $GLPI_CACHE->get(self::IDLE_KEY);
        } catch (Throwable $e) {
            return [];
        }
        return is_array($idle) ? $idle : [];
    }

    private static function writeIdleTasks(array $idle): void {
        global $GLPI_CACHE;

        try {
            if (empty($idle)) {
                $GLPI_CACHE->delete(self::IDLE_KEY);
            } else {
                // Plus long que la plus longue fréquence proposée : la date posée reste reconnue jusqu'à son échéance.
                $GLPI_CACHE->set(self::IDLE_KEY, $idle, 40 * DAY_TIMESTAMP);
            }
        } catch (Throwable $e) {
            // Sans cache : la tâche sans cible est revue aux passages suivants (date posée effacée puis reposée).
        }
    }

    /**
     * Relevé ou découverte demandé à la main : date de début effacée, les jobs peuvent être préparés tout de suite ; la
     * demande est retenue, applySchedule() ne repose pas de date avant que la sonde ait rendu.
     */
    public static function releaseTasks(array $tasks_ids): void {
        global $DB;

        $tasks_ids = array_values(array_filter(array_map('intval', $tasks_ids)));
        if (empty($tasks_ids) || !PluginPrintgestionCollectsetup::isAvailable()) {
            return;
        }
        self::assertInventoryTaskColumns();
        $DB->update(PluginGlpiinventoryTask::getTable(), ['datetime_start' => null], ['id' => $tasks_ids, 'datetime_end' => null]);
        self::writeAskedTasks(array_fill_keys($tasks_ids, time()) + self::readAskedTasks());
    }

    /**
     * Préparation des relevés par GLPI Inventory, pour la carte de santé : tâches actives gérées par le plugin (sans
     * date de fin passée), dernière préparation de jobs de chacune, et tâche automatique « taskscheduler » qui les
     * prépare.
     *
     * Une tâche est en retard quand aucun job n'a été préparé depuis max(cadence, contact) + contact + 2 h ; jamais
     * préparée, elle ne l'est que si le planificateur ne tourne pas (rien à préparer sinon). Jamais en
     * retard : une tâche dont la date de début est dans le futur (relevé volontairement repoussé), ou dont la cadence
     * dépasse la durée de conservation des journaux de GLPI Inventory (delete_task jours) — l'historique est purgé
     * avant l'échéance, on ne conclut pas.
     *
     * @return array ['managed' => int, 'late' => int, 'scheduler' => ?array ['lastrun' => ?string, 'mode' => ?int,
     *               'state' => ?int] (null : tâche absente), 'tasks' => [['tasks_id' => int, 'name' => string,
     *               'entities_id' => int, 'cadence_hours' => int, 'last_prepared' => ?string 'Y-m-d H:i:s',
     *               'expected_hours' => int, 'late' => bool], …]]
     * @throws RuntimeException colonnes attendues absentes (voir assertInventoryTaskColumns)
     */
    public static function getPreparationStatus(): array {
        global $DB;

        $status = ['managed' => 0, 'late' => 0, 'scheduler' => null, 'tasks' => []];
        if (!Plugin::isPluginActive('glpiinventory')) {
            return $status;
        }
        $cron = $DB->request([
            'SELECT' => ['lastrun', 'mode', 'state'],
            'FROM'   => CronTask::getTable(),
            'WHERE'  => ['itemtype' => 'PluginGlpiinventoryTask', 'name' => 'taskscheduler'],
            'LIMIT'  => 1,
        ])->current();
        if (is_array($cron)) {
            $status['scheduler'] = [
                'lastrun' => $cron['lastrun'] !== null ? (string) $cron['lastrun'] : null,
                'mode'    => $cron['mode'] !== null ? (int) $cron['mode'] : null,
                'state'   => $cron['state'] !== null ? (int) $cron['state'] : null,
            ];
        }

        $now   = time();
        // Planificateur arrêté : absent, jamais passé, ou pas depuis 2 h (il tourne chaque minute).
        $scheduler_down = $status['scheduler'] === null || $status['scheduler']['lastrun'] === null
            || (int) strtotime($status['scheduler']['lastrun']) < $now - 2 * HOUR_TIMESTAMP;
        $tasks = [];
        foreach (self::getManagedTasks() as $tasks_id => $task) {
            if ((int) $task['is_active'] === 1 && ($task['datetime_end'] === null || strtotime((string) $task['datetime_end']) > $now)) {
                $tasks[$tasks_id] = $task;
            }
        }
        if (empty($tasks)) {
            return $status;
        }
        // Durée de conservation des journaux des travaux (configuration de GLPI Inventory, en jours ; 20 par défaut) :
        // la tâche cleantaskjob efface au-delà.
        $config    = $DB->request([
            'SELECT' => ['value'],
            'FROM'   => 'glpi_plugin_glpiinventory_configs',
            'WHERE'  => ['type' => 'delete_task'],
            'LIMIT'  => 1,
        ])->current();
        $retention = is_array($config) && is_numeric($config['value']) ? max(0, (int) $config['value']) : 20;
        $contact   = self::getContactHours();

        // Dernière préparation de chaque travail, en une requête pour toutes les tâches (une par tâche avant : deux
        // tâches par client raccordé, 600 requêtes pour 300 clients à chaque onglet Déploiement Agent).
        $prepared_by_job = [];
        $all_jobs        = array_values(array_unique(array_merge(...array_values(array_map(static fn(array $task) => array_map('intval', (array) $task['jobs']), $tasks)))));
        foreach (array_chunk($all_jobs, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT'     => [
                    's.plugin_glpiinventory_taskjobs_id AS jobs_id',
                    new \Glpi\DBAL\QueryExpression('MAX(' . $DB->quoteName('l.date') . ') AS ' . $DB->quoteName('last_prepared')),
                ],
                'FROM'       => PluginGlpiinventoryTaskjoblog::getTable() . ' AS l',
                'INNER JOIN' => [PluginGlpiinventoryTaskjobstate::getTable() . ' AS s' => ['ON' => ['l' => 'plugin_glpiinventory_taskjobstates_id', 's' => 'id']]],
                'WHERE'      => [
                    's.plugin_glpiinventory_taskjobs_id' => $chunk,
                    'l.state'                            => PluginGlpiinventoryTaskjoblog::TASK_PREPARED,
                ],
                'GROUPBY'    => ['s.plugin_glpiinventory_taskjobs_id'],
            ]) as $row) {
                if (!empty($row['last_prepared'])) {
                    $prepared_by_job[(int) $row['jobs_id']] = (string) $row['last_prepared'];
                }
            }
        }

        foreach ($tasks as $tasks_id => $task) {
            $last = null;
            foreach ((array) $task['jobs'] as $jobs_id) {
                $date = $prepared_by_job[(int) $jobs_id] ?? null;
                if ($date !== null && ($last === null || strcmp($date, $last) > 0)) {
                    $last = $date;
                }
            }
            $cadence  = (int) self::getForEntity((int) $task['entities_id'])['hours'];
            $expected = max($cadence, $contact) + $contact + 2;
            $start    = $task['datetime_start'] !== null ? strtotime((string) $task['datetime_start']) : null;
            // Jamais préparée : en retard seulement si le planificateur ne tourne pas. Une plage encore sans
            // équipement découvert, ou un raccordement qui vient d'être lancé, n'a rien à préparer : pas une panne.
            $late     = ($last === null ? $scheduler_down : (int) strtotime($last) < $now - $expected * HOUR_TIMESTAMP)
                && !($start !== null && $start > $now)
                && $cadence <= $retention * 24;

            $status['tasks'][] = [
                'tasks_id'       => (int) $tasks_id,
                'name'           => (string) $task['name'],
                'entities_id'    => (int) $task['entities_id'],
                'cadence_hours'  => $cadence,
                'last_prepared'  => $last,
                'expected_hours' => $expected,
                'late'           => $late,
            ];
            $status['managed']++;
            if ($late) {
                $status['late']++;
            }
        }
        return $status;
    }

    public static function cronInfo($name) {
        return ['description' => __('Print Gestion : fréquence des relevés d\'imprimantes par entité (tâches GLPI Inventory)', 'printgestion')];
    }

    /** Tâche automatique (toutes les 15 minutes) : applique la fréquence de chaque entité à ses tâches. */
    public static function cronPrintgestionCollectSchedule($task = null) {
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            return 0;
        }
        $stats = self::applySchedule();
        if ($task instanceof CronTask) {
            $task->addVolume($stats['deferred'] + $stats['released'] + $stats['idle']);
            $task->log(sprintf(
                'Tâches : %d — date de début repoussée : %d — relevé dû : %d — en cours : %d — date de fin réglée à la main : %d — sans aucune cible, repoussée : %d',
                $stats['tasks'],
                $stats['deferred'],
                $stats['released'],
                $stats['running'],
                $stats['manual'],
                $stats['idle']
            ));
        }
        return $stats['deferred'] + $stats['released'] + $stats['idle'] > 0 ? 1 : 0;
    }

    // ── Affichage ─────────────────────────────────────────────────────────────

    /** Onglet « Déploiement Agent » de l'entité : fréquence des relevés, modifiable avant de générer le paquet. */
    /** Fréquence des relevés dans l'onglet de l'entité : une ligne et le réglage ; explications pour l'administrateur. */
    /**
     * Fréquence des relevés de l'entité : décision commerciale, pas une question de site. Le technicien n'en voit
     * rien (ni texte, ni champ, ni bouton) ; l'administrateur la règle dans un chevron fermé, sous les installeurs.
     */
    public static function showForEntity(Entity $entity): void {
        if (!PluginPrintgestionUi::isAdmin()) {
            return;
        }
        // Quatrième étape de l'onglet, après le raccordement : une carte à part, réservée à l'administrateur.
        echo "<div class='card mb-3' data-pg-admin='1'><div class='card-header'><h3 class='card-title mb-0'>"
            . htmlspecialchars(__('4. Fréquence des relevés', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</h3></div><div class='card-body'>";
        self::showAdminBlock($entity);
        echo "</div></div>";
    }

    private static function showAdminBlock(Entity $entity): void {
        $esc         = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $entities_id = (int) $entity->getID();
        $current     = self::getForEntity($entities_id);
        $contact     = self::getContactHours();

        echo "<div class='d-flex flex-wrap align-items-end gap-2'><div class='me-2'><i class='ti ti-clock me-1'></i>"
            . $esc(sprintf(__('Relevés des imprimantes : %1$s (%2$s)', 'printgestion'), self::getLabel($current['frequency'], $current['modifier']), self::getSourceLabel($current))) . "</div>";
        if (Session::haveRight('plugin_printgestion_config', UPDATE)) {
            echo "<form method='post' action='" . $esc(self::getFormURL()) . "' class='d-flex flex-wrap gap-2 align-items-end'>" . Html::hidden('entities_id', ['value' => $entities_id]);
            echo "<select class='form-select form-select-sm w-auto' name='frequency'>";
            foreach (['daily' => __('Tous les N jours', 'printgestion'), 'hourly' => __('Toutes les N heures', 'printgestion')] as $value => $label) {
                echo "<option value='{$value}'" . ($current['source'] === 'entity' && $current['frequency'] === $value ? ' selected' : '') . ">" . $esc($label) . "</option>";
            }
            if ($entities_id > 0) {
                echo "<option value='inherit'" . ($current['source'] !== 'entity' ? ' selected' : '') . ">" . $esc(__('Comme l\'entité parente', 'printgestion')) . "</option>";
            }
            echo "</select>";
            echo "<input type='number' class='form-control form-control-sm' style='width:6rem' name='modifier' min='1' max='365' value='" . (int) $current['modifier'] . "' aria-label='" . $esc(__('N', 'printgestion')) . "'>";
            echo "<button type='submit' name='save_frequency' value='1' class='btn btn-sm btn-outline-primary'><i class='ti ti-device-floppy me-1'></i>" . $esc(__('Enregistrer', 'printgestion')) . "</button>";
            echo Html::closeForm(false);
        }
        echo "</div>";

        // Juste dessous, le rythme du relevé des erreurs (script de sonde) : les deux réglages côte à côte.
        $errors = self::getErrorSetting($entities_id);
        echo "<div class='d-flex flex-wrap align-items-end gap-2 mt-2'><div class='me-2'><i class='ti ti-alert-octagon me-1'></i>"
            . $esc(sprintf(__('Erreurs des imprimantes : %1$s (%2$s)', 'printgestion'), self::getErrorLabel($errors['hours']), self::getSourceLabel($errors)))
            . PluginPrintgestionUi::hint(__('Bourrage, intervention demandée, entretien dû, texte de l\'écran : lus par le script de sonde, indépendamment de l\'inventaire. Le script passe toutes les trente minutes ; une sonde qui suit beaucoup d\'imprimantes les lit par roulement, les moins récemment lues d\'abord.', 'printgestion'))
            . "</div>";
        if (Session::haveRight('plugin_printgestion_config', UPDATE)) {
            echo "<form method='post' action='" . $esc(self::getFormURL()) . "' class='d-flex flex-wrap gap-2 align-items-end'>" . Html::hidden('entities_id', ['value' => $entities_id]);
            echo "<select class='form-select form-select-sm w-auto' name='error_hours' aria-label='" . $esc(__('Erreurs des imprimantes', 'printgestion')) . "'>";
            foreach (self::ERROR_CHOICES as $hours) {
                echo "<option value='{$hours}'" . ($errors['source'] === 'entity' && $errors['hours'] === $hours ? ' selected' : '') . ">" . $esc(self::getErrorLabel($hours)) . "</option>";
            }
            if ($entities_id > 0) {
                echo "<option value='inherit'" . ($errors['source'] !== 'entity' ? ' selected' : '') . ">" . $esc(__('Comme l\'entité parente', 'printgestion')) . "</option>";
            }
            echo "</select>";
            echo "<button type='submit' name='save_error_frequency' value='1' class='btn btn-sm btn-outline-primary'><i class='ti ti-device-floppy me-1'></i>" . $esc(__('Enregistrer', 'printgestion')) . "</button>";
            echo Html::closeForm(false);
        }
        echo "</div>";

        // En local (pas de GLPI Inventory), cette cadence n'est pas appliquée par GLPI : elle part sur le PC au
        // moment de l'installation. Le dire, plutôt que de laisser croire à un réglage à distance.
        $pilote  = PluginPrintgestionCollectsetup::isAvailable();
        $details = '';
        if ($pilote && $current['hours'] < $contact) {
            echo "<div class='alert alert-warning mt-2 mb-0'>" . $esc(sprintf(__('GLPI ne contacte les agents que toutes les %d h (Administration > Inventaire, fréquence d\'inventaire) : les relevés ne seront pas plus fréquents. Réglez-la à 1 heure pour permettre des relevés plus rapprochés.', 'printgestion'), $contact)) . "</div>";
        }
        $details .= "<p class='small mb-1'>" . $esc($pilote ? sprintf(
            __('Appliquée par GLPI aux tâches de découverte et d\'inventaire réseau des raccordements de cette entité : rien à régler sur la sonde, rien à réinstaller pour la changer. Au plus souvent, la fréquence d\'inventaire de GLPI (%d h), à laquelle les agents le contactent. Une imprimante n\'est dite muette qu\'après %d jours sans relevé.', 'printgestion'),
            $contact,
            self::getSilentDaysForEntity($entities_id)
        ) : sprintf(
            __('Sans GLPI Inventory, les sondes scannent en local : cette cadence est écrite sur le PC au moment de l\'installation, et se change ensuite sur place (ToolBox de l\'agent) ou en réinstallant la sonde. La modifier ici ne touche pas les sondes déjà posées ; elle servira aux prochaines. Une imprimante n\'est dite muette qu\'après %d jours sans relevé.', 'printgestion'),
            self::getSilentDaysForEntity($entities_id)
        )) . "</p>";
        try {
            $tasks = self::getManagedTasks([$entities_id]);
        } catch (RuntimeException $e) {
            echo PluginPrintgestionUi::statusLine('error', __('Fréquence des relevés hors service — GLPI Inventory a changé de structure, Print Gestion est à mettre à jour', 'printgestion'));
            return;
        }
        if (!empty($tasks)) {
            $details .= "<ul class='small mb-0'>";
            foreach ($tasks as $task) {
                $start = $task['datetime_start'] !== null ? strtotime((string) $task['datetime_start']) : null;
                $details .= "<li>" . $esc(sprintf(
                    __('« %1$s » : %2$s', 'printgestion'),
                    $task['name'],
                    $task['datetime_end'] !== null
                        ? __('plage de dates réglée à la main dans GLPI Inventory, fréquence non appliquée', 'printgestion')
                        : ($start !== null && $start > time()
                            ? sprintf(__('prochain relevé pas avant le %s', 'printgestion'), Html::convDateTime(date('Y-m-d H:i:s', $start)))
                            : __('relevé au prochain contact de la sonde', 'printgestion'))
                )) . "</li>";
            }
            $details .= "</ul>";
        }
        // Comment la fréquence s'applique, et les tâches concernées : derrière un chevron, la ligne et son réglage
        // suffisent à l'écran.
        echo PluginPrintgestionUi::adminDetails(__('Comment la fréquence s\'applique', 'printgestion'), $details);
    }

    static function uninstall(Migration $migration) {
        global $DB;

        $task = new CronTask();
        if ($task->getFromDBbyName(self::class, 'PrintgestionCollectSchedule')) {
            $task->delete(['id' => (int) $task->getID()]);
        }
        $DB->dropTable(self::getTable(), true);
        return true;
    }
}
