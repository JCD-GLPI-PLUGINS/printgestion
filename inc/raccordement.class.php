<?php
/**
 * PluginPrintgestionRaccordement — assistant de raccordement des imprimantes chez un client (module
 * Collecte SNMP / Déploiement Agent, phase 2). Étape par étape, sans passer à la suivante tant que la
 * précédente n'a pas réussi :
 * 1. sonde présente : contact récent, poste, découverte et inventaire réseau installés, statut demandé
 *    à l'agent par le mécanisme natif ;
 * 2. adresses des imprimantes déclarées, gardées en attente (rien n'est appliqué) ;
 * 3. configuration de collecte créée dans GLPI Inventory (PluginPrintgestionCollectsetup) ;
 * 4. découverte déclenchée, puis résultat vérifié adresse par adresse : trouvée, pas de réponse SNMP,
 *    dans une autre entité, sans niveaux ; « Découverte lancée » se termine d'elle-même quand plus rien n'attend
 *    la sonde (closeIfDone()).
 * Lecture : droit Déploiement ; actions : droit Déploiement en modification, dans les entités de
 * l'utilisateur. Journal horodaté de chaque étape, consultable ensuite. Rien n'est supprimé : un
 * raccordement abandonné garde ses adresses et son journal, les objets créés dans GLPI Inventory
 * restent en place. Lieu, commentaire et contrat des imprimantes : phase 3.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionRaccordement extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    const STATUS_OPEN       = 'open';
    const STATUS_CONFIGURED = 'configured';
    const STATUS_TRIGGERED  = 'triggered';
    const STATUS_CLOSED     = 'closed';
    const STATUS_ABANDONED  = 'abandoned';

    const IPS_TABLE  = 'glpi_plugin_printgestion_raccordementips';
    /** Après ce délai depuis le déclenchement, la vérification cesse de se relancer : état franc et quoi faire. */
    const VERIFY_LIMIT = 30 * MINUTE_TIMESTAMP;
    const LOGS_TABLE = 'glpi_plugin_printgestion_raccordementlogs';

    /** Adresses déclarées au plus par raccordement (un /22). */
    const MAX_IPS = 1024;

    /** Contact de moins d'une heure : la sonde vient de parler à GLPI. */
    const RECENT_CONTACT = 3600;

    /** Au-delà de ce nombre, les adresses sans aucune réponse sont regroupées sur une ligne. */
    const GROUP_NO_RESPONSE = 10;

    static function getTypeName($nb = 0) {
        return _n('Raccordement d\'imprimantes', 'Raccordements d\'imprimantes', $nb, 'printgestion');
    }

    /** Nombre d'étapes de l'assistant, et donc la borne de tout numéro d'étape reçu. */
    const STEPS = 5;

    /**
     * Étape ouverte par la page en cours de rendu.
     *
     * Elle est posée une fois par showWizard() et lue par les formulaires, qui la renvoient telle quelle pour que
     * l'enregistrement ramène là où l'on travaillait. La passer en paramètre à chaque méthode d'affichage aurait
     * fait huit signatures à changer pour une donnée qui ne vaut que le temps d'un rendu.
     */
    private static int $view = 0;

    public static function getPageURL(?int $id = null, ?int $entities_id = null, int $step = 0): string {
        $url  = PLUGIN_PRINTGESTION_WEBDIR . '/front/raccordement.php';
        $etat = $step >= 1 && $step <= self::STEPS ? '&step=' . $step : '';
        if ($id !== null) {
            return $url . '?id=' . $id . $etat;
        }
        return $entities_id !== null ? $url . '?entities_id=' . $entities_id : $url;
    }

    /** Liste native : la page du module (pagination, tri et recherche natifs y reviennent). */
    static function getSearchURL($full = true) {
        return ($full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR) . '/front/raccordement.php';
    }

    /** Fiche d'un raccordement : l'assistant (raccordement.php?id=N). */
    static function getFormURL($full = true) {
        return self::getSearchURL($full);
    }

    /** Liste native filtrée sur une entité, une sonde, ou les deux. */
    public static function getListURL(?int $entities_id = null, ?int $agents_id = null): string {
        $criteria = [];
        if ($entities_id !== null) {
            $criteria[] = ['field' => 80, 'searchtype' => 'equals', 'value' => $entities_id];
        }
        if ($agents_id !== null) {
            $criteria[] = ['field' => 3, 'searchtype' => 'equals', 'value' => $agents_id];
        }
        return self::getSearchURL() . '?' . http_build_query(['criteria' => $criteria, 'reset' => 'reset']);
    }

    /** Champ caché qui fait revenir l'enregistrement sur l'étape affichée. */
    public static function stepField(): string {
        return self::$view >= 1 ? Html::hidden('step', ['value' => self::$view]) : '';
    }

    public static function getStatusLabels(): array {
        return [
            self::STATUS_OPEN       => [__('En cours', 'printgestion'), 'bg-blue text-blue-fg'],
            self::STATUS_CONFIGURED => [__('Collecte configurée', 'printgestion'), 'bg-blue text-blue-fg'],
            self::STATUS_TRIGGERED  => [__('Découverte lancée', 'printgestion'), 'bg-orange text-orange-fg'],
            self::STATUS_CLOSED     => [__('Terminé', 'printgestion'), 'bg-green text-green-fg'],
            self::STATUS_ABANDONED  => [__('Abandonné', 'printgestion'), 'bg-secondary text-secondary-fg'],
        ];
    }

    /** Résultat d'une adresse : libellé, classe du badge. */
    public static function getResultLabels(): array {
        return [
            'found'             => [__('Trouvée', 'printgestion'), 'bg-green text-green-fg'],
            // Orange, pas rouge : l'imprimante répond, c'est sa fiche qui est rangée hors de portée de la plage — et
            // c'est souvent la fiche qui est au bon endroit (bandeau de showResults()).
            'wrong_entity'      => [__('Dans une autre entité', 'printgestion'), 'bg-orange text-orange-fg'],
            'no_levels'         => [__('Sans niveaux', 'printgestion'), 'bg-orange text-orange-fg'],
            'no_snmp'           => [__('Pas de réponse SNMP', 'printgestion'), 'bg-red text-red-fg'],
            'not_printer'       => [__('Pas une imprimante', 'printgestion'), 'bg-orange text-orange-fg'],
            'waiting_inventory' => [__('Trouvée, niveaux en attente', 'printgestion'), 'bg-blue text-blue-fg'],
            'waiting_discovery' => [__('En attente de la découverte', 'printgestion'), 'bg-secondary text-secondary-fg'],
            'pending'           => [__('Non vérifiée', 'printgestion'), 'bg-secondary text-secondary-fg'],
        ];
    }

    // ── Adresses et journal ───────────────────────────────────────────────────

    public function getIps(): array {
        global $DB;

        return iterator_to_array($DB->request([
            'FROM'  => self::IPS_TABLE,
            'WHERE' => ['plugin_printgestion_raccordements_id' => (int) $this->getID()],
            'ORDER' => ['ip_num'],
        ]), false);
    }

    /**
     * Adresses lues une fois par affichage : le rappel du haut et le tableau des résultats lisent les mêmes lignes.
     * Jamais pour une vérification ou un enregistrement, qui relisent la base (getIps()).
     */
    private array $ips_for_display = [];

    private function getIpsForDisplay(): array {
        // Par raccordement : le même objet peut être rechargé sur un autre (getFromDB()).
        return $this->ips_for_display[(int) $this->getID()] ??= $this->getIps();
    }

    /** Nombre d'adresses par résultat, compté par la base (une ligne par résultat, pas une par adresse). */
    public function getResultCounts(): array {
        global $DB;

        $counts = [];
        foreach ($DB->request([
            'SELECT'  => ['result', 'COUNT' => 'id AS n'],
            'FROM'    => self::IPS_TABLE,
            'WHERE'   => ['plugin_printgestion_raccordements_id' => (int) $this->getID()],
            'GROUPBY' => ['result'],
        ]) as $row) {
            $counts[(string) $row['result']] = (int) $row['n'];
        }
        ksort($counts);
        return $counts;
    }

    /** Résultats qui attendent encore la sonde : tant qu'il en reste un, la découverte n'est pas finie. */
    const WAITING_RESULTS = ['pending', 'waiting_discovery', 'waiting_inventory'];

    /** Encore quelque chose en attente, d'après les nombres par résultat (getResultCounts()). */
    public static function hasWaiting(array $counts): bool {
        foreach (self::WAITING_RESULTS as $result) {
            if (!empty($counts[$result])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Début de la fenêtre de vérification automatique (écran : VERIFY_LIMIT ; tâche automatique : une journée) : le
     * lancement de la découverte, ou la préparation du relevé des niveaux quand elle est plus récente. Un déplacement
     * de sonde prépare de nouveau le relevé, parfois des jours après le lancement : la fenêtre repart de là, sinon le
     * raccordement rouvert affichait « Vérification arrêtée » tout de suite et la tâche ne le revérifiait plus.
     * 0 si la découverte n'a jamais été lancée.
     */
    public static function getVerifyStart(array $fields): int {
        $start = 0;
        foreach (['date_triggered', 'date_inventory_prepared'] as $field) {
            if (!empty($fields[$field])) {
                $start = max($start, (int) strtotime((string) $fields[$field]));
            }
        }
        return $start;
    }

    /** « Trouvée : 2 · Sans niveaux : 1 », dans l'ordre des résultats. */
    public static function formatCounts(array $counts): string {
        $parts = [];
        foreach (self::getResultLabels() as $result => [$label]) {
            if (!empty($counts[$result])) {
                $parts[] = $label . ' : ' . (int) $counts[$result];
            }
        }
        return empty($parts) ? __('aucune adresse', 'printgestion') : implode(' · ', $parts);
    }

    public function addLog(int $step, string $level, string $message): void {
        global $DB;

        $DB->insert(self::LOGS_TABLE, [
            'plugin_printgestion_raccordements_id' => (int) $this->getID(),
            'date'                                 => Session::getCurrentTime(),
            'users_id'                             => (int) Session::getLoginUserID(),
            'step'                                 => $step,
            'level'                                => $level,
            'message'                              => $message,
        ]);
    }

    /** Adresses de l'étape 2, remplacées en bloc tant que la configuration n'est pas créée. */
    protected function replaceIps(array $ips): bool {
        global $DB;

        $DB->beginTransaction();
        try {
            $DB->delete(self::IPS_TABLE, ['plugin_printgestion_raccordements_id' => (int) $this->getID()]);
            foreach ($ips as $ip_num => $ip) {
                $DB->insert(self::IPS_TABLE, [
                    'plugin_printgestion_raccordements_id' => (int) $this->getID(),
                    'ip'                                   => $ip,
                    'ip_num'                               => (int) $ip_num,
                    'result'                               => 'pending',
                ]);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            \Glpi\Error\ErrorHandler::logCaughtException($e);
            return false;
        }
        return true;
    }

    private function countIps(): int {
        return countElementsInTable(self::IPS_TABLE, ['plugin_printgestion_raccordements_id' => (int) $this->getID()]);
    }

    /**
     * Étape la plus avancée que l'état des données permet d'ouvrir — au-delà, il n'y aurait rien à montrer.
     *
     * Sans adresse, la collecte n'a rien à configurer ; sans découverte lancée, il n'y a aucune imprimante à qui
     * appliquer un lieu.
     */
    public function getReachableStep(): int {
        if (!empty($this->fields['date_triggered'])) {
            return 5;
        }
        return $this->countIps() > 0 ? 4 : 2;
    }

    /** Étape ouverte quand la page n'en demande aucune : celle où il reste quelque chose à faire. */
    public function getCurrentStep(): int {
        if ($this->fields['status'] === self::STATUS_CLOSED) {
            // Terminé avec des imprimantes dans une autre entité : leur bandeau est à l'étape 4.
            return countElementsInTable(self::IPS_TABLE, [
                'plugin_printgestion_raccordements_id' => (int) $this->getID(),
                'result'                               => 'wrong_entity',
            ]) > 0 ? 4 : 5;
        }
        if (in_array($this->fields['status'], [self::STATUS_CONFIGURED, self::STATUS_TRIGGERED], true)
            || !empty($this->fields['date_configured'])) {
            return 4;
        }
        return $this->countIps() > 0 ? 3 : 2;
    }

    // ── Adresses saisies ──────────────────────────────────────────────────────

    /**
     * Adresses saisies à l'étape 2 : une par ligne, ou séparées par des virgules, points-virgules ou
     * espaces ; plage « 192.168.1.30-192.168.1.35 » ou « 192.168.1.30-35 » ; réseau « 192.168.1.0/24 »
     * (de /22 à /32, sans l'adresse du réseau ni celle de diffusion).
     *
     * @return array ['ips' => [numérique => texte], 'errors' => [message]]
     */
    public static function parseIps(string $text): array {
        $ips    = [];
        $errors = [];
        foreach (preg_split('/[\s,;]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $token, $matches)) {
                $base = self::toLong($matches[1]);
                $bits = (int) $matches[2];
                if ($base === null || $bits < 22 || $bits > 32) {
                    $errors[] = sprintf(__('« %s » : réseau refusé (de /22 à /32).', 'printgestion'), $token);
                    continue;
                }
                $mask          = $bits === 32 ? 0xFFFFFFFF : ((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
                $network       = $base & $mask;
                $broadcast     = $network | (~$mask & 0xFFFFFFFF);
                [$start, $end] = $bits >= 31 ? [$network, $broadcast] : [$network + 1, $broadcast - 1];
            } elseif (preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})-(\d{1,3}(?:\.\d{1,3}){3}|\d{1,3})$#', $token, $matches)) {
                $start = self::toLong($matches[1]);
                $end   = str_contains($matches[2], '.')
                    ? self::toLong($matches[2])
                    : self::toLong(substr($matches[1], 0, (int) strrpos($matches[1], '.') + 1) . $matches[2]);
                if ($start === null || $end === null || $start > $end) {
                    $errors[] = sprintf(__('« %s » : plage refusée (adresse incorrecte, ou début après la fin).', 'printgestion'), $token);
                    continue;
                }
            } else {
                $start = self::toLong($token);
                $end   = $start;
                if ($start === null) {
                    $errors[] = sprintf(__('« %s » : adresse IPv4 incorrecte.', 'printgestion'), $token);
                    continue;
                }
            }
            if ($end - $start + 1 + count($ips) > self::MAX_IPS) {
                $errors[] = sprintf(__('Plus de %d adresses : déclarez-les en plusieurs raccordements.', 'printgestion'), self::MAX_IPS);
                break;
            }
            for ($ip = $start; $ip <= $end; $ip++) {
                if (!self::isUsableAddress($ip)) {
                    $errors[] = sprintf(__('« %s » : adresse réservée (0.x, 127.x, multidiffusion ou diffusion).', 'printgestion'), long2ip($ip));
                    continue 2;
                }
                $ips[$ip] = long2ip($ip);
            }
        }
        ksort($ips);
        return ['ips' => $ips, 'errors' => array_values(array_unique($errors))];
    }

    private static function toLong(string $ip): ?int {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $long = ip2long($ip);
        return $long === false ? null : $long;
    }

    private static function isUsableAddress(int $ip): bool {
        $first = $ip >> 24;
        return $first !== 0 && $first !== 127 && $first < 224;
    }

    /**
     * Adresses qui se suivent, groupe par groupe : [[première, dernière], …], en numérique.
     *
     * Ce sont aussi les plages à balayer : jamais une seule plage du minimum au maximum, qui ferait interroger tout
     * ce qui se trouve entre deux réseaux éloignés.
     */
    public static function groupIps(array $longs): array {
        $longs = array_values(array_unique(array_map('intval', $longs)));
        sort($longs);
        $groups = [];
        foreach ($longs as $ip) {
            $last = count($groups) - 1;
            if ($last >= 0 && $ip === $groups[$last][1] + 1) {
                $groups[$last][1] = $ip;
            } else {
                $groups[] = [$ip, $ip];
            }
        }
        return $groups;
    }

    /** Adresses regroupées en plages contiguës : « 192.168.1.20–192.168.1.25, 192.168.1.40 ». */
    public static function summarizeIps(array $longs, string $dash = '–', string $glue = ', '): string {
        return implode($glue, array_map(
            static fn(array $group): string => $group[0] === $group[1]
                ? long2ip($group[0])
                : long2ip($group[0]) . $dash . long2ip($group[1]),
            self::groupIps($longs)
        ));
    }

    // ── Étape 1 : sonde ───────────────────────────────────────────────────────

    /** Prérequis de GLPI et de l'entité : sans eux, aucun raccordement ne peut aboutir. */
    public static function getBlockers(Entity $entity): array {
        // GLPI Inventory installé, activé, en version prise en charge, tâche automatique programmée.
        $blockers = PluginPrintgestionCollectsetup::getPrerequisites()['blocking'];
        if ((int) (new \Glpi\Inventory\Conf())->enabled_inventory !== 1) {
            $blockers[] = __('Inventaire désactivé dans GLPI (Administration → Inventaire → Activer l\'inventaire) : GLPI refuse tout ce que la sonde envoie.', 'printgestion');
        }
        $tag = trim((string) ($entity->fields['tag'] ?? ''));
        if ($tag === '') {
            $blockers[] = __('TAG de l\'entité vide : les imprimantes n\'arriveraient pas dans cette entité (onglet Informations avancées de l\'entité).', 'printgestion');
        } elseif (!PluginPrintgestionAgentdeploy::isValidTag($tag) || countElementsInTable(Entity::getTable(), ['tag' => $tag]) > 1) {
            $blockers[] = __('TAG de l\'entité inutilisable : caractères refusés, ou porté aussi par une autre entité.', 'printgestion');
        }
        if (PluginPrintgestionAgentdeploy::getTagRuleStatus()['active'] === null) {
            $blockers[] = __('Aucune règle d\'affectation par TAG active : les imprimantes découvertes arriveraient dans l\'entité par défaut (voir le bloc 1 de l\'onglet Déploiement Agent).', 'printgestion');
        }
        return $blockers;
    }

    /** Version d'un agent : texte simple, ou versions par module. */
    private static function getAgentVersion(array $agent): string {
        if (isset($agent['version_value'])) {
            return (string) $agent['version_value'];
        }
        $modules = importArrayFromDB((string) ($agent['version'] ?? ''));
        return is_array($modules) && !empty($modules) ? (string) reset($modules) : trim((string) ($agent['version'] ?? ''));
    }

    /**
     * Conditions d'une sonde. Bloquant : aucun contact récent, découverte ou inventaire réseau absent,
     * TAG différent de celui de l'entité. Avertissement : pas de contact dans l'heure, poste pas encore
     * inventorié.
     *
     * @return array ['blocking' => [], 'warnings' => [], 'contact' => none|recent|old|silent]
     */
    public static function checkAgent(Entity $entity, array $agent): array {
        $blocking  = [];
        $warnings  = [];
        $tag       = trim((string) ($entity->fields['tag'] ?? ''));
        $frequency = max(1, (int) (new \Glpi\Inventory\Conf())->inventory_frequency);
        $age       = empty($agent['last_contact']) ? null : time() - (int) strtotime((string) $agent['last_contact']);

        if ($age === null) {
            $contact    = 'none';
            $blocking[] = __('Aucun contact avec GLPI.', 'printgestion');
        } elseif ($age > 2 * $frequency * HOUR_TIMESTAMP) {
            $contact    = 'silent';
            $blocking[] = sprintf(__('Dernier contact trop ancien (%s) : la sonde ne parle plus à GLPI (poste éteint, service arrêté, réseau).', 'printgestion'), Html::convDateTime((string) $agent['last_contact']));
        } elseif ($age > self::RECENT_CONTACT) {
            $contact    = 'old';
            $warnings[] = sprintf(__('Pas de contact depuis %s : si l\'agent vient d\'être installé, attendez son premier contact ; sinon demandez son statut.', 'printgestion'), Html::convDateTime((string) $agent['last_contact']));
        } else {
            $contact = 'recent';
        }
        if ((int) ($agent['use_module_network_discovery'] ?? 0) !== 1 || (int) ($agent['use_module_network_inventory'] ?? 0) !== 1) {
            $blocking[] = __('Découverte ou inventaire réseau absent de l\'agent : réinstallez-le avec le paquet de l\'onglet Déploiement Agent (ADDLOCAL=feat_AGENT,feat_NETINV), puis attendez son contact.', 'printgestion');
        }
        $agent_tag = trim((string) ($agent['tag'] ?? ''));
        if (mb_strtolower($agent_tag) === mb_strtolower($tag)) {
            // Rien à dire.
        } elseif (PluginPrintgestionTagrename::getNewTag((int) ($entity->fields['id'] ?? 0), $agent_tag, (int) ($agent['id'] ?? 0)) !== null) {
            // TAG de l'entité, ou de cette sonde, changé dans GLPI : jusqu'à ce que le PC l'ait pris, l'ancien mène toujours ici.
            $warnings[] = $agent_tag === '' ? __('Le PC de la sonde n\'envoie aucun TAG : GLPI le reconnaît à l\'identifiant de son agent, et le range ici.', 'printgestion')
                : sprintf(__('TAG changé : la sonde envoie encore « %1$s » et recevra « %2$s » au prochain passage de son script.', 'printgestion'), $agent_tag, $tag);
        } else {
            $blocking[] = sprintf(__('TAG de l\'agent « %1$s » différent de celui de l\'entité « %2$s » : les imprimantes arriveraient ailleurs. Réinstallez avec le paquet de cette entité.', 'printgestion'), $agent_tag, $tag);
        }
        if (!is_a((string) ($agent['itemtype'] ?? ''), CommonDBTM::class, true) || (int) ($agent['items_id'] ?? 0) <= 0) {
            $warnings[] = __('Poste de la sonde pas encore inventorié : son premier inventaire suit l\'installation de quelques minutes.', 'printgestion');
        }
        return ['blocking' => $blocking, 'warnings' => $warnings, 'contact' => $contact];
    }

    /** Agent rattaché à l'entité, ou null. */
    private static function findEntityAgent(int $entities_id, int $agents_id): ?Agent {
        $agent = new Agent();
        if ($agents_id <= 0 || !$agent->getFromDB($agents_id) || (int) $agent->fields['entities_id'] !== $entities_id) {
            return null;
        }
        return $agent;
    }

    /** Conditions bloquantes de l'étape 1, revérifiées avant chaque écriture dans GLPI Inventory. */
    private function getAgentBlocking(Entity $entity): array {
        $agent = self::findEntityAgent((int) $entity->getID(), (int) $this->fields['agents_id']);
        if ($agent === null) {
            return [__('La sonde n\'est plus rattachée à cette entité.', 'printgestion')];
        }
        return array_merge(self::getBlockers($entity), self::checkAgent($entity, $agent->fields)['blocking']);
    }

    private static function getHostName(array $agent): string {
        $itemtype = (string) ($agent['itemtype'] ?? '');
        $items_id = (int) ($agent['items_id'] ?? 0);
        return is_a($itemtype, CommonDBTM::class, true) && $items_id > 0 ? (string) $itemtype::getFriendlyNameById($items_id) : '—';
    }

    /** Poste qui porte la sonde, en lien vers sa fiche (HTML échappé). */
    private static function getHostHtml(array $agent): string {
        $itemtype = (string) ($agent['itemtype'] ?? '');
        $items_id = (int) ($agent['items_id'] ?? 0);
        if (!is_a($itemtype, CommonDBTM::class, true) || $items_id <= 0) {
            return '—';
        }
        return "<a href='" . htmlspecialchars($itemtype::getFormURLWithID($items_id), ENT_QUOTES, 'UTF-8') . "'>"
            . htmlspecialchars((string) $itemtype::getFriendlyNameById($items_id), ENT_QUOTES, 'UTF-8') . "</a>";
    }

    // ── Actions ───────────────────────────────────────────────────────────────

    /**
     * Étape 1 : crée le raccordement avec une sonde qui remplit les conditions, ou reprend celui qui
     * est en cours avec cette sonde.
     *
     * @return array ['id' => int, 'messages' => [[niveau, message]]]
     */
    public static function start(Entity $entity, int $agents_id): array {
        global $DB;

        $entities_id = (int) $entity->getID();
        $errors      = self::getBlockers($entity);
        $check       = ['blocking' => [], 'warnings' => []];
        $agent       = self::findEntityAgent($entities_id, $agents_id);
        if ($agent === null) {
            $errors[] = __('Sonde introuvable dans cette entité.', 'printgestion');
        } else {
            $check  = self::checkAgent($entity, $agent->fields);
            $errors = array_merge($errors, $check['blocking']);
        }
        if (!empty($errors) || $agent === null) {
            return ['id' => 0, 'messages' => array_map(static fn(string $error): array => ['error', $error], $errors)];
        }

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'entities_id' => $entities_id,
                'agents_id'   => $agents_id,
                'status'      => [self::STATUS_OPEN, self::STATUS_CONFIGURED, self::STATUS_TRIGGERED],
            ],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        if (is_array($existing)) {
            return ['id' => (int) $existing['id'], 'messages' => [[
                'info',
                sprintf(__('Un raccordement est déjà en cours avec cette sonde (n° %d) : il est repris.', 'printgestion'), (int) $existing['id']),
            ]]];
        }

        $racc = new self();
        $id   = (int) $racc->add([
            'entities_id' => $entities_id,
            'agents_id'   => $agents_id,
            'status'      => self::STATUS_OPEN,
            'users_id'    => (int) Session::getLoginUserID(),
        ]);
        if ($id <= 0) {
            return ['id' => 0, 'messages' => [['error', __('Raccordement non créé (erreur de base de données).', 'printgestion')]]];
        }
        $message = sprintf(
            __('Étape 1 validée : sonde « %1$s » (poste %2$s, GLPI Agent %3$s), dernier contact %4$s, TAG %5$s, découverte et inventaire réseau installés.', 'printgestion'),
            $agent->fields['name'],
            self::getHostName($agent->fields),
            self::getAgentVersion($agent->fields) ?: '—',
            Html::convDateTime((string) $agent->fields['last_contact']),
            $agent->fields['tag']
        );
        $racc->addLog(1, 'success', $message);
        foreach ($check['warnings'] as $warning) {
            $racc->addLog(1, 'warning', $warning);
        }
        return ['id' => $id, 'messages' => [['success', $message]]];
    }

    /**
     * Action POST de l'assistant (droit en modification et accès à l'entité vérifiés par la page) ;
     * renvoie l'adresse de retour. Chaque action sur un raccordement est tracée dans son journal.
     */
    /**
     * Raccordement créé sans assistant, à partir des adresses saisies dans la fenêtre d'installation, sur le PC.
     *
     * Le but est qu'un technicien reparte sans rien avoir à faire dans GLPI. Ce qui est créé ici est exactement ce
     * que l'assistant crée : un raccordement visible dans son écran, avec son journal étape par étape, donc
     * vérifiable et corrigible. Rien de caché, rien d'irréversible.
     *
     * Sans communauté SNMP, on s'arrête après les adresses : la configuration de collecte demande des identifiants,
     * et en inventer serait pire que de laisser un clic à faire.
     *
     * Appelé depuis une page sans session (le compte rendu du fichier d'installation) : aucune vérification de droit
     * ici, c'est la clé de compte rendu qui a ouvert, et l'entité est celle pour laquelle le fichier a été fabriqué.
     *
     * @return array ['ok' => bool, 'id' => int, 'messages' => string[]]
     */
    /**
     * La sonde d'un PC, retrouvée par le nom de son ordinateur ; 0 si GLPI ne la connaît pas encore.
     *
     * Au moment où le fichier d'installation rend compte, il ne connaît rien d'autre de GLPI. La plus récemment
     * vue l'emporte si deux agents portent le même ordinateur.
     *
     * @param string $deviceid identifiant de l'agent du PC quand il est connu (script de sonde) : un agent qui en porte
     *                         un autre est celui d'un autre PC du même nom (deux sites d'un client), jamais retenu
     */
    public static function findAgentByComputer(int $entities_id, string $computer, string $deviceid = ''): int {
        global $DB;

        $nom = trim($computer);
        if ($nom === '') {
            return 0;
        }
        $deviceid = trim($deviceid);
        $same_pc  = $deviceid !== '' ? ['OR' => [['a.deviceid' => $deviceid], ['a.deviceid' => '']]] : [];
        foreach ($DB->request([
            'SELECT'     => ['a.id'],
            'FROM'       => Agent::getTable() . ' AS a',
            'INNER JOIN' => [Computer::getTable() . ' AS c' => ['ON' => ['a' => 'items_id', 'c' => 'id']]],
            'WHERE'      => [
                'a.entities_id' => $entities_id,
                'a.itemtype'    => Computer::class,
                'c.name'        => $nom,
                'c.is_deleted'  => 0,
            ] + $same_pc,
            'ORDER'      => ['a.last_contact DESC'],
            'LIMIT'      => 1,
        ]) as $row) {
            return (int) $row['id'];
        }
        // Windows donne aux fichiers d'installation le nom court du PC (COMPUTERNAME, 15 caractères au plus), l'agent
        // déclare son nom complet quand il est plus long. Nom de 15 caractères sans correspondance exacte : le seul
        // ordinateur de l'entité dont le nom commence ainsi, jamais un choix entre deux.
        if (mb_strlen($nom) === 15) {
            $agents = [];
            foreach ($DB->request([
                'SELECT'     => ['a.id', 'c.id AS computers_id'],
                'FROM'       => Agent::getTable() . ' AS a',
                'INNER JOIN' => [Computer::getTable() . ' AS c' => ['ON' => ['a' => 'items_id', 'c' => 'id']]],
                'WHERE'      => [
                    'a.entities_id' => $entities_id,
                    'a.itemtype'    => Computer::class,
                    'c.name'        => ['LIKE', addcslashes($nom, '\\%_') . '%'],
                    'c.is_deleted'  => 0,
                ] + $same_pc,
                'ORDER'      => ['a.last_contact DESC'],
            ]) as $row) {
                $agents[(int) $row['computers_id']] ??= (int) $row['id'];
            }
            if (count($agents) === 1) {
                return (int) reset($agents);
            }
        }
        return 0;
    }

    /** Mention portée dans les commentaires de l'ordinateur d'une sonde installée par le fichier d'installation. */
    const PROBE_COMMENT = 'AGENT D\'IMPRIMANTE';

    /**
     * Commentaires de l'ordinateur de la sonde : la mention PROBE_COMMENT en tête, le reste du texte conservé. Une
     * mention déjà là n'est pas répétée ; l'ancienne mention saisie à la main (« AGENT IMPRIMANTE ») est remplacée.
     */
    private static function markProbeComputer(int $agents_id): void {
        // Statut « PC sonde » et mention en commentaire : un seul endroit les pose (PluginPrintgestionProbe).
        $agent = new Agent();
        if ($agent->getFromDB($agents_id)) {
            PluginPrintgestionProbe::mark($agent, false, true);
        }
    }

    // ── Raccordement sans saisie (beta5) ──────────────────────────────────────

    /** Cartes à ne jamais balayer : commutateurs virtuels, tunnels, Bluetooth. */
    const VIRTUAL_PORT = '/vethernet|hyper-v|virtualbox|vmware|vmnet|docker|loopback|bluetooth|vpn|tunnel|wsl|npcap|tailscale|zerotier|wireguard|tap-/i';

    /** Communauté SNMP essayée quand rien n'a été saisi sur le PC : celle d'usine de presque toutes les imprimantes. */
    const AUTO_COMMUNITY = 'public';

    /** Délai pendant lequel la tâche attend que GLPI connaisse l'adresse du PC d'une sonde installée sans adresses. */
    const AUTO_WINDOW = 2 * DAY_TIMESTAMP;

    /** Raccordement sans saisie : réglage allumé (Configuration → Print Gestion → Collecte), GLPI Inventory présent. */
    public static function isAutoEnabled(): bool {
        return (int) (PluginPrintgestionConfig::getInstance()->fields['auto_raccordement'] ?? 1) === 1;
    }

    /** Ce que les fenêtres d'installation disent du champ des adresses laissé vide, selon le réglage du moment. */
    public static function emptyIpsHelp(): string {
        return self::isAutoEnabled()
            ? __('Laissé vide : le réseau de ce PC (254 adresses) est balayé automatiquement.', 'printgestion')
            : __('Laissé vide : rien n\'est créé dans GLPI, le raccordement restera à faire.', 'printgestion');
    }

    /** La même chose en deux mots, pour les invites des installeurs macOS et Linux : « vide : … ». */
    public static function emptyIpsShort(): string {
        return self::isAutoEnabled() ? __('le réseau de ce PC', 'printgestion') : __('aucune', 'printgestion');
    }

    /**
     * Réseau à balayer d'office pour un PC, d'après ses adresses connues : le /24 (254 adresses) de sa première adresse
     * IPv4 privée — jamais une adresse publique, ni une adresse automatique (169.254), ni une carte virtuelle si une
     * carte réelle existe. Sans base de données (testée seule).
     *
     * @param array $addresses [['ip' => '192.168.1.37', 'port' => 'Ethernet'], …], dans l'ordre des cartes
     * @return string « 192.168.1.0/24 », ou vide si aucune adresse ne convient
     */
    public static function pickSubnet(array $addresses): string {
        $real    = '';
        $virtual = '';
        foreach ($addresses as $address) {
            $ip = (string) ($address['ip'] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                continue;
            }
            [$a, $b] = array_map('intval', explode('.', $ip));
            $private = $a === 10 || ($a === 172 && $b >= 16 && $b <= 31) || ($a === 192 && $b === 168);
            if (!$private) {
                continue;
            }
            $subnet = substr($ip, 0, (int) strrpos($ip, '.')) . '.0/24';
            if (preg_match(self::VIRTUAL_PORT, (string) ($address['port'] ?? '')) === 1) {
                $virtual = $virtual !== '' ? $virtual : $subnet;
            } elseif ($real === '') {
                $real = $subnet;
            }
        }
        return $real !== '' ? $real : $virtual;
    }

    /** Adresses IPv4 de l'ordinateur d'une sonde, telles que son inventaire les a données à GLPI, avec leur carte. */
    public static function getProbeAddresses(int $agents_id): array {
        global $DB;

        $agent = new Agent();
        if (!$agent->getFromDB($agents_id) || $agent->fields['itemtype'] !== Computer::class) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['ip.name AS ip', 'np.name AS port'],
            'FROM'      => 'glpi_ipaddresses AS ip',
            'LEFT JOIN' => [
                'glpi_networknames AS nn' => ['ON' => ['ip' => 'items_id', 'nn' => 'id', ['AND' => ['ip.itemtype' => 'NetworkName']]]],
                'glpi_networkports AS np' => ['ON' => ['nn' => 'items_id', 'np' => 'id', ['AND' => ['nn.itemtype' => 'NetworkPort']]]],
            ],
            'WHERE'     => [
                'ip.mainitemtype' => Computer::class,
                'ip.mainitems_id' => (int) $agent->fields['items_id'],
                'ip.version'      => 4,
                'ip.is_deleted'   => 0,
            ],
            'ORDER'     => ['np.logical_number', 'ip.id'],
        ]) as $row) {
            $out[] = ['ip' => (string) $row['ip'], 'port' => (string) ($row['port'] ?? '')];
        }
        return $out;
    }

    /**
     * Raccordement sans saisie : aucune adresse n'a été saisie sur le PC, le réseau de ce PC est déclaré d'office et la
     * découverte lancée, exactement comme si le technicien avait saisi « 192.168.1.0/24 ». Rien n'est fait si la sonde
     * a déjà un raccordement (jamais de doublon, jamais de configuration écrasée).
     *
     * @return array|null null : pas encore possible (sonde inconnue de GLPI, ou ordinateur sans adresse IPv4 privée
     *                    connue — la tâche des raccordements réessaie) ; sinon le retour de createFromInstaller(),
     *                    plus 'ips' (le réseau retenu)
     */
    public static function createAutomatic(int $entities_id, string $computer, string $community = ''): ?array {
        global $DB;

        $agents_id = self::findAgentByComputer($entities_id, $computer);
        if ($agents_id === 0) {
            return null;
        }
        $existing = $DB->request(['SELECT' => ['id'], 'FROM' => self::getTable(), 'WHERE' => ['agents_id' => $agents_id], 'ORDER' => ['id DESC'], 'LIMIT' => 1])->current();
        if (is_array($existing)) {
            return [
                'ok'        => false,
                'id'        => (int) $existing['id'],
                'messages'  => [sprintf('Sonde déjà raccordée (raccordement n° %d) : rien n\'est créé d\'office.', (int) $existing['id'])],
                'triggered' => false,
                'ips'       => '',
            ];
        }
        $subnet = self::pickSubnet(self::getProbeAddresses($agents_id));
        if ($subnet === '') {
            return null;
        }
        $result = self::createFromInstaller($entities_id, $computer, $subnet, $community !== '' ? $community : self::AUTO_COMMUNITY);
        $result += ['triggered' => false];
        $result['ips'] = $subnet;
        $racc = new self();
        if ((int) $result['id'] > 0 && $racc->getFromDB((int) $result['id'])) {
            $racc->addLog(2, 'info', sprintf(
                __('Raccordement sans saisie : aucune adresse n\'a été saisie sur le PC, son réseau (%1$s) a été déclaré d\'office%2$s. Réglage : Configuration → Print Gestion → Collecte.', 'printgestion'),
                $subnet,
                $community === '' ? sprintf(__(', communauté SNMP « %s »', 'printgestion'), self::AUTO_COMMUNITY) : ''
            ));
        }
        return $result;
    }

    /**
     * Rattrapage, par la tâche des raccordements : les sondes installées sans adresses que GLPI ne connaissait pas
     * encore au moment du compte rendu (l'agent ne s'enregistre qu'à son premier contact, son adresse n'arrive qu'avec
     * son inventaire). Chaque compte rendu en attente est repris une seule fois, pendant AUTO_WINDOW.
     *
     * @return int raccordements créés
     */
    public static function createPendingAutomatic(): int {
        if (!self::isAutoEnabled()) {
            return 0;
        }
        $created = 0;
        foreach (PluginPrintgestionAgentreport::index() as $report) {
            if (empty($report['auto']) || !empty($report['removed']) || (int) $report['at'] < time() - self::AUTO_WINDOW) {
                continue;
            }
            $entities_id = (int) $report['entities_id'];
            $computer    = (string) $report['pc'];
            $agents_id   = self::findAgentByComputer($entities_id, $computer);
            if ($agents_id === 0) {
                continue;
            }
            // Les modules de la sonde d'abord, comme au compte rendu : sans eux, aucune tâche réseau ne lui est envoyée.
            PluginPrintgestionCollectsetup::applyPrinterProbeProfile($agents_id);
            $auto = self::createAutomatic($entities_id, $computer);
            if ($auto === null) {
                continue;
            }
            // Le compte rendu n'attend plus : il porte le réseau retenu et le raccordement créé (0 : refusé, à voir
            // dans l'assistant), et la tâche ne le reprend pas.
            PluginPrintgestionAgentreport::record($entities_id, $computer, (string) ($report['platform'] ?? ''), !empty($report['scheduled']), false, (string) $auto['ips'], (int) $auto['id'], false);
            PluginPrintgestionLogger::info('raccordement', sprintf(
                'Sonde %1$s (entité %2$d) : raccordement sans saisie sur %3$s — %4$s',
                $computer,
                $entities_id,
                (string) $auto['ips'] !== '' ? (string) $auto['ips'] : 'aucun réseau',
                implode(' ', $auto['messages'])
            ));
            if ((int) $auto['id'] > 0 && (string) $auto['ips'] !== '') {
                $created++;
            }
        }
        return $created;
    }

    public static function createFromInstaller(int $entities_id, string $computer, string $ips_text, string $community): array {
        global $DB;

        $entity = new Entity();
        if (!$entity->getFromDB($entities_id)) {
            return ['ok' => false, 'id' => 0, 'messages' => ['Entité introuvable.']];
        }
        $nom = trim($computer);
        if ($nom === '') {
            return ['ok' => false, 'id' => 0, 'messages' => ['Nom du PC absent : sonde introuvable.']];
        }

        $agents_id = self::findAgentByComputer($entities_id, $nom);
        if ($agents_id === 0) {
            return ['ok' => false, 'id' => 0, 'messages' => [sprintf('Aucune sonde nommée « %s » dans cette entité : le raccordement reste à créer à la main.', $nom)]];
        }
        self::markProbeComputer($agents_id);

        $parsed = self::parseIps($ips_text);
        if (!empty($parsed['errors']) || empty($parsed['ips'])) {
            return ['ok' => false, 'id' => 0, 'messages' => array_merge(
                ['Adresses refusées, rien n\'a été créé :'],
                $parsed['errors'] ?: ['aucune adresse lisible.']
            )];
        }

        $start = self::start($entity, $agents_id);
        if ($start['id'] === 0) {
            return ['ok' => false, 'id' => 0, 'messages' => array_map(static fn(array $m): string => $m[1], $start['messages'])];
        }
        $racc = new self();
        if (!$racc->getFromDB($start['id'])) {
            return ['ok' => false, 'id' => 0, 'messages' => ['Raccordement créé mais introuvable.']];
        }
        $messages = array_map(static fn(array $m): string => $m[1], $start['messages']);
        $racc->addLog(1, 'info', __('Étape 1 remplie par le fichier d\'installation, sur le PC.', 'printgestion'));

        // Réinstallation sur un PC qui a déjà un raccordement : start() l'a repris, et l'assistant fige les
        // adresses dès que la configuration de collecte existe. Les réécrire d'ici laisserait la plage IP de GLPI
        // Inventory en désaccord avec ce que le raccordement affiche.
        if ((string) $racc->fields['status'] !== self::STATUS_OPEN) {
            $connues = array_map(static fn(array $row): int => (int) $row['ip_num'], $racc->getIps());
            $voulues = array_map('intval', array_keys($parsed['ips']));
            sort($connues);
            sort($voulues);
            if ($connues !== $voulues) {
                $refus = sprintf(
                    __('Raccordement n° %d déjà configuré avec d\'autres adresses : celles saisies sur le PC sont ignorées, rien n\'est écrasé. À corriger dans l\'assistant.', 'printgestion'),
                    (int) $racc->getID()
                );
                $racc->addLog(2, 'warning', $refus);
                return ['ok' => false, 'id' => (int) $racc->getID(), 'messages' => array_merge($messages, [$refus]), 'triggered' => false];
            }
            // Mêmes adresses : rien à réécrire, et relancer la découverte est justement ce qu'on attend.
            $reprise = sprintf(
                __('Réinstallation sur le même PC, mêmes adresses : la découverte est relancée sur le raccordement n° %d.', 'printgestion'),
                (int) $racc->getID()
            );
            $racc->addLog(4, 'info', $reprise);
            return $racc->launchFromInstaller(array_merge($messages, [$reprise]));
        }

        if (!$racc->replaceIps($parsed['ips'])) {
            $racc->addLog(2, 'error', __('Adresses non enregistrées (erreur de base de données).', 'printgestion'));
            return ['ok' => false, 'id' => (int) $racc->getID(), 'messages' => array_merge($messages, ['Adresses non enregistrées.'])];
        }
        $resume = sprintf(
            _n('%1$d adresse déclarée depuis le PC (%2$s).', '%1$d adresses déclarées depuis le PC (%2$s).', count($parsed['ips']), 'printgestion'),
            count($parsed['ips']),
            self::summarizeIps(array_keys($parsed['ips']))
        );
        $racc->addLog(2, 'success', $resume);
        $messages[] = $resume;

        if ($community === '') {
            $attente = __('Communauté SNMP non saisie : la configuration de collecte reste à créer dans l\'assistant.', 'printgestion');
            $racc->addLog(3, 'info', $attente);
            return ['ok' => true, 'id' => (int) $racc->getID(), 'messages' => array_merge($messages, [$attente])];
        }

        // Configuration de collecte : la même que celle de l'étape 3 de l'assistant, avec les identifiants SNMP
        // saisis sur le PC (réutilisés s'ils existent déjà dans GLPI, créés sinon).
        $plan = PluginPrintgestionCollectsetup::plan($racc, [
            'credential_mode'  => 'new',
            // Les deux versions : l'imprimante d'un client n'expose parfois que SNMPv1, et personne n'est devant
            // GLPI pour s'en apercevoir — le technicien, lui, est déjà reparti.
            'snmpversion'      => 'both',
            'community'        => $community,
            'credential_name'  => sprintf(__('SNMP v2c « %s »', 'printgestion'), $community),
        ]);
        if (!empty($plan['errors'])) {
            foreach ($plan['errors'] as $error) {
                $racc->addLog(3, 'error', $error);
            }
            $racc->addLog(3, 'error', __('Configuration refusée : les adresses sont enregistrées, la collecte reste à créer dans l\'assistant.', 'printgestion'));
            return ['ok' => true, 'id' => (int) $racc->getID(), 'messages' => array_merge($messages, $plan['errors'])];
        }
        $result = PluginPrintgestionCollectsetup::apply($racc, $plan);
        foreach (array_merge($plan['notes'], array_map(static fn(array $e): string => $e[1], $result['events'])) as $note) {
            $messages[] = $note;
        }
        foreach ($result['events'] as [$level, $message]) {
            $racc->addLog(3, $level, $message);
        }
        if (!$result['ok']) {
            return ['ok' => false, 'id' => (int) $racc->getID(), 'messages' => $messages, 'triggered' => false];
        }
        $racc->addLog(3, 'success', __('Étape 3 validée : configuration de collecte créée depuis le fichier d\'installation.', 'printgestion'));

        return $racc->launchFromInstaller($messages);
    }

    /**
     * Lance la découverte au nom du fichier d'installation, et rend le résultat au format de createFromInstaller().
     *
     * C'est le geste qui manquait : sans lui le raccordement restait « configuré » et personne ne scannait — il
     * fallait rouvrir l'assistant pour un clic, alors que le technicien était déjà reparti. Le drapeau `triggered`
     * décide ensuite si le serveur demande au PC de réveiller son agent.
     *
     * @return array ['ok' => bool, 'id' => int, 'messages' => string[], 'triggered' => bool]
     */
    private function launchFromInstaller(array $messages): array {
        // apply() vient d'écrire les tâches créées dans le raccordement : on relit avant de les lire.
        if (!$this->getFromDB((int) $this->getID())) {
            return ['ok' => false, 'id' => (int) $this->getID(), 'messages' => $messages, 'triggered' => false];
        }
        $lancement = PluginPrintgestionCollectsetup::trigger($this);
        foreach ($lancement['events'] as [$level, $message]) {
            $this->addLog(4, $level, $message);
            $messages[] = $message;
        }
        if ($lancement['ok']) {
            $this->addLog(4, 'success', __('Étape 4 validée : découverte lancée depuis le fichier d\'installation.', 'printgestion'));
        }
        return ['ok' => $lancement['ok'], 'id' => (int) $this->getID(), 'messages' => $messages, 'triggered' => $lancement['ok']];
    }

    /** Description de la tâche automatique, dans l'écran des actions automatiques de GLPI. */
    public static function cronInfo($name) {
        return ['description' => __('Print Gestion : fait avancer les raccordements lancés (découverte terminée → relevé des niveaux)', 'printgestion')];
    }

    /**
     * Tâche automatique : reprend chaque raccordement lancé et fait le point, comme le ferait un technicien qui
     * ouvre son écran.
     *
     * C'est le chaînon qui manquait. Préparer le relevé des niveaux après la découverte n'arrivait que si
     * quelqu'un regardait : l'écran du raccordement, ou la fenêtre d'installation pendant ses quatre minutes de
     * surveillance. Une découverte un peu longue sur un /24, un technicien déjà reparti, et le raccordement
     * restait figé sur « en attente » avec tout de prêt.
     *
     * Bornes : seulement les raccordements **lancés**, et pendant **vingt-quatre heures** après le lancement —
     * pas les trente minutes de l'écran. Une sonde appelle GLPI au moins une fois par jour : la découverte d'un
     * /24 peut donc aboutir bien après que l'écran a cessé de vérifier. Au-delà d'une journée, c'est une affaire
     * d'humain : le raccordement s'abandonne ou se relance à la main. Exception : un raccordement terminé qui attend
     * encore des niveaux (cible directe posée après coup) est revu une fois par heure, jusqu'au relevé.
     * Elle confirme aussi une version de GLPI Inventory plus récente que la validée, au premier relevé fait sous elle.
     */
    public static function cronPrintgestionRaccordements($task = null) {
        global $DB;

        // PC des sondes : statut « PC sonde » et mention posés d'office, avec ou sans GLPI Inventory.
        try {
            $marques = PluginPrintgestionProbe::markAll();
            if ($marques > 0 && $task instanceof CronTask) {
                $task->log(sprintf('PC de sonde marqués d\'office : %d.', $marques));
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('sonde', 'Marquage des PC de sonde interrompu, repris au prochain passage.', $e);
        }
        // 1.0.2 : règle d'import des sondes reposée si elle manque ; refus répétés de cette règle retirés.
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            try {
                $filtre = PluginPrintgestionProbefilter::maintain();
                if ($task instanceof CronTask && ($filtre['created'] > 0 || $filtre['cleaned'] > 0)) {
                    $task->log(implode(' ; ', array_filter([
                        $filtre['created'] > 0 ? 'Règle d\'import des sondes reposée' : '',
                        $filtre['cleaned'] > 0 ? sprintf('Refus répétés des sondes retirés : %d', $filtre['cleaned']) : '',
                    ])) . '.');
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('sonde', 'Règle d\'import des sondes : entretien interrompu, repris au prochain passage.', $e);
            }
            // 1.0.3 : ce que le PC d'une sonde ne peut pas dire (sans nouvelles, installeur sans compte rendu, relevé
            // jamais reçu), constaté ici ; historique ancien des erreurs retiré.
            try {
                $veille = PluginPrintgestionProbeevent::watch();
                if ($task instanceof CronTask && $veille['opened'] > 0) {
                    $task->log(sprintf('Erreurs de sondes constatées par GLPI : %d.', $veille['opened']));
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('probeevent', 'Surveillance des sondes interrompue, reprise au prochain passage.', $e);
            }
            // Sondes en erreur depuis plus du délai réglé : alerte et mail (si allumé), le jour même.
            try {
                $prevenues = PluginPrintgestionAgentalert::refreshProbeErrors();
                if ($task instanceof CronTask && ($prevenues['opened'] + $prevenues['closed'] + $prevenues['notified']) > 0) {
                    $task->log(sprintf('Sondes en erreur : %1$d alerte(s) ouverte(s), %2$d fermée(s), %3$d notifiée(s).', $prevenues['opened'], $prevenues['closed'], $prevenues['notified']));
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('agentalert', 'Alertes des sondes en erreur non mises à jour, reprises au prochain passage.', $e);
            }
            // Commandes à distance jamais reçues par le PC ou restées sans résultat : refermées ; anciennes effacées.
            try {
                if (PluginPrintgestionSchema::ensureLate()) {
                    PluginPrintgestionProbecommand::expire();
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('probecommand', 'Commandes à distance : entretien interrompu, repris au prochain passage.', $e);
            }
            // 1.0.3 : règles des imprimantes exclues (« Ne plus remonter ») reposées si elles manquent, refus élagués.
            try {
                $exclusions = PluginPrintgestionPrinterexclusion::maintain();
                if ($task instanceof CronTask && ($exclusions['repaired'] > 0 || $exclusions['cleaned'] > 0)) {
                    $task->log(sprintf('Imprimantes exclues : %1$d règle(s) reposée(s), %2$d refus répété(s) retiré(s).', $exclusions['repaired'], $exclusions['cleaned']));
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('exclusion', 'Règles des imprimantes exclues : entretien interrompu, repris au prochain passage.', $e);
            }
        }
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !PluginPrintgestionCollectsetup::isAvailable()) {
            return 0;
        }
        // Sondes installées sans adresses, que GLPI ne connaissait pas encore au compte rendu : leur réseau d'office.
        $doffice = 0;
        try {
            $doffice = self::createPendingAutomatic();
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('raccordement', 'Raccordements sans saisie : rattrapage interrompu, repris au prochain passage.', $e);
        }
        if ($doffice > 0 && $task instanceof CronTask) {
            $task->log(sprintf('Raccordements créés sans saisie (réseau du PC de la sonde) : %d.', $doffice));
        }
        $limite = date('Y-m-d H:i:s', time() - DAY_TIMESTAMP);
        $faits  = $doffice;
        $racc   = new self();
        // Lancés depuis moins d'une journée, ou dont le relevé des niveaux a été préparé depuis (getVerifyStart() : un
        // déplacement de sonde rouvre un raccordement lancé bien avant).
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'status' => self::STATUS_TRIGGERED,
                'OR'     => [['date_triggered' => ['>=', $limite]], ['date_inventory_prepared' => ['>=', $limite]]],
            ],
            'ORDER'  => ['date_triggered'],
            'LIMIT'  => 50,
        ]) as $ligne) {
            if (!$racc->getFromDB((int) $ligne['id'])) {
                continue;
            }
            $avant = $racc->getResultCounts();
            foreach (PluginPrintgestionCollectsetup::verify($racc)['events'] as [$niveau, $message]) {
                $racc->addLog(4, $niveau, $message);
            }
            $faits++;
            $apres = $racc->getResultCounts();
            if ($apres !== $avant) {
                PluginPrintgestionAgentalert::invalidateCoverageCache();
                PluginPrintgestionEntityscope::forgetZeroReason((int) $racc->fields['agents_id']);
                if ($task instanceof CronTask) {
                    $task->log(sprintf('Raccordement %d : état mis à jour.', (int) $ligne['id']));
                }
            }
            // Plus rien en attente : « Découverte lancée » s'arrête là, la tâche ne le reprend plus.
            if ($racc->closeIfDone($apres) && $task instanceof CronTask) {
                $task->log(sprintf('Raccordement %d : plus rien en attente, terminé.', (int) $ligne['id']));
            }
        }
        // Terminés avec des imprimantes en attente de niveaux (« Relever quand même » posé après coup, ou terminé à la
        // main avant le relevé) : revérifiés au plus une fois par heure, jusqu'au relevé — sinon personne ne les revoit
        // et la ligne reste « niveaux attendus ».
        $heure = date('Y-m-d H:i:s', time() - HOUR_TIMESTAMP);
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'status' => self::STATUS_CLOSED,
                'OR'     => [['date_verified' => null], ['date_verified' => ['<', $heure]]],
                'id'     => new \Glpi\DBAL\QuerySubQuery([
                    'SELECT'   => ['plugin_printgestion_raccordements_id'],
                    'DISTINCT' => true,
                    'FROM'     => self::IPS_TABLE,
                    'WHERE'    => ['result' => 'waiting_inventory'],
                ]),
            ],
            'ORDER'  => ['date_verified'],
            'LIMIT'  => 20,
        ]) as $ligne) {
            if (!$racc->getFromDB((int) $ligne['id'])) {
                continue;
            }
            $avant = $racc->getResultCounts();
            foreach (PluginPrintgestionCollectsetup::verify($racc)['events'] as [$niveau, $message]) {
                if ($niveau !== 'info') {
                    $racc->addLog(4, $niveau, $message);
                }
            }
            $faits++;
            if ($racc->getResultCounts() !== $avant) {
                PluginPrintgestionAgentalert::invalidateCoverageCache();
                PluginPrintgestionEntityscope::forgetZeroReason((int) $racc->fields['agents_id']);
                if ($task instanceof CronTask) {
                    $task->log(sprintf('Raccordement %d (terminé) : état mis à jour.', (int) $ligne['id']));
                }
            }
        }
        // Lancés depuis plus d'une journée et sans plus rien en attente (vérifiés à la main, ou avant cette version) :
        // terminés aussi, d'après les résultats déjà enregistrés. Ceux qui attendent encore restent à un humain.
        // Ceux qui attendent encore sont écartés par la requête : ils ne prennent pas la place des autres.
        $anciens = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'status' => self::STATUS_TRIGGERED,
                ['date_triggered' => ['<', $limite]],
                'NOT'    => ['id' => new \Glpi\DBAL\QuerySubQuery([
                    'SELECT'   => ['plugin_printgestion_raccordements_id'],
                    'DISTINCT' => true,
                    'FROM'     => self::IPS_TABLE,
                    'WHERE'    => ['result' => self::WAITING_RESULTS],
                ])],
            ],
            'ORDER'  => ['date_triggered'],
            'LIMIT'  => 200,
        ]) as $ligne) {
            $anciens[] = (int) $ligne['id'];
        }
        foreach (self::getResultCountsFor($anciens) as $id => $resultats) {
            if (!self::hasWaiting($resultats) && $racc->getFromDB($id) && $racc->closeIfDone($resultats)) {
                $faits++;
                if ($task instanceof CronTask) {
                    $task->log(sprintf('Raccordement %d : plus rien en attente, terminé.', $id));
                }
            }
        }
        // Version de GLPI Inventory plus récente que la validée : confirmée dès qu'une sonde a relevé des niveaux sous
        // elle, sans attendre un nouveau raccordement (la note des administrateurs s'efface).
        try {
            $prerequisites = PluginPrintgestionCollectsetup::getPrerequisites();
            if ($prerequisites['unverified'] !== '' && empty($prerequisites['blocking'])
                && PluginPrintgestionCollectsetup::confirmInventoryVersion($prerequisites['version'], 'tâche automatique des raccordements')
                && $task instanceof CronTask) {
                $task->log(sprintf('GLPI Inventory %s confirmé par un relevé de niveaux.', $prerequisites['version']));
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('raccordement', 'Confirmation de la version de GLPI Inventory interrompue, reprise au prochain passage.', $e);
        }
        if ($task instanceof CronTask) {
            $task->addVolume($faits);
        }
        return $faits > 0 ? 1 : 0;
    }

    /**
     * « Découverte lancée » se termine d'elle-même quand plus rien n'attend la sonde : chaque adresse a son résultat.
     * Le raccordement passe à « Terminé », avec une ligne au journal ; il reste vérifiable et relançable.
     * $counts : nombres par résultat déjà lus (getResultCounts()), relus sinon.
     *
     * @return bool vrai si le raccordement vient d'être terminé
     */
    public function closeIfDone(?array $counts = null): bool {
        if ((string) ($this->fields['status'] ?? '') !== self::STATUS_TRIGGERED) {
            return false;
        }
        $counts ??= $this->getResultCounts();
        if (empty($counts) || self::hasWaiting($counts)) {
            return false;
        }
        if (!$this->update(['id' => (int) $this->getID(), 'status' => self::STATUS_CLOSED])) {
            PluginPrintgestionLogger::error('raccordement', sprintf('Raccordement #%d : passage automatique au statut terminé refusé.', $this->getID()));
            return false;
        }
        $this->addLog(4, empty($counts['wrong_entity']) ? 'success' : 'warning', sprintf(
            __('Plus rien en attente de la sonde : raccordement terminé. %s.', 'printgestion'),
            self::formatCounts($counts)
        ));
        return true;
    }

    public static function processAction(array $post, Entity $entity, ?self $racc): string {
        $entities_id = (int) $entity->getID();
        // L'etape d'ou vient le formulaire : sans elle, enregistrer a l'etape 5 renverrait a l'etape 4.
        $vue         = (int) ($post['step'] ?? 0);
        $back        = $racc !== null ? self::getPageURL((int) $racc->getID(), null, $vue) : self::getPageURL(null, $entities_id);
        $status      = $racc !== null ? (string) $racc->fields['status'] : '';
        $flash       = static function (string $level, string $message): void {
            $types = ['success' => INFO, 'info' => INFO, 'warning' => WARNING, 'error' => ERROR];
            Session::addMessageAfterRedirect(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'), false, $types[$level] ?? INFO);
        };
        $report      = static function (int $step, array $events) use ($racc, $flash): void {
            foreach ($events as [$level, $message]) {
                $racc?->addLog($step, $level, $message);
                $flash($level, $message);
            }
        };

        // Prérequis de GLPI Inventory manquants : l'assistant est arrêté, seul l'abandon reste possible.
        $prerequisites = PluginPrintgestionCollectsetup::getPrerequisites()['blocking'];
        if (!empty($prerequisites) && !isset($post['abandon'])) {
            $message = sprintf(__('Action refusée, rien n\'est fait : %s', 'printgestion'), implode(' ', $prerequisites));
            if ($racc !== null) {
                $report($racc->getCurrentStep(), [['error', $message]]);
            } else {
                $flash('error', $message);
            }
            return $back;
        }

        if (isset($post['request_status'])) {
            $agent = self::findEntityAgent($entities_id, $racc !== null ? (int) $racc->fields['agents_id'] : (int) ($post['agents_id'] ?? 0));
            if ($agent === null) {
                $flash('error', __('Sonde introuvable dans cette entité.', 'printgestion'));
            } else {
                $report(1, [PluginPrintgestionCollectsetup::requestStatus($agent)]);
            }
            return $back;
        }

        if (isset($post['start'])) {
            $result = self::start($entity, (int) ($post['agents_id'] ?? 0));
            foreach ($result['messages'] as [$level, $message]) {
                $flash($level, $message);
            }
            return $result['id'] > 0 ? self::getPageURL($result['id']) : $back;
        }

        if ($racc === null) {
            $flash('error', __('Raccordement introuvable.', 'printgestion'));
            return $back;
        }

        if (isset($post['save_ips'])) {
            if ($status !== self::STATUS_OPEN) {
                $flash('error', __('Adresses figées : la configuration de collecte est déjà créée, ou le raccordement est clos.', 'printgestion'));
                return $back;
            }
            $parsed = self::parseIps((string) ($post['ips'] ?? ''));
            $errors = $parsed['errors'];
            if (empty($errors) && empty($parsed['ips'])) {
                $errors[] = __('Aucune adresse saisie.', 'printgestion');
            }
            if (!empty($errors)) {
                $report(2, [['error', sprintf(__('Adresses refusées, rien n\'est enregistré : %s', 'printgestion'), implode(' ', $errors))]]);
                return $back;
            }
            $kept = PluginPrintgestionRaccordementdetail::snapshot($racc);
            if (!$racc->replaceIps($parsed['ips'])) {
                $report(2, [['error', __('Adresses non enregistrées : erreur de base de données (voir le journal PHP de GLPI).', 'printgestion')]]);
                return $back;
            }
            // Lieu, commentaire et contrat déjà déclarés : gardés pour les adresses qui restent.
            PluginPrintgestionRaccordementdetail::restore($racc, $kept);
            $count = count($parsed['ips']);
            $report(2, [['success', sprintf(
                _n('Étape 2 validée : %1$d adresse déclarée (%2$s), en attente jusqu\'à la configuration.', 'Étape 2 validée : %1$d adresses déclarées (%2$s), en attente jusqu\'à la configuration.', $count, 'printgestion'),
                $count,
                self::summarizeIps(array_keys($parsed['ips']))
            )]]);
            return $back;
        }

        if (isset($post['save_details'])) {
            if ($status === self::STATUS_ABANDONED) {
                $flash('error', __('Raccordement abandonné : plus rien n\'y est enregistré.', 'printgestion'));
                return $back;
            }
            $report(2, PluginPrintgestionRaccordementdetail::save($racc, $post)['events']);
            return $back;
        }

        if (isset($post['apply_details'])) {
            if (!in_array($status, [self::STATUS_TRIGGERED, self::STATUS_CLOSED], true)) {
                $flash('error', __('Étape 5 impossible : la découverte n\'est pas encore lancée et vérifiée.', 'printgestion'));
                return $back;
            }
            $report(5, PluginPrintgestionRaccordementdetail::apply($racc)['events']);
            return $back;
        }

        if (isset($post['configure'])) {
            if ($status !== self::STATUS_OPEN) {
                $flash('error', __('La configuration de collecte est déjà créée, ou le raccordement est clos.', 'printgestion'));
                return $back;
            }
            $agent_errors = $racc->getAgentBlocking($entity);
            if (!empty($agent_errors)) {
                $report(3, [['error', sprintf(__('Configuration refusée, la sonde ne remplit plus les conditions de l\'étape 1 : %s', 'printgestion'), implode(' ', $agent_errors))]]);
                return $back;
            }
            $plan = PluginPrintgestionCollectsetup::plan($racc, $post);
            if (!empty($plan['errors'])) {
                $report(3, array_map(static fn(string $error): array => ['error', $error], $plan['errors']));
                $report(3, [['error', __('Configuration refusée : rien n\'a été créé.', 'printgestion')]]);
                return $back;
            }
            $report(3, array_map(static fn(string $note): array => ['info', $note], $plan['notes']));
            $result = PluginPrintgestionCollectsetup::apply($racc, $plan);
            $report(3, $result['events']);
            if ($result['ok']) {
                $report(3, [['success', __('Étape 3 validée : configuration de collecte en place.', 'printgestion')]]);
                $report(3, [['info', PluginPrintgestionCollectfrequency::getJournalLine($entities_id)]]);
            }
            return $back;
        }

        if (isset($post['trigger'])) {
            // Terminé compris : il se termine de lui-même quand plus rien n'attend la sonde, et doit rester relançable.
            if (!in_array($status, [self::STATUS_CONFIGURED, self::STATUS_TRIGGERED, self::STATUS_CLOSED], true)) {
                $flash('error', __('Découverte impossible : la configuration de collecte n\'est pas créée, ou le raccordement est abandonné.', 'printgestion'));
                return $back;
            }
            $agent_errors = $racc->getAgentBlocking($entity);
            if (!empty($agent_errors)) {
                $report(4, [['error', sprintf(__('Découverte refusée, la sonde ne remplit plus les conditions de l\'étape 1 : %s', 'printgestion'), implode(' ', $agent_errors))]]);
                return $back;
            }
            try {
                $report(4, PluginPrintgestionCollectsetup::trigger($racc)['events']);
            } catch (RuntimeException $e) {
                // Garde-fou de la fréquence des relevés (structure de GLPI Inventory) : erreur franche, pas de page cassée.
                $flash('error', $e->getMessage());
            }
            return $back;
        }

        if (isset($post['adopt_printer'])) {
            // Une imprimante qui a répondu mais dont la fiche est ailleurs : transfert natif de GLPI vers l'entité du
            // raccordement (et sortie de la corbeille), seulement quand il ne casse rien — adoptPrinter() revérifie tout.
            if (!in_array($status, [self::STATUS_TRIGGERED, self::STATUS_CLOSED], true)) {
                $flash('error', __('Rien à ramener : la découverte n\'est pas lancée, ou le raccordement est abandonné.', 'printgestion'));
                return $back;
            }
            $adopted = $racc->adoptPrinter((int) ($post['printers_id'] ?? 0));
            if (!$adopted['ok']) {
                if ($adopted['level'] === 'error') {
                    $racc->addLog(4, 'error', $adopted['message']);
                }
                $flash($adopted['level'], $adopted['message']);
                return $back;
            }
            $racc->addLog(4, 'success', $adopted['message']);
            // Entité de l'imprimante changée : elle entre dans la couverture de la sonde (cache périmé).
            PluginPrintgestionAgentalert::invalidateCoverageCache();
            PluginPrintgestionEntityscope::forgetZeroReason((int) $racc->fields['agents_id']);
            // Le relevé peut maintenant la prendre pour cible : l'inventaire réseau du raccordement, repoussé tant que sa
            // plage n'avait rien à relever, repart tout de suite, et on refait le point.
            try {
                PluginPrintgestionCollectfrequency::releaseTasks(PluginPrintgestionCollectsetup::getTaskIds($racc, 'networkinventory'));
                foreach ((PluginPrintgestionCollectsetup::verify($racc)['events'] ?? []) as [$level, $message]) {
                    $racc->addLog(4, $level, $message);
                }
                $racc->closeIfDone();
            } catch (RuntimeException $e) {
                $flash('error', $e->getMessage());
            }
            $flash('success', $adopted['message']);
            return $back;
        }

        if (isset($post['clear_logs'])) {
            /** @var \DBmysql $DB */
            global $DB;

            // Le journal sert à comprendre ce qui s'est passé ; une fois compris, il encombre. On le vide, et on
            // le dit : la première ligne du nouveau journal est ce geste-là.
            $DB->delete(self::LOGS_TABLE, ['plugin_printgestion_raccordements_id' => (int) $racc->getID()]);
            $racc->addLog($racc->getCurrentStep(), 'info', sprintf(
                __('Journal vidé par %s.', 'printgestion'),
                getUserName((int) Session::getLoginUserID())
            ));
            $flash('info', __('Journal du raccordement vidé.', 'printgestion'));
            return self::getPageURL((int) $racc->getID()) . '&vue=journal';
        }

        if (isset($post['verify'])) {
            // Terminé compris : une fiche transférée ou restaurée à la main se constate par une nouvelle vérification.
            if (!in_array($status, [self::STATUS_TRIGGERED, self::STATUS_CLOSED], true)) {
                $flash('error', __('Rien à vérifier : la découverte n\'est pas lancée, ou le raccordement est abandonné.', 'printgestion'));
                return $back;
            }
            $before = $racc->getResultCounts();
            try {
                $report(4, PluginPrintgestionCollectsetup::verify($racc)['events']);
            } catch (RuntimeException $e) {
                $flash('error', $e->getMessage());
                return $back;
            }
            $after   = $racc->getResultCounts();
            $summary = sprintf(__('Vérification : %s.', 'printgestion'), self::formatCounts($after));
            if ($after != $before) {
                $level = !empty($after['wrong_entity']) ? 'warning' : (($after['found'] ?? 0) === array_sum($after) ? 'success' : 'info');
                $racc->addLog(4, $level, $summary);
                // Imprimantes trouvées ou changées : couverture en cache périmée (pas à chaque vérification
                // automatique sans changement, qui la viderait toutes les 60 s pendant une installation).
                PluginPrintgestionAgentalert::invalidateCoverageCache();
                PluginPrintgestionEntityscope::forgetZeroReason((int) $racc->fields['agents_id']);
            }
            // Plus rien en attente : « Découverte lancée » s'arrête, la vérification automatique aussi.
            $closed = $racc->closeIfDone($after);
            if (empty($post['auto']) || $closed) {
                $flash($closed ? 'success' : 'info', $closed ? sprintf(__('Plus rien en attente de la sonde : raccordement terminé. %s.', 'printgestion'), self::formatCounts($after)) : $summary);
            }
            return $back;
        }

        if (isset($post['close'])) {
            if ($status !== self::STATUS_TRIGGERED) {
                $flash('error', __('Seul un raccordement dont la découverte est lancée peut être terminé.', 'printgestion'));
                return $back;
            }
            if (!$racc->update(['id' => (int) $racc->getID(), 'status' => self::STATUS_CLOSED])) {
                PluginPrintgestionLogger::error('raccordement', sprintf('Raccordement #%d : passage au statut terminé refusé.', $racc->getID()));
                $flash('error', __('Raccordement non terminé : la mise à jour a été refusée (voir le journal Print Gestion).', 'printgestion'));
                return $back;
            }
            $report(4, [['success', sprintf(__('Raccordement terminé. %s.', 'printgestion'), self::formatCounts($racc->getResultCounts()))]]);
            return $back;
        }

        if (isset($post['abandon'])) {
            if (!in_array($status, [self::STATUS_OPEN, self::STATUS_CONFIGURED, self::STATUS_TRIGGERED], true)) {
                $flash('error', __('Raccordement déjà clos.', 'printgestion'));
                return $back;
            }
            $step = $racc->getCurrentStep();
            if (!$racc->update(['id' => (int) $racc->getID(), 'status' => self::STATUS_ABANDONED])) {
                PluginPrintgestionLogger::error('raccordement', sprintf('Raccordement #%d : passage au statut abandonné refusé.', $racc->getID()));
                $flash('error', __('Raccordement non abandonné : la mise à jour a été refusée (voir le journal Print Gestion).', 'printgestion'));
                return $back;
            }
            $created = importArrayFromDB((string) $racc->fields['created_items']);
            $names   = [
                SNMPCredential::class                       => __('identifiants SNMP', 'printgestion'),
                'PluginGlpiinventoryIPRange'                => __('plage IP', 'printgestion'),
                'PluginGlpiinventoryIPRange_SNMPCredential' => __('liaison plage ↔ identifiants SNMP', 'printgestion'),
                'PluginGlpiinventoryTask'                   => __('tâche', 'printgestion'),
                'PluginGlpiinventoryTaskjob'                => __('job de tâche', 'printgestion'),
            ];
            $list    = [];
            foreach (is_array($created) ? $created : [] as $itemtype => $ids) {
                $list[] = sprintf('%s n° %s', $names[$itemtype] ?? $itemtype, implode(', ', array_map('intval', (array) $ids)));
            }
            $report($step, [['warning', empty($list)
                ? __('Raccordement abandonné. Rien n\'avait été créé côté serveur.', 'printgestion')
                : sprintf(__('Raccordement abandonné. Rien n\'est supprimé : les objets de collecte créés côté serveur restent en place (%s) ; l\'administrateur désactive la tâche si la collecte ne doit pas avoir lieu.', 'printgestion'), implode(' ; ', $list))]]);
            return $back;
        }

        $flash('error', __('Action inconnue.', 'printgestion'));
        return $back;
    }

    // ── Affichage ─────────────────────────────────────────────────────────────

    /** Assistant : un raccordement, ou l'étape 1 d'un nouveau raccordement pour l'entité. */
    public static function showWizard(Entity $entity, ?self $racc): void {
        $esc         = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $entities_id = (int) $entity->getID();
        $can_edit    = Session::haveRight(self::$rightname, UPDATE);

        // Un seul bloc d'en-tête : quoi (titre, statut, retours), pour qui et depuis quand, puis — raccordement
        // ouvert — les cinq étapes et le rappel de ce qui est déjà décidé. Avant : une carte, deux lignes d'état, la
        // barre et le rappel, chacun posé à sa façon.
        echo "<div class='card mb-3'><div class='card-body'><div class='d-flex flex-wrap align-items-center gap-2'>";
        echo "<h2 class='mb-0 me-2'>" . $esc($racc !== null ? sprintf(__('Raccordement n° %d', 'printgestion'), (int) $racc->getID()) : __('Nouveau raccordement', 'printgestion')) . "</h2>";
        if ($racc !== null) {
            [$label, $class] = self::getStatusLabels()[$racc->fields['status']] ?? [$racc->fields['status'], 'bg-secondary text-secondary-fg'];
            echo "<span class='badge {$class}'>" . $esc($label) . "</span>";
        }
        echo "<div class='ms-auto d-flex flex-wrap gap-2'>";
        echo "<a class='btn btn-sm btn-ghost-secondary' href='" . $esc(Entity::getFormURLWithID($entities_id) . '&forcetab=' . urlencode('PluginPrintgestionAgentdeploy$1')) . "'><i class='ti ti-building me-1'></i>" . $esc(__('Fiche du client', 'printgestion')) . "</a>";
        echo "<a class='btn btn-sm btn-ghost-secondary' href='" . $esc(self::getPageURL()) . "'><i class='ti ti-list me-1'></i>" . $esc(__('Tous les raccordements', 'printgestion')) . "</a>";
        echo "</div></div>";
        echo "<div class='d-flex flex-wrap align-items-center gap-3 mt-2 text-muted small'><span><i class='ti ti-building me-1'></i>" . $esc($entity->fields['completename'] ?? $entity->fields['name']) . "</span>";
        if ($racc !== null) {
            echo "<span><i class='ti ti-calendar me-1'></i>" . $esc(sprintf(__('Créé le %1$s par %2$s', 'printgestion'), Html::convDateTime((string) $racc->fields['date_creation']), getUserName((int) $racc->fields['users_id']))) . "</span>";
        }
        echo "</div>";

        // Prérequis de GLPI Inventory, tous vérifiés avant la première étape : s'il en manque un, l'assistant
        // s'arrête ici ; un raccordement existant garde son journal et son abandon. Rien à dire quand tout va bien.
        $prerequisites = PluginPrintgestionCollectsetup::getPrerequisites();
        if (!empty($prerequisites['blocking'])
            || ((!empty($prerequisites['warnings']) || ($prerequisites['unverified'] ?? '') !== '') && PluginPrintgestionUi::isAdmin())) {
            echo "<div class='mt-2'>";
            self::showPrerequisites($prerequisites, false);
            echo "</div>";
        }
        if (!empty($prerequisites['blocking'])) {
            echo "</div></div>";
            if ($racc !== null) {
                $racc->showLogs($can_edit);
                $racc->showAbandonForm($can_edit);
            }
            return;
        }

        // Pas encore de raccordement : il n'y a qu'une chose à faire, choisir la sonde.
        if ($racc === null) {
            echo "</div></div>";
            self::showStep1($entity, null, $can_edit);
            return;
        }

        // Journal et abandon : deux autres parties du menu, jamais sous les étapes.
        $can_abandon = $racc->canAbandon($can_edit);
        $vue         = (string) ($_GET['vue'] ?? '');
        $vue         = $vue === 'journal' || ($vue === 'abandon' && $can_abandon) ? $vue : '';

        // Étape demandée par la page, bornée par ce que l'état des données permet d'ouvrir. Hors bornes (lien
        // vieilli, adresse tapée à la main), on retombe sur celle où il reste quelque chose à faire.
        $reachable  = $racc->getReachableStep();
        $asked      = (int) ($_GET['step'] ?? 0);
        $step       = ($asked >= 1 && $asked <= $reachable) ? $asked : $racc->getCurrentStep();
        self::$view = $step;

        $racc->showRecap();
        echo "</div></div>";

        PluginPrintgestionUi::sideStart(self::getSideItems($racc, $reachable, $can_abandon), $vue !== '' ? $vue : 'step' . $step);
        if ($vue === 'journal') {
            $racc->showLogs($can_edit, false);
            PluginPrintgestionUi::sideEnd();
            return;
        }
        if ($vue === 'abandon') {
            $racc->showAbandonForm($can_edit);
            PluginPrintgestionUi::sideEnd();
            return;
        }

        if ($step === 1) {
            self::showStep1($entity, $racc, $can_edit);
        } elseif ($step === 2) {
            $racc->showStep2($can_edit);
        } elseif ($step === 3) {
            PluginPrintgestionRaccordementdetail::showDetails($racc, $can_edit);
        } elseif ($step === 5) {
            PluginPrintgestionRaccordementdetail::showStep5($racc, $can_edit);
        } else {
            // Étape 4 : configurer la collecte, puis lancer la découverte. Les deux tiennent dans la même étape
            // parce qu'il n'y a aucune décision à prendre entre elles : une fois la configuration créée, la seule
            // suite possible est de lancer la découverte.
            $racc->showStep3($can_edit);
            if ($racc->fields['status'] !== self::STATUS_OPEN) {
                $racc->showStep4($can_edit);
            }
        }

        // « Suivant » : l'étape d'après quand elle est ouvrable, sans chercher dans le menu.
        if ($step < $reachable) {
            echo "<div class='text-end p-3'><a class='btn btn-primary' href='" . $esc(self::getPageURL((int) $racc->getID(), null, $step + 1)) . "'>"
                . $esc(self::getStepLabels()[$step + 1]) . "<i class='ti ti-arrow-right ms-1'></i></a></div>";
        }
        PluginPrintgestionUi::sideEnd();
    }

    /** Les cinq étapes, dans l'ordre : un seul endroit où elles sont nommées. */
    public static function getStepLabels(): array {
        return [
            1 => __('Sonde', 'printgestion'),
            2 => __('Adresses des imprimantes', 'printgestion'),
            3 => __('Lieu, commentaire, contrat', 'printgestion'),
            4 => __('Configuration et découverte', 'printgestion'),
            5 => __('Application aux imprimantes', 'printgestion'),
        ];
    }

    /**
     * Menu de l'assistant : les cinq étapes (celles qu'on ne peut pas encore ouvrir sont éteintes, les étapes terminées
     * cochées), le journal, l'abandon. Libellés courts, le libellé complet est dans la bulle.
     */
    private static function getSideItems(self $racc, int $reachable, bool $can_abandon): array {
        $id      = (int) $racc->getID();
        $current = $racc->getCurrentStep();
        $short   = [
            1 => __('Sonde', 'printgestion'),
            2 => __('Adresses', 'printgestion'),
            3 => __('Lieu, contrat', 'printgestion'),
            4 => __('Découverte', 'printgestion'),
            5 => __('Application', 'printgestion'),
        ];
        $items = [];
        foreach (self::getStepLabels() as $number => $label) {
            $items['step' . $number] = [
                'label' => $short[$number],
                'title' => $label,
                'icon'  => 'ti ti-circle-number-' . $number,
                'url'   => $number <= $reachable ? self::getPageURL($id, null, $number) : '',
                'level' => $number < $current ? 'ok' : '',
            ];
        }
        $items['journal'] = ['label' => __('Journal', 'printgestion'), 'icon' => 'ti ti-history', 'url' => self::getPageURL($id) . '&vue=journal', 'title' => __('Journal du raccordement', 'printgestion')];
        if ($can_abandon) {
            $items['abandon'] = ['label' => __('Abandonner', 'printgestion'), 'icon' => 'ti ti-player-stop', 'url' => self::getPageURL($id) . '&vue=abandon', 'title' => __('Abandonner le raccordement', 'printgestion')];
        }
        return $items;
    }

    /**
     * Une ligne de rappel de ce qui est déjà décidé : sonde et adresses.
     *
     * Une seule étape étant visible, ces deux faits ne sont plus à l'écran quand on travaille plus loin — et ce
     * sont justement ceux dont dépend tout le reste.
     */
    private function showRecap(): void {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $parts = [];
        $agent = new Agent();
        if ($agent->getFromDB((int) $this->fields['agents_id'])) {
            $parts[] = "<i class='ti ti-device-desktop me-1'></i>" . $esc($agent->fields['name']);
        }
        $longs = array_map(static fn(array $row): int => (int) $row['ip_num'], $this->getIpsForDisplay());
        if (!empty($longs)) {
            $parts[] = "<i class='ti ti-printer me-1'></i>" . $esc(sprintf(
                _n('%1$d adresse : %2$s', '%1$d adresses : %2$s', count($longs), 'printgestion'),
                count($longs),
                self::summarizeIps($longs)
            ));
        }
        if (empty($parts)) {
            return;
        }
        echo "<div class='text-muted small d-flex flex-wrap gap-3 mt-1'><span>" . implode("</span><span>", $parts) . "</span></div>";
    }

    /**
     * Prérequis de GLPI Inventory : ce qui arrête l'assistant, ce qui est à vérifier ; $show_ok : une ligne
     * discrète quand tout est réglé (en tête de l'assistant).
     */
    public static function showPrerequisites(array $prerequisites, bool $show_ok): void {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $list = static fn(array $messages): string => "<ul class='mb-0'>" . implode('', array_map(static fn($m) => '<li>' . $esc($m) . '</li>', $messages)) . "</ul>";
        if (!empty($prerequisites['blocking'])) {
            // Technicien : l'état seul ; administrateur : la cause et où agir, dépliables.
            echo PluginPrintgestionUi::statusLine('error', __('Raccordement indisponible — contactez l\'administrateur', 'printgestion'), $list($prerequisites['blocking']));
        }
        if (!empty($prerequisites['warnings']) && PluginPrintgestionUi::isAdmin()) {
            echo PluginPrintgestionUi::statusLine('warning', __('Raccordement possible, points à vérifier', 'printgestion'), $list($prerequisites['warnings']));
        }
        // Version de GLPI Inventory plus récente que la validée : une note, jusqu'au premier relevé de niveaux réussi fait
        // sous elle (vérification d'un raccordement ou tâche automatique des raccordements).
        if (($prerequisites['unverified'] ?? '') !== '' && empty($prerequisites['blocking']) && PluginPrintgestionUi::isAdmin()) {
            echo "<div data-pg-admin='1'>" . PluginPrintgestionUi::statusLine('info', sprintf(__('GLPI Inventory %s : version pas encore confirmée par un relevé', 'printgestion'), $prerequisites['version']), $esc($prerequisites['unverified'])) . "</div>";
        }
        if ($show_ok && empty($prerequisites['blocking']) && PluginPrintgestionUi::isAdmin()) {
            echo "<div data-pg-admin='1'>" . PluginPrintgestionUi::statusLine('ok', sprintf(__('Prérequis vérifiés (GLPI Inventory %s)', 'printgestion'), $prerequisites['version'])) . "</div>";
        }
    }

    /** Raccordement en cours, droit en modification : on peut encore l'abandonner. */
    private function canAbandon(bool $can_edit): bool {
        return $can_edit && in_array($this->fields['status'], [self::STATUS_OPEN, self::STATUS_CONFIGURED, self::STATUS_TRIGGERED], true);
    }

    /** « Abandonner le raccordement ». */
    private function showAbandonForm(bool $can_edit): void {
        if (!$this->canAbandon($can_edit)) {
            return;
        }
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $confirm = __('Abandonner ce raccordement ? Rien n\'est supprimé : le journal est gardé et la configuration de collecte déjà créée reste en place.', 'printgestion');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Abandonner le raccordement', 'printgestion')) . "</h3></div><div class='card-body'>"
            . "<p>" . $esc(__('Rien n\'est supprimé : le journal est gardé, et la configuration de collecte déjà créée reste en place.', 'printgestion')) . "</p>"
            . "<form method='post' action='" . $esc(self::getPageURL()) . "'>"
            . self::stepField() . Html::hidden('id', ['value' => (int) $this->getID()])
            . "<button type='submit' name='abandon' value='1' class='btn btn-outline-danger' onclick=\"return confirm(" . $esc(json_encode($confirm)) . ");\">"
            . "<i class='ti ti-player-stop me-1'></i>" . $esc(__('Abandonner le raccordement', 'printgestion')) . "</button>"
            . Html::closeForm(false) . "</div></div>";
    }

    private static function showStep1(Entity $entity, ?self $racc, bool $can_edit): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Sonde', 'printgestion')) . "</h3></div><div class='card-body'>";

        if ($racc !== null) {
            $agent = new Agent();
            if (!$agent->getFromDB((int) $racc->fields['agents_id'])) {
                echo "<div class='alert alert-danger mb-0'>" . $esc(__('La sonde de ce raccordement n\'existe plus dans GLPI.', 'printgestion')) . "</div>";
            } else {
                $open = !in_array($racc->fields['status'], [self::STATUS_CLOSED, self::STATUS_ABANDONED], true);
                self::showAgentTable($entity, [$agent->fields], $can_edit && $open, $racc, false);
            }
            echo "</div></div>";
            return;
        }

        $blockers = self::getBlockers($entity);
        if (!empty($blockers)) {
            echo "<div class='alert alert-danger'><strong>" . $esc(__('Raccordement impossible tant que ces points ne sont pas réglés :', 'printgestion')) . "</strong><ul class='mb-0'>";
            foreach ($blockers as $blocker) {
                echo "<li>" . $esc($blocker) . "</li>";
            }
            echo "</ul></div>";
        }
        $agents = PluginPrintgestionAgentdeploy::getEntityAgents((int) $entity->getID());
        if (empty($agents)) {
            echo "<p class='mb-0'>" . $esc(__('Aucune sonde dans cette entité. Installez GLPI Agent sur un PC du client avec le paquet de l\'onglet Déploiement Agent, puis revenez ici après son premier contact (quelques minutes).', 'printgestion')) . "</p>";
        } else {
            echo "<p class='text-muted'>" . $esc(__('Choisissez le PC du client qui interrogera les imprimantes : contact récent avec GLPI, découverte et inventaire réseau installés, TAG de cette entité.', 'printgestion')) . "</p>";
            self::showAgentTable($entity, $agents, $can_edit, null, empty($blockers));
        }
        echo "</div></div>";
    }

    /** Sondes et leurs conditions ; « Demander le statut », et « Raccorder avec cette sonde » pour un nouveau raccordement. */
    private static function showAgentTable(Entity $entity, array $agents, bool $can_edit, ?self $racc, bool $can_start): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $admin   = PluginPrintgestionUi::isAdmin();
        $contact = [
            'none'   => ['bg-red text-red-fg', __('Aucun', 'printgestion')],
            'silent' => ['bg-red text-red-fg', __('Muette', 'printgestion')],
            'old'    => ['bg-orange text-orange-fg', __('Pas dans l\'heure', 'printgestion')],
            'recent' => ['bg-green text-green-fg', __('Récent', 'printgestion')],
        ];
        // Colonnes de l'administrateur : absentes de la page d'un technicien, pas cachées. L'en-tête et les cellules
        // gardent le marqueur data-pg-admin, que le harnais cherche sur la page d'un technicien.
        $columns = ['probe' => __('Sonde', 'printgestion'), 'host' => __('Poste', 'printgestion')];
        if ($admin) {
            $columns['version'] = ['label' => "<span data-pg-admin='1'>" . $esc(__('Version', 'printgestion')) . "</span>", 'raw_header' => true];
        }
        $columns['contact'] = __('Dernier contact', 'printgestion');
        if ($admin) {
            $columns['tag'] = ['label' => "<span data-pg-admin='1'>" . $esc(__('TAG', 'printgestion')) . "</span>", 'raw_header' => true];
        }
        $columns += ['conditions' => __('Conditions', 'printgestion'), 'actions' => ''];
        $entries = [];
        // 1.0.3 : erreurs de sonde ouvertes, lues en une fois : à connaître avant de lui confier des imprimantes.
        $errors  = PluginPrintgestionProbeevent::getOpenByAgents(array_map(static fn(array $agent): int => (int) $agent['id'], $agents));
        foreach ($agents as $agent) {
            $check           = self::checkAgent($entity, $agent);
            [$class, $label] = $contact[$check['contact']];
            $agent_tag       = trim((string) ($agent['tag'] ?? ''));
            $conditions      = '';
            $agent_errors    = $errors[(int) $agent['id']] ?? [];
            if (empty($check['blocking']) && empty($check['warnings']) && $agent_errors === []) {
                $conditions .= "<span class='text-success'><i class='ti ti-circle-check me-1'></i>" . $esc(__('Prête', 'printgestion')) . "</span>";
            }
            if ($agent_errors !== []) {
                $conditions .= "<div class='text-danger'><i class='ti ti-alert-octagon me-1'></i>" . $esc(__('Erreur rencontrée', 'printgestion') . ' — ' . PluginPrintgestionProbekey::problemText(['events' => $agent_errors])) . "</div>";
            }
            foreach ($check['blocking'] as $message) {
                $conditions .= "<div class='text-danger'><i class='ti ti-alert-octagon me-1'></i>" . $esc($message) . "</div>";
            }
            foreach ($check['warnings'] as $message) {
                $conditions .= "<div class='text-warning'><i class='ti ti-alert-triangle me-1'></i>" . $esc($message) . "</div>";
            }
            // Un formulaire par ligne, comme avant : « Demander le statut » et « Raccorder avec cette sonde ».
            $actions = '';
            if ($can_edit) {
                $actions = "<form method='post' action='" . $esc(self::getPageURL()) . "' class='d-inline-flex gap-1'>"
                    . ($racc !== null
                        ? self::stepField() . Html::hidden('id', ['value' => (int) $racc->getID()])
                        : Html::hidden('entities_id', ['value' => (int) $entity->getID()]) . Html::hidden('agents_id', ['value' => (int) $agent['id']]))
                    . "<button type='submit' name='request_status' value='1' class='btn btn-sm btn-outline-secondary'><i class='ti ti-refresh me-1'></i>" . $esc(__('Demander le statut', 'printgestion')) . "</button>";
                if ($racc === null) {
                    $ready    = $can_start && empty($check['blocking']);
                    $actions .= "<button type='submit' name='start' value='1' class='btn btn-sm btn-primary'" . ($ready ? '' : ' disabled') . "><i class='ti ti-player-play me-1'></i>" . $esc(__('Raccorder avec cette sonde', 'printgestion')) . "</button>";
                }
                $actions .= Html::closeForm(false);
            }
            $entry = [
                'probe'      => "<a href='" . $esc(Agent::getFormURLWithID((int) $agent['id'])) . "'>" . $esc($agent['name']) . "</a>",
                'host'       => self::getHostHtml($agent),
                'contact'    => "<span class='text-nowrap'>" . $esc(empty($agent['last_contact']) ? '—' : Html::convDateTime((string) $agent['last_contact'])) . " <span class='badge {$class}'>" . $esc($label) . "</span></span>",
                'conditions' => "<div class='small'>" . $conditions . "</div>",
                'actions'    => "<span class='d-block text-end text-nowrap'>" . $actions . "</span>",
            ];
            if ($admin) {
                $entry['version'] = "<span data-pg-admin='1'>" . $esc(self::getAgentVersion($agent) ?: '—') . "</span>";
                $entry['tag']     = "<span data-pg-admin='1'>" . ($agent_tag !== '' ? "<code>" . $esc($agent_tag) . "</code>" : '—') . "</span>";
            }
            $entries[] = $entry;
        }
        // data-pg-noclick : comme avant, la ligne ne s'ouvre pas d'un clic (le premier lien, la fiche Agent, ferait
        // quitter l'assistant). Ni cases ni menu contextuel : pas d'itemtype ni d'id sur les lignes.
        echo "<div data-pg-noclick='1'>" . PluginPrintgestionUi::datatable($columns, $entries, [
            'probe'      => 'raw_html',
            'host'       => 'raw_html',
            'version'    => 'raw_html',
            'contact'    => 'raw_html',
            'tag'        => 'raw_html',
            'conditions' => 'raw_html',
            'actions'    => 'raw_html',
        ]) . "</div>";
    }

    private function showStep2(bool $can_edit): void {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $longs    = array_map(static fn(array $row): int => (int) $row['ip_num'], $this->getIpsForDisplay());
        $editable = $can_edit && $this->fields['status'] === self::STATUS_OPEN;
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Adresses des imprimantes', 'printgestion')) . "</h3></div><div class='card-body'>";
        if (!empty($longs)) {
            echo "<p>" . $esc(sprintf(_n('%1$d adresse déclarée : %2$s', '%1$d adresses déclarées : %2$s', count($longs), 'printgestion'), count($longs), self::summarizeIps($longs))) . "</p>";
        }
        if ($editable) {
            echo "<p class='text-muted small'>" . $esc(__('Rien n\'est appliqué aux imprimantes à cette étape : les adresses restent en attente jusqu\'à la création de la configuration (étape 4).', 'printgestion')) . "</p>";
            echo "<form method='post' action='" . $esc(self::getPageURL()) . "'>" . self::stepField() . Html::hidden('id', ['value' => (int) $this->getID()]);
            echo "<label class='form-label' for='pg-racc-ips'>" . $esc(__('Adresses IP des imprimantes', 'printgestion')) . "</label>";
            echo "<textarea class='form-control font-monospace' id='pg-racc-ips' name='ips' rows='6' placeholder='192.168.1.20&#10;192.168.1.30-35&#10;192.168.1.0/24'>"
                . $esc(self::summarizeIps($longs, '-', "\n")) . "</textarea>";
            echo "<div class='form-hint'>" . $esc(sprintf(__('Une adresse par ligne, ou séparées par des virgules. Plage : 192.168.1.30-192.168.1.35 ou 192.168.1.30-35. Réseau : 192.168.1.0/24 (de /22 à /32). %d adresses au plus.', 'printgestion'), self::MAX_IPS)) . "</div>";
            echo "<button type='submit' name='save_ips' value='1' class='btn btn-primary mt-2'><i class='ti ti-device-floppy me-1'></i>" . $esc(__('Enregistrer les adresses', 'printgestion')) . "</button>";
            echo Html::closeForm(false);
        } elseif (empty($longs)) {
            echo "<p class='text-muted mb-0'>" . $esc(__('Aucune adresse déclarée.', 'printgestion')) . "</p>";
        }
        echo "</div></div>";
    }

    /** Identifiants proposés : déjà liés à une plage de l'entité, sinon premiers v2c, sinon premiers. */
    private function getDefaultCredentialId(array $credentials): int {
        global $DB;

        if (empty($credentials)) {
            return 0;
        }
        if (PluginPrintgestionCollectsetup::isAvailable()) {
            $row = $DB->request([
                'SELECT'     => ['l.snmpcredentials_id'],
                'FROM'       => PluginGlpiinventoryIPRange_SNMPCredential::getTable() . ' AS l',
                'INNER JOIN' => [
                    PluginGlpiinventoryIPRange::getTable() . ' AS r' => ['ON' => ['l' => 'plugin_glpiinventory_ipranges_id', 'r' => 'id']],
                ],
                'WHERE'      => ['r.entities_id' => (int) $this->fields['entities_id'], 'l.snmpcredentials_id' => array_keys($credentials)],
                'ORDER'      => ['l.rank'],
                'LIMIT'      => 1,
            ])->current();
            if (is_array($row)) {
                return (int) $row['snmpcredentials_id'];
            }
        }
        foreach ($credentials as $id => $credential) {
            if ((string) $credential['snmpversion'] === '2') {
                return (int) $id;
            }
        }
        return (int) array_key_first($credentials);
    }

    private function showStep3(bool $can_edit): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if ($this->fields['status'] !== self::STATUS_OPEN) {
            // Collecte déjà configurée : une ligne en tête de la carte de la découverte (showStep4), plus une carte
            // entière pour une seule phrase.
            return;
        }
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Configuration de la collecte', 'printgestion')) . "</h3></div><div class='card-body'>";

        $credentials = PluginPrintgestionCollectsetup::getCredentials();
        $default     = $this->getDefaultCredentialId($credentials);
        $plan        = PluginPrintgestionCollectsetup::plan($this, ['credential_mode' => 'existing', 'snmpcredentials_id' => $default]);
        echo "<p class='text-muted'>" . $esc(__('Ce que l\'assistant va faire avec les identifiants SNMP proposés. Tout est revérifié au moment de créer ; rien n\'est créé si une vérification échoue.', 'printgestion')) . "</p>";
        self::showPlan($plan);

        if ($can_edit) {
            echo "<form method='post' action='" . $esc(self::getPageURL()) . "'>" . self::stepField() . Html::hidden('id', ['value' => (int) $this->getID()]);
            echo "<div class='row g-3'><div class='col-lg-6'><div class='form-check'>"
                . "<input class='form-check-input' type='radio' name='credential_mode' id='pg-cred-existing' value='existing'" . (empty($credentials) ? ' disabled' : ' checked') . ">"
                . "<label class='form-check-label fw-bold' for='pg-cred-existing'>" . $esc(__('Identifiants SNMP existants', 'printgestion')) . "</label></div>";
            echo "<select class='form-select mt-1' name='snmpcredentials_id'>";
            foreach ($credentials as $id => $credential) {
                echo "<option value='" . (int) $id . "'" . ((int) $id === $default ? ' selected' : '') . ">"
                    . $esc($credential['name'] . ' (' . PluginPrintgestionCollectsetup::getVersionLabel($credential['snmpversion']) . ')') . "</option>";
            }
            echo "</select><div class='form-hint'>" . $esc(__('La même communauté dans l\'autre version (v2c ou v1) est essayée en second.', 'printgestion')) . "</div></div>";
            echo "<div class='col-lg-6'><div class='form-check'>"
                . "<input class='form-check-input' type='radio' name='credential_mode' id='pg-cred-new' value='new'" . (empty($credentials) ? ' checked' : '') . ">"
                . "<label class='form-check-label fw-bold' for='pg-cred-new'>" . $esc(__('Nouveaux identifiants (SNMP v1 ou v2c)', 'printgestion')) . "</label></div>"
                . "<div class='row g-2 mt-1'>"
                . "<div class='col-sm-5'><input class='form-control' name='credential_name' maxlength='64' placeholder='" . $esc(__('Nom', 'printgestion')) . "'></div>"
                // Les deux versions par défaut : beaucoup d'imprimantes n'exposent que SNMPv1, et GLPI Inventory
                // essaie les identifiants d'une plage dans l'ordre jusqu'à ce que l'un réponde.
                . "<div class='col-sm-3'><select class='form-select' name='snmpversion'><option value='both'>" . $esc(__('v2c et v1', 'printgestion'))
                . "</option><option value='2'>v2c</option><option value='1'>v1</option></select></div>"
                . "<div class='col-sm-4'><input class='form-control' type='password' name='community' maxlength='255' autocomplete='new-password' placeholder='" . $esc(__('Communauté', 'printgestion')) . "'></div>"
                . "</div><div class='form-hint'>" . $esc(__('Réutilisés tels quels s\'ils existent déjà.', 'printgestion'))
                . (PluginPrintgestionUi::isAdmin() ? " <span data-pg-admin='1'>" . $esc(__('SNMP v3 : à créer dans GLPI (Configuration → Identifiants SNMP), puis à choisir ici.', 'printgestion')) . "</span>" : '')
                . "</div></div></div>";
            echo "<button type='submit' name='configure' value='1' class='btn btn-primary mt-3'><i class='ti ti-settings-automation me-1'></i>" . $esc(__('Créer la configuration de collecte', 'printgestion')) . "</button>";
            echo Html::closeForm(false);
        }
        echo "</div></div>";
    }

    /** Collecte configurée : l'état en une ligne ; les objets créés ou réutilisés derrière un chevron (administrateur). */
    private function showConfiguredLine(): void {
        // Liste des objets lue pour l'administrateur seulement : une requête par objet, refaite à chaque rechargement.
        $objects = '';
        if (PluginPrintgestionUi::isAdmin()) {
            ob_start();
            $this->showConfiguration();
            $objects = (string) ob_get_clean();
        }
        echo PluginPrintgestionUi::statusLine('ok', empty($this->fields['date_configured'])
            ? __('Collecte configurée', 'printgestion')
            : sprintf(__('Collecte configurée le %s', 'printgestion'), Html::convDateTime((string) $this->fields['date_configured'])));
        echo PluginPrintgestionUi::adminDetails(__('Objets créés ou réutilisés', 'printgestion'), $objects);
    }

    /** Plan de l'étape 3 : existant réutilisé, objets à créer, et ce qui bloque. */
    private static function showPlan(array $plan): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if (!empty($plan['errors'])) {
            echo "<div class='alert alert-danger'><strong>" . $esc(__('Création impossible en l\'état :', 'printgestion')) . "</strong><ul class='mb-0'>";
            foreach ($plan['errors'] as $error) {
                echo "<li>" . $esc($error) . "</li>";
            }
            echo "</ul></div>";
        }
        foreach ($plan['notes'] as $note) {
            echo "<div class='alert alert-info'>" . $esc($note) . "</div>";
        }
        $badges = [
            'create' => ['bg-blue text-blue-fg', __('À créer', 'printgestion')],
            'reuse'  => ['bg-secondary text-secondary-fg', __('Existant, réutilisé', 'printgestion')],
            'enable' => ['bg-blue text-blue-fg', __('À activer', 'printgestion')],
            'active' => ['bg-secondary text-secondary-fg', __('Déjà actif', 'printgestion')],
        ];
        $line = static function (string $state, string $text) use ($esc, $badges): void {
            [$class, $label] = $badges[$state];
            echo "<li class='mb-1'><span class='badge {$class} me-2'>" . $esc($label) . "</span>" . $esc($text) . "</li>";
        };
        echo "<ul class='list-unstyled mb-3'>";
        if ($plan['credential'] !== null) {
            $line($plan['credential']['action'], sprintf(__('Identifiants SNMP « %s »', 'printgestion'), $plan['credential']['name']));
        }
        if (!empty($plan['credential_alt'])) {
            $line($plan['credential_alt']['action'], sprintf(__('Identifiants SNMP « %s », essayés en second', 'printgestion'), $plan['credential_alt']['name']));
        }
        // Adresses éparpillées : une plage par groupe, dites en une ligne.
        $new = array_filter($plan['ranges'], static fn(array $range): bool => $range['action'] === 'create');
        if (count($new) > PluginPrintgestionCollectsetup::MAX_LISTED) {
            $line('create', sprintf(
                __('%1$d plages IP liées aux identifiants SNMP, dans cette entité : %2$s', 'printgestion'),
                count($new),
                PluginPrintgestionCollectsetup::shorten(array_map(
                    static fn(array $range): string => $range['ip_start'] === $range['ip_end'] ? $range['ip_start'] : $range['ip_start'] . '–' . $range['ip_end'],
                    array_values($new)
                ))
            ));
        } else {
            $new = [];
        }
        foreach (array_diff_key($plan['ranges'], $new) as $range) {
            $line($range['action'], sprintf(__('Plage IP « %1$s » (%2$s – %3$s), dans cette entité', 'printgestion'), $range['name'], $range['ip_start'], $range['ip_end']));
            $line(!empty($range['linked']) ? 'reuse' : 'create', sprintf(__('Liaison de la plage « %s » aux identifiants SNMP', 'printgestion'), $range['name']));
        }
        foreach ($plan['modules'] as $modulename => $active) {
            $line($active ? 'active' : 'enable', sprintf(__('Module %s pour la sonde', 'printgestion'), $modulename));
        }
        foreach ($plan['tasks'] as $method => $task_plan) {
            foreach ($task_plan['reuse'] as $task_name) {
                $line('reuse', sprintf(__('%1$s : tâche « %2$s »', 'printgestion'), PluginPrintgestionCollectsetup::getMethodLabel($method), $task_name));
            }
            if ($task_plan['create'] !== null) {
                $line('create', sprintf(__('%1$s : tâche « %2$s », active, pour cette sonde', 'printgestion'), PluginPrintgestionCollectsetup::getMethodLabel($method), $task_plan['create']['name']));
            }
        }
        echo "</ul>";
    }

    /** Configuration en place : liens vers les objets GLPI Inventory, créés ou réutilisés. */
    private function showConfiguration(): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $created = importArrayFromDB((string) $this->fields['created_items']);
        $created = is_array($created) ? $created : [];
        if (empty($this->fields['date_configured'])) {
            echo "<p class='text-muted mb-0'>" . $esc(__('Aucune configuration de collecte créée.', 'printgestion')) . "</p>";
            return;
        }
        $item_html = static function (string $itemtype, int $id) use ($esc, $created): string {
            $item   = class_exists($itemtype) ? getItemForItemtype($itemtype) : false;
            $is_new = in_array($id, array_map('intval', (array) ($created[$itemtype] ?? [])), true);
            $html   = $item instanceof CommonDBTM && $item->getFromDB($id)
                ? "<a href='" . $esc($item->getLinkURL()) . "'>" . $esc($item->getName()) . "</a>"
                : $esc(sprintf(__('n° %d (supprimé ou plugin inactif)', 'printgestion'), $id));
            return $html . " <span class='badge " . ($is_new ? 'bg-blue text-blue-fg' : 'bg-secondary text-secondary-fg') . "'>"
                . $esc($is_new ? __('créé', 'printgestion') : __('réutilisé', 'printgestion')) . "</span>";
        };
        echo "<p class='text-muted'>" . $esc(sprintf(__('Configuration créée le %s.', 'printgestion'), Html::convDateTime((string) $this->fields['date_configured']))) . "</p><ul class='mb-0'>";
        echo "<li>" . $esc(__('Identifiants SNMP :', 'printgestion')) . ' ' . $item_html(SNMPCredential::class, (int) $this->fields['snmpcredentials_id']) . "</li>";
        foreach (PluginPrintgestionCollectsetup::getIds($this->fields['ipranges']) as $range_id) {
            echo "<li>" . $esc(__('Plage IP :', 'printgestion')) . ' ' . $item_html(PluginPrintgestionCollectsetup::RANGE_TYPE, $range_id) . "</li>";
        }
        foreach (array_keys(PluginPrintgestionCollectsetup::METHODS) as $method) {
            foreach (PluginPrintgestionCollectsetup::getTaskIds($this, $method) as $tasks_id) {
                echo "<li>" . $esc(PluginPrintgestionCollectsetup::getMethodLabel($method) . ' :') . ' ' . $item_html('PluginGlpiinventoryTask', $tasks_id) . "</li>";
            }
        }
        echo "</ul>";
    }

    private function showStep4(bool $can_edit): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $status  = (string) $this->fields['status'];
        $id      = (int) $this->getID();
        $counts  = $this->getResultCounts();
        $waiting = self::hasWaiting($counts);
        // Terminé reste vérifiable et relançable : il se termine de lui-même quand plus rien n'attend la sonde.
        $buttons = in_array($status, [self::STATUS_CONFIGURED, self::STATUS_TRIGGERED, self::STATUS_CLOSED], true);
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Configuration et découverte', 'printgestion')) . "</h3></div><div class='card-body'>";
        $this->showConfiguredLine();
        echo "<hr class='my-3'>";

        if ($status === self::STATUS_CONFIGURED) {
            echo "<p>" . $esc(__('La collecte est configurée. Lancez la découverte : la sonde recevra sa consigne, et GLPI tentera de la réveiller.', 'printgestion')) . "</p>";
        }
        if (!empty($this->fields['date_triggered'])) {
            $this->showProgress($can_edit);
        }
        if ($can_edit && $buttons) {
            echo "<form method='post' action='" . $esc(self::getPageURL()) . "' class='d-flex flex-wrap gap-2 mb-3'>" . self::stepField() . Html::hidden('id', ['value' => $id]);
            // Le geste attendu d'abord, en couleur ; « Relancer » est le recours, discret et à l'écart.
            if ($status === self::STATUS_TRIGGERED) {
                echo "<button type='submit' name='verify' value='1' class='btn btn-primary'><i class='ti ti-refresh me-1'></i>" . $esc(__('Vérifier maintenant', 'printgestion')) . "</button>";
                echo "<button type='submit' name='close' value='1' class='btn btn-success'><i class='ti ti-check me-1'></i>" . $esc(__('Terminer le raccordement', 'printgestion')) . "</button>";
                echo "<button type='submit' name='trigger' value='1' class='btn btn-ghost-secondary ms-auto'><i class='ti ti-radar me-1'></i>" . $esc(__('Relancer la découverte', 'printgestion')) . "</button>";
            } elseif ($status === self::STATUS_CLOSED) {
                echo "<button type='submit' name='verify' value='1' class='btn btn-outline-primary'><i class='ti ti-refresh me-1'></i>" . $esc(__('Vérifier de nouveau', 'printgestion')) . "</button>";
                echo "<button type='submit' name='trigger' value='1' class='btn btn-ghost-secondary ms-auto'><i class='ti ti-radar me-1'></i>" . $esc(__('Relancer la découverte', 'printgestion')) . "</button>";
            } else {
                echo "<button type='submit' name='trigger' value='1' class='btn btn-primary'><i class='ti ti-radar me-1'></i>" . $esc(__('Lancer la découverte', 'printgestion')) . "</button>";
            }
            echo Html::closeForm(false);
        }
        // Échéance de la sonde : seulement tant qu'il reste quelque chose à lui faire faire.
        if ($status === self::STATUS_CONFIGURED || ($status === self::STATUS_TRIGGERED && $waiting)) {
            global $CFG_GLPI;

            // Ce qu'attend quelqu'un qui n'est pas devant le PC : une echeance, pas un mode d'emploi sur place.
            $agent = new Agent();
            $known = $agent->getFromDB((int) $this->fields['agents_id']);
            $port  = $known ? ((int) $agent->fields['port'] ?: Agent::DEFAULT_PORT) : Agent::DEFAULT_PORT;
            $note  = "<p class='mb-1'>" . $esc(sprintf(
                __('Sur le PC sonde, ouvrez http://127.0.0.1:%d dans un navigateur et cliquez « Force an Inventory » : la consigne part aussitôt, sans attendre l\'échéance.', 'printgestion'),
                $port
            )) . "</p><p class='mb-0 text-muted small'>"
                . $esc(__('Il faut deux passages : la découverte, puis le relevé des niveaux dès que l\'assistant l\'annonce.', 'printgestion')) . "</p>";
            if (PluginPrintgestionUi::isAdmin()) {
                $note .= "<hr class='my-2'><p class='mb-0 text-muted small'>" . $esc(__('L\'attente maximale est le réglage natif « Fréquence d\'inventaire (en heures) » : ', 'printgestion'))
                    . "<a href='" . $esc($CFG_GLPI['root_doc'] . '/front/inventory.conf.php') . "'>" . $esc(__('Administration → Inventaire', 'printgestion')) . "</a>"
                    . $esc(__(' — il vaut pour tous les agents du serveur.', 'printgestion')) . "</p>";
            }
            // Découverte rendue, seul le relevé des niveaux attend la sonde (fin de découverte, déplacement de sonde) :
            // nommer ce qui partira, pas « la découverte », déjà faite.
            $levels_only = $status === self::STATUS_TRIGGERED
                && (int) ($counts['waiting_discovery'] ?? 0) + (int) ($counts['pending'] ?? 0) === 0
                && (int) ($counts['waiting_inventory'] ?? 0) > 0;
            echo PluginPrintgestionUi::statusLine('info', $known
                ? PluginPrintgestionCollectsetup::getPickupSentence($agent, $levels_only ? __('le relevé des niveaux', 'printgestion') : __('la découverte', 'printgestion'))
                : __('La sonde prendra la consigne à son prochain contact avec GLPI.', 'printgestion'));
            echo PluginPrintgestionUi::foldedNote(__('Gagner l\'attente, si vous êtes devant le PC sonde', 'printgestion'), $note);
        }
        // 1.0.4 (« Relever quand même ») : imprimantes relevées hors de leur entité par cette sonde, et le lien pour les gérer.
        echo PluginPrintgestionDirecttarget::renderRaccordementNotice($this);
        if (!empty($this->fields['date_triggered'])) {
            $this->showResults($can_edit);
        }
        // Au-delà de la limite, plus de relance : un résultat franc et ce qu'il faut faire, plutôt qu'une attente sans fin.
        // La limite part du dernier relevé préparé s'il est plus récent que le lancement (déplacement de sonde).
        $timed_out = $status === self::STATUS_TRIGGERED && $waiting && !empty($this->fields['date_triggered'])
            && self::getVerifyStart($this->fields) < strtotime(Session::getCurrentTime()) - self::VERIFY_LIMIT;
        if ($timed_out) {
            // Deux situations très différentes sous le même mot « en attente » : une adresse dont personne ne
            // répond, et une imprimante trouvée dont le relevé de niveaux n'est pas encore passé. Les confondre
            // envoyait chercher une panne de réseau inexistante, en contredisant la ligne du tableau juste en
            // dessous.
            $minutes = (int) (self::VERIFY_LIMIT / MINUTE_TIMESTAMP);
            $muettes = (int) ($counts['waiting_discovery'] ?? 0) + (int) ($counts['pending'] ?? 0);
            $niveaux = (int) ($counts['waiting_inventory'] ?? 0);
            if ($muettes > 0) {
                echo PluginPrintgestionUi::statusLine('error', sprintf(
                    _n('Vérification arrêtée après %1$d min : %2$d adresse toujours sans réponse', 'Vérification arrêtée après %1$d min : %2$d adresses toujours sans réponse', $muettes, 'printgestion'),
                    $minutes,
                    $muettes
                ));
                echo "<p class='mb-1'>" . $esc(__('Vérifier que le PC sonde est allumé et branché sur le réseau des imprimantes, que les adresses et la communauté SNMP sont les bonnes, puis « Relancer la découverte ». Si la sonde vient seulement de répondre : « Vérifier maintenant ».', 'printgestion')) . "</p>";
            }
            if ($niveaux > 0) {
                echo PluginPrintgestionUi::statusLine('info', sprintf(
                    _n('Vérification arrêtée après %1$d min : %2$d imprimante trouvée, son relevé de niveaux n\'est pas encore passé', 'Vérification arrêtée après %1$d min : %2$d imprimantes trouvées, leur relevé de niveaux n\'est pas encore passé', $niveaux, 'printgestion'),
                    $minutes,
                    $niveaux
                ));
                echo "<p class='mb-1'>" . $esc(__('Il n\'y a rien de cassé : le relevé est préparé et partira au prochain appel de la sonde. Pour ne pas attendre, ouvrir http://127.0.0.1:62354/now depuis le PC sonde, puis « Vérifier maintenant ».', 'printgestion')) . "</p>";
            }
        }
        if ($can_edit && $status === self::STATUS_TRIGGERED && $waiting && !$timed_out) {
            echo "<p class='text-muted small mt-2 mb-0'>" . $esc(sprintf(__('Vérification automatique toutes les 60 secondes tant que des résultats sont en attente, pendant %d minutes au plus.', 'printgestion'), (int) (self::VERIFY_LIMIT / MINUTE_TIMESTAMP))) . "</p>";
            echo "<form method='post' action='" . $esc(self::getPageURL()) . "' id='pg-racc-autoverify' class='d-none'>"
                . self::stepField() . Html::hidden('id', ['value' => $id]) . Html::hidden('verify', ['value' => 1]) . Html::hidden('auto', ['value' => 1])
                . Html::closeForm(false);
            echo "<script>setTimeout(function () { var form = document.getElementById('pg-racc-autoverify'); if (form) { form.submit(); } }, 60000);</script>";
        }
        echo "</div></div>";
    }

    /** Avancement des tâches de la sonde depuis le déclenchement. */
    private function showProgress(bool $can_edit = false): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if (!PluginPrintgestionCollectsetup::isAvailable()) {
            // Cause (plugin absent ou inactif) dans la carte Santé et l'onglet de l'entité : ici, l'état seul.
            echo PluginPrintgestionUi::statusLine('error', __('Avancement indisponible — contactez l\'administrateur', 'printgestion'));
            return;
        }
        $progress = PluginPrintgestionCollectsetup::getProgress($this);
        if ($progress['discovery_failed']) {
            [$icon, $class, $text] = ['ti-alert-octagon', 'text-danger', sprintf(__('Découverte en erreur : %s', 'printgestion'), PluginPrintgestionCollectsetup::groupMessages($progress['discovery']['errors']) ?: $progress['discovery_message'])];
        } elseif ($progress['discovery_finished']) {
            [$icon, $class, $text] = ['ti-circle-check', 'text-success', sprintf(__('Découverte terminée : %s', 'printgestion'), $progress['discovery_message'])];
        } elseif ($progress['discovery']['pending'] > 0) {
            [$icon, $class, $text] = ['ti-hourglass', 'text-muted', __('Découverte préparée, pas encore rendue par la sonde.', 'printgestion')];
        } else {
            [$icon, $class, $text] = ['ti-alert-triangle', 'text-warning', __('Aucune découverte en attente ni rendue pour cette sonde : relancez-la.', 'printgestion')];
        }
        echo "<div class='mb-3'><div class='text-muted small mb-1'>" . $esc(sprintf(__('Découverte lancée le %s.', 'printgestion'), Html::convDateTime((string) $this->fields['date_triggered']))) . "</div>";
        echo "<div class='{$class}'><i class='ti {$icon} me-1'></i>" . $esc($text) . "</div>";
        $text = empty($this->fields['date_inventory_prepared'])
            ? __('Relevé des niveaux : préparé automatiquement à la vérification qui suit la fin de la découverte.', 'printgestion')
            : sprintf(
                __('Relevé des niveaux préparé le %1$s : %2$d équipement(s) relevé(s), %3$d en attente de la sonde.', 'printgestion'),
                Html::convDateTime((string) $this->fields['date_inventory_prepared']),
                count($progress['inventory']['done']),
                $progress['inventory']['pending']
            );
        echo "<div class='text-muted'><i class='ti ti-droplet me-1'></i>" . $esc($text) . "</div></div>";
    }

    /**
     * Options du transfert natif de « Ramener ici » : celles du profil « complete » que GLPI installe (historique,
     * réseau, documents, contrats, tickets, fournisseurs, infocom suivent l'imprimante), sans aucun nettoyage — rien
     * n'est supprimé ailleurs. Lieu gardé (keep_location). Cartouches : jamais concernées, « Ramener ici » n'étant
     * pas proposé pour une imprimante qui en a (adoptRefusal()).
     */
    const TRANSFER_OPTIONS = [
        'keep_ticket'         => 2,
        'keep_networklink'    => 2,
        'keep_reservation'    => 1,
        'keep_history'        => 1,
        'keep_device'         => 1,
        'keep_infocom'        => 1,
        'keep_dc_monitor'     => 1,
        'clean_dc_monitor'    => 0,
        'keep_dc_phone'       => 1,
        'clean_dc_phone'      => 0,
        'keep_dc_peripheral'  => 1,
        'clean_dc_peripheral' => 0,
        'keep_dc_printer'     => 1,
        'clean_dc_printer'    => 0,
        'keep_supplier'       => 1,
        'clean_supplier'      => 0,
        'keep_contact'        => 1,
        'clean_contact'       => 0,
        'keep_contract'       => 1,
        'clean_contract'      => 0,
        'keep_disk'           => 1,
        'keep_software'       => 1,
        'clean_software'      => 0,
        'keep_document'       => 1,
        'clean_document'      => 0,
        'keep_cartridgeitem'  => 1,
        'clean_cartridgeitem' => 0,
        'keep_cartridge'      => 1,
        'keep_consumable'     => 1,
        'keep_certificate'    => 1,
        'clean_certificate'   => 0,
        'lock_updated_fields' => 0,
        'keep_location'       => 1,
    ];

    /** Noms d'entité déjà lus pendant cette requête. */
    private static array $entity_names = [];

    /** Nom d'une entité, ou son numéro seul si l'utilisateur n'y a pas accès. */
    private static function entityName(int $entities_id): string {
        return self::$entity_names[$entities_id] ??= Session::haveAccessToEntity($entities_id)
            ? Dropdown::getDropdownName('glpi_entities', $entities_id)
            : sprintf(__('entité n° %d, hors de vos droits', 'printgestion'), $entities_id);
    }

    /**
     * Fiche créée avant la mise en place de la collecte de ce raccordement ($boundary : date de configuration, qui
     * ne bouge plus quand la découverte est relancée). Date inconnue : réputée plus ancienne — c'est le cas prudent.
     */
    public static function existedBefore(?string $date_creation, ?string $boundary): bool {
        $created = (int) strtotime((string) $date_creation);
        $limit   = (int) strtotime((string) $boundary);
        if ($created <= 0 || $limit <= 0) {
            return true;
        }
        return $created < $limit;
    }

    /** Date qui sépare les fiches déjà là de celles arrivées avec ce raccordement. */
    private function getCreationBoundary(): string {
        foreach (['date_configured', 'date_triggered', 'date_creation'] as $field) {
            if (!empty($this->fields[$field])) {
                return (string) $this->fields[$field];
            }
        }
        return '';
    }

    /**
     * « Ramener ici » : chaîne vide s'il est proposé, sinon la raison.
     * - same + corbeille : simple restauration (droit de supprimer l'imprimante) ; same sans corbeille : rien à faire ;
     * - sister : jamais — une imprimante d'une entité sœur y est le plus souvent à sa place (contrat, facturation) :
     *   c'est la collecte qui doit la rejoindre (déplacer la sonde, ou relever l'imprimante dans son entité) ;
     * - ancestor (entité mère, déjà relevée là où elle est) : à la corbeille, restaurée sur place, sans transfert ;
     *   sinon seulement une fiche arrivée avec ce raccordement (rangée là par l'entité par défaut ou une règle),
     *   'ancestor' pour une fiche d'avant ;
     * - descendant (entité fille) et other (ni mère, ni fille, ni sœur) : seulement pour une fiche arrivée avec ce
     *   raccordement (created_after) — une fiche d'avant y est sans doute à sa place, avec ses tickets ;
     * - duplicate : partout où « Restaurer » ou « Ramener ici » serait proposé, quand une autre imprimante hors corbeille
     *   porte le même numéro de série — ce serait un doublon (avant contrat, lieu, cartouches et droits) ;
     * - contract / location : contrat ou lieu que l'entité du raccordement ne voit pas — le transfert de GLPI le
     *   déplacerait ou le copierait ; cartridges : le transfert déplacerait ou copierait les références de cartouches
     *   hors du catalogue ;
     * - rights : modifier l'imprimante, droit natif « Transfert » en mode multi-entité, et restaurer si besoin.
     *
     * @param array $f relation, in_trash, created_after, duplicate, contract_elsewhere, location_elsewhere,
     *                 has_cartridges, can_update, can_restore, can_transfer
     */
    public static function adoptRefusal(array $f): string {
        $relation  = (string) ($f['relation'] ?? 'other');
        $trash     = !empty($f['in_trash']);
        $duplicate = !empty($f['duplicate']);
        if ($relation === 'same') {
            if (!$trash) {
                return 'nothing';
            }
            return $duplicate ? 'duplicate' : (!empty($f['can_restore']) ? '' : 'rights');
        }
        if ($relation === 'sister') {
            return 'sister';
        }
        if ($relation === 'ancestor') {
            if ($trash) {
                // Une entité mère est à portée de la sonde : sortir de la corbeille suffit, rien ne change d'entité.
                return $duplicate ? 'duplicate' : (!empty($f['can_restore']) ? '' : 'rights');
            }
            if (empty($f['created_after'])) {
                return 'ancestor';
            }
        } elseif (empty($f['created_after'])) {
            return $relation === 'descendant' ? 'descendant' : 'other';
        }
        if ($duplicate) {
            return 'duplicate';
        }
        if (!empty($f['contract_elsewhere'])) {
            return 'contract';
        }
        if (!empty($f['location_elsewhere'])) {
            return 'location';
        }
        if (!empty($f['has_cartridges'])) {
            return 'cartridges';
        }
        if (empty($f['can_update']) || empty($f['can_transfer']) || ($trash && empty($f['can_restore']))) {
            return 'rights';
        }
        return '';
    }

    /** Pourquoi « Ramener ici » n'est pas proposé, en une phrase (bulle). */
    private static function getAdoptRefusalText(string $code): string {
        return match ($code) {
            'sister'     => __('Pas de « Ramener ici » : entité sœur, la fiche y est sans doute à sa place. C\'est la collecte qui doit la rejoindre (voir le bandeau).', 'printgestion'),
            'other'      => __('Pas de « Ramener ici » : la fiche existait avant ce raccordement, dans une entité sans lien direct avec celle-ci.', 'printgestion'),
            'descendant' => __('Pas de « Ramener ici » : la fiche existait avant ce raccordement, dans une entité fille. Elle y est sans doute à sa place, avec ses tickets.', 'printgestion'),
            'ancestor'   => __('Pas de « Ramener ici » : la fiche existait avant ce raccordement, dans une entité mère. Elle est relevée là où elle est.', 'printgestion'),
            'duplicate'  => __('Pas de « Restaurer » ni de « Ramener ici » : une autre fiche, hors corbeille, porte le même numéro de série (ce serait un doublon).', 'printgestion'),
            'contract'   => __('Pas de « Ramener ici » : un contrat de l\'imprimante est rangé dans son entité actuelle.', 'printgestion'),
            'location'   => __('Pas de « Ramener ici » : son lieu est rangé dans son entité actuelle (le transfert le recopierait sans son code).', 'printgestion'),
            'cartridges' => __('Pas de « Ramener ici » : des cartouches sont enregistrées sur l\'imprimante. À faire avec le transfert de GLPI, en choisissant le profil.', 'printgestion'),
            'rights'     => __('Pas de « Ramener ici » : il faut pouvoir modifier l\'imprimante et utiliser le transfert de GLPI.', 'printgestion'),
            default      => '',
        };
    }

    /**
     * Imprimantes d'un raccordement, lues en une fois : fiche (nom, entité, corbeille, création), contrat ou lieu que
     * l'entité $to ne voit pas, cartouches natives, numéro de série porté par une autre fiche hors corbeille.
     *
     * @param int[] $printers_ids
     * @return array<int, array> id => champs de la fiche + contract_elsewhere, location_elsewhere, has_cartridges,
     *                           duplicate
     */
    private static function getPrinterFacts(array $printers_ids, int $to): array {
        global $DB;

        $ids   = array_values(array_unique(array_filter(array_map('intval', $printers_ids))));
        $facts = [];
        if ($ids === []) {
            return $facts;
        }
        $locations = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'serial', 'entities_id', 'is_deleted', 'date_creation', 'locations_id'],
            'FROM'   => Printer::getTable(),
            'WHERE'  => ['id' => $ids],
        ]) as $row) {
            $facts[(int) $row['id']] = $row + ['contract_elsewhere' => false, 'location_elsewhere' => false, 'has_cartridges' => false, 'duplicate' => false];
            if ((int) $row['locations_id'] > 0) {
                $locations[(int) $row['locations_id']][] = (int) $row['id'];
            }
        }
        if ($facts === []) {
            return $facts;
        }
        // Vu depuis $to : rangé dans $to même, ou récursif dans une de ses entités mères.
        $ancestors = getAncestorsOf('glpi_entities', $to);
        $visible   = static fn(array $row): bool => (int) $row['entities_id'] === $to
            || ((int) $row['is_recursive'] === 1 && isset($ancestors[(int) $row['entities_id']]));
        foreach ($DB->request([
            'SELECT'     => ['ci.items_id', 'c.entities_id', 'c.is_recursive'],
            'FROM'       => 'glpi_contracts_items AS ci',
            'INNER JOIN' => ['glpi_contracts AS c' => ['ON' => ['ci' => 'contracts_id', 'c' => 'id']]],
            'WHERE'      => ['ci.itemtype' => Printer::class, 'ci.items_id' => array_keys($facts)],
        ]) as $row) {
            if (!$visible($row)) {
                $facts[(int) $row['items_id']]['contract_elsewhere'] = true;
            }
        }
        if ($locations !== []) {
            foreach ($DB->request([
                'SELECT' => ['id', 'entities_id', 'is_recursive'],
                'FROM'   => Location::getTable(),
                'WHERE'  => ['id' => array_keys($locations)],
            ]) as $row) {
                if (!$visible($row)) {
                    foreach ($locations[(int) $row['id']] as $printers_id) {
                        $facts[$printers_id]['location_elsewhere'] = true;
                    }
                }
            }
        }
        foreach ($DB->request([
            'SELECT'   => ['printers_id'],
            'DISTINCT' => true,
            'FROM'     => Cartridge::getTable(),
            'WHERE'    => ['printers_id' => array_keys($facts)],
        ]) as $row) {
            $facts[(int) $row['printers_id']]['has_cartridges'] = true;
        }
        // Numéro de série porté par une autre fiche hors corbeille : la restaurer ou la ramener ferait un doublon.
        $serials = array_column($facts, 'serial', 'id');
        foreach (PluginPrintgestionPrinterexclusion::findActiveTwins($serials, PluginPrintgestionPrinterexclusion::getSerialHolders($serials)) as $printers_id => $twin) {
            $facts[$printers_id]['duplicate'] = true;
        }
        return $facts;
    }

    /**
     * Tout ce qui décide de « Ramener ici » pour une imprimante, sauf les droits. $relation : position de l'entité de
     * l'imprimante vue de celle du raccordement (PluginPrintgestionEntityscope::relation()).
     */
    private function getAdoptFlags(array $fact, string $relation): array {
        return [
            'relation'           => $relation,
            'in_trash'           => (int) $fact['is_deleted'] === 1,
            'created_after'      => !self::existedBefore($fact['date_creation'] ?? null, $this->getCreationBoundary()),
            'duplicate'          => !empty($fact['duplicate']),
            'contract_elsewhere' => !empty($fact['contract_elsewhere']),
            'location_elsewhere' => !empty($fact['location_elsewhere']),
            'has_cartridges'     => !empty($fact['has_cartridges']),
        ];
    }

    /**
     * « Ramener ici » : l'imprimante, trouvée par ce raccordement, passe dans son entité par le transfert natif de
     * GLPI (et sort de la corbeille si elle y était) ; à la corbeille d'une entité mère, elle est seulement restaurée. Toutes les conditions de adoptRefusal() revérifiées ici, avec
     * les droits réels sur la fiche ; l'entité est relue après le transfert, qui n'annonce pas ses échecs.
     *
     * @return array ['ok' => bool, 'level' => string, 'message' => string]
     */
    private function adoptPrinter(int $printers_id): array {
        $to      = (int) $this->fields['entities_id'];
        $printer = new Printer();
        $known   = $printers_id > 0 && countElementsInTable(self::IPS_TABLE, [
            'plugin_printgestion_raccordements_id' => (int) $this->getID(),
            'itemtype'                             => Printer::class,
            'items_id'                             => $printers_id,
        ]) > 0;
        // Jamais sur une imprimante que ce raccordement n'a pas trouvée : l'identifiant vient du formulaire.
        if (!$known || !$printer->getFromDB($printers_id)) {
            return ['ok' => false, 'level' => 'error', 'message' => __('Imprimante inconnue de ce raccordement.', 'printgestion')];
        }
        $name     = (string) $printer->fields['name'];
        $from     = (int) $printer->fields['entities_id'];
        $trash    = (int) $printer->fields['is_deleted'] === 1;
        $relation = PluginPrintgestionEntityscope::relation($to, $from);
        $fact     = self::getPrinterFacts([$printers_id], $to)[$printers_id] ?? null;
        if ($fact === null) {
            return ['ok' => false, 'level' => 'error', 'message' => __('Imprimante inconnue de ce raccordement.', 'printgestion')];
        }
        $flags = $this->getAdoptFlags($fact, $relation) + [
            'can_update'   => $printer->can($printers_id, UPDATE),
            'can_restore'  => !$trash || $printer->can($printers_id, DELETE),
            'can_transfer' => Session::haveRight(Transfer::$rightname, READ) && Session::isMultiEntitiesMode() && Session::haveAccessToEntity($to),
        ];
        $refusal = self::adoptRefusal($flags);
        if ($refusal === 'nothing') {
            return ['ok' => false, 'level' => 'info', 'message' => sprintf(__('« %s » est déjà dans cette entité, hors de la corbeille : rien à faire.', 'printgestion'), $name)];
        }
        if ($refusal !== '') {
            return ['ok' => false, 'level' => 'error', 'message' => self::getAdoptRefusalText($refusal)];
        }

        $from_name = self::entityName($from);
        // Entité mère à la corbeille : déjà à portée de la sonde, la restaurer suffit — rien ne change d'entité.
        $move      = $from !== $to && !($relation === 'ancestor' && $trash);
        if ($move) {
            try {
                (new Transfer())->moveItems([Printer::class => [$printers_id]], $to, self::TRANSFER_OPTIONS);
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('raccordement', sprintf('Raccordement #%1$d : transfert de l\'imprimante %2$d vers l\'entité %3$d interrompu.', $this->getID(), $printers_id, $to), $e);
            }
            // moveItems() annule et journalise lui-même une erreur, sans la renvoyer : l'entité relue fait foi.
            if (!$printer->getFromDB($printers_id) || (int) $printer->fields['entities_id'] !== $to) {
                PluginPrintgestionLogger::error('raccordement', sprintf('Raccordement #%1$d : imprimante %2$d toujours dans l\'entité %3$d après le transfert vers %4$d.', $this->getID(), $printers_id, $from, $to));
                return ['ok' => false, 'level' => 'error', 'message' => sprintf(__('Le transfert de « %s » n\'a pas abouti, rien n\'a changé : voir le journal des erreurs de GLPI.', 'printgestion'), $name)];
            }
        }
        if ($trash && !$printer->restore(['id' => $printers_id])) {
            PluginPrintgestionLogger::error('raccordement', sprintf('Raccordement #%1$d : imprimante %2$d non restaurée.', $this->getID(), $printers_id));
            return ['ok' => false, 'level' => 'error', 'message' => $move
                ? sprintf(__('« %s » est transférée ici mais reste à la corbeille : la restaurer depuis sa fiche.', 'printgestion'), $name)
                : sprintf(__('GLPI a refusé de restaurer « %s » : voir le journal Print Gestion.', 'printgestion'), $name)];
        }
        PluginPrintgestionLogger::info('raccordement', sprintf(
            'Raccordement #%1$d : imprimante %2$d %3$s par %4$s.',
            $this->getID(),
            $printers_id,
            $move ? sprintf('transférée de l\'entité %d vers l\'entité %d', $from, $to) : 'restaurée',
            getUserName((int) Session::getLoginUserID())
        ));
        return ['ok' => true, 'level' => 'success', 'message' => $move
            ? sprintf(__('« %1$s » transférée ici depuis « %2$s » (transfert de GLPI)%3$s.', 'printgestion'), $name, $from_name, $trash ? __(', et sortie de la corbeille', 'printgestion') : '')
            : sprintf(__('« %s » sortie de la corbeille.', 'printgestion'), $name)];
    }

    /**
     * Résultat adresse par adresse. Imprimantes dont la fiche est hors de portée : un bandeau orange qui dit d'où
     * elles viennent (fiches d'avant le raccordement, ou arrivées depuis) et propose le bon geste — déplacer la
     * sonde quand elles sont toutes dans une même autre entité, les relever là où elles sont, ou « Ramener ici »
     * ligne par ligne quand c'est sûr.
     *
     * Gros parc : équipements, niveaux, entités et contrats lus en une fois pour tout le tableau, plus une requête
     * par ligne (la page se recharge toutes les 60 s pendant une installation).
     */
    private function showResults(bool $can_edit = false): void {
        global $DB;

        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ips     = $this->getIpsForDisplay();
        $labels  = self::getResultLabels();
        $counts  = $this->getResultCounts();
        $to      = (int) $this->fields['entities_id'];
        $id      = (int) $this->getID();
        $actions = $can_edit && in_array((string) $this->fields['status'], [self::STATUS_TRIGGERED, self::STATUS_CLOSED], true);
        // Le bouton de l'étape 4 change de nom une fois le raccordement terminé : le détail cite le bon.
        $verify_label = (string) $this->fields['status'] === self::STATUS_CLOSED ? __('Vérifier de nouveau', 'printgestion') : __('Vérifier maintenant', 'printgestion');

        echo "<div class='d-flex flex-wrap gap-2 mb-2'>";
        foreach ($labels as $result => [$label, $class]) {
            if (!empty($counts[$result])) {
                echo "<span class='badge {$class}'>" . $esc($label . ' : ' . (int) $counts[$result]) . "</span>";
            }
        }
        echo "</div>";

        // Équipements par type, lus en une fois.
        $by_type = [];
        foreach ($ips as $row) {
            $itemtype = (string) ($row['itemtype'] ?? '');
            if ((int) $row['items_id'] > 0 && $itemtype !== '' && is_a($itemtype, CommonDBTM::class, true)) {
                $by_type[$itemtype][(int) $row['items_id']] = (int) $row['items_id'];
            }
        }
        $names = [];
        foreach ($by_type as $itemtype => $ids) {
            if ($itemtype === Printer::class) {
                continue;
            }
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => $itemtype::getTable(), 'WHERE' => ['id' => array_values($ids)]]) as $item) {
                $names[$itemtype][(int) $item['id']] = (string) $item['name'];
            }
        }
        $printers = self::getPrinterFacts(array_values($by_type[Printer::class] ?? []), $to);
        foreach ($printers as $printers_id => $fact) {
            $names[Printer::class][$printers_id] = (string) $fact['name'];
        }
        $levels = [];
        if ($printers !== []) {
            foreach ($DB->request([
                'SELECT'  => ['printers_id', 'COUNT' => 'id AS n'],
                'FROM'    => 'glpi_printers_cartridgeinfos',
                'WHERE'   => ['printers_id' => array_keys($printers)],
                'GROUPBY' => ['printers_id'],
            ]) as $row) {
                $levels[(int) $row['printers_id']] = (int) $row['n'];
            }
        }

        // Imprimantes hors de portée : d'où elles viennent, et ce que « Ramener ici » peut faire pour chacune. Relevées
        // dans une entité mère : « Ramener ici » aussi, pour une fiche arrivée avec ce raccordement (adoptRefusal()).
        $can_transfer = Session::haveRight(Transfer::$rightname, READ) && Session::isMultiEntitiesMode() && Session::haveAccessToEntity($to);
        $relations    = [];
        $adopt        = [];
        $lines        = [];
        foreach ($ips as $row) {
            $printers_id = (int) $row['items_id'];
            if ((string) ($row['itemtype'] ?? '') !== Printer::class || !isset($printers[$printers_id])) {
                continue;
            }
            $fact     = $printers[$printers_id];
            $from     = (int) $fact['entities_id'];
            $relation = $relations[$from] ??= PluginPrintgestionEntityscope::relation($to, $from);
            $wrong    = $row['result'] === 'wrong_entity';
            if (!$wrong && $relation !== 'ancestor') {
                continue;
            }
            $flags    = $this->getAdoptFlags($fact, $relation);
            // Droits à l'affichage : ceux du profil et l'accès à l'entité de la fiche ; la fiche elle-même est
            // revérifiée au clic (adoptPrinter()).
            $access              = Session::haveAccessToEntity($from);
            $adopt[$printers_id] = self::adoptRefusal($flags + [
                'can_update'   => Printer::canUpdate() && $access,
                'can_restore'  => Printer::canDelete() && $access,
                'can_transfer' => $can_transfer,
            ]);
            $lines[] = ['wrong' => $wrong, 'from' => $from, 'relation' => $relation, 'in_trash' => $flags['in_trash'], 'created_after' => $flags['created_after'], 'adopt' => $adopt[$printers_id]];
        }
        if (!empty($counts['wrong_entity'])) {
            $this->showWrongEntityBanner((int) $counts['wrong_entity'], self::bannerGroups($lines, $actions), $relations, $actions);
        }

        $silent  = array_filter($ips, static fn(array $row): bool => $row['result'] === 'no_snmp' && empty($row['itemtype']));
        $group   = count($silent) > self::GROUP_NO_RESPONSE;
        $entries = [];
        // 1.0.3 : imprimantes trouvées que les sondes ne remontent plus, lues en une fois.
        $excluded = PluginPrintgestionPrinterexclusion::getExcludedIds(array_keys($printers));
        foreach ($ips as $row) {
            if ($group && $row['result'] === 'no_snmp' && empty($row['itemtype'])) {
                continue;
            }
            [$label, $class] = $labels[$row['result']] ?? [$row['result'], 'bg-secondary text-secondary-fg'];
            $itemtype        = (string) ($row['itemtype'] ?? '');
            $items_id        = (int) $row['items_id'];
            $item            = '—';
            $level_count     = '—';
            if ($items_id > 0 && is_a($itemtype, CommonDBTM::class, true)) {
                $name = (string) ($names[$itemtype][$items_id] ?? '');
                $item = "<a href='" . $esc($itemtype::getFormURLWithID($items_id)) . "'>" . $esc($name !== '' ? $name : sprintf(__('n° %d', 'printgestion'), $items_id)) . "</a>"
                    . " <span class='text-muted small'>" . $esc($itemtype::getTypeName(1)) . "</span>";
                if ($itemtype === Printer::class) {
                    $level_count = (string) ($levels[$items_id] ?? 0);
                    // 1.0.3 : une imprimante trouvée que la sonde ne doit plus remonter.
                    if ($can_edit && Printer::canDelete()) {
                        $item .= isset($excluded[$items_id])
                            ? " <span class='text-muted small'><i class='ti ti-eye-off'></i> " . $esc(__('ne remonte plus', 'printgestion')) . "</span>"
                            : " <a class='btn btn-sm btn-ghost-secondary ms-1' href='" . $esc(PluginPrintgestionPrinterexclusion::getPageURL($items_id)) . "' title='" . $esc(__('Ne plus remonter', 'printgestion')) . "'><i class='ti ti-eye-off'></i></a>";
                    }
                }
            }
            // Entité lue sur la fiche quand elle est connue (à jour même après un transfert fait ailleurs).
            $fact     = $itemtype === Printer::class ? ($printers[$items_id] ?? null) : null;
            $entities = $fact !== null ? (int) $fact['entities_id'] : ($row['items_entities_id'] === null ? null : (int) $row['items_entities_id']);
            $entity   = $entities === null ? '—' : $esc(self::entityName($entities));
            $relation = $fact !== null ? ($relations[(int) $fact['entities_id']] ??= PluginPrintgestionEntityscope::relation($to, (int) $fact['entities_id'])) : '';
            if ($relation !== '' && $relation !== 'same') {
                $entity .= "<div class='text-muted small'>" . $esc(PluginPrintgestionEntityscope::relationLabel($relation)) . "</div>";
            }
            // « Ramener ici » : transfert natif, seulement quand il ne casse rien (adoptRefusal()) ; sinon la raison
            // (lignes « Dans une autre entité » seulement : une imprimante relevée n'a rien à expliquer).
            if ($actions && $fact !== null && isset($adopt[$items_id])) {
                if ($adopt[$items_id] === '') {
                    // Même entité, ou entité mère à la corbeille : restaurée sur place (adoptPrinter()).
                    $restore_only = (int) $fact['entities_id'] === $to || ($relation === 'ancestor' && (int) $fact['is_deleted'] === 1);
                    $confirm      = $restore_only
                        ? sprintf(__('Sortir « %s » de la corbeille ?', 'printgestion'), (string) $fact['name'])
                        : sprintf(__('Transférer « %1$s » de « %2$s » vers « %3$s » avec le transfert de GLPI ? Son historique, ses documents, ses tickets et son réseau la suivent.', 'printgestion'), (string) $fact['name'], self::entityName((int) $fact['entities_id']), self::entityName($to));
                    $entity .= "<form method='post' action='" . $esc(self::getPageURL()) . "' class='mt-1'>" . self::stepField()
                        . Html::hidden('id', ['value' => $id])
                        . Html::hidden('printers_id', ['value' => $items_id])
                        . "<button type='submit' name='adopt_printer' value='1' class='btn btn-sm btn-outline-primary' onclick=\"return confirm(" . $esc(json_encode($confirm)) . ");\">"
                        . "<i class='ti ti-arrow-back-up me-1'></i>" . $esc($restore_only ? __('Restaurer', 'printgestion') : __('Ramener ici', 'printgestion')) . "</button>"
                        . Html::closeForm(false);
                } elseif ($row['result'] === 'wrong_entity' && !in_array($adopt[$items_id], ['nothing', 'ancestor'], true)) {
                    $entity .= PluginPrintgestionUi::hint(self::getAdoptRefusalText($adopt[$items_id]));
                }
            }
            $entries[] = [
                'row_class' => $row['result'] === 'wrong_entity' ? 'table-warning' : '',
                'ip'        => "<span class='font-monospace'>" . $esc($row['ip']) . "</span>",
                'result'    => "<span class='badge {$class}'>" . $esc($label) . "</span>",
                'item'      => $item,
                'entity'    => $entity,
                'levels'    => $level_count,
                'detail'    => "<span class='small'>" . $esc(self::getResultDetail($row, $fact, $relation, $verify_label)) . "</span>",
            ];
        }
        // Adresses muettes regroupées : la cellule Équipement s'étend sur les quatre dernières colonnes ; Entité,
        // Niveaux et Détail ne sont donc pas dans la ligne.
        if ($group) {
            [$label, $class] = $labels['no_snmp'];
            $entries[] = [
                'ip'           => "<span class='font-monospace small'>" . $esc(self::summarizeIps(array_map(static fn(array $row): int => (int) $row['ip_num'], $silent))) . "</span>",
                'result'       => "<span class='badge {$class}'>" . $esc($label) . "</span>",
                'item'         => "<span class='small'>" . $esc(sprintf(__('%d adresses sans aucune réponse : éteintes, inutilisées, SNMP désactivé ou autre communauté.', 'printgestion'), count($silent))) . "</span>",
                'item_colspan' => 4,
            ];
        }
        // Aucune adresse : pas de tableau, plutôt que le « No results found » du gabarit.
        if (empty($entries)) {
            return;
        }
        // data-pg-noclick : comme avant, la ligne ne s'ouvre pas d'un clic (le lien de l'équipement ferait quitter
        // l'assistant) ; le formulaire « Ramener ici » reste dans sa cellule.
        echo "<div data-pg-noclick='1'>" . PluginPrintgestionUi::datatable([
            'ip'     => __('Adresse', 'printgestion'),
            'result' => __('Résultat', 'printgestion'),
            'item'   => __('Équipement', 'printgestion'),
            'entity' => __('Entité', 'printgestion'),
            'levels' => __('Niveaux', 'printgestion'),
            'detail' => __('Détail', 'printgestion'),
        ], $entries, ['ip' => 'raw_html', 'result' => 'raw_html', 'item' => 'raw_html', 'entity' => 'raw_html', 'detail' => 'raw_html']) . "</div>";
    }

    /**
     * Bandeau orange, le calcul seul (testé sans base). $lines : une ligne par imprimante « Dans une autre entité »
     * (wrong) ou relevée dans une entité mère, avec from (entité de la fiche), relation, in_trash, created_after et adopt
     * (adoptRefusal()). Seules les lignes « Dans une autre entité » comptent :
     * - trash_here / trash_up : à la corbeille de cette entité / d'une entité mère — à portée de la sonde une fois sorties
     *   de la corbeille (« Restaurer », sur place), jamais dans before ni after ;
     * - before / after (entité => nombre) : les autres, fiches d'avant le raccordement ou arrivées avec lui ;
     * - trash_restorable, trash_up_restorable, after_adoptable : celles qui ont vraiment le bouton ($actions) — le
     *   bandeau ne le promet que si toutes l'ont ;
     * - trash_duplicate : à la corbeille (ici ou entité mère) et doublon de numéro de série, jamais restaurée.
     */
    public static function bannerGroups(array $lines, bool $actions): array {
        $groups = ['before' => [], 'after' => [], 'trash_here' => 0, 'trash_up' => 0, 'trash_restorable' => 0, 'trash_up_restorable' => 0, 'trash_duplicate' => 0, 'after_adoptable' => 0];
        foreach ($lines as $line) {
            if (empty($line['wrong'])) {
                continue;
            }
            $relation = (string) $line['relation'];
            $adopt    = (string) $line['adopt'];
            if (!empty($line['in_trash']) && in_array($relation, ['same', 'ancestor'], true)) {
                $here = $relation === 'same';
                $groups[$here ? 'trash_here' : 'trash_up']++;
                if ($adopt === 'duplicate') {
                    $groups['trash_duplicate']++;
                } elseif ($actions && $adopt === '') {
                    $groups[$here ? 'trash_restorable' : 'trash_up_restorable']++;
                }
                continue;
            }
            // Hors corbeille dans cette entité : la fiche y est arrivée depuis la vérification, plus rien à en dire.
            if ($relation === 'same') {
                continue;
            }
            $key                 = !empty($line['created_after']) ? 'after' : 'before';
            $from                = (int) $line['from'];
            $groups[$key][$from] = ($groups[$key][$from] ?? 0) + 1;
            if ($actions && $key === 'after' && $adopt === '') {
                $groups['after_adoptable']++;
            }
        }
        return $groups;
    }

    /**
     * « Déplacer la sonde vers … » (calcul seul) : l'entité à proposer, ou -1. Toutes les fiches pas relevées dans une
     * même autre entité, et aucune fiche à la corbeille à portée qui pourrait être restaurée : sinon la sonde est
     * peut-être au bon endroit. Un doublon de numéro de série, jamais restauré, ne retient pas le bouton. Le bandeau
     * vérifie ensuite que la sonde ne perdrait rien de ce qu'elle relève déjà (countLostByMove()).
     */
    public static function moveSuggestion(array $groups): int {
        $elsewhere = array_keys($groups['before'] + $groups['after']);
        if (count($elsewhere) !== 1 || $groups['trash_here'] + $groups['trash_up'] - $groups['trash_duplicate'] > 0) {
            return -1;
        }
        return (int) $elsewhere[0];
    }

    /**
     * Ce qu'un déplacement de cette sonde vers $target changerait, d'après ses raccordements : moveBalance(). Une requête.
     *
     * @return array{lost: int, before: int, gained: int}
     */
    public static function getMoveBalance(int $agents_id, int $target): array {
        global $DB;

        if ($agents_id <= 0 || $target < 0) {
            return ['lost' => 0, 'before' => 0, 'gained' => 0];
        }
        $rows = [];
        foreach ($DB->request([
            'SELECT'     => ['i.items_id', 'i.result', 'r.entities_id AS range_entity', 'r.date_configured', 'r.date_triggered', 'r.date_creation', 'p.entities_id AS printer_entity', 'p.date_creation AS printer_creation'],
            'FROM'       => self::IPS_TABLE . ' AS i',
            'INNER JOIN' => [
                self::getTable() . ' AS r'    => ['ON' => ['i' => 'plugin_printgestion_raccordements_id', 'r' => 'id']],
                Printer::getTable() . ' AS p' => ['ON' => ['i' => 'items_id', 'p' => 'id']],
            ],
            'WHERE'      => [
                'r.agents_id'  => $agents_id,
                'r.status'     => [self::STATUS_TRIGGERED, self::STATUS_CLOSED],
                'i.itemtype'   => Printer::class,
                'i.result'     => ['found', 'no_levels', 'waiting_inventory', 'wrong_entity'],
                'p.is_deleted' => 0,
            ],
        ]) as $row) {
            // Même limite que le bandeau (getCreationBoundary()) : configuration, sinon déclenchement, sinon création.
            $boundary = (string) ($row['date_configured'] ?: ($row['date_triggered'] ?: $row['date_creation']));
            $rows[]   = [
                'id'             => (int) $row['items_id'],
                'read'           => (string) $row['result'] !== 'wrong_entity',
                'range_entity'   => (int) $row['range_entity'],
                'printer_entity' => (int) $row['printer_entity'],
                'existed_before' => self::existedBefore($row['printer_creation'], $boundary),
            ];
        }
        return self::moveBalance($rows, $target, [PluginPrintgestionEntityscope::class, 'getAncestors']);
    }

    /**
     * getMoveBalance(), le calcul seul (testé sans base). $rows : id (imprimante), read (relevée par ses plages : Trouvée,
     * Sans niveaux, niveaux en attente), range_entity, printer_entity, existed_before ; $ancestors : entité => ses entités
     * mères (PluginPrintgestionEntityscope::getAncestors()).
     *
     * @return array{lost: int, before: int, gained: int} imprimantes relevées qui ne le seraient plus depuis $target ;
     *         parmi elles, celles d'avant le raccordement ; imprimantes hors de portée qui y seraient à portée
     */
    public static function moveBalance(array $rows, int $target, callable $ancestors): array {
        $lost   = [];
        $before = [];
        $gained = [];
        foreach ($rows as $row) {
            $id     = (int) $row['id'];
            $range  = (int) $row['range_entity'];
            $entity = (int) $row['printer_entity'];
            $now    = PluginPrintgestionEntityscope::reachesFromAncestors($range, $ancestors($range), $entity);
            $then   = PluginPrintgestionEntityscope::reachesFromAncestors($target, $ancestors($target), $entity);
            if (!empty($row['read']) && $now && !$then) {
                $lost[$id] = true;
                if (!empty($row['existed_before'])) {
                    $before[$id] = true;
                }
            } elseif (!$now && $then) {
                $gained[$id] = true;
            }
        }
        return ['lost' => count($lost), 'before' => count($before), 'gained' => count($gained)];
    }

    /**
     * Déplacement à refuser : la sonde relève des imprimantes qui étaient là avant elle, et en perdrait autant qu'elle en
     * gagnerait, ou plus (la renvoyer d'où elle vient). Des fiches créées par le raccordement seul ne suffisent pas : une
     * sonde posée dans la mauvaise entité, la bonne étant encore vide, doit pouvoir être déplacée à la main.
     */
    public static function isLosingMove(array $balance): bool {
        return $balance['before'] > 0 && $balance['lost'] >= $balance['gained'];
    }

    /**
     * Imprimantes qui retiennent la sonde là où elle est : « Déplacer la sonde vers … » et « La faire venir ici » ne sont
     * jamais proposés tant qu'il y en a. Déjà dans GLPI avant le raccordement et relevées : la sonde les a rejointes, le
     * bouton la renverrait dans la mauvaise entité. Les fiches créées par le raccordement (rangées là par son TAG) ne la
     * retiennent que si elles sont au moins aussi nombreuses que celles qu'elle irait relever.
     */
    public static function countLostByMove(int $agents_id, int $target): int {
        return self::keptByPrinters(self::getMoveBalance($agents_id, $target));
    }

    /** countLostByMove(), le calcul seul. */
    public static function keptByPrinters(array $balance): int {
        return $balance['before'] > 0 || $balance['lost'] >= $balance['gained'] ? $balance['lost'] : 0;
    }

    /**
     * Bandeau des imprimantes hors de portée de la plage. Orange : rien n'est cassé ni perdu, ces imprimantes ne sont
     * simplement pas relevées. Il dit d'où viennent les fiches et propose, dans l'ordre : déplacer la sonde (toutes
     * dans une même autre entité, sans rien perdre de ce qu'elle relève déjà), relever les imprimantes là où elles sont.
     *
     * @param array $groups bannerGroups() : le bandeau ne promet « Restaurer » ou « Ramener ici » que si toutes les
     *                      fiches du groupe ont le bouton (adoptRefusal())
     * @param array $relations entité => relation vue de celle du raccordement
     */
    private function showWrongEntityBanner(int $total, array $groups, array $relations, bool $actions): void {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $where = static function (array $by_entity) use ($relations): string {
            if (count($by_entity) === 1) {
                $entities_id = (int) array_key_first($by_entity);
                return sprintf(__('« %1$s » (%2$s)', 'printgestion'), self::entityName($entities_id), PluginPrintgestionEntityscope::relationLabel($relations[$entities_id] ?? 'other'));
            }
            return sprintf(__('%d autres entités', 'printgestion'), count($by_entity));
        };
        $lines = [];
        if (($before = array_sum($groups['before'])) > 0) {
            $lines[] = sprintf(
                _n('%1$d fiche existait avant ce raccordement, dans %2$s : elle y est sans doute à sa place (contrat, facturation), c\'est la collecte qui doit la rejoindre.', '%1$d fiches existaient avant ce raccordement, dans %2$s : elles y sont sans doute à leur place (contrat, facturation), c\'est la collecte qui doit les rejoindre.', $before, 'printgestion'),
                $before,
                $where($groups['before'])
            );
        }
        if (($after = array_sum($groups['after'])) > 0) {
            $lines[] = sprintf(
                ($groups['after_adoptable'] ?? 0) >= $after
                    ? _n('%1$d fiche est arrivée avec ce raccordement dans %2$s, par les règles d\'affectation de GLPI (TAG de la sonde, règles d\'entité) : « Ramener ici » la transfère dans cette entité.', '%1$d fiches sont arrivées avec ce raccordement dans %2$s, par les règles d\'affectation de GLPI (TAG de la sonde, règles d\'entité) : « Ramener ici » les transfère dans cette entité.', $after, 'printgestion')
                    // Pas toutes ramenables (doublon, entité sœur, contrat, droits…) : la bulle de chaque ligne sans bouton
                    // dit pourquoi.
                    : _n('%1$d fiche est arrivée avec ce raccordement dans %2$s, par les règles d\'affectation de GLPI (TAG de la sonde, règles d\'entité).', '%1$d fiches sont arrivées avec ce raccordement dans %2$s, par les règles d\'affectation de GLPI (TAG de la sonde, règles d\'entité).', $after, 'printgestion'),
                $after,
                $where($groups['after'])
            );
        }
        if ($groups['trash_here'] > 0) {
            $lines[] = sprintf(
                ($groups['trash_restorable'] ?? 0) >= $groups['trash_here']
                    ? _n('%d fiche est à la corbeille de cette entité : « Restaurer » l\'en sort.', '%d fiches sont à la corbeille de cette entité : « Restaurer » les en sort.', $groups['trash_here'], 'printgestion')
                    // Pas toutes restaurables (doublon, droits) : la bulle de chaque ligne sans bouton dit pourquoi.
                    : _n('%d fiche est à la corbeille de cette entité.', '%d fiches sont à la corbeille de cette entité.', $groups['trash_here'], 'printgestion'),
                $groups['trash_here']
            );
        }
        if ($groups['trash_up'] > 0) {
            $lines[] = sprintf(
                $groups['trash_up_restorable'] >= $groups['trash_up']
                    ? _n('%d fiche est à la corbeille d\'une entité mère : « Restaurer » l\'en sort, elle est alors relevée là où elle est.', '%d fiches sont à la corbeille d\'une entité mère : « Restaurer » les en sort, elles sont alors relevées là où elles sont.', $groups['trash_up'], 'printgestion')
                    // Pas toutes restaurables (doublon, droits) : la bulle de chaque ligne sans bouton dit pourquoi.
                    : _n('%d fiche est à la corbeille d\'une entité mère.', '%d fiches sont à la corbeille d\'une entité mère.', $groups['trash_up'], 'printgestion'),
                $groups['trash_up']
            );
        }

        echo "<div class='alert alert-warning'><div class='d-flex align-items-start gap-2'><i class='ti ti-alert-triangle fs-2'></i><div class='flex-fill'><strong>"
            . $esc(sprintf(_n('%d imprimante répond, mais sa fiche est rangée hors de portée de cette sonde : elle n\'est pas relevée.', '%d imprimantes répondent, mais leur fiche est rangée hors de portée de cette sonde : elles ne sont pas relevées.', $total, 'printgestion'), $total))
            . "</strong>" . PluginPrintgestionUi::hint(__('GLPI Inventory ne relève que les imprimantes rangées dans l\'entité de la plage IP ou dans une de ses entités mères, jamais dans une entité sœur ou fille, ni à la corbeille.', 'printgestion'));
        if ($lines !== []) {
            echo "<ul class='mb-0 mt-1'><li>" . implode('</li><li>', array_map($esc, $lines)) . "</li></ul>";
        }

        $buttons = '';
        if ($actions) {
            // Toutes les fiches hors de portée dans une même autre entité : la sonde peut aller les rejoindre, sauf si elle
            // y perdait des imprimantes qu'elle relève déjà (le bouton la renverrait dans la mauvaise entité).
            $target    = self::moveSuggestion($groups);
            $agents_id = (int) $this->fields['agents_id'];
            if ($target >= 0 && self::countLostByMove($agents_id, $target) === 0 && PluginPrintgestionProbemove::canMove($agents_id, $target)) {
                $buttons .= "<a class='btn btn-primary' href='" . $esc(PluginPrintgestionProbemove::getMoveUrl($agents_id, $target)) . "'>"
                    . "<i class='ti ti-transfer me-1'></i>" . $esc(sprintf(__('Déplacer la sonde vers « %s »', 'printgestion'), self::entityName($target))) . "</a>";
            }
            $eligible = PluginPrintgestionDirecttarget::countEligible((int) $this->getID());
            if ($eligible > 0) {
                $buttons .= "<a class='btn btn-outline-primary' href='" . $esc(PluginPrintgestionDirecttarget::getUrl((int) $this->getID())) . "'>"
                    . "<i class='ti ti-target-arrow me-1'></i>" . $esc(sprintf(_n('Relever cette imprimante dans son entité actuelle', 'Relever ces %d imprimantes dans leur entité actuelle', $eligible, 'printgestion'), $eligible)) . "</a>";
            }
        }
        if ($buttons !== '') {
            echo "<div class='d-flex flex-wrap gap-2 mt-2'>{$buttons}</div>";
        }
        echo "</div></div></div>";
    }

    /**
     * Détail d'une adresse. $fact, $relation : fiche et position de l'imprimante (showResults()), pour « dans une autre
     * entité » ; $verify : nom du bouton de vérification de l'étape 4.
     */
    private static function getResultDetail(array $row, ?array $fact = null, string $relation = '', string $verify = ''): string {
        // Relevée hors de l'entité du raccordement : fiche d'une entité mère (vue par la sonde), ou cible directe.
        $elsewhere = $relation !== '' && $relation !== 'same' && $row['result'] !== 'wrong_entity';
        $where     = $relation === 'ancestor'
            ? __('fiche rangée dans une entité mère, relevée là où elle est', 'printgestion')
            : __('fiche rangée dans une autre entité, relevée quand même (cible directe)', 'printgestion');
        switch ($row['result']) {
            case 'found':
                return $elsewhere
                    ? sprintf(__('Niveaux des consommables remontés ; %s.', 'printgestion'), $where)
                    : __('Dans la bonne entité, niveaux des consommables remontés.', 'printgestion');
            case 'no_levels':
                return $elsewhere
                    ? sprintf(__('%s ; l\'inventaire SNMP n\'a remonté aucun niveau : modèle mal reconnu, ou consommables non exposés en SNMP.', 'printgestion'), self::upperFirst($where))
                    : __('Dans la bonne entité, mais l\'inventaire SNMP n\'a remonté aucun niveau : modèle mal reconnu, ou consommables non exposés en SNMP.', 'printgestion');
            case 'waiting_inventory':
                return $elsewhere
                    ? sprintf(__('%s ; niveaux attendus au prochain passage de la sonde.', 'printgestion'), self::upperFirst($where))
                    : __('Découverte faite ; niveaux attendus au prochain passage de la sonde.', 'printgestion');
            case 'waiting_discovery':
                return __('La sonde n\'a pas encore rendu la découverte.', 'printgestion');
            case 'wrong_entity':
                if ($fact !== null && (int) $fact['is_deleted'] === 1) {
                    return __('L\'imprimante a répondu, mais sa fiche est à la corbeille : pas de relevé tant qu\'elle y est.', 'printgestion');
                }
                if ($relation === 'same' || $relation === 'ancestor') {
                    // La fiche a changé d'entité depuis la vérification : à portée maintenant.
                    return sprintf(
                        $relation === 'same'
                            ? __('La fiche est maintenant dans cette entité : « %s » met ce résultat à jour.', 'printgestion')
                            : __('La fiche est maintenant dans une entité mère, à portée de la sonde : « %s » met ce résultat à jour.', 'printgestion'),
                        $verify !== '' ? $verify : __('Vérifier maintenant', 'printgestion')
                    );
                }
                return __('L\'imprimante a répondu, mais la plage de ce raccordement ne couvre pas l\'entité de sa fiche : pas de relevé.', 'printgestion');
            case 'not_printer':
                return (int) ($row['items_id'] ?? 0) > 0
                    ? __('Répond en SNMP, mais ce n\'est pas une imprimante.', 'printgestion')
                    : __('Répond, mais ce n\'est pas une imprimante : non importé dans GLPI (les sondes n\'importent que les imprimantes).', 'printgestion');
            case 'no_snmp':
                return ($row['itemtype'] ?? '') === Unmanaged::class
                    ? __('Répond sur le réseau, pas en SNMP avec ces identifiants (communauté, SNMP désactivé sur l\'imprimante).', 'printgestion')
                    : __('Aucune réponse : imprimante éteinte, mauvaise adresse, SNMP désactivé ou autre communauté.', 'printgestion');
        }
        return '';
    }

    /** Première lettre en majuscule (début de phrase). */
    private static function upperFirst(string $text): string {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** Journal horodaté du raccordement ; $folded : derrière un chevron (assistant arrêté par un prérequis, sans menu). */
    private function showLogs(bool $can_edit = false, bool $folded = true): void {
        global $DB;

        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $levels = [
            'info'    => ['ti-info-circle', 'text-blue'],
            'success' => ['ti-circle-check', 'text-green'],
            'warning' => ['ti-alert-triangle', 'text-orange'],
            'error'   => ['ti-alert-octagon', 'text-red'],
        ];
        $users = [];
        ob_start();
        $entries = [];
        foreach ($DB->request([
            'FROM'  => self::LOGS_TABLE,
            'WHERE' => ['plugin_printgestion_raccordements_id' => (int) $this->getID()],
            'ORDER' => ['id'],
        ]) as $log) {
            $users_id          = (int) $log['users_id'];
            $users[$users_id] ??= $users_id > 0 ? getUserName($users_id) : '—';
            [$icon, $class]    = $levels[$log['level']] ?? $levels['info'];
            $entries[]         = [
                'date'  => Html::convDateTime((string) $log['date'], null, true),
                'user'  => $users[$users_id],
                'step'  => (int) $log['step'],
                'event' => "<i class='ti {$icon} {$class} me-1'></i>" . $esc($log['message']),
            ];
        }
        echo PluginPrintgestionUi::datatable(
            ['date' => __('Date', 'printgestion'), 'user' => __('Utilisateur', 'printgestion'), 'step' => __('Étape', 'printgestion'), 'event' => __('Événement', 'printgestion')],
            $entries,
            ['step' => 'integer', 'event' => 'raw_html']
        );
        if ($can_edit) {
            // Confirmation native de GLPI : le même geste que partout ailleurs dans l'interface.
            echo "<form method='post' action='" . $esc(self::getPageURL()) . "' class='text-end mt-2'>" . self::stepField()
                . Html::hidden('id', ['value' => (int) $this->getID()])
                . "<button type='submit' name='clear_logs' value='1' class='btn btn-sm btn-outline-danger'"
                . " onclick='return confirm(" . json_encode(__('Vider le journal de ce raccordement ?', 'printgestion'), JSON_UNESCAPED_UNICODE) . ")'>"
                . "<i class='ti ti-eraser me-1'></i>" . $esc(__('Vider le journal', 'printgestion')) . "</button>"
                . Html::closeForm(false) . "</form>";
        }
        $html = (string) ob_get_clean();
        echo $folded
            ? PluginPrintgestionUi::foldedNote(__('Journal du raccordement', 'printgestion'), $html)
            : "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Journal du raccordement', 'printgestion')) . "</h3></div><div class='card-body'>" . $html . "</div></div>";
    }

    /** Onglet Déploiement Agent de l'entité, bloc 3 : raccordements de l'entité et accès à l'assistant. */
    /**
     * Bloc « 3. Raccorder les imprimantes » de l'onglet Déploiement Agent de l'entité : les prérequis, puis UN
     * tableau, une ligne par sonde du client avec son dernier raccordement — plus « Raccordements en cours »
     * d'un côté et « Sondes rattachées » de l'autre pour les mêmes machines. L'historique complet est la liste
     * native, filtrée sur l'entité.
     */
    public static function showForEntity(Entity $entity): void {
        $esc           = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id            = (int) $entity->getID();
        $prerequisites = PluginPrintgestionCollectsetup::getPrerequisites();
        $can_edit      = Session::haveRight(self::$rightname, UPDATE);
        echo "<div class='card mb-3'><div class='card-header d-flex align-items-center'><h3 class='card-title mb-0'>" . $esc(__('3. Raccorder les imprimantes', 'printgestion')) . "</h3>";
        if ($can_edit) {
            if (empty($prerequisites['blocking'])) {
                echo "<a class='btn btn-primary ms-auto' href='" . $esc(self::getPageURL(null, $id)) . "'><i class='ti ti-plug-connected me-1'></i>" . $esc(__('Nouveau raccordement', 'printgestion')) . "</a>";
            } else {
                echo "<button type='button' class='btn btn-primary ms-auto' disabled><i class='ti ti-plug-connected me-1'></i>" . $esc(__('Nouveau raccordement', 'printgestion')) . "</button>";
            }
        }
        echo "</div><div class='card-body'>";
        self::showPrerequisites($prerequisites, false);
        self::showEntityProbes($entity, $can_edit && empty($prerequisites['blocking']));
        $total = countElementsInTable(self::getTable(), ['entities_id' => $id]);
        if ($total > 0) {
            echo "<p class='mb-0 mt-3'><a href='" . $esc(self::getListURL($id)) . "'><i class='ti ti-history me-1'></i>"
                . $esc(sprintf(__('Historique des raccordements de ce client (%d)', 'printgestion'), $total)) . "</a></p>";
        }
        echo "</div></div>";
    }

    /** Dernier raccordement de chaque sonde d'une entité : agents_id => ligne. */
    private static function getLastByAgent(int $entities_id): array {
        global $DB;

        $last = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['entities_id' => $entities_id], 'ORDER' => ['id DESC']]) as $row) {
            $agents_id = (int) $row['agents_id'];
            if (!isset($last[$agents_id])) {
                $last[$agents_id] = $row;
            }
        }
        return $last;
    }

    /** Adresses par résultat de plusieurs raccordements : id => [résultat => nombre]. */
    private static function getResultCountsFor(array $ids): array {
        global $DB;

        $counts = [];
        if (empty($ids)) {
            return $counts;
        }
        foreach ($DB->request([
            'SELECT'  => ['plugin_printgestion_raccordements_id', 'result', 'COUNT' => 'id AS n'],
            'FROM'    => self::IPS_TABLE,
            'WHERE'   => ['plugin_printgestion_raccordements_id' => $ids],
            'GROUPBY' => ['plugin_printgestion_raccordements_id', 'result'],
        ]) as $row) {
            $counts[(int) $row['plugin_printgestion_raccordements_id']][(string) $row['result']] = (int) $row['n'];
        }
        return $counts;
    }

    /** Pastilles des résultats (hors adresses non vérifiées), ou « — ». */
    public static function getResultBadges(array $counts): string {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $badges = '';
        foreach (self::getResultLabels() as $result => [$label, $class]) {
            if ($result !== 'pending' && !empty($counts[$result])) {
                $badges .= "<span class='badge {$class} me-1'>" . $esc($label . ' ' . (int) $counts[$result]) . "</span>";
            }
        }
        return $badges !== '' ? $badges : '—';
    }

    /**
     * Les sondes du client, une ligne chacune : contact, état, version et TAG (administrateur), dernier
     * raccordement (statut, résultats, reprise), imprimantes collectées. Une sonde est un Agent de GLPI : les
     * actions massives de l'Agent s'appliquent telles quelles, avec les droits de l'utilisateur sur cet objet.
     * Les colonnes de l'administrateur sont absentes de la page d'un technicien, pas cachées.
     */
    private static function showEntityProbes(Entity $entity, bool $can_start): void {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id     = (int) $entity->getID();
        $admin  = PluginPrintgestionUi::isAdmin();
        $agents = PluginPrintgestionAgentdeploy::getEntityAgents($id);
        echo "<h4 class='mt-3 mb-2'>" . $esc(__('Sondes de ce client', 'printgestion')) . "</h4>";
        if (empty($agents)) {
            // Sans TAG (jamais posé, ou parti avec sa sonde), le bloc 2 ne donne aucun fichier.
            echo "<p class='text-muted mb-0'>" . $esc(trim((string) ($entity->fields['tag'] ?? '')) === ''
                ? __('Aucune pour l\'instant.', 'printgestion')
                : __('Aucune pour l\'instant : lancer le fichier du bloc 2 sur un PC du client, puis attendre son premier contact.', 'printgestion')) . "</p>";
            return;
        }
        $tag      = trim((string) ($entity->fields['tag'] ?? ''));
        $silent   = PluginPrintgestionCollect::getSilentDays();
        $last     = self::getLastByAgent($id);
        $counts   = self::getResultCountsFor(array_map(static fn(array $row): int => (int) $row['id'], $last));
        // Couverture en cache (10 min au plus, vidé à chaque changement fait par le plugin) : calcul global, jamais
        // refait à chaque affichage de l'onglet.
        $coverage = PluginPrintgestionAgentsetting::getCoverage(true);
        $statuses = self::getStatusLabels();
        // Un état par colonne, en clair : une icône et un mot. Les pastilles pleines posées côte à côte (état,
        // version, statut du raccordement, résultats) ne disaient plus laquelle lire. Le dernier contact passe sous
        // le nom de la sonde ; le TAG ne se montre que s'il diffère de celui du client — le seul cas où il parle.
        $mark    = static fn(string $color, string $icon, string $text): string => "<span class='text-{$color}'><i class='ti {$icon} me-1'></i>" . $esc($text) . "</span>";
        $results = self::getResultLabels();
        // 1.0.3 : erreurs de sonde ouvertes (installation, script, agent, mise à jour, relevé), lues en une fois.
        $ids     = array_map(static fn(array $agent): int => (int) $agent['id'], $agents);
        $errors  = PluginPrintgestionProbeevent::getOpenByAgents($ids);
        // 1.0.5 : clé de chaque sonde, pour dire si son script est celui du serveur ; lues en une fois aussi.
        $keys    = PluginPrintgestionProbekey::getForAgents($ids);
        $sha     = PluginPrintgestionProbekey::getScriptSha();
        // 1.0.5 : sondes qui changent de TAG, où en est leur PC ; une seule lecture pour toutes.
        $tags    = $admin ? PluginPrintgestionTagrename::getProbeLines($ids) : [];
        $columns = ['probe' => __('Sonde', 'printgestion'), 'state' => __('État', 'printgestion')];
        if ($admin) {
            $columns += ['version' => __('Version', 'printgestion')];
        }
        $columns += ['script' => __('Script de sonde', 'printgestion')];
        $columns += ['raccordement' => __('Raccordement', 'printgestion'), 'printers' => __('Imprimantes collectées', 'printgestion')];
        $entries = [];
        foreach ($agents as $agent) {
            $agents_id = (int) $agent['id'];
            $is_silent = $agent['last_contact'] === null || strtotime((string) $agent['last_contact']) < time() - $silent * DAY_TIMESTAMP;
            $network   = (int) $agent['use_module_network_discovery'] === 1 && (int) $agent['use_module_network_inventory'] === 1;
            $state     = $is_silent
                ? $mark('danger', 'ti-alert-octagon', __('Muette', 'printgestion'))
                : ($network
                    ? $mark('success', 'ti-circle-check', __('Active', 'printgestion'))
                    : $mark('danger', 'ti-alert-octagon', __('À réinstaller', 'printgestion'))
                        . PluginPrintgestionUi::hint(__('À réinstaller avec l\'installeur de l\'entité (bloc 2).', 'printgestion')));
            if (!empty($errors[$agents_id])) {
                // Où et pourquoi dans la bulle ; le détail et l'historique sont sur la page de la sonde.
                $state .= "<div class='small'><a class='text-danger' href='" . $esc(PluginPrintgestionAgentsetting::getPageURL($agents_id, 'erreurs')) . "'><i class='ti ti-alert-octagon me-1'></i>"
                    . $esc(__('Erreur rencontrée', 'printgestion')) . "</a>"
                    . PluginPrintgestionUi::hint(PluginPrintgestionProbekey::problemText(['events' => $errors[$agents_id]])) . "</div>";
            }
            $racc = $last[$agents_id] ?? null;
            if ($racc !== null) {
                [$status_label] = $statuses[$racc['status']] ?? [$racc['status']];
                $open  = in_array($racc['status'], [self::STATUS_OPEN, self::STATUS_CONFIGURED, self::STATUS_TRIGGERED], true);
                $found = [];
                foreach ($results as $result => [$label]) {
                    $number = (int) (($counts[(int) $racc['id']] ?? [])[$result] ?? 0);
                    if ($result !== 'pending' && $number > 0) {
                        $found[] = $esc($label . ' : ' . $number);
                    }
                }
                $cell = "<a href='" . $esc(self::getPageURL((int) $racc['id'])) . "'>" . $esc(sprintf(__('n° %d', 'printgestion'), (int) $racc['id'])) . "</a>"
                    . "<span class='text-muted'> · " . $esc($status_label) . "</span>"
                    . ($open ? " <a class='btn btn-sm btn-outline-primary ms-2' href='" . $esc(self::getPageURL((int) $racc['id'])) . "'>" . $esc(__('Reprendre', 'printgestion')) . "</a>" : '')
                    . (empty($found) ? '' : "<div class='text-muted small'>" . implode(' · ', $found) . "</div>");
            } else {
                $cell = "<span class='text-muted'>" . $esc(__('Aucun', 'printgestion')) . "</span>"
                    . ($can_start ? " <a class='btn btn-sm btn-outline-primary ms-2' href='" . $esc(self::getPageURL(null, $id)) . "'>" . $esc(__('Raccorder', 'printgestion')) . "</a>" : '');
            }
            $contact = $agent['last_contact'] === null || $agent['last_contact'] === '' ? __('jamais', 'printgestion') : Html::convDateTime((string) $agent['last_contact']);
            $probe   = "<a href='" . $esc(PluginPrintgestionAgentsetting::getPageURL($agents_id)) . "'>" . $esc($agent['name']) . "</a>"
                . "<div class='text-muted small'>" . $esc(sprintf(__('Dernier contact : %s', 'printgestion'), $contact)) . "</div>";
            $entry   = [
                'itemtype'     => Agent::class,
                'id'           => $agents_id,
                'state'        => $state,
                'script'       => PluginPrintgestionProbekey::scriptBadge(PluginPrintgestionProbekey::scriptState($keys[$agents_id] ?? null, $sha), $agents_id, $keys[$agents_id] ?? null),
                'raccordement' => $cell,
                'printers'     => count($coverage[$agents_id] ?? []),
            ];
            if ($admin) {
                $agent_tag = trim((string) $agent['tag']);
                if (isset($tags[$agents_id])) {
                    [$level, $text, $help] = $tags[$agents_id];
                    [$color, $icon] = ['ok' => ['success', 'ti-circle-check'], 'warning' => ['warning', 'ti-alert-triangle']][$level] ?? ['muted', 'ti-clock'];
                    $probe .= "<div class='small' data-pg-admin='1'>" . $mark($color, $icon, $text) . PluginPrintgestionUi::hint($help) . "</div>";
                } elseif (strcasecmp($agent_tag, $tag) !== 0) {
                    $probe .= "<div class='small' data-pg-admin='1'>" . $mark('warning', 'ti-alert-triangle', sprintf(__('TAG « %s » différent de celui du client', 'printgestion'), $agent_tag !== '' ? $agent_tag : '—')) . "</div>";
                }
                $entry['version'] = $esc($agent['version_value'] !== '' ? $agent['version_value'] : '—') . match (PluginPrintgestionCollect::getAgentVersionStatus((string) $agent['version_value'], PluginPrintgestionAgentsetting::getSettings($agents_id))) {
                    'old'    => "<div class='small'>" . $mark('danger', 'ti-alert-octagon', __('trop ancienne', 'printgestion')) . "</div>",
                    'update' => "<div class='small'>" . $mark('warning', 'ti-arrow-up-circle', __('à mettre à jour', 'printgestion')) . "</div>",
                    default  => '',
                };
            }
            $entry['probe'] = $probe;
            $entries[]      = $entry;
        }
        echo PluginPrintgestionUi::datatable($columns, $entries, [
            'probe'        => 'raw_html',
            'state'        => 'raw_html',
            'version'      => 'raw_html',
            'script'       => 'raw_html',
            'raccordement' => 'raw_html',
            'printers'     => 'integer',
        ], Agent::class, Session::haveRight(Agent::$rightname, UPDATE));
        // Clic droit sur ces lignes : la sonde, son raccordement en cours, son historique.
        PluginPrintgestionContextmenu::render(Agent::class);
    }

    /** Raccordements d'une sonde (mêmes entités que la liste) : combien, pour le menu de sa page. */
    public static function countForProbe(int $agents_id): int {
        return countElementsInTable(self::getTable(), ['agents_id' => $agents_id] + getEntitiesRestrictCriteria(self::getTable()));
    }

    /** Page d'une sonde, partie « Raccordements » : les siens, du plus récent au plus ancien, et l'accès à chacun. */
    public static function showForProbe(int $agents_id): void {
        global $DB;

        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $statuses = self::getStatusLabels();
        $entries  = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'entities_id', 'status', 'date_creation', 'date_verified'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['agents_id' => $agents_id] + getEntitiesRestrictCriteria(self::getTable()),
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 50,
        ]) as $row) {
            [$label, $class] = $statuses[$row['status']] ?? [$row['status'], 'bg-secondary text-secondary-fg'];
            $entries[]       = [
                'number'   => "<a href='" . $esc(self::getPageURL((int) $row['id'])) . "'>" . $esc(sprintf(__('Raccordement n° %d', 'printgestion'), (int) $row['id'])) . "</a>",
                'entity'   => Dropdown::getDropdownName(Entity::getTable(), (int) $row['entities_id']),
                'status'   => "<span class='badge {$class}'>" . $esc($label) . "</span>",
                'created'  => Html::convDateTime((string) $row['date_creation']),
                'verified' => $row['date_verified'] !== null ? Html::convDateTime((string) $row['date_verified']) : '—',
            ];
        }
        echo "<div class='card mb-3'><div class='card-header d-flex align-items-center'><h3 class='card-title mb-0'>" . $esc(__('Raccordements', 'printgestion')) . "</h3>"
            . "<a class='btn btn-sm btn-ghost-secondary ms-auto' href='" . $esc(self::getListURL(null, $agents_id)) . "'><i class='ti ti-list me-1'></i>" . $esc(__('Voir dans la liste', 'printgestion')) . "</a></div>";
        echo PluginPrintgestionUi::datatable([
            'number'   => __('Raccordement', 'printgestion'),
            'entity'   => Entity::getTypeName(1),
            'status'   => __('Statut', 'printgestion'),
            'created'  => __('Créé le', 'printgestion'),
            'verified' => __('Vérifié le', 'printgestion'),
        ], $entries, ['number' => 'raw_html', 'status' => 'raw_html']) . "</div>";
    }

    /** Page « Raccordements » du module : la liste native de GLPI (recherche, tri, filtres, export, actions massives). */
    public static function showList(): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        echo "<p class='text-muted small mb-2'><i class='ti ti-info-circle me-1'></i>" . $esc(__('Un raccordement se lance depuis la fiche du client, onglet « Déploiement Agent ».', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Ici, tous les raccordements de vos entités : filtrer par client, par sonde ou par statut ; clic droit sur une ligne pour l\'ouvrir.', 'printgestion')) . "</p>";
        $params           = Search::manageParams(self::class, $_GET);
        $params['target'] = self::getSearchURL();
        if (!isset($_GET['sort'])) {
            $params['sort']  = 2;
            $params['order'] = 'DESC';
        }
        echo "<div class='search_page row'><div class='col search-container' data-glpi-search-container>";
        // Colonnes : préférences d'affichage natives (Schema::DISPLAY_PREFERENCES), gardées au tri et au filtre.
        Search::showList(self::class, $params);
        echo "</div></div>";
        PluginPrintgestionContextmenu::render(self::class);
    }

    /**
     * Options de recherche natives : moteur de recherche de GLPI, export et actions massives du raccordement.
     *
     * Rien n'y est modifiable en masse : le statut et les dates suivent le déroulé de l'assistant, les forcer d'une
     * liste mentirait sur ce qui a été fait.
     */
    public function rawSearchOptions() {
        $table = self::getTable();
        $tab   = [];

        $tab[] = ['id' => 'common', 'name' => self::getTypeName(Session::getPluralNumber())];
        // Le numéro ouvre l'assistant (affichage « specific », voir getSpecificValueToDisplay).
        $tab[] = ['id' => '2', 'table' => $table, 'field' => 'id',
                  'name' => __('N°', 'printgestion'), 'datatype' => 'specific', 'massiveaction' => false];
        $tab[] = ['id' => '80', 'table' => 'glpi_entities', 'field' => 'completename',
                  'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '3', 'table' => Agent::getTable(), 'field' => 'name',
                  'name' => __('Sonde', 'printgestion'), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '4', 'table' => $table, 'field' => 'status',
                  'name' => __('Statut', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '5', 'table' => User::getTable(), 'field' => 'name',
                  'name' => __('Par', 'printgestion'), 'datatype' => 'dropdown', 'right' => 'all', 'massiveaction' => false];
        $tab[] = ['id' => '6', 'table' => $table, 'field' => 'date_creation',
                  'name' => __('Créé le', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '19', 'table' => $table, 'field' => 'date_mod',
                  'name' => __('Last update'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '7', 'table' => $table, 'field' => 'date_triggered',
                  'name' => __('Découverte lancée le', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '8', 'table' => $table, 'field' => 'date_verified',
                  'name' => __('Vérifié le', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        // Adresses et résultats viennent de la table des adresses : deux sous-requêtes corrélées (« TABLE » est
        // remplacé par la table principale par le moteur), triables, sans recherche.
        $ips  = '`' . self::IPS_TABLE . '` WHERE `plugin_printgestion_raccordements_id` = TABLE.`id`';
        $sums = [];
        foreach (array_keys(self::getResultLabels()) as $result) {
            $sums[] = "CONCAT('" . $result . ":', SUM(`result` = '" . $result . "'))";
        }
        $tab[] = ['id' => '9', 'table' => $table, 'field' => 'id', 'name' => __('Adresses', 'printgestion'),
                  'datatype' => 'number', 'nosearch' => true, 'massiveaction' => false,
                  'computation' => '(SELECT COUNT(*) FROM ' . $ips . ')'];
        $tab[] = ['id' => '10', 'table' => $table, 'field' => 'id', 'name' => __('Résultats', 'printgestion'),
                  'datatype' => 'specific', 'nosearch' => true, 'nosort' => true, 'massiveaction' => false,
                  'computation' => "(SELECT CONCAT_WS(',', " . implode(', ', $sums) . ') FROM ' . $ips . ')'];

        return $tab;
    }

    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            [$label, $class] = self::getStatusLabels()[(string) ($values[$field] ?? '')] ?? [(string) ($values[$field] ?? ''), 'bg-secondary text-secondary-fg'];
            return "<span class='badge {$class}'>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</span>";
        }
        if ($field === 'id') {
            // Deux colonnes portent ce champ : le numéro (lien vers l'assistant) et les résultats calculés
            // (« found:2,no_snmp:1,… », option 10).
            if ((int) ($options['searchopt']['id'] ?? 0) === 10) {
                $counts = [];
                foreach (explode(',', (string) ($values[$field] ?? '')) as $part) {
                    [$result, $n] = array_pad(explode(':', $part, 2), 2, '0');
                    $counts[$result] = (int) $n;
                }
                return self::getResultBadges($counts);
            }
            $id = (int) ($values[$field] ?? 0);
            return $id > 0 ? "<a href='" . htmlspecialchars(self::getPageURL($id), ENT_QUOTES, 'UTF-8') . "'>" . $id . "</a>" : '';
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'status') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray($name, array_map(static fn(array $status): string => $status[0], self::getStatusLabels()), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /**
     * Adresses et journal d'un raccordement purgé.
     *
     * Sans cela, une suppression — désormais possible en lot depuis la liste — laisserait en base des adresses et
     * des lignes de journal rattachées à un raccordement qui n'existe plus.
     */
    public function cleanDBonPurge() {
        global $DB;

        $DB->delete(self::IPS_TABLE, ['plugin_printgestion_raccordements_id' => (int) $this->getID()]);
        $DB->delete(self::LOGS_TABLE, ['plugin_printgestion_raccordements_id' => (int) $this->getID()]);
    }

    static function uninstall(Migration $migration) {
        global $DB;

        foreach ([self::LOGS_TABLE, self::IPS_TABLE, self::getTable()] as $table) {
            $DB->dropTable($table, true);
        }
        return true;
    }
}
