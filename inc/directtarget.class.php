<?php
/**
 * PluginPrintgestionDirecttarget — « Relever quand même » (module Collecte SNMP / Déploiement Agent, 1.0.4).
 *
 * Depuis une plage IP, GLPI Inventory ne relève que les imprimantes de l'entité de la plage ou de ses entités mères
 * (PluginPrintgestionEntityscope::inventoryReaches). Une imprimante que la sonde voit dans ses plages mais rangée dans
 * une entité sœur, fille ou étrangère n'est jamais relevée. Le meilleur geste est souvent de déplacer la sonde
 * (PluginPrintgestionProbemove) ; sinon, l'imprimante devient une cible directe {"Printer": id} du job d'inventaire
 * réseau de la sonde : GLPI Inventory ne filtre pas ces cibles par entité, les relevés vont à la fiche, dans son
 * entité actuelle. Rien n'est déplacé.
 *
 * Garde-fous, revérifiés au moment d'écrire : imprimante vue par cette sonde (adresses du raccordement), pas à la
 * corbeille, numéro de série non vide, non générique et unique dans GLPI corbeille comprise (la règle d'import « by
 * serial » mettrait sinon à jour une autre fiche), identifiant SNMP posé, entité sans transfert automatique (un
 * inventaire la ferait passer dans l'entité de la sonde), droits sur les deux entités et sur les imprimantes.
 *
 * Aucune table : les cibles sont celles du job de GLPI Inventory créé par l'assistant. Journal : raccordement,
 * historique de l'imprimante et de la sonde, printgestion.log.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionDirecttarget {

    public static string $rightname = 'plugin_printgestion_deploiement';

    /** État d'une imprimante de la page : peut être ajoutée, écartée (avec sa raison), déjà relevée par cible directe. */
    const ELIGIBLE = 'eligible';
    const REFUSED  = 'refused';
    const TARGETED = 'targeted';

    /** @var array<int, array> raccordements_id => imprimantes de la page, une fois par requête */
    private static array $memo = [];

    public static function getUrl(int $raccordements_id): string {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/directtarget.php?id=' . $raccordements_id;
    }

    /** Ajouter ou retirer une cible : module actif, Déploiement en modification, imprimantes en modification. */
    public static function canEdit(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('deploiement')
            && Session::haveRight(self::$rightname, UPDATE)
            && Session::haveRight(Printer::$rightname, UPDATE);
    }

    /** Nombre d'imprimantes du raccordement que l'utilisateur peut faire relever dans leur entité actuelle. */
    public static function countEligible(int $raccordements_id): int {
        if (!self::canEdit()) {
            return 0;
        }
        $racc = self::loadRaccordement($raccordements_id);
        if ($racc === null) {
            return 0;
        }
        return count(array_filter(self::getCandidates($racc), static fn(array $c): bool => $c['state'] === self::ELIGIBLE));
    }

    /** Raccordement d'une entité de l'utilisateur, ou null. */
    public static function loadRaccordement(int $raccordements_id): ?PluginPrintgestionRaccordement {
        $racc = new PluginPrintgestionRaccordement();
        if ($raccordements_id <= 0 || !$racc->getFromDB($raccordements_id)
            || !Session::haveAccessToEntity((int) $racc->fields['entities_id'])) {
            return null;
        }
        return $racc;
    }

    /** Identifiants d'un type dans une liste de GLPI Inventory ([{"Type":"id"}, …]). */
    private static function idsOf(array $list, string $itemtype): array {
        $ids = [];
        foreach ($list as $entry) {
            if (is_array($entry) && isset($entry[$itemtype]) && (int) $entry[$itemtype] > 0) {
                $ids[] = (int) $entry[$itemtype];
            }
        }
        return $ids;
    }

    /**
     * Jobs d'inventaire réseau créés par l'assistant pour la sonde de ce raccordement (tâches du raccordement, nom
     * préfixé, cette sonde seule) : les seuls que Print Gestion modifie. Une lecture indexée par les tâches.
     *
     * @return array<int, array{id: int, tasks_id: int, task_name: string, task_entities_id: int, is_active: bool,
     *     printer_ids: int[]}>
     */
    public static function getOwnJobs(PluginPrintgestionRaccordement $racc): array {
        global $DB;

        if (!PluginPrintgestionCollectsetup::isAvailable()) {
            return [];
        }
        $tasks = PluginPrintgestionCollectsetup::getTaskIds($racc, 'networkinventory');
        if ($tasks === []) {
            return [];
        }
        $agents_id = (int) $racc->fields['agents_id'];
        $jobs      = [];
        foreach ($DB->request([
            'SELECT'     => ['j.id', 'j.targets', 'j.actors', 't.id AS tasks_id', 't.name AS task_name', 't.entities_id AS task_entities_id', 't.is_active'],
            'FROM'       => PluginGlpiinventoryTaskjob::getTable() . ' AS j',
            'INNER JOIN' => [
                PluginGlpiinventoryTask::getTable() . ' AS t' => ['ON' => ['j' => 'plugin_glpiinventory_tasks_id', 't' => 'id']],
            ],
            'WHERE'      => ['j.plugin_glpiinventory_tasks_id' => $tasks, 'j.method' => 'networkinventory'],
            'ORDER'      => ['j.id'],
        ]) as $row) {
            $actors = (array) importArrayFromDB((string) $row['actors']);
            if (!str_starts_with((string) $row['task_name'], PluginPrintgestionCollectsetup::NAME_PREFIX)
                || self::idsOf($actors, Agent::class) !== [$agents_id] || self::idsOf($actors, Computer::class) !== []) {
                continue;
            }
            $jobs[(int) $row['id']] = [
                'id'               => (int) $row['id'],
                'tasks_id'         => (int) $row['tasks_id'],
                'task_name'        => (string) $row['task_name'],
                'task_entities_id' => (int) $row['task_entities_id'],
                'is_active'        => (int) $row['is_active'] === 1,
                'printer_ids'      => self::idsOf((array) importArrayFromDB((string) $row['targets']), Printer::class),
            ];
        }
        return $jobs;
    }

    /** Job où ajouter les cibles : le premier job actif de l'assistant, sinon null. */
    private static function getWritableJob(array $jobs): ?array {
        foreach ($jobs as $job) {
            if ($job['is_active']) {
                return $job;
            }
        }
        return null;
    }

    /**
     * Imprimantes déjà relevées par une autre sonde que $agents_id (couverture en cache), avec « la sonde « nom » » —
     * nom masqué sans accès à son entité. Une sonde muette (sans contact depuis le délai des sondes muettes) ne compte pas :
     * elle ne relève plus rien. Une lecture des agents en cause.
     *
     * @param int[] $printer_ids
     * @return array<int, string> printers_id => la sonde, à insérer dans une phrase
     */
    private static function getOtherProbes(array $printer_ids, int $agents_id): array {
        global $DB;

        $wanted = array_fill_keys(array_map('intval', $printer_ids), true);
        $by     = [];
        foreach (PluginPrintgestionAgentalert::getCachedCoverage() as $other => $printers) {
            if ((int) $other === $agents_id || !is_array($printers)) {
                continue;
            }
            foreach (array_keys(array_intersect_key($printers, $wanted)) as $printers_id) {
                $by[(int) $printers_id][] = (int) $other;
            }
        }
        if ($by === []) {
            return [];
        }
        $cutoff = date('Y-m-d H:i:s', time() - PluginPrintgestionCollect::getSilentDays() * DAY_TIMESTAMP);
        $names  = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'entities_id', 'last_contact'],
            'FROM'   => Agent::getTable(),
            'WHERE'  => ['id' => array_values(array_unique(array_merge(...array_values($by))))],
        ]) as $row) {
            if (empty($row['last_contact']) || (string) $row['last_contact'] < $cutoff) {
                continue;
            }
            $names[(int) $row['id']] = Session::haveAccessToEntity((int) $row['entities_id'])
                ? sprintf(__('la sonde « %s »', 'printgestion'), (string) $row['name'])
                : __('une sonde d\'une entité hors de vos droits', 'printgestion');
        }
        $out = [];
        foreach ($by as $printers_id => $agents) {
            foreach ($agents as $other) {
                if (isset($names[$other])) {
                    $out[$printers_id] = $names[$other];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Imprimantes du raccordement hors de portée de la sonde, et celles déjà relevées par cible directe, avec leur
     * état et la raison d'un refus. Quelques requêtes pour tout le raccordement, aucune par imprimante.
     *
     * @return array<int, array{id: int, name: string, serial: string, ip: string, entities_id: int, exists: bool,
     *     deleted: bool, relation: string, state: string, reason: string}>
     */
    public static function getCandidates(PluginPrintgestionRaccordement $racc, bool $fresh = false): array {
        global $DB;

        $raccordements_id = (int) $racc->getID();
        if (!$fresh && isset(self::$memo[$raccordements_id])) {
            return self::$memo[$raccordements_id];
        }
        $entities_id = (int) $racc->fields['entities_id'];
        $jobs        = self::getOwnJobs($racc);
        $writable    = self::getWritableJob($jobs);
        $targeted    = [];
        foreach ($jobs as $job) {
            foreach ($job['printer_ids'] as $printers_id) {
                $targeted[$printers_id] = true;
            }
        }

        // Ce que la sonde a vu : les adresses du raccordement (index sur le raccordement).
        $ips = [];
        foreach ($DB->request([
            'SELECT' => ['ip', 'items_id'],
            'FROM'   => PluginPrintgestionRaccordement::IPS_TABLE,
            'WHERE'  => [
                'plugin_printgestion_raccordements_id' => $raccordements_id,
                'itemtype'                             => Printer::class,
                'items_id'                             => ['>', 0],
            ],
            'ORDER'  => ['ip_num'],
        ]) as $row) {
            $ips[(int) $row['items_id']] ??= (string) $row['ip'];
        }
        $ids = array_keys($ips + $targeted);
        if ($ids === []) {
            return self::$memo[$raccordements_id] = [];
        }

        $printers = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'serial', 'entities_id', 'is_deleted', 'is_template', 'snmpcredentials_id'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => $chunk],
            ]) as $row) {
                $printers[(int) $row['id']] = $row;
            }
        }

        // Numéros de série : nombre de fiches qui les portent, corbeille comprise, modèles exclus — ce que lit la règle
        // d'import « by serial ». Comparaison de la base (majuscules et espaces finaux ignorés), recomptée ici pareil.
        $normalize = static fn(string $serial): string => mb_strtolower(rtrim($serial));
        $serials   = [];
        foreach ($printers as $row) {
            $serial = trim((string) $row['serial']);
            if ($serial !== '') {
                $serials[$serial] = true;
            }
        }
        $holders = [];
        foreach (array_chunk(array_keys($serials), 500) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'serial'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['serial' => $chunk, 'is_template' => 0],
            ]) as $row) {
                $holders[$normalize((string) $row['serial'])][(int) $row['id']] = true;
            }
        }

        // Identifiants SNMP existants (corbeille des identifiants comprise, comme GLPI Inventory).
        $credentials = [];
        foreach ($printers as $row) {
            if ((int) $row['snmpcredentials_id'] > 0) {
                $credentials[(int) $row['snmpcredentials_id']] = false;
            }
        }
        if ($credentials !== []) {
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => SNMPCredential::getTable(), 'WHERE' => ['id' => array_keys($credentials)]]) as $row) {
                $credentials[(int) $row['id']] = true;
            }
        }

        $others    = self::getOtherProbes($ids, (int) $racc->fields['agents_id']);
        $transfers = [];
        $out       = [];
        foreach ($ids as $printers_id) {
            $row    = $printers[$printers_id] ?? null;
            $entity = $row !== null ? (int) $row['entities_id'] : -1;
            $c      = [
                'id'          => $printers_id,
                'name'        => $row !== null ? (string) $row['name'] : '',
                'serial'      => $row !== null ? trim((string) $row['serial']) : '',
                'ip'          => $ips[$printers_id] ?? '',
                'entities_id' => $entity,
                'exists'      => $row !== null && (int) $row['is_template'] === 0,
                'deleted'     => $row !== null && (int) $row['is_deleted'] === 1,
                'relation'    => $row !== null ? PluginPrintgestionEntityscope::relation($entities_id, $entity) : 'other',
                'state'       => '',
                'reason'      => '',
            ];
            if (isset($targeted[$printers_id])) {
                $c['state']  = self::TARGETED;
                $c['reason'] = match (true) {
                    !$c['exists'] => __('Fiche supprimée : cible à retirer.', 'printgestion'),
                    $c['deleted'] => __('À la corbeille : cible à retirer.', 'printgestion'),
                    PluginPrintgestionEntityscope::inventoryReaches($entities_id, $entity) => __('Relevée aussi par les plages de la sonde : la cible n\'est plus utile.', 'printgestion'),
                    isset($others[$printers_id]) => sprintf(__('Relevée aussi par %s : la cible n\'est plus utile.', 'printgestion'), $others[$printers_id]),
                    default       => '',
                };
                $out[$printers_id] = $c;
                continue;
            }
            // Purgée depuis la découverte, ou dans une entité que les plages relèvent (à la corbeille ou non) : ce n'est
            // pas une question d'entité, rien à proposer ici.
            if (!$c['exists'] || PluginPrintgestionEntityscope::inventoryReaches($entities_id, $entity)) {
                continue;
            }
            if (!isset($transfers[$entity])) {
                $transfers_id       = (int) Entity::getUsedConfig('transfers_strategy', $entity, 'transfers_id', 0);
                $transfers[$entity] = $transfers_id > 0 && countElementsInTable(Transfer::getTable(), ['id' => $transfers_id]) > 0;
            }
            $count         = count($holders[$normalize($c['serial'])] ?? []);
            $c['reason']   = match (true) {
                $c['deleted']                                             => __('À la corbeille.', 'printgestion'),
                !Session::haveAccessToEntity($entity)                     => __('Son entité est hors de vos droits.', 'printgestion'),
                // Deux sondes sur la même imprimante : relevés en double, deux sondes responsables.
                isset($others[$printers_id])                              => sprintf(__('Déjà relevée par %s.', 'printgestion'), $others[$printers_id]),
                $c['serial'] === ''                                       => __('Sans numéro de série : rien ne garantit que l\'inventaire retrouvera cette fiche.', 'printgestion'),
                PluginPrintgestionPrinterexclusion::isGenericSerial($c['serial']) => sprintf(__('Numéro de série générique (« %s ») : l\'inventaire pourrait mettre à jour une autre fiche.', 'printgestion'), $c['serial']),
                $count > 1                                                => sprintf(__('Numéro de série porté par %d fiches (corbeille comprise) : l\'inventaire pourrait mettre à jour une autre fiche.', 'printgestion'), $count),
                empty($credentials[(int) $row['snmpcredentials_id']])     => __('Pas d\'identifiant SNMP sur la fiche : GLPI Inventory ne la relèverait pas.', 'printgestion'),
                $transfers[$entity]                                       => __('Son entité transfère d\'office les équipements inventoriés : un relevé la ferait passer dans l\'entité de la sonde.', 'printgestion'),
                $jobs === []                                              => __('Aucune tâche d\'inventaire réseau de l\'assistant pour cette sonde : terminez d\'abord la configuration du raccordement.', 'printgestion'),
                $writable === null                                        => __('La tâche d\'inventaire réseau de la sonde est désactivée.', 'printgestion'),
                default                                                   => '',
            };
            $c['state']        = $c['reason'] === '' ? self::ELIGIBLE : self::REFUSED;
            $out[$printers_id] = $c;
        }
        return self::$memo[$raccordements_id] = $out;
    }

    /**
     * Ajoute des imprimantes comme cibles directes du job d'inventaire réseau de la sonde, puis relance la tâche.
     * Chaque garde-fou est revérifié ici ; une imprimante refusée est laissée de côté et dite.
     *
     * @param int[] $printer_ids
     * @return array{ok: bool, message: string}
     */
    public static function add(PluginPrintgestionRaccordement $racc, array $printer_ids): array {
        $no = static fn(string $message): array => ['ok' => false, 'message' => $message];
        if (!self::canEdit() || !Session::haveAccessToEntity((int) $racc->fields['entities_id'])) {
            return $no(__('Réservé au droit « Collecte SNMP / Déploiement Agent » en modification, avec le droit de modifier les imprimantes.', 'printgestion'));
        }
        $wanted = array_values(array_unique(array_filter(array_map('intval', $printer_ids))));
        if ($wanted === []) {
            return $no(__('Aucune imprimante cochée : rien n\'est ajouté.', 'printgestion'));
        }
        $candidates = self::getCandidates($racc, true);
        $accepted   = [];
        $refused    = [];
        foreach ($wanted as $printers_id) {
            $c = $candidates[$printers_id] ?? null;
            if ($c === null) {
                $refused[] = sprintf(__('n° %d : pas vue par cette sonde, ou déjà relevée par ses plages', 'printgestion'), $printers_id);
            } elseif ($c['state'] === self::REFUSED) {
                $refused[] = sprintf('%s : %s', $c['name'] !== '' ? $c['name'] : sprintf(__('n° %d', 'printgestion'), $printers_id), $c['reason']);
            } elseif ($c['state'] === self::ELIGIBLE) {
                $accepted[$printers_id] = $c;
            }
        }
        if ($accepted === []) {
            return $no(__('Aucune imprimante ajoutée.', 'printgestion') . ($refused === [] ? '' : ' ' . implode(' ; ', $refused)));
        }

        $job = self::getWritableJob(self::getOwnJobs($racc));
        if ($job === null) {
            return $no(__('La tâche d\'inventaire réseau de la sonde est introuvable ou désactivée : rien n\'est ajouté.', 'printgestion'));
        }
        // Cibles relues juste avant d'écrire : celles du moment, pas celles de l'affichage.
        $taskjob = new PluginGlpiinventoryTaskjob();
        if (!$taskjob->getFromDB($job['id'])) {
            return $no(__('La tâche d\'inventaire réseau de la sonde est introuvable : rien n\'est ajouté.', 'printgestion'));
        }
        $targets = array_values((array) importArrayFromDB((string) $taskjob->fields['targets']));
        $present = self::idsOf($targets, Printer::class);
        foreach (array_keys($accepted) as $printers_id) {
            if (!in_array($printers_id, $present, true)) {
                $targets[] = [Printer::class => (string) $printers_id];
            }
        }
        // GLPI Inventory refuse de modifier une tâche active, pas un de ses jobs.
        if (!$taskjob->update(['id' => $job['id'], 'targets' => exportArrayToDB($targets)])) {
            PluginPrintgestionLogger::error('directtarget', sprintf('Raccordement #%d : job #%d non mis à jour (cibles directes).', $racc->getID(), $job['id']));
            return $no(__('La tâche d\'inventaire réseau n\'a pas pu être modifiée : rien n\'est ajouté.', 'printgestion'));
        }
        self::afterChange($racc, $job['tasks_id']);

        $agents_id = (int) $racc->fields['agents_id'];
        $names     = [];
        foreach ($accepted as $printers_id => $c) {
            $names[] = sprintf('%s (n° %d)', $c['name'], $printers_id);
            Log::history($printers_id, Printer::class, [0, '', sprintf(
                __('Relevée hors de son entité par la sonde n° %1$d (raccordement n° %2$d, Print Gestion).', 'printgestion'),
                $agents_id,
                $racc->getID()
            )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            Log::history($agents_id, Agent::class, [0, '', sprintf(
                __('Relève hors de son entité l\'imprimante n° %1$d (raccordement n° %2$d, Print Gestion).', 'printgestion'),
                $printers_id,
                $racc->getID()
            )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        }
        $racc->addLog(4, 'info', sprintf(
            _n(
                'Relevée dans son entité actuelle (cible directe de la tâche « %2$s ») : %3$s.',
                'Relevées dans leur entité actuelle (cibles directes de la tâche « %2$s ») : %3$s.',
                count($accepted),
                'printgestion'
            ),
            count($accepted),
            $job['task_name'],
            implode(', ', $names)
        ));
        PluginPrintgestionLogger::info('directtarget', sprintf(
            'Raccordement #%d, sonde #%d : cible(s) directe(s) ajoutée(s) au job #%d : imprimante(s) %s.',
            $racc->getID(),
            $agents_id,
            $job['id'],
            implode(', ', array_map(static fn(int $id): string => '#' . $id, array_keys($accepted)))
        ));
        $message = sprintf(
            _n(
                '%d imprimante sera relevée dans son entité actuelle, au prochain passage de la sonde.',
                '%d imprimantes seront relevées dans leur entité actuelle, au prochain passage de la sonde.',
                count($accepted),
                'printgestion'
            ),
            count($accepted)
        );
        if ($refused !== []) {
            $message .= ' ' . __('Écartées :', 'printgestion') . ' ' . implode(' ; ', $refused);
        }
        return ['ok' => true, 'message' => $message];
    }

    /**
     * Retire une cible directe de tous les jobs de l'assistant de cette sonde, et annule ce qui attendait la sonde pour
     * elle. L'imprimante n'est plus relevée hors de son entité.
     *
     * @return array{ok: bool, message: string}
     */
    public static function remove(PluginPrintgestionRaccordement $racc, int $printers_id): array {
        global $DB;

        $no = static fn(string $message): array => ['ok' => false, 'message' => $message];
        if (!self::canEdit() || !Session::haveAccessToEntity((int) $racc->fields['entities_id'])) {
            return $no(__('Réservé au droit « Collecte SNMP / Déploiement Agent » en modification, avec le droit de modifier les imprimantes.', 'printgestion'));
        }
        $removed = 0;
        foreach (self::getOwnJobs($racc) as $job) {
            if (!in_array($printers_id, $job['printer_ids'], true)) {
                continue;
            }
            $taskjob = new PluginGlpiinventoryTaskjob();
            if (!$taskjob->getFromDB($job['id'])) {
                continue;
            }
            $targets = array_values(array_filter(
                (array) importArrayFromDB((string) $taskjob->fields['targets']),
                static fn($target): bool => !is_array($target) || (int) ($target[Printer::class] ?? 0) !== $printers_id
            ));
            if (!$taskjob->update(['id' => $job['id'], 'targets' => exportArrayToDB($targets)])) {
                PluginPrintgestionLogger::error('directtarget', sprintf('Raccordement #%d : job #%d non mis à jour (retrait de l\'imprimante #%d).', $racc->getID(), $job['id'], $printers_id));
                return $no(__('La tâche d\'inventaire réseau n\'a pas pu être modifiée : la cible reste en place.', 'printgestion'));
            }
            // Ce qui était préparé pour elle et pas encore remis à la sonde : annulé.
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => PluginGlpiinventoryTaskjobstate::getTable(),
                'WHERE'  => [
                    'plugin_glpiinventory_taskjobs_id' => $job['id'],
                    'itemtype'                         => Printer::class,
                    'items_id'                         => $printers_id,
                    'state'                            => PluginGlpiinventoryTaskjobstate::PREPARED,
                ],
            ]) as $row) {
                $state = new PluginGlpiinventoryTaskjobstate();
                if ($state->getFromDB((int) $row['id'])) {
                    $state->cancel(__('Cible directe retirée par Print Gestion.', 'printgestion'));
                }
            }
            $removed++;
        }
        if ($removed === 0) {
            return $no(__('Cette imprimante n\'est pas une cible directe de la sonde : rien à retirer.', 'printgestion'));
        }
        self::afterChange($racc, 0);

        $agents_id = (int) $racc->fields['agents_id'];
        $printer   = new Printer();
        $name      = $printer->getFromDB($printers_id) ? (string) $printer->fields['name'] : '';
        if ($name !== '') {
            Log::history($printers_id, Printer::class, [0, '', sprintf(
                __('Plus relevée hors de son entité par la sonde n° %1$d (raccordement n° %2$d, Print Gestion).', 'printgestion'),
                $agents_id,
                $racc->getID()
            )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        }
        Log::history($agents_id, Agent::class, [0, '', sprintf(
            __('Ne relève plus hors de son entité l\'imprimante n° %1$d (raccordement n° %2$d, Print Gestion).', 'printgestion'),
            $printers_id,
            $racc->getID()
        )], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        $racc->addLog(4, 'info', sprintf(
            __('Cible directe retirée : %s ne sera plus relevée hors de son entité.', 'printgestion'),
            $name !== '' ? sprintf('%s (n° %d)', $name, $printers_id) : sprintf(__('imprimante n° %d', 'printgestion'), $printers_id)
        ));
        PluginPrintgestionLogger::info('directtarget', sprintf('Raccordement #%d, sonde #%d : cible directe retirée, imprimante #%d.', $racc->getID(), $agents_id, $printers_id));
        return ['ok' => true, 'message' => __('Cible retirée : l\'imprimante n\'est plus relevée hors de son entité.', 'printgestion')];
    }

    /**
     * Après un ajout ou un retrait : tâche relancée (ajout), lignes du raccordement revérifiées, couverture et raisons
     * de la sonde recalculées.
     */
    private static function afterChange(PluginPrintgestionRaccordement $racc, int $tasks_id): void {
        if ($tasks_id > 0) {
            // Date de début posée par la fréquence de l'entité : effacée pour relever tout de suite, comme l'assistant.
            PluginPrintgestionCollectfrequency::releaseTasks([$tasks_id]);
            $task = new PluginGlpiinventoryTask();
            if ($task->getFromDB($tasks_id) && (int) $task->fields['is_active'] === 1) {
                $task->forceRunning();
            }
        }
        // Cibles du moment : la vérification qui suit doit voir celle qu'on vient de poser ou de retirer.
        PluginPrintgestionEntityscope::resetInventoryCache();
        // Les lignes suivent tout de suite : « Dans une autre entité » devient « en attente de niveaux » (ajout), ou le
        // redevient (retrait). Le raccordement est souvent déjà terminé, et la tâche ne revérifie pas un raccordement
        // terminé à chaque passage : sans cela, le bandeau « pas relevées » et « Déplacer la sonde » restaient.
        if (in_array((string) $racc->fields['status'], [PluginPrintgestionRaccordement::STATUS_TRIGGERED, PluginPrintgestionRaccordement::STATUS_CLOSED], true)) {
            try {
                foreach ((PluginPrintgestionCollectsetup::verify($racc)['events'] ?? []) as [$level, $message]) {
                    if ($level !== 'info') {
                        $racc->addLog(4, $level, $message);
                    }
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('directtarget', sprintf('Raccordement #%d : vérification après le changement de cible interrompue, à refaire par « Vérifier ».', $racc->getID()), $e);
            }
        }
        PluginPrintgestionAgentalert::invalidateCoverageCache();
        PluginPrintgestionEntityscope::forgetZeroReason((int) $racc->fields['agents_id']);
        unset(self::$memo[(int) $racc->getID()]);
    }

    /** Imprimantes relevées par cible directe par la sonde du raccordement (jobs de l'assistant). */
    public static function countTargeted(PluginPrintgestionRaccordement $racc): int {
        $ids = [];
        foreach (self::getOwnJobs($racc) as $job) {
            foreach ($job['printer_ids'] as $printers_id) {
                $ids[$printers_id] = true;
            }
        }
        return count($ids);
    }

    /**
     * Avertissement de la page du raccordement : imprimantes relevées hors de leur entité par sa sonde, et le lien pour
     * les gérer. Chaîne vide s'il n'y en a pas. Une lecture indexée.
     */
    public static function renderRaccordementNotice(PluginPrintgestionRaccordement $racc): string {
        $count = self::countTargeted($racc);
        if ($count === 0) {
            return '';
        }
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        return "<div class='d-flex align-items-center gap-2 py-1 mb-2 border-start border-warning border-3 ps-2'><i class='ti ti-alert-triangle text-warning fs-2'></i>"
            . "<span class='fw-bold'>" . $esc(sprintf(
                _n('%d imprimante relevée hors de son entité par cette sonde', '%d imprimantes relevées hors de leur entité par cette sonde', $count, 'printgestion'),
                $count
            )) . "</span>"
            . PluginPrintgestionUi::hint(__('« Relever quand même » : cibles directes de la tâche d\'inventaire réseau, relevées dans leur entité actuelle, hors de la règle des plages de GLPI Inventory.', 'printgestion'))
            . "<a class='btn btn-sm btn-ghost-secondary ms-auto' href='" . $esc(self::getUrl((int) $racc->getID())) . "'><i class='ti ti-target-arrow me-1'></i>" . $esc(__('Gérer', 'printgestion')) . "</a></div>";
    }

    // ── Page ──────────────────────────────────────────────────────────────────

    /** Nom d'une imprimante pour l'écran : lien si son entité est dans les droits, sinon son numéro seul. */
    private static function printerLabel(array $c): string {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if (!$c['exists']) {
            return $esc(sprintf(__('Imprimante n° %d (supprimée)', 'printgestion'), $c['id']));
        }
        if (!Session::haveAccessToEntity((int) $c['entities_id'])) {
            return $esc(sprintf(__('Imprimante n° %d', 'printgestion'), $c['id']));
        }
        return "<a href='" . $esc(Printer::getFormURLWithID((int) $c['id'])) . "'>" . $esc($c['name'] !== '' ? $c['name'] : sprintf(__('Imprimante n° %d', 'printgestion'), $c['id'])) . "</a>";
    }

    /** Aperçu (ce qui sera ajouté, ce qui est écarté et pourquoi), ajout, retrait et inventaire immédiat. */
    public static function showPage(PluginPrintgestionRaccordement $racc): void {
        $esc              = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $raccordements_id = (int) $racc->getID();
        $entities_id      = (int) $racc->fields['entities_id'];
        $agents_id        = (int) $racc->fields['agents_id'];
        $can_edit         = self::canEdit();
        $candidates       = self::getCandidates($racc);
        $groups           = [self::ELIGIBLE => [], self::REFUSED => [], self::TARGETED => []];
        foreach ($candidates as $c) {
            $groups[$c['state']][] = $c;
        }
        $agent      = new Agent();
        $agent_name = $agent->getFromDB($agents_id) && Session::haveAccessToEntity((int) $agent->fields['entities_id'])
            ? (string) $agent->fields['name']
            : sprintf(__('n° %d', 'printgestion'), $agents_id);
        $help = '<p>' . $esc(__('Depuis une plage IP, GLPI Inventory ne relève que les imprimantes de l\'entité de la plage ou de ses entités mères. Une imprimante rangée dans une entité sœur ou fille de celle de la sonde n\'est jamais relevée, même si la sonde la voit.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('« Relever » l\'ajoute comme cible directe de la tâche d\'inventaire réseau de la sonde : GLPI Inventory ne filtre pas ces cibles par entité. Rien n\'est déplacé : niveaux, compteurs et alertes vont à la fiche, dans son entité actuelle, avec ses contrats.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('Écartées d\'office : imprimante à la corbeille, numéro de série vide, générique ou porté par une autre fiche (corbeille comprise), sans identifiant SNMP, déjà relevée par une autre sonde, ou dans une entité qui transfère d\'office les équipements inventoriés.', 'printgestion')) . '</p>'
            . '<p class="mb-0">' . $esc(__('« Retirer » rend l\'imprimante à la règle des plages : elle n\'est plus relevée par cette sonde.', 'printgestion')) . '</p>';

        echo "<div class='card mb-3'><div class='card-header d-flex align-items-center'><h3 class='card-title mb-0'><i class='ti ti-target-arrow me-1'></i>"
            . $esc(__('Relever dans leur entité actuelle', 'printgestion')) . "</h3>"
            . "<div class='ms-auto'>" . PluginPrintgestionUi::infoButton(__('Relever dans leur entité actuelle', 'printgestion'), $help, true) . "</div></div><div class='card-body'>";
        echo "<p class='text-muted mb-3'>" . $esc(sprintf(
            __('Raccordement n° %1$d · sonde « %2$s » · %3$s', 'printgestion'),
            $raccordements_id,
            $agent_name,
            PluginPrintgestionEntityscope::entityLabel($entities_id)
        )) . "</p>";

        if ($candidates === []) {
            echo PluginPrintgestionUi::emptyState(
                __('Aucune imprimante de ce raccordement n\'est hors de portée de la sonde : rien à relever en plus.', 'printgestion'),
                [__('Retour au raccordement', 'printgestion') => PluginPrintgestionRaccordement::getPageURL($raccordements_id, null, 4)]
            );
            echo "</div></div>";
            return;
        }

        // D'abord le meilleur geste : toutes les imprimantes hors de portée (déjà relevées par cible directe comprises)
        // dans une seule entité → y déplacer la sonde.
        $outside = [];
        foreach ($candidates as $c) {
            if ($c['exists'] && !$c['deleted'] && !PluginPrintgestionEntityscope::inventoryReaches($entities_id, (int) $c['entities_id'])) {
                $outside[(int) $c['entities_id']] = true;
            }
        }
        if (count($outside) === 1) {
            $target = (int) array_key_first($outside);
            if ($target !== $entities_id && PluginPrintgestionProbemove::canMove($agents_id, $target)) {
                echo "<div class='d-flex align-items-start gap-2 border-start border-primary border-3 ps-2 py-1 mb-3'><i class='ti ti-arrows-move text-primary fs-2'></i><div>"
                    . "<div class='fw-bold'>" . $esc(sprintf(__('Mieux : déplacer la sonde vers %s', 'printgestion'), PluginPrintgestionEntityscope::entityLabel($target))) . "</div>"
                    . "<div class='text-muted small'>" . $esc(__('Ses plages et ses tâches suivent : ces imprimantes seront relevées normalement, sans exception à suivre.', 'printgestion')) . "</div>"
                    . "<a class='btn btn-sm btn-primary mt-2' href='" . $esc(PluginPrintgestionProbemove::getMoveUrl($agents_id, $target)) . "'><i class='ti ti-arrows-move me-1'></i>" . $esc(__('Déplacer la sonde…', 'printgestion')) . "</a>"
                    . "</div></div>";
            }
        }

        $table_head = static fn(array $labels): string => "<div class='table-responsive'><table class='table table-sm table-hover align-middle mb-2'><thead><tr>"
            . implode('', array_map(static fn(string $label): string => '<th>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</th>', $labels))
            . "</tr></thead><tbody>";
        $relation = static fn(array $c): string => $esc(PluginPrintgestionEntityscope::entityLabel((int) $c['entities_id']))
            . " <span class='text-muted small'>(" . $esc(PluginPrintgestionEntityscope::relationLabel((string) $c['relation'])) . ")</span>";

        if ($groups[self::ELIGIBLE] !== []) {
            $count = count($groups[self::ELIGIBLE]);
            echo "<h4 class='mb-2'>" . $esc(sprintf(
                _n('%d imprimante peut être relevée dans son entité actuelle', '%d imprimantes peuvent être relevées dans leur entité actuelle', $count, 'printgestion'),
                $count
            )) . PluginPrintgestionUi::hint(__('Elles deviennent des cibles directes de la tâche d\'inventaire réseau de la sonde. Rien n\'est déplacé ; retrait possible à tout moment.', 'printgestion')) . "</h4>";
            if ($can_edit) {
                echo "<form method='post' action='" . $esc(self::getUrl($raccordements_id)) . "'>" . Html::hidden('id', ['value' => $raccordements_id]);
            }
            echo $table_head([$can_edit ? '' : '#', __('Imprimante', 'printgestion'), __('N° de série', 'printgestion'), __('Adresse IP', 'printgestion'), __('Entité', 'printgestion')]);
            foreach ($groups[self::ELIGIBLE] as $c) {
                $box = $can_edit
                    ? "<input type='checkbox' class='form-check-input' name='printers[]' value='" . (int) $c['id'] . "' checked aria-label='" . $esc($c['name']) . "'>"
                    : (string) (int) $c['id'];
                echo "<tr><td>{$box}</td><td>" . self::printerLabel($c) . "</td><td>" . $esc($c['serial']) . "</td><td>" . $esc($c['ip']) . "</td><td>" . $relation($c) . "</td></tr>";
            }
            echo "</tbody></table></div>";
            if ($can_edit) {
                echo "<button type='submit' name='add' value='1' data-pg-submit-once='1' class='btn btn-primary'><i class='ti ti-target-arrow me-1'></i>"
                    . $esc(__('Relever les imprimantes cochées', 'printgestion')) . "</button>"
                    . Html::closeForm(false);
            } else {
                echo "<p class='text-muted small mb-0'>" . $esc(__('Réservé au droit « Collecte SNMP / Déploiement Agent » en modification, avec le droit de modifier les imprimantes.', 'printgestion')) . "</p>";
            }
        }

        if ($groups[self::REFUSED] !== []) {
            $items = '';
            foreach ($groups[self::REFUSED] as $c) {
                $items .= "<li>" . self::printerLabel($c) . ($c['ip'] !== '' ? " <span class='text-muted small'>" . $esc($c['ip']) . "</span>" : '') . " — " . $esc($c['reason']) . "</li>";
            }
            $count = count($groups[self::REFUSED]);
            echo PluginPrintgestionUi::foldedNote(
                sprintf(_n('%d imprimante écartée, et pourquoi', '%d imprimantes écartées, et pourquoi', $count, 'printgestion'), $count),
                "<ul class='mb-0'>{$items}</ul>"
            );
        }

        if ($groups[self::TARGETED] !== []) {
            $count = count($groups[self::TARGETED]);
            echo "<div class='d-flex align-items-center gap-2 border-start border-warning border-3 ps-2 py-1 mt-3 mb-2'><i class='ti ti-alert-triangle text-warning fs-2'></i><span class='fw-bold'>"
                . $esc(sprintf(
                    _n('%d imprimante relevée hors de son entité par cette sonde', '%d imprimantes relevées hors de leur entité par cette sonde', $count, 'printgestion'),
                    $count
                )) . "</span>"
                . PluginPrintgestionUi::hint(__('Cibles directes : relevées dans leur entité actuelle, hors de la règle des plages. « Retirer » les rend à cette règle.', 'printgestion'))
                . "</div>";
            echo $table_head([__('Imprimante', 'printgestion'), __('Adresse IP', 'printgestion'), __('Entité', 'printgestion'), __('Note', 'printgestion'), '']);
            foreach ($groups[self::TARGETED] as $c) {
                $action = '';
                if ($can_edit) {
                    $action = "<form method='post' action='" . $esc(self::getUrl($raccordements_id)) . "' class='d-inline'>"
                        . Html::hidden('id', ['value' => $raccordements_id]) . Html::hidden('printers_id', ['value' => (int) $c['id']])
                        . "<button type='submit' name='remove' value='1' data-pg-submit-once='1' class='btn btn-sm btn-outline-secondary'><i class='ti ti-x me-1'></i>" . $esc(__('Retirer', 'printgestion')) . "</button>"
                        . Html::closeForm(false);
                }
                echo "<tr><td>" . self::printerLabel($c) . "</td><td>" . $esc($c['ip']) . "</td><td>" . ($c['exists'] ? $relation($c) : '—') . "</td><td class='text-muted small'>" . $esc($c['reason']) . "</td><td class='text-end'>{$action}</td></tr>";
            }
            echo "</tbody></table></div>";
            // Un geste à part : demander à la sonde de passer tout de suite, plutôt qu'à son prochain contact.
            if ($can_edit && PluginPrintgestionProbekey::getForAgent($agents_id) !== null) {
                echo "<form method='post' action='" . $esc(self::getUrl($raccordements_id)) . "' class='d-flex align-items-center gap-1'>"
                    . Html::hidden('id', ['value' => $raccordements_id])
                    . "<button type='submit' name='agent_now' value='1' data-pg-submit-once='1' class='btn btn-outline-primary'><i class='ti ti-player-play me-1'></i>" . $esc(__('Inventaire immédiat', 'printgestion')) . "</button>"
                    . PluginPrintgestionUi::hint(__('La sonde contacte GLPI tout de suite : le relevé part sans attendre son prochain passage.', 'printgestion'))
                    . Html::closeForm(false);
            }
        }
        echo "</div></div>";
    }
}
