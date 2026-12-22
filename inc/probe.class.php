<?php
/**
 * PluginPrintgestionProbe — le PC d'une sonde : le reconnaître, le marquer, alléger son inventaire.
 *
 * Une sonde est un GLPI Agent posé sur un PC du client pour relever ses imprimantes en SNMP. GLPI inventorie ce PC
 * comme n'importe quel ordinateur : rien ne le distinguait d'un poste inventorié pour lui-même, et son inventaire
 * remplissait le parc de logiciels dont personne ne se sert.
 *
 * Tout est automatique, sans rien régler :
 *  - le PC reçoit le TYPE « Sonde imprimantes » (créé au besoin) : visible et filtrable dans la liste des
 *    ordinateurs, c'est lui qui dit « ceci est une sonde » ; une mention en tête de ses commentaires le redit ;
 *  - s'il en a choisi un, l'administrateur lui fait aussi donner un statut (« Installé », par exemple) ;
 *  - sa fiche d'ordinateur l'annonce par un bandeau, avec le lien vers la sonde ;
 *  - son inventaire est allégé à la réception : matériel, système et réseau sont gardés (ce qui sert à le
 *    reconnaître et à s'y connecter), les logiciels, comptes et processus sont écartés avant l'import.
 *
 * Un PC n'est jamais marqué d'office s'il porte déjà un statut que quelqu'un lui a donné : un poste inventorié pour
 * lui-même, qui héberge aussi une sonde, garde son type, son statut et son inventaire complet. L'allègement ne vaut
 * que pour un PC du type « Sonde imprimantes » ET dont l'agent est bien une sonde.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbe {

    /** Type d'ordinateur des PC sondes : créé au premier marquage, jamais à régler. */
    const TYPE_NAME = 'Sonde imprimantes';

    /** Mention posée en tête des commentaires de l'ordinateur ; MARK suffit à la reconnaître. */
    const MARK    = 'SONDE PRINT GESTION';
    const COMMENT = 'SONDE PRINT GESTION : relève SNMP des imprimantes du client.';

    /** Anciennes mentions (saisie à la main, puis première version du plugin), remplacées par la nouvelle. */
    const OLD_MARKS = '/^\s*AGENT (D\')?IMPRIMANTE\s*/iu';

    /**
     * Rubriques de l'inventaire d'un PC sonde écartées à la réception : ce qui décrit l'usage du poste, pas le poste.
     * Gardées : matériel, BIOS, système d'exploitation, cartes réseau et adresses, prise en main à distance.
     */
    const DROPPED = ['softwares', 'licenseinfos', 'processes', 'envs', 'users', 'local_users', 'local_groups', 'databases_services'];

    /** Une fiche d'ordinateur née à moins de ce délai du premier raccordement est née avec la sonde. */
    const BORN_WINDOW = 2 * DAY_TIMESTAMP;

    /** Identifiant du type, lu une fois par requête (0 : pas encore créé). */
    private static ?int $type_id = null;

    public static function isEnabled(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('deploiement');
    }

    /**
     * Identifiant du type « Sonde imprimantes ». $create : le crée s'il n'existe pas (au premier marquage) ; sinon
     * 0 tant qu'aucune sonde n'a été marquée.
     */
    public static function getTypeId(bool $create = false): int {
        global $DB;

        if (self::$type_id === null || (self::$type_id === 0 && $create)) {
            self::$type_id = 0;
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => ComputerType::getTable(), 'WHERE' => ['name' => self::TYPE_NAME], 'ORDER' => ['id'], 'LIMIT' => 1]) as $row) {
                self::$type_id = (int) $row['id'];
            }
            if (self::$type_id === 0 && $create) {
                $type          = new ComputerType();
                self::$type_id = (int) $type->add([
                    'name'    => self::TYPE_NAME,
                    'comment' => __('PC qui relève les imprimantes d\'un client pour Print Gestion. Posé automatiquement sur le PC de chaque sonde ; son inventaire est allégé (pas de logiciels).', 'printgestion'),
                ]);
            }
        }
        return self::$type_id;
    }

    /**
     * Cet agent est-il une sonde ? Porté par un ordinateur, et utilisé par Print Gestion (isUsedByPrintgestion).
     *
     * 1.0.2 : les modules découverte et inventaire réseau ne suffisent plus. Un agent installé autrement peut les avoir
     * (installé avec la collecte réseau, paquet complet) : son PC n'était pas à marquer, ni son inventaire à alléger.
     */
    public static function isProbeAgent(array $agent): bool {
        if ((string) ($agent['itemtype'] ?? '') !== Computer::class || (int) ($agent['items_id'] ?? 0) <= 0) {
            return false;
        }
        return self::isUsedByPrintgestion((int) ($agent['id'] ?? 0));
    }

    /**
     * Agent utilisé par Print Gestion : cité par un raccordement (installé par ses fichiers, ou choisi dans l'assistant),
     * ou acteur d'une tâche de collecte que Print Gestion a créée — nom « Print Gestion · … », jamais traduit
     * (PluginPrintgestionCollectsetup), gardée quand un raccordement est supprimé. GLPI Inventory enregistre l'acteur
     * sous la forme [{"Agent":"<id>"}]. Ne dépend ni du type du PC, ni du type que GLPI écrit sur la fiche de l'agent
     * pendant une découverte (Agent::handleAgent écrit « Phone » quand la découverte rapporte un téléphone).
     */
    public static function isUsedByPrintgestion(int $agents_id): bool {
        global $DB;

        if ($agents_id <= 0) {
            return false;
        }
        if (countElementsInTable(PluginPrintgestionRaccordement::getTable(), ['agents_id' => $agents_id]) > 0) {
            return true;
        }
        if (!$DB->tableExists('glpi_plugin_glpiinventory_taskjobs') || !$DB->tableExists('glpi_plugin_glpiinventory_tasks')) {
            return false;
        }
        return count($DB->request([
            'SELECT'     => ['j.id'],
            'FROM'       => 'glpi_plugin_glpiinventory_taskjobs AS j',
            'INNER JOIN' => [
                'glpi_plugin_glpiinventory_tasks AS t' => ['ON' => ['j' => 'plugin_glpiinventory_tasks_id', 't' => 'id']],
            ],
            'WHERE'      => [
                't.name'   => ['LIKE', 'Print Gestion · %'],
                'j.method' => array_keys(PluginPrintgestionCollectsetup::METHODS),
                'j.actors' => ['LIKE', '%"' . Agent::class . '":"' . $agents_id . '"%'],
            ],
            'LIMIT'      => 1,
        ])) > 0;
    }

    /** Identifiants des agents utilisés par Print Gestion (voir isUsedByPrintgestion). */
    private static function getUsedAgentIds(): array {
        global $DB;

        $ids = [];
        foreach ($DB->request([
            'SELECT'   => ['agents_id'],
            'DISTINCT' => true,
            'FROM'     => PluginPrintgestionRaccordement::getTable(),
        ]) as $row) {
            if ((int) $row['agents_id'] > 0) {
                $ids[(int) $row['agents_id']] = true;
            }
        }
        if ($DB->tableExists('glpi_plugin_glpiinventory_taskjobs') && $DB->tableExists('glpi_plugin_glpiinventory_tasks')) {
            foreach ($DB->request([
                'SELECT'     => ['j.actors'],
                'FROM'       => 'glpi_plugin_glpiinventory_taskjobs AS j',
                'INNER JOIN' => [
                    'glpi_plugin_glpiinventory_tasks AS t' => ['ON' => ['j' => 'plugin_glpiinventory_tasks_id', 't' => 'id']],
                ],
                'WHERE'      => ['t.name' => ['LIKE', 'Print Gestion · %'], 'j.method' => array_keys(PluginPrintgestionCollectsetup::METHODS)],
            ]) as $row) {
                $actors = importArrayFromDB((string) $row['actors']);
                foreach (is_array($actors) ? $actors : [] as $actor) {
                    if (is_array($actor) && (int) ($actor[Agent::class] ?? 0) > 0) {
                        $ids[(int) $actor[Agent::class]] = true;
                    }
                }
            }
        }
        return array_keys($ids);
    }

    /** Agents porteurs d'une clé de sonde ou utilisés par Print Gestion : lus au plus une fois par minute et par processus. */
    private static ?array $declared_ids = null;
    private static int $declared_at = 0;

    /**
     * Définition unique d'une sonde, pour la liste des sondes, ses tuiles et les alertes « sonde sans contact » : agent
     * qui porte le script de sonde (clé de sonde), qui collecte au moins une imprimante (couverture), ou qu'un
     * raccordement ou une tâche de collecte Print Gestion utilise (isUsedByPrintgestion : une sonde en panne, qui ne
     * collecte plus rien, reste dans la liste).
     *
     * 1.0.4 : le module « inventaire réseau » de l'agent n'est plus un critère. GLPI Agent installé en paquet complet
     * sur un poste l'a sans être une sonde : sur un gros parc, ces postes remplissaient la liste et ses alertes.
     * Le marquage des PC (markAll) garde sa propre règle, plus stricte (isProbeAgent).
     *
     * @param array $coverage agents_id => imprimantes collectées (Agentalert::getCachedCoverage())
     * @return int[] identifiants des agents, triés
     */
    public static function getProbeAgentIds(array $coverage): array {
        global $DB;

        if (self::$declared_ids === null || self::$declared_at < time() - MINUTE_TIMESTAMP) {
            $ids   = array_fill_keys(self::getUsedAgentIds(), true);
            $table = PluginPrintgestionProbekey::getTable();
            if ($DB->tableExists($table)) {
                foreach ($DB->request([
                    'SELECT'   => ['agents_id'],
                    'DISTINCT' => true,
                    'FROM'     => $table,
                    'WHERE'    => ['agents_id' => ['>', 0]],
                ]) as $row) {
                    $ids[(int) $row['agents_id']] = true;
                }
            }
            self::$declared_ids = $ids;
            self::$declared_at  = time();
        }
        $ids = self::$declared_ids;
        foreach (array_keys($coverage) as $agents_id) {
            if ((int) $agents_id > 0) {
                $ids[(int) $agents_id] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids);
        return $ids;
    }

    /** Sonde portée par cet ordinateur (ligne de glpi_agents), ou null. */
    public static function findAgentOfComputer(int $computers_id): ?array {
        global $DB;

        foreach ($DB->request([
            'FROM'  => Agent::getTable(),
            'WHERE' => ['itemtype' => Computer::class, 'items_id' => $computers_id],
            'ORDER' => ['last_contact DESC'],
        ]) as $row) {
            if (self::isProbeAgent($row)) {
                return $row;
            }
        }
        return null;
    }

    /** Commentaires avec la mention en tête ; null si elle y est déjà (rien à écrire). */
    public static function withMention(string $comment): ?string {
        $comment = trim($comment);
        if (mb_stripos($comment, self::MARK) !== false) {
            return null;
        }
        $comment = trim((string) preg_replace(self::OLD_MARKS, '', $comment));
        return trim(self::COMMENT . "\n" . $comment);
    }

    /**
     * Ce PC n'appartient-il à personne d'autre ? Oui s'il n'a pas de statut. Oui aussi s'il porte le statut que
     * l'inventaire de GLPI donne à tout nouvel ordinateur (Administration > Inventaire) et que la fiche est née avec
     * la sonde : personne ne l'a choisi. Jamais dans les autres cas.
     */
    public static function isUnclaimed(Computer $computer, int $agents_id): bool {
        global $DB;

        $current = (int) ($computer->fields['states_id'] ?? 0);
        if ($current === 0) {
            return true;
        }
        $default = (int) Config::getConfigurationValue('inventory', 'states_id_default');
        if ($default <= 0 || $current !== $default || empty($computer->fields['is_dynamic'])) {
            return false;
        }
        $first = null;
        foreach ($DB->request([
            'SELECT' => ['MIN' => 'date_creation AS first'],
            'FROM'   => PluginPrintgestionRaccordement::getTable(),
            'WHERE'  => ['agents_id' => $agents_id],
        ]) as $row) {
            $first = $row['first'] ?? null;
        }
        $reference = $first !== null ? strtotime((string) $first) : time();
        $born      = strtotime((string) ($computer->fields['date_creation'] ?? ''));
        return $reference !== false && $born !== false && $born >= $reference - self::BORN_WINDOW;
    }

    /**
     * Marque le PC d'une sonde : type « Sonde imprimantes », statut choisi par l'administrateur s'il y en a un,
     * mention en commentaire. D'office seulement si ce PC est bien celui d'une sonde et de personne d'autre : déjà
     * du type, porteur du statut des PC sondes, ou sans statut (isUnclaimed). $force : bouton de la fiche de la
     * sonde. $known : l'appelant sait que c'est une sonde (raccordement en cours de création).
     *
     * Modification ordinaire de l'ordinateur : sur une fiche inventoriée, GLPI verrouille alors ces champs contre
     * les inventaires suivants — c'est voulu, l'inventaire ne doit pas les défaire.
     *
     * @return bool vrai si la fiche a changé
     */
    public static function mark(Agent $agent, bool $force = false, bool $known = false, ?int $state = null): bool {
        if (!$known && !self::isProbeAgent($agent->fields)) {
            return false;
        }
        $computer = new Computer();
        if ((string) $agent->fields['itemtype'] !== Computer::class || !$computer->getFromDB((int) $agent->fields['items_id'])
            || !empty($computer->fields['is_deleted'])) {
            return false;
        }
        $state   = $state ?? PluginPrintgestionAgentsetting::getProbeStateId();
        $current = (int) ($computer->fields['states_id'] ?? 0);
        $known_type = self::getTypeId();
        $ours    = $force
            || ($known_type > 0 && (int) ($computer->fields['computertypes_id'] ?? 0) === $known_type)
            || ($state > 0 && $current === $state)
            || self::isUnclaimed($computer, (int) $agent->getID());
        if (!$ours) {
            return false;
        }
        $type  = self::getTypeId(true);
        $input = [];
        if ($type > 0 && (int) ($computer->fields['computertypes_id'] ?? 0) !== $type) {
            $input['computertypes_id'] = $type;
        }
        if ($state > 0 && $current !== $state) {
            $input['states_id'] = $state;
        }
        $comment = self::withMention((string) ($computer->fields['comment'] ?? ''));
        if ($comment !== null) {
            $input['comment'] = $comment;
        }
        if ($input === []) {
            return false;
        }
        if (!$computer->update(['id' => (int) $computer->getID()] + $input)) {
            PluginPrintgestionLogger::warning('sonde', sprintf('Ordinateur #%d de la sonde #%d non marqué « PC sonde ».', (int) $computer->getID(), (int) $agent->getID()));
            return false;
        }
        return true;
    }

    /** Les sondes connues : agents utilisés par Print Gestion, portés par un ordinateur. id => ligne de glpi_agents. */
    public static function getProbeAgents(): array {
        global $DB;

        $ids = self::getUsedAgentIds();
        if ($ids === []) {
            return [];
        }
        $agents = [];
        foreach ($DB->request(['FROM' => Agent::getTable(), 'WHERE' => ['id' => $ids, 'itemtype' => Computer::class]]) as $row) {
            if ((int) $row['items_id'] > 0) {
                $agents[(int) $row['id']] = $row;
            }
        }
        return $agents;
    }

    /**
     * Marque tous les PC sondes qui ne le sont pas encore (tâche automatique des raccordements, toutes les 10 minutes ;
     * plus à l'affichage de la liste des sondes depuis 1.0.4). Une erreur sur une sonde n'arrête pas les autres.
     *
     * @return int fiches modifiées
     */
    public static function markAll(?int $state = null): int {
        global $DB;

        if (!self::isEnabled()) {
            return 0;
        }
        $agents = self::getProbeAgents();
        if ($agents === []) {
            return 0;
        }
        // PC déjà en règle (type, statut, mention) lus en une requête : ce passage revient toutes les 10 minutes ; il
        // relisait chaque agent et chaque ordinateur (3 requêtes par sonde).
        $state    = $state ?? PluginPrintgestionAgentsetting::getProbeStateId();
        $type     = self::getTypeId();
        $in_order = [];
        if ($type > 0) {
            foreach ($DB->request([
                'SELECT' => ['id', 'computertypes_id', 'states_id', 'comment', 'is_deleted'],
                'FROM'   => Computer::getTable(),
                'WHERE'  => ['id' => array_values(array_unique(array_map(static fn(array $row) => (int) $row['items_id'], $agents)))],
            ]) as $computer) {
                if (!empty($computer['is_deleted'])
                    || ((int) $computer['computertypes_id'] === $type
                        && ($state <= 0 || (int) $computer['states_id'] === $state)
                        && self::withMention((string) ($computer['comment'] ?? '')) === null)) {
                    $in_order[(int) $computer['id']] = true;
                }
            }
        }
        $done  = 0;
        $agent = new Agent();
        foreach ($agents as $agents_id => $row) {
            if (isset($in_order[(int) $row['items_id']])) {
                continue;
            }
            try {
                if ($agent->getFromDB($agents_id) && self::mark($agent, false, true, $state)) {
                    $done++;
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('sonde', sprintf('Sonde #%d : marquage du PC interrompu.', $agents_id), $e);
            }
        }
        return $done;
    }

    /**
     * Le statut donné aux PC sondes vient de changer : ceux qui portaient l'ancien passent au nouveau, puis les
     * autres PC sondes sont marqués. Un PC d'un autre statut n'est pas touché.
     *
     * @return int fiches modifiées
     */
    public static function applyStateChange(int $old, int $new): int {
        if (!self::isEnabled()) {
            return 0;
        }
        $done = 0;
        if ($new > 0 && $old > 0 && $old !== $new) {
            $computer = new Computer();
            foreach (self::getProbeAgents() as $row) {
                if ($computer->getFromDB((int) $row['items_id']) && (int) $computer->fields['states_id'] === $old
                    && $computer->update(['id' => (int) $computer->getID(), 'states_id' => $new])) {
                    $done++;
                }
            }
        }
        return $done + self::markAll($new);
    }

    /** Nombre de PC sondes du type « Sonde imprimantes », et nombre de sondes : [marqués, total]. */
    public static function countMarked(): array {
        global $DB;

        $probes = self::getProbeAgents();
        $type   = self::getTypeId();
        $marked = 0;
        $ids    = array_values(array_unique(array_map(static fn(array $row): int => (int) $row['items_id'], $probes)));
        if ($type > 0 && !empty($ids)) {
            $marked = countElementsInTable(Computer::getTable(), ['id' => $ids, 'computertypes_id' => $type, 'is_deleted' => 0]);
        }
        return [$marked, count($probes)];
    }

    /** Ce PC est-il une sonde marquée (type « Sonde imprimantes » et agent sonde) ? Seul cas où son inventaire est allégé. */
    public static function isReducedDevice(string $deviceid): bool {
        global $DB;

        $type = self::getTypeId();
        if ($deviceid === '' || $type <= 0) {
            return false;
        }
        foreach ($DB->request(['FROM' => Agent::getTable(), 'WHERE' => ['deviceid' => $deviceid], 'LIMIT' => 1]) as $agent) {
            if (!self::isProbeAgent($agent)) {
                return false;
            }
            foreach ($DB->request(['SELECT' => ['computertypes_id'], 'FROM' => Computer::getTable(), 'WHERE' => ['id' => (int) $agent['items_id']]]) as $computer) {
                return (int) $computer['computertypes_id'] === $type;
            }
        }
        return false;
    }

    /**
     * Hook pre_inventory : l'inventaire du PC d'une sonde marquée perd ses rubriques inutiles avant l'import. Elles
     * sont vidées, pas retirées : GLPI retire alors de la fiche ce qu'un inventaire précédent y avait mis.
     *
     * Ne touche à rien d'autre — ni les inventaires réseau (imprimantes), ni un ordinateur qui n'est pas une sonde
     * marquée. Ne lève jamais d'exception : GLPI refuserait l'inventaire.
     */
    public static function filterInventory($data) {
        try {
            if (!is_object($data) || !isset($data->content) || !is_object($data->content) || !self::isEnabled()) {
                return $data;
            }
            if ((string) ($data->itemtype ?? 'Computer') !== 'Computer' || (string) ($data->action ?? 'inventory') !== 'inventory') {
                return $data;
            }
            if (!self::isReducedDevice((string) ($data->deviceid ?? ''))) {
                return $data;
            }
            foreach (self::DROPPED as $section) {
                if (property_exists($data->content, $section)) {
                    $data->content->{$section} = [];
                }
            }
        } catch (Throwable $e) {
            try {
                PluginPrintgestionLogger::error('sonde', 'Inventaire d\'un PC sonde non allégé : importé tel quel.', $e);
            } catch (Throwable $ignored) {
                // Le journal lui-même est en panne : l'inventaire passe quand même.
            }
        }
        return $data;
    }

    /**
     * Hook pre_item_form : bandeau en tête de la fiche d'un ordinateur qui porte une sonde. Dit ce qu'est ce PC, si
     * son inventaire est allégé, et mène à la sonde.
     */
    public static function showComputerBanner($params): void {
        try {
            $item = is_array($params) ? ($params['item'] ?? null) : null;
            if (!$item instanceof Computer || $item->isNewItem() || !self::isEnabled()
                || !Session::haveRight('plugin_printgestion_deploiement', READ)) {
                return;
            }
            $agent = self::findAgentOfComputer((int) $item->getID());
            if ($agent === null) {
                return;
            }
            $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
            $type   = self::getTypeId();
            $marked = $type > 0 && (int) ($item->fields['computertypes_id'] ?? 0) === $type;
            $text   = $marked
                ? __('Ce PC relève les imprimantes du client en SNMP. Inventaire allégé : matériel, système et réseau, sans les logiciels.', 'printgestion')
                : sprintf(__('Ce PC porte une sonde, mais n\'est pas du type « %s » : il est traité comme un ordinateur inventorié, inventaire complet.', 'printgestion'), self::TYPE_NAME);
            echo "<div class='w-100 px-3 pt-3'><div class='alert " . ($marked ? 'alert-info' : 'alert-warning') . " d-flex align-items-center gap-3 mb-0'>"
                . "<i class='ti ti-printer fs-2'></i><div class='flex-fill'><strong>" . $esc(__('PC sonde Print Gestion', 'printgestion')) . "</strong> — " . $esc($text) . "</div>"
                . "<a class='btn btn-sm btn-outline-primary flex-shrink-0' href='" . $esc(PluginPrintgestionAgentsetting::getPageURL((int) $agent['id'])) . "'><i class='ti ti-robot me-1'></i>"
                . $esc(__('Ouvrir la sonde', 'printgestion')) . "</a></div></div>";
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('sonde', 'Bandeau « PC sonde » non affiché sur la fiche de l\'ordinateur.', $e);
        }
    }
}
