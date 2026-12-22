<?php
/**
 * PluginPrintgestionCollectsetup — configuration de collecte SNMP dans GLPI Inventory pour un
 * raccordement d'imprimantes (module Collecte SNMP / Déploiement Agent, phase 2).
 *
 * Objets créés en PHP avec les classes de GLPI Inventory, avec les valeurs exactes que laissent ses
 * écrans (relevées en base après une configuration faite à la main dans l'interface) :
 * - plage IP : name, entities_id, ip_start, ip_end ;
 * - identifiants SNMP liés à la plage : rank = rang le plus élevé + 1 ;
 * - modules de la sonde : identifiant de l'agent, en texte, dans « exceptions » de NETWORKDISCOVERY
 *   et NETWORKINVENTORY (une exception inverse l'activation globale pour cet agent) ;
 * - une tâche par méthode, GLPI Inventory ne gérant plus plusieurs jobs dans une tâche : tâche créée
 *   inactive, job avec targets [{"PluginGlpiinventoryIPRange":"<id>"}], actors [{"Agent":"<id>"}] et
 *   restrict_to_task_entity = 1, puis tâche activée (une tâche active ne se modifie plus).
 *
 * L'existant est vérifié avant toute écriture, dans l'entité et pour la sonde : deux clients, ou deux
 * sites d'un même client, ont souvent le même réseau privé, leurs plages ne se gênent pas. Rien n'est
 * créé en double, rien n'est créé si une vérification échoue, les écritures sont faites dans une
 * transaction. Le résultat d'une adresse ne tient compte que des équipements cités par les journaux
 * des tâches de la sonde depuis le déclenchement : jamais de l'équipement d'un autre client à la même
 * adresse.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionCollectsetup {

    /** Méthode de tâche GLPI Inventory => module d'agent correspondant. */
    const METHODS = [
        'networkdiscovery' => 'NETWORKDISCOVERY',
        'networkinventory' => 'NETWORKINVENTORY',
    ];

    const RANGE_TYPE = 'PluginGlpiinventoryIPRange';

    /** Équipements cités par les journaux de découverte et d'inventaire réseau. */
    const DEVICE_TYPES = ['Printer', 'NetworkEquipment', 'Unmanaged', 'Computer', 'Phone'];

    /**
     * Versions de GLPI Inventory : 1.6.0 minimum (« GLPI v11 compatibility »), bloquant en dessous ; validée avec
     * 1.7.0 (GLPI 12), première de la série suivante 1.8.0 (GLPIINVENTORY_MAX_VERSION). Une version plus récente
     * que la validée n'est jamais bloquante : une note pour les administrateurs, jusqu'au premier relevé de niveaux
     * réussi fait sous cette version par une tâche Print Gestion, vu par la vérification d'un raccordement ou par la
     * tâche automatique des raccordements (markInventoryVersionValidated(), dans glpi_configs) — elle revient avec la
     * version suivante.
     * Branche GLPI 11 : validée 1.6.12, série suivante 1.7.0.
     */
    const GLPIINVENTORY_MIN_VERSION    = '1.6.0';
    const GLPIINVENTORY_MAX_VERSION    = '1.8.0';
    const GLPIINVENTORY_TESTED_VERSION = '1.7.0';

    /** Clé de glpi_configs (contexte plugin:printgestion) : versions de GLPI Inventory confirmées par un relevé réel. */
    const KEY_INVENTORY_VALIDATED = 'glpiinventory_validated_versions';

    /**
     * Clé de glpi_configs : version pas encore confirmée, avec la date où Print Gestion l'a vue la première fois et le
     * dernier état de job de GLPI Inventory d'alors (JSON). Seul un relevé postérieur la confirme.
     */
    const KEY_INVENTORY_SEEN = 'glpiinventory_seen_version';

    /** Prérequis de GLPI Inventory, calculés une fois par requête. */
    private static ?array $prerequisites = null;

    /** Plugin GLPI Inventory actif, avec les classes utilisées ici. */
    public static function isAvailable(): bool {
        if (!Plugin::isPluginActive('glpiinventory')) {
            return false;
        }
        foreach ([
            'PluginGlpiinventoryTask', 'PluginGlpiinventoryTaskjob', 'PluginGlpiinventoryTaskjobstate',
            'PluginGlpiinventoryTaskjoblog', 'PluginGlpiinventoryIPRange', 'PluginGlpiinventoryIPRange_SNMPCredential',
            'PluginGlpiinventoryAgentmodule',
        ] as $class) {
            if (!class_exists($class)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Prérequis de GLPI Inventory pour l'assistant de raccordement, tous vérifiés avant sa première étape :
     * plugin installé, activé et chargé, version prise en charge, classes présentes, tâche automatique
     * « taskscheduler » (préparation des relevés périodiques) programmée. Chaque message dit où agir dans GLPI.
     * Tâche automatique qui n'a pas tourné récemment : avertissement seulement, la découverte lancée par
     * l'assistant partant quand même.
     *
     * « unverified » : version plus récente que la validée et pas encore confirmée par un relevé réel — une note
     * pour les administrateurs, ni bloquante ni avertissement. « seen » : date de sa première détection, notée une
     * fois dans glpi_configs ; seuls les relevés d'après la confirment.
     *
     * @return array ['blocking' => string[], 'warnings' => string[], 'unverified' => string, 'seen' => string, 'version' => string, 'installed' => bool]
     */
    public static function getPrerequisites(): array {
        if (self::$prerequisites !== null) {
            return self::$prerequisites;
        }
        // « installed » : le plugin est-il au moins posé sur ce GLPI ? Absent, c'est un choix — les sondes
        // scanneront en local. Posé mais inutilisable, c'est une panne. Les deux empêchent le pilotage, mais ne se
        // disent pas de la même façon à l'écran.
        $out    = ['blocking' => [], 'warnings' => [], 'unverified' => '', 'seen' => '', 'version' => '', 'installed' => false];
        $plugin = new Plugin();
        if (!$plugin->getFromDBbyDir('glpiinventory') || (int) $plugin->fields['state'] === Plugin::NOTINSTALLED) {
            $out['blocking'][] = sprintf(
                __('GLPI Inventory envoie aux sondes les plages IP à scanner : sans lui, chaque sonde scanne en local et rien ne se pilote depuis GLPI. L\'installer puis l\'activer dans Configuration → Plugins (version %s ou plus récente).', 'printgestion'),
                self::GLPIINVENTORY_MIN_VERSION
            );
            return self::$prerequisites = $out;
        }
        $out['installed'] = true;
        $out['version'] = (string) $plugin->fields['version'];
        $state          = (int) $plugin->fields['state'];
        if ($state !== Plugin::ACTIVATED) {
            $by_state = [
                Plugin::NOTACTIVATED   => __('GLPI Inventory est installé mais désactivé : Configuration → Plugins, « Activer ».', 'printgestion'),
                Plugin::TOBECONFIGURED => __('GLPI Inventory est installé mais pas configuré : Configuration → Plugins, terminer sa configuration, puis « Activer ».', 'printgestion'),
                Plugin::NOTUPDATED     => __('Les fichiers de GLPI Inventory ont changé de version mais sa mise à jour n\'est pas lancée : Configuration → Plugins, « Mettre à jour », puis « Activer ».', 'printgestion'),
                Plugin::TOBECLEANED    => __('GLPI Inventory est enregistré mais ses fichiers sont absents du dossier plugins/glpiinventory : remettre les fichiers de la version installée, ou le « Nettoyer » dans Configuration → Plugins puis le réinstaller.', 'printgestion'),
                Plugin::REPLACED       => __('GLPI Inventory est marqué comme remplacé par un autre plugin : Configuration → Plugins.', 'printgestion'),
            ];
            $out['blocking'][] = $by_state[$state] ?? sprintf(__('GLPI Inventory n\'est pas actif (état « %s ») : Configuration → Plugins.', 'printgestion'), Plugin::getState($state));
            return self::$prerequisites = $out;
        }
        if (!Plugin::isPluginActive('glpiinventory')) {
            $out['blocking'][] = __('GLPI Inventory est activé mais GLPI ne le charge pas (fichiers absents, ou version incompatible avec ce GLPI) : Configuration → Plugins.', 'printgestion');
            return self::$prerequisites = $out;
        }

        // Liste des versions confirmées lue seulement pour une version plus récente que la validée (une lecture de moins
        // par page dans le cas courant).
        $version_check     = self::checkVersion(
            $out['version'],
            version_compare($out['version'], self::GLPIINVENTORY_TESTED_VERSION, '>') ? self::getValidatedInventoryVersions() : []
        );
        $out['blocking']   = array_merge($out['blocking'], $version_check['blocking']);
        $out['unverified'] = $version_check['unverified'];
        if (!self::isAvailable()) {
            $out['blocking'][] = __('GLPI Inventory est actif mais ses classes sont introuvables (fichiers incomplets dans plugins/glpiinventory) : remettre les fichiers de la version installée.', 'printgestion');
        } elseif ($out['unverified'] !== '') {
            try {
                $out['seen'] = self::noteVersionSeen($out['version'])[0]['date'];
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('raccordement', sprintf('GLPI Inventory %s : date de première détection non notée, reprise au prochain affichage.', $out['version']), $e);
            }
        }
        $cron = new CronTask();
        if (!$cron->getFromDBbyName('PluginGlpiinventoryTask', 'taskscheduler')) {
            $out['blocking'][] = __('Tâche automatique « taskscheduler » de GLPI Inventory introuvable : c\'est elle qui prépare les relevés périodiques. Relancer la mise à jour de GLPI Inventory (Configuration → Plugins).', 'printgestion');
        } elseif ((int) $cron->fields['state'] === CronTask::STATE_DISABLE) {
            $out['blocking'][] = __('Tâche automatique « taskscheduler » de GLPI Inventory désactivée : la première découverte partirait, mais aucun relevé suivant. Configuration → Actions automatiques → taskscheduler : statut « Programmée ».', 'printgestion');
        } else {
            $lastrun = (string) ($cron->fields['lastrun'] ?? '');
            $delay   = max(2 * HOUR_TIMESTAMP, 10 * (int) $cron->fields['frequency']);
            if ($lastrun === '' || (int) strtotime($lastrun) < time() - $delay) {
                $out['warnings'][] = sprintf(
                    __('La tâche automatique « taskscheduler » de GLPI Inventory %s : vérifier que le cron de GLPI tourne (Configuration → Actions automatiques). La découverte lancée par l\'assistant part quand même, pas les relevés suivants.', 'printgestion'),
                    $lastrun === '' ? __('n\'a encore jamais tourné', 'printgestion') : sprintf(__('n\'a pas tourné depuis le %s', 'printgestion'), Html::convDateTime($lastrun))
                );
            }
        }
        return self::$prerequisites = $out;
    }

    /**
     * Borne de version de GLPI Inventory : plus ancienne que la version minimale = bloquant (l'assistant y crée
     * plages IP et tâches dans un format absent des anciennes versions). Plus récente que la version validée,
     * nouvelle série comprise : jamais bloquant ni avertissement, pour ne pas arrêter les techniciens à la sortie
     * d'une version de GLPI Inventory ; une note « unverified » pour les administrateurs, tant qu'aucun relevé réel
     * ne l'a confirmée ($validated : getValidatedInventoryVersions()). Une version que GLPI juge incompatible n'est
     * pas chargée : bloquée plus haut.
     *
     * @return array ['blocking' => string[], 'unverified' => string]
     */
    public static function checkVersion(string $version, array $validated = []): array {
        $out = ['blocking' => [], 'unverified' => ''];
        if (version_compare($version, self::GLPIINVENTORY_MIN_VERSION, '<')) {
            $out['blocking'][] = sprintf(
                __('GLPI Inventory %1$s est trop ancien pour l\'assistant, qui y crée les plages IP et les tâches des sondes : le mettre à jour en %2$s ou plus récent (Configuration → Plugins).', 'printgestion'),
                $version,
                self::GLPIINVENTORY_MIN_VERSION
            );
        } elseif (version_compare($version, self::GLPIINVENTORY_TESTED_VERSION, '>') && !in_array($version, $validated, true)) {
            $out['unverified'] = sprintf(
                version_compare($version, self::GLPIINVENTORY_MAX_VERSION, '>=')
                    ? __('GLPI Inventory %1$s ouvre une nouvelle série, après la %2$s validée avec Print Gestion. Le raccordement reste possible : cette note disparaît dès qu\'une sonde aura relevé des niveaux sous cette version.', 'printgestion')
                    : __('GLPI Inventory %1$s est plus récent que la %2$s validée avec Print Gestion. Le raccordement reste possible : cette note disparaît dès qu\'une sonde aura relevé des niveaux sous cette version.', 'printgestion'),
                $version,
                self::GLPIINVENTORY_TESTED_VERSION
            );
        }
        return $out;
    }

    /**
     * Versions de GLPI Inventory confirmées sur ce serveur : la version validée avec Print Gestion, plus celles
     * qu'un relevé réussi a confirmées (glpi_configs, contexte plugin:printgestion).
     *
     * @return string[]
     */
    public static function getValidatedInventoryVersions(): array {
        $raw  = Config::getConfigurationValue(PluginPrintgestionSchema::CONFIG_CONTEXT, self::KEY_INVENTORY_VALIDATED);
        $list = json_decode((string) $raw, true);
        $list = is_array($list) ? array_values(array_filter($list, static fn($v) => is_string($v) && preg_match('/^\d+(\.\d+){1,3}$/', $v))) : [];
        $list[] = self::GLPIINVENTORY_TESTED_VERSION;
        $list   = array_values(array_unique($list));
        usort($list, 'version_compare');
        return $list;
    }

    /**
     * Note la version installée de GLPI Inventory comme confirmée ($how : ce qui la confirme, pour le journal).
     * Déjà confirmée, ou pas plus récente que la validée : rien n'est écrit. Vrai si elle vient d'être ajoutée.
     */
    public static function markInventoryVersionValidated(string $version, string $how): bool {
        if (!preg_match('/^\d+(\.\d+){1,3}$/', $version) || !version_compare($version, self::GLPIINVENTORY_TESTED_VERSION, '>')) {
            return false;
        }
        $list = self::getValidatedInventoryVersions();
        if (in_array($version, $list, true)) {
            return false;
        }
        $list[] = $version;
        usort($list, 'version_compare');
        Config::setConfigurationValues(PluginPrintgestionSchema::CONFIG_CONTEXT, [self::KEY_INVENTORY_VALIDATED => json_encode(array_values($list))]);
        self::$prerequisites = null;
        PluginPrintgestionLogger::info('raccordement', sprintf('GLPI Inventory %1$s confirmé par un relevé réel : %2$s.', $version, $how));
        return true;
    }

    /**
     * Repère d'une version pas encore confirmée ($stored : valeur lue dans glpi_configs) : celui déjà noté pour cette
     * version, sinon un nouveau, daté de $now, après le dernier état de job $last_jobstate. Sans base.
     *
     * @return array{0: array{version: string, date: string, after: int}, 1: bool} repère, vrai s'il est à écrire
     */
    public static function versionMark($stored, string $version, string $now, int $last_jobstate): array {
        $mark = is_string($stored) ? json_decode($stored, true) : null;
        if (is_array($mark) && ($mark['version'] ?? null) === $version
            && is_string($mark['date'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $mark['date'])
            && is_int($mark['after'] ?? null) && $mark['after'] >= 0) {
            return [['version' => $version, 'date' => $mark['date'], 'after' => $mark['after']], false];
        }
        return [['version' => $version, 'date' => $now, 'after' => max(0, $last_jobstate)], true];
    }

    /**
     * Repère d'une version plus récente que la validée, pas encore confirmée : lu dans glpi_configs, noté la première
     * fois qu'elle est vue (maintenant, après le dernier état de job de GLPI Inventory). Seuls les relevés d'après
     * peuvent la confirmer.
     *
     * @return array{0: array{version: string, date: string, after: int}, 1: bool} repère, vrai s'il vient d'être noté
     */
    public static function noteVersionSeen(string $version): array {
        global $DB;

        [$mark, $write] = self::versionMark(
            Config::getConfigurationValue(PluginPrintgestionSchema::CONFIG_CONTEXT, self::KEY_INVENTORY_SEEN),
            $version,
            (string) Session::getCurrentTime(),
            0
        );
        if ($write) {
            $last          = $DB->request(['SELECT' => ['id'], 'FROM' => PluginGlpiinventoryTaskjobstate::getTable(), 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
            $mark['after'] = (int) ($last['id'] ?? 0);
            Config::setConfigurationValues(PluginPrintgestionSchema::CONFIG_CONTEXT, [self::KEY_INVENTORY_SEEN => json_encode($mark)]);
            PluginPrintgestionLogger::info('raccordement', sprintf('GLPI Inventory %s vu pour la première fois : confirmé au premier relevé de niveaux qui suivra.', $version));
        }
        return [$mark, $write];
    }

    /**
     * Lignes d'un raccordement qui prouvent un relevé fait sous la version installée : imprimante relevée (« found »),
     * dont le dernier relevé est réussi et daté d'après la première détection de la version ($since). Un relevé
     * d'avant la mise à jour, ou en erreur malgré des niveaux anciens, ne prouve rien. Sans base.
     *
     * @param array $results  résultats de classify() de la vérification
     * @param array $inventory getRuns() de l'inventaire réseau : 'done' et 'ok_dates' par « Printer::id »
     */
    public static function countVersionProofs(array $results, array $inventory, string $since): int {
        if ($since === '') {
            return 0;
        }
        $proofs = 0;
        foreach ($results as $result) {
            $key = Printer::class . '::' . (int) ($result['items_id'] ?? 0);
            if (($result['result'] ?? '') === 'found' && ($inventory['done'][$key] ?? null) === true
                && (string) ($inventory['ok_dates'][$key] ?? '') >= $since) {
                $proofs++;
            }
        }
        return $proofs;
    }

    /**
     * Même confirmation sans raccordement, pour la tâche automatique des raccordements tant que la note est affichée :
     * sans elle, la note resterait jusqu'au prochain raccordement alors que les relevés quotidiens réussissent. Preuve :
     * journal « OK » d'inventaire réseau d'une imprimante, dans un job d'une tâche Print Gestion, daté d'après la
     * première détection de la version, l'imprimante ayant des niveaux dans GLPI. Requête bornée par la clé primaire
     * des états de job, 20 imprimantes lues au plus.
     *
     * @return bool vrai si la version vient d'être confirmée
     */
    public static function confirmInventoryVersion(string $version, string $how): bool {
        global $DB;

        if (!preg_match('/^\d+(\.\d+){1,3}$/', $version) || !version_compare($version, self::GLPIINVENTORY_TESTED_VERSION, '>')) {
            return false;
        }
        [$mark, $written] = self::noteVersionSeen($version);
        if ($written) {
            // Notée à l'instant : aucun relevé ne peut encore la confirmer.
            return false;
        }
        $job_ids = [];
        foreach (self::getJobs('networkinventory') as $job) {
            if (str_starts_with((string) $job['task_name'], self::NAME_PREFIX)) {
                $job_ids[] = (int) $job['id'];
            }
        }
        if ($job_ids === []) {
            return false;
        }
        $printer_ids = [];
        foreach ($DB->request([
            'SELECT'     => ['s.items_id'],
            'DISTINCT'   => true,
            'FROM'       => PluginGlpiinventoryTaskjobstate::getTable() . ' AS s',
            'INNER JOIN' => [
                PluginGlpiinventoryTaskjoblog::getTable() . ' AS l' => ['ON' => ['l' => 'plugin_glpiinventory_taskjobstates_id', 's' => 'id']],
            ],
            'WHERE'      => [
                's.id'                               => ['>', $mark['after']],
                's.plugin_glpiinventory_taskjobs_id' => $job_ids,
                's.itemtype'                         => Printer::class,
                'l.state'                            => PluginGlpiinventoryTaskjoblog::TASK_OK,
                'l.date'                             => ['>=', $mark['date']],
            ],
            'LIMIT'      => 20,
        ]) as $row) {
            $printer_ids[] = (int) $row['items_id'];
        }
        if ($printer_ids === [] || countElementsInTable('glpi_printers_cartridgeinfos', ['printers_id' => $printer_ids]) === 0) {
            return false;
        }
        return self::markInventoryVersionValidated($version, sprintf('%1$s, relevé réussi depuis le %2$s', $how, $mark['date']));
    }

    /**
     * Ligne d'une adresse à réécrire après la vérification : résultat, équipement ou entité changés, ou jamais
     * vérifiée. Sinon rien n'est écrit, et date_check garde la date où ce résultat a été constaté.
     */
    public static function ipRowChanged(array $row, array $result): bool {
        if (($row['date_check'] ?? null) === null || (string) $row['date_check'] === '') {
            return true;
        }
        foreach (['result', 'itemtype', 'items_id', 'items_entities_id'] as $key) {
            $before = $row[$key] ?? null;
            $after  = $result[$key] ?? null;
            if ($key === 'items_id') {
                $before = (int) $before;
                $after  = (int) $after;
            }
            if (($before === null) !== ($after === null) || (string) $before !== (string) $after) {
                return true;
            }
        }
        return false;
    }

    /**
     * Objets de collecte créés par un raccordement, dans l'ordre inverse de leur création.
     *
     * Le raccordement garde la liste de ce qu'il a **créé** (`created_items`) : c'est elle qui sert ici, et elle
     * seule. Une plage IP ou des identifiants SNMP que l'assistant avait *réutilisés* parce qu'ils existaient déjà
     * ne sont pas touchés — ils servent peut-être à un autre client. L'ordre compte : les jobs avant leurs tâches,
     * la liaison avant la plage et les identifiants qu'elle relie.
     *
     * Tout passe par les classes du plugin voisin, donc par ses propres nettoyages (états et journaux des jobs).
     * Plugin absent ou désinstallé entre-temps : il n'y a plus rien à supprimer, et l'on ne casse rien.
     *
     * @return int nombre d'objets supprimés, pour le compte rendu
     */
    public static function purgeCreatedItems(PluginPrintgestionRaccordement $racc): int {
        $liste = self::createdItemsList($racc);
        if ($liste === []) {
            return 0;
        }
        $supprimes = 0;
        foreach ($liste as [$itemtype, $id]) {
            $item = getItemForItemtype($itemtype);
            if (!$item instanceof CommonDBTM || !$item->getFromDB($id)) {
                continue;
            }
            if ($item->delete(['id' => $id], true)) {
                $supprimes++;
            } else {
                PluginPrintgestionLogger::warning('collectsetup', sprintf(
                    'Raccordement %1$d : %2$s n° %3$d non supprimé.',
                    (int) $racc->getID(),
                    $itemtype,
                    $id
                ));
            }
        }
        if ($supprimes > 0) {
            // Plages IP et tâches supprimées : la couverture des sondes en cache est périmée, la raison du zéro aussi.
            PluginPrintgestionAgentalert::invalidateCoverageCache();
            PluginPrintgestionEntityscope::forgetZeroReason((int) $racc->fields['agents_id']);
        }
        PluginPrintgestionLogger::info('collectsetup', sprintf(
            'Raccordement %1$d : %2$d objet(s) de collecte supprimé(s) — ce que l\'assistant avait créé.',
            (int) $racc->getID(),
            $supprimes
        ));
        return $supprimes;
    }

    /**
     * Combien d'objets de collecte un « tout supprimer » emporterait, sans rien supprimer.
     *
     * Le poste le demande avant de lancer le retrait : annoncer un nombre, puis en supprimer un autre, ce serait
     * pire que de ne rien annoncer. La liste est donc la même des deux côtés.
     */
    public static function countCreatedItems(PluginPrintgestionRaccordement $racc): int {
        return count(self::createdItemsList($racc));
    }

    /**
     * Ce que le raccordement a créé et qui existe encore, dans l'ordre où il faut le supprimer : les jobs avant
     * leurs tâches, la liaison avant la plage et les identifiants qu'elle relie.
     *
     * Une seule liste pour deux usages — compter et supprimer. Deux codes auraient fini par diverger, et c'est
     * justement le nombre annoncé au technicien qui aurait menti.
     *
     * @return array [[itemtype, id], ...]
     */
    private static function createdItemsList(PluginPrintgestionRaccordement $racc): array {
        if (!self::isAvailable()) {
            return [];
        }
        $created = importArrayFromDB((string) ($racc->fields['created_items'] ?? ''));
        if (!is_array($created) || $created === []) {
            return [];
        }
        $liste = [];
        foreach ([
            'PluginGlpiinventoryTaskjob',
            'PluginGlpiinventoryTask',
            'PluginGlpiinventoryIPRange_SNMPCredential',
            self::RANGE_TYPE,
            SNMPCredential::class,
        ] as $itemtype) {
            foreach (array_map('intval', (array) ($created[$itemtype] ?? [])) as $id) {
                if ($id <= 0 || !class_exists($itemtype)) {
                    continue;
                }
                $item = getItemForItemtype($itemtype);
                if (!$item instanceof CommonDBTM || !$item->getFromDB($id)) {
                    continue;
                }
                $liste[] = [$itemtype, $id];
            }
        }
        return $liste;
    }

    /** Plages nommées une à une dans les messages et le plan, jusqu'à ce nombre ; au-delà, une ligne pour toutes. */
    const MAX_LISTED = 3;

    /** Les premiers éléments d'une liste, et combien d'autres. */
    public static function shorten(array $items, int $max = 10): string {
        $text = implode(', ', array_slice($items, 0, $max));
        return count($items) > $max
            ? sprintf(__('%1$s et %2$d de plus', 'printgestion'), $text, count($items) - $max)
            : $text;
    }

    public static function getMethodLabel(string $method): string {
        return $method === 'networkdiscovery'
            ? __('Découverte réseau', 'printgestion')
            // « SNMP » plutôt que « niveaux » : c'est le nom que porte cette collecte partout ailleurs, dans GLPI
            // Inventory comme chez le constructeur de l'imprimante.
            : __('Inventaire réseau (SNMP)', 'printgestion');
    }

    /** Liste d'identifiants gardée en JSON par le raccordement. */
    public static function getIds(?string $json): array {
        $ids = importArrayFromDB((string) $json);
        return is_array($ids) ? array_values(array_filter(array_map('intval', $ids))) : [];
    }

    // ── Identifiants SNMP ─────────────────────────────────────────────────────

    /** Identifiants SNMP utilisables : nom et version, jamais la communauté. */
    public static function getCredentials(): array {
        global $DB;

        $credentials = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'snmpversion'],
            'FROM'   => SNMPCredential::getTable(),
            'WHERE'  => ['is_deleted' => 0],
            'ORDER'  => ['id'],
        ]) as $row) {
            $credentials[(int) $row['id']] = $row;
        }
        return $credentials;
    }

    public static function getVersionLabel($version): string {
        return ['1' => 'v1', '2' => 'v2c', '3' => 'v3'][(string) $version] ?? (string) $version;
    }

    /** Identifiants choisis, ou à créer (v1 / v2c) sauf s'ils existent déjà à l'identique. */
    private static function planCredential(array $input, array &$errors, array &$notes): ?array {
        global $DB;

        if (($input['credential_mode'] ?? 'existing') !== 'new') {
            $id         = (int) ($input['snmpcredentials_id'] ?? 0);
            $credential = new SNMPCredential();
            if ($id <= 0 || !$credential->getFromDB($id) || (int) $credential->fields['is_deleted'] === 1) {
                $errors[] = __('Choisissez les identifiants SNMP des imprimantes.', 'printgestion');
                return null;
            }
            return ['action' => 'reuse', 'id' => $id, 'name' => (string) $credential->fields['name']];
        }

        // « both » : les deux versions, v2c d'abord. C'est le choix par défaut, et celui de l'installation depuis
        // le PC — une imprimante qui n'expose que SNMPv1 reste sinon muette, sans que rien ne le dise.
        $version   = (string) ($input['snmpversion'] ?? '');
        $version   = $version === 'both' ? '2' : $version;
        $community = (string) ($input['community'] ?? '');
        $name      = trim((string) ($input['credential_name'] ?? ''));
        if (!in_array($version, ['1', '2'], true)) {
            $errors[] = __('Version SNMP : v1 ou v2c. SNMP v3 : créez les identifiants dans GLPI (Configuration → Identifiants SNMP), puis choisissez-les ici.', 'printgestion');
            return null;
        }
        if (!preg_match('/^[\x21-\x7E]{1,255}$/', $community)) {
            $errors[] = __('Communauté SNMP : de 1 à 255 caractères imprimables, sans espace ni accent.', 'printgestion');
            return null;
        }
        // Communauté sensible à la casse : comparée en PHP, pas avec la collation de la base.
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'community'],
            'FROM'   => SNMPCredential::getTable(),
            'WHERE'  => ['is_deleted' => 0, 'snmpversion' => $version],
            'ORDER'  => ['id'],
        ]) as $row) {
            if ((string) $row['community'] === $community) {
                $notes[] = sprintf(__('Des identifiants SNMP identiques existent déjà : « %s » est réutilisé, rien n\'est créé.', 'printgestion'), $row['name']);
                return ['action' => 'reuse', 'id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
        }
        if ($name === '' || mb_strlen($name) > 64) {
            $errors[] = __('Nom des nouveaux identifiants SNMP : de 1 à 64 caractères.', 'printgestion');
            return null;
        }
        if (countElementsInTable(SNMPCredential::getTable(), ['name' => $name, 'is_deleted' => 0]) > 0) {
            $errors[] = sprintf(__('Des identifiants SNMP s\'appellent déjà « %s » : choisissez-les dans la liste, ou donnez un autre nom.', 'printgestion'), $name);
            return null;
        }
        return ['action' => 'create', 'id' => 0, 'name' => $name, 'snmpversion' => $version, 'community' => $community];
    }

    /**
     * L'identifiant jumeau : la même communauté dans l'autre version SNMP.
     *
     * GLPI Inventory essaie les identifiants d'une plage dans l'ordre de leur rang et garde celui qui répond : en
     * poser deux ne coûte qu'un objet de plus, et évite qu'une imprimante n'exposant que SNMPv1 reste muette.
     * Réutilisé s'il existe déjà. Nouveaux identifiants : seulement avec « v2c et v1 ». Identifiants existants
     * choisis dans la liste : toujours, s'ils sont en v1 ou v2c (rien pour SNMP v3, sans communauté).
     */
    private static function planCompanionCredential(array $input, array $main, array &$notes): ?array {
        global $DB;

        if (($main['action'] ?? '') === '') {
            return null;
        }
        if (($input['credential_mode'] ?? 'existing') === 'new') {
            if ((string) ($input['snmpversion'] ?? '') !== 'both') {
                return null;
            }
            $community = (string) ($input['community'] ?? '');
            $version   = '1';
        } else {
            $chosen = new SNMPCredential();
            if ((int) ($main['id'] ?? 0) <= 0 || !$chosen->getFromDB((int) $main['id'])) {
                return null;
            }
            $chosen_version = (string) $chosen->fields['snmpversion'];
            if (!in_array($chosen_version, ['1', '2'], true)) {
                return null;
            }
            $community = (string) $chosen->fields['community'];
            $version   = $chosen_version === '2' ? '1' : '2';
        }
        if ($community === '') {
            return null;
        }
        $label = self::getVersionLabel($version);
        // Communauté sensible à la casse : comparée en PHP, pas avec la collation de la base.
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'community'],
            'FROM'   => SNMPCredential::getTable(),
            'WHERE'  => ['is_deleted' => 0, 'snmpversion' => $version],
            'ORDER'  => ['id'],
        ]) as $row) {
            if ((string) $row['community'] === $community && (int) $row['id'] !== (int) ($main['id'] ?? 0)) {
                $notes[] = sprintf(__('Identifiants SNMP %1$s « %2$s » ajoutés en second : une imprimante qui n\'expose que %1$s répondra aussi.', 'printgestion'), $label, $row['name']);
                return ['action' => 'reuse', 'id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
        }
        $name = sprintf(__('SNMP %1$s « %2$s »', 'printgestion'), $label, $community);
        if (mb_strlen($name) > 64 || countElementsInTable(SNMPCredential::getTable(), ['name' => $name, 'is_deleted' => 0]) > 0) {
            // Nom déjà pris par d'autres identifiants : on s'en tient au principal plutôt que d'échouer.
            $notes[] = sprintf(__('Identifiants SNMP %1$s non créés : ce nom est déjà pris. Une imprimante qui n\'expose que %1$s ne répondra pas.', 'printgestion'), $label);
            return null;
        }
        return ['action' => 'create', 'id' => 0, 'name' => $name, 'snmpversion' => $version, 'community' => $community];
    }

    // ── Existant dans GLPI Inventory ──────────────────────────────────────────

    /** Plages IP d'une entité, avec leurs bornes numériques. */
    private static function getRanges(int $entities_id): array {
        global $DB;

        $ranges = [];
        foreach ($DB->request([
            'FROM'  => PluginGlpiinventoryIPRange::getTable(),
            'WHERE' => ['entities_id' => $entities_id],
            'ORDER' => ['id'],
        ]) as $row) {
            $start = ip2long(trim((string) $row['ip_start']));
            $end   = ip2long(trim((string) $row['ip_end']));
            if ($start === false || $end === false) {
                // Bornes illisibles (GLPI Inventory ne les contrôle pas) : ne couvre aucune adresse.
                continue;
            }
            $row['start'] = min($start, $end);
            $row['end']   = max($start, $end);
            $ranges[(int) $row['id']] = $row;
        }
        return $ranges;
    }

    /** Début du nom de tout ce que l'assistant crée dans GLPI Inventory (plages et tâches). */
    const NAME_PREFIX = 'Print Gestion · ';

    /**
     * Plage créée par l'assistant quand il n'en faisait qu'une, de la plus petite adresse à la plus grande : des
     * adresses éloignées donnaient des milliers, voire des milliards d'adresses à interroger. Il n'en crée plus de plus
     * de MAX_IPS adresses ; celles d'un administrateur ne sont jamais concernées (le nom le dit).
     */
    private static function isOversized(array $range): bool {
        return str_starts_with((string) $range['name'], self::NAME_PREFIX)
            && $range['end'] - $range['start'] >= PluginPrintgestionRaccordement::MAX_IPS;
    }

    /** Plages du raccordement à refaire : l'une a été supprimée de GLPI Inventory, ou elle est démesurée. */
    private static function needsNewRanges(PluginPrintgestionRaccordement $racc): bool {
        foreach (self::getIds((string) $racc->fields['ipranges']) as $range_id) {
            $iprange = new PluginGlpiinventoryIPRange();
            if (!$iprange->getFromDB($range_id)) {
                return true;
            }
            $start = ip2long(trim((string) $iprange->fields['ip_start']));
            $end   = ip2long(trim((string) $iprange->fields['ip_end']));
            if ($start !== false && $end !== false
                && self::isOversized(['name' => $iprange->fields['name'], 'start' => min($start, $end), 'end' => max($start, $end)])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adresses qu'une plage démesurée servait vraiment, pour ne rien perdre en la remplaçant : celles des autres
     * raccordements de la sonde qui l'utilisent, celles des imprimantes connues de l'entité, et celles des entités
     * parentes que GLPI Inventory relève aussi par cette plage (imprimantes à identifiants SNMP).
     *
     * @param array $ranges id => ['start', 'end']
     * @return int[]
     */
    private static function getServedIps(array $ranges, int $entities_id, int $agents_id): array {
        global $DB;

        $inside = static function (int $ip) use ($ranges): bool {
            foreach ($ranges as $range) {
                if ($range['start'] <= $ip && $ip <= $range['end']) {
                    return true;
                }
            }
            return false;
        };
        $ips   = [];
        $raccs = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'ipranges'],
            'FROM'   => PluginPrintgestionRaccordement::getTable(),
            'WHERE'  => ['agents_id' => $agents_id, 'entities_id' => $entities_id, 'NOT' => ['status' => PluginPrintgestionRaccordement::STATUS_ABANDONED]],
        ]) as $row) {
            if (array_intersect(self::getIds((string) $row['ipranges']), array_keys($ranges)) !== []) {
                $raccs[] = (int) $row['id'];
            }
        }
        if ($raccs !== []) {
            foreach ($DB->request(['SELECT' => ['ip_num'], 'FROM' => PluginPrintgestionRaccordement::IPS_TABLE, 'WHERE' => ['plugin_printgestion_raccordements_id' => $raccs]]) as $row) {
                $ips[] = (int) $row['ip_num'];
            }
        }
        foreach ($DB->request([
            'SELECT'     => ['ip.name', 'p.entities_id', 'p.snmpcredentials_id'],
            'FROM'       => 'glpi_ipaddresses AS ip',
            'INNER JOIN' => [Printer::getTable() . ' AS p' => ['ON' => ['ip' => 'mainitems_id', 'p' => 'id']]],
            'WHERE'      => ['ip.mainitemtype' => Printer::class, 'ip.version' => 4, 'ip.is_deleted' => 0, 'p.entities_id' => array_values(array_unique(array_map('intval', array_merge([$entities_id], getAncestorsOf('glpi_entities', $entities_id))))), 'p.is_deleted' => 0, 'p.is_template' => 0],
        ]) as $row) {
            if ((int) $row['entities_id'] !== $entities_id && (int) $row['snmpcredentials_id'] <= 0) {
                continue;
            }
            $ip = ip2long(trim((string) $row['name']));
            if ($ip !== false && $ip > 0) {
                $ips[] = $ip;
            }
        }
        return array_values(array_unique(array_filter($ips, $inside)));
    }

    /** Identifiants SNMP liés à ces plages, dans l'ordre où ils sont essayés ; ceux qui n'existent plus sont écartés. */
    private static function getLinkedCredentials(array $range_ids): array {
        global $DB;

        $ids = [];
        if ($range_ids === []) {
            return $ids;
        }
        foreach ($DB->request([
            'SELECT' => ['snmpcredentials_id'],
            'FROM'   => PluginGlpiinventoryIPRange_SNMPCredential::getTable(),
            'WHERE'  => ['plugin_glpiinventory_ipranges_id' => $range_ids],
            'ORDER'  => ['rank', 'id'],
        ]) as $row) {
            $id = (int) $row['snmpcredentials_id'];
            $credential = new SNMPCredential();
            if ($id > 0 && !in_array($id, $ids, true) && $credential->getFromDB($id) && empty($credential->fields['is_deleted'])) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /** Une tâche a-t-elle encore une cible, dans l'un ou l'autre de ses jobs (toutes méthodes) ? */
    private static function taskHasTargets(int $tasks_id): bool {
        global $DB;

        foreach ($DB->request([
            'SELECT' => ['targets'],
            'FROM'   => PluginGlpiinventoryTaskjob::getTable(),
            'WHERE'  => ['plugin_glpiinventory_tasks_id' => $tasks_id],
        ]) as $row) {
            if ((array) importArrayFromDB((string) $row['targets']) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sort des plages (démesurées, ou supprimées) des tâches de l'assistant pour cette sonde : la cible est retirée,
     * ce qui attendait la sonde est annulé, et une tâche qui n'a plus aucune cible, dans aucun de ses jobs, est
     * désactivée. La plage reste dans GLPI Inventory. Une tâche créée par un administrateur n'est pas touchée.
     */
    private static function retireRanges(array $range_ids, int $agents_id): void {
        $stopped = false;
        foreach (array_keys(self::METHODS) as $method) {
            foreach (self::getJobs($method) as $job) {
                if (!self::isOwnJob($job, $agents_id) || array_intersect($range_ids, $job['range_ids']) === []) {
                    continue;
                }
                $targets = array_values(array_filter(
                    (array) importArrayFromDB((string) $job['targets']),
                    static fn($target): bool => !is_array($target) || !in_array((int) ($target[self::RANGE_TYPE] ?? 0), $range_ids, true)
                ));
                $tasks_id = (int) $job['plugin_glpiinventory_tasks_id'];
                $ok       = (new PluginGlpiinventoryTaskjob())->update(['id' => (int) $job['id'], 'targets' => exportArrayToDB($targets)]);
                if ($ok && $targets === [] && (int) $job['is_active'] === 1 && !self::taskHasTargets($tasks_id)) {
                    $ok = (new PluginGlpiinventoryTask())->update(['id' => $tasks_id, 'is_active' => 0]);
                }
                if (!$ok) {
                    throw new DomainException(sprintf(__('la tâche « %s » n\'a pas pu être corrigée', 'printgestion'), $job['task_name']));
                }
                $targeted = ['itemtype' => self::RANGE_TYPE, 'items_id' => $range_ids];
                self::cancelJobstates($targeted + ['state' => PluginGlpiinventoryTaskjobstate::PREPARED], (int) $job['id'], __('Plage remplacée par Print Gestion.', 'printgestion'));
                $sent    = self::cancelJobstates($targeted + ['state' => self::getSentStates()], (int) $job['id'], __('Plage remplacée par Print Gestion.', 'printgestion'));
                $stopped = $stopped || ($method === 'networkdiscovery' && $sent > 0);
            }
        }
        if (!$stopped) {
            return;
        }
        // La sonde parcourait une de ces plages : sur le PC, l'installeur relance son service, ce qui coupe aussi ses
        // autres découvertes en cours. Annulées ici, elles sont préparées à nouveau au lieu de finir en erreur.
        foreach (self::getJobs('networkdiscovery') as $job) {
            if (self::isOwnJob($job, $agents_id)) {
                self::cancelJobstates(['agents_id' => $agents_id, 'state' => self::getSentStates()], (int) $job['id'], __('Découverte relancée par Print Gestion.', 'printgestion'));
            }
        }
        self::$search_stopped = true;
    }

    /** Travail déjà remis à la sonde, pas encore terminé. Pas une constante : GLPI Inventory peut être absent. */
    private static function getSentStates(): array {
        return [
            PluginGlpiinventoryTaskjobstate::SERVER_HAS_SENT_DATA,
            PluginGlpiinventoryTaskjobstate::AGENT_HAS_SENT_DATA,
        ];
    }

    /** Annule des travaux d'un job ; renvoie leur nombre. */
    private static function cancelJobstates(array $criteria, int $jobs_id, string $reason): int {
        global $DB;

        $count = 0;
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => PluginGlpiinventoryTaskjobstate::getTable(),
            'WHERE'  => $criteria + ['plugin_glpiinventory_taskjobs_id' => $jobs_id],
        ]) as $row) {
            $state = new PluginGlpiinventoryTaskjobstate();
            if ($state->getFromDB((int) $row['id'])) {
                $state->cancel($reason);
                $count++;
            }
        }
        return $count;
    }

    private static bool $search_stopped = false;

    /**
     * Pendant cette requête, une découverte que la sonde parcourait déjà a-t-elle été annulée ? Elle ne le sait pas : son
     * service est à relancer sur le PC (compte rendu d'installation, mot « RELANCE »).
     */
    public static function hasStoppedSearch(): bool {
        return self::$search_stopped;
    }

    /** Job d'une tâche créée par l'assistant, pour cette sonde et elle seule. */
    private static function isOwnJob(array $job, int $agents_id): bool {
        return str_starts_with((string) $job['task_name'], self::NAME_PREFIX)
            && $job['agent_ids'] === [$agents_id] && $job['computer_ids'] === [];
    }

    /** Jobs d'une méthode, avec leur tâche, et les plages, imprimantes, agents et postes qu'ils visent. */
    public static function getJobs(string $method): array {
        global $DB;

        $jobs = [];
        foreach ($DB->request([
            'SELECT'     => ['j.id', 'j.plugin_glpiinventory_tasks_id', 'j.targets', 'j.actors', 't.name AS task_name', 't.is_active'],
            'FROM'       => PluginGlpiinventoryTaskjob::getTable() . ' AS j',
            'INNER JOIN' => [
                PluginGlpiinventoryTask::getTable() . ' AS t' => ['ON' => ['j' => 'plugin_glpiinventory_tasks_id', 't' => 'id']],
            ],
            'WHERE'      => ['j.method' => $method],
            'ORDER'      => ['j.id'],
        ]) as $row) {
            $row['range_ids']    = self::extractIds((string) $row['targets'], self::RANGE_TYPE);
            $row['printer_ids']  = self::extractIds((string) $row['targets'], Printer::class);
            $row['agent_ids']    = self::extractIds((string) $row['actors'], Agent::class);
            $row['computer_ids'] = self::extractIds((string) $row['actors'], Computer::class);
            $jobs[] = $row;
        }
        return $jobs;
    }

    /** Identifiants d'un type dans une liste de GLPI Inventory : [{"Type":"id"}, …]. */
    private static function extractIds(string $json, string $itemtype): array {
        $list = importArrayFromDB($json);
        $ids  = [];
        if (is_array($list)) {
            foreach ($list as $entry) {
                if (is_array($entry) && isset($entry[$itemtype])) {
                    $ids[] = (int) $entry[$itemtype];
                }
            }
        }
        return $ids;
    }

    private static function getModule(string $modulename): ?array {
        global $DB;

        $row = $DB->request([
            'FROM'  => PluginGlpiinventoryAgentmodule::getTable(),
            'WHERE' => ['modulename' => $modulename],
            'LIMIT' => 1,
        ])->current();
        return is_array($row) ? $row : null;
    }

    /** Agents en exception d'un module, en texte comme les écrans de GLPI Inventory les enregistrent. */
    private static function getExceptions(array $module): array {
        $exceptions = importArrayFromDB((string) $module['exceptions']);
        return is_array($exceptions) ? array_values(array_map('strval', $exceptions)) : [];
    }

    /** Même lecture que GLPI Inventory : une exception inverse l'activation globale du module. */
    private static function isModuleActiveForAgent(array $module, int $agents_id): bool {
        $is_active = (int) $module['is_active'] === 1;
        return in_array((string) $agents_id, self::getExceptions($module), true) ? !$is_active : $is_active;
    }

    /**
     * Modules GLPI Inventory d'une sonde d'imprimantes, posés à l'installation : ce qui sert aux imprimantes, et
     * rien d'autre. Nom du module => coché.
     *
     * L'inventaire de l'ordinateur reste coché : c'est lui qui fait exister la sonde dans GLPI (fiche ordinateur,
     * rattachement à l'entité par le TAG), et c'est par ce nom d'ordinateur que le compte rendu d'installation la
     * retrouve. Les trois premiers sont obligatoires ; les autres, s'ils manquent au serveur, n'ont rien à décocher.
     */
    const PRINTER_PROBE_MODULES = [
        'INVENTORY'            => true,
        'NETWORKDISCOVERY'     => true,
        'NETWORKINVENTORY'     => true,
        'InventoryComputerESX' => false,
        'DEPLOY'               => false,
        'Collect'              => false,
        'WAKEONLAN'            => false,
    ];

    /**
     * Coche ou décoche un module pour une sonde, par la même mécanique que les écrans de GLPI Inventory : l'agent
     * figure dans les exceptions du module exactement quand l'état voulu diffère de l'activation globale.
     *
     * @return ?string ce qui a changé ; null si le module était déjà dans l'état voulu
     * @throws DomainException module introuvable, ou écriture refusée
     */
    private static function setModuleForAgent(string $modulename, int $agents_id, bool $wanted): ?string {
        $module = self::getModule($modulename);
        if ($module === null) {
            throw new DomainException(sprintf(__('module de collecte « %s » introuvable sur ce serveur', 'printgestion'), $modulename));
        }
        if (self::isModuleActiveForAgent($module, $agents_id) === $wanted) {
            return null;
        }
        $autres     = array_values(array_diff(self::getExceptions($module), [(string) $agents_id]));
        $exceptions = ((int) $module['is_active'] === 1) === $wanted ? $autres : array_merge($autres, [(string) $agents_id]);
        $agentmodule = new PluginGlpiinventoryAgentmodule();
        if (!$agentmodule->update(['id' => (int) $module['id'], 'exceptions' => exportArrayToDB($exceptions)])) {
            throw new DomainException(sprintf(__('module « %s » non réglé pour la sonde', 'printgestion'), $modulename));
        }
        return sprintf($wanted ? __('Module %s activé pour la sonde.', 'printgestion') : __('Module %s désactivé pour la sonde.', 'printgestion'), $modulename);
    }

    /**
     * Pose le profil d'une sonde d'imprimantes (PRINTER_PROBE_MODULES) sur un agent.
     *
     * Appelé par le compte rendu d'installation, dès que la sonde est connue de GLPI — et indépendamment du
     * raccordement : sans les deux modules réseau, GLPI Inventory n'envoie aucune tâche réseau à la sonde, et une
     * sonde installée sans raccordement abouti restait sourde aux imprimantes.
     *
     * @return array ['ok' => bool, 'events' => [[niveau, message]]]
     */
    public static function applyPrinterProbeProfile(int $agents_id): array {
        if (!self::isAvailable()) {
            return ['ok' => false, 'events' => [['info', __('GLPI Inventory absent : aucun module à régler.', 'printgestion')]]];
        }
        $events = [];
        foreach (self::PRINTER_PROBE_MODULES as $modulename => $wanted) {
            // Un module à décocher qui n'existe pas sur ce serveur est, de fait, décoché.
            if (!$wanted && self::getModule($modulename) === null) {
                continue;
            }
            try {
                $change = self::setModuleForAgent($modulename, $agents_id, $wanted);
                if ($change !== null) {
                    $events[] = ['success', $change];
                }
            } catch (DomainException $e) {
                $events[] = ['error', $e->getMessage()];
            } catch (Throwable $e) {
                \Glpi\Error\ErrorHandler::logCaughtException($e);
                $events[] = ['error', sprintf(__('module « %s » : erreur technique, détail dans le journal PHP de GLPI', 'printgestion'), $modulename)];
            }
        }
        $ok = !in_array('error', array_column($events, 0), true);
        if ($ok && empty($events)) {
            $events[] = ['info', __('Modules de la sonde déjà réglés pour les imprimantes.', 'printgestion')];
        }
        return ['ok' => $ok, 'events' => $events];
    }

    private static function getNextRank(int $ranges_id): int {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['MAX' => 'rank AS max_rank'],
            'FROM'   => PluginGlpiinventoryIPRange_SNMPCredential::getTable(),
            'WHERE'  => ['plugin_glpiinventory_ipranges_id' => $ranges_id],
        ])->current();
        return (int) ($row['max_rank'] ?? 0) + 1;
    }

    private static function assertCreated(int $id, string $what): void {
        if ($id <= 0) {
            throw new DomainException(sprintf(__('création refusée par GLPI : %s', 'printgestion'), $what));
        }
    }

    // ── Étape 3 : configuration ───────────────────────────────────────────────

    /**
     * Étape 3 sans rien écrire : ce qui sera réutilisé ou créé, et ce qui l'empêche.
     *
     * @param array $input credential_mode (existing|new), snmpcredentials_id, credential_name,
     *                     snmpversion, community
     * @return array ['errors', 'notes', 'credential', 'ranges', 'modules' => [module => actif],
     *                'tasks' => [méthode => ['reuse' => [id => nom], 'create' => ?array]]]
     */
    public static function plan(PluginPrintgestionRaccordement $racc, array $input): array {
        $plan = ['errors' => [], 'notes' => [], 'credential' => null, 'credential_alt' => null, 'ranges' => [], 'retire' => [], 'credentials_kept' => [], 'modules' => [], 'tasks' => []];
        if (!self::isAvailable()) {
            $plan['errors'][] = __('La collecte réseau n\'est pas disponible sur ce serveur (module d\'inventaire réseau absent ou inactif) : prévenez l\'administrateur.', 'printgestion');
            return $plan;
        }
        $agent = new Agent();
        if (!$agent->getFromDB((int) $racc->fields['agents_id'])) {
            $plan['errors'][] = __('La sonde choisie à l\'étape 1 n\'existe plus dans GLPI.', 'printgestion');
            return $plan;
        }
        $entities_id = (int) $racc->fields['entities_id'];
        $agents_id   = (int) $agent->getID();
        $computer_id = ($agent->fields['itemtype'] ?? '') === Computer::class ? (int) $agent->fields['items_id'] : 0;
        $ips         = array_map(static fn(array $row): int => (int) $row['ip_num'], $racc->getIps());
        if (empty($ips)) {
            $plan['errors'][] = __('Aucune adresse déclarée à l\'étape 2.', 'printgestion');
            return $plan;
        }
        $entity_name = Dropdown::getDropdownName('glpi_entities', $entities_id);

        $plan['credential'] = self::planCredential($input, $plan['errors'], $plan['notes']);
        // Le jumeau dans l'autre version : posé en second, il ne sert que si le premier ne répond pas.
        $plan['credential_alt'] = $plan['credential'] === null
            ? null
            : self::planCompanionCredential($input, $plan['credential'], $plan['notes']);

        // Plages de l'entité : celles de cette sonde, ou d'aucune tâche, sont candidates ; celles d'une
        // autre sonde (autre site au même plan d'adresses) sont laissées de côté.
        $jobs = [];
        foreach (array_keys(self::METHODS) as $method) {
            $jobs[$method] = self::getJobs($method);
        }
        $is_mine = static fn(array $job): bool => in_array($agents_id, $job['agent_ids'], true)
            || ($computer_id > 0 && in_array($computer_id, $job['computer_ids'], true));
        $candidates = [];
        $others     = [];
        $oversized  = [];
        foreach (self::getRanges($entities_id) as $range_id => $range) {
            $mine   = false;
            $active = false;
            $tasks  = [];
            foreach ($jobs as $method_jobs) {
                foreach ($method_jobs as $job) {
                    if (in_array($range_id, $job['range_ids'], true)) {
                        $mine    = $mine || $is_mine($job);
                        $active  = $active || ($is_mine($job) && (int) $job['is_active'] === 1);
                        $tasks[] = (string) $job['task_name'];
                    }
                }
            }
            if (!$mine && !empty($tasks)) {
                $range['tasks']    = array_values(array_unique($tasks));
                $others[$range_id] = $range;
            } elseif (self::isOversized($range)) {
                // Jamais reprise, même si elle contient les adresses. Ses tâches toutes désactivées : elle ne sert déjà
                // plus, aucune adresse à reprendre.
                if ($active) {
                    $oversized[$range_id] = $range;
                } elseif ($mine) {
                    $plan['retire'][] = $range_id;
                }
            } else {
                $candidates[$range_id] = $range;
            }
        }
        if (!empty($oversized)) {
            $ips = array_values(array_unique(array_merge($ips, self::getServedIps($oversized, $entities_id, $agents_id))));
            // Les adresses reprises gardent les identifiants SNMP qui les servaient, essayés après ceux du raccordement.
            $plan['credentials_kept'] = self::getLinkedCredentials(array_keys($oversized));
            foreach ($oversized as $range_id => $range) {
                $plan['retire'][] = $range_id;
                $plan['notes'][]  = sprintf(
                    __('La plage « %1$s » couvrait %2$s adresses : elle sort de la collecte de cette sonde, remplacée par les seules adresses utiles. Si la sonde est encore en train de la parcourir, redémarrer son PC.', 'printgestion'),
                    $range['name'],
                    number_format($range['end'] - $range['start'] + 1, 0, ',', ' ')
                );
                foreach ($jobs as $method_jobs) {
                    foreach ($method_jobs as $job) {
                        if ((int) $job['is_active'] === 1 && in_array($range_id, $job['range_ids'], true) && $is_mine($job) && !self::isOwnJob($job, $agents_id)) {
                            $plan['notes'][] = sprintf(
                                __('La tâche « %1$s » interroge encore cette plage : elle n\'a pas été créée par Print Gestion, à corriger par l\'administrateur.', 'printgestion'),
                                $job['task_name']
                            );
                        }
                    }
                }
            }
        }
        // Plages du raccordement supprimées de GLPI Inventory depuis : leurs tâches les visent toujours.
        foreach (self::getIds((string) ($racc->fields['ipranges'] ?? '')) as $range_id) {
            if (countElementsInTable(PluginGlpiinventoryIPRange::getTable(), ['id' => $range_id]) === 0) {
                $plan['retire'][] = $range_id;
            }
        }

        $reused    = [];
        $uncovered = [];
        foreach ($ips as $ip) {
            $inside = false;
            foreach ($candidates as $range_id => $range) {
                if ($range['start'] <= $ip && $ip <= $range['end']) {
                    $reused[$range_id] = $range;
                    $inside            = true;
                }
            }
            if (!$inside) {
                $uncovered[] = $ip;
            }
        }
        foreach ($others as $range) {
            foreach ($ips as $ip) {
                if ($range['start'] <= $ip && $ip <= $range['end']) {
                    $plan['notes'][] = sprintf(
                        __('La plage « %1$s » de cette entité couvre aussi ces adresses, mais une autre sonde la collecte (tâche « %2$s ») : autre site au même plan d\'adresses ? Elle n\'est pas touchée, cette sonde aura sa propre plage.', 'printgestion'),
                        $range['name'],
                        implode(' », « ', $range['tasks'])
                    );
                    break;
                }
            }
        }
        foreach ($reused as $range_id => $range) {
            $plan['ranges'][] = [
                'action'   => 'reuse',
                'id'       => $range_id,
                'name'     => (string) $range['name'],
                'ip_start' => long2ip($range['start']),
                'ip_end'   => long2ip($range['end']),
            ];
        }
        // Une plage par groupe d'adresses qui se suivent : la sonde n'interroge que les adresses déclarées. Faites
        // d'adresses absentes des plages réutilisables, ces plages n'en chevauchent aucune.
        $groups = [];
        foreach (PluginPrintgestionRaccordement::groupIps($uncovered) as [$start, $end]) {
            // Adresses reprises d'un autre raccordement à la suite de celles-ci : jamais plus de MAX_IPS par plage.
            for (; $start <= $end; $start += PluginPrintgestionRaccordement::MAX_IPS) {
                $groups[] = [$start, min($end, $start + PluginPrintgestionRaccordement::MAX_IPS - 1)];
            }
        }
        foreach ($groups as [$start, $end]) {
            $plan['ranges'][] = [
                'action'   => 'create',
                'id'       => 0,
                'name'     => mb_substr(sprintf('Print Gestion · %s · %s – %s', $entity_name, long2ip($start), long2ip($end)), 0, 255),
                'ip_start' => long2ip($start),
                'ip_end'   => long2ip($end),
            ];
        }

        $credential_id = (int) ($plan['credential']['id'] ?? 0);
        // Le jumeau compte aussi : à créer, ou pas encore lié, la liaison n'est pas en place.
        $alt_id        = $plan['credential_alt'] === null ? 0 : (int) ($plan['credential_alt']['id'] ?? 0);
        $alt_missing   = $plan['credential_alt'] !== null && $alt_id <= 0;
        foreach ($plan['ranges'] as $index => $range) {
            $linked = $range['action'] === 'reuse' && $credential_id > 0 && !$alt_missing;
            foreach (array_filter([$credential_id, $alt_id]) as $lie_id) {
                $linked = $linked && countElementsInTable(PluginGlpiinventoryIPRange_SNMPCredential::getTable(), [
                    'plugin_glpiinventory_ipranges_id' => $range['id'],
                    'snmpcredentials_id'               => $lie_id,
                ]) > 0;
            }
            $plan['ranges'][$index]['linked'] = $linked;
        }

        foreach (self::METHODS as $modulename) {
            $module = self::getModule($modulename);
            if ($module === null) {
                $plan['errors'][] = sprintf(__('Module de collecte « %s » introuvable sur ce serveur : prévenez l\'administrateur.', 'printgestion'), $modulename);
                continue;
            }
            $plan['modules'][$modulename] = self::isModuleActiveForAgent($module, $agents_id);
        }

        $has_new_range = !empty(array_filter($plan['ranges'], static fn(array $range): bool => $range['action'] === 'create'));
        foreach (array_keys(self::METHODS) as $method) {
            $task_plan = ['reuse' => [], 'create' => null];
            $without   = [];
            foreach ($reused as $range_id => $range) {
                $found = false;
                foreach ($jobs[$method] as $job) {
                    if (!in_array($range_id, $job['range_ids'], true) || !$is_mine($job)) {
                        continue;
                    }
                    $found = true;
                    if ((int) $job['is_active'] !== 1) {
                        $plan['errors'][] = sprintf(
                            __('La tâche « %1$s » collecte déjà la plage « %2$s » avec cette sonde, mais elle est désactivée : demandez à l\'administrateur de la réactiver plutôt que d\'en créer une seconde.', 'printgestion'),
                            $job['task_name'],
                            $range['name']
                        );
                    } else {
                        $task_plan['reuse'][(int) $job['plugin_glpiinventory_tasks_id']] = (string) $job['task_name'];
                    }
                }
                if (!$found) {
                    $without[] = $range_id;
                }
            }
            if ($has_new_range || !empty($without)) {
                $task_plan['create'] = [
                    'name'      => mb_substr(sprintf('Print Gestion · %s · %s · %s', self::getMethodLabel($method), $entity_name, $agent->fields['name']), 0, 255),
                    'ranges'    => $without,
                    'new_range' => $has_new_range,
                ];
            }
            $plan['tasks'][$method] = $task_plan;
        }

        $plan['errors'] = array_values(array_unique($plan['errors']));
        $plan['notes']  = array_values(array_unique($plan['notes']));
        return $plan;
    }

    /**
     * Étape 3, écriture : applique un plan sans erreur, dans une transaction. Si une création échoue,
     * rien n'est gardé.
     *
     * @return array ['ok' => bool, 'events' => [[niveau, message]]]
     */
    public static function apply(PluginPrintgestionRaccordement $racc, array $plan): array {
        global $DB;

        if (!empty($plan['errors']) || $plan['credential'] === null) {
            return ['ok' => false, 'events' => [['error', __('Configuration non créée : vérifications en échec.', 'printgestion')]]];
        }
        $entities_id = (int) $racc->fields['entities_id'];
        $agents_id   = (int) $racc->fields['agents_id'];
        $comment     = sprintf(
            __('Créé par l\'assistant de raccordement Print Gestion n° %1$d (%2$s).', 'printgestion'),
            (int) $racc->getID(),
            getUserName((int) Session::getLoginUserID())
        );
        $events      = [];
        // Configuration refaite (plage supprimée ou démesurée) : ce que le raccordement avait déjà créé reste à lui.
        $created     = importArrayFromDB((string) ($racc->fields['created_items'] ?? ''));
        $created     = is_array($created) ? $created : [];
        $range_ids   = [];
        $tasks       = array_fill_keys(array_keys(self::METHODS), []);

        $DB->beginTransaction();
        try {
            $credential_id = (int) $plan['credential']['id'];
            if ($plan['credential']['action'] === 'create') {
                $credential    = new SNMPCredential();
                $credential_id = (int) $credential->add([
                    'name'        => $plan['credential']['name'],
                    'snmpversion' => $plan['credential']['snmpversion'],
                    'community'   => $plan['credential']['community'],
                ]);
                self::assertCreated($credential_id, __('identifiants SNMP', 'printgestion'));
                $created[SNMPCredential::class][] = $credential_id;
                $events[] = ['success', sprintf(__('Identifiants SNMP « %1$s » créés (n° %2$d).', 'printgestion'), $plan['credential']['name'], $credential_id)];
            } else {
                $events[] = ['info', sprintf(__('Identifiants SNMP « %s » réutilisés.', 'printgestion'), $plan['credential']['name'])];
            }

            // Le jumeau dans l'autre version SNMP : une imprimante qui n'expose que SNMPv1 répond ainsi elle aussi.
            $alt_id = (int) ($plan['credential_alt']['id'] ?? 0);
            if (($plan['credential_alt']['action'] ?? '') === 'create') {
                $alt    = new SNMPCredential();
                $alt_id = (int) $alt->add([
                    'name'        => $plan['credential_alt']['name'],
                    'snmpversion' => $plan['credential_alt']['snmpversion'],
                    'community'   => $plan['credential_alt']['community'],
                ]);
                self::assertCreated($alt_id, __('identifiants SNMP (deuxième version)', 'printgestion'));
                $created[SNMPCredential::class][] = $alt_id;
                $events[] = ['success', sprintf(__('Identifiants SNMP « %1$s » créés (n° %2$d) : essayés après les premiers.', 'printgestion'), $plan['credential_alt']['name'], $alt_id)];
            } elseif ($alt_id > 0) {
                $events[] = ['info', sprintf(__('Identifiants SNMP « %s » réutilisés comme deuxième version.', 'printgestion'), $plan['credential_alt']['name'])];
            }

            if (!empty($plan['retire'])) {
                self::retireRanges(array_map('intval', $plan['retire']), $agents_id);
            }

            $new_range_ids = [];
            $new_ranges    = [];
            $range_events  = [];
            foreach ($plan['ranges'] as $range) {
                $range_id = (int) $range['id'];
                if ($range['action'] === 'create') {
                    $iprange  = new PluginGlpiinventoryIPRange();
                    $range_id = (int) $iprange->add([
                        'name'        => $range['name'],
                        'entities_id' => $entities_id,
                        'ip_start'    => $range['ip_start'],
                        'ip_end'      => $range['ip_end'],
                    ]);
                    self::assertCreated($range_id, __('plage IP', 'printgestion'));
                    $new_range_ids[]             = $range_id;
                    $created[self::RANGE_TYPE][] = $range_id;
                    $new_ranges[]                = $range['ip_start'] === $range['ip_end'] ? $range['ip_start'] : $range['ip_start'] . '–' . $range['ip_end'];
                    $range_events[] = ['success', sprintf(__('Plage IP « %1$s » créée (%2$s – %3$s, n° %4$d).', 'printgestion'), $range['name'], $range['ip_start'], $range['ip_end'], $range_id)];
                } else {
                    $events[] = ['info', sprintf(__('Plage IP « %1$s » réutilisée (%2$s – %3$s, n° %4$d).', 'printgestion'), $range['name'], $range['ip_start'], $range['ip_end'], $range_id)];
                }
                $range_ids[] = $range_id;

                // Les identifiants de la plage, dans l'ordre : le principal, puis son jumeau dans l'autre version.
                // GLPI Inventory les essaie par rang et garde celui qui répond. Une plage du plugin reçoit aussi ceux des
                // plages qu'elle remplace ; celle d'un administrateur, jamais.
                $kept = $range['action'] === 'create' || str_starts_with((string) $range['name'], self::NAME_PREFIX)
                    ? array_map('intval', $plan['credentials_kept'] ?? [])
                    : [];
                foreach (array_unique(array_filter(array_merge([$credential_id, $alt_id], $kept))) as $lie_id) {
                    $link_criteria = ['plugin_glpiinventory_ipranges_id' => $range_id, 'snmpcredentials_id' => $lie_id];
                    if (countElementsInTable(PluginGlpiinventoryIPRange_SNMPCredential::getTable(), $link_criteria) > 0) {
                        continue;
                    }
                    $rank    = self::getNextRank($range_id);
                    $link    = new PluginGlpiinventoryIPRange_SNMPCredential();
                    $link_id = (int) $link->add($link_criteria + ['rank' => $rank]);
                    self::assertCreated($link_id, __('liaison entre la plage et les identifiants SNMP', 'printgestion'));
                    $created[PluginGlpiinventoryIPRange_SNMPCredential::class][] = $link_id;
                    $range_events[] = ['success', sprintf(__('Identifiants SNMP n° %1$d liés à la plage n° %2$d (rang %3$d).', 'printgestion'), $lie_id, $range_id, $rank)];
                }
            }
            // Adresses éparpillées : une plage par groupe, dites en une ligne.
            if (count($new_ranges) > self::MAX_LISTED) {
                $events[] = ['success', sprintf(
                    __('%1$d plages IP créées et liées aux identifiants SNMP : %2$s.', 'printgestion'),
                    count($new_ranges),
                    self::shorten($new_ranges)
                )];
            } else {
                $events = array_merge($events, $range_events);
            }

            // Les deux modules réseau seulement : l'assistant raccorde aussi des postes existants, qui peuvent faire
            // autre chose que sonder des imprimantes. Le profil complet n'est posé qu'à l'installation.
            foreach (self::METHODS as $modulename) {
                $change = self::setModuleForAgent($modulename, $agents_id, true);
                if ($change !== null) {
                    $events[] = ['success', $change];
                }
            }

            foreach ($plan['tasks'] as $method => $task_plan) {
                foreach ($task_plan['reuse'] as $tasks_id => $task_name) {
                    $tasks[$method][] = (int) $tasks_id;
                    $events[] = ['info', sprintf(__('Tâche « %s » réutilisée : elle collecte déjà cette plage avec cette sonde.', 'printgestion'), $task_name)];
                }
                if ($task_plan['create'] === null) {
                    continue;
                }
                $targets = $task_plan['create']['ranges'];
                if ($task_plan['create']['new_range']) {
                    $targets = array_merge($targets, $new_range_ids);
                }

                $task     = new PluginGlpiinventoryTask();
                $tasks_id = (int) $task->add([
                    'name'                    => $task_plan['create']['name'],
                    'entities_id'             => $entities_id,
                    'comment'                 => $comment,
                    'is_active'               => 0,
                    'reprepare_if_successful' => 1,
                ]);
                self::assertCreated($tasks_id, __('tâche', 'printgestion'));
                $created[PluginGlpiinventoryTask::class][] = $tasks_id;

                $job     = new PluginGlpiinventoryTaskjob();
                $jobs_id = (int) $job->add([
                    'plugin_glpiinventory_tasks_id' => $tasks_id,
                    'entities_id'                   => $entities_id,
                    'name'                          => self::getMethodLabel($method),
                    'method'                        => $method,
                    'targets'                       => exportArrayToDB(array_map(
                        static fn(int $id): array => [self::RANGE_TYPE => (string) $id],
                        $targets
                    )),
                    'actors'                        => exportArrayToDB([[Agent::class => (string) $agents_id]]),
                    'comment'                       => '',
                    'restrict_to_task_entity'       => 1,
                ]);
                self::assertCreated($jobs_id, __('job de la tâche', 'printgestion'));
                $created[PluginGlpiinventoryTaskjob::class][] = $jobs_id;

                if (!$task->update(['id' => $tasks_id, 'is_active' => 1])) {
                    throw new DomainException(__('la tâche créée n\'a pas pu être activée', 'printgestion'));
                }
                $tasks[$method][] = $tasks_id;
                $events[] = ['success', sprintf(
                    __('Tâche « %1$s » créée et activée (n° %2$d) : plage(s) n° %3$s, sonde n° %4$d.', 'printgestion'),
                    $task_plan['create']['name'],
                    $tasks_id,
                    self::shorten($targets),
                    $agents_id
                )];
            }

            if (!$racc->update([
                'id'                 => (int) $racc->getID(),
                'status'             => PluginPrintgestionRaccordement::STATUS_CONFIGURED,
                'snmpcredentials_id' => $credential_id,
                'ipranges'           => exportArrayToDB(array_values(array_unique($range_ids))),
                'discovery_tasks'    => exportArrayToDB(array_values(array_unique($tasks['networkdiscovery']))),
                'inventory_tasks'    => exportArrayToDB(array_values(array_unique($tasks['networkinventory']))),
                'created_items'      => exportArrayToDB($created),
                'date_configured'    => Session::getCurrentTime(),
            ])) {
                throw new DomainException(__('raccordement non mis à jour', 'printgestion'));
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            if ($e instanceof DomainException) {
                // Refus décrit par le plugin lui-même : message sans donnée sensible.
                $reason = $e->getMessage();
            } else {
                // Erreur de la base ou de GLPI : la requête peut contenir la communauté SNMP. Elle va dans le
                // journal PHP de GLPI, jamais à l'écran ni dans le journal du raccordement.
                \Glpi\Error\ErrorHandler::logCaughtException($e);
                $reason = __('erreur technique, détail dans le journal PHP de GLPI (php-errors.log)', 'printgestion');
            }
            return ['ok' => false, 'events' => [['error', sprintf(__('Configuration annulée, rien n\'a été gardé : %s.', 'printgestion'), $reason)]]];
        }
        // Plages IP et tâches créées : la couverture des sondes en cache (écrans Agent, Sondes) est périmée, la raison
        // du zéro imprimante de cette sonde aussi (écran et journal du PC).
        PluginPrintgestionAgentalert::invalidateCoverageCache();
        PluginPrintgestionEntityscope::forgetZeroReason($agents_id);
        return ['ok' => true, 'events' => $events];
    }

    // ── Étape 4 : déclenchement et vérification ───────────────────────────────

    public static function getTaskIds(PluginPrintgestionRaccordement $racc, string $method): array {
        return self::getIds((string) ($racc->fields[$method === 'networkdiscovery' ? 'discovery_tasks' : 'inventory_tasks'] ?? ''));
    }

    private static function getJobIds(PluginPrintgestionRaccordement $racc, string $method): array {
        global $DB;

        $tasks = self::getTaskIds($racc, $method);
        if (empty($tasks)) {
            return [];
        }
        $ids = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => PluginGlpiinventoryTaskjob::getTable(),
            'WHERE'  => ['plugin_glpiinventory_tasks_id' => $tasks, 'method' => $method],
        ]) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /** Jobs préparés, envoyés ou en cours de retour pour la sonde. */
    private static function countPendingJobstates(array $jobs_ids, int $agents_id): int {
        if (empty($jobs_ids)) {
            return 0;
        }
        return countElementsInTable(PluginGlpiinventoryTaskjobstate::getTable(), [
            'plugin_glpiinventory_taskjobs_id' => $jobs_ids,
            'agents_id'                        => $agents_id,
            'state'                            => [
                PluginGlpiinventoryTaskjobstate::PREPARED,
                PluginGlpiinventoryTaskjobstate::SERVER_HAS_SENT_DATA,
                PluginGlpiinventoryTaskjobstate::AGENT_HAS_SENT_DATA,
            ],
        ]);
    }

    /**
     * Echeance a laquelle la sonde aura forcement rappele GLPI.
     *
     * L'agent travaille en tirage : il appelle GLPI, et GLPI lui rend alors les taches a executer. L'intervalle
     * maximal entre deux appels est le reglage natif « Frequence d'inventaire (en heures) » (Administration >
     * Inventaire), que GLPI renvoie a l'agent sous le nom « expiration ».
     *
     * @return array ['hours' => int, 'last' => string, 'deadline' => string] ; deadline vide si la sonde n'a
     *               jamais contacte GLPI — il n'y a alors aucune echeance a annoncer.
     */
    public static function getNextContact(Agent $agent): array {
        $hours = max(1, (int) (new \Glpi\Inventory\Conf())->inventory_frequency);
        $last  = trim((string) ($agent->fields['last_contact'] ?? ''));
        $stamp = $last !== '' ? strtotime($last) : false;
        return [
            'hours'    => $hours,
            'last'     => $stamp !== false ? $last : '',
            'deadline' => $stamp !== false ? date('Y-m-d H:i:s', $stamp + $hours * HOUR_TIMESTAMP) : '',
        ];
    }

    /**
     * Ce que la sonde fera d'elle-meme, et quand : la phrase a dire a quelqu'un qui n'est PAS devant le PC.
     *
     * @param string $what ce qui partira (« la découverte », « le relevé des niveaux »), insere en milieu de phrase.
     */
    public static function getPickupSentence(Agent $agent, string $what): string {
        $next = self::getNextContact($agent);
        if ($next['deadline'] === '') {
            return sprintf(
                __('Rien à faire à distance : %1$s partira au prochain contact de la sonde avec GLPI, qui a lieu au moins toutes les %2$d h.', 'printgestion'),
                $what,
                $next['hours']
            );
        }
        return sprintf(
            // Sans « toute seule » : %1$s est « la découverte » ou « le relevé des niveaux », l'accord serait faux une fois sur deux.
            __('Rien à faire à distance : %1$s partira au plus tard le %2$s — la sonde appelle GLPI au moins toutes les %3$d h.', 'printgestion'),
            $what,
            Html::convDateTime($next['deadline']),
            $next['hours']
        );
    }

    /** Ce qui prouve qu'une sonde fonctionne : son dernier contact, jamais une reponse a une demande du serveur. */
    public static function getProofOfLife(Agent $agent): string {
        $next = self::getNextContact($agent);
        return $next['last'] === ''
            ? __('Cette sonde n\'a encore jamais contacté GLPI.', 'printgestion')
            : sprintf(__('Elle a contacté GLPI le %s.', 'printgestion'), Html::convDateTime($next['last']));
    }

    /**
     * Appel direct de la sonde, toutes adresses confondues : 8 secondes au plus, 2 par connexion. L'appel natif
     * (Agent::requestAgent()) attend 5 secondes à chaque adresse connue du PC, en http puis en https : devant un PC
     * dont le pare-feu ne répond rien, la page dépassait les 30 secondes et finissait en erreur 500, alors que la
     * découverte était bien préparée. L'installation d'une sonde attend aussi cette réponse.
     */
    const CALL_MAX     = 8.0;
    const CALL_CONNECT = 2.0;

    /**
     * Première adresse qui répond, dans le temps imparti.
     *
     * @param string[] $urls  adresses de l'agent (Agent::getAgentURLs())
     * @param callable $get   (adresse, secondes pour se connecter, secondes en tout) => [code HTTP, texte], [0, ''] sans réponse
     * @param callable $clock heure en secondes (microtime)
     * @return string|null texte de la réponse (peut être vide), « Not allowed » de GLPI si la sonde refuse (4xx),
     *                     null si aucune adresse n'a répondu
     */
    public static function callWithin(array $urls, callable $get, callable $clock): ?string {
        $end = $clock() + self::CALL_MAX;
        foreach ($urls as $url) {
            $left = $end - $clock();
            // Moins d'une seconde : plus de quoi joindre qui que ce soit.
            if ($left < 1) {
                break;
            }
            [$code, $body] = $get($url, min(self::CALL_CONNECT, $left), $left);
            if ($code >= 200 && $code < 300) {
                return (string) $body;
            }
            if ($code >= 400 && $code < 500) {
                return __('Not allowed');
            }
        }
        return null;
    }

    /** GET sur le port de l'agent, aux adresses que GLPI lui connaît et avec son réglage de proxy (client HTTP natif). */
    private static function callAgent(Agent $agent, string $endpoint): ?string {
        return self::callWithin(
            $agent->getAgentURLs(),
            static function (string $url, float $connect, float $total) use ($endpoint): array {
                try {
                    $response = (new \Glpi\Toolbox\HttpClient(context: Agent::class, options: [
                        'base_uri'     => $url,
                        // Temps sans rien recevoir, connexion comprise : ce client n'applique pas « max_connect_duration ».
                        'timeout'      => $connect,
                        'max_duration' => $total,
                    ]))->get($endpoint);
                    return [$response->getStatusCode(), $response->getContent()];
                } catch (\Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface $e) {
                    // Réponse 3xx, 4xx ou 5xx : la sonde a répondu, son code suffit.
                    return [$e->getResponse()->getStatusCode(), ''];
                } catch (Throwable $e) {
                    // La plupart des adresses d'un PC ne sont pas joignables du serveur : cas normal, rien à journaliser.
                    return [0, ''];
                }
            },
            static fn(): float => microtime(true)
        );
    }

    /** « Demander le statut » : GET /status sur le port de l'agent, comme la fiche agent. */
    public static function requestStatus(Agent $agent): array {
        $name   = (string) $agent->fields['name'];
        $answer = trim(str_replace('status: ', '', (string) self::callAgent($agent, 'status')));
        if ($answer === __('Not allowed')) {
            return ['info', sprintf(
                __('« %1$s » n\'accepte pas les demandes de ce serveur (réglage HTTPD_TRUST). Sans conséquence : c\'est la sonde qui appelle GLPI, jamais l\'inverse. %2$s', 'printgestion'),
                $name,
                self::getProofOfLife($agent)
            )];
        }
        if ($answer === '') {
            // Jamais de contact : le seul cas ou l'absence de reponse dit vraiment quelque chose.
            if (self::getNextContact($agent)['last'] === '') {
                return ['warning', sprintf(
                    __('« %s » ne répond pas, et n\'a encore jamais contacté GLPI : vérifier que l\'agent tourne sur le PC et que l\'URL du serveur qu\'il connaît est la bonne.', 'printgestion'),
                    $name
                )];
            }
            return ['info', sprintf(
                __('GLPI n\'a pas de canal direct vers « %1$s », et n\'en a pas besoin : c\'est la sonde qui appelle GLPI, jamais l\'inverse. %2$s', 'printgestion'),
                $name,
                self::getProofOfLife($agent)
            )];
        }
        return ['success', sprintf(__('Statut de « %1$s » : %2$s.', 'printgestion'), $name, $answer)];
    }

    /** Réveil (GET /now sur le port de l'agent, comme « Demander un inventaire » de la fiche agent). */
    private static function wakeUp(Agent $agent, string $what): array {
        $answer = self::callAgent($agent, 'now');
        // Un reveil reussi fait seulement gagner l'attente. Echoue, il ne change rien : la consigne est deja
        // posee cote serveur, et la sonde la prendra a son prochain appel. Donc jamais un avertissement.
        if ($answer === __('Not allowed')) {
            return ['info', sprintf(
                __('La sonde n\'accepte pas les ordres de ce serveur (réglage HTTPD_TRUST). %s', 'printgestion'),
                self::getPickupSentence($agent, $what)
            )];
        }
        if ($answer === null) {
            return ['info', sprintf(
                __('GLPI ne pousse rien vers la sonde, et n\'a pas à le faire. %s', 'printgestion'),
                self::getPickupSentence($agent, $what)
            )];
        }
        return ['success', sprintf(__('Sonde réveillée par GLPI : elle lance %s maintenant, sans attendre.', 'printgestion'), $what)];
    }

    /**
     * Prépare la découverte (démarrage forcé natif des tâches de découverte) et tente de réveiller la
     * sonde. Les résultats précédents repartent de zéro : ils ne valent que depuis ce déclenchement.
     *
     * @return array ['ok' => bool, 'events' => [[niveau, message]]]
     */
    public static function trigger(PluginPrintgestionRaccordement $racc): array {
        global $DB;

        if (!self::isAvailable()) {
            return ['ok' => false, 'events' => [['error', __('La collecte réseau n\'est pas disponible sur ce serveur (module d\'inventaire réseau absent ou inactif) : prévenez l\'administrateur.', 'printgestion')]]];
        }
        $agent = new Agent();
        if (!$agent->getFromDB((int) $racc->fields['agents_id'])) {
            return ['ok' => false, 'events' => [['error', __('La sonde du raccordement n\'existe plus dans GLPI.', 'printgestion')]]];
        }
        // Plage supprimée, ou démesurée (ancienne version) : la configuration est refaite avec les mêmes identifiants
        // avant de lancer quoi que ce soit.
        $events = [];
        if (self::needsNewRanges($racc)) {
            $plan = self::plan($racc, ['credential_mode' => 'existing', 'snmpcredentials_id' => (int) $racc->fields['snmpcredentials_id']]);
            if (!empty($plan['errors'])) {
                return ['ok' => false, 'events' => array_map(static fn(string $error): array => ['error', $error], $plan['errors'])];
            }
            $applied = self::apply($racc, $plan);
            $events  = array_merge(array_map(static fn(string $note): array => ['info', $note], $plan['notes']), $applied['events']);
            if (!$applied['ok'] || !$racc->getFromDB((int) $racc->getID())) {
                return ['ok' => false, 'events' => $events];
            }
        }
        $task_ids = self::getTaskIds($racc, 'networkdiscovery');
        if (empty($task_ids)) {
            return ['ok' => false, 'events' => [['error', __('Aucune tâche de découverte enregistrée pour ce raccordement.', 'printgestion')]]];
        }
        $tasks = [];
        foreach ($task_ids as $tasks_id) {
            $task = new PluginGlpiinventoryTask();
            if (!$task->getFromDB($tasks_id)) {
                return ['ok' => false, 'events' => [['error', sprintf(__('La tâche de découverte n° %d de ce raccordement a été supprimée côté serveur : recommencez l\'étape de configuration.', 'printgestion'), $tasks_id)]]];
            }
            if ((int) $task->fields['is_active'] !== 1) {
                return ['ok' => false, 'events' => [['error', sprintf(__('La tâche de découverte « %s » a été désactivée côté serveur : demandez à l\'administrateur de la réactiver pour lancer la découverte.', 'printgestion'), $task->fields['name'])]]];
            }
            $tasks[] = $task;
        }

        $since = (string) Session::getCurrentTime();
        // Date de début posée par la fréquence de l'entité : effacée pour lancer la découverte tout de suite.
        PluginPrintgestionCollectfrequency::releaseTasks($task_ids);
        foreach ($tasks as $task) {
            $task->forceRunning();
        }
        $pending = self::countPendingJobstates(self::getJobIds($racc, 'networkdiscovery'), (int) $agent->getID());
        if ($pending === 0) {
            return ['ok' => false, 'events' => [['error', __('Aucune découverte n\'a été préparée pour cette sonde : dates et plages horaires de la tâche de découverte à vérifier par l\'administrateur.', 'printgestion')]]];
        }

        $DB->update(PluginPrintgestionRaccordement::IPS_TABLE, [
            'result'            => 'waiting_discovery',
            'itemtype'          => null,
            'items_id'          => 0,
            'items_entities_id' => null,
            'date_check'        => null,
        ], ['plugin_printgestion_raccordements_id' => (int) $racc->getID()]);
        if (!$racc->update([
            'id'                      => (int) $racc->getID(),
            'status'                  => PluginPrintgestionRaccordement::STATUS_TRIGGERED,
            'date_triggered'          => $since,
            'date_inventory_prepared' => 'NULL',
            'date_verified'           => 'NULL',
        ])) {
            PluginPrintgestionLogger::error('collectsetup', sprintf('Raccordement #%d : découverte préparée (%d job(s)) mais statut « découverte lancée » non enregistré.', $racc->getID(), $pending));
            return ['ok' => false, 'events' => [['error', sprintf(
                __('%d découverte(s) préparée(s), mais le raccordement n\'a pas pu passer à « découverte lancée » : relancez l\'étape.', 'printgestion'),
                $pending
            )]]];
        }

        return ['ok' => true, 'events' => array_merge($events, [
            ['success', sprintf(_n('Découverte préparée : %d job en attente de la sonde.', 'Découverte préparée : %d jobs en attente de la sonde.', $pending, 'printgestion'), $pending)],
            self::wakeUp($agent, __('la découverte', 'printgestion')),
        ])];
    }

    /**
     * Jobs d'une sonde depuis le déclenchement : terminés (journal OK ou en erreur), équipements cités
     * ([[Printer::8]]), jobs encore en attente.
     *
     * @return array ['done' => ["Type::id" => bool], 'messages' => ["Type::id" => texte],
     *                'errors' => ["Type::id" => texte], 'ok_dates' => ["Type::id" => date du dernier journal réussi,
     *                effacée par une erreur plus récente], 'seen' => ["Type::id" => true], 'pending' => int]
     */
    private static function getRuns(array $jobs_ids, int $agents_id, string $since): array {
        global $DB;

        $runs = ['done' => [], 'messages' => [], 'errors' => [], 'ok_dates' => [], 'seen' => [], 'denied' => [], 'pending' => 0];
        if (empty($jobs_ids) || $since === '') {
            return $runs;
        }
        $jobstates = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'itemtype', 'items_id', 'state'],
            'FROM'   => PluginGlpiinventoryTaskjobstate::getTable(),
            'WHERE'  => ['plugin_glpiinventory_taskjobs_id' => $jobs_ids, 'agents_id' => $agents_id],
        ]) as $row) {
            $jobstates[(int) $row['id']] = $row;
            if (in_array((int) $row['state'], [
                PluginGlpiinventoryTaskjobstate::PREPARED,
                PluginGlpiinventoryTaskjobstate::SERVER_HAS_SENT_DATA,
                PluginGlpiinventoryTaskjobstate::AGENT_HAS_SENT_DATA,
            ], true)) {
                $runs['pending']++;
            }
        }
        if (empty($jobstates)) {
            return $runs;
        }
        foreach ($DB->request([
            'SELECT' => ['plugin_glpiinventory_taskjobstates_id', 'state', 'comment', 'date'],
            'FROM'   => PluginGlpiinventoryTaskjoblog::getTable(),
            'WHERE'  => [
                'plugin_glpiinventory_taskjobstates_id' => array_keys($jobstates),
                'date'                                  => ['>=', $since],
            ],
            'ORDER'  => ['id'],
        ]) as $log) {
            $jobstate = $jobstates[(int) $log['plugin_glpiinventory_taskjobstates_id']];
            $comment  = (string) $log['comment'];
            if (preg_match_all('/\[\[([A-Za-z]+)::(\d+)\]\]/', $comment, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $runs['seen'][$match[1] . '::' . (int) $match[2]] = true;
                }
            }
            // Équipement que la sonde a vu mais qu'une règle d'import a refusé (ce qui n'est pas une imprimante, 1.0.2).
            $runs['denied'] = self::parseDenied($comment) + $runs['denied'];
            $log_state = (int) $log['state'];
            if ($log_state === PluginGlpiinventoryTaskjoblog::TASK_OK || $log_state === PluginGlpiinventoryTaskjoblog::TASK_ERROR) {
                $key                    = $jobstate['itemtype'] . '::' . (int) $jobstate['items_id'];
                $runs['done'][$key]     = $log_state === PluginGlpiinventoryTaskjoblog::TASK_OK;
                $runs['messages'][$key] = $comment;
                if ($log_state === PluginGlpiinventoryTaskjoblog::TASK_ERROR) {
                    $runs['errors'][$key] = $comment;
                    unset($runs['ok_dates'][$key]);
                } else {
                    unset($runs['errors'][$key]);
                    $runs['ok_dates'][$key] = (string) $log['date'];
                }
            }
        }
        return $runs;
    }

    /**
     * Avancement depuis le déclenchement : découverte terminée pour toutes les plages du raccordement,
     * en erreur, et relevé des niveaux.
     */
    public static function getProgress(PluginPrintgestionRaccordement $racc): array {
        $agents_id = (int) $racc->fields['agents_id'];
        $since     = (string) ($racc->fields['date_triggered'] ?? '');
        $discovery = self::getRuns(self::getJobIds($racc, 'networkdiscovery'), $agents_id, $since);
        $inventory = self::getRuns(self::getJobIds($racc, 'networkinventory'), $agents_id, $since);
        $range_ids = self::getIds((string) $racc->fields['ipranges']);

        $finished = !empty($range_ids);
        $failed   = false;
        $messages = [];
        foreach ($range_ids as $range_id) {
            $key = self::RANGE_TYPE . '::' . $range_id;
            if (!isset($discovery['done'][$key])) {
                $finished = false;
                continue;
            }
            $failed     = $failed || !$discovery['done'][$key];
            $messages[] = $discovery['messages'][$key];
        }
        return [
            'discovery'          => $discovery,
            'inventory'          => $inventory,
            'discovery_finished' => $finished,
            'discovery_failed'   => $finished && $failed,
            'discovery_message'  => self::groupMessages($messages),
        ];
    }

    /** Messages des plages, chacun une seule fois avec son nombre : « … (× 12) ». */
    public static function groupMessages(array $messages): string {
        $out = [];
        foreach (array_count_values(array_filter(array_map('strval', $messages), 'strlen')) as $message => $count) {
            $out[] = $message . ($count > 1 ? sprintf(' (× %d)', $count) : '');
        }
        return implode(' ; ', $out);
    }

    /**
     * Vérifie chaque adresse déclarée. Découverte terminée : relevé des niveaux préparé une seule fois
     * (démarrage forcé natif des tâches d'inventaire) et sonde réveillée.
     *
     * @return array ['events' => [[niveau, message]]]
     */
    public static function verify(PluginPrintgestionRaccordement $racc): array {
        global $DB;

        if (!self::isAvailable()) {
            return ['events' => [['error', __('La collecte réseau n\'est pas disponible sur ce serveur (module d\'inventaire réseau absent ou inactif) : prévenez l\'administrateur.', 'printgestion')]]];
        }
        $events      = [];
        $entities_id = (int) $racc->fields['entities_id'];
        $agents_id   = (int) $racc->fields['agents_id'];

        // Les deux modules réseau de la sonde, revérifiés à chaque point : sans eux, GLPI Inventory n'envoie
        // aucune tâche réseau et la découverte attend indéfiniment, sans rien dire. Ils sont posés à
        // l'installation, mais une sonde réinstallée, un module désactivé globalement ou une intervention dans
        // GLPI les remettent à zéro — et personne ne fait le lien. Déjà bons : aucune écriture, aucun message.
        foreach (self::applyPrinterProbeProfile($agents_id)['events'] as [$niveau, $message]) {
            // « Déjà réglés » n'apprend rien et reviendrait à chaque point, toutes les dix secondes pendant une
            // installation : seuls un changement ou un refus méritent une ligne.
            if ($niveau !== 'info') {
                $events[] = [$niveau, $message];
            }
        }

        $progress    = self::getProgress($racc);

        if ($progress['discovery_finished'] && !$progress['discovery_failed'] && empty($racc->fields['date_inventory_prepared'])) {
            // Date de début posée par la fréquence de l'entité : effacée pour relever les niveaux tout de suite.
            PluginPrintgestionCollectfrequency::releaseTasks(self::getTaskIds($racc, 'networkinventory'));
            foreach (self::getTaskIds($racc, 'networkinventory') as $tasks_id) {
                $task = new PluginGlpiinventoryTask();
                if ($task->getFromDB($tasks_id) && (int) $task->fields['is_active'] === 1) {
                    $task->forceRunning();
                }
            }
            $racc->update(['id' => (int) $racc->getID(), 'date_inventory_prepared' => Session::getCurrentTime()]);
            $pending = self::countPendingJobstates(self::getJobIds($racc, 'networkinventory'), $agents_id);
            if ($pending > 0) {
                $events[] = ['info', sprintf(_n('Découverte terminée : relevé des niveaux préparé pour %d équipement.', 'Découverte terminée : relevé des niveaux préparé pour %d équipements.', $pending, 'printgestion'), $pending)];
                $agent    = new Agent();
                if ($agent->getFromDB($agents_id)) {
                    $events[] = self::wakeUp($agent, __('le relevé des niveaux', 'printgestion'));
                }
            } else {
                // Deux causes possibles, et la seconde est la plus fréquente : rien n'a répondu en SNMP, ou les
                // imprimantes ont répondu mais leurs fiches sont dans une entité que la plage ne couvre pas (GLPI
                // Inventory ne relève que l'entité de la tâche et ses entités parentes). Le tableau dit laquelle.
                $events[] = ['warning', __('Découverte terminée, aucun relevé de niveaux préparé : rien n\'a répondu en SNMP avec ces identifiants, ou les imprimantes trouvées sont rangées dans une entité que cette plage ne couvre pas (voir le tableau).', 'printgestion')];
            }
            $progress = self::getProgress($racc);
        }

        $keys    = array_keys($progress['discovery']['seen'] + $progress['inventory']['seen'] + $progress['inventory']['done']);
        $by_ip   = self::getItemsByIp($keys);
        $seen    = self::getSeenPrinters($progress['discovery']['seen'], $by_ip, $entities_id, $agents_id, (int) $racc->getID());
        $denied  = $progress['discovery']['denied'] ?? [];
        $now     = Session::getCurrentTime();
        $found   = 0;
        $results = [];
        foreach ($racc->getIps() as $row) {
            $items = $by_ip[(string) $row['ip']] ?? [];
            // Rien dans GLPI à cette adresse, mais la sonde y a vu un équipement refusé à l'import : il répond.
            if ($items === [] && isset($denied[(string) $row['ip']])) {
                $items = [['itemtype' => $denied[(string) $row['ip']], 'id' => 0, 'name' => '', 'entities_id' => null, 'is_deleted' => false]];
            }
            $result = self::classify(
                $entities_id,
                $items,
                $progress['discovery_finished'] && !$progress['discovery_failed'],
                $progress['inventory']['done'],
                $agents_id,
                $seen
            );
            if ($result['result'] === 'found') {
                $found++;
                $results[] = $result;
            }
            // Gros parc : seules les lignes qui changent sont écrites ; date_check reste la date du constat.
            if (self::ipRowChanged($row, $result)) {
                $DB->update(PluginPrintgestionRaccordement::IPS_TABLE, $result + ['date_check' => $now], ['id' => (int) $row['id']]);
            }
        }
        $racc->update(['id' => (int) $racc->getID(), 'date_verified' => $now]);

        // Imprimantes relevées, version de GLPI Inventory plus récente que la validée : confirmée seulement par un relevé
        // réussi fait sous elle (celui de ces lignes peut dater d'avant la mise à jour, ou être en erreur malgré des
        // niveaux anciens) ; la note des administrateurs s'efface alors, et reviendra avec la version suivante. La tâche
        // automatique des raccordements fait le même contrôle sans raccordement (confirmInventoryVersion()).
        $prerequisites = self::getPrerequisites();
        if ($found > 0 && $prerequisites['unverified'] !== '') {
            $proofs = self::countVersionProofs($results, $progress['inventory'], (string) ($prerequisites['seen'] ?? ''));
            $how    = sprintf('raccordement n°%1$d, %2$d imprimante(s) relevée(s) depuis le %3$s', (int) $racc->getID(), $proofs, (string) ($prerequisites['seen'] ?? ''));
            if ($proofs > 0 && self::markInventoryVersionValidated($prerequisites['version'], $how)) {
                $events[] = ['info', sprintf(__('GLPI Inventory %s : premier relevé réussi, version confirmée avec Print Gestion.', 'printgestion'), $prerequisites['version'])];
            }
        }
        return ['events' => $events];
    }

    /**
     * Équipement refusé à l'import, d'après une ligne du journal de découverte de GLPI Inventory
     * (« ==importdenied== [type]: …, [name]: …, [mac]: …, [ips]: a, b ») : adresse → type GLPI. Les imprimantes sont
     * laissées de côté (jamais refusées par les règles des sondes ; une imprimante refusée par une autre règle garde le
     * diagnostic d'avant).
     *
     * @return array<string, string> adresse IPv4 => Unmanaged, NetworkEquipment, Computer ou Phone
     */
    public static function parseDenied(string $comment): array {
        if (strpos($comment, '==importdenied==') === false || !preg_match('/\[ips\]: ([0-9., ]+)/', $comment, $ips)) {
            return [];
        }
        $type = preg_match('/\[type\]: ([A-Za-z]+)/', $comment, $m) ? strtolower($m[1]) : '';
        switch ($type) {
            case 'printer':
                return [];
            case '':
            case 'unmanaged':
                $itemtype = Unmanaged::class;
                break;
            case 'computer':
                $itemtype = Computer::class;
                break;
            case 'phone':
                $itemtype = Phone::class;
                break;
            default:
                $itemtype = NetworkEquipment::class;
        }
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($ips[1]), -1, PREG_SPLIT_NO_EMPTY) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $out[$ip] = $itemtype;
            }
        }
        return $out;
    }

    /** Équipements cités par les journaux, par adresse IPv4. */
    private static function getItemsByIp(array $keys): array {
        global $DB;

        $ids = [];
        foreach ($keys as $key) {
            [$itemtype, $id] = array_pad(explode('::', (string) $key, 2), 2, '0');
            if (in_array($itemtype, self::DEVICE_TYPES, true) && (int) $id > 0) {
                $ids[$itemtype][(int) $id] = (int) $id;
            }
        }
        $by_ip = [];
        foreach ($ids as $itemtype => $item_ids) {
            $table = $itemtype::getTable();
            $where = [
                'ip.mainitemtype' => $itemtype,
                'ip.mainitems_id' => array_values($item_ids),
                'ip.is_deleted'   => 0,
                'ip.version'      => 4,
            ];
            // La corbeille n'est PAS exclue : une fiche mise à la corbeille reste reconnue par GLPI à chaque
            // découverte (même adresse MAC), et l'ignorer ici faisait dire « pas de réponse SNMP » à une
            // imprimante qui répondait parfaitement.
            $supprimable = $DB->fieldExists($table, 'is_deleted');
            foreach ($DB->request([
                'SELECT'     => array_merge(
                    ['ip.name AS ip', 'item.id', 'item.name', 'item.entities_id'],
                    $supprimable ? ['item.is_deleted'] : []
                ),
                'DISTINCT'   => true,
                'FROM'       => 'glpi_ipaddresses AS ip',
                'INNER JOIN' => [$table . ' AS item' => ['ON' => ['ip' => 'mainitems_id', 'item' => 'id']]],
                'WHERE'      => $where,
            ]) as $row) {
                $by_ip[(string) $row['ip']][] = [
                    'itemtype'    => $itemtype,
                    'id'          => (int) $row['id'],
                    'name'        => (string) $row['name'],
                    'entities_id' => (int) $row['entities_id'],
                    'is_deleted'  => (int) ($row['is_deleted'] ?? 0) === 1,
                ];
            }
        }
        return $by_ip;
    }

    /**
     * Imprimantes que la sonde voit vraiment sur son réseau : citées par la découverte de ce raccordement depuis le
     * déclenchement, ou vues par ailleurs (autre raccordement de la sonde, import par elle : Entityscope::getSightings())
     * — la preuve qu'exige une imprimante d'une entité mère (Entityscope::probeReaches()). Les autres raccordements ne
     * sont lus que s'il y a une imprimante d'une entité mère à prouver.
     *
     * @return array<int, true> printers_id => true
     */
    private static function getSeenPrinters(array $discovery_seen, array $by_ip, int $entities_id, int $agents_id, int $raccordements_id): array {
        $seen = [];
        foreach (array_keys($discovery_seen) as $key) {
            [$itemtype, $id] = array_pad(explode('::', (string) $key, 2), 2, '0');
            if ($itemtype === Printer::class && (int) $id > 0) {
                $seen[(int) $id] = true;
            }
        }
        $ask = [];
        foreach ($by_ip as $items) {
            foreach ($items as $item) {
                if ($item['itemtype'] === Printer::class && !isset($seen[(int) $item['id']])
                    && PluginPrintgestionEntityscope::isStrictAncestor($entities_id, (int) $item['entities_id'])) {
                    $ask[(int) $item['id']] = (int) $item['id'];
                }
            }
        }
        if ($ask !== []) {
            $seen += PluginPrintgestionEntityscope::getSightings(array_values($ask), null, $raccordements_id)[$agents_id] ?? [];
        }
        return $seen;
    }

    /**
     * Résultat d'une adresse à partir des équipements que la sonde y a trouvés depuis le déclenchement.
     *
     * @param array $seen imprimantes que la sonde voit vraiment (getSeenPrinters())
     * @return array colonnes result, itemtype, items_id, items_entities_id de la table des adresses
     */
    private static function classify(int $entities_id, array $items, bool $discovery_finished, array $inventory_done, int $agents_id = 0, array $seen = []): array {
        $printer   = null;
        $other     = null;
        $unmanaged = null;
        foreach ($items as $item) {
            if ($item['itemtype'] === Printer::class) {
                // Imprimante d'une entité mère que cette sonde n'a jamais vue : citée seulement par un relevé que GLPI
                // Inventory lui a confié d'office, son adresse étant dans la plage. Ce n'est pas la preuve que l'appareil
                // est sur ce réseau (adresses privées répétées d'un client à l'autre) : écartée de cette adresse.
                if (!isset($seen[(int) $item['id']])
                    && PluginPrintgestionEntityscope::isStrictAncestor($entities_id, (int) $item['entities_id'])
                    && !PluginPrintgestionEntityscope::isDirectTarget((int) $item['id'], $entities_id, $agents_id)) {
                    continue;
                }
                $printer ??= $item;
            } elseif ($item['itemtype'] === Unmanaged::class) {
                $unmanaged ??= $item;
            } else {
                $other ??= $item;
            }
        }
        $item   = $printer ?? $other ?? $unmanaged;
        $result = [
            'result'            => 'waiting_discovery',
            'itemtype'          => $item['itemtype'] ?? null,
            'items_id'          => $item['id'] ?? 0,
            'items_entities_id' => $item['entities_id'] ?? null,
        ];

        if ($printer !== null) {
            // Répond, mais la fiche est hors de portée de l'inventaire réseau : corbeille, ou entité que GLPI Inventory
            // ne relève pas depuis les plages de ce raccordement (règle unique : Entityscope::probeReaches — la même
            // que la couverture des sondes et la carte « Sonde responsable » ; une imprimante d'une entité mère vue par
            // la sonde est relevée). Relevée quand même par cible directe (PluginPrintgestionDirecttarget) de cette sonde : elle
            // est à portée — une cible posée pour une autre sonde de l'entité ne compte pas. Ce n'est pas un problème
            // de réseau.
            $reached = PluginPrintgestionEntityscope::probeReaches($entities_id, (int) $printer['entities_id'], isset($seen[(int) $printer['id']]))
                || PluginPrintgestionEntityscope::isDirectTarget((int) $printer['id'], $entities_id, $agents_id);
            if (!empty($printer['is_deleted']) || !$reached) {
                $result['result'] = 'wrong_entity';
            } elseif (isset($inventory_done[Printer::class . '::' . $printer['id']])) {
                $result['result'] = countElementsInTable('glpi_printers_cartridgeinfos', ['printers_id' => $printer['id']]) > 0 ? 'found' : 'no_levels';
            } else {
                $result['result'] = 'waiting_inventory';
            }
            return $result;
        }
        if ($discovery_finished) {
            $result['result'] = $other !== null ? 'not_printer' : 'no_snmp';
        }
        return $result;
    }
}
