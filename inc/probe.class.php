<?php
/**
 * PluginPrintgestionProbe — le PC d'une sonde : le reconnaître, le marquer, alléger son inventaire.
 *
 * Une sonde est un GLPI Agent posé sur un PC du client pour relever ses imprimantes en SNMP. GLPI inventorie ce PC
 * comme n'importe quel ordinateur : rien ne le distinguait d'un poste inventorié pour lui-même, et son inventaire
 * remplissait le parc de logiciels dont personne ne se sert.
 *
 * Trois gestes, tous automatiques :
 *  - le PC reçoit le statut « PC sonde » choisi par l'administrateur (visible et filtrable dans la liste des
 *    ordinateurs) et une mention en tête de ses commentaires ;
 *  - sa fiche d'ordinateur l'annonce par un bandeau, avec le lien vers la sonde ;
 *  - son inventaire est allégé à la réception : matériel, système et réseau sont gardés (ce qui sert à le
 *    reconnaître et à s'y connecter), les logiciels, comptes et processus sont écartés avant l'import.
 *
 * Un PC n'est jamais marqué d'office s'il porte déjà un statut que quelqu'un lui a donné : un poste inventorié pour
 * lui-même, qui héberge aussi une sonde, garde son statut et son inventaire complet. L'allègement ne vaut que pour
 * un PC qui porte le statut « PC sonde » ET dont l'agent est bien une sonde.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbe {

    /** Statut proposé d'un clic (page « Installeur GLPI Agent ») pour reconnaître les PC sondes dans le parc. */
    const STATE_NAME = 'Sonde imprimantes';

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

    public static function isEnabled(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('deploiement');
    }

    /**
     * Cet agent est-il une sonde ? Porté par un ordinateur, et chargé du réseau : découverte et inventaire réseau
     * activés (ce que fait un raccordement), ou déjà raccordé une fois.
     */
    public static function isProbeAgent(array $agent): bool {
        if ((string) ($agent['itemtype'] ?? '') !== Computer::class || (int) ($agent['items_id'] ?? 0) <= 0) {
            return false;
        }
        if ((int) ($agent['use_module_network_discovery'] ?? 0) === 1 && (int) ($agent['use_module_network_inventory'] ?? 0) === 1) {
            return true;
        }
        return countElementsInTable(PluginPrintgestionRaccordement::getTable(), ['agents_id' => (int) ($agent['id'] ?? 0)]) > 0;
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
     * Le statut de ce PC peut-il être remplacé d'office ? Oui s'il n'en a pas. Oui aussi s'il porte le statut que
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
     * Marque le PC d'une sonde : statut « PC sonde » (s'il est libre, ou $force : bouton de la fiche) et mention en
     * commentaire. $known : l'appelant sait que c'est une sonde (raccordement en cours de création).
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
        $input   = [];
        $current = (int) ($computer->fields['states_id'] ?? 0);
        if ($state > 0 && $current !== $state && ($force || self::isUnclaimed($computer, (int) $agent->getID()))) {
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

    /** Les sondes connues : agents chargés du réseau, et agents déjà raccordés. id => ligne de glpi_agents. */
    public static function getProbeAgents(): array {
        global $DB;

        $agents = [];
        foreach ($DB->request([
            'FROM'  => Agent::getTable(),
            'WHERE' => ['itemtype' => Computer::class, 'use_module_network_discovery' => 1, 'use_module_network_inventory' => 1],
        ]) as $row) {
            $agents[(int) $row['id']] = $row;
        }
        $ids = [];
        foreach ($DB->request([
            'SELECT'   => ['agents_id'],
            'DISTINCT' => true,
            'FROM'     => PluginPrintgestionRaccordement::getTable(),
        ]) as $row) {
            if ((int) $row['agents_id'] > 0 && !isset($agents[(int) $row['agents_id']])) {
                $ids[] = (int) $row['agents_id'];
            }
        }
        if (!empty($ids)) {
            foreach ($DB->request(['FROM' => Agent::getTable(), 'WHERE' => ['id' => $ids, 'itemtype' => Computer::class]]) as $row) {
                $agents[(int) $row['id']] = $row;
            }
        }
        return $agents;
    }

    /**
     * Marque tous les PC sondes qui ne le sont pas encore (tâche automatique, écrans des sondes). Une erreur sur une
     * sonde n'arrête pas les autres.
     *
     * @return int fiches modifiées
     */
    public static function markAll(?int $state = null): int {
        if (!self::isEnabled()) {
            return 0;
        }
        $done  = 0;
        $agent = new Agent();
        foreach (array_keys(self::getProbeAgents()) as $agents_id) {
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
     * Le statut « PC sonde » vient de changer : les PC sondes qui portaient l'ancien passent au nouveau, puis ceux
     * qui n'en avaient pas sont marqués. Un PC d'un autre statut n'est pas touché.
     *
     * @return int fiches modifiées
     */
    public static function applyStateChange(int $old, int $new): int {
        if (!self::isEnabled() || $new <= 0) {
            return 0;
        }
        $done = 0;
        if ($old > 0 && $old !== $new) {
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

    /**
     * Statut dédié « Sonde imprimantes » : créé à la racine s'il n'existe pas, choisi comme statut des PC sondes,
     * puis posé sur eux. Un clic de l'administrateur (page « Installeur GLPI Agent »).
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function createState(): array {
        global $DB;

        $id = 0;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => State::getTable(), 'WHERE' => ['name' => self::STATE_NAME], 'ORDER' => ['id'], 'LIMIT' => 1]) as $row) {
            $id = (int) $row['id'];
        }
        if ($id === 0) {
            $state = new State();
            $id    = (int) $state->add([
                'name'                => self::STATE_NAME,
                'entities_id'         => 0,
                'is_recursive'        => 1,
                'is_visible_computer' => 1,
                'comment'             => __('PC qui relève les imprimantes d\'un client pour Print Gestion. Posé automatiquement sur le PC de chaque sonde.', 'printgestion'),
            ]);
        }
        if ($id <= 0) {
            return ['ok' => false, 'message' => sprintf(__('Statut « %s » non créé.', 'printgestion'), self::STATE_NAME)];
        }
        $errors = PluginPrintgestionAgentsetting::saveProbeState(['agent_probe_states_id' => $id]);
        if (!empty($errors)) {
            return ['ok' => false, 'message' => implode(' ', $errors)];
        }
        return ['ok' => true, 'message' => sprintf(__('Statut « %s » choisi pour les PC sondes : ils le portent désormais, et le recevront d\'office.', 'printgestion'), self::STATE_NAME)];
    }

    /** Ce PC est-il une sonde marquée (statut « PC sonde » et agent sonde) ? Seul cas où son inventaire est allégé. */
    public static function isReducedDevice(string $deviceid): bool {
        global $DB;

        $state = PluginPrintgestionAgentsetting::getProbeStateId();
        if ($deviceid === '' || $state <= 0) {
            return false;
        }
        foreach ($DB->request(['FROM' => Agent::getTable(), 'WHERE' => ['deviceid' => $deviceid], 'LIMIT' => 1]) as $agent) {
            if (!self::isProbeAgent($agent)) {
                return false;
            }
            foreach ($DB->request(['SELECT' => ['states_id'], 'FROM' => Computer::getTable(), 'WHERE' => ['id' => (int) $agent['items_id']]]) as $computer) {
                return (int) $computer['states_id'] === $state;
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
            $state  = PluginPrintgestionAgentsetting::getProbeStateId();
            $marked = $state > 0 && (int) ($item->fields['states_id'] ?? 0) === $state;
            $text   = match (true) {
                $marked    => __('Ce PC relève les imprimantes du client en SNMP. Inventaire allégé : matériel, système et réseau, sans les logiciels.', 'printgestion'),
                $state > 0 => sprintf(__('Ce PC porte une sonde, mais pas le statut « %s » : il est traité comme un ordinateur inventorié, inventaire complet.', 'printgestion'), Dropdown::getDropdownName(State::getTable(), $state)),
                default    => __('Ce PC relève les imprimantes du client en SNMP.', 'printgestion'),
            };
            echo "<div class='w-100 px-3 pt-3'><div class='alert " . ($marked || $state === 0 ? 'alert-info' : 'alert-warning') . " d-flex align-items-center gap-3 mb-0'>"
                . "<i class='ti ti-printer fs-2'></i><div class='flex-fill'><strong>" . $esc(__('PC sonde Print Gestion', 'printgestion')) . "</strong> — " . $esc($text) . "</div>"
                . "<a class='btn btn-sm btn-outline-primary flex-shrink-0' href='" . $esc(PluginPrintgestionAgentsetting::getPageURL((int) $agent['id'])) . "'><i class='ti ti-robot me-1'></i>"
                . $esc(__('Ouvrir la sonde', 'printgestion')) . "</a></div></div>";
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('sonde', 'Bandeau « PC sonde » non affiché sur la fiche de l\'ordinateur.', $e);
        }
    }
}
