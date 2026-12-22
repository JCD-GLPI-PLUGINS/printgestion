<?php
/**
 * PluginPrintgestionTagrename — TAG d'une entité changé dans GLPI : les PC suivent (1.0.5).
 *
 * GLPI Agent garde le TAG posé à son installation. Changer celui de l'entité coupait le lien : les équipements du
 * client partaient dans l'entité par défaut jusqu'à une réinstallation. Ici :
 *  - chaque renommage est retenu (table tagrenames), qu'il vienne de la fiche native de l'entité ou de Print Gestion ;
 *  - une sonde qui envoie encore l'ancien TAG reçoit le nouveau à son passage suivant (PluginPrintgestionProbekey::
 *    hello, script de sonde 5), l'écrit dans la configuration de GLPI Agent et relance l'agent ;
 *  - d'ici là, et pour un PC sans script de sonde, ce qui arrive avec l'ancien TAG est rangé dans la même entité :
 *    l'ancien TAG est traduit avant la règle d'affectation de GLPI (crochet de règles RuleImportEntity, hook.php).
 *
 * Une sonde seule (« Déplacer vers… », changer de TAG) : même mécanique, ligne à son nom (agents_id). Elle est reconnue
 * à l'identifiant de son agent (deviceid), que GLPI donne à la règle d'affectation pour ses inventaires, ses découvertes
 * et ses relevés : ce qu'elle envoie avec l'ancien TAG va dans sa nouvelle entité, même si d'autres PC le gardent. La ligne
 * se ferme quand son PC envoie le nouveau : l'ancien peut alors resservir ailleurs.
 *
 * Prudence : rien n'est envoyé ni traduit si le TAG actuel de l'entité n'est pas valide, ou s'il est porté par une autre
 * entité, ou si aucune règle native « entité d'après le TAG » n'est active ; un ancien TAG repris depuis par une autre
 * entité n'est plus traduit. Un TAG vidé, ou déplacé avec la sonde (« Déplacer vers… »), n'est pas un renommage.
 *
 * Les TAG se comparent sans tenir compte de la casse, comme dans la base. Les textes rendus sont bruts : à échapper à
 * l'affichage.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionTagrename {

    const TABLE = 'glpi_plugin_printgestion_tagrenames';

    /** Première version du script de sonde qui sait changer le TAG du PC. */
    const SCRIPT_MIN = 5;

    /** Un changement reçu partout reste affiché ce nombre de jours. */
    const SHOW_DAYS = 7;

    /** Champ « TAG » dans l'historique natif de l'agent (option de recherche d'Agent, la même sur GLPI 11 et 12). */
    const AGENT_TAG_OPTION = 11;

    // ── Mémoire ────────────────────────────────────────────────────────────────

    /** Entité enregistrée (fiche native, API, Print Gestion) : un TAG remplacé par un autre est retenu. */
    public static function onEntityUpdate(CommonDBTM $item): void {
        global $DB;

        try {
            if (!$item instanceof Entity || !array_key_exists('tag', (array) $item->oldvalues)) {
                return;
            }
            $entities_id = (int) $item->getID();
            $old         = self::clean($item->oldvalues['tag']);
            $new         = self::clean($item->fields['tag'] ?? '');
            if ($new === '' || self::same($old, $new) || self::isMove($entities_id, $new)) {
                return;
            }
            // Même mal saisi : rien ne part tant qu'il n'est pas valide, et une fois corrigé, les PC restés sur le premier
            // suivent.
            if ($old !== '' && PluginPrintgestionSchema::ensureLate()) {
                $now = date('Y-m-d H:i:s');
                $DB->insert(self::TABLE, ['entities_id' => $entities_id, 'old_tag' => $old, 'new_tag' => $new,
                    'users_id' => (int) Session::getLoginUserID(), 'date_creation' => $now, 'date_mod' => $now]);
            }
            // Fait depuis la fiche native, rien ne l'a empêché : le dire tout de suite (createTag(), lui, refuse). Une sonde qui
            // vient d'en prendre un autre n'arriverait pas ici : ce qu'elle envoie avec l'ancien va dans sa nouvelle entité.
            $used = self::getUseElsewhere($new, $entities_id, self::getLeaving($new));
            if ($used !== '') {
                Session::addMessageAfterRedirect(htmlspecialchars($used . ' '
                    . __('Leurs équipements arriveraient dans cette entité : choisissez un autre TAG.', 'printgestion'), ENT_QUOTES, 'UTF-8'), false, WARNING);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('tag', 'Changement de TAG d\'une entité non retenu.', $e);
        }
    }

    private static function clean($tag): string {
        // 'NULL' : ce que GLPI laisse dans l'objet quand le TAG vient d'être retiré.
        $tag = trim((string) $tag);
        return $tag === 'NULL' ? '' : $tag;
    }

    private static function same(string $a, string $b): bool {
        return mb_strtolower($a) === mb_strtolower($b);
    }

    /**
     * Ce TAG arrive-t-il par « Déplacer vers… » (toutes les sondes qui l'envoient sont en route vers cette entité) ? Celles qui
     * en ont déjà pris un autre dans GLPI ne comptent pas.
     */
    private static function isMove(int $entities_id, string $tag): bool {
        global $DB;

        $moving = false;
        $gone   = self::getLeaving($tag);
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Agent::getTable(), 'WHERE' => ['tag' => $tag, 'NOT' => ['entities_id' => $entities_id]]]) as $row) {
            if (in_array((int) $row['id'], $gone, true)) {
                continue;
            }
            $state = self::movingState((int) $row['id'], $entities_id);
            if ($state === null || !self::same((string) ($state['tag']['value'] ?? ''), $tag)) {
                return false;
            }
            $moving = true;
        }
        return $moving;
    }

    /**
     * Entités dont le TAG a changé et dont le TAG actuel peut servir (valide, porté par elle seule) :
     * id => [tag, old => [en minuscules => ancien TAG], last => dernier renommage (absent s'il n'y en a pas),
     * own => [agents_id => [ancien TAG en minuscules => ligne de cette sonde seule]]].
     */
    private static function load(array $where): array {
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['entities_id', 'agents_id', 'old_tag', 'new_tag', 'date_creation', 'date_end'], 'FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => ['id ASC']]) as $row) {
            $id  = (int) $row['entities_id'];
            $old = mb_strtolower((string) $row['old_tag']);
            $out[$id] ??= ['old' => [], 'own' => []];
            if ((int) $row['agents_id'] > 0) {
                $out[$id]['own'][(int) $row['agents_id']][$old] = $row;
                continue;
            }
            $out[$id]['old'][$old] = (string) $row['old_tag'];
            $out[$id]['last']      = $row;
        }
        // Sans règle native « entité d'après le TAG » active, le nouveau TAG ne mènerait nulle part : une règle écrite avec
        // l'ancien (« TAG est X ») ne reconnaîtrait plus le PC, et le client partirait dans l'entité par défaut.
        if ($out === [] || PluginPrintgestionAgentdeploy::getTagRuleStatus()['active'] === null) {
            return [];
        }
        foreach ($DB->request(['SELECT' => ['id', 'tag'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => array_keys($out)]]) as $row) {
            $out[(int) $row['id']]['tag'] = trim((string) ($row['tag'] ?? ''));
        }
        $out     = array_filter($out, static fn(array $entity): bool => PluginPrintgestionAgentdeploy::isValidTag($entity['tag'] ?? ''));
        $holders = [];
        if ($out !== []) {
            foreach ($DB->request(['SELECT' => ['id', 'tag'], 'FROM' => Entity::getTable(), 'WHERE' => ['tag' => array_values(array_column($out, 'tag'))]]) as $row) {
                $holders[mb_strtolower(trim((string) $row['tag']))][] = (int) $row['id'];
            }
        }
        foreach ($out as $id => $entity) {
            $tag = mb_strtolower($entity['tag']);
            if (count($holders[$tag] ?? []) !== 1) {
                unset($out[$id]);
                continue;
            }
            // TAG remis à son ancienne valeur : ce n'est plus un ancien TAG.
            unset($out[$id]['old'][$tag]);
            foreach (array_keys($entity['own']) as $agents_id) {
                unset($out[$id]['own'][$agents_id][$tag]);
            }
        }
        return $out;
    }

    // ── Une sonde seule ────────────────────────────────────────────────────────

    /** Changements de TAG que des sondes n'ont pas encore reçus. */
    private static function openRows(array $where): array {
        global $DB;

        return PluginPrintgestionSchema::ensureLate()
            ? iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['agents_id' => ['>', 0], 'date_end' => null, $where], 'ORDER' => ['id ASC']]), false)
            : [];
    }

    private static function entityTag(int $entities_id): string {
        global $DB;

        $row = $DB->request(['SELECT' => ['tag'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => $entities_id]])->current();
        return self::clean($row['tag'] ?? '');
    }

    /**
     * TAG que le PC de cette sonde peut porter en ce moment : celui que GLPI connaît, et ceux d'un changement en route (le
     * script l'a peut-être déjà posé, l'agent ne l'a pas encore envoyé). En minuscules => TAG ; '' : l'agent n'en envoie pas.
     */
    public static function getPossibleTags(int $agents_id, int $entities_id, string $sent): array {
        global $DB;

        $sent = trim($sent);
        $tags = [$sent, (string) self::getNewTag($entities_id, $sent, $agents_id)];
        // Entité renommée plusieurs fois de suite : le PC a pu recevoir un des TAG intermédiaires.
        foreach ($tags[1] !== '' ? $DB->request(['SELECT' => ['old_tag'], 'FROM' => self::TABLE, 'WHERE' => ['entities_id' => $entities_id, 'agents_id' => 0], 'ORDER' => ['id ASC']]) : [] as $row) {
            $tags[] = (string) $row['old_tag'];
        }
        foreach (self::openRows(['agents_id' => $agents_id]) as $row) {
            array_push($tags, (string) $row['old_tag'], (string) $row['new_tag'], self::entityTag((int) $row['entities_id']));
        }
        $out = [];
        foreach ($tags as $i => $tag) {
            if ($i === 0 || $tag !== '') {
                $out[mb_strtolower($tag)] ??= $tag;
            }
        }
        return $out;
    }

    /**
     * Cette sonde change de TAG en changeant d'entité : elle recevra celui de la nouvelle, une fois rangée là. Remplace un
     * changement qu'elle n'avait pas encore reçu. À appeler dans la transaction qui pose le TAG : lève une exception.
     *
     * @param string[] $old TAG que son PC peut encore envoyer (getPossibleTags(), sans le nouveau)
     */
    public static function follow(int $agents_id, int $entities_id, string $new, array $old): void {
        global $DB;

        if (!PluginPrintgestionSchema::ensureLate() || !$DB->delete(self::TABLE, ['agents_id' => $agents_id, 'date_end' => null])) {
            throw new RuntimeException('mémoire des TAG indisponible');
        }
        $now = date('Y-m-d H:i:s');
        foreach ($old as $tag) {
            if (!$DB->insert(self::TABLE, ['entities_id' => $entities_id, 'agents_id' => $agents_id, 'old_tag' => $tag, 'new_tag' => $new,
                'users_id' => (int) Session::getLoginUserID(), 'date_creation' => $now, 'date_mod' => $now])) {
                throw new RuntimeException('changement de TAG de la sonde non retenu');
            }
        }
    }

    /** Ce changement est-il exactement celui en route pour cette sonde ? */
    public static function isFollowing(int $agents_id, int $entities_id, array $old): bool {
        $rows = self::openRows(['agents_id' => $agents_id]);
        $tags = array_map(static fn(array $row): string => mb_strtolower((string) $row['old_tag']), $rows);
        $old  = array_map('mb_strtolower', array_values($old));
        sort($tags);
        sort($old);
        return $tags === $old && array_diff(array_map('intval', array_column($rows, 'entities_id')), [$entities_id]) === [];
    }

    /** TAG actuel de l'entité si celui-ci y mène (c'est le sien, ou un ancien), null sinon. */
    private static function leadsTo(int $entities_id, string $tag): ?string {
        $current = self::entityTag($entities_id);
        return $tag !== '' && self::same($current, $tag) ? $current : self::getNewTag($entities_id, $tag);
    }

    /**
     * Sonde rangée depuis, à la main ou par un autre déplacement, ailleurs que là où elle devait changer de TAG : si le sien y
     * mène, elle y reste. Rend le TAG de cette entité, null si le changement compte toujours.
     */
    private static function staysAt(int $agents_id, int $here, int $entities_id, string $tag): ?string {
        return $here !== $entities_id && self::movingState($agents_id, $entities_id) === null ? self::leadsTo($here, $tag) : null;
    }

    /**
     * Déplacement oublié avant que la sonde soit partie : si le TAG de son PC mène toujours à son entité (ou s'il n'en envoie
     * aucun), le changement est retiré, tout est comme avant. Sinon il reste : sans lui, le PC n'irait plus nulle part.
     */
    public static function forget(int $agents_id, int $entities_id): void {
        global $DB;

        $agent = $DB->request(['SELECT' => ['entities_id', 'tag'], 'FROM' => Agent::getTable(), 'WHERE' => ['id' => $agents_id]])->current();
        if (!is_array($agent) || (int) $agent['entities_id'] === $entities_id || self::openRows(['agents_id' => $agents_id]) === []) {
            return;
        }
        $tag = trim((string) ($agent['tag'] ?? ''));
        if ($tag === '' || self::leadsTo((int) $agent['entities_id'], $tag) !== null) {
            $DB->delete(self::TABLE, ['agents_id' => $agents_id, 'date_end' => null]);
        }
    }

    /** Sondes qui envoient encore ce TAG, mais qui en ont pris un autre dans GLPI et sont parties de l'entité qui le porte. */
    public static function getLeaving(string $tag): array {
        global $DB;

        $ids = array_map('intval', array_column($tag !== '' ? self::openRows(['old_tag' => $tag]) : [], 'agents_id'));
        if ($ids === []) {
            return [];
        }
        $owners = array_keys(PluginPrintgestionAgentdeploy::getTagOwners($tag, -1));
        $out    = [];
        foreach ($DB->request(['SELECT' => ['id', 'entities_id'], 'FROM' => Agent::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            if (!in_array((int) $row['entities_id'], $owners, true)) {
                $out[] = (int) $row['id'];
            }
        }
        return $out;
    }

    /**
     * PC qui comptent encore sur le TAG de cette entité : ils l'envoient, ils en envoient un ancien et vont le recevoir, ou
     * ils viennent d'être installés avec et GLPI attend leur premier inventaire. Tant qu'il y en a, il ne se retire pas.
     *
     * @param int[] $except sondes qui s'en vont
     * @return array[] lignes d'agents (id, name, tag, entities_id, itemtype, items_id) ; id 0 : PC installé, pas encore inventorié
     */
    public static function getDependents(int $entities_id, string $tag, array $except): array {
        global $DB;

        $gone = array_merge($except, self::getLeaving($tag));
        $old  = [];
        foreach (PluginPrintgestionSchema::ensureLate() ? $DB->request(['SELECT' => ['old_tag'], 'FROM' => self::TABLE, 'WHERE' => ['entities_id' => $entities_id, 'agents_id' => 0]]) : [] as $row) {
            $old[] = (string) $row['old_tag'];
        }
        $coming = array_map('intval', array_column(self::openRows(['entities_id' => $entities_id]), 'agents_id'));
        $or     = array_merge([['tag' => $tag]], $old !== [] ? [['entities_id' => $entities_id, 'tag' => $old]] : [], $coming !== [] ? [['id' => $coming]] : []);
        $out    = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'tag', 'entities_id', 'itemtype', 'items_id'], 'FROM' => Agent::getTable(), 'WHERE' => ['OR' => $or], 'ORDER' => ['name']]) as $row) {
            $id  = (int) $row['id'];
            $own = trim((string) $row['tag']);
            if (in_array($id, $gone, true) || (in_array($id, $coming, true) && !self::same($own, $tag) && self::staysAt($id, (int) $row['entities_id'], $entities_id, $own) !== null)) {
                continue;
            }
            $out[] = $row;
        }
        if ($DB->tableExists(PluginPrintgestionProbekey::getTable())) {
            foreach ($DB->request(['SELECT' => ['computer'], 'FROM' => PluginPrintgestionProbekey::getTable(),
                'WHERE' => ['agents_id' => 0, 'entities_id' => $entities_id, 'last_contact' => ['>', date('Y-m-d H:i:s', time() - DAY_TIMESTAMP)]]]) as $row) {
                $out[] = ['id' => 0, 'name' => (string) $row['computer'], 'tag' => $tag, 'itemtype' => '', 'items_id' => 0];
            }
        }
        return $out;
    }

    /**
     * Agent enregistré par GLPI (inventaire, contact) : s'il envoie maintenant le TAG donné à sa sonde, c'est reçu. L'ancien
     * TAG n'est alors plus traduit pour lui : une autre entité peut le reprendre, ce PC compris. Jamais d'exception.
     *
     * Sonde revenue dans son entité de départ avant d'avoir changé : son PC a déjà le bon TAG, sauf si le script vient de
     * poser l'autre. Un contact un jour plus tard avec le bon le prouve : il n'y a plus rien à suivre.
     */
    public static function onAgentChange(CommonDBTM $item): void {
        global $DB;

        try {
            $agents_id = (int) $item->getID();
            $tag       = self::clean($item->fields['tag'] ?? '');
            if ($agents_id <= 0 || $tag === '') {
                return;
            }
            $row = self::openRows(['agents_id' => $agents_id])[0] ?? null;
            if ($row === null || (!self::same((string) $row['new_tag'], $tag) && !self::same(self::entityTag((int) $row['entities_id']), $tag))) {
                return;
            }
            if (!array_key_exists('tag', (array) $item->oldvalues)) {
                if ((string) $row['date_creation'] < date('Y-m-d H:i:s', time() - DAY_TIMESTAMP)) {
                    $DB->delete(self::TABLE, ['agents_id' => $agents_id, 'date_end' => null]);
                }
                return;
            }
            $now = date('Y-m-d H:i:s');
            $DB->update(self::TABLE, ['date_end' => $now, 'date_mod' => $now], ['agents_id' => $agents_id, 'date_end' => null]);
            PluginPrintgestionLogger::info('tag', sprintf('Agent %1$d : nouveau TAG « %2$s » reçu.', $agents_id, $tag));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('tag', 'Réception du nouveau TAG d\'une sonde non notée.', $e);
        }
    }

    // ── Vers le PC ─────────────────────────────────────────────────────────────

    /**
     * Ce que la sonde reçoit : ['value' => TAG actuel de son entité, 'from' => celui qu'elle envoie encore], ou null.
     * Seulement pour un ancien TAG de cette entité-là, ou de cette sonde-là : le TAG d'un PC qui n'a pas été renommé n'est
     * jamais touché.
     */
    public static function getOrder(int $entities_id, string $agent_tag, int $agents_id = 0): ?array {
        try {
            $agent_tag = trim($agent_tag);
            if (!PluginPrintgestionAgentdeploy::isValidTag($agent_tag)) {
                return null;
            }
            $current = self::getNewTag($entities_id, $agent_tag, $agents_id);
            return $current === null ? null : ['value' => $current, 'from' => $agent_tag];
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('tag', 'Nouveau TAG non envoyé à une sonde.', $e);
            return null;
        }
    }

    /**
     * TAG actuel de l'entité si celui de l'agent en est un ancien, sinon null (rien n'a changé pour ce PC). Avec
     * $agents_id : compte aussi le changement de cette sonde seule ; déjà reçu, il ne vaut encore que si l'ancien TAG n'est
     * à personne (configuration du PC remise comme avant).
     */
    public static function getNewTag(int $entities_id, string $agent_tag, int $agents_id = 0): ?string {
        $agent_tag = trim($agent_tag);
        if (($agent_tag === '' && $agents_id <= 0) || !PluginPrintgestionSchema::ensureLate()) {
            return null;
        }
        $entity = self::load(['entities_id' => $entities_id, 'old_tag' => $agent_tag])[$entities_id] ?? null;
        $key    = mb_strtolower($agent_tag);
        $own    = $entity['own'][$agents_id][$key] ?? null;
        $mine   = $own !== null && (empty($own['date_end']) || ($agent_tag !== '' && PluginPrintgestionAgentdeploy::getTagOwners($agent_tag, -1) === []));
        return $mine || isset($entity['old'][$key]) ? $entity['tag'] : null;
    }

    // ── Pendant la transition ──────────────────────────────────────────────────

    /**
     * Règles d'affectation de GLPI (RuleImportEntity) : un inventaire qui porte un ancien TAG y entre avec le nouveau.
     * Rien d'autre n'est changé ; à la moindre erreur, GLPI continue comme sans le plugin.
     */
    public static function prepareRuleInput(array $params): array {
        try {
            $input = $params['values']['input'] ?? [];
            $new   = is_array($input) ? self::translate(trim((string) ($input['tag'] ?? '')), (string) ($input['deviceid'] ?? '')) : null;
            return $new === null ? [] : ['tag' => $new];
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Nouveau TAG de ce qui arrive avec un ancien, ou null : celui de la sonde si elle change de TAG à elle seule, même si
     * d'autres PC gardent l'ancien ; sinon celui de l'entité renommée, si plus aucune ne porte l'ancien.
     */
    private static function translate(string $tag, string $deviceid): ?string {
        global $DB;

        if (($tag === '' && $deviceid === '') || !PluginPrintgestionSchema::ensureLate()) {
            return null;
        }
        $rows = iterator_to_array($DB->request(['SELECT' => ['entities_id', 'agents_id', 'date_end'], 'FROM' => self::TABLE, 'WHERE' => ['old_tag' => $tag], 'ORDER' => ['id ASC']]), false);
        if ($rows === []) {
            return null;
        }
        $agent     = $deviceid === '' ? null : $DB->request(['SELECT' => ['id', 'entities_id'], 'FROM' => Agent::getTable(), 'WHERE' => ['deviceid' => $deviceid], 'LIMIT' => 1])->current();
        $agents_id = is_array($agent) ? (int) $agent['id'] : 0;
        $here      = is_array($agent) ? (int) $agent['entities_id'] : -1;
        $had       = [];
        foreach ($rows as $row) {
            $id = (int) $row['entities_id'];
            if ((int) $row['agents_id'] === 0) {
                $had[$id] = true;
            } elseif ((int) $row['agents_id'] !== $agents_id) {
                continue; // une autre sonde : ne concerne pas celle-ci
            } elseif (empty($row['date_end'])) {
                $kept = self::staysAt($agents_id, $here, $id, $tag);
                return $kept !== null ? (self::same($kept, $tag) ? null : $kept) : (self::load(['entities_id' => $id, 'old_tag' => $tag])[$id]['tag'] ?? null);
            } elseif ($id === $here) {
                $had[$id] = true; // déjà reçu, puis configuration du PC remise comme avant
            }
        }
        if ($had === [] || $tag === '' || PluginPrintgestionAgentdeploy::getTagOwners($tag, -1) !== []) {
            return null;
        }
        // Le même TAG a servi à deux clients, l'un après l'autre : seule l'entité où l'agent est rangé départage, même si
        // l'autre n'a plus de TAG valable aujourd'hui.
        $entities = array_intersect_key(self::load(['old_tag' => $tag]), count($had) > 1 ? [$here => true] : $had);
        return $entities === [] ? null : reset($entities)['tag'];
    }

    /** Déplacement de cette sonde vers cette entité, lancé et pas fini ; null sinon. */
    private static function movingState(int $agents_id, int $entities_id): ?array {
        $state = PluginPrintgestionProbemove::readState($agents_id);
        return $state !== null && empty($state['finished']) && (int) ($state['target'] ?? -1) === $entities_id ? $state : null;
    }

    // ── Garde-fou ──────────────────────────────────────────────────────────────

    /**
     * TAG encore envoyé par des PC rangés dans une autre entité : la phrase qui le dit, ou ''. L'entité par défaut de
     * l'inventaire ne compte pas : un PC installé avant que son TAG existe y attend justement qu'on le crée.
     *
     * @param int[] $except sondes en route vers cette entité-ci
     */
    public static function getUseElsewhere(string $tag, int $entities_id, array $except = []): string {
        global $DB;

        $waiting = [0, (int) Config::getConfigurationValue('inventory', 'entities_id_default')];
        $counts  = [];
        foreach ($DB->request(['SELECT' => ['entities_id'], 'FROM' => Agent::getTable(),
            'WHERE' => ['tag' => $tag, 'NOT' => ['entities_id' => array_values(array_unique([$entities_id, ...$waiting]))], ['NOT' => ['id' => [0, ...$except]]]]]) as $row) {
            $counts[(int) $row['entities_id']] = ($counts[(int) $row['entities_id']] ?? 0) + 1;
        }
        if ($counts === []) {
            return '';
        }
        arsort($counts);
        $names = array_unique(array_map([PluginPrintgestionProbemove::class, 'visibleName'], array_slice(array_keys($counts), 0, 3)));
        return sprintf(_n('TAG « %1$s » encore utilisé par %2$d PC de « %3$s », jusqu\'à son prochain passage.',
            'TAG « %1$s » encore utilisé par %2$d PC de « %3$s », jusqu\'à leur prochain passage.', array_sum($counts), 'printgestion'), $tag, array_sum($counts), implode(' », « ', $names));
    }

    /** Le TAG que cette entité portait à cet instant (epoch) a changé depuis, et une autre entité le porte aujourd'hui. */
    public static function isTakenSince(int $entities_id, int $since): bool {
        global $DB;

        $row = PluginPrintgestionSchema::ensureLate() ? $DB->request(['SELECT' => ['old_tag'], 'FROM' => self::TABLE,
            'WHERE' => ['entities_id' => $entities_id, 'agents_id' => 0, 'date_creation' => ['>=', date('Y-m-d H:i:s', $since)]], 'ORDER' => ['id ASC'], 'LIMIT' => 1])->current() : null;
        return is_array($row) && PluginPrintgestionAgentdeploy::getTagOwners((string) $row['old_tag'], $entities_id) !== [];
    }

    // ── À l'écran ──────────────────────────────────────────────────────────────

    /** Où en est le changement de TAG de l'entité : [niveau (ok, info), texte, bulle], ou null s'il n'y a rien à dire. */
    public static function getEntityLine(int $entities_id): ?array {
        global $DB;

        if (!PluginPrintgestionSchema::ensureLate()) {
            return null;
        }
        $entity = self::load(['entities_id' => $entities_id])[$entities_id] ?? null;
        if ($entity === null || $entity['old'] === []) {
            return null;
        }
        $received = $waiting = [];
        foreach ($DB->request([
            'SELECT'     => ['a.id', 'a.tag'],
            'FROM'       => Agent::getTable() . ' AS a',
            'INNER JOIN' => [PluginPrintgestionProbekey::getTable() . ' AS k' => ['ON' => ['k' => 'agents_id', 'a' => 'id']]],
            'WHERE'      => ['a.entities_id' => $entities_id],
        ]) as $row) {
            $tag = mb_strtolower(trim((string) ($row['tag'] ?? '')));
            if ($tag === mb_strtolower($entity['tag'])) {
                $received[(int) $row['id']] = true;
            } elseif (isset($entity['old'][$tag])) {
                $waiting[(int) $row['id']] = true;
            }
        }
        // Plus personne n'attend : ne se dit que quelques jours, et plus du tout si ce TAG-là a quitté l'entité depuis.
        if ($waiting === [] && ((string) $entity['last']['date_creation'] <= self::recentDate() || !self::same((string) $entity['last']['new_tag'], $entity['tag']))) {
            return null;
        }
        // PC sans script de sonde : personne ne leur porte le nouveau TAG, mais GLPI les range toujours ici.
        $others = countElementsInTable(Agent::getTable(), ['entities_id' => $entities_id, 'tag' => array_values($entity['old'])]) - count($waiting);
        $total  = count($received) + count($waiting);
        if ($total === 0 && $others <= 0) {
            return null;
        }
        $help = sprintf(__('TAG « %1$s » changé en « %2$s » le %3$s. Chaque sonde reçoit le nouveau au passage suivant de son script (30 minutes au plus) ; d\'ici là, ce qui arrive avec l\'ancien est rangé ici quand même.', 'printgestion'),
            (string) $entity['last']['old_tag'], $entity['tag'], Html::convDateTime((string) $entity['last']['date_creation']));
        if ($others > 0) {
            $help .= ' ' . sprintf(_n('%d PC sans script de sonde garde l\'ancien TAG : pour le changer, relancez le fichier d\'installation sur ce PC.',
                '%d PC sans script de sonde gardent l\'ancien TAG : pour le changer, relancez le fichier d\'installation sur ces PC.', $others, 'printgestion'), $others);
        }
        if ($total === 0) {
            return ['info', sprintf(_n('Nouveau TAG : %d PC envoie encore l\'ancien', 'Nouveau TAG : %d PC envoient encore l\'ancien', $others, 'printgestion'), $others), $help];
        }
        return [$waiting === [] ? 'ok' : 'info',
            sprintf(_n('Nouveau TAG : reçu par %1$d sonde sur %2$d', 'Nouveau TAG : reçu par %1$d sondes sur %2$d', max(1, count($received)), 'printgestion'), count($received), $total), $help];
    }

    /** La même chose pour une sonde (sa page) : [niveau (ok, info, warning), texte, bulle], ou null. */
    public static function getProbeLine(int $agents_id): ?array {
        return self::getProbeLines([$agents_id])[$agents_id] ?? null;
    }

    /**
     * Pour une liste : agents_id => ligne, seulement ceux qui ont quelque chose à dire. Nombre de requêtes fixe.
     *
     * @param bool $recent réception d'une sonde seule dite pendant SHOW_DAYS jours ; false : toujours (suivi de son déplacement)
     */
    public static function getProbeLines(array $agents_ids, bool $recent = true): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $agents_ids))));
        if ($ids === [] || !PluginPrintgestionSchema::ensureLate()) {
            return [];
        }
        $agents = [];
        foreach ($DB->request(['SELECT' => ['id', 'entities_id', 'tag'], 'FROM' => Agent::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $agents[(int) $row['id']] = $row;
        }
        $entities = $agents === [] ? [] : self::load(['entities_id' => array_values(array_unique(array_map('intval', array_column($agents, 'entities_id'))))]);
        $waiting  = $received = $lines = [];
        foreach ($agents as $id => $agent) {
            $entity = $entities[(int) $agent['entities_id']] ?? null;
            $tag    = trim((string) ($agent['tag'] ?? ''));
            $own    = $entity['own'][$id] ?? [];
            $row    = $own[mb_strtolower($tag)] ?? null;
            $end    = $own === [] ? '' : max(array_map(static fn(array $r): string => (string) ($r['date_end'] ?? ''), $own));
            if ($entity === null) {
                continue;
            }
            if ($row !== null && empty($row['date_end'])) {
                $waiting[$id] = ['last' => $row, 'alone' => true] + $entity;
            } elseif (isset($entity['old'][mb_strtolower($tag)])) {
                $waiting[$id] = $entity;
            } elseif ($end !== '' && (!$recent || $end > self::recentDate()) && self::same($entity['tag'], $tag)) {
                $lines[$id] = ['ok', sprintf(__('Nouveau TAG « %1$s » : reçu le %2$s', 'printgestion'), $entity['tag'], Html::convDateTime($end)),
                    sprintf(__('GLPI Agent envoie maintenant le TAG « %s ».', 'printgestion'), $entity['tag'])];
            } elseif ($entity['old'] !== [] && self::same($entity['tag'], $tag)) {
                $received[$id] = $entity;
            }
        }
        if ($waiting !== []) {
            $keys = [];
            foreach ($DB->request(['SELECT' => ['agents_id', 'sonde_version', 'last_contact'], 'FROM' => PluginPrintgestionProbekey::getTable(), 'WHERE' => ['agents_id' => array_keys($waiting)], 'ORDER' => ['last_contact ASC']]) as $row) {
                $keys[(int) $row['agents_id']] = $row;
            }
            $events = PluginPrintgestionProbeevent::getOpenByAgents(array_keys($waiting));
            foreach ($waiting as $id => $entity) {
                $error      = array_values(array_filter($events[$id] ?? [], static fn(array $event): bool => (string) $event['source'] === 'tag'))[0] ?? null;
                $lines[$id] = self::describeWaiting($entity, trim((string) $agents[$id]['tag']), $keys[$id] ?? null, $error);
            }
        }
        if ($received !== []) {
            // Date de réception, dite pendant SHOW_DAYS jours : l'historique natif de l'agent, à la valeur du TAG actuel.
            foreach ($DB->request(['SELECT' => ['items_id', 'new_value', 'date_mod'], 'FROM' => Log::getTable(),
                'WHERE' => ['itemtype' => 'Agent', 'items_id' => array_keys($received), 'id_search_option' => self::AGENT_TAG_OPTION, 'date_mod' => ['>', self::recentDate()]],
                'ORDER' => ['id ASC']]) as $row) {
                $id = (int) $row['items_id'];
                if (self::same(trim((string) $row['new_value']), $received[$id]['tag']) && (string) $row['date_mod'] >= (string) $received[$id]['last']['date_creation']) {
                    $lines[$id] = ['ok', sprintf(__('Nouveau TAG reçu le %s', 'printgestion'), Html::convDateTime((string) $row['date_mod'])),
                        sprintf(__('GLPI Agent envoie maintenant le TAG « %s ».', 'printgestion'), $received[$id]['tag'])];
                }
            }
        }
        return $lines;
    }

    /** Sonde qui envoie encore l'ancien TAG : ce qui va se passer, ou ce qu'il faut faire. */
    private static function describeWaiting(array $entity, string $agent_tag, ?array $key, ?array $error): array {
        if ($agent_tag === '') {
            return ['info', sprintf(__('Aucun TAG sur ce PC : pour poser « %s », relancez-y le fichier d\'installation de cette entité', 'printgestion'), $entity['tag']),
                __('GLPI reconnaît ce PC à l\'identifiant de son agent, et le range ici.', 'printgestion')];
        }
        $help = sprintf(__('Ce PC envoie encore « %1$s » ; le TAG de son entité est maintenant « %2$s ». GLPI le range ici quand même.', 'printgestion'), $agent_tag, $entity['tag']);
        if ($key === null) {
            return ['warning', __('Pas de script de sonde : relancez le fichier d\'installation sur ce PC', 'printgestion'), $help];
        }
        if (!PluginPrintgestionAgentdeploy::isValidTag($agent_tag)) {
            return ['warning', __('Ancien TAG non remplaçable à distance : relancez le fichier d\'installation sur ce PC', 'printgestion'), $help];
        }
        // Changement de cette sonde seule : son TAG est nommé, celui des autres ne change pas.
        $alone = !empty($entity['alone']);
        if ($error !== null) {
            return ['warning', $alone ? sprintf(__('Nouveau TAG « %s » : pas encore pris par ce PC', 'printgestion'), $entity['tag'])
                : __('Nouveau TAG pas encore pris par ce PC', 'printgestion'), $help . ' ' . (string) $error['message']];
        }
        if ((int) $key['sonde_version'] < self::SCRIPT_MIN) {
            $help .= ' ' . __('Son script de sonde se met d\'abord à jour : un ou deux passages de plus.', 'printgestion');
        } elseif ((string) ($key['last_contact'] ?? '') > (string) $entity['last']['date_creation']) {
            return ['info', $alone ? sprintf(__('Nouveau TAG « %s » : envoyé, attendu au prochain contact de GLPI Agent', 'printgestion'), $entity['tag'])
                : __('Nouveau TAG envoyé, attendu au prochain contact de GLPI Agent', 'printgestion'), $help
                . ' ' . __('GLPI Agent le prend dès qu\'il est au repos.', 'printgestion')];
        }
        return ['info', $alone ? sprintf(__('Nouveau TAG « %s » : envoyé au prochain passage (30 minutes au plus)', 'printgestion'), $entity['tag'])
            : __('Nouveau TAG envoyé au prochain passage (30 minutes au plus)', 'printgestion'), $help];
    }

    private static function recentDate(): string {
        return date('Y-m-d H:i:s', time() - self::SHOW_DAYS * DAY_TIMESTAMP);
    }
}
