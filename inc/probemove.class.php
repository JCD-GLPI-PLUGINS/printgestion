<?php
/**
 * PluginPrintgestionProbemove — « Déplacer la sonde et tout ce qui va avec vers… » une autre entité.
 *
 * Cas visé : une sonde installée depuis l'entité A (qui porte le TAG) alors que les imprimantes du client sont dans
 * une autre entité B. GLPI Inventory ne relève que les imprimantes de l'entité de la plage IP ou de ses ancêtres :
 * tant que la plage reste dans A, les imprimantes de B ne sont pas relevées. Déplacer la sonde, c'est déplacer
 * ensemble ce qui la fait fonctionner, dans cet ordre :
 *   1. le TAG (retiré de A, posé sur B : les prochains inventaires du PC arrivent dans B) ;
 *   2. l'ordinateur (transfert natif de GLPI, réglé pour ne rien supprimer), puis l'agent (le transfert ne le
 *      touche pas) ;
 *   3. les plages IP de GLPI Inventory (entité, et nom quand il porte celui de l'entité) ;
 *   4. les tâches et jobs de GLPI Inventory (même chose ; écriture directe : GLPI Inventory refuse de modifier une
 *      tâche active, et « restreindre à l'entité de la tâche » n'est pas touché), puis les cibles de « Relever quand
 *      même » que les plages relèvent désormais d'elles-mêmes ;
 *   5. ce que Print Gestion garde pour la sonde (raccordements, clés, erreurs, commandes, alertes, tickets
 *      automatiques, vue des sondes, comptes rendus d'installation) ;
 *   6. la relance (relevé préparé de nouveau, couverture invalidée, « Inventaire immédiat » demandé à la sonde).
 *
 * Sûreté, parce que le geste se fait chez un vrai client :
 *  - l'aperçu dit exactement ce qui sera fait ; une empreinte du plan est revérifiée au clic, et rien ne part si la
 *    situation a changé entre-temps ;
 *  - chaque étape est idempotente : déjà faite (à la main, ou par un inventaire qui a déjà rangé le PC), elle est
 *    reconnue et passée ; faite, elle est relue dans la base ;
 *  - tout s'arrête à la première erreur ; l'état est gardé dans glpi_configs (une clé par agent), et l'étape en
 *    erreur se reprend d'un bouton ;
 *  - rien de saisi à la main n'est supprimé : ce que le transfert natif supprimerait, ou emporterait sans nécessité,
 *    bloque l'étape 2 avec la raison et le geste à faire ; seuls les liens posés par l'inventaire passent (il les
 *    remet au passage suivant).
 * Les fréquences de relevé sont des réglages d'entité : jamais copiées, seulement montrées quand elles diffèrent.
 *
 * Plusieurs sondes d'un coup (1.0.5, action massive « Déplacer vers… ») : un plan par sonde, les autres sondes choisies
 * étant ses compagnes. Ce qu'elles ont en commun (TAG, plages) n'est alors plus un blocage : il part une fois, avec la
 * première. Toutes sont contrôlées avant de toucher au TAG, puis déplacées l'une après l'autre ; la première qui s'arrête
 * arrête tout. Chaque sonde garde son propre état, qui nomme les autres (« group ») : le suivi et la reprise les
 * retrouvent. Une sonde seule est un geste d'une sonde : même code, même comportement.
 *
 * TAG, au choix (1.0.5). « Garder » : l'étape 1 ci-dessus, le TAG part avec la sonde. « Changer » : la sonde prend celui de
 * la cible, ou un nouveau posé dessus ; son script le pose sur le PC au passage suivant (PluginPrintgestionTagrename). La
 * source ne perd le sien que si plus aucun PC ne compte dessus. Chaque sonde du geste change alors pour elle seule.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbemove {

    /** État d'un déplacement : configuration GLPI du plugin, une clé par agent (JSON lisible, écrit directement). */
    const CONTEXT      = 'plugin:printgestion';
    const STATE_PREFIX = 'probe_move_';
    /** Départ d'une entité, gardé quand la sonde repart plus loin (suivi du numéro de l'entité ; même début, lu avec eux). */
    const LEFT_PREFIX  = self::STATE_PREFIX . 'left_';

    const STEPS         = 6;
    const STEP_TAG      = 1;
    const STEP_TRANSFER = 2;
    const STEP_RANGES   = 3;
    const STEP_TASKS    = 4;
    const STEP_DATA     = 5;
    const STEP_RELAUNCH = 6;

    /** Sondes déplacées d'un même geste, au plus : elles passent l'une après l'autre, dans la même requête. */
    const MAX_PROBES = 10;

    /** Tables de GLPI Inventory écrites directement (étapes 3 et 4) et lues pour le suivi. */
    const RANGES_TABLE    = 'glpi_plugin_glpiinventory_ipranges';
    const TASKS_TABLE     = 'glpi_plugin_glpiinventory_tasks';
    const JOBS_TABLE      = 'glpi_plugin_glpiinventory_taskjobs';
    const JOBSTATES_TABLE = 'glpi_plugin_glpiinventory_taskjobstates';

    /** Droits de GLPI Inventory (PluginGlpiinventoryIPRange::$rightname, PluginGlpiinventoryTask::$rightname). */
    const RIGHT_RANGES = 'plugin_glpiinventory_iprange';
    const RIGHT_TASKS  = 'plugin_glpiinventory_task';

    /**
     * Accès aux entités du déplacement : toutes dans l'entité active ; certaines hors de l'entité active mais dans
     * les entités du profil (changer d'entité active suffit) ; une hors du profil.
     */
    const ACCESS_OK     = 'ok';
    const ACCESS_ACTIVE = 'active';
    const ACCESS_NO     = 'no';

    /**
     * Réglages du transfert natif de l'ordinateur (Transfer::moveItems), tous écrits : les valeurs par défaut du
     * cœur suppriment ce qui est lié.
     *
     * Gardé tel quel : historique, composants, disques, ports et liens réseau, réservations, informations
     * financières (le fournisseur n'est pas touché : keep_supplier à 0 le laisse en place), lieu (repris, ou recréé
     * dans la cible sous le même nom). Les tickets automatiques de la sonde suivent le PC (2 = déplacés).
     *
     * À 0 tout le reste. Print Gestion bloque l'étape quand le PC a un lien saisi à la main de ces types (contrat,
     * document, certificat, logiciel ou licence, appareil branché, ticket venu d'ailleurs) : le réglage n'en retire
     * aucun. Les liens venus de l'inventaire (logiciels, licences, appareils branchés, is_dynamic = 1) sont retirés
     * par le transfert, les logiciels et les appareils eux-mêmes restant où ils sont ; l'inventaire suivant remet ceux
     * qu'il remonte. Ils ne bloquent pas : chaque inventaire les recrée (le système d'exploitation vu comme
     * logiciel, l'écran par son numéro de série), le blocage ne se lèverait jamais. Un réglage à 1 ferait pire : il
     * emporterait l'objet lié dans la cible, et lancerait dans le cœur un nettoyage des liens orphelins de TOUTE la
     * base (simulate* de Transfer).
     */
    const TRANSFER_OPTIONS = [
        'keep_history'        => 1,
        'keep_device'         => 1,
        'keep_disk'           => 1,
        'keep_networklink'    => 2,
        'keep_reservation'    => 1,
        'keep_infocom'        => 1,
        'keep_location'       => 1,
        'keep_ticket'         => 2,
        'keep_dc_monitor'     => 0,
        'clean_dc_monitor'    => 0,
        'keep_dc_phone'       => 0,
        'clean_dc_phone'      => 0,
        'keep_dc_peripheral'  => 0,
        'clean_dc_peripheral' => 0,
        'keep_dc_printer'     => 0,
        'clean_dc_printer'    => 0,
        'keep_supplier'       => 0,
        'clean_supplier'      => 0,
        'keep_contact'        => 0,
        'clean_contact'       => 0,
        'keep_contract'       => 0,
        'clean_contract'      => 0,
        'keep_software'       => 0,
        'clean_software'      => 0,
        'keep_document'       => 0,
        'clean_document'      => 0,
        'keep_cartridgeitem'  => 0,
        'clean_cartridgeitem' => 0,
        'keep_cartridge'      => 0,
        'keep_consumable'     => 0,
        'keep_certificate'    => 0,
        'clean_certificate'   => 0,
        'lock_updated_fields' => 0,
    ];

    /** Vrai pendant le transfert lancé par ce déplacement : le crochet ITEM_TRANSFER n'avertit pas. */
    private static bool $running = false;

    // ── Contrats ──────────────────────────────────────────────────────────────

    /**
     * Page d'aperçu du déplacement d'une sonde (ou de plusieurs), l'entité cible déjà choisie si elle est donnée.
     *
     * @param ?string $new_tag null : garder le TAG ; sinon en changer ('' : celui que la page propose)
     */
    public static function getMoveUrl(int|array $agents_id, int $target_entities_id = 0, ?string $new_tag = null): string {
        $ids = is_array($agents_id) && count($agents_id) === 1 ? (int) reset($agents_id) : $agents_id;
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/probemove.php?'
            . (is_array($ids) ? implode('&', array_map(static fn(int $id): string => 'agents_id%5B%5D=' . $id, $ids)) : 'agents_id=' . $ids)
            . ($target_entities_id > 0 ? '&target=' . $target_entities_id : '')
            . ($new_tag !== null ? '&tag_choice=change' . ($new_tag !== '' ? '&new_tag=' . rawurlencode($new_tag) : '') : '');
    }

    /** Choix du TAG reçu par la page : null pour le garder, sinon le nouveau ('' : celui que la page propose). */
    public static function parseTagChoice(array $input): ?string {
        if (($input['tag_choice'] ?? '') !== 'change') {
            return null;
        }
        return is_string($input['new_tag'] ?? null) ? trim($input['new_tag']) : '';
    }

    /**
     * Suivi du dernier déplacement d'une sonde (toujours montré tant qu'un déplacement est interrompu), avec les
     * sondes parties du même geste.
     */
    public static function getFollowUpUrl(int $agents_id): string {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/probemove.php?agents_id=' . $agents_id . '&suivi=1';
    }

    /**
     * L'utilisateur peut déplacer cette sonde (et vers cette entité si elle est donnée) : module Déploiement, droit
     * Déploiement en modification, agent qui est bien une sonde, agent, source et cible dans l'entité active, droits
     * natifs du geste (entité, transfert, ordinateurs, agents). Les droits qui ne dépendent que du plan (GLPI
     * Inventory, entité précise) sont revérifiés par l'aperçu et à chaque étape.
     */
    public static function canMove(int $agents_id, int $target_entities_id = 0): bool {
        return self::moveAccess($agents_id, $target_entities_id) === self::ACCESS_OK;
    }

    /**
     * Comme canMove(), avec en plus ACCESS_ACTIVE : tout est permis, sauf qu'une des entités (agent, source, cible)
     * n'est pas dans l'entité active alors qu'elle est dans les entités du profil. Changer d'entité active suffit :
     * ce n'est pas une affaire de droits.
     */
    private static function moveAccess(int $agents_id, int $target_entities_id): string {
        try {
            if ($agents_id <= 0 || !self::canUse()) {
                return self::ACCESS_NO;
            }
            $agent = new Agent();
            if (!$agent->getFromDB($agents_id) || self::activeAccess([(int) $agent->fields['entities_id']]) === self::ACCESS_NO
                || !self::isProbe($agents_id)) {
                return self::ACCESS_NO;
            }
            $source = self::detectSource($agent);
            if ($target_entities_id > 0 && ($target_entities_id === $source || !self::entityExists($target_entities_id))) {
                return self::ACCESS_NO;
            }
            if (self::getGlobalMissingRights() !== []) {
                return self::ACCESS_NO;
            }
            return self::activeAccess(array_merge([(int) $agent->fields['entities_id'], $source], $target_entities_id > 0 ? [$target_entities_id] : []));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : droits de déplacement non vérifiés.', $agents_id), $e);
            return self::ACCESS_NO;
        }
    }

    /**
     * Il reste au moins une entité où envoyer la sonde : la liste « Vers » de la page (entités actives de
     * l'utilisateur, sans la source ni la racine) n'est pas vide. Sinon « Déplacer vers… » mènerait à une liste vide.
     */
    private static function hasOtherTarget(int $agents_id): bool {
        $agent = self::openable($agents_id);
        if ($agent === null) {
            return false;
        }
        $active = array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? []));
        return array_diff($active, [self::detectSource($agent), 0]) !== [];
    }

    /** La page du déplacement s'ouvre : module, droit Déploiement en modification, sonde dans l'entité active. */
    public static function canOpen(int $agents_id): bool {
        try {
            return self::openable($agents_id) !== null;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : page du déplacement refusée sur erreur.', $agents_id), $e);
            return false;
        }
    }

    /**
     * La page ne s'ouvre pas pour la seule raison que la sonde n'est pas dans l'entité active (module, droit et sonde
     * vérifiés, son entité est dans le profil) : la page le dit, avec le passage en structure complète, au lieu d'une
     * page introuvable.
     */
    public static function blockedByActiveEntity(int $agents_id): bool {
        try {
            if ($agents_id <= 0 || !self::canUse()) {
                return false;
            }
            $agent = new Agent();
            return $agent->getFromDB($agents_id)
                && self::activeAccess([(int) $agent->fields['entities_id']]) === self::ACCESS_ACTIVE
                && self::isProbe($agents_id);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : entité active non vérifiée.', $agents_id), $e);
            return false;
        }
    }

    // ── Logique pure (testée sans base : .github/ci/test_probemove.php) ───────

    /**
     * L'entité est dans les entités du profil, celles que « Structure complète » rend actives (Session::
     * changeActiveEntities('all')) : listée par le profil, ou sous une entité du profil donnée avec ses sous-entités.
     *
     * @param array $profile_entities $_SESSION['glpiactiveprofile']['entities'] : [['id' => …, 'is_recursive' => …], …]
     * @param int[] $ancestors        entités mères de $entities_id
     */
    public static function profileCovers(array $profile_entities, int $entities_id, array $ancestors): bool {
        $ancestors = array_map('intval', $ancestors);
        foreach ($profile_entities as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $id = (int) $row['id'];
            if ($id === $entities_id || (!empty($row['is_recursive']) && in_array($id, $ancestors, true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Nom d'une plage ou d'une tâche créée par le plugin, pour sa nouvelle entité : « Print Gestion · <entité> · … »
     * devient « Print Gestion · <cible> · … ». Un nom qui ne porte pas ce préfixe (posé par un administrateur), ou
     * qui ne contient pas le nom de l'entité source (entité renommée depuis, nom coupé), est gardé tel quel.
     */
    public static function renameForTarget(string $name, string $source_label, string $target_label): string {
        $prefix = PluginPrintgestionCollectsetup::NAME_PREFIX;
        if ($source_label === '' || $target_label === '' || $source_label === $target_label || !str_starts_with($name, $prefix)) {
            return $name;
        }
        $sep    = ' · ';
        $rest   = substr($name, strlen($prefix));
        $needle = $source_label . $sep;
        $at     = strpos($rest, $needle);
        // Le nom de l'entité est toujours en tête (plage) ou après la méthode (tâche) : précédé du préfixe ou de « · ».
        while ($at !== false && $at > 0 && ($at < strlen($sep) || substr($rest, $at - strlen($sep), strlen($sep)) !== $sep)) {
            $at = strpos($rest, $needle, $at + 1);
        }
        if ($at === false) {
            return $name;
        }
        return mb_substr($prefix . substr($rest, 0, $at) . $target_label . $sep . substr($rest, $at + strlen($needle)), 0, 255);
    }

    /**
     * Décision de l'étape 1 (TAG).
     *
     * @param string $tag                   TAG envoyé par l'agent
     * @param int[]  $owners                entités qui portent ce TAG (sans tenir compte de la casse, comme la base)
     * @param string $target_tag            TAG actuel de la cible
     * @param int    $others_with_tag       autres agents qui envoient le même TAG
     * @param int    $agents_on_target_tag  agents (autres que la sonde) qui envoient le TAG actuel de la cible
     * @return array ['status' => todo|already|blocked, 'clear_source' => bool, 'set_target' => bool,
     *               'replace' => bool, 'blockers' => codes agent_no_tag|tag_elsewhere|tag_shared|target_tag_used]
     */
    public static function decideTag(string $tag, array $owners, int $source, int $target, string $target_tag, int $others_with_tag, int $agents_on_target_tag): array {
        $tag        = trim($tag);
        $target_tag = trim($target_tag);
        $owners     = array_values(array_unique(array_map('intval', $owners)));
        $out        = ['status' => 'todo', 'clear_source' => false, 'set_target' => false, 'replace' => false, 'blockers' => []];
        if ($tag === '') {
            $out['status']     = 'blocked';
            $out['blockers'][] = 'agent_no_tag';
            return $out;
        }
        $same                = strcasecmp($target_tag, $tag) === 0;
        $out['clear_source'] = $source !== $target && in_array($source, $owners, true);
        $out['set_target']   = !$same;
        $out['replace']      = !$same && $target_tag !== '';
        if (!$out['clear_source'] && !$out['set_target'] && array_diff($owners, [$target]) === []) {
            // Déjà fait (à la main, ou par un déplacement précédent) : rien à écrire, rien à refuser.
            $out['status'] = 'already';
            return $out;
        }
        if (array_diff($owners, [$source, $target]) !== []) {
            $out['blockers'][] = 'tag_elsewhere';
        }
        if ($others_with_tag > 0) {
            $out['blockers'][] = 'tag_shared';
        }
        if ($out['replace'] && $agents_on_target_tag > 0) {
            $out['blockers'][] = 'target_tag_used';
        }
        if ($out['blockers'] !== []) {
            $out['status'] = 'blocked';
        }
        return $out;
    }

    /**
     * Décision de l'étape 1 quand la sonde prend un autre TAG.
     *
     * @param string $new        TAG demandé, ou celui que la cible a déjà
     * @param string $target_tag TAG actuel de la cible ('' : le nouveau y est posé)
     * @param bool   $taken      une autre entité porte déjà $new
     * @param bool   $used       des PC d'une autre entité envoient encore $new
     * @param bool   $leaves     le TAG de la source est celui de cette sonde
     * @param int    $dependents autres PC qui comptent encore sur ce TAG de la source
     * @return array ['clear_source' => bool, 'set_target' => bool,
     *               'blockers' => codes new_empty|new_invalid|target_tag_invalid|new_taken|new_used]
     */
    public static function decideNewTag(string $new, string $target_tag, bool $taken, bool $used, bool $leaves, int $dependents): array {
        $new      = trim($new);
        $fixed    = trim($target_tag) !== '';
        $blockers = match (true) {
            $new === ''                                         => ['new_empty'],
            !PluginPrintgestionAgentdeploy::isValidTag($new)    => [$fixed ? 'target_tag_invalid' : 'new_invalid'],
            $taken                                              => ['new_taken'],
            $used && !$fixed                                    => ['new_used'],
            default                                             => [],
        };
        return ['clear_source' => $leaves && $dependents === 0, 'set_target' => !$fixed, 'blockers' => $blockers];
    }

    /** Liste de GLPI Inventory ([{"Type":"id"}, …]) → [[type, id], …]. */
    public static function parseRefs(?string $json): array {
        $list = json_decode((string) $json, true);
        $refs = [];
        if (is_array($list)) {
            foreach ($list as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                foreach ($entry as $type => $id) {
                    if (is_string($type) && is_numeric($id)) {
                        $refs[] = [$type, (int) $id];
                    }
                }
            }
        }
        return $refs;
    }

    /** Sondes demandées à la page (une, ou une liste) : numéros valables, sans doublon, dans un ordre stable. */
    public static function parseIds(mixed $value): array {
        $ids = array_map(static fn($id): int => is_scalar($id) ? (int) $id : 0, is_array($value) ? $value : [$value]);
        $ids = array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
        sort($ids);
        return $ids;
    }

    /** Job qui ne sert qu'à cette sonde, ou qu'aux sondes d'un même geste : aucun autre acteur. */
    public static function isOwnActors(array $refs, int|array $agents): bool {
        $agents = (array) $agents;
        foreach ($refs as [$type, $id]) {
            if ($type !== Agent::class || !in_array($id, $agents, true)) {
                return false;
            }
        }
        return $refs !== [] && count($refs) <= count($agents);
    }

    /** Cette liste vise-t-elle cet objet ? */
    public static function hasRef(array $refs, string $type, int $id): bool {
        return in_array([$type, $id], $refs, true);
    }

    /**
     * Entité proposée d'office : celle qui contient les imprimantes « Dans une autre entité » de la sonde, si elles
     * sont toutes dans une seule (autre que la source) ; 0 sinon.
     *
     * @param array $counts entities_id => nombre d'imprimantes
     */
    public static function proposeTarget(array $counts, int $source): int {
        $entities = [];
        foreach ($counts as $entities_id => $count) {
            if ((int) $count > 0 && (int) $entities_id !== $source) {
                $entities[] = (int) $entities_id;
            }
            if ((int) $count > 0 && (int) $entities_id === $source) {
                return 0;
            }
        }
        return count($entities) === 1 ? $entities[0] : 0;
    }

    /**
     * Entité qui serait la seule à avoir un TAG vide (chaîne vide, pas « aucun TAG ») après le déplacement : une règle
     * d'affectation par TAG qui accepte un TAG vide y rangerait tout équipement inventorié sans TAG. 0 s'il n'y en a
     * pas, ou plusieurs (GLPI ne choisit alors aucune entité). La source repasse à « aucun TAG », la cible reçoit un TAG.
     *
     * @param int[] $empty entités dont le TAG vaut '' aujourd'hui
     */
    public static function loneEmptyTag(array $empty, int $source, int $target, bool $clear_source, bool $set_target): int {
        $after = [];
        foreach ($empty as $entities_id) {
            $entities_id = (int) $entities_id;
            if (($clear_source && $entities_id === $source) || ($set_target && $entities_id === $target)) {
                continue;
            }
            $after[$entities_id] = true;
        }
        return count($after) === 1 ? (int) array_key_first($after) : 0;
    }

    /**
     * Empreinte de ce qui sera fait : objets visés, entités, noms, décisions, blocages, droits. Pas les nombres
     * qui bougent tout seuls (erreurs, commandes) : ils ne changent pas le geste.
     */
    public static function signature(array $plan): string {
        $steps = [];
        foreach ($plan['steps'] ?? [] as $n => $step) {
            $steps[(int) $n] = [(string) ($step['status'] ?? ''), array_values($step['blockers'] ?? [])];
        }
        return sha1((string) json_encode([
            (int) ($plan['agents_id'] ?? 0), (int) ($plan['source'] ?? 0), (int) ($plan['target'] ?? 0), $plan['tag'] ?? [],
            (int) ($plan['computers_id'] ?? 0), (int) ($plan['computer_entity'] ?? 0), (int) ($plan['agent_entity'] ?? 0),
            $plan['ranges'] ?? [], $plan['tasks'] ?? [], $plan['raccordements'] ?? [], array_values($plan['keys'] ?? []),
            $steps, array_values($plan['rights'] ?? []),
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    public static function stepLabel(int $step): string {
        return match ($step) {
            self::STEP_TAG      => __('TAG de l\'entité', 'printgestion'),
            self::STEP_TRANSFER => __('Ordinateur et agent', 'printgestion'),
            self::STEP_RANGES   => __('Plages IP', 'printgestion'),
            self::STEP_TASKS    => __('Tâches de collecte', 'printgestion'),
            self::STEP_DATA     => __('Données de Print Gestion', 'printgestion'),
            self::STEP_RELAUNCH => __('Relance des relevés', 'printgestion'),
            default             => sprintf(__('Étape %d', 'printgestion'), $step),
        };
    }

    // ── Sonde, entités, droits ────────────────────────────────────────────────

    /** Module Déploiement actif et droit Déploiement en modification : sans eux, aucune entrée ne mène au déplacement. */
    public static function canUse(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('deploiement')
            && Session::haveRight('plugin_printgestion_deploiement', UPDATE);
    }

    /** Nom du PC de la sonde, ou celui de l'agent s'il n'a pas de fiche d'ordinateur. */
    private static function pcName(array $agent): string {
        $name = PluginPrintgestionAgentsetting::getHostName($agent);
        return $name !== '' ? $name : (string) $agent['name'];
    }

    private static function openable(int $agents_id): ?Agent {
        if ($agents_id <= 0 || !self::canUse()) {
            return null;
        }
        $agent = new Agent();
        if (!$agent->getFromDB($agents_id) || !Session::haveAccessToEntity((int) $agent->fields['entities_id']) || !self::isProbe($agents_id)) {
            return null;
        }
        return $agent;
    }

    /** Agent utilisé par Print Gestion (raccordement, tâche de collecte du plugin) ou qui a le script de sonde. */
    public static function isProbe(int $agents_id): bool {
        return PluginPrintgestionProbe::isUsedByPrintgestion($agents_id) || PluginPrintgestionProbekey::getForAgent($agents_id) !== null;
    }

    /**
     * Entité d'où part la sonde : celle du déplacement interrompu, sinon celle de son dernier raccordement (c'est là
     * que vivent ses plages et ses tâches, même si un inventaire a déjà rangé l'agent ailleurs), sinon celle de sa
     * clé de sonde (l'entité d'où le script a été installé), sinon la sienne. Une entité supprimée depuis ne compte pas :
     * GLPI ne la met dans les droits de personne, la sonde ne pourrait plus être déplacée ni son déplacement oublié.
     */
    private static function detectSource(Agent $agent): int {
        global $DB;

        $agents_id = (int) $agent->getID();
        $state     = self::readState($agents_id);
        if ($state !== null && empty($state['finished']) && self::entityExists((int) $state['source'])) {
            return (int) $state['source'];
        }
        $row = $DB->request([
            'SELECT' => ['entities_id'],
            'FROM'   => PluginPrintgestionRaccordement::getTable(),
            'WHERE'  => ['agents_id' => $agents_id, 'NOT' => ['status' => PluginPrintgestionRaccordement::STATUS_ABANDONED]],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        if (is_array($row) && self::entityExists((int) $row['entities_id'])) {
            return (int) $row['entities_id'];
        }
        $key = PluginPrintgestionProbekey::getForAgent($agents_id);
        if ($key !== null && isset($key['entities_id']) && self::entityExists((int) $key['entities_id'])) {
            return (int) $key['entities_id'];
        }
        return (int) $agent->fields['entities_id'];
    }

    private static function entityExists(int $entities_id): bool {
        return $entities_id >= 0 && countElementsInTable(Entity::getTable(), ['id' => $entities_id]) > 0;
    }

    private static function entityName(int $entities_id): string {
        return (string) Dropdown::getDropdownName(Entity::getTable(), $entities_id);
    }

    /**
     * Nom d'une entité pour l'écran : jamais celui d'une entité hors du profil de l'utilisateur. Une entité du profil
     * hors de l'entité active garde son nom : l'utilisateur la voit en changeant d'entité active. Supprimée depuis, GLPI ne
     * la compte plus dans aucun droit : dite comme telle, sans nom.
     */
    public static function visibleName(int $entities_id, string $stored = ''): string {
        if (!Session::haveAccessToEntity($entities_id) && !self::inProfile($entities_id)) {
            return self::entityExists($entities_id) ? __('une entité hors de vos droits', 'printgestion') : __('une entité supprimée depuis', 'printgestion');
        }
        return $stored !== '' ? $stored : self::entityName($entities_id);
    }

    /** Entité dans les entités du profil actif (active ou non) : profileCovers() sur la session. */
    private static function inProfile(int $entities_id): bool {
        return $entities_id >= 0
            && self::profileCovers((array) ($_SESSION['glpiactiveprofile']['entities'] ?? []), $entities_id, self::ancestors($entities_id));
    }

    /**
     * Session::haveAccessToEntity ne lit que l'entité active : ACCESS_ACTIVE quand celles qui manquent sont dans le
     * profil (changer d'entité active suffit), ACCESS_NO dès qu'une est hors du profil.
     *
     * @param int[] $entities
     */
    private static function activeAccess(array $entities): string {
        $access = self::ACCESS_OK;
        foreach (array_unique(array_map('intval', $entities)) as $id) {
            if (Session::haveAccessToEntity($id)) {
                continue;
            }
            if (!self::inProfile($id)) {
                return self::ACCESS_NO;
            }
            $access = self::ACCESS_ACTIVE;
        }
        return $access;
    }

    /**
     * Seule l'entité active manque : le dire, avec le conseil juste et le passage en structure complète (natif,
     * /Session/ChangeEntity, qui ramène sur cette page). Pas une affaire de droits.
     *
     * @param int[] $needed entités que l'entité active doit contenir (source, cible…)
     */
    private static function activeEntityHtml(array $needed): string {
        global $CFG_GLPI;

        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $quote   = static fn(array $ids): string => implode(', ', array_map(static fn(int $id): string => '« ' . self::entityName($id) . ' »', $ids));
        $needed  = array_values(array_unique(array_map('intval', $needed)));
        $missing = array_values(array_filter($needed, static fn(int $id): bool => !Session::haveAccessToEntity($id)));
        $text    = count($needed) > 1
            ? sprintf(__('Votre entité active ne contient pas %1$s. Choisissez-en une qui contient %2$s (par exemple leur entité mère, sous-entités comprises), ou passez en structure complète.', 'printgestion'), $quote($missing), $quote($needed))
            : sprintf(__('Votre entité active ne contient pas %s. Choisissez-en une qui la contient, ou passez en structure complète.', 'printgestion'), $quote($missing));
        $button  = "<form method='post' action='" . $esc(($CFG_GLPI['root_doc'] ?? '') . '/Session/ChangeEntity') . "' class='d-inline'>"
            . Html::hidden('full_structure', ['value' => 'true'])
            . "<button type='submit' class='btn btn-sm btn-outline-primary'><i class='ti ti-sitemap me-1'></i>" . $esc(__('Passer en structure complète', 'printgestion')) . "</button>"
            . Html::closeForm(false);
        return "<div class='list-group list-group-flush mb-2'>" . PluginPrintgestionUi::statusRow('warning', $text, $button) . "</div>";
    }

    /** Page de sondes dont une au moins est rangée hors de l'entité active (blockedByActiveEntity) : le dire, rien d'autre. */
    public static function showActiveEntityPage(int|array $agents_id): void {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $names    = [];
        $entities = [];
        foreach (self::parseIds($agents_id) as $id) {
            $agent = new Agent();
            if ($agent->getFromDB($id)) {
                $names[]    = self::pcName($agent->fields);
                $entities[] = (int) $agent->fields['entities_id'];
            }
        }
        if ($names === []) {
            echo PluginPrintgestionUi::emptyState(__('Sonde introuvable.', 'printgestion'));
            return;
        }
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>"
            . $esc(self::moveTitle($names)) . "</h3></div>"
            . "<div class='card-body'>" . self::activeEntityHtml($entities) . "</div></div>";
    }

    /** @param string[] $names PC du geste */
    private static function moveTitle(array $names): string {
        return count($names) === 1
            ? sprintf(__('Déplacer la sonde « %s »', 'printgestion'), reset($names))
            : sprintf(__('Déplacer %d sondes', 'printgestion'), count($names));
    }

    private static function entityTag(int $entities_id): string {
        global $DB;

        $row = $DB->request(['SELECT' => ['tag'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => $entities_id]])->current();
        return is_array($row) ? trim((string) ($row['tag'] ?? '')) : '';
    }

    /** @return int[] entités parentes */
    private static function ancestors(int $entities_id): array {
        return array_values(array_map('intval', getAncestorsOf(Entity::getTable(), $entities_id)));
    }

    /** Un objet (lieu, contrat) se voit-il depuis l'entité cible ? */
    private static function seenFrom(string $table, int $id, int $target): bool {
        global $DB;

        $row = $DB->request(['SELECT' => ['entities_id', 'is_recursive'], 'FROM' => $table, 'WHERE' => ['id' => $id]])->current();
        if (!is_array($row)) {
            return true;
        }
        return (int) $row['entities_id'] === $target
            || ((int) $row['is_recursive'] === 1 && in_array((int) $row['entities_id'], self::ancestors($target), true));
    }

    /** GLPI Inventory installé, actif (classes chargeables) et ses tables présentes. */
    private static function inventoryPresent(): bool {
        global $DB;

        return class_exists('PluginGlpiinventoryTask') && class_exists('PluginGlpiinventoryTaskjob')
            && $DB->tableExists(self::RANGES_TABLE) && $DB->tableExists(self::TASKS_TABLE) && $DB->tableExists(self::JOBS_TABLE);
    }

    /** Droits natifs sans lesquels le geste ne peut pas aller au bout, quelle que soit la sonde. */
    private static function getGlobalMissingRights(): array {
        $missing = [];
        if (!Session::haveRight('entity', UPDATE)) {
            $missing[] = __('Entités : modification (le TAG est un champ de l\'entité).', 'printgestion');
        }
        if (!Session::haveRight('transfer', READ)) {
            $missing[] = __('« Transférer » en lecture (l\'ordinateur passe par le transfert natif de GLPI).', 'printgestion');
        }
        if (!Session::haveRight(Computer::$rightname, UPDATE)) {
            $missing[] = __('Ordinateurs : modification.', 'printgestion');
        }
        if (!Session::haveRight(Agent::$rightname, UPDATE)) {
            $missing[] = __('Agents : modification.', 'printgestion');
        }
        return $missing;
    }

    /** Droits manquants pour ce plan précis : les droits globaux, puis ceux de chaque objet à modifier. */
    private static function getMissingRights(array $plan): array {
        $missing = self::getGlobalMissingRights();
        // Hors de l'entité active mais dans le profil : pas un droit, l'aperçu le dit à part (activeEntityHtml).
        if (!Session::haveAccessToEntity($plan['source'])) {
            $missing[] = self::inProfile($plan['source'])
                ? sprintf(__('« %s » n\'est pas dans votre entité active : changez d\'entité active.', 'printgestion'), $plan['source_name'])
                : __('Une partie de la sonde est dans une entité hors de vos droits.', 'printgestion');
        }
        if (!Session::haveAccessToEntity($plan['target'])) {
            $missing[] = self::inProfile($plan['target'])
                ? sprintf(__('« %s » n\'est pas dans votre entité active : changez d\'entité active.', 'printgestion'), $plan['target_name'])
                : __('Entité cible hors de vos droits.', 'printgestion');
        }
        if ($plan['tag']['clear_source'] && !(new Entity())->can($plan['source'], UPDATE)) {
            $missing[] = sprintf(__('Modification de l\'entité « %s » (son TAG) refusée par votre profil.', 'printgestion'), $plan['source_name']);
        }
        if ($plan['tag']['set_target'] && !(new Entity())->can($plan['target'], UPDATE)) {
            $missing[] = sprintf(__('Modification de l\'entité « %s » (son TAG) refusée par votre profil.', 'printgestion'), $plan['target_name']);
        }
        if ($plan['computers_id'] > 0 && $plan['computer_entity'] !== $plan['target'] && !(new Computer())->can($plan['computers_id'], UPDATE)) {
            $missing[] = __('Modification de l\'ordinateur de la sonde refusée par votre profil.', 'printgestion');
        }
        if ($plan['agent_entity'] !== $plan['target'] && !(new Agent())->can($plan['agents_id'], UPDATE)) {
            $missing[] = __('Modification de l\'agent refusée par votre profil.', 'printgestion');
        }
        if (array_filter($plan['ranges'], static fn(array $r): bool => $r['todo']) !== [] && !Session::haveRight(self::RIGHT_RANGES, UPDATE)) {
            $missing[] = __('GLPI Inventory, plages IP : modification.', 'printgestion');
        }
        if (array_filter($plan['tasks'], static fn(array $t): bool => $t['todo']) !== [] && !Session::haveRight(self::RIGHT_TASKS, UPDATE)) {
            $missing[] = __('GLPI Inventory, tâches : modification.', 'printgestion');
        }
        return array_values(array_unique($missing));
    }

    // ── Aperçu : le plan ──────────────────────────────────────────────────────

    /**
     * Ce qui sera fait pour déplacer la sonde vers $target, étape par étape : lignes (ce qui sera fait, ou déjà
     * fait), blocages (avec le geste qui les lève), avertissements, droits manquants, et l'empreinte du tout.
     *
     * @param array  $companions autres sondes du même geste (agents_id => entité de départ) : ce qu'elles ont en commun
     *                           avec celle-ci part avec elles, et ne bloque pas
     * @param string $tag_with   nom de la compagne qui part avant celle-ci avec le même TAG ('' : c'est celle-ci qui le porte)
     * @param ?string $new_tag   null : la sonde garde son TAG ; sinon celui qu'elle prend (celui de la cible, si elle en a un)
     * @param int[]  $gone       sondes du geste parties avant celle-ci (seulement avec $new_tag)
     */
    public static function buildPlan(int $agents_id, int $target, array $companions = [], string $tag_with = '', ?string $new_tag = null, array $gone = []): array {
        $agent = new Agent();
        if (!$agent->getFromDB($agents_id)) {
            throw new RuntimeException(sprintf('agent %d introuvable', $agents_id));
        }
        $source = self::detectSource($agent);
        $plan   = [
            'agents_id'       => $agents_id,
            'agent_name'      => (string) $agent->fields['name'],
            'agent_entity'    => (int) $agent->fields['entities_id'],
            'companions'      => $companions,
            'tag_with'        => $tag_with,
            'source'          => $source,
            'target'          => $target,
            'source_name'     => self::entityName($source),
            'target_name'     => self::entityName($target),
            'computers_id'    => 0,
            'computer_name'   => '',
            'computer_entity' => -1,
            'tag'             => ['value' => '', 'clear_source' => false, 'set_target' => false, 'old_target' => ''],
            'ranges'          => [],
            'tasks'           => [],
            'following'       => [],
            'raccordements'   => [],
            'keys'            => [],
            'pc_names'        => [],
            'printers'        => [],
            'add'             => [],
            'offer'           => false,
            'steps'           => [],
            'warnings'        => [],
            'rights'          => [],
        ];
        for ($n = 1; $n <= self::STEPS; $n++) {
            $plan['steps'][$n] = ['todo' => false, 'lines' => [], 'blockers' => []];
        }
        if ($new_tag === null) {
            self::planTag($plan, $agent);
        } else {
            self::planTagChange($plan, $agent, $new_tag, $gone);
        }
        self::planBalance($plan);
        self::planTransfer($plan, $agent);
        self::planInventory($plan);
        self::planData($plan);
        self::planTargets($plan);
        self::planRelaunch($plan);
        self::planWarnings($plan);
        $plan['rights'] = self::getMissingRights($plan);
        $todo = false;
        $blocked = false;
        foreach ($plan['steps'] as $n => $step) {
            $status = $step['blockers'] !== [] ? 'blocked' : ($step['todo'] ? 'todo' : 'already');
            $plan['steps'][$n]['status']  = $status;
            $plan['steps'][$n]['summary'] = self::stepSummary((int) $n, $plan);
            $todo    = $todo || $status === 'todo';
            $blocked = $blocked || $status === 'blocked';
        }
        $plan['can_run']   = !$blocked && $todo && $plan['rights'] === [];
        $plan['signature'] = self::signature($plan);
        return $plan;
    }

    /** Une étape de l'aperçu en quelques mots, sur sa ligne repliée. */
    private static function stepSummary(int $n, array $plan): string {
        $ranges = count(array_filter($plan['ranges'], static fn(array $r): bool => $r['todo']));
        $tasks  = count(array_filter($plan['tasks'], static fn(array $t): bool => $t['todo']));
        $raccs  = array_keys($plan['raccordements']);
        return match ($n) {
            self::STEP_TAG      => implode(' → ', array_map(static fn(string $tag): string => '« ' . $tag . ' »',
                array_filter(array_unique([$plan['tag']['value'], $plan['tag']['new'] ?? '']), static fn(string $tag): bool => $tag !== ''))),
            self::STEP_TRANSFER => self::memberName($plan),
            self::STEP_RANGES   => $ranges > 0 ? sprintf(_n('%d plage', '%d plages', $ranges, 'printgestion'), $ranges) : '',
            self::STEP_TASKS    => $tasks > 0 ? sprintf(_n('%d tâche', '%d tâches', $tasks, 'printgestion'), $tasks) : '',
            self::STEP_DATA     => $raccs !== [] ? sprintf(_n('raccordement n° %s', 'raccordements n° %s', count($raccs), 'printgestion'), implode(', ', $raccs)) : '',
            self::STEP_RELAUNCH => __('au prochain contact de la sonde', 'printgestion'),
            default             => '',
        };
    }

    /**
     * Le geste entier : un plan par sonde qui part, dans l'ordre où elles partiront, et ce qui bloque leur ensemble. Une
     * seule sonde : son plan, et son empreinte. Plusieurs : une empreinte commune, revérifiée au clic.
     *
     * @param int[] $ids sondes choisies ; celles déjà dans la cible sont écartées (« there »), mais comptent comme
     *                   compagnes : le TAG qu'elles partagent peut venir les rejoindre
     * @param ?string $new_tag null : garder le TAG ; sinon le nouveau, le même pour toutes ('' : celui que GLPI propose)
     * @return array ['target', 'new_tag' => ?string, 'plans' => agents_id => plan, 'there' => agents_id => PC, 'blockers',
     *               'offer' => blocage que « Changer de TAG » lèverait, 'can_run', 'signature']
     */
    public static function buildGroup(array $ids, int $target, ?string $new_tag = null): array {
        if ($new_tag !== null) {
            $target_tag = self::entityTag($target);
            $new_tag    = $target_tag !== '' ? $target_tag : (trim($new_tag) !== '' ? trim($new_tag) : self::proposeTag($target, $ids));
        }
        $sources = [];
        $tags    = [];
        $names   = [];
        $bearers = [];
        foreach ($ids as $id) {
            $agent = new Agent();
            if (!$agent->getFromDB($id)) {
                throw new RuntimeException(sprintf('agent %d introuvable', $id));
            }
            $sources[$id] = self::detectSource($agent);
            $tags[$id]    = trim((string) ($agent->fields['tag'] ?? ''));
            $names[$id]   = self::pcName($agent->fields);
        }
        $moving = count($ids) > 1 ? array_keys(array_filter($sources, static fn(int $source): bool => $source !== $target)) : $ids;
        // La première à partir emporte le TAG : une sonde dont l'entité de départ le porte, s'il y en a une.
        foreach (count($moving) > 1 ? $moving : [] as $id) {
            $bearers[$id] = $tags[$id] !== '' && strcasecmp(self::entityTag($sources[$id]), $tags[$id]) === 0;
        }
        usort($moving, static fn(int $a, int $b): int => [$bearers[$b] ?? false, $a] <=> [$bearers[$a] ?? false, $b]);

        $plans    = [];
        $carriers = []; // TAG => première sonde qui part avec
        $ranges   = []; // adresses => [plage, sonde]
        $blockers = [];
        foreach ($moving as $id) {
            $tag        = mb_strtolower($tags[$id]);
            $companions = array_diff_key($sources, [$id => true]);
            $plans[$id] = $new_tag === null
                ? self::buildPlan($id, $target, $companions, $tag !== '' ? ($carriers[$tag] ?? '') : '')
                : self::buildPlan($id, $target, $companions, $plans === [] ? '' : $names[array_key_first($plans)], $new_tag, array_keys($plans));
            if ($tag !== '') {
                $carriers[$tag] ??= $names[$id];
            }
            foreach ($plans[$id]['ranges'] as $range_id => $range) {
                if ($range['entities_id'] === $target) {
                    continue; // déjà dans la cible : le plan de la sonde la compare lui-même aux autres
                }
                // Deux plages aux mêmes adresses sur une seule sonde : elles partent telles quelles, comme pour un geste d'une sonde.
                [$other_id, $other] = $ranges[$range['ips']] ??= [$range_id, $id];
                if ($other_id !== $range_id && $other !== $id) {
                    $blockers[] = sprintf(__('« %1$s » et « %2$s » ont chacune leur plage %3$s : la cible n\'en garde qu\'une. Supprimez l\'une des deux, puis revenez.', 'printgestion'), $names[$other], $names[$id], $range['ips']);
                }
            }
        }
        $mixed = $new_tag === null && count($carriers) > 1;
        if ($mixed) {
            $list = [];
            foreach ($moving as $id) {
                $list[] = sprintf(__('« %1$s » (TAG « %2$s »)', 'printgestion'), $names[$id], $tags[$id]);
            }
            array_unshift($blockers, sprintf(__('Une entité n\'a qu\'un TAG, et ces sondes en envoient plusieurs : %s. Déplacez ensemble seulement celles qui ont le même.', 'printgestion'), implode(', ', $list)));
        }
        $there = array_diff_key($names, $plans);
        return [
            'target'    => $target,
            'new_tag'   => $new_tag,
            'plans'     => $plans,
            'there'     => $there,
            'blockers'  => $blockers,
            'offer'     => $mixed || in_array(true, array_column($plans, 'offer'), true),
            'can_run'   => $blockers === [] && $plans !== [] && !in_array(false, array_column($plans, 'can_run'), true),
            'signature' => count($ids) === 1 && $plans !== []
                ? reset($plans)['signature']
                : sha1((string) json_encode([$target, array_keys($plans), array_keys($there), $blockers, array_column($plans, 'signature')], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)),
        ];
    }

    private static function planTag(array &$plan, Agent $agent): void {
        $agents_id = $plan['agents_id'];
        $tag       = trim((string) ($agent->fields['tag'] ?? ''));
        $coming    = self::comingTag($agent);
        if ($coming !== '') {
            $plan['offer']                               = true;
            $plan['steps'][self::STEP_TAG]['todo']       = true;
            // Sans script qui parle, attendre ne servirait à rien : dire ce qui manque.
            $stuck                                       = self::changeBlocker($tag, PluginPrintgestionProbekey::getForAgent($agents_id));
            $plan['steps'][self::STEP_TAG]['blockers'][] = $stuck === ''
                ? sprintf(__('Un nouveau TAG « %s » est en route vers ce PC : attendez qu\'il l\'ait pris (prochain passage du script, 30 minutes au plus), ou changez de TAG.', 'printgestion'), $coming)
                : sprintf(__('Ce PC n\'a pas encore pris le nouveau TAG « %s » de son entité.', 'printgestion'), $coming) . ' ' . $stuck;
        }
        if ($plan['tag_with'] !== '') {
            $plan['tag']['value']                     = $tag;
            $plan['steps'][self::STEP_TAG]['lines'][] = sprintf(__('Le TAG « %1$s » est déplacé une seule fois, avec « %2$s ».', 'printgestion'), $tag, $plan['tag_with']);
            return;
        }
        $group     = array_merge([$agents_id], array_keys($plan['companions']));
        $src_tag   = self::entityTag($plan['source']);
        $tgt_tag   = self::entityTag($plan['target']);
        $owners    = $tag !== '' ? array_map('intval', array_keys(PluginPrintgestionAgentdeploy::getTagOwners($tag, -1))) : [];
        [$others, $apart] = self::othersWithTag($tag, $group);
        $on_target = $tgt_tag !== '' && strcasecmp($tgt_tag, $tag) !== 0 ? self::countingOn($plan['target'], $tgt_tag, [$agents_id]) : [];
        $decision  = self::decideTag($tag, $owners, $plan['source'], $plan['target'], $tgt_tag, $others, count($on_target));
        $awaiting  = $decision['clear_source'] ? self::awaiting($plan['source'], $tag, $group) : [];
        // Autres sondes au même TAG : elles se déplacent avec celle-ci, d'un clic. Les autres agents, eux, bloquent.
        $mates         = in_array('tag_shared', $decision['blockers'], true) ? array_diff_key(self::tagMates($tag, $group), array_flip($apart)) : [];
        $plan['add']   = array_keys($mates);
        $plan['offer'] = $plan['offer'] || $decision['blockers'] !== [] || $awaiting !== [];
        // Le TAG posé sur la cible est celui de la source, à la lettre, quand c'est elle qui le porte.
        $value = in_array($plan['source'], $owners, true) && strcasecmp($src_tag, $tag) === 0 ? $src_tag : $tag;
        $plan['tag'] = ['value' => $value, 'clear_source' => $decision['clear_source'], 'set_target' => $decision['set_target'], 'old_target' => $tgt_tag];

        $step = &$plan['steps'][self::STEP_TAG];
        $step['todo'] = $decision['status'] === 'todo' || $decision['status'] === 'blocked';
        if ($mates !== []) {
            $step['blockers'][] = sprintf(_n(
                'La sonde « %1$s » envoie le même TAG « %2$s » : elle partirait aussi vers la cible à son prochain inventaire. Les deux se déplacent ensemble.',
                'Les sondes « %1$s » envoient le même TAG « %2$s » : elles partiraient aussi vers la cible à leur prochain inventaire. Elles se déplacent toutes ensemble.',
                count($mates),
                'printgestion'
            ), implode(' », « ', $mates), $tag);
            $others -= count($mates);
        }
        foreach ($decision['blockers'] as $code) {
            if ($code === 'tag_shared' && $others <= 0) {
                continue;
            }
            $step['blockers'][] = match ($code) {
                'agent_no_tag'    => __('L\'agent n\'envoie aucun TAG : GLPI ne saurait pas où ranger les prochains inventaires du PC.', 'printgestion'),
                'tag_elsewhere'   => sprintf(__('Le TAG « %s » est aussi porté par une autre entité : un TAG ne doit mener qu\'à une seule entité, à corriger d\'abord.', 'printgestion'), $tag),
                'tag_shared'      => sprintf(_n(
                    '%1$d autre agent envoie le même TAG « %2$s » (%3$s) : il partirait lui aussi vers la cible à son prochain inventaire. S\'il doit suivre, déplacez le TAG vous-même (fiches des deux entités), puis revenez : l\'étape sera reconnue comme faite.',
                    '%1$d autres agents envoient le même TAG « %2$s » (%3$s) : ils partiraient eux aussi vers la cible à leur prochain inventaire. S\'ils doivent suivre, déplacez le TAG vous-même (fiches des deux entités), puis revenez : l\'étape sera reconnue comme faite.',
                    $others,
                    'printgestion'
                ), $others, $tag, self::agentNames($tag, array_merge($apart, array_keys($mates)))),
                'target_tag_used' => sprintf(_n(
                    'La cible a déjà son propre TAG « %1$s », envoyé ou attendu par %2$d agent (%3$s) : le remplacer l\'enverrait ailleurs. Réglez le TAG de la cible vous-même, puis revenez.',
                    'La cible a déjà son propre TAG « %1$s », envoyé ou attendu par %2$d agents (%3$s) : le remplacer les enverrait ailleurs. Réglez le TAG de la cible vous-même, puis revenez.',
                    count($on_target),
                    'printgestion'
                ), $tgt_tag, count($on_target), self::rowNames($on_target)),
                default           => $code,
            };
        }
        if ($awaiting !== []) {
            $step['blockers'][] = self::awaitingText($awaiting, $tag, $plan['source_name']);
        }
        if ($decision['status'] === 'already') {
            $step['lines'][] = sprintf(__('Le TAG « %1$s » est déjà sur « %2$s », et seulement là.', 'printgestion'), $tag, $plan['target_name']);
        }
        if ($decision['clear_source']) {
            $step['lines'][] = sprintf(__('Retirer le TAG « %1$s » de « %2$s ».', 'printgestion'), $value, $plan['source_name']);
        }
        if ($decision['set_target'] && $tag !== '') {
            $step['lines'][] = $tgt_tag === ''
                ? sprintf(__('Poser le TAG « %1$s » sur « %2$s ».', 'printgestion'), $value, $plan['target_name'])
                : sprintf(__('Poser le TAG « %1$s » sur « %2$s », à la place de « %3$s » (aucun agent ne l\'envoie).', 'printgestion'), $value, $plan['target_name'], $tgt_tag);
        }
        if ($decision['status'] !== 'already' && PluginPrintgestionAgentdeploy::canActivateTagRule() && PluginPrintgestionAgentdeploy::findLooseTagCriteria() !== []) {
            $step['lines'][] = __('Règle d\'affectation par TAG de Print Gestion : corrigée au lancement pour refuser un TAG vide.', 'printgestion');
        }
        unset($step);
    }

    /** TAG que ce PC doit encore recevoir (entité renommée, ou sonde qui vient d'en changer), '' sinon. */
    private static function comingTag(Agent $agent): string {
        $tag = trim((string) ($agent->fields['tag'] ?? ''));
        return $tag === '' ? '' : (string) PluginPrintgestionTagrename::getNewTag((int) $agent->fields['entities_id'], $tag, (int) $agent->getID());
    }

    /**
     * Agents hors du geste qui suivraient ce TAG s'il changeait d'entité : [combien, agents qui ne comptent pas]. Une sonde
     * qui a déjà changé de TAG dans GLPI n'en est pas, même si son PC envoie encore celui-ci.
     */
    private static function othersWithTag(string $tag, array $group): array {
        $others = $tag !== '' ? countElementsInTable(Agent::getTable(), ['tag' => $tag, 'NOT' => ['id' => $group]]) : 0;
        if ($others === 0) {
            return [0, $group];
        }
        $apart = array_merge($group, PluginPrintgestionTagrename::getLeaving($tag));
        return [countElementsInTable(Agent::getTable(), ['tag' => $tag, 'NOT' => ['id' => $apart]]), $apart];
    }

    /**
     * Agents qui comptent sur le TAG de cette entité : ils l'envoient, ou ils envoient encore un ancien et l'attendent.
     *
     * @param int[] $except agents qui ne comptent pas
     */
    private static function countingOn(int $entities_id, string $tag, array $except): array {
        return array_values(array_filter(PluginPrintgestionTagrename::getDependents($entities_id, $tag, $except), static fn(array $row): bool => (int) $row['id'] > 0));
    }

    /** Agents qui n'ont pas encore pris ce TAG : ce qu'ils envoient ne mène à l'entité que tant qu'elle le porte. */
    private static function awaiting(int $entities_id, string $tag, array $except): array {
        return array_values(array_filter(self::countingOn($entities_id, $tag, $except), static fn(array $row): bool => strcasecmp(trim((string) $row['tag']), $tag) !== 0));
    }

    private static function awaitingText(array $rows, string $tag, string $source_name): string {
        return sprintf(_n(
            '%1$d autre agent (%2$s) n\'a pas encore pris le TAG « %3$s » de « %4$s » : si ce TAG partait, GLPI ne saurait plus où le ranger. Attendez qu\'il l\'ait pris, ou changez de TAG.',
            '%1$d autres agents (%2$s) n\'ont pas encore pris le TAG « %3$s » de « %4$s » : si ce TAG partait, GLPI ne saurait plus où les ranger. Attendez qu\'ils l\'aient pris, ou changez de TAG.',
            count($rows),
            'printgestion'
        ), count($rows), self::rowNames($rows), $tag, $source_name);
    }

    /** Noms d'agents déjà lus : cinq au plus, pour l'écran. */
    private static function rowNames(array $rows): string {
        return implode(', ', array_map('strval', array_column(array_slice($rows, 0, 5), 'name'))) . (count($rows) > 5 ? ', …' : '');
    }

    /**
     * TAG proposé pour la cible quand la sonde en change : le nom de l'entité, suivi d'un numéro s'il est déjà porté par une
     * entité, ou encore envoyé par des PC d'une autre. '' : le nom n'en donne aucun.
     *
     * @param int[] $group sondes du geste
     */
    private static function proposeTag(int $target, array $group): string {
        $name = self::entityName($target);
        $at   = strrpos($name, ' > ');
        $base = PluginPrintgestionAgentdeploy::normalizeTag($at === false ? $name : substr($name, $at + 3));
        for ($n = 1; $base !== '' && $n <= 50; $n++) {
            $tag = $n === 1 ? $base : mb_substr($base, 0, 96) . '-' . $n;
            if (PluginPrintgestionAgentdeploy::getTagOwners($tag, $target) === [] && PluginPrintgestionTagrename::getUseElsewhere($tag, $target, $group) === '') {
                return $tag;
            }
        }
        return '';
    }

    /**
     * Ce que « Changer de TAG » fait pour une sonde, d'après la base : le choix proposé, l'aperçu et l'étape 1 s'en servent.
     *
     * @param string $wanted TAG demandé (la cible garde le sien si elle en a un)
     * @param int[]  $group  sondes du geste
     * @param int[]  $gone   celles qui seront parties avant celle-ci
     * @return array ['sent' => TAG que GLPI connaît au PC, 'new', 'old' => TAG à remplacer sur le PC, 'from' => TAG de la source,
     *               'leaves', 'dependents' => agents, 'clear_source', 'set_target', 'late' => script à mettre d'abord à jour,
     *               'blockers' => ce qui bloque le TAG, 'probe' => ce qui bloque sur le PC ('' : rien)]
     */
    private static function tagChange(Agent $agent, int $source, int $target, string $wanted, array $group, array $gone = []): array {
        $agents_id  = (int) $agent->getID();
        $sent       = trim((string) ($agent->fields['tag'] ?? ''));
        $from       = self::entityTag($source);
        $target_tag = self::entityTag($target);
        $new        = $target_tag !== '' ? $target_tag : trim($wanted);
        $tags       = PluginPrintgestionTagrename::getPossibleTags($agents_id, (int) $agent->fields['entities_id'], $sent);
        $leaves     = $from !== '' && isset($tags[mb_strtolower($from)]);
        $dependents = $leaves ? PluginPrintgestionTagrename::getDependents($source, $from, array_merge([$agents_id], $gone)) : [];
        $owners     = array_keys(PluginPrintgestionAgentdeploy::getTagOwners($new, $target));
        $used       = $target_tag === '' && $new !== '' && $owners === [] ? PluginPrintgestionTagrename::getUseElsewhere($new, $target, $group) : '';
        $decision   = self::decideNewTag($new, $target_tag, $owners !== [], $used !== '', $leaves, count($dependents));
        $old        = array_values(array_diff_key($tags, [mb_strtolower($new) => true]));
        $key        = PluginPrintgestionProbekey::getForAgent($agents_id);
        $blockers   = array_map(static fn(string $code): string => match ($code) {
            'new_empty'          => __('Donnez le nouveau TAG : le nom de la cible n\'en propose aucun.', 'printgestion'),
            'new_invalid'        => sprintf(__('TAG « %s » invalide : lettres, chiffres, point, tiret ou soulignement, 100 caractères au plus.', 'printgestion'), $new),
            'target_tag_invalid' => sprintf(__('Le TAG « %s » de la cible contient un caractère refusé : corrigez-le sur sa fiche, puis revenez.', 'printgestion'), $new),
            'new_taken'          => $target_tag !== ''
                ? sprintf(__('Le TAG « %s » est aussi porté par une autre entité : un TAG ne doit mener qu\'à une seule entité, à corriger d\'abord.', 'printgestion'), $new)
                : sprintf(__('Le TAG « %1$s » est déjà celui de « %2$s » : choisissez-en un autre.', 'printgestion'), $new, self::visibleName((int) reset($owners))),
            'new_used'           => $used . ' ' . __('Choisissez un autre TAG.', 'printgestion'),
            default              => $code,
        }, $decision['blockers']);
        return [
            'sent'         => $sent,
            'new'          => $new,
            'old'          => $old,
            'from'         => $from,
            'leaves'       => $leaves,
            'dependents'   => $dependents,
            'clear_source' => $decision['clear_source'],
            'set_target'   => $decision['set_target'],
            'late'         => $old !== [] && $sent !== '' && $key !== null && (int) ($key['sonde_version'] ?? 0) < PluginPrintgestionTagrename::SCRIPT_MIN,
            'blockers'     => $blockers,
            'probe'        => $old === [] ? '' : self::changeBlocker($sent, $key),
        ];
    }

    /** Pourquoi ce PC ne peut pas prendre un autre TAG maintenant ('' : il peut). */
    private static function changeBlocker(string $sent, ?array $key): string {
        return match (true) {
            PluginPrintgestionAgentdeploy::getTagRuleStatus()['active'] === null
                => __('Règle d\'affectation par TAG absente ou désactivée : un nouveau TAG ne mènerait nulle part (onglet « Déploiement Agent » de l\'entité).', 'printgestion'),
            $key === null
                => __('Pas de script de sonde sur ce PC : GLPI ne peut pas lui envoyer un autre TAG. Posez-le d\'abord, depuis la page de la sonde.', 'printgestion'),
            (int) strtotime((string) ($key['last_contact'] ?? '')) < time() - DAY_TIMESTAMP
                => __('Script de sonde muet depuis plus de 24 heures : il ne recevrait pas le nouveau TAG.', 'printgestion') . ' ' . PluginPrintgestionProbekey::lastPassText($key),
            $sent !== '' && !PluginPrintgestionAgentdeploy::isValidTag($sent)
                => sprintf(__('Le TAG « %s » de ce PC contient un caractère refusé : il ne se remplace pas à distance. Relancez-y le fichier d\'installation de la cible.', 'printgestion'), $sent),
            default => '',
        };
    }

    /**
     * « A » garde son TAG, et pour qui.
     *
     * @param int[] $next autres sondes du geste parties de la même entité : la dernière emporte le TAG
     */
    private static function keptTagLine(string $source_name, array $change, array $next): string {
        if (array_diff(array_map('intval', array_column($change['dependents'], 'id')), $next) === []) {
            return sprintf(__('« %1$s » garde son TAG « %2$s » jusqu\'à la dernière sonde de ce déplacement.', 'printgestion'), $source_name, $change['from']);
        }
        $names = array_map([self::class, 'pcName'], array_slice($change['dependents'], 0, 3));
        return sprintf(__('« %1$s » garde son TAG « %2$s », encore utilisé par %3$s.', 'printgestion'), $source_name, $change['from'],
            implode(', ', $names) . (count($change['dependents']) > 3 ? ', …' : ''));
    }

    /**
     * Étape 1 quand la sonde prend un autre TAG : ce qui est écrit dans GLPI, et ce qui part au PC. La première sonde du geste
     * pose le TAG sur la cible ; la dernière à compter sur celui de la source le lui retire.
     *
     * @param int[] $gone sondes du geste parties avant celle-ci
     */
    private static function planTagChange(array &$plan, Agent $agent, string $wanted, array $gone): void {
        $agents_id   = $plan['agents_id'];
        $change      = self::tagChange($agent, $plan['source'], $plan['target'], $wanted, array_merge([$agents_id], array_keys($plan['companions'])), $gone);
        $set         = $change['set_target'] && $plan['tag_with'] === '';
        // from : le TAG de la source, qui n'est pas celui du PC quand elle a été renommée et que le PC ne l'a pas encore pris.
        $plan['tag'] = ['value' => $change['sent'], 'clear_source' => $change['clear_source'], 'set_target' => $set,
            'old_target' => $change['set_target'] ? '' : $change['new'], 'new' => $change['new'], 'from' => $change['from']];

        $step             = &$plan['steps'][self::STEP_TAG];
        $step['blockers'] = array_merge($change['blockers'], $change['probe'] !== '' ? [$change['probe']] : []);
        $step['todo']     = $set || $change['clear_source'] || !PluginPrintgestionTagrename::isFollowing($agents_id, $plan['target'], $change['old']);
        $step['lines'][]  = match (true) {
            $set                  => sprintf(__('Poser le TAG « %1$s » sur « %2$s ».', 'printgestion'), $change['new'], $plan['target_name']),
            $change['set_target'] => sprintf(__('Le TAG « %1$s » est posé sur « %2$s » avec « %3$s ».', 'printgestion'), $change['new'], $plan['target_name'], $plan['tag_with']),
            default               => sprintf(__('« %1$s » garde son TAG « %2$s ».', 'printgestion'), $plan['target_name'], $change['new']),
        };
        if ($change['clear_source']) {
            $step['lines'][] = sprintf(__('Retirer le TAG « %1$s » de « %2$s ».', 'printgestion'), $change['from'], $plan['source_name']);
        } elseif ($change['leaves']) {
            $step['lines'][] = self::keptTagLine($plan['source_name'], $change, array_keys($plan['companions'], $plan['source'], true));
        }
        if ($change['old'] === []) {
            $step['lines'][] = sprintf(__('La sonde envoie déjà le TAG « %s » : rien à lui envoyer.', 'printgestion'), $change['new']);
        } elseif ($change['sent'] === '') {
            $step['lines'][] = sprintf(__('Ce PC n\'envoie aucun TAG : GLPI le reconnaît à l\'identifiant de son agent, et le range dans « %1$s ». Pour qu\'il porte « %2$s », relancez-y ensuite le fichier d\'installation de cette entité.', 'printgestion'), $plan['target_name'], $change['new']);
        } else {
            $sent            = strcasecmp($change['sent'], $change['new']) !== 0 ? $change['sent'] : $change['old'][0];
            $step['lines'][] = sprintf(__('Envoyer le TAG « %1$s » au PC, à la place de « %2$s » : au prochain passage de son script (30 minutes au plus).', 'printgestion'), $change['new'], $sent);
            $step['lines'][] = sprintf(__('D\'ici là, ce que cette sonde envoie avec « %1$s » est rangé dans « %2$s ». Les autres PC ne changent pas.', 'printgestion'), $sent, $plan['target_name']);
            if ($change['late']) {
                $step['lines'][] = __('Son script de sonde se met d\'abord à jour : un ou deux passages de plus.', 'printgestion');
            }
        }
        if ($step['todo'] && PluginPrintgestionAgentdeploy::canActivateTagRule() && PluginPrintgestionAgentdeploy::findLooseTagCriteria() !== []) {
            $step['lines'][] = __('Règle d\'affectation par TAG de Print Gestion : corrigée au lancement pour refuser un TAG vide.', 'printgestion');
        }
        unset($step);
    }

    /**
     * Le choix « Changer de TAG », pour des sondes et une cible : le TAG qu'elles prendraient, et ce qui l'empêche.
     *
     * @return array ['tag' => string, 'target' => c'est celui de la cible, 'reason' => '' si c'est possible]
     */
    private static function changeOffer(array $ids, int $target): array {
        $target_tag = self::entityTag($target);
        $tag        = $target_tag !== '' ? $target_tag : self::proposeTag($target, $ids);
        $reason     = '';
        foreach ($ids as $id) {
            $agent  = new Agent();
            $source = $agent->getFromDB($id) ? self::detectSource($agent) : $target;
            if ($source === $target) {
                continue;
            }
            $change = self::tagChange($agent, $source, $target, $tag, $ids);
            // Pas de TAG à proposer : il se saisit, ce n'est pas une raison de fermer le choix.
            $reason = $change['probe'] !== '' && count($ids) > 1 ? '« ' . self::pcName($agent->fields) . ' » : ' . $change['probe'] : $change['probe'];
            $reason = $reason !== '' || $tag === '' ? $reason : ($change['blockers'][0] ?? '');
            if ($reason !== '') {
                break;
            }
        }
        return ['tag' => $tag, 'target' => $target_tag !== '', 'reason' => $reason];
    }

    /**
     * Blocage : la sonde relève des imprimantes qui étaient là avant elle, et en perdrait autant qu'elle en gagnerait, ou
     * plus (la renvoyer d'où elle vient). D'après ses raccordements, pas d'après la couverture en cache.
     */
    private static function planBalance(array &$plan): void {
        $balance = PluginPrintgestionRaccordement::getMoveBalance((int) $plan['agents_id'], (int) $plan['target']);
        if (!PluginPrintgestionRaccordement::isLosingMove($balance)) {
            return;
        }
        $plan['steps'][self::STEP_TAG]['blockers'][] = sprintf(_n(
            'La sonde relève %1$d imprimante qu\'elle perdrait dans « %2$s », pour %3$d de gagnée : elle est sans doute déjà au bon endroit. Si cette imprimante doit aller dans la cible, transférez-la d\'abord (action native de GLPI), puis revenez.',
            'La sonde relève %1$d imprimantes qu\'elle perdrait dans « %2$s », pour %3$d de gagnée(s) : elle est sans doute déjà au bon endroit. Si ces imprimantes doivent aller dans la cible, transférez-les d\'abord (action native de GLPI), puis revenez.',
            $balance['lost'],
            'printgestion'
        ), $balance['lost'], $plan['target_name'], $balance['gained']);
    }

    /**
     * Sondes au même TAG qui ne sont pas du geste, et que l'utilisateur peut y ajouter : agents_id => nom du PC. Rien si
     * le geste dépassait alors MAX_PROBES : reste le conseil donné pour les autres agents (déplacer le TAG à la main).
     */
    private static function tagMates(string $tag, array $group): array {
        global $DB;

        $probes = array_values(array_diff(PluginPrintgestionProbe::getProbeAgentIds([]), $group));
        $mates  = [];
        if ($probes !== []) {
            foreach ($DB->request(['FROM' => Agent::getTable(), 'WHERE' => ['tag' => $tag, 'id' => $probes], 'ORDER' => ['name'], 'LIMIT' => self::MAX_PROBES]) as $row) {
                if (self::canOpen((int) $row['id'])) {
                    $mates[(int) $row['id']] = self::pcName($row);
                }
            }
        }
        return count($group) + count($mates) <= self::MAX_PROBES ? $mates : [];
    }

    /** Noms des agents (autres que ceux-là) qui envoient ce TAG : cinq au plus, pour l'écran. */
    private static function agentNames(string $tag, array $except): string {
        global $DB;

        $names = [];
        $total = countElementsInTable(Agent::getTable(), ['tag' => $tag, 'NOT' => ['id' => $except]]);
        foreach ($DB->request([
            'SELECT' => ['name'],
            'FROM'   => Agent::getTable(),
            'WHERE'  => ['tag' => $tag, 'NOT' => ['id' => $except]],
            'ORDER'  => ['name'],
            'LIMIT'  => 5,
        ]) as $row) {
            $names[] = (string) $row['name'];
        }
        return implode(', ', $names) . ($total > count($names) ? ', …' : '');
    }

    private static function planTransfer(array &$plan, Agent $agent): void {
        $step   = &$plan['steps'][self::STEP_TRANSFER];
        $target = $plan['target'];
        $cid    = (string) ($agent->fields['itemtype'] ?? '') === Computer::class ? (int) $agent->fields['items_id'] : 0;
        if ($cid > 0) {
            $computer = new Computer();
            if (!$computer->getFromDB($cid)) {
                $step['blockers'][] = __('La fiche de l\'ordinateur de la sonde est introuvable : à vérifier avant de déplacer.', 'printgestion');
            } else {
                $plan['computers_id']    = $cid;
                $plan['computer_name']   = (string) $computer->fields['name'];
                $plan['computer_entity'] = (int) $computer->fields['entities_id'];
                if ($plan['computer_entity'] === $target) {
                    $step['lines'][] = sprintf(__('L\'ordinateur « %1$s » est déjà dans « %2$s ».', 'printgestion'), $plan['computer_name'], $plan['target_name']);
                } else {
                    $step['todo']    = true;
                    $step['lines'][] = sprintf(__('Transférer l\'ordinateur « %1$s » vers « %2$s » (transfert natif de GLPI, réglé pour ne rien supprimer).', 'printgestion'), $plan['computer_name'], $plan['target_name']);
                    $check           = self::inspectTransfer($computer, $target);
                    array_push($step['lines'], ...$check['lines']);
                    array_push($step['blockers'], ...$check['blockers']);
                }
            }
        } else {
            $step['lines'][] = __('Agent sans fiche d\'ordinateur : seul l\'agent change d\'entité.', 'printgestion');
        }
        if ($plan['agent_entity'] === $target) {
            $step['lines'][] = sprintf(__('L\'agent « %1$s » est déjà dans « %2$s ».', 'printgestion'), $plan['agent_name'], $plan['target_name']);
        } else {
            $step['todo']    = true;
            $step['lines'][] = sprintf(__('Passer l\'agent « %1$s » dans « %2$s » (le transfert natif ne le touche pas).', 'printgestion'), $plan['agent_name'], $plan['target_name']);
        }
        unset($step);
    }

    /**
     * Ce que le transfert natif ferait de ce qui est lié au PC, avec TRANSFER_OPTIONS : ce qui reste attaché (lignes)
     * et ce qui serait supprimé ou emporté sans nécessité (blocages, avec le geste qui les lève).
     *
     * @return array ['lines' => string[], 'blockers' => string[]]
     */
    private static function inspectTransfer(Computer $computer, int $target): array {
        global $DB;

        $cid      = (int) $computer->getID();
        $lines    = [];
        $blockers = [];
        $of_pc    = ['itemtype' => Computer::class, 'items_id' => $cid];
        $redo     = __('ou transférez le PC vous-même (Parc > Ordinateurs, action « Ajouter à la liste de transfert », puis Administration > Règles > Transférer), puis reprenez ici : l\'étape sera reconnue comme faite.', 'printgestion');

        // Appareils branchés à la main : couper le lien serait une suppression ; le garder emporterait l'appareil. Ceux
        // que l'inventaire a branchés (is_dynamic = 1) : lien retiré par le transfert, remis par l'inventaire suivant.
        $connected = [];
        $dyn_links = 0;
        foreach ($DB->request([
            'SELECT' => ['itemtype_peripheral', 'items_id_peripheral', 'is_dynamic'],
            'FROM'   => \Glpi\Asset\Asset_PeripheralAsset::getTable(),
            'WHERE'  => ['itemtype_asset' => Computer::class, 'items_id_asset' => $cid],
        ]) as $row) {
            if ((int) $row['is_dynamic'] === 1) {
                $dyn_links++;
                continue;
            }
            $item        = getItemForItemtype((string) $row['itemtype_peripheral']);
            $connected[] = $item instanceof CommonDBTM && $item->getFromDB((int) $row['items_id_peripheral'])
                ? sprintf(__('%1$s « %2$s »', 'printgestion'), $item::getTypeName(1), (string) ($item->fields['name'] ?? ''))
                : __('un appareil qui n\'existe plus', 'printgestion');
        }
        if ($connected !== []) {
            $blockers[] = sprintf(__('Appareils branchés sur ce PC (%1$s) : le transfert les emporterait ou couperait le lien. Débranchez-les dans l\'onglet « Connexions » du PC, %2$s', 'printgestion'), implode(', ', $connected), $redo);
        }

        // Ce que le transfert passe en revue : le PC, ses composants, et les modèles de composants qu'on ne voit pas
        // depuis la cible (déplacés, repris ou recopiés par le cœur).
        $scope      = [Computer::class => [$cid]];
        $components = 0;
        $models     = 0;
        $ancestors  = self::ancestors($target);
        foreach (Item_Devices::getItemAffinities(Computer::class) as $itemdevicetype) {
            if (!is_string($itemdevicetype) || !is_a($itemdevicetype, Item_Devices::class, true)) {
                continue;
            }
            $devicetype  = $itemdevicetype::getDeviceType();
            $devicetable = getTableForItemType($devicetype);
            $fk          = getForeignKeyFieldForTable($devicetable);
            $rows        = [];
            $model_ids   = [];
            foreach ($DB->request(['SELECT' => ['id', $fk], 'FROM' => $itemdevicetype::getTable(), 'WHERE' => $of_pc]) as $row) {
                $rows[] = (int) $row['id'];
                if ((int) $row[$fk] > 0) {
                    $model_ids[(int) $row[$fk]] = true;
                }
            }
            if ($rows === []) {
                continue;
            }
            $components            += count($rows);
            $scope[$itemdevicetype] = $rows;
            if ($model_ids !== []) {
                foreach ($DB->request(['SELECT' => ['id', 'entities_id', 'is_recursive'], 'FROM' => $devicetable, 'WHERE' => ['id' => array_keys($model_ids)]]) as $model) {
                    if ((int) $model['is_recursive'] === 1 && in_array((int) $model['entities_id'], $ancestors, true)) {
                        continue;
                    }
                    $scope[$devicetype][] = (int) $model['id'];
                    $models++;
                }
            }
        }

        // Liens que le réglage retenu retirerait, ou que le réglage inverse emporterait dans la cible.
        $foreign      = [];
        $own          = [];
        $contracts    = 0;
        $documents    = 0;
        $certificates = 0;
        foreach ($scope as $itemtype => $ids) {
            $where   = ['itemtype' => $itemtype, 'items_id' => array_values(array_unique($ids))];
            $tickets = [];
            foreach ($DB->request(['SELECT' => ['tickets_id'], 'FROM' => Item_Ticket::getTable(), 'WHERE' => $where]) as $row) {
                $tickets[] = (int) $row['tickets_id'];
            }
            $mine = $itemtype === Computer::class && $tickets !== [] ? PluginPrintgestionAutoticket::getOwnTicketIds($tickets) : [];
            foreach ($tickets as $tickets_id) {
                if (isset($mine[$tickets_id])) {
                    $own[$tickets_id] = true;
                } else {
                    $foreign[$tickets_id] = true;
                }
            }
            $contracts    += countElementsInTable(Contract_Item::getTable(), $where);
            $documents    += countElementsInTable(Document_Item::getTable(), $where);
            $certificates += countElementsInTable(Certificate_Item::getTable(), $where);
        }
        if ($foreign !== []) {
            $ids        = array_keys($foreign);
            $blockers[] = sprintf(_n(
                'Le ticket n° %1$s est lié au PC sans venir de la sonde : le transfert le déplacerait dans la cible. Déliez-le du PC, %2$s',
                'Les tickets n° %1$s sont liés au PC sans venir de la sonde : le transfert les déplacerait dans la cible. Déliez-les du PC, %2$s',
                count($ids),
                'printgestion'
            ), implode(', ', array_slice($ids, 0, 10)) . (count($ids) > 10 ? '…' : ''), $redo);
        }
        if ($contracts > 0) {
            $blockers[] = sprintf(_n('%1$d contrat lié au PC ou à ses composants : le transfert le retirerait ou l\'emporterait. Déliez-le, %2$s', '%1$d contrats liés au PC ou à ses composants : le transfert les retirerait ou les emporterait. Déliez-les, %2$s', $contracts, 'printgestion'), $contracts, $redo);
        }
        if ($documents > 0) {
            $blockers[] = sprintf(_n('%1$d document lié au PC ou à ses composants : le transfert le retirerait ou l\'emporterait. Déliez-le, %2$s', '%1$d documents liés au PC ou à ses composants : le transfert les retirerait ou les emporterait. Déliez-les, %2$s', $documents, 'printgestion'), $documents, $redo);
        }
        if ($certificates > 0) {
            $blockers[] = sprintf(_n('%1$d certificat lié au PC ou à ses composants : le transfert le retirerait ou l\'emporterait. Déliez-le, %2$s', '%1$d certificats liés au PC ou à ses composants : le transfert les retirerait ou les emporterait. Déliez-les, %2$s', $certificates, 'printgestion'), $certificates, $redo);
        }
        // Logiciels et licences saisis à la main : bloquent. Venus de l'inventaire : chaque inventaire les remet (le
        // système d'exploitation est ajouté comme logiciel), ils ne font que passer.
        $installs = countElementsInTable(Item_SoftwareVersion::getTable(), $of_pc + ['is_dynamic' => 0]);
        $licenses = countElementsInTable(Item_SoftwareLicense::getTable(), $of_pc + ['is_dynamic' => 0]);
        if ($installs + $licenses > 0) {
            $manual = [];
            if ($installs > 0) {
                $manual[] = sprintf(_n('%d installation', '%d installations', $installs, 'printgestion'), $installs);
            }
            if ($licenses > 0) {
                $manual[] = sprintf(_n('%d licence', '%d licences', $licenses, 'printgestion'), $licenses);
            }
            $blockers[] = sprintf(__('Logiciels saisis à la main sur ce PC (%1$s) : le transfert les retirerait. Retirez-les de la fiche du PC, %2$s', 'printgestion'), implode(', ', $manual), $redo);
        }
        $dyn_links += countElementsInTable(Item_SoftwareVersion::getTable(), $of_pc + ['is_dynamic' => 1])
            + countElementsInTable(Item_SoftwareLicense::getTable(), $of_pc + ['is_dynamic' => 1]);

        // Ce qui reste attaché au PC, sans rien supprimer.
        $kept = [];
        if ($components > 0) {
            $kept[] = sprintf(_n('%d composant', '%d composants', $components, 'printgestion'), $components);
        }
        $disks = countElementsInTable(Item_Disk::getTable(), $of_pc);
        if ($disks > 0) {
            $kept[] = sprintf(_n('%d disque', '%d disques', $disks, 'printgestion'), $disks);
        }
        $ports = countElementsInTable(NetworkPort::getTable(), $of_pc);
        if ($ports > 0) {
            $kept[] = sprintf(_n('%d port réseau', '%d ports réseau', $ports, 'printgestion'), $ports);
        }
        if (countElementsInTable(Item_OperatingSystem::getTable(), $of_pc) > 0) {
            $kept[] = __('système d\'exploitation', 'printgestion');
        }
        if (countElementsInTable(Infocom::getTable(), $of_pc) > 0) {
            $kept[] = __('informations financières (fournisseur inchangé)', 'printgestion');
        }
        if (countElementsInTable(ReservationItem::getTable(), $of_pc) > 0) {
            $kept[] = __('réservations', 'printgestion');
        }
        $kept[] = __('historique', 'printgestion');
        $lines[] = sprintf(__('Restent attachés au PC : %s.', 'printgestion'), implode(', ', $kept));
        if ($models > 0) {
            $lines[] = sprintf(_n(
                '%d modèle de composant n\'est pas partagé avec la cible : déplacé, repris ou recopié dans la cible (règle du transfert natif, rien de supprimé).',
                '%d modèles de composants ne sont pas partagés avec la cible : déplacés, repris ou recopiés dans la cible (règle du transfert natif, rien de supprimé).',
                $models,
                'printgestion'
            ), $models);
        }
        if ($own !== []) {
            $lines[] = sprintf(_n('%d ticket automatique de la sonde suit le PC.', '%d tickets automatiques de la sonde suivent le PC.', count($own), 'printgestion'), count($own));
        }
        if ($dyn_links > 0) {
            $lines[] = sprintf(_n(
                '%d lien venu de l\'inventaire (logiciel ou appareil branché) : retiré par le transfert, remis par l\'inventaire suivant s\'il le remonte encore (un PC sonde ne remonte plus ses logiciels). Le logiciel ou l\'appareil reste où il est.',
                '%d liens venus de l\'inventaire (logiciels, appareils branchés) : retirés par le transfert, remis par l\'inventaire suivant pour ce qu\'il remonte encore (un PC sonde ne remonte plus ses logiciels). Les logiciels et appareils restent où ils sont.',
                $dyn_links,
                'printgestion'
            ), $dyn_links);
        }

        // Lieu : le transfert le cherche par son nom complet depuis la cible, et le recrée s'il ne le trouve pas.
        $locations_id = (int) ($computer->fields['locations_id'] ?? 0);
        $location     = new Location();
        if ($locations_id > 0 && $location->getFromDB($locations_id)) {
            $name  = (string) $location->fields['completename'];
            $input = ['entities_id' => $target, 'completename' => $name];
            $found = (int) (new Location())->findID($input);
            $lines[] = match (true) {
                $found === $locations_id => sprintf(__('Lieu « %s » : gardé (il se voit depuis la cible).', 'printgestion'), $name),
                $found > 0               => sprintf(__('Lieu « %s » : remplacé par le lieu du même nom de la cible.', 'printgestion'), $name),
                default                  => sprintf(__('Lieu « %s » : recréé dans la cible sous le même nom (règle du transfert natif).', 'printgestion'), $name),
            };
        }
        return ['lines' => $lines, 'blockers' => $blockers];
    }

    /**
     * Tous les jobs de GLPI Inventory avec leur tâche, cibles et acteurs lus. Une lecture pour tout l'aperçu : les
     * jobs d'une sonde ne se trouvent qu'en lisant leurs acteurs (JSON), sans LIKE.
     */
    private static function loadJobs(): array {
        global $DB;

        $jobs = [];
        foreach ($DB->request([
            'SELECT'     => ['j.id', 'j.plugin_glpiinventory_tasks_id', 'j.entities_id', 'j.method', 'j.targets', 'j.actors', 'j.restrict_to_task_entity',
                't.name AS task_name', 't.entities_id AS task_entities_id', 't.is_active'],
            'FROM'       => self::JOBS_TABLE . ' AS j',
            'INNER JOIN' => [self::TASKS_TABLE . ' AS t' => ['ON' => ['j' => 'plugin_glpiinventory_tasks_id', 't' => 'id']]],
            'ORDER'      => ['j.id'],
        ]) as $row) {
            $jobs[(int) $row['id']] = [
                'id'               => (int) $row['id'],
                'tasks_id'         => (int) $row['plugin_glpiinventory_tasks_id'],
                'entities_id'      => (int) $row['entities_id'],
                'method'           => (string) $row['method'],
                'targets'          => self::parseRefs((string) $row['targets']),
                'actors'           => self::parseRefs((string) $row['actors']),
                'restrict'         => (int) $row['restrict_to_task_entity'],
                'task_name'        => (string) $row['task_name'],
                'task_entities_id' => (int) $row['task_entities_id'],
                'is_active'        => (int) $row['is_active'],
            ];
        }
        return $jobs;
    }

    /**
     * Tâches qui suivent le geste : tous leurs jobs ne servent qu'à ses sondes, et elles sont dans l'entité de départ
     * d'une sonde qui y est actrice, ou déjà dans la cible.
     *
     * @param array $by_task tasks_id => jobs (loadJobs)
     * @param array $group   sondes du geste (agents_id => entité de départ)
     * @return array<int, true>
     */
    private static function followingTasks(array $by_task, array $group, int $target): array {
        $following = [];
        foreach ($by_task as $tasks_id => $list) {
            $entities = [$target];
            foreach ($list as $job) {
                if (!self::isOwnActors($job['actors'], array_keys($group))) {
                    continue 2;
                }
                foreach ($job['actors'] as [, $id]) {
                    $entities[] = $group[$id];
                }
            }
            if (in_array($list[0]['task_entities_id'], $entities, true)) {
                $following[$tasks_id] = true;
            }
        }
        return $following;
    }

    /**
     * Tâche qui vise cette plage sans suivre la sonde ni ses compagnes (pas dans les tâches déplacées, ou l'un de ses
     * jobs a d'autres acteurs) : son numéro, 0 s'il n'y en a pas.
     *
     * @param int[] $group  sondes du geste
     * @param array $moving tâches déplacées avec elles (tasks_id => …)
     */
    private static function rangeConflict(array $jobs, int $range_id, array $group, array $moving): int {
        $own = [];
        foreach ($jobs as $job) {
            $own[$job['tasks_id']] = ($own[$job['tasks_id']] ?? true) && self::isOwnActors($job['actors'], $group);
        }
        foreach ($jobs as $job) {
            if (self::hasRef($job['targets'], PluginPrintgestionCollectsetup::RANGE_TYPE, $range_id)
                && (!isset($moving[$job['tasks_id']]) || !$own[$job['tasks_id']])) {
                return $job['tasks_id'];
            }
        }
        return 0;
    }

    /** Plages et tâches de GLPI Inventory de la sonde (étapes 3 et 4). */
    private static function planInventory(array &$plan): void {
        global $DB;

        $ranges_step = &$plan['steps'][self::STEP_RANGES];
        $tasks_step  = &$plan['steps'][self::STEP_TASKS];
        if (!self::inventoryPresent()) {
            $ranges_step['lines'][] = __('GLPI Inventory absent ou inactif : aucune plage à déplacer.', 'printgestion');
            $tasks_step['lines'][]  = __('GLPI Inventory absent ou inactif : aucune tâche à déplacer.', 'printgestion');
            unset($ranges_step, $tasks_step);
            return;
        }
        $agents_id = $plan['agents_id'];
        $source    = $plan['source'];
        $target    = $plan['target'];
        $group     = [$agents_id => $source] + $plan['companions'];

        // Plages et tâches citées par les raccordements de la sonde dans la source.
        $range_ids = [];
        $task_ids  = [];
        foreach ($DB->request([
            'SELECT' => ['ipranges', 'discovery_tasks', 'inventory_tasks', 'created_items'],
            'FROM'   => PluginPrintgestionRaccordement::getTable(),
            'WHERE'  => ['agents_id' => $agents_id, 'entities_id' => $source],
        ]) as $racc) {
            foreach (PluginPrintgestionCollectsetup::getIds((string) $racc['ipranges']) as $id) {
                $range_ids[$id] = true;
            }
            foreach (array_merge(PluginPrintgestionCollectsetup::getIds((string) $racc['discovery_tasks']), PluginPrintgestionCollectsetup::getIds((string) $racc['inventory_tasks'])) as $id) {
                $task_ids[$id] = true;
            }
            $created = importArrayFromDB((string) ($racc['created_items'] ?? ''));
            if (is_array($created)) {
                foreach ((array) ($created[PluginPrintgestionCollectsetup::RANGE_TYPE] ?? []) as $id) {
                    if ((int) $id > 0) {
                        $range_ids[(int) $id] = true;
                    }
                }
                foreach ((array) ($created['PluginGlpiinventoryTask'] ?? []) as $id) {
                    if ((int) $id > 0) {
                        $task_ids[(int) $id] = true;
                    }
                }
            }
        }

        // Tâches où la sonde est actrice ; à elle seule si chacun de leurs jobs n'a qu'elle pour acteur.
        $jobs    = self::loadJobs();
        $by_task = [];
        foreach ($jobs as $job) {
            $by_task[$job['tasks_id']][] = $job;
            if (self::hasRef($job['actors'], Agent::class, $agents_id)) {
                $task_ids[$job['tasks_id']] = true;
            }
        }
        $plan['following'] = self::followingTasks($by_task, $group, $target);
        $shared_tasks      = 0;
        ksort($task_ids);
        foreach (array_keys($task_ids) as $tasks_id) {
            $list = $by_task[$tasks_id] ?? [];
            if ($list === []) {
                continue;
            }
            $own = true;
            foreach ($list as $job) {
                $own = $own && self::isOwnActors($job['actors'], array_keys($group));
            }
            $first  = $list[0];
            $entity = $first['task_entities_id'];
            if (!$own) {
                $shared_tasks++;
                continue;
            }
            if ($entity !== $source && $entity !== $target) {
                if (isset($plan['following'][$tasks_id])) {
                    continue; // tâche commune, dans l'entité de départ d'une compagne : elle part avec celle-là
                }
                // Ni ses plages : la tâche restée ailleurs les vise toujours.
                $plan['warnings'][] = ['warning', sprintf(__('Tâche de collecte n° %d de la sonde dans une autre entité : laissée telle quelle.', 'printgestion'), $tasks_id)];
                continue;
            }
            foreach ($list as $job) {
                foreach ($job['targets'] as [$type, $id]) {
                    if ($type === PluginPrintgestionCollectsetup::RANGE_TYPE && $id > 0) {
                        $range_ids[$id] = true;
                    }
                }
            }
            $name     = $first['task_name'];
            $new_name = self::renameForTarget($name, $plan['source_name'], $plan['target_name']);
            $jobs_off = array_filter($list, static fn(array $job): bool => $job['entities_id'] !== $target);
            $todo     = $entity !== $target || $jobs_off !== [] || $new_name !== $name;
            $plan['tasks'][$tasks_id] = [
                'name'        => $name,
                'new_name'    => $new_name,
                'entities_id' => $entity,
                'is_active'   => $first['is_active'],
                'methods'     => array_values(array_unique(array_column($list, 'method'))),
                'jobs'        => array_combine(array_column($list, 'id'), array_column($list, 'restrict')),
                'todo'        => $todo,
            ];
            if (!$todo) {
                $tasks_step['lines'][] = self::line(sprintf(__('%s : déjà dans la cible', 'printgestion'), self::shortObject($name, $plan['target_name'])), $name);
                continue;
            }
            $tasks_step['todo']    = true;
            $tasks_step['lines'][] = self::line(
                sprintf(_n('%1$s (%2$d job, %3$s)', '%1$s (%2$d jobs, %3$s)', count($list), 'printgestion'), self::shortObject($name, $plan['source_name']), count($list),
                    $first['is_active'] ? __('active', 'printgestion') : __('inactive', 'printgestion'))
                    . ($entity === $target && $jobs_off === [] ? ' : ' . __('déjà dans la cible, à renommer', 'printgestion') : ''),
                self::renamedNote($name, $new_name)
            );
        }
        if ($shared_tasks > 0) {
            $plan['warnings'][] = ['warning', sprintf(_n(
                '%d tâche de collecte sert aussi à d\'autres agents : laissée telle quelle.',
                '%d tâches de collecte servent aussi à d\'autres agents : laissées telles quelles.',
                $shared_tasks,
                'printgestion'
            ), $shared_tasks)];
        }
        if ($plan['tasks'] === []) {
            $tasks_step['lines'][] = __('Aucune tâche de collecte propre à la sonde.', 'printgestion');
        }

        // Plages : entité et nom, refusées si une autre sonde s'en sert ou si la cible a déjà les mêmes adresses.
        ksort($range_ids);
        $rows = [];
        if ($range_ids !== []) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'entities_id', 'ip_start', 'ip_end'],
                'FROM'   => self::RANGES_TABLE,
                'WHERE'  => ['id' => array_keys($range_ids)],
            ]) as $row) {
                $rows[(int) $row['id']] = $row;
            }
        }
        foreach (array_keys($range_ids) as $range_id) {
            $row = $rows[$range_id] ?? null;
            if ($row === null) {
                $plan['warnings'][] = ['info', sprintf(__('Plage n° %d citée par la sonde mais absente de GLPI Inventory : rien à déplacer.', 'printgestion'), $range_id)];
                continue;
            }
            $entity   = (int) $row['entities_id'];
            $name     = (string) $row['name'];
            $ips      = self::ipsText($row);
            if ($entity !== $source && $entity !== $target) {
                $plan['warnings'][] = ['warning', sprintf(__('Plage n° %d de la sonde dans une autre entité : laissée telle quelle.', 'printgestion'), $range_id)];
                continue;
            }
            $new_name = self::renameForTarget($name, $plan['source_name'], $plan['target_name']);
            $todo     = $entity !== $target || $new_name !== $name;
            $plan['ranges'][$range_id] = ['name' => $name, 'new_name' => $new_name, 'ips' => $ips, 'entities_id' => $entity, 'todo' => $todo];
            if (!$todo) {
                $ranges_step['lines'][] = self::line(sprintf(__('%s : déjà dans la cible', 'printgestion'), $ips), $name);
                continue;
            }
            $ranges_step['todo'] = true;
            $conflict = self::rangeConflict($jobs, $range_id, array_keys($group), $plan['following']);
            if ($conflict > 0) {
                $ranges_step['blockers'][] = sprintf(__('La plage « %1$s » sert aussi à une tâche qui ne suit pas la sonde (n° %2$d : autres agents, ou autre entité) : la déplacer changerait ce que cette tâche relève.', 'printgestion'), $name, $conflict);
            }
            if ($entity !== $target) {
                $dup = $DB->request([
                    'SELECT' => ['id', 'name'],
                    'FROM'   => self::RANGES_TABLE,
                    'WHERE'  => ['entities_id' => $target, 'ip_start' => $row['ip_start'], 'ip_end' => $row['ip_end'], 'NOT' => ['id' => array_keys($range_ids)]],
                    'LIMIT'  => 1,
                ])->current();
                if (is_array($dup)) {
                    $ranges_step['blockers'][] = sprintf(__('La cible a déjà une plage pour les mêmes adresses (« %1$s », n° %2$d) : supprimez l\'une des deux, puis revenez.', 'printgestion'), (string) $dup['name'], (int) $dup['id']);
                }
            }
            $ranges_step['lines'][] = self::line($ips . ($entity === $target ? ' : ' . __('déjà dans la cible, à renommer', 'printgestion') : ''), self::renamedNote($name, $new_name));
        }
        if ($plan['ranges'] === []) {
            $ranges_step['lines'][] = __('Aucune plage IP de la sonde.', 'printgestion');
        }
        unset($ranges_step, $tasks_step);
    }

    /** Tables du plugin qui suivent la sonde (étape 5). */
    private static function dataTables(): array {
        return [
            'keys'     => PluginPrintgestionProbekey::getTable(),
            'events'   => PluginPrintgestionProbeevent::TABLE,
            'commands' => PluginPrintgestionProbecommand::TABLE,
            'alerts'   => PluginPrintgestionAgentalert::getTable(),
            'tickets'  => PluginPrintgestionAutoticket::TABLE,
            'view'     => PluginPrintgestionAgentview::getTable(),
        ];
    }

    /**
     * Lignes d'une table du plugin qui appartiennent à la sonde : par agent, ou par clé de sonde quand l'erreur ou la
     * commande est arrivée avant que l'agent soit connu. Les alertes d'imprimante, elles, suivent l'imprimante.
     */
    private static function dataWhere(string $what, int $agents_id, array $keys): ?array {
        $keys     = array_values(array_unique(array_map('intval', $keys)));
        $by_owner = $keys === [] ? ['agents_id' => $agents_id] : ['OR' => [['agents_id' => $agents_id], ['probekeys_id' => $keys]]];
        $probe    = ['agents_id' => $agents_id, 'type' => ['agent_silent', 'probe_error']];
        return match ($what) {
            'keys'               => $keys === [] ? null : ['id' => $keys],
            'events', 'commands' => $by_owner,
            'alerts'             => $keys === [] ? $probe : ['OR' => [$probe, ['agents_id' => 0, 'type' => 'probe_error', 'printers_id' => $keys]]],
            'tickets'            => ['subject' => array_merge(['probe:' . $agents_id], array_map(static fn(int $id): string => 'probekey:' . $id, $keys))],
            'view'               => ['agents_id' => $agents_id],
            default              => null,
        };
    }

    /** Nombre de lignes de la sonde pas encore dans la cible, par table (tables absentes : 0). */
    private static function countDataOff(int $agents_id, array $keys, int $target): array {
        global $DB;

        $counts = [];
        foreach (self::dataTables() as $what => $table) {
            $where           = self::dataWhere($what, $agents_id, $keys);
            $counts[$what]   = $where !== null && $DB->tableExists($table)
                ? countElementsInTable($table, $where + ['NOT' => ['entities_id' => $target]])
                : 0;
        }
        return $counts;
    }

    /** Clés de sonde : celles de l'agent, et celles du même PC encore sans agent dans la source. */
    private static function findKeys(int $agents_id, int $source, array $names): array {
        global $DB;

        $table = PluginPrintgestionProbekey::getTable();
        $keys  = [];
        if (!$DB->tableExists($table)) {
            return [];
        }
        $wanted = array_filter(array_map([PluginPrintgestionProbekey::class, 'normalizeComputer'], $names));
        foreach ($DB->request(['SELECT' => ['id', 'agents_id', 'entities_id', 'computer'], 'FROM' => $table, 'WHERE' => ['OR' => [['agents_id' => $agents_id], ['agents_id' => 0, 'entities_id' => $source]]]]) as $row) {
            if ((int) $row['agents_id'] === $agents_id || in_array(PluginPrintgestionProbekey::normalizeComputer((string) $row['computer']), $wanted, true)) {
                $keys[(int) $row['id']] = (string) $row['computer'];
            }
        }
        ksort($keys);
        return $keys;
    }

    private static function planData(array &$plan): void {
        global $DB;

        $step      = &$plan['steps'][self::STEP_DATA];
        $agents_id = $plan['agents_id'];
        $source    = $plan['source'];
        $target    = $plan['target'];

        // Raccordements de la sonde : ceux de la source partent (adresses et journal suivent par leur numéro).
        $active        = [PluginPrintgestionRaccordement::STATUS_OPEN, PluginPrintgestionRaccordement::STATUS_CONFIGURED, PluginPrintgestionRaccordement::STATUS_TRIGGERED];
        $moving_active = false;
        $target_active = [];
        $elsewhere     = 0;
        foreach ($DB->request(['SELECT' => ['id', 'entities_id', 'status'], 'FROM' => PluginPrintgestionRaccordement::getTable(), 'WHERE' => ['agents_id' => $agents_id], 'ORDER' => ['id']]) as $row) {
            $entity = (int) $row['entities_id'];
            if ($entity === $source && $source !== $target) {
                $plan['raccordements'][(int) $row['id']] = (string) $row['status'];
                $moving_active = $moving_active || in_array((string) $row['status'], $active, true);
            } elseif ($entity === $target) {
                if (in_array((string) $row['status'], $active, true)) {
                    $target_active[] = (int) $row['id'];
                }
            } else {
                $elsewhere++;
            }
        }
        if ($moving_active && $target_active !== []) {
            $step['blockers'][] = sprintf(__('La cible a déjà un raccordement en cours avec cette sonde (n° %s) : abandonnez l\'un des deux, puis revenez.', 'printgestion'), implode(', ', $target_active));
        }
        if ($elsewhere > 0) {
            $plan['warnings'][] = ['info', sprintf(_n('%d autre raccordement de cette sonde, dans une autre entité : laissé tel quel.', '%d autres raccordements de cette sonde, dans d\'autres entités : laissés tels quels.', $elsewhere, 'printgestion'), $elsewhere)];
        }
        if ($plan['raccordements'] !== []) {
            $step['todo']    = true;
            $step['lines'][] = sprintf(_n(
                'Raccordement n° %1$s → « %2$s », avec ses adresses et son journal.',
                'Raccordements n° %1$s → « %2$s », avec leurs adresses et leur journal.',
                count($plan['raccordements']),
                'printgestion'
            ), implode(', ', array_keys($plan['raccordements'])), $plan['target_name']);
        }

        // Clés de sonde et noms du PC (comptes rendus d'installation, clés encore sans agent).
        $names = array_filter([$plan['computer_name']]);
        foreach (self::findKeys($agents_id, $source, $names) as $keys_id => $computer) {
            $plan['keys'][] = $keys_id;
            $names[]        = $computer;
        }
        $plan['pc_names'] = array_values(array_unique(array_filter(array_map('trim', $names))));
        $off              = self::countDataOff($agents_id, $plan['keys'], $target);
        $reports          = self::countReports($source, $plan['pc_names']);
        $labels           = [
            'keys'     => __('clé de sonde (script du PC)', 'printgestion'),
            'events'   => __('erreurs de la sonde', 'printgestion'),
            'commands' => __('commandes à distance', 'printgestion'),
            'alerts'   => __('alertes de la sonde', 'printgestion'),
            'tickets'  => __('tickets automatiques', 'printgestion'),
            'view'     => __('ligne de la vue des sondes', 'printgestion'),
        ];
        $parts = [];
        foreach ($labels as $what => $label) {
            if ($off[$what] > 0) {
                $parts[] = $label . ' : ' . $off[$what];
            }
        }
        if ($reports > 0) {
            $parts[] = __('comptes rendus d\'installation', 'printgestion') . ' : ' . $reports;
        }
        if ($parts !== []) {
            $step['todo']    = true;
            $step['lines'][] = sprintf(__('Rangés dans « %1$s » : %2$s.', 'printgestion'), $plan['target_name'], implode(' ; ', $parts));
        }
        if (!$step['todo']) {
            $step['lines'][] = __('Rien à déplacer : tout est déjà dans la cible.', 'printgestion');
        }
        unset($step);
    }

    /**
     * Cibles directes (« Relever quand même ») que les plages de la sonde relèveront d'elles-mêmes une fois dans la
     * cible : retirées à l'étape 4, avec le journal de « Relever quand même ».
     */
    private static function planTargets(array &$plan): void {
        $useless = self::uselessTargets(array_keys($plan['raccordements']), $plan['tasks'], $plan['target']);
        if ($useless === []) {
            return;
        }
        $step  = &$plan['steps'][self::STEP_TASKS];
        $names = self::shortList(array_column($useless, 'name'));
        if (PluginPrintgestionDirecttarget::canEdit()) {
            $step['todo']    = true;
            $step['lines'][] = sprintf(_n(
                'Retirer %1$d cible de « Relever quand même » devenue inutile (relevée par les plages depuis la cible) : %2$s.',
                'Retirer %1$d cibles de « Relever quand même » devenues inutiles (relevées par les plages depuis la cible) : %2$s.',
                count($useless),
                'printgestion'
            ), count($useless), $names);
        } else {
            $step['lines'][] = sprintf(_n(
                '%1$d cible de « Relever quand même » deviendra inutile (%2$s) : gardée, il faut le droit de modifier les imprimantes pour la retirer.',
                '%1$d cibles de « Relever quand même » deviendront inutiles (%2$s) : gardées, il faut le droit de modifier les imprimantes pour les retirer.',
                count($useless),
                'printgestion'
            ), count($useless), $names);
        }
        unset($step);
    }

    /** Ligne de détail d'une étape : texte court, et le reste en bulle. Les autres lignes sont de simples textes. */
    private static function line(string $text, string $title): array {
        return ['text' => $text, 'title' => $title];
    }

    private static function lineText($line): string {
        return is_array($line) ? (string) ($line['text'] ?? '') : (string) $line;
    }

    /** Nom d'une plage ou d'une tâche du plugin, sans ce que la page dit déjà : « Print Gestion » et l'entité. */
    private static function shortObject(string $name, string $entity): string {
        $prefix = PluginPrintgestionCollectsetup::NAME_PREFIX;
        return str_starts_with($name, $prefix) ? str_replace($entity . ' · ', '', substr($name, strlen($prefix))) : $name;
    }

    /** Adresses d'une plage : « 10.0.0.1 – 10.0.0.5 », ou l'adresse seule quand il n'y en a qu'une. */
    private static function ipsText(array $range): string {
        return implode(' – ', array_unique([trim((string) $range['ip_start']), trim((string) $range['ip_end'])]));
    }

    private static function renamedNote(string $name, string $new_name): string {
        return sprintf($new_name !== $name ? __('Nouveau nom : %s', 'printgestion') : __('Nom gardé : %s', 'printgestion'), $new_name);
    }

    /** Cinq noms au plus, puis « … ». */
    private static function shortList(array $names): string {
        $names = array_values(array_filter(array_map('strval', $names), 'strlen'));
        return implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ', …' : '');
    }

    /**
     * Cibles directes des jobs de la sonde qui partent avec elle et que ses plages relèveront depuis la cible :
     * imprimante vue par le raccordement (donc dans ses plages), ni à la corbeille ni supprimée, dans la cible ou une
     * de ses entités mères (règle de GLPI Inventory, PluginPrintgestionEntityscope::inventoryReaches).
     *
     * @param int[] $raccordements_ids raccordements de la sonde qui partent
     * @param array $tasks             tâches qui partent (tasks_id => …)
     * @return array<int, array{name: string, raccordements_id: int}> printers_id => nom, raccordement
     */
    private static function uselessTargets(array $raccordements_ids, array $tasks, int $target): array {
        global $DB;

        if ($raccordements_ids === [] || $tasks === [] || $target < 0 || !PluginPrintgestionCollectsetup::isAvailable()) {
            return [];
        }
        $out = [];
        foreach (array_map('intval', $raccordements_ids) as $id) {
            $racc = new PluginPrintgestionRaccordement();
            if (!$racc->getFromDB($id)) {
                continue;
            }
            $targeted = [];
            foreach (PluginPrintgestionDirecttarget::getOwnJobs($racc) as $job) {
                if (isset($tasks[$job['tasks_id']])) {
                    foreach ($job['printer_ids'] as $printers_id) {
                        $targeted[(int) $printers_id] = true;
                    }
                }
            }
            if ($targeted === []) {
                continue;
            }
            $seen = [];
            foreach ($DB->request([
                'SELECT'   => ['items_id'],
                'DISTINCT' => true,
                'FROM'     => PluginPrintgestionRaccordement::IPS_TABLE,
                'WHERE'    => ['plugin_printgestion_raccordements_id' => $id, 'itemtype' => Printer::class, 'items_id' => array_keys($targeted)],
            ]) as $row) {
                $seen[] = (int) $row['items_id'];
            }
            if ($seen === []) {
                continue;
            }
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'entities_id'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => $seen, 'is_deleted' => 0, 'is_template' => 0],
                'ORDER'  => ['name'],
            ]) as $row) {
                if (PluginPrintgestionEntityscope::inventoryReaches($target, (int) $row['entities_id'])) {
                    $out[(int) $row['id']] ??= ['name' => (string) $row['name'], 'raccordements_id' => $id];
                }
            }
        }
        return $out;
    }

    /**
     * Étape 4, après les tâches : retire les cibles directes devenues inutiles (Directtarget::remove : job, relevés
     * préparés annulés, journal du raccordement, historique de l'imprimante et de la sonde, printgestion.log). Une
     * cible qui ne part pas (droit manquant, refus) est dite et gardée, sans arrêter l'étape : elle ne fait que doubler
     * le relevé de l'imprimante.
     *
     * @return int cibles retirées
     */
    private static function removeUselessTargets(array $state, array &$lines): int {
        $useless = self::uselessTargets(array_map('intval', $state['raccordements'] ?? []), $state['tasks'] ?? [], (int) $state['target']);
        if ($useless === []) {
            return 0;
        }
        if (!PluginPrintgestionDirecttarget::canEdit()) {
            $lines[] = sprintf(_n(
                '%1$d cible de « Relever quand même » devenue inutile, gardée (droit de modifier les imprimantes manquant) : %2$s.',
                '%1$d cibles de « Relever quand même » devenues inutiles, gardées (droit de modifier les imprimantes manquant) : %2$s.',
                count($useless),
                'printgestion'
            ), count($useless), self::shortList(array_column($useless, 'name')));
            return 0;
        }
        $removed = [];
        $kept    = [];
        foreach ($useless as $printers_id => $target) {
            $racc = new PluginPrintgestionRaccordement();
            $name = $target['name'] !== '' ? $target['name'] : sprintf(__('imprimante n° %d', 'printgestion'), $printers_id);
            if ($racc->getFromDB($target['raccordements_id']) && PluginPrintgestionDirecttarget::remove($racc, $printers_id)['ok']) {
                $removed[$printers_id] = $name;
            } else {
                $kept[$printers_id] = $name;
            }
        }
        if ($removed !== []) {
            $lines[] = sprintf(_n(
                'Cible de « Relever quand même » retirée, devenue inutile (relevée par les plages) : %s.',
                'Cibles de « Relever quand même » retirées, devenues inutiles (relevées par les plages) : %s.',
                count($removed),
                'printgestion'
            ), self::shortList(array_values($removed)));
            PluginPrintgestionLogger::info('probemove', sprintf('Sonde %1$s (agent %2$d) : %3$d cible(s) directe(s) devenue(s) inutile(s) retirée(s) (imprimantes %4$s).',
                (string) $state['agent_name'], (int) $state['agents_id'], count($removed), implode(', ', array_keys($removed))));
        }
        if ($kept !== []) {
            PluginPrintgestionLogger::warning('probemove', sprintf('Sonde %1$s (agent %2$d) : cible(s) directe(s) devenue(s) inutile(s) gardée(s), retrait refusé (imprimantes %3$s).',
                (string) $state['agent_name'], (int) $state['agents_id'], implode(', ', array_keys($kept))));
            $lines[] = sprintf(__('Cibles gardées (retrait refusé, détail dans printgestion.log) : %s.', 'printgestion'), self::shortList(array_values($kept)));
        }
        return count($removed);
    }

    private static function planRelaunch(array &$plan): void {
        $step         = &$plan['steps'][self::STEP_RELAUNCH];
        $step['todo'] = true;
        $launched     = array_keys(array_filter($plan['raccordements'], static fn(string $s): bool => in_array($s, [PluginPrintgestionRaccordement::STATUS_TRIGGERED, PluginPrintgestionRaccordement::STATUS_CLOSED], true)));
        $configured   = array_keys(array_filter($plan['raccordements'], static fn(string $s): bool => $s === PluginPrintgestionRaccordement::STATUS_CONFIGURED));
        $inventory    = array_filter($plan['tasks'], static fn(array $t): bool => in_array('networkinventory', $t['methods'], true) && (int) $t['is_active'] === 1);
        if ($inventory !== []) {
            $step['lines'][] = sprintf(_n('Relevé des niveaux relancé : %d tâche d\'inventaire réseau.', 'Relevé des niveaux relancé : %d tâches d\'inventaire réseau.', count($inventory), 'printgestion'), count($inventory));
        }
        if ($launched !== []) {
            $step['lines'][] = sprintf(_n('Raccordement n° %s : adresses revérifiées depuis la cible.', 'Raccordements n° %s : adresses revérifiées depuis la cible.', count($launched), 'printgestion'), implode(', ', $launched));
        }
        if ($configured !== []) {
            $step['lines'][] = sprintf(_n('Raccordement n° %s pas encore lancé : à lancer ensuite dans l\'assistant.', 'Raccordements n° %s pas encore lancés : à lancer ensuite dans l\'assistant.', count($configured), 'printgestion'), implode(', ', $configured));
        }
        $step['lines'][] = __('Couverture et vue des sondes recalculées.', 'printgestion');
        $key = PluginPrintgestionProbekey::getForAgent($plan['agents_id']);
        if ($key === null) {
            $step['lines'][] = __('Pas de script de sonde sur ce PC : la sonde prendra ses relevés à son prochain contact avec GLPI.', 'printgestion');
        } elseif (self::findPendingCommand($plan['agents_id']) > 0) {
            $step['lines'][] = __('Un « Inventaire immédiat » est déjà en attente pour cette sonde.', 'printgestion');
        } elseif (isset($plan['tag']['new']) && $plan['tag']['value'] !== '' && strcasecmp($plan['tag']['value'], $plan['tag']['new']) !== 0
            && (int) ($key['sonde_version'] ?? 0) >= PluginPrintgestionTagrename::SCRIPT_MIN) {
            // Comme l'étape elle-même (takesTagNext()).
            $step['lines'][] = __('Pas d\'« Inventaire immédiat » : la sonde contacte GLPI d\'elle-même en prenant son nouveau TAG.', 'printgestion');
        } else {
            $step['lines'][] = __('Demander un « Inventaire immédiat » à la sonde : le script le passe à son prochain passage (trente minutes au plus).', 'printgestion');
        }
        // Pas d'appel réseau vers le PC pendant l'étape (voir stepRelaunch).
        $step['lines'][] = __('Pas de réveil de l\'agent par le réseau (souvent refusé, sans conséquence) : le relevé part à son prochain contact.', 'printgestion');
        unset($step);
    }

    /** Avertissements : ce qui ne bloque pas, mais doit être su avant de lancer. */
    private static function planWarnings(array &$plan): void {
        global $DB;

        $source = $plan['source'];
        $target = $plan['target'];

        // Fréquences : réglages d'entité, jamais copiés.
        $fs = PluginPrintgestionCollectfrequency::getForEntity($source);
        $ft = PluginPrintgestionCollectfrequency::getForEntity($target);
        if ($fs['frequency'] !== $ft['frequency'] || (int) $fs['modifier'] !== (int) $ft['modifier']) {
            $plan['warnings'][] = ['info', sprintf(
                __('Relevé des niveaux : %1$s dans « %2$s », %3$s dans « %4$s ». Réglage de l\'entité, non copié : la sonde prendra celui de la cible.', 'printgestion'),
                PluginPrintgestionCollectfrequency::getLabel($fs['frequency'], (int) $fs['modifier']),
                $plan['source_name'],
                PluginPrintgestionCollectfrequency::getLabel($ft['frequency'], (int) $ft['modifier']),
                $plan['target_name']
            )];
        }
        $es = PluginPrintgestionCollectfrequency::getErrorHoursForEntity($source);
        $et = PluginPrintgestionCollectfrequency::getErrorHoursForEntity($target);
        if ($es !== $et) {
            $plan['warnings'][] = ['info', sprintf(
                __('Relevé des erreurs : %1$s dans « %2$s », %3$s dans « %4$s ». Réglage de l\'entité, non copié.', 'printgestion'),
                PluginPrintgestionCollectfrequency::getErrorLabel($es),
                $plan['source_name'],
                PluginPrintgestionCollectfrequency::getErrorLabel($et),
                $plan['target_name']
            )];
        }

        // Fichiers d'installation encore valables (liens compris) : ils portent le TAG qu'ils avaient à leur création, et GLPI
        // les refuse à l'ouverture dès que leur entité ne l'a plus (PluginPrintgestionAgenttoken::isOutdated()).
        if ($plan['tag']['clear_source'] && $source > 0) {
            $count = PluginPrintgestionAgenttoken::countActive($source);
            if ($count > 0) {
                $plan['warnings'][] = ['warning', sprintf(_n(
                    '%1$d fichier ou lien d\'installation déjà donné pour « %2$s » sera refusé à l\'ouverture : refaites-en un depuis « %3$s ».',
                    '%1$d fichiers ou liens d\'installation déjà donnés pour « %2$s » seront refusés à l\'ouverture : refaites-en depuis « %3$s ».',
                    $count,
                    'printgestion'
                ), $count, $plan['source_name'], $plan['target_name'])];
            }
        }
        if ($plan['tag']['set_target'] && $plan['tag']['old_target'] !== '' && $target > 0) {
            $count = PluginPrintgestionAgenttoken::countActive($target);
            if ($count > 0) {
                $plan['warnings'][] = ['warning', sprintf(_n(
                    '%1$d fichier d\'installation téléchargé pour la cible porte son ancien TAG « %2$s » : à télécharger de nouveau.',
                    '%1$d fichiers d\'installation téléchargés pour la cible portent son ancien TAG « %2$s » : à télécharger de nouveau.',
                    $count,
                    'printgestion'
                ), $count, $plan['tag']['old_target'])];
            }
        }
        $changes = isset($plan['tag']['new']);
        if (!$changes && PluginPrintgestionAgentdeploy::getTagRuleStatus()['active'] === null) {
            $plan['warnings'][] = ['warning', __('Règle d\'affectation par TAG absente ou désactivée : le TAG ne rangera pas les prochains inventaires du PC (onglet « Déploiement Agent » de l\'entité).', 'printgestion')];
        }
        // Transfert automatique réglé sur la source : un arrêt entre les étapes 1 (TAG) et 2 (PC) laisserait le
        // prochain inventaire transférer le PC avec ce modèle-là, et ses propres options de suppression.
        if (($plan['tag']['set_target'] || $plan['tag_with'] !== '' || $changes) && $plan['computers_id'] > 0 && $plan['computer_entity'] !== $target) {
            $transfers_id = (int) Entity::getUsedConfig('transfers_strategy', $source, 'transfers_id', 0);
            if ($transfers_id > 0 && countElementsInTable(Transfer::getTable(), ['id' => $transfers_id]) > 0) {
                $plan['warnings'][] = ['warning', sprintf(
                    __('« %1$s » transfère d\'office les équipements inventoriés ailleurs (modèle « %2$s ») : si le déplacement s\'arrêtait entre les étapes 1 et 2, le prochain inventaire transférerait le PC avec ce modèle.', 'printgestion'),
                    $plan['source_name'],
                    (string) Dropdown::getDropdownName(Transfer::getTable(), $transfers_id)
                )];
            }
        }
        // Entité seule à TAG vide (chaîne vide, que l'écran de GLPI ne sait pas remettre à « aucun ») après le
        // déplacement : un équipement inventorié sans TAG pourrait y être rangé.
        $empty = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Entity::getTable(), 'WHERE' => ['tag' => '']]) as $row) {
            $empty[] = (int) $row['id'];
        }
        $lone = $plan['tag_with'] !== '' ? 0 // dit une fois, avec la sonde qui porte le TAG
            : self::loneEmptyTag($empty, $source, $target, (bool) $plan['tag']['clear_source'], (bool) $plan['tag']['set_target']);
        if ($lone > 0) {
            $plan['warnings'][] = ['warning', sprintf(
                __('« %s » serait la seule entité au TAG vide : un équipement inventorié sans TAG pourrait y être rangé. Donnez-lui un TAG (fiche de l\'entité).', 'printgestion'),
                self::visibleName($lone)
            )];
        }

        // Imprimantes relevées aujourd'hui que les plages ne couvriront plus depuis la cible (entité sœur ou fille).
        [$lost, $names] = self::lostPrinters($plan);
        if ($lost > 0) {
            $plan['warnings'][] = ['warning', sprintf(_n(
                '%1$d imprimante relevée aujourd\'hui par cette sonde ne le sera plus depuis la cible (%2$s) : après le déplacement, « Relever quand même » du raccordement la garde.',
                '%1$d imprimantes relevées aujourd\'hui par cette sonde ne le seront plus depuis la cible (%2$s) : après le déplacement, « Relever quand même » du raccordement les garde.',
                $lost,
                'printgestion'
            ), $lost, $names)];
        }

        if ($plan['raccordements'] === []) {
            return;
        }
        $old = PluginPrintgestionProbefilter::isSettingOn() ? 0 : self::countTrashedTwins(array_keys($plan['raccordements']));
        if ($old > 0) {
            $plan['warnings'][] = ['warning', sprintf(_n(
                '%d imprimante a aussi une ancienne fiche à la corbeille, avec le même numéro de série : l\'inventaire pourrait écrire sur l\'ancienne. Supprimez-la définitivement avant de déplacer.',
                '%d imprimantes ont aussi une ancienne fiche à la corbeille, avec le même numéro de série : l\'inventaire pourrait écrire sur l\'ancienne. Supprimez ces anciennes fiches définitivement avant de déplacer.',
                $old,
                'printgestion'
            ), $old)];
        }
        // Lieux et contrats choisis à l'étape 5 du raccordement dans l'ancienne entité, pas encore appliqués.
        $foreign = 0;
        foreach ($DB->request([
            'SELECT' => ['locations_id', 'contracts_id'],
            'FROM'   => PluginPrintgestionRaccordement::IPS_TABLE,
            'WHERE'  => [
                'plugin_printgestion_raccordements_id' => array_keys($plan['raccordements']),
                'date_applied'                         => null,
                'OR'                                   => [['locations_id' => ['>', 0]], ['contracts_id' => ['>', 0]]],
            ],
        ]) as $row) {
            if (((int) $row['locations_id'] > 0 && !self::seenFrom(Location::getTable(), (int) $row['locations_id'], $target))
                || ((int) $row['contracts_id'] > 0 && !self::seenFrom(Contract::getTable(), (int) $row['contracts_id'], $target))) {
                $foreign++;
            }
        }
        if ($foreign > 0) {
            $plan['warnings'][] = ['warning', sprintf(_n(
                '%1$d adresse du raccordement porte un lieu ou un contrat de « %2$s » : à revoir à l\'étape 5 du raccordement avant de l\'appliquer.',
                '%1$d adresses du raccordement portent un lieu ou un contrat de « %2$s » : à revoir à l\'étape 5 du raccordement avant de les appliquer.',
                $foreign,
                'printgestion'
            ), $foreign, $plan['source_name'])];
        }

        // Imprimantes « Dans une autre entité » : à portée de la sonde une fois dans la cible ? (dans le résumé de l'aperçu)
        $out = 0;
        foreach (self::wrongEntityPrinters(array_keys($plan['raccordements'])) as $printers_id => $entities_id) {
            if (PluginPrintgestionEntityscope::inventoryReaches($target, $entities_id)) {
                $plan['printers'][] = $printers_id;
            } else {
                $out++;
            }
        }
        if ($out > 0) {
            $plan['warnings'][] = ['warning', sprintf(_n('%d imprimante « Dans une autre entité » restera hors de portée (ni dans la cible, ni dans une entité parente).', '%d imprimantes « Dans une autre entité » resteront hors de portée (ni dans la cible, ni dans une entité parente).', $out, 'printgestion'), $out)];
        }
    }

    /**
     * Imprimantes de la couverture de la sonde que ses plages ne couvriront plus une fois dans la cible : à portée de la
     * source aujourd'hui (règle de GLPI Inventory), hors de portée de la cible, et pas cibles directes d'un job de la
     * sonde (celles-là restent relevées). Rien si un job d'inventaire de la sonde n'est pas restreint à son entité.
     *
     * @return array{0: int, 1: string} nombre, noms (cinq au plus)
     */
    private static function lostPrinters(array $plan): array {
        global $DB;

        $agents_id = (int) $plan['agents_id'];
        $covered   = array_map('intval', array_keys(PluginPrintgestionAgentalert::getCachedCoverage()[$agents_id] ?? []));
        if ($covered === [] || (int) $plan['target'] <= 0 || !self::inventoryPresent()) {
            return [0, ''];
        }
        $index = PluginPrintgestionEntityscope::getInventoryJobs();
        $own   = [];
        foreach ($index['by_agent'][$agents_id] ?? [] as $jobs_id) {
            $job = $index['jobs'][$jobs_id];
            if ($job['method'] === 'networkinventory' && $job['task_active']) {
                if (!$job['restrict']) {
                    return [0, ''];
                }
                $own[$jobs_id] = true;
            }
        }
        $count = 0;
        $names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'entities_id'],
            'FROM'   => Printer::getTable(),
            'WHERE'  => ['id' => $covered],
            'ORDER'  => ['name'],
        ]) as $row) {
            $entities_id = (int) $row['entities_id'];
            if (!PluginPrintgestionEntityscope::inventoryReaches((int) $plan['source'], $entities_id)
                || PluginPrintgestionEntityscope::inventoryReaches((int) $plan['target'], $entities_id)
                || array_intersect_key(array_flip($index['by_printer'][(int) $row['id']] ?? []), $own) !== []) {
                continue;
            }
            $count++;
            if (count($names) < 5) {
                $names[] = (string) $row['name'];
            }
        }
        return [$count, implode(', ', $names) . ($count > count($names) ? ', …' : '')];
    }

    /**
     * Imprimantes actives de raccordements dont une autre fiche, à la corbeille, porte le même numéro de série. Sans
     * l'ordre posé par plugin_printgestion_ruleImportAsset_getSqlRestriction() (filtre des découvertes coupé), GLPI
     * peut prendre celle de la corbeille.
     */
    private static function countTrashedTwins(array $raccordements_ids): int {
        global $DB;

        $serials = [];
        foreach ($DB->request([
            'SELECT'     => ['p.id', 'p.serial'],
            'DISTINCT'   => true,
            'FROM'       => PluginPrintgestionRaccordement::IPS_TABLE . ' AS i',
            'INNER JOIN' => [Printer::getTable() . ' AS p' => ['ON' => ['i' => 'items_id', 'p' => 'id']]],
            'WHERE'      => ['i.plugin_printgestion_raccordements_id' => $raccordements_ids, 'i.itemtype' => Printer::class, 'p.is_deleted' => 0],
        ]) as $row) {
            $serials[(int) $row['id']] = (string) $row['serial'];
        }
        $holders = PluginPrintgestionPrinterexclusion::getSerialHolders($serials);
        $count   = 0;
        foreach ($serials as $printers_id => $serial) {
            if (PluginPrintgestionPrinterexclusion::isGenericSerial($serial)) {
                continue;
            }
            $others = array_diff_key($holders[PluginPrintgestionPrinterexclusion::serialKey($serial)] ?? [], [$printers_id => true]);
            $count += in_array(true, $others, true) ? 1 : 0;
        }
        return $count;
    }

    /** Imprimantes « Dans une autre entité » de raccordements : printers_id => entité de l'imprimante. */
    private static function wrongEntityPrinters(array $raccordements_ids): array {
        global $DB;

        $printers = [];
        if ($raccordements_ids === []) {
            return $printers;
        }
        foreach ($DB->request([
            'SELECT' => ['items_id', 'items_entities_id'],
            'FROM'   => PluginPrintgestionRaccordement::IPS_TABLE,
            'WHERE'  => ['plugin_printgestion_raccordements_id' => $raccordements_ids, 'result' => 'wrong_entity', 'itemtype' => Printer::class],
        ]) as $row) {
            if ($row['items_entities_id'] !== null) {
                $printers[(int) $row['items_id']] = (int) $row['items_entities_id'];
            }
        }
        return $printers;
    }

    /**
     * Entité proposée pour une sonde : celle de toutes ses imprimantes « Dans une autre entité », si elle est accessible
     * et si la sonde n'y perd pas celles qu'elle relève déjà.
     */
    private static function proposedTargetFor(int $agents_id, int $source): int {
        global $DB;

        $ids = [];
        foreach ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => PluginPrintgestionRaccordement::getTable(),
            'WHERE'  => ['agents_id' => $agents_id, 'entities_id' => $source, 'NOT' => ['status' => PluginPrintgestionRaccordement::STATUS_ABANDONED]],
        ]) as $row) {
            $ids[] = (int) $row['id'];
        }
        $proposed = self::proposeTarget(array_count_values(self::wrongEntityPrinters($ids)), $source);
        return $proposed > 0 && Session::haveAccessToEntity($proposed)
            && PluginPrintgestionRaccordement::countLostByMove($agents_id, $proposed) === 0 ? $proposed : 0;
    }

    /** « Inventaire immédiat » encore en attente pour la sonde : son numéro, 0 s'il n'y en a pas. */
    private static function findPendingCommand(int $agents_id): int {
        global $DB;

        if (!$DB->tableExists(PluginPrintgestionProbecommand::TABLE)) {
            return 0;
        }
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => PluginPrintgestionProbecommand::TABLE,
            'WHERE'  => ['agents_id' => $agents_id, 'command' => 'agent_now', 'status' => [PluginPrintgestionProbecommand::STATUS_PENDING, PluginPrintgestionProbecommand::STATUS_SENT]],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        return is_array($row) ? (int) $row['id'] : 0;
    }

    // ── Comptes rendus d'installation (glpi_configs, liste partagée avec Agentreport) ──

    /** Clés « entité|PC » des comptes rendus de la sonde dans une entité. */
    private static function reportKeys(int $entities_id, array $names): array {
        $keys = [];
        foreach ($names as $name) {
            $keys[PluginPrintgestionAgentreport::key($entities_id, (string) $name)] = true;
        }
        return $keys;
    }

    private static function countReports(int $source, array $names): int {
        if ($names === []) {
            return 0;
        }
        $wanted = self::reportKeys($source, $names);
        $count  = 0;
        foreach (PluginPrintgestionAgenttoken::readList(PluginPrintgestionAgentreport::KEY)['list'] as $entry) {
            if (is_array($entry) && isset($wanted[PluginPrintgestionAgentreport::key((int) ($entry['entities_id'] ?? -1), (string) ($entry['pc'] ?? ''))])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Comptes rendus d'installation de la sonde rangés sous la cible (pari sur l'ancienne valeur, trois essais). Un
     * compte rendu du même PC déjà sous la cible : le plus récent est gardé.
     *
     * @return array ['ok' => bool, 'moved' => int]
     */
    private static function moveReports(int $source, int $target, array $names): array {
        if ($names === []) {
            return ['ok' => true, 'moved' => 0];
        }
        $wanted = self::reportKeys($source, $names);
        for ($try = 0; $try < 3; $try++) {
            $state = PluginPrintgestionAgenttoken::readList(PluginPrintgestionAgentreport::KEY);
            $moved = 0;
            $list  = [];
            foreach ($state['list'] as $entry) {
                if (is_array($entry) && isset($wanted[PluginPrintgestionAgentreport::key((int) ($entry['entities_id'] ?? -1), (string) ($entry['pc'] ?? ''))])) {
                    $entry['entities_id'] = $target;
                    $moved++;
                }
                $list[] = $entry;
            }
            if ($moved === 0) {
                return ['ok' => true, 'moved' => 0];
            }
            // Un seul compte rendu par entité et par PC : le plus récent.
            $kept = [];
            foreach ($list as $index => $entry) {
                if (!is_array($entry)) {
                    $kept['#' . $index] = $entry;
                    continue;
                }
                $key = PluginPrintgestionAgentreport::key((int) ($entry['entities_id'] ?? -1), (string) ($entry['pc'] ?? ''));
                if (!isset($kept[$key]) || (int) ($entry['at'] ?? 0) >= (int) ($kept[$key]['at'] ?? 0)) {
                    unset($kept[$key]);
                    $kept[$key] = $entry;
                }
            }
            if (PluginPrintgestionAgenttoken::writeList(PluginPrintgestionAgentreport::KEY, $state, array_values($kept))) {
                return ['ok' => true, 'moved' => $moved];
            }
        }
        return ['ok' => false, 'moved' => 0];
    }

    // ── État d'un déplacement (glpi_configs, une clé par agent) ───────────────

    /** État du dernier déplacement de la sonde, ou null. */
    public static function readState(int $agents_id): ?array {
        global $DB;

        if ($agents_id <= 0) {
            return null;
        }
        $row = $DB->request([
            'SELECT' => ['value'],
            'FROM'   => Config::getTable(),
            'WHERE'  => ['context' => self::CONTEXT, 'name' => self::STATE_PREFIX . $agents_id],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($row)) {
            return null;
        }
        $state = json_decode((string) $row['value'], true);
        return is_array($state) && (int) ($state['agents_id'] ?? 0) === $agents_id ? $state : null;
    }

    /**
     * Écrit l'état directement : Config::setConfigurationValues() copierait la valeur entière dans l'historique de
     * la configuration à chaque étape.
     */
    private static function writeState(array $state): void {
        global $DB;

        $name = self::STATE_PREFIX . (int) $state['agents_id'];
        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new RuntimeException('état du déplacement impossible à écrire');
        }
        $where = ['context' => self::CONTEXT, 'name' => $name];
        $ok    = countElementsInTable(Config::getTable(), $where) > 0
            ? $DB->update(Config::getTable(), ['value' => $json], $where)
            : $DB->insert(Config::getTable(), $where + ['value' => $json]);
        if (!$ok || self::readState((int) $state['agents_id']) === null) {
            throw new RuntimeException('état du déplacement non enregistré');
        }
    }

    /**
     * Un seul état par sonde : repartie plus loin, elle effacerait son départ de la première entité, qui ne dirait plus
     * que « TAG absent ». Ce départ est gardé à part, le plus récent de chaque entité, pour readStates().
     */
    private static function keepDeparture(int $agents_id): void {
        global $DB;

        $state = self::readState($agents_id);
        if ($state === null || empty($state['finished'])) {
            return;
        }
        $where = ['context' => self::CONTEXT, 'name' => self::LEFT_PREFIX . (int) $state['source']];
        $row   = $DB->request(['SELECT' => ['value'], 'FROM' => Config::getTable(), 'WHERE' => $where, 'LIMIT' => 1])->current();
        if (is_array($row) && (string) (json_decode((string) $row['value'], true)['finished'] ?? '') >= (string) $state['finished']) {
            return;
        }
        $json = (string) json_encode(array_intersect_key($state, array_flip(['agents_id', 'source', 'target', 'tag', 'finished'])), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!(is_array($row) ? $DB->update(Config::getTable(), ['value' => $json], $where) : $DB->insert(Config::getTable(), $where + ['value' => $json]))) {
            throw new RuntimeException('départ précédent de la sonde non gardé');
        }
    }

    /** États de tous les déplacements, terminés ou non (un par sonde), et départs gardés par keepDeparture(). */
    private static function readStates(): array {
        global $DB;

        $states = [];
        foreach ($DB->request([
            'SELECT' => ['value'],
            'FROM'   => Config::getTable(),
            'WHERE'  => ['context' => self::CONTEXT, 'name' => ['LIKE', self::STATE_PREFIX . '%']],
        ]) as $row) {
            $state = json_decode((string) $row['value'], true);
            if (is_array($state)) {
                $states[] = $state;
            }
        }
        return $states;
    }

    /**
     * Dernier déplacement terminé parti de cette entité, si la sonde n'y est pas revenue : l'entité a alors perdu son
     * TAG, et l'onglet « Déploiement Agent » dit où installer au lieu de « TAG vide ». Un déplacement arrêté en route
     * après avoir pris ce TAG passe avant : il reste à le reprendre. null sinon. À n'appeler que pour une entité sans TAG.
     *
     * @return ?array{agents_id: int, exists: bool, target: int, name: string, path: string, open: bool, tag: string, date: string, resume: string}
     *         date vide : déplacement arrêté en route ; resume : son suivi, où le reprendre ('' : terminé, ou pas le droit) ;
     *         exists faux : cible supprimée depuis ; name (nom court) et path (complet) vides aussi pour une cible hors
     *         des droits de l'utilisateur ; open : il peut l'ouvrir maintenant (dans son entité active)
     */
    public static function getDeparture(int $entities_id): ?array {
        global $DB;

        $states = self::readStates();
        $halted = self::pickHalted($states, $entities_id);
        $last   = $halted ?? self::pickDeparture($states, $entities_id);
        if ($last === null) {
            return null;
        }
        // Repartie plus loin depuis : l'entité où elle est maintenant, la seule d'où l'on peut installer.
        foreach ($halted === null ? $states : [] as $state) {
            if ((int) ($state['agents_id'] ?? 0) === (int) $last['agents_id'] && (string) ($state['finished'] ?? '') > (string) $last['finished']) {
                $last = ['target' => $state['target'], 'finished' => $state['finished']] + $last;
            }
        }
        $target = (int) $last['target'];
        $row    = $DB->request(['SELECT' => ['name', 'completename'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => $target], 'LIMIT' => 1])->current();
        $exists = is_array($row);
        $open   = $exists && Session::haveAccessToEntity($target);
        $seen   = $open || ($exists && self::inProfile($target));
        return [
            'agents_id' => (int) $last['agents_id'],
            'exists'    => $exists,
            'target'    => $target,
            'name'      => $seen ? (string) $row['name'] : '',
            'path'      => $seen ? (string) $row['completename'] : '',
            'open'      => $open,
            'tag'       => (string) (($last['tag']['from'] ?? '') ?: ($last['tag']['value'] ?? '')),
            'date'      => (string) ($last['finished'] ?? ''),
            'resume'    => $halted !== null && self::moveAccess((int) $last['agents_id'], 0) !== self::ACCESS_NO ? self::getFollowUpUrl((int) $last['agents_id']) : '',
        ];
    }

    /** Ce départ en une phrase, pour l'entité quittée : jamais le nom d'une entité hors des droits de l'utilisateur. */
    public static function describeDeparture(array $departure): string {
        $date = Html::convDate(substr((string) $departure['date'], 0, 10));
        return match (true) {
            $departure['date'] === '' => $departure['name'] !== ''
                ? sprintf(__('Le déplacement de la sonde de cette entité vers « %s » n\'est pas terminé.', 'printgestion'), $departure['name'])
                : __('Le déplacement de la sonde de cette entité n\'est pas terminé.', 'printgestion'),
            $departure['name'] !== '' => sprintf(__('La sonde de cette entité a été déplacée vers « %1$s » le %2$s.', 'printgestion'), $departure['name'], $date),
            $departure['exists']      => sprintf(__('La sonde de cette entité a été déplacée le %s vers une entité hors de vos droits.', 'printgestion'), $date),
            default                   => sprintf(__('La sonde de cette entité a été déplacée le %s vers une entité supprimée depuis.', 'printgestion'), $date),
        };
    }

    /**
     * Le TAG de cette entité est-il parti avec une sonde depuis cet instant (epoch), alors qu'elle en a un autre ($tag)
     * aujourd'hui ? Un fichier d'installation fait avant, qui ne dit pas lequel il porte (1.0.4), est alors refusé. Une
     * sonde mal rangée, partie sans le TAG de l'entité, ne change rien à ses fichiers.
     */
    public static function hasLeftSince(int $entities_id, int $since, string $tag): bool {
        foreach (self::readStates() as $state) {
            if ((int) ($state['source'] ?? -1) === $entities_id && !empty($state['tag']['clear_source']) && strcasecmp((string) $state['tag']['value'], $tag) !== 0
                && (int) strtotime((string) ($state['finished'] ?? '')) >= $since) {
                return true;
            }
        }
        return false;
    }

    /**
     * Le dernier déplacement terminé parti de cette entité, parmi des états : rien si une sonde y est revenue après
     * lui. Sans base : testée par la CI.
     *
     * @param array[] $states états de déplacements (readState())
     */
    public static function pickDeparture(array $states, int $entities_id): ?array {
        $last = null;
        $back = '';
        foreach ($states as $state) {
            $date = (string) ($state['finished'] ?? '');
            if ($date === '') {
                continue;
            }
            if ((int) ($state['source'] ?? -1) === $entities_id && ($last === null || $date > (string) $last['finished'])) {
                $last = $state;
            }
            if ((int) ($state['target'] ?? -1) === $entities_id && $date > $back) {
                $back = $date;
            }
        }
        return $last !== null && $back <= (string) $last['finished'] ? $last : null;
    }

    /**
     * Le déplacement arrêté en route qui a pris le TAG de cette entité (vide aujourd'hui), parmi des états. Sans base :
     * testée par la CI.
     *
     * @param array[] $states états de déplacements (readState())
     */
    public static function pickHalted(array $states, int $entities_id): ?array {
        foreach ($states as $state) {
            if ((int) ($state['source'] ?? -1) === $entities_id && (string) ($state['finished'] ?? '') === '' && !empty($state['tag']['clear_source'])) {
                return $state;
            }
        }
        return null;
    }

    private static function deleteState(int $agents_id): void {
        global $DB;

        $DB->delete(Config::getTable(), ['context' => self::CONTEXT, 'name' => self::STATE_PREFIX . $agents_id]);
    }

    /**
     * Sondes du même geste que celle-ci, dans l'ordre où elles partent : agents_id => état. Une sonde qui a eu depuis un
     * autre déplacement, ou dont l'état a été oublié, n'en est plus ; ni un agent purgé depuis (nettoyage natif des agents
     * anciens) : il n'a plus rien à déplacer, et retiendrait les autres pour toujours.
     */
    private static function gesture(array $state): array {
        global $DB;

        $ids    = array_map('intval', (array) ($state['group'] ?? [$state['agents_id']]));
        $alive  = [(int) $state['agents_id'] => true];
        $states = [];
        foreach (count($ids) > 1 ? $DB->request(['SELECT' => ['id'], 'FROM' => Agent::getTable(), 'WHERE' => ['id' => $ids]]) : [] as $row) {
            $alive[(int) $row['id']] = true;
        }
        foreach ($ids as $id) {
            if (!isset($alive[$id])) {
                continue;
            }
            $other = $id === (int) $state['agents_id'] ? $state : self::readState($id);
            if ($other !== null && ($other['group'] ?? null) === ($state['group'] ?? null) && $other['started'] === $state['started']) {
                $states[$id] = $other;
            }
        }
        return $states;
    }

    /** Sondes du geste qui n'ont pas fini, dans l'ordre : la première est la seule à reprendre. */
    private static function unfinished(array $state): array {
        return array_filter(self::gesture($state), static fn(array $s): bool => empty($s['finished']));
    }

    /**
     * État de départ, tiré du plan affiché : la liste exacte de ce qui sera fait, gardée pour la reprise.
     *
     * @param int[] $group sondes du geste, dans l'ordre où elles partent
     */
    private static function stateFromPlan(array $plan, array $group): array {
        $steps = [];
        for ($n = 1; $n <= self::STEPS; $n++) {
            $steps[$n] = ['status' => 'pending', 'at' => null, 'message' => '', 'lines' => []];
        }
        return [
            'version'       => 1,
            'agents_id'     => $plan['agents_id'],
            'agent_name'    => $plan['agent_name'],
            'group'         => $group,
            'companions'    => $plan['companions'],
            'computers_id'  => $plan['computers_id'],
            'computer_name' => $plan['computer_name'],
            'source'        => $plan['source'],
            'target'        => $plan['target'],
            'source_name'   => $plan['source_name'],
            'target_name'   => $plan['target_name'],
            'tag'           => $plan['tag'],
            'ranges'        => $plan['ranges'],
            'tasks'         => $plan['tasks'],
            'following'     => $plan['following'],
            'printers'      => $plan['printers'],
            'raccordements' => array_keys($plan['raccordements']),
            'keys'          => $plan['keys'],
            'pc_names'      => $plan['pc_names'],
            'users_id'      => (int) Session::getLoginUserID(),
            'started'       => Session::getCurrentTime(),
            'finished'      => null,
            'failed'        => 0,
            'next'          => 1,
            'command_id'    => 0,
            'steps'         => $steps,
        ];
    }

    // ── Exécution ─────────────────────────────────────────────────────────────

    private static function lockName(int $agents_id): string {
        return 'probemove_' . $agents_id;
    }

    /** Verrou de chaque sonde du geste, tous ou aucun. */
    private static function lockAll(array $ids): bool {
        foreach ($ids as $i => $id) {
            if (!PluginPrintgestionLogger::lock(self::lockName($id))) {
                self::releaseAll(array_slice($ids, 0, $i));
                return false;
            }
        }
        return true;
    }

    private static function releaseAll(array $ids): void {
        foreach ($ids as $id) {
            self::releaseMoveLock($id);
        }
    }

    /** Verrou rendu sans masquer le résultat : connexion à la base perdue, la base l'a déjà libéré. */
    private static function releaseMoveLock(int $agents_id): void {
        try {
            PluginPrintgestionLogger::releaseLock(self::lockName($agents_id));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : verrou du déplacement non rendu.', $agents_id), $e);
        }
    }

    /** Toutes les sondes du geste, les déjà arrivées comprises : elles ne comptent pas comme « d'autres agents ». */
    private static function groupIds(array $state): array {
        return array_merge([(int) $state['agents_id']], array_map('intval', array_keys((array) ($state['companions'] ?? []))));
    }

    /** Nom du PC (ou de l'agent) d'un plan ou d'un état. */
    private static function memberName(array $member): string {
        return (string) ($member['computer_name'] !== '' ? $member['computer_name'] : $member['agent_name']);
    }

    private static function stateName(array $member): string {
        return '« ' . self::memberName($member) . ' »';
    }

    /** activeAccess() des entités où sont rangés ces agents. */
    private static function agentsAccess(array $ids): string {
        global $DB;

        $entities = [];
        foreach ($DB->request(['SELECT' => ['entities_id'], 'FROM' => Agent::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $entities[] = (int) $row['entities_id'];
        }
        return self::activeAccess($entities);
    }

    /** moveAccess() de chaque sonde : le moins bon des accès. Une sonde déjà dans la cible, parmi d'autres, n'y va pas. */
    private static function groupAccess(array $ids, int $target): string {
        $access = [];
        foreach ($ids as $id) {
            $agent    = new Agent();
            $there    = count($ids) > 1 && $agent->getFromDB($id) && self::detectSource($agent) === $target;
            $access[] = self::moveAccess($id, $there ? 0 : $target);
        }
        return match (true) {
            $access === [] || in_array(self::ACCESS_NO, $access, true) => self::ACCESS_NO,
            in_array(self::ACCESS_ACTIVE, $access, true)               => self::ACCESS_ACTIVE,
            default                                                   => self::ACCESS_OK,
        };
    }

    /**
     * Lance le déplacement affiché par l'aperçu, d'une sonde ou de plusieurs. Refusé si le déplacement de l'une d'elles
     * est interrompu, si les droits manquent, ou si la situation a changé depuis l'aperçu (empreinte différente : elle
     * couvre aussi le choix du TAG).
     *
     * @param ?string $new_tag null : garder le TAG ; sinon celui de l'aperçu
     * @return array ['ok' => bool, 'message' => string, 'url' => string]
     */
    public static function start(int|array $agents_id, int $target, string $signature, ?string $new_tag = null): array {
        $ids      = self::parseIds($agents_id);
        $back     = self::getMoveUrl($ids, $target, $new_tag);
        $launched = 0;
        if (count($ids) > self::MAX_PROBES) {
            return ['ok' => false, 'message' => self::tooManyText(), 'url' => $back];
        }
        if (!self::lockAll($ids)) {
            return ['ok' => false, 'message' => __('Un déplacement de cette sonde est déjà en cours (autre onglet ou autre utilisateur) : attendez sa fin.', 'printgestion'), 'url' => count($ids) === 1 ? self::getFollowUpUrl($ids[0]) : $back];
        }
        try {
            foreach ($ids as $id) {
                $state = self::readState($id);
                if ($state !== null && empty($state['finished'])) {
                    return ['ok' => false, 'message' => __('Un déplacement de cette sonde est interrompu : reprenez-le ou oubliez-le avant d\'en lancer un autre.', 'printgestion'), 'url' => self::getFollowUpUrl($id)];
                }
            }
            $access = self::groupAccess($ids, $target);
            if ($access === self::ACCESS_ACTIVE) {
                return ['ok' => false, 'message' => __('Déplacement non lancé : la source ou la cible n\'est pas dans votre entité active. Choisissez une entité active qui contient les deux (ou la structure complète), puis relancez.', 'printgestion'), 'url' => $back];
            }
            if ($access !== self::ACCESS_OK) {
                return ['ok' => false, 'message' => __('Déplacement refusé : droits insuffisants, ou entité cible hors de vos droits.', 'printgestion'), 'url' => $back];
            }
            $group = self::buildGroup($ids, $target, $new_tag);
            if (!hash_equals($group['signature'], $signature)) {
                return ['ok' => false, 'message' => __('La situation a changé depuis l\'aperçu : relisez-le, puis relancez.', 'printgestion'), 'url' => $back];
            }
            if (!$group['can_run']) {
                return ['ok' => false, 'message' => __('L\'aperçu signale un blocage ou un droit manquant : rien n\'a été fait.', 'printgestion'), 'url' => $back];
            }
            $states = self::writeStates($group['plans']);
            foreach ($group['plans'] as $id => $plan) {
                PluginPrintgestionLogger::info('probemove', sprintf('Sonde %1$s (agent %2$d) : déplacement lancé de l\'entité %3$d vers l\'entité %4$d par %5$s.',
                    $plan['agent_name'], $id, $plan['source'], $plan['target'], getUserName((int) Session::getLoginUserID())));
                Log::history($id, Agent::class, [0, '', sprintf(__('Print Gestion : déplacement de la sonde lancé de « %1$s » vers « %2$s ».', 'printgestion'), $plan['source_name'], $plan['target_name'])], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            }
            $launched = (int) array_key_first($states);
            return self::runAll($states);
        } catch (Throwable $e) {
            if ($launched > 0) {
                // Base perdue ou écriture refusée entre deux étapes : des étapes sont peut-être faites, l'état en base le dit.
                PluginPrintgestionLogger::error('probemove', sprintf('Sonde %s : déplacement interrompu hors d\'une étape.', implode(', ', $ids)), $e);
                return ['ok' => false, 'message' => __('Déplacement interrompu par une erreur inattendue (détail dans printgestion.log) : des étapes sont peut-être déjà faites. Le suivi dit lesquelles, et où reprendre.', 'printgestion'), 'url' => self::getFollowUpUrl($launched)];
            }
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %s : déplacement non lancé.', implode(', ', $ids)), $e);
            return ['ok' => false, 'message' => __('Déplacement non lancé : erreur inattendue (détail dans printgestion.log). Rien n\'a été fait.', 'printgestion'), 'url' => $back];
        } finally {
            self::releaseAll($ids);
        }
    }

    public static function tooManyText(): string {
        return sprintf(__('%d sondes au plus par déplacement : choisissez-en moins.', 'printgestion'), self::MAX_PROBES);
    }

    /** États de départ de toutes les sondes, écrits ensemble ou pas du tout. */
    private static function writeStates(array $plans): array {
        global $DB;

        $states = array_map(static fn(array $plan): array => self::stateFromPlan($plan, array_keys($plans)), $plans);
        $DB->beginTransaction();
        try {
            foreach ($states as $id => $state) {
                self::keepDeparture($id);
                self::writeState($state);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
        return $states;
    }

    /** Joue les déplacements du geste l'un après l'autre, chacun là où il en est ; le premier qui s'arrête arrête tout. */
    private static function runAll(array $states): array {
        $result = [];
        foreach ($states as $state) {
            $result = self::run($state, (int) $state['next']);
            if (!$result['ok']) {
                return count($state['group'] ?? []) > 1 ? ['message' => self::stateName($state) . ' : ' . $result['message']] + $result : $result;
            }
        }
        return count($states) === 1 ? $result : ['message' => sprintf(__('%1$d sondes déplacées vers « %2$s ». Le suivi dit ce qu\'il reste à attendre.', 'printgestion'),
            count($states), (string) reset($states)['target_name'])] + $result;
    }

    /**
     * Reprend un déplacement interrompu à l'étape en erreur (la seule qu'on puisse reprendre : les précédentes sont
     * faites, les suivantes dépendent d'elle), puis les sondes du même geste qui attendaient derrière.
     *
     * @return array ['ok' => bool, 'message' => string, 'url' => string]
     */
    public static function resume(int $agents_id, int $step): array {
        $follow = self::getFollowUpUrl($agents_id);
        $ids    = self::lockIds($agents_id);
        if (!self::lockAll($ids)) {
            return ['ok' => false, 'message' => __('Un déplacement de cette sonde est déjà en cours (autre onglet ou autre utilisateur) : attendez sa fin.', 'printgestion'), 'url' => $follow];
        }
        try {
            $state = self::readState($agents_id);
            if ($state === null || !empty($state['finished'])) {
                return ['ok' => false, 'message' => __('Rien à reprendre : aucun déplacement interrompu pour cette sonde.', 'printgestion'), 'url' => $follow];
            }
            $states = self::unfinished($state);
            if (array_key_first($states) !== $agents_id) {
                return ['ok' => false, 'message' => sprintf(__('Reprise refusée : %s passe d\'abord.', 'printgestion'), self::stateName(reset($states))), 'url' => $follow];
            }
            if ($step !== (int) $state['next']) {
                return ['ok' => false, 'message' => sprintf(__('Reprise refusée : l\'étape à reprendre est la n° %d.', 'printgestion'), (int) $state['next']), 'url' => $follow];
            }
            if (self::lostEntity($states)) {
                return ['ok' => false, 'message' => __('Reprise refusée : une entité de ce déplacement a été supprimée. Oubliez-le, puis refaites l\'aperçu.', 'printgestion'), 'url' => $follow];
            }
            $access = self::activeAccess(array_merge(array_column($states, 'source'), [(int) $state['target']]));
            if ($access === self::ACCESS_NO || self::getGlobalMissingRights() !== []) {
                return ['ok' => false, 'message' => __('Reprise refusée : il faut des droits sur les deux entités, et les droits natifs du déplacement.', 'printgestion'), 'url' => $follow];
            }
            if ($access === self::ACCESS_ACTIVE) {
                return ['ok' => false, 'message' => __('Reprise non lancée : la source ou la cible n\'est pas dans votre entité active. Choisissez une entité active qui contient les deux (ou la structure complète), puis reprenez.', 'printgestion'), 'url' => $follow];
            }
            PluginPrintgestionLogger::info('probemove', sprintf('Sonde %1$s (agent %2$d) : reprise à l\'étape %3$d par %4$s.', (string) $state['agent_name'], $agents_id, $step, getUserName((int) Session::getLoginUserID())));
            return self::runAll($states);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : reprise impossible.', $agents_id), $e);
            return ['ok' => false, 'message' => __('Reprise impossible : erreur inattendue (détail dans printgestion.log).', 'printgestion'), 'url' => $follow];
        } finally {
            self::releaseAll($ids);
        }
    }

    /** Une entité de ces déplacements a été supprimée depuis : il n'y a plus rien à reprendre. */
    private static function lostEntity(array $states): bool {
        foreach (array_unique(array_merge(array_column($states, 'source'), array_column($states, 'target'))) as $id) {
            if (!self::entityExists((int) $id)) {
                return true;
            }
        }
        return false;
    }

    /** Sondes à verrouiller pour reprendre ou oublier : toutes celles du geste, dans l'ordre de start(). */
    private static function lockIds(int $agents_id): array {
        $state = self::readState($agents_id);
        return self::parseIds($state !== null ? array_merge([$agents_id], (array) ($state['group'] ?? [])) : $agents_id);
    }

    /**
     * Oublie un déplacement interrompu, avec les sondes du même geste qui n'ont pas fini : les objets restent où ils sont,
     * un nouvel aperçu repartira de la situation réelle. Un déplacement terminé n'est pas oublié (son suivi reste lisible).
     *
     * @return array ['ok' => bool, 'message' => string, 'url' => string]
     */
    public static function forget(int $agents_id): array {
        $ids = self::lockIds($agents_id);
        if (!self::lockAll($ids)) {
            return ['ok' => false, 'message' => __('Un déplacement de cette sonde est déjà en cours (autre onglet ou autre utilisateur) : attendez sa fin.', 'printgestion'), 'url' => self::getFollowUpUrl($agents_id)];
        }
        try {
            $state = self::readState($agents_id);
            if ($state === null || !empty($state['finished'])) {
                return ['ok' => false, 'message' => __('Rien à oublier : aucun déplacement interrompu pour cette sonde.', 'printgestion'), 'url' => self::getMoveUrl($agents_id)];
            }
            $states = self::unfinished($state);
            // Tout le geste s'oublie : jamais pour une sonde que l'utilisateur ne voit pas (la reprise la refuse aussi).
            if (self::agentsAccess(array_keys($states)) !== self::ACCESS_OK) {
                return ['ok' => false, 'message' => __('Oubli refusé : une autre sonde de ce déplacement n\'est pas dans votre entité active, ou est hors de vos droits.', 'printgestion'), 'url' => self::getFollowUpUrl($agents_id)];
            }
            foreach ($states as $id => $member) {
                if (isset($member['tag']['new'])) {
                    PluginPrintgestionTagrename::forget($id, (int) $member['target']);
                }
                self::deleteState($id);
                PluginPrintgestionLogger::info('probemove', sprintf('Sonde %1$s (agent %2$d) : déplacement interrompu à l\'étape %3$d oublié par %4$s.', (string) $member['agent_name'], $id, (int) $member['next'], getUserName((int) Session::getLoginUserID())));
                Log::history($id, Agent::class, [0, '', sprintf(__('Print Gestion : déplacement vers « %1$s » interrompu à l\'étape %2$d, puis oublié.', 'printgestion'), (string) $member['target_name'], (int) $member['next'])], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            }
            $url = self::getMoveUrl(array_keys($states));
            if (count($states) === 1 && (int) $state['next'] === self::STEP_RELAUNCH) {
                // Tout est dans la cible : un nouvel aperçu n'aurait plus rien à déplacer, seule la relance manque.
                return ['ok' => true, 'message' => __('Déplacement oublié : la sonde est dans la nouvelle entité, il ne manquait que la relance des relevés. Ouvrez son raccordement, puis « Vérifier le raccordement » ou « Vérifier de nouveau ».', 'printgestion'), 'url' => $url];
            }
            return ['ok' => true, 'message' => __('Déplacement oublié : les objets restent où ils sont. Le nouvel aperçu part de la situation réelle.', 'printgestion'), 'url' => $url];
        } finally {
            self::releaseAll($ids);
        }
    }

    /**
     * Joue les étapes de $from à la fin, dans l'ordre. Verrou déjà pris par l'appelant. Chaque étape est notée (état,
     * printgestion.log, journal des raccordements) ; la première erreur arrête tout.
     */
    private static function run(array $state, int $from): array {
        $agents_id = (int) $state['agents_id'];
        $follow    = self::getFollowUpUrl($agents_id);
        for ($step = max(1, $from); $step <= self::STEPS; $step++) {
            $state['next']   = $step;
            $state['failed'] = 0;
            self::writeState($state);
            try {
                $result = self::runStep($step, $state);
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('probemove', sprintf('Sonde %1$d : étape %2$d (%3$s) interrompue.', $agents_id, $step, self::stepLabel($step)), $e);
                $result = ['status' => 'error', 'message' => __('Erreur inattendue (détail dans printgestion.log).', 'printgestion'), 'lines' => []];
            }
            $state['steps'][$step] = [
                'status'  => $result['status'],
                'at'      => Session::getCurrentTime(),
                'message' => (string) $result['message'],
                'lines'   => array_values($result['lines'] ?? []),
            ];
            self::noteStep($state, $step);
            if ($result['status'] === 'error') {
                $state['failed'] = $step;
                self::writeState($state);
                Log::history($agents_id, Agent::class, [0, '', sprintf(__('Print Gestion : déplacement vers « %1$s » arrêté à l\'étape %2$d (%3$s) : %4$s', 'printgestion'),
                    (string) $state['target_name'], $step, self::stepLabel($step), (string) $result['message'])], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
                return ['ok' => false, 'message' => sprintf(empty($result['forget'])
                        ? __('Déplacement arrêté à l\'étape %1$d (%2$s) : %3$s Rien n\'a été fait après ; reprenez à cette étape une fois la cause levée.', 'printgestion')
                        : __('Déplacement arrêté à l\'étape %1$d (%2$s) : %3$s Rien n\'a été fait après.', 'printgestion'),
                    $step, self::stepLabel($step), (string) $result['message']), 'url' => $follow];
            }
        }
        $state['next']     = self::STEPS + 1;
        $state['failed']   = 0;
        $state['finished'] = Session::getCurrentTime();
        self::writeState($state);
        self::noteFinished($state);
        return ['ok' => true, 'message' => sprintf(__('Sonde déplacée vers « %s ». Le suivi dit ce qu\'il reste à attendre.', 'printgestion'), (string) $state['target_name']), 'url' => $follow];
    }

    private static function runStep(int $step, array &$state): array {
        return match ($step) {
            self::STEP_TAG      => self::stepTag($state),
            self::STEP_TRANSFER => self::stepTransfer($state),
            self::STEP_RANGES   => self::stepRanges($state),
            self::STEP_TASKS    => self::stepTasks($state),
            self::STEP_DATA     => self::stepData($state),
            self::STEP_RELAUNCH => self::stepRelaunch($state),
            default             => ['status' => 'error', 'message' => __('Étape inconnue.', 'printgestion'), 'lines' => []],
        };
    }

    private static function fail(string $message, array $lines = []): array {
        return ['status' => 'error', 'message' => $message, 'lines' => $lines];
    }

    /** Arrêt que la reprise ne lèverait pas, la situation n'est plus celle de l'aperçu : le message dit déjà quoi faire. */
    private static function stale(string $message): array {
        return ['forget' => true] + self::fail($message);
    }

    /** Étape 1 : le TAG quitte la source et arrive sur la cible, dans une transaction ; jamais sur deux entités. */
    private static function stepTag(array &$state): array {
        global $DB;

        if (isset($state['tag']['new'])) {
            return self::stepTagChange($state);
        }
        $agents_id = (int) $state['agents_id'];
        $source    = (int) $state['source'];
        $target    = (int) $state['target'];
        $value     = (string) $state['tag']['value'];
        $agent     = new Agent();
        if (!$agent->getFromDB($agents_id)) {
            return self::fail(__('Agent introuvable (supprimé entre-temps ?).', 'printgestion'));
        }
        if (strcasecmp(trim((string) ($agent->fields['tag'] ?? '')), $value) !== 0) {
            return self::stale(__('Le TAG envoyé par l\'agent a changé depuis l\'aperçu : oubliez ce déplacement et refaites l\'aperçu.', 'printgestion'));
        }
        $coming = self::comingTag($agent);
        if ($coming !== '') {
            return self::stale(sprintf(__('TAG non déplacé : un nouveau TAG « %s » est en route vers ce PC. Oubliez ce déplacement et refaites l\'aperçu.', 'printgestion'), $coming));
        }
        $owners    = array_map('intval', array_keys(PluginPrintgestionAgentdeploy::getTagOwners($value, -1)));
        $tgt_tag   = self::entityTag($target);
        [$others]  = self::othersWithTag($value, self::groupIds($state));
        $on_target = $tgt_tag !== '' && strcasecmp($tgt_tag, $value) !== 0 ? count(self::countingOn($target, $tgt_tag, [$agents_id])) : 0;
        $decision  = self::decideTag($value, $owners, $source, $target, $tgt_tag, $others, $on_target);
        if ($decision['status'] === 'already') {
            return ['status' => 'already', 'message' => sprintf(__('TAG « %1$s » déjà sur « %2$s », et seulement là.', 'printgestion'), $value, (string) $state['target_name']), 'lines' => []];
        }
        if ($decision['status'] === 'blocked') {
            $texts = [
                'agent_no_tag'    => __('l\'agent n\'envoie aucun TAG', 'printgestion'),
                'tag_elsewhere'   => __('le TAG est aussi porté par une autre entité', 'printgestion'),
                'tag_shared'      => __('d\'autres agents envoient le même TAG', 'printgestion'),
                'target_tag_used' => __('le TAG actuel de la cible est envoyé ou attendu par d\'autres agents', 'printgestion'),
            ];
            return self::fail(sprintf(__('TAG non déplacé : %s.', 'printgestion'), implode(' ; ', array_map(static fn(string $c): string => $texts[$c] ?? $c, $decision['blockers']))));
        }
        $awaiting = $decision['clear_source'] ? self::awaiting($source, $value, self::groupIds($state)) : [];
        if ($awaiting !== []) {
            return self::fail(__('TAG non déplacé : d\'autres agents l\'attendent encore.', 'printgestion'), [self::awaitingText($awaiting, $value, (string) $state['source_name'])]);
        }
        $lines   = [];
        $refused = self::tagPreflight($state, $decision) ?? self::writeTags($state, $decision, $value, $lines);
        if ($refused !== null) {
            return $refused;
        }
        if ($decision['clear_source']) {
            $lines[] = sprintf(__('TAG retiré de « %s ».', 'printgestion'), (string) $state['source_name']);
        }
        if ($decision['set_target']) {
            $lines[] = $decision['replace']
                ? sprintf(__('TAG posé sur « %1$s » (ancien TAG : « %2$s »).', 'printgestion'), (string) $state['target_name'], $tgt_tag)
                : sprintf(__('TAG posé sur « %s ».', 'printgestion'), (string) $state['target_name']);
        }
        return ['status' => 'done', 'message' => sprintf(__('Le TAG « %1$s » mène maintenant à « %2$s ».', 'printgestion'), $value, (string) $state['target_name']), 'lines' => $lines];
    }

    /**
     * Étape 1 quand la sonde prend un autre TAG : son changement est retenu (ce qu'elle envoie encore avec l'ancien ira dans
     * la cible), le nouveau est posé sur la cible s'il n'y est pas, l'ancien quitte la source si plus aucun PC ne compte
     * dessus. Dans une transaction ; les autres sondes du geste changeront chacune à leur tour.
     */
    private static function stepTagChange(array $state): array {
        $agents_id = (int) $state['agents_id'];
        $source    = (int) $state['source'];
        $target    = (int) $state['target'];
        $new       = (string) $state['tag']['new'];
        $agent     = new Agent();
        if (!$agent->getFromDB($agents_id)) {
            return self::fail(__('Agent introuvable (supprimé entre-temps ?).', 'printgestion'));
        }
        $change = self::tagChange($agent, $source, $target, $new, self::groupIds($state));
        if (strcasecmp($change['sent'], (string) $state['tag']['value']) !== 0 && strcasecmp($change['sent'], $new) !== 0) {
            return self::stale(__('Le TAG envoyé par l\'agent a changé depuis l\'aperçu : oubliez ce déplacement et refaites l\'aperçu.', 'printgestion'));
        }
        if (strcasecmp($change['new'], $new) !== 0) {
            return self::stale(__('Le TAG de la cible a changé depuis l\'aperçu : oubliez ce déplacement et refaites l\'aperçu.', 'printgestion'));
        }
        $blockers = array_merge($change['blockers'], $change['probe'] !== '' ? [$change['probe']] : []);
        if ($blockers !== []) {
            return self::fail(__('TAG non changé : rien n\'a été écrit.', 'printgestion'), $blockers);
        }
        if (!$change['set_target'] && !$change['clear_source'] && PluginPrintgestionTagrename::isFollowing($agents_id, $target, $change['old'])) {
            return ['status' => 'already', 'message' => sprintf(__('TAG « %1$s » déjà sur « %2$s », et déjà donné à la sonde.', 'printgestion'), $new, (string) $state['target_name']), 'lines' => []];
        }
        $lines   = [];
        $refused = self::tagPreflight($state, $change) ?? self::writeTags($state, $change, $new, $lines, $change['old']);
        if ($refused !== null) {
            return $refused;
        }
        if ($change['set_target']) {
            $lines[] = sprintf(__('TAG posé sur « %s ».', 'printgestion'), (string) $state['target_name']);
        }
        if ($change['clear_source']) {
            $lines[] = sprintf(__('TAG retiré de « %s ».', 'printgestion'), (string) $state['source_name']);
        } elseif ($change['leaves']) {
            $lines[] = self::keptTagLine((string) $state['source_name'], $change, array_keys(array_map('intval', (array) ($state['companions'] ?? [])), $source, true));
        }
        return ['status' => 'done', 'message' => $change['old'] === [] || $change['sent'] === ''
            ? sprintf(__('Le TAG « %1$s » mène maintenant à « %2$s ».', 'printgestion'), $new, (string) $state['target_name'])
            : sprintf(__('Nouveau TAG « %s » : envoyé à la sonde au prochain passage de son script (30 minutes au plus).', 'printgestion'), $new), 'lines' => $lines];
    }

    /**
     * Avant de toucher au TAG : le droit de l'écrire, et toutes les sondes du geste qui n'ont pas fini. Le PC doit pouvoir
     * suivre à l'étape 2, sinon le TAG mènerait déjà à la cible, le PC resté derrière. null si tout va, sinon l'échec à rendre.
     *
     * @param array $decision clear_source, set_target
     */
    private static function tagPreflight(array $state, array $decision): ?array {
        if (!Session::haveRight('entity', UPDATE)
            || ($decision['clear_source'] && !(new Entity())->can((int) $state['source'], UPDATE))
            || ($decision['set_target'] && !(new Entity())->can((int) $state['target'], UPDATE))) {
            return self::fail(__('Droit de modifier les entités (leur TAG) manquant sur la source ou la cible.', 'printgestion'));
        }
        foreach (self::unfinished($state) as $id => $member) {
            $agent     = new Agent();
            $preflight = $agent->getFromDB($id)
                ? self::transferPreflight($member, $agent)
                : self::fail(__('TAG non déplacé : agent introuvable (supprimé entre-temps ?).', 'printgestion'));
            if ($preflight === null && isset($member['tag']['new'])) {
                // Chaque sonde prend son TAG à son tour : autant savoir tout de suite que l'une d'elles ne le pourra pas.
                $change    = self::tagChange($agent, (int) $member['source'], (int) $member['target'], (string) $member['tag']['new'], self::groupIds($state));
                $preflight = $change['probe'] !== '' ? self::fail(__('TAG non changé : rien n\'a été écrit.', 'printgestion'), [$change['probe']]) : null;
            }
            if ($preflight !== null) {
                return $id === (int) $state['agents_id'] ? $preflight : ['message' => self::stateName($member) . ' : ' . $preflight['message']] + $preflight;
            }
        }
        return null;
    }

    /**
     * Écrit le TAG des deux entités, et le changement de la sonde si elle en prend un autre, dans une transaction, puis relit.
     * null si c'est fait, sinon l'échec à rendre.
     *
     * @param array     $decision clear_source, set_target
     * @param ?string[] $old      null : la sonde garde son TAG ; sinon ceux que $value remplace sur son PC
     */
    private static function writeTags(array $state, array $decision, string $value, array &$lines, ?array $old = null): ?array {
        global $DB;

        $agents_id = (int) $state['agents_id'];
        $source    = (int) $state['source'];
        $target    = (int) $state['target'];
        // Règle de Print Gestion qui accepte encore un TAG vide : corrigée avant de toucher au TAG (sans effet sinon).
        if (PluginPrintgestionAgentdeploy::canActivateTagRule() && PluginPrintgestionAgentdeploy::repairTagRule() > 0) {
            $lines[] = __('Règle d\'affectation par TAG de Print Gestion : un TAG vide n\'y correspond plus.', 'printgestion');
        }
        $DB->beginTransaction();
        try {
            if ($old !== null) {
                PluginPrintgestionTagrename::follow($agents_id, $target, $value, $old);
            }
            // « Aucun TAG » (NULL, la valeur par défaut) et pas une chaîne vide : l'entité seule à TAG vide recevrait
            // les équipements inventoriés sans TAG. Entity::update pose NULL avec la chaîne 'NULL' (droits et
            // historique natifs ; un NULL n'y passe pas).
            if ($decision['clear_source'] && !(new Entity())->update(['id' => $source, 'tag' => 'NULL'])) {
                throw new RuntimeException('TAG de la source non retiré');
            }
            if ($decision['set_target'] && !(new Entity())->update(['id' => $target, 'tag' => $value])) {
                throw new RuntimeException('TAG de la cible non posé');
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : TAG non déplacé, transaction annulée.', $agents_id), $e);
            return self::fail(__('TAG refusé par GLPI : rien n\'a changé (transaction annulée).', 'printgestion'), $lines);
        }

        // Relecture : un champ que le profil ne permet pas d'écrire est ignoré sans erreur par GLPI.
        $after = array_map('intval', array_keys(PluginPrintgestionAgentdeploy::getTagOwners($value, -1)));
        if ($after !== [$target] || strcasecmp(self::entityTag($target), $value) !== 0) {
            return self::fail(sprintf(__('Relecture : le TAG « %1$s » est porté par %2$d entité(s), et pas seulement par la cible. Vérifiez le TAG des deux entités.', 'printgestion'), $value, count($after)), $lines);
        }
        if ($decision['clear_source'] && countElementsInTable(Entity::getTable(), ['id' => $source, 'tag' => null]) !== 1) {
            return self::fail(sprintf(__('Relecture : « %s » n\'est pas revenue à « aucun TAG ». Vérifiez son TAG.', 'printgestion'), (string) $state['source_name']), $lines);
        }
        if ($old !== null && !PluginPrintgestionTagrename::isFollowing($agents_id, $target, $old)) {
            return self::fail(__('Relecture : le nouveau TAG de la sonde n\'est pas retenu. Reprenez à cette étape.', 'printgestion'), $lines);
        }
        return null;
    }

    /**
     * Contrôles de l'étape 2, refaits avant de toucher au TAG (étape 1), sans rien écrire : même ordinateur qu'à
     * l'aperçu, transfert sans blocage, droits du transfert et de l'agent. Un échec ici laisse le TAG en place. null
     * si l'étape 2 peut passer, sinon l'échec à rendre.
     */
    private static function transferPreflight(array $state, Agent $agent): ?array {
        $agents_id = (int) $state['agents_id'];
        $target    = (int) $state['target'];
        $cid       = (string) ($agent->fields['itemtype'] ?? '') === Computer::class ? (int) $agent->fields['items_id'] : 0;
        if ($cid !== (int) $state['computers_id']) {
            return self::stale(__('TAG non déplacé : l\'agent n\'est plus lié au même ordinateur depuis l\'aperçu. Oubliez ce déplacement et refaites l\'aperçu.', 'printgestion'));
        }
        if ($cid > 0) {
            $computer = new Computer();
            if (!$computer->getFromDB($cid)) {
                return self::fail(__('TAG non déplacé : fiche de l\'ordinateur introuvable (supprimée entre-temps ?).', 'printgestion'));
            }
            if ((int) $computer->fields['entities_id'] !== $target) {
                $check = self::inspectTransfer($computer, $target);
                if ($check['blockers'] !== []) {
                    return self::fail(__('TAG non déplacé : le transfert du PC (étape 2) serait bloqué. Levez ces blocages, puis reprenez.', 'printgestion'), $check['blockers']);
                }
                if (!Session::haveRight('transfer', READ) || !$computer->can($cid, UPDATE) || !Session::haveAccessToEntity($target)) {
                    return self::fail(__('TAG non déplacé : droits manquants pour transférer le PC à l\'étape 2 (« Transférer » en lecture, ordinateur en modification).', 'printgestion'));
                }
            }
        }
        if ((int) $agent->fields['entities_id'] !== $target && !(new Agent())->can($agents_id, UPDATE)) {
            return self::fail(__('TAG non déplacé : droit de modifier l\'agent manquant pour l\'étape 2.', 'printgestion'));
        }
        return null;
    }

    /**
     * Étape 2 : l'ordinateur par le transfert natif (réglages TRANSFER_OPTIONS, blocages revérifiés), relu ; puis
     * l'agent, que le transfert ne touche pas.
     */
    private static function stepTransfer(array &$state): array {
        $agents_id = (int) $state['agents_id'];
        $target    = (int) $state['target'];
        $agent     = new Agent();
        if (!$agent->getFromDB($agents_id)) {
            return self::fail(__('Agent introuvable (supprimé entre-temps ?).', 'printgestion'));
        }
        $cid = (string) ($agent->fields['itemtype'] ?? '') === Computer::class ? (int) $agent->fields['items_id'] : 0;
        if ($cid !== (int) $state['computers_id']) {
            return self::stale(__('L\'agent n\'est plus lié au même ordinateur depuis l\'aperçu : oubliez ce déplacement et refaites l\'aperçu.', 'printgestion'));
        }
        $lines   = [];
        $changed = false;
        if ($cid > 0) {
            $computer = new Computer();
            if (!$computer->getFromDB($cid)) {
                return self::fail(__('Fiche de l\'ordinateur introuvable (supprimée entre-temps ?).', 'printgestion'));
            }
            $from = (int) $computer->fields['entities_id'];
            if ($from !== $target) {
                $check = self::inspectTransfer($computer, $target);
                if ($check['blockers'] !== []) {
                    return self::fail(__('Transfert bloqué : il supprimerait ou emporterait des objets liés au PC.', 'printgestion'), $check['blockers']);
                }
                if (!Session::haveRight('transfer', READ) || !$computer->can($cid, UPDATE) || !Session::haveAccessToEntity($target)) {
                    return self::fail(__('Droits manquants pour transférer l\'ordinateur (« Transférer » en lecture, ordinateur en modification, accès à la cible).', 'printgestion'));
                }
                self::$running = true;
                try {
                    (new Transfer())->moveItems([Computer::class => [$cid]], $target, self::TRANSFER_OPTIONS);
                } finally {
                    self::$running = false;
                }
                // Transfer::moveItems ne rend rien et annule en silence sur exception : la base dit ce qui a été fait.
                $computer = new Computer();
                if (!$computer->getFromDB($cid) || (int) $computer->fields['entities_id'] !== $target) {
                    return self::fail(__('Le transfert natif de GLPI n\'a pas abouti : l\'ordinateur est resté dans son entité (détail dans le journal des erreurs de GLPI).', 'printgestion'));
                }
                $changed = true;
                $lines[] = sprintf(__('Ordinateur « %1$s » transféré vers « %2$s » (transfert natif).', 'printgestion'), (string) $computer->fields['name'], (string) $state['target_name']);
                Log::history($cid, Computer::class, [0, '', sprintf(__('Print Gestion : transféré avec sa sonde de « %1$s » vers « %2$s ».', 'printgestion'), self::entityName($from), (string) $state['target_name'])], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            } else {
                $lines[] = __('Ordinateur déjà dans la cible.', 'printgestion');
            }
        }
        $agent = new Agent();
        $agent->getFromDB($agents_id);
        if ((int) $agent->fields['entities_id'] !== $target) {
            if (!$agent->can($agents_id, UPDATE)) {
                return self::fail(__('Droit de modifier l\'agent manquant.', 'printgestion'), $lines);
            }
            if (!$agent->update(['id' => $agents_id, 'entities_id' => $target])) {
                return self::fail(__('Entité de l\'agent refusée par GLPI.', 'printgestion'), $lines);
            }
            $agent = new Agent();
            if (!$agent->getFromDB($agents_id) || (int) $agent->fields['entities_id'] !== $target) {
                return self::fail(__('Relecture : l\'agent n\'est pas dans la cible.', 'printgestion'), $lines);
            }
            $changed = true;
            $lines[] = sprintf(__('Agent « %1$s » passé dans « %2$s ».', 'printgestion'), (string) $agent->fields['name'], (string) $state['target_name']);
        } else {
            $lines[] = __('Agent déjà dans la cible.', 'printgestion');
        }
        return ['status' => $changed ? 'done' : 'already', 'message' => $changed ? __('Ordinateur et agent dans la cible.', 'printgestion') : __('Ordinateur et agent déjà dans la cible.', 'printgestion'), 'lines' => $lines];
    }

    /** Étape 3 : entité et nom des plages, en une transaction, relus ; jamais de doublon dans la cible. */
    private static function stepRanges(array &$state): array {
        global $DB;

        $ranges = $state['ranges'] ?? [];
        if ($ranges === []) {
            return ['status' => 'already', 'message' => __('Aucune plage IP à déplacer.', 'printgestion'), 'lines' => []];
        }
        if (!self::inventoryPresent()) {
            return self::fail(__('GLPI Inventory n\'est plus disponible : les plages ne peuvent pas être déplacées.', 'printgestion'));
        }
        $agents_id = (int) $state['agents_id'];
        $source    = (int) $state['source'];
        $target    = (int) $state['target'];
        $ids       = array_map('intval', array_keys($ranges));
        $rows      = [];
        foreach ($DB->request(['SELECT' => ['id', 'name', 'entities_id', 'ip_start', 'ip_end'], 'FROM' => self::RANGES_TABLE, 'WHERE' => ['id' => $ids]]) as $row) {
            $rows[(int) $row['id']] = $row;
        }
        $jobs  = self::loadJobs();
        $todo  = [];
        $lines = [];
        foreach ($ids as $id) {
            $row = $rows[$id] ?? null;
            if ($row === null) {
                $lines[] = sprintf(__('Plage n° %d absente (supprimée entre-temps) : rien à déplacer.', 'printgestion'), $id);
                continue;
            }
            $entity = (int) $row['entities_id'];
            $name   = (string) $row['name'];
            $new    = self::renameForTarget($name, (string) $state['source_name'], (string) $state['target_name']);
            if ($entity !== $source && $entity !== $target) {
                return self::fail(sprintf(__('La plage n° %d a changé d\'entité depuis l\'aperçu : vérifiez-la, puis reprenez.', 'printgestion'), $id), $lines);
            }
            $ips    = self::ipsText($row);
            if ($entity === $target && $new === $name) {
                $lines[] = self::line(sprintf(__('%s : déjà dans la cible', 'printgestion'), $ips), $name);
                continue;
            }
            $conflict = self::rangeConflict($jobs, $id, self::groupIds($state), $state['following'] ?? $state['tasks'] ?? []);
            if ($conflict > 0) {
                return self::fail(sprintf(__('La plage « %1$s » sert maintenant aussi à une tâche qui ne suit pas la sonde (n° %2$d) : rien n\'est déplacé.', 'printgestion'), $name, $conflict), $lines);
            }
            if ($entity !== $target && countElementsInTable(self::RANGES_TABLE, ['entities_id' => $target, 'ip_start' => $row['ip_start'], 'ip_end' => $row['ip_end'], 'NOT' => ['id' => $ids]]) > 0) {
                return self::fail(sprintf(__('La cible a déjà une plage pour les adresses de « %s » : supprimez l\'une des deux, puis reprenez.', 'printgestion'), $name), $lines);
            }
            $todo[$id] = ['name' => $name, 'new' => $new, 'from' => $entity, 'ips' => $ips];
        }
        if ($todo === []) {
            return ['status' => 'already', 'message' => __('Plages déjà dans la cible.', 'printgestion'), 'lines' => $lines];
        }
        if (!Session::haveRight(self::RIGHT_RANGES, UPDATE)) {
            return self::fail(__('Droit « GLPI Inventory, plages IP : modification » manquant.', 'printgestion'), $lines);
        }
        // Écriture directe : la plage n'a pas d'écran de transfert, et son formulaire ne change l'entité qu'une à une.
        $DB->beginTransaction();
        try {
            foreach ($todo as $id => $range) {
                if (!$DB->update(self::RANGES_TABLE, ['entities_id' => $target, 'name' => $range['new']], ['id' => $id])) {
                    throw new RuntimeException(sprintf('plage %d non mise à jour', $id));
                }
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : plages non déplacées, transaction annulée.', $agents_id), $e);
            return self::fail(__('Plages refusées par la base : rien n\'a changé (transaction annulée).', 'printgestion'), $lines);
        }
        if (countElementsInTable(self::RANGES_TABLE, ['id' => array_keys($todo), 'NOT' => ['entities_id' => $target]]) > 0) {
            return self::fail(__('Relecture : une plage n\'est pas dans la cible.', 'printgestion'), $lines);
        }
        foreach ($todo as $id => $range) {
            $text = $range['new'] !== $range['name']
                ? sprintf(__('Print Gestion : plage passée de « %1$s » à « %2$s » avec sa sonde, renommée « %3$s » (ancien nom : « %4$s »).', 'printgestion'), self::entityName($range['from']), (string) $state['target_name'], $range['new'], $range['name'])
                : sprintf(__('Print Gestion : plage passée de « %1$s » à « %2$s » avec sa sonde.', 'printgestion'), self::entityName($range['from']), (string) $state['target_name']);
            Log::history($id, 'PluginGlpiinventoryIPRange', [0, '', $text], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            $lines[] = self::line($range['ips'], self::renamedNote($range['name'], $range['new']));
        }
        return ['status' => 'done', 'message' => sprintf(_n('%d plage dans la cible.', '%d plages dans la cible.', count($todo), 'printgestion'), count($todo)), 'lines' => $lines];
    }

    /**
     * Étape 4 : entité et nom des tâches, entité de leurs jobs, en une transaction, relus. « Restreindre à l'entité
     * de la tâche » n'est pas touché, et revérifié. Puis les cibles directes devenues inutiles sont retirées.
     */
    private static function stepTasks(array &$state): array {
        global $DB;

        $tasks = $state['tasks'] ?? [];
        if ($tasks === []) {
            return ['status' => 'already', 'message' => __('Aucune tâche de collecte à déplacer.', 'printgestion'), 'lines' => []];
        }
        if (!self::inventoryPresent()) {
            return self::fail(__('GLPI Inventory n\'est plus disponible : les tâches ne peuvent pas être déplacées.', 'printgestion'));
        }
        $agents_id = (int) $state['agents_id'];
        $source    = (int) $state['source'];
        $target    = (int) $state['target'];
        $jobs      = self::loadJobs();
        $by_task   = [];
        foreach ($jobs as $job) {
            $by_task[$job['tasks_id']][] = $job;
        }
        $todo  = [];
        $lines = [];
        foreach ($tasks as $tasks_id => $snapshot) {
            $tasks_id = (int) $tasks_id;
            $row      = $DB->request(['SELECT' => ['id', 'name', 'entities_id'], 'FROM' => self::TASKS_TABLE, 'WHERE' => ['id' => $tasks_id]])->current();
            if (!is_array($row)) {
                $lines[] = sprintf(__('Tâche n° %d absente (supprimée entre-temps) : rien à déplacer.', 'printgestion'), $tasks_id);
                continue;
            }
            $list = $by_task[$tasks_id] ?? [];
            foreach ($list as $job) {
                if (!self::isOwnActors($job['actors'], self::groupIds($state))) {
                    return self::fail(sprintf(__('La tâche « %s » sert maintenant aussi à d\'autres agents : rien n\'est déplacé.', 'printgestion'), (string) $row['name']), $lines);
                }
            }
            $entity = (int) $row['entities_id'];
            if ($entity !== $source && $entity !== $target) {
                return self::fail(sprintf(__('La tâche n° %d a changé d\'entité depuis l\'aperçu : vérifiez-la, puis reprenez.', 'printgestion'), $tasks_id), $lines);
            }
            $name     = (string) $row['name'];
            $new      = self::renameForTarget($name, (string) $state['source_name'], (string) $state['target_name']);
            $jobs_off = array_filter($list, static fn(array $job): bool => $job['entities_id'] !== $target);
            if ($entity === $target && $jobs_off === [] && $new === $name) {
                $lines[] = self::line(sprintf(__('%s : déjà dans la cible', 'printgestion'), self::shortObject($name, (string) $state['target_name'])), $name);
                continue;
            }
            $todo[$tasks_id] = ['name' => $name, 'new' => $new, 'from' => $entity, 'jobs' => array_column($list, 'id')];
        }
        if ($todo === []) {
            // Reprise, ou tâches déplacées à la main : restent les cibles directes devenues inutiles.
            $removed = self::removeUselessTargets($state, $lines);
            return $removed > 0
                ? ['status' => 'done', 'message' => __('Tâches déjà dans la cible ; cibles devenues inutiles retirées.', 'printgestion'), 'lines' => $lines]
                : ['status' => 'already', 'message' => __('Tâches déjà dans la cible.', 'printgestion'), 'lines' => $lines];
        }
        if (!Session::haveRight(self::RIGHT_TASKS, UPDATE)) {
            return self::fail(__('Droit « GLPI Inventory, tâches : modification » manquant.', 'printgestion'), $lines);
        }
        // Écriture directe : GLPI Inventory refuse toute modification d'une tâche active (task.class.php,
        // prepareInputForUpdate), et la désactiver annulerait ses travaux préparés.
        $DB->beginTransaction();
        try {
            foreach ($todo as $tasks_id => $task) {
                if (!$DB->update(self::TASKS_TABLE, ['entities_id' => $target, 'name' => $task['new']], ['id' => $tasks_id])
                    || !$DB->update(self::JOBS_TABLE, ['entities_id' => $target], ['plugin_glpiinventory_tasks_id' => $tasks_id])) {
                    throw new RuntimeException(sprintf('tâche %d non mise à jour', $tasks_id));
                }
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : tâches non déplacées, transaction annulée.', $agents_id), $e);
            return self::fail(__('Tâches refusées par la base : rien n\'a changé (transaction annulée).', 'printgestion'), $lines);
        }
        $ids = array_keys($todo);
        if (countElementsInTable(self::TASKS_TABLE, ['id' => $ids, 'NOT' => ['entities_id' => $target]]) > 0
            || countElementsInTable(self::JOBS_TABLE, ['plugin_glpiinventory_tasks_id' => $ids, 'NOT' => ['entities_id' => $target]]) > 0) {
            return self::fail(__('Relecture : une tâche ou un job n\'est pas dans la cible.', 'printgestion'), $lines);
        }
        foreach ($DB->request(['SELECT' => ['id', 'restrict_to_task_entity'], 'FROM' => self::JOBS_TABLE, 'WHERE' => ['plugin_glpiinventory_tasks_id' => $ids]]) as $job) {
            foreach ($tasks as $snapshot) {
                if (isset($snapshot['jobs'][(int) $job['id']]) && (int) $snapshot['jobs'][(int) $job['id']] !== (int) $job['restrict_to_task_entity']) {
                    return self::fail(__('Relecture : « Restreindre à l\'entité de la tâche » a changé sur un job.', 'printgestion'), $lines);
                }
            }
        }
        foreach ($todo as $tasks_id => $task) {
            $text = $task['new'] !== $task['name']
                ? sprintf(__('Print Gestion : tâche passée de « %1$s » à « %2$s » avec sa sonde (jobs compris), renommée « %3$s » (ancien nom : « %4$s »).', 'printgestion'), self::entityName($task['from']), (string) $state['target_name'], $task['new'], $task['name'])
                : sprintf(__('Print Gestion : tâche passée de « %1$s » à « %2$s » avec sa sonde (jobs compris).', 'printgestion'), self::entityName($task['from']), (string) $state['target_name']);
            Log::history($tasks_id, 'PluginGlpiinventoryTask', [0, '', $text], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
            $lines[] = self::line(
                sprintf(_n('%1$s (%2$d job)', '%1$s (%2$d jobs)', count($task['jobs']), 'printgestion'), self::shortObject($task['name'], (string) $state['source_name']), count($task['jobs'])),
                self::renamedNote($task['name'], $task['new'])
            );
        }
        // Les tâches sont dans la cible : ce que leurs plages y relèvent n'a plus besoin de cible directe.
        PluginPrintgestionEntityscope::resetInventoryCache();
        self::removeUselessTargets($state, $lines);
        return ['status' => 'done', 'message' => sprintf(_n('%d tâche dans la cible.', '%d tâches dans la cible.', count($todo), 'printgestion'), count($todo)), 'lines' => $lines];
    }

    /** Étape 5 : ce que Print Gestion garde pour la sonde, rangé sous la cible en une transaction, relu. */
    private static function stepData(array &$state): array {
        global $DB;

        if (!Session::haveRight('plugin_printgestion_deploiement', UPDATE)) {
            return self::fail(__('Droit « Collecte SNMP / Déploiement Agent » en modification manquant.', 'printgestion'));
        }
        $agents_id = (int) $state['agents_id'];
        $source    = (int) $state['source'];
        $target    = (int) $state['target'];
        // Les clés de l'aperçu, plus celle qu'un script de sonde aurait enregistrée depuis.
        $keys = array_values(array_unique(array_merge(
            array_map('intval', $state['keys'] ?? []),
            array_keys(self::findKeys($agents_id, $source, $state['pc_names'] ?? []))
        )));
        $state['keys'] = $keys;
        $raccs         = array_map('intval', $state['raccordements'] ?? []);
        $before        = self::countDataOff($agents_id, $keys, $target);
        $racc_off      = $raccs === [] ? 0 : countElementsInTable(PluginPrintgestionRaccordement::getTable(), ['id' => $raccs, 'NOT' => ['entities_id' => $target]]);

        $DB->beginTransaction();
        try {
            if ($racc_off > 0 && !$DB->update(PluginPrintgestionRaccordement::getTable(), ['entities_id' => $target], ['id' => $raccs, 'entities_id' => $source])) {
                throw new RuntimeException('raccordements non mis à jour');
            }
            foreach (self::dataTables() as $what => $table) {
                $where = self::dataWhere($what, $agents_id, $keys);
                if ($where === null || $before[$what] === 0 || !$DB->tableExists($table)) {
                    continue;
                }
                if (!$DB->update($table, ['entities_id' => $target], $where + ['NOT' => ['entities_id' => $target]])) {
                    throw new RuntimeException(sprintf('table %s non mise à jour', $table));
                }
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : données de la sonde non déplacées, transaction annulée.', $agents_id), $e);
            return self::fail(__('Données de la sonde refusées par la base : rien n\'a changé (transaction annulée).', 'printgestion'));
        }

        // Relecture.
        $after = self::countDataOff($agents_id, $keys, $target);
        if (array_sum($after) > 0 || ($raccs !== [] && countElementsInTable(PluginPrintgestionRaccordement::getTable(), ['id' => $raccs, 'NOT' => ['entities_id' => $target]]) > 0)) {
            return self::fail(__('Relecture : des données de la sonde ne sont pas dans la cible (raccordement d\'une autre entité, ou écriture concurrente). Reprenez l\'étape.', 'printgestion'));
        }
        $reports = self::moveReports($source, $target, $state['pc_names'] ?? []);
        if (!$reports['ok']) {
            return self::fail(__('Comptes rendus d\'installation non rangés (écriture concurrente) : reprenez l\'étape.', 'printgestion'));
        }
        $lines = [];
        if ($racc_off > 0) {
            $lines[] = sprintf(_n('Raccordement n° %1$s → « %2$s ».', 'Raccordements n° %1$s → « %2$s ».', count($raccs), 'printgestion'), implode(', ', $raccs), (string) $state['target_name']);
        }
        $labels = [
            'keys'     => __('clé de sonde', 'printgestion'),
            'events'   => __('erreurs', 'printgestion'),
            'commands' => __('commandes', 'printgestion'),
            'alerts'   => __('alertes', 'printgestion'),
            'tickets'  => __('tickets automatiques', 'printgestion'),
            'view'     => __('vue des sondes', 'printgestion'),
        ];
        $parts = [];
        foreach ($labels as $what => $label) {
            if ($before[$what] > 0) {
                $parts[] = $label . ' : ' . $before[$what];
            }
        }
        if ($reports['moved'] > 0) {
            $parts[] = __('comptes rendus d\'installation', 'printgestion') . ' : ' . $reports['moved'];
        }
        if ($parts !== []) {
            $lines[] = sprintf(__('Rangés dans « %1$s » : %2$s.', 'printgestion'), (string) $state['target_name'], implode(' ; ', $parts));
        }
        if ($lines === []) {
            return ['status' => 'already', 'message' => __('Données de la sonde déjà dans la cible.', 'printgestion'), 'lines' => []];
        }
        return ['status' => 'done', 'message' => __('Données de la sonde rangées dans la cible.', 'printgestion'), 'lines' => $lines];
    }

    /**
     * Étape 6 : relevé des niveaux préparé de nouveau dans la cible (tâches d'inventaire réseau relancées comme le fait
     * Collectsetup::verify), adresses des raccordements revérifiées depuis la cible (terminés compris : leurs
     * imprimantes « Dans une autre entité » peuvent être à portée maintenant), couverture invalidée une fois,
     * « Inventaire immédiat » mis en file. Aucun appel réseau vers le PC : le réveil direct de l'agent par GLPI (cinq
     * secondes par adresse et par protocole essayés, souvent refusé depuis le serveur) ferait attendre l'écran pour
     * rien ; l'« Inventaire immédiat » passe par le script de sonde. Ce qui ne dépend que de la sonde (pas de script,
     * commande refusée) est noté, sans arrêt.
     */
    private static function stepRelaunch(array &$state): array {
        global $DB;

        $agents_id = (int) $state['agents_id'];
        $lines     = [];
        $available = PluginPrintgestionCollectsetup::isAvailable() && class_exists('PluginGlpiinventoryTask');
        $triggered = PluginPrintgestionRaccordement::STATUS_TRIGGERED;
        $closed    = PluginPrintgestionRaccordement::STATUS_CLOSED;
        // Index des jobs lu par l'aperçu, au début de la requête : les tâches ont changé d'entité depuis.
        PluginPrintgestionEntityscope::resetInventoryCache();
        // Repère : le suivi ne compte que les relevés préparés à partir d'ici, pas les anciens restés en attente.
        $state['jobstates_from'] = self::lastJobstateId();

        // Raccordements lancés, en cours ou terminés : leurs adresses se revérifient depuis la cible.
        $raccs = [];
        foreach (array_map('intval', $state['raccordements'] ?? []) as $id) {
            $racc = new PluginPrintgestionRaccordement();
            if ($racc->getFromDB($id) && in_array((string) $racc->fields['status'], [$triggered, $closed], true)) {
                $raccs[$id] = $racc;
            }
        }

        // Tâches d'inventaire réseau relancées : celles de la sonde, et celles des raccordements dont la découverte
        // est finie sans erreur (ce que la vérification relancerait elle-même).
        $inventory = [];
        foreach ($state['tasks'] ?? [] as $tasks_id => $task) {
            if (in_array('networkinventory', (array) ($task['methods'] ?? []), true)) {
                $inventory[(int) $tasks_id] = true;
            }
        }
        $ready = [];
        if ($available) {
            foreach ($raccs as $id => $racc) {
                $progress   = PluginPrintgestionCollectsetup::getProgress($racc);
                $ready[$id] = $progress['discovery_finished'] && !$progress['discovery_failed'];
                if ($ready[$id]) {
                    foreach (PluginPrintgestionCollectsetup::getTaskIds($racc, 'networkinventory') as $tasks_id) {
                        $inventory[(int) $tasks_id] = true;
                    }
                }
            }
        }
        $relaunched = [];
        if ($inventory !== [] && $available) {
            PluginPrintgestionCollectfrequency::releaseTasks(array_keys($inventory));
            foreach (array_keys($inventory) as $tasks_id) {
                $task = new PluginGlpiinventoryTask();
                if ($task->getFromDB($tasks_id) && (int) $task->fields['is_active'] === 1) {
                    $task->forceRunning();
                    $relaunched[] = $tasks_id;
                }
            }
            $lines[] = sprintf(_n('Relevé des niveaux relancé : %d tâche d\'inventaire réseau.', 'Relevé des niveaux relancé : %d tâches d\'inventaire réseau.', count($relaunched), 'printgestion'), count($relaunched));
        }
        $state['relaunched_tasks'] = $relaunched;

        // Adresses revérifiées. Le relevé vient d'être préparé : la date posée avant la vérification lui évite de le
        // préparer une seconde fois et de réveiller l'agent par le réseau.
        foreach ($available ? $raccs : [] as $id => $racc) {
            $was = (string) $racc->fields['status'];
            if (!empty($ready[$id]) && !$DB->update(PluginPrintgestionRaccordement::getTable(), ['date_inventory_prepared' => Session::getCurrentTime()], ['id' => $id])) {
                return self::fail(sprintf(__('Raccordement n° %d : relevé des niveaux non noté comme préparé.', 'printgestion'), $id), $lines);
            }
            if ($was === $closed && empty($ready[$id])) {
                // Découverte plus connue de GLPI Inventory (journaux purgés) : une vérification ferait passer ses
                // adresses pour « sans réponse ». Résultats gardés.
                $lines[] = sprintf(__('Raccordement n° %d : résultats gardés tels quels, à vérifier sur sa page après le prochain relevé.', 'printgestion'), $id);
                continue;
            }
            $racc->getFromDB($id);
            foreach (PluginPrintgestionCollectsetup::verify($racc)['events'] as [$level, $message]) {
                $racc->addLog(4, (string) $level, (string) $message);
                $lines[] = sprintf(__('Raccordement n° %1$d : %2$s', 'printgestion'), $id, (string) $message);
            }
            $racc->getFromDB($id);
            $counts = $racc->getResultCounts();
            if ($was === $closed && PluginPrintgestionRaccordement::hasWaiting($counts)) {
                // Des imprimantes attendent de nouveau la sonde (à portée depuis la cible) : la découverte reprend
                // son suivi, et se terminera d'elle-même quand plus rien n'attend.
                if ($racc->update(['id' => $id, 'status' => $triggered])) {
                    $racc->addLog(4, 'info', sprintf(__('Sonde déplacée : de nouveau en attente de la sonde. %s.', 'printgestion'), PluginPrintgestionRaccordement::formatCounts($counts)));
                }
            } elseif ($was === $triggered) {
                $racc->closeIfDone($counts);
            }
            $lines[] = sprintf(__('Raccordement n° %1$d : %2$s.', 'printgestion'), $id, PluginPrintgestionRaccordement::formatCounts($counts));
        }

        PluginPrintgestionAgentalert::invalidateCoverageCache();
        // La raison d'une sonde sans imprimante à relever change avec ses plages : recalculée, pas servie du cache.
        PluginPrintgestionEntityscope::forgetZeroReason($agents_id);
        // Vues des imprimantes et des sondes reconstruites tout de suite (couverture comprise) ; en cas d'échec, elles
        // se reconstruisent d'elles-mêmes au prochain affichage, dans le quart d'heure. Le calcul porte sur tout le parc :
        // à plusieurs sondes, une seule fois, avec la dernière ; d'ici là il est demandé (tâche minute, si le geste s'arrête).
        try {
            if (count(self::unfinished($state)) > 1) {
                PluginPrintgestionCollectview::requestRebuild();
                $lines[] = __('Couverture invalidée ; vue des sondes recalculée après la dernière sonde.', 'printgestion');
            } else {
                PluginPrintgestionCollectview::rebuild();
                $lines[] = __('Couverture et vue des sondes recalculées.', 'printgestion');
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Sonde %d : vues non reconstruites après le déplacement.', $agents_id), $e);
            $lines[] = __('Couverture invalidée ; vue des sondes recalculée d\'elle-même dans le quart d\'heure (détail dans printgestion.log).', 'printgestion');
        }

        $pending = self::findPendingCommand($agents_id);
        if (PluginPrintgestionProbekey::getForAgent($agents_id) === null) {
            $lines[] = __('Pas de script de sonde sur ce PC : la sonde prendra ses relevés à son prochain contact avec GLPI.', 'printgestion');
        } elseif ($pending > 0) {
            $state['command_id'] = $pending;
            $lines[] = __('Un « Inventaire immédiat » était déjà en attente : il servira.', 'printgestion');
        } elseif (isset($state['tag']['new']) && self::takesTagNext($agents_id)) {
            // Lancé au même passage, il occuperait l'agent : le nouveau TAG attendrait le passage d'après.
            $lines[] = __('Pas d\'« Inventaire immédiat » : la sonde contacte GLPI d\'elle-même en prenant son nouveau TAG.', 'printgestion');
        } else {
            $result = PluginPrintgestionProbecommand::request($agents_id, 'agent_now');
            if ($result['ok']) {
                $state['command_id'] = self::findPendingCommand($agents_id);
                $lines[] = __('« Inventaire immédiat » demandé à la sonde : le script le passe à son prochain passage (trente minutes au plus).', 'printgestion');
            } else {
                $lines[] = sprintf(__('« Inventaire immédiat » non demandé : %s La sonde se manifestera à son prochain contact.', 'printgestion'), (string) $result['message']);
            }
        }
        return ['status' => 'done', 'message' => __('Relevés relancés.', 'printgestion'), 'lines' => $lines];
    }

    /** Le prochain passage du script pose-t-il un nouveau TAG sur ce PC ? */
    private static function takesTagNext(int $agents_id): bool {
        $agent = new Agent();
        return $agent->getFromDB($agents_id) && self::comingTag($agent) !== ''
            && (int) (PluginPrintgestionProbekey::getForAgent($agents_id)['sonde_version'] ?? 0) >= PluginPrintgestionTagrename::SCRIPT_MIN;
    }

    /** Dernier état de job de GLPI Inventory : repère des relevés préparés par la relance (0 sans la table). */
    private static function lastJobstateId(): int {
        global $DB;

        if (!$DB->tableExists(self::JOBSTATES_TABLE)) {
            return 0;
        }
        $row = $DB->request(['SELECT' => ['MAX' => 'id AS last_id'], 'FROM' => self::JOBSTATES_TABLE])->current();
        return is_array($row) ? (int) ($row['last_id'] ?? 0) : 0;
    }

    /** Note d'une étape : printgestion.log et journal de chaque raccordement déplacé. */
    private static function noteStep(array $state, int $step): void {
        $result = $state['steps'][$step];
        $level  = match ($result['status']) {
            'done'  => 'success',
            'error' => 'error',
            default => 'info',
        };
        $text = sprintf('Sonde %1$s (agent %2$d) → entité %3$d, étape %4$d (%5$s) : %6$s — %7$s',
            (string) $state['agent_name'], (int) $state['agents_id'], (int) $state['target'], $step, self::stepLabel($step), $result['status'], $result['message']);
        if ($result['status'] === 'error') {
            PluginPrintgestionLogger::warning('probemove', $text . ($result['lines'] !== [] ? ' [' . implode(' | ', array_map([self::class, 'lineText'], $result['lines'])) . ']' : ''));
        } else {
            PluginPrintgestionLogger::info('probemove', $text);
        }
        foreach (array_map('intval', $state['raccordements'] ?? []) as $id) {
            $racc = new PluginPrintgestionRaccordement();
            if ($racc->getFromDB($id)) {
                $racc->addLog(0, $level, sprintf(__('Déplacement de la sonde vers « %1$s », étape %2$d (%3$s) : %4$s', 'printgestion'),
                    (string) $state['target_name'], $step, self::stepLabel($step), (string) $result['message']));
            }
        }
    }

    /** Fin du déplacement : historique natif des deux entités, de l'agent et de l'ordinateur, et printgestion.log. */
    private static function noteFinished(array $state): void {
        $pc     = self::memberName($state);
        $source = (string) $state['source_name'];
        $target = (string) $state['target_name'];
        $new    = (string) ($state['tag']['new'] ?? '');
        Log::history((int) $state['source'], Entity::class, [0, '', $new !== ''
            ? sprintf(__('Print Gestion : sonde « %1$s » déplacée vers « %2$s » (ordinateur, agent, plages, tâches, raccordement), avec un nouveau TAG « %3$s ».', 'printgestion'), $pc, $target, $new)
            : sprintf(__('Print Gestion : sonde « %1$s » déplacée vers « %2$s » (TAG, ordinateur, agent, plages, tâches, raccordement).', 'printgestion'), $pc, $target)], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        Log::history((int) $state['target'], Entity::class, [0, '', $new !== ''
            ? sprintf(__('Print Gestion : sonde « %1$s » arrivée depuis « %2$s » (ordinateur, agent, plages, tâches, raccordement), avec un nouveau TAG « %3$s ».', 'printgestion'), $pc, $source, $new)
            : sprintf(__('Print Gestion : sonde « %1$s » arrivée depuis « %2$s » (TAG, ordinateur, agent, plages, tâches, raccordement).', 'printgestion'), $pc, $source)], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        Log::history((int) $state['agents_id'], Agent::class, [0, '', sprintf(__('Print Gestion : sonde déplacée de « %1$s » vers « %2$s », avec tout ce qui va avec.', 'printgestion'), $source, $target)], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        if ((int) $state['computers_id'] > 0) {
            Log::history((int) $state['computers_id'], Computer::class, [0, '', sprintf(__('Print Gestion : PC de sonde déplacé de « %1$s » vers « %2$s », avec sa sonde.', 'printgestion'), $source, $target)], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        }
        PluginPrintgestionLogger::info('probemove', sprintf('Sonde %1$s (agent %2$d) : déplacement terminé, entité %3$d → %4$d.', $pc, (int) $state['agents_id'], (int) $state['source'], (int) $state['target']));
    }

    // ── Crochet ITEM_TRANSFER ─────────────────────────────────────────────────

    /**
     * Crochet ITEM_TRANSFER de Print Gestion : la facturation d'abord (cache des coûts, comme avant), puis
     * l'avertissement quand l'ordinateur d'une sonde est transféré hors de ce déplacement (transfert à la main, ou
     * transfert automatique de l'inventaire). Le transfert tourne dans une transaction du cœur : rien ici ne doit
     * lever d'exception, ni écrire.
     */
    public static function onTransfer($params): void {
        global $DB;

        PluginPrintgestionBilling::onTransfer($params);
        if (self::$running) {
            return;
        }
        try {
            if (!is_array($params) || (string) ($params['type'] ?? '') !== Computer::class || !PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
                return;
            }
            $computers_id = (int) ($params['newID'] ?? $params['id'] ?? 0);
            $to           = (int) ($params['entities_id'] ?? -1);
            if ($computers_id <= 0 || $to < 0) {
                return;
            }
            foreach ($DB->request(['SELECT' => ['id', 'name', 'entities_id'], 'FROM' => Agent::getTable(), 'WHERE' => ['itemtype' => Computer::class, 'items_id' => $computers_id]]) as $row) {
                $agents_id = (int) $row['id'];
                if (!self::isProbe($agents_id)) {
                    continue;
                }
                $left = countElementsInTable(PluginPrintgestionRaccordement::getTable(), [
                    'agents_id' => $agents_id,
                    ['NOT' => ['entities_id' => $to]],
                    ['NOT' => ['status' => PluginPrintgestionRaccordement::STATUS_ABANDONED]],
                ]);
                if ($left === 0 && (int) $row['entities_id'] === $to) {
                    continue;
                }
                PluginPrintgestionLogger::warning('probemove', sprintf('Ordinateur %1$d de la sonde %2$s (agent %3$d) transféré vers l\'entité %4$d hors de « Déplacer la sonde » : agent, TAG, plages, tâches ou raccordement restés derrière.',
                    $computers_id, (string) $row['name'], $agents_id, $to));
                if (!Session::isCron() && (int) Session::getLoginUserID() > 0) {
                    $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
                    $pc  = $DB->request(['SELECT' => ['name'], 'FROM' => Computer::getTable(), 'WHERE' => ['id' => $computers_id]])->current();
                    Session::addMessageAfterRedirect(
                        // Nom du PC (celui que l'utilisateur vient de transférer), pas celui de l'agent.
                        $esc(sprintf(__('Le PC « %s » porte une sonde Print Gestion : son agent, son TAG, ses plages, ses tâches et son raccordement ne suivent pas un transfert.', 'printgestion'), (string) ($pc['name'] ?? $row['name'])))
                        . " <a href='" . $esc(self::getMoveUrl($agents_id, $to)) . "'>" . $esc(__('Terminer le déplacement de la sonde', 'printgestion')) . "</a>",
                        false,
                        WARNING
                    );
                }
            }
        } catch (Throwable $e) {
            try {
                PluginPrintgestionLogger::error('probemove', 'Avertissement du transfert d\'un PC de sonde non vérifié.', $e);
            } catch (Throwable $ignored) {
                // Le journal lui-même est en panne : le transfert du cœur passe quand même.
            }
        }
    }

    // ── Action massive « Déplacer vers… » ─────────────────────────────────────

    /**
     * Crochet use_massive_action, pour les agents (listes natives, tableau de l'onglet d'une entité) et les sondes du
     * module. Pas par l'API : l'action ne fait qu'ouvrir une page.
     */
    public static function getMassiveActions(string $itemtype): array {
        if (!in_array($itemtype, [Agent::class, PluginPrintgestionSonde::class], true) || isAPI() || !self::canUse()) {
            return [];
        }
        return [self::class . ':move' => "<i class='ti ti-arrows-exchange'></i>" . htmlspecialchars(__('Déplacer vers…', 'printgestion'), ENT_QUOTES, 'UTF-8')];
    }

    /**
     * Les sondes parmi des agents choisis dans une liste. Sans la couverture : un agent qui a seulement inventorié une
     * imprimante est dans la liste des sondes, mais n'a rien de Print Gestion à déplacer (l'action le dit ainsi).
     *
     * @return int[]
     */
    private static function probesAmong(array $agents_ids): array {
        return array_values(array_intersect(self::parseIds($agents_ids), PluginPrintgestionProbe::getProbeAgentIds([])));
    }

    /** Fenêtre de l'action : la cible, et le bouton qui mène à l'aperçu. Sans sonde, ou au-delà de MAX_PROBES : pas de bouton. */
    public static function showMassiveActionsSubForm(MassiveAction $ma): bool {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $chosen = [];
        foreach ($ma->getItems() as $ids) {
            $chosen = array_merge($chosen, array_keys($ids));
        }
        $probes = self::probesAmong($chosen);
        if ($probes === [] || count($probes) > self::MAX_PROBES) {
            echo PluginPrintgestionUi::statusLine('warning', $probes === []
                ? __('Rien à déplacer : aucun agent choisi n\'a de raccordement, de tâche ou de script de sonde Print Gestion.', 'printgestion')
                : self::tooManyText());
            return true;
        }
        $others = count($chosen) - count($probes);
        echo "<label class='form-label'>" . $esc(sprintf(_n('Déplacer %d sonde vers', 'Déplacer %d sondes vers', count($probes), 'printgestion'), count($probes))) . '</label>'
            . "<div class='mb-2'>" . Entity::dropdown(['name' => 'target', 'value' => -1, 'display_emptychoice' => true, 'used' => [0], 'display' => false]) . '</div>'
            . ($others > 0 ? "<p class='text-muted small mb-2'>" . $esc(sprintf(_n('%d agent laissé de côté : ni raccordement, ni tâche, ni script de sonde Print Gestion.', '%d agents laissés de côté : ni raccordement, ni tâche, ni script de sonde Print Gestion.', $others, 'printgestion'), $others)) . '</p>' : '')
            . Html::submit(__('Voir ce qui sera fait', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary', 'icon' => 'ti ti-eye']);
        return true;
    }

    /**
     * Rien n'est fait ici : la page d'aperçu s'ouvre avec les sondes et la cible. Redirection directe, avant que GLPI
     * n'annonce « Opération réussie » pour un geste qui n'a pas commencé (front/massiveaction.php le fait pour tout
     * retour normal, quel que soit le résultat noté).
     */
    public static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids): void {
        Html::redirect(self::getMoveUrl(array_slice(self::probesAmong($ids), 0, self::MAX_PROBES + 1), max(0, (int) ($ma->getInput()['target'] ?? 0))));
    }

    // ── Écrans ────────────────────────────────────────────────────────────────

    /**
     * Page du déplacement d'une sonde ou de plusieurs : suivi si le geste est interrompu (ou demandé), aperçu sinon.
     *
     * @param int     $ignored agents choisis dans une liste et laissés de côté (pas des sondes, ou hors des droits)
     * @param ?string $new_tag null : garder le TAG ; sinon en changer ('' : celui que la page propose)
     */
    public static function showPage(int|array $agents_id, int $target, bool $followup, int $ignored = 0, ?string $new_tag = null): void {
        $agents = [];
        foreach (self::parseIds($agents_id) as $id) {
            $agent = new Agent();
            if ($agent->getFromDB($id)) {
                $agents[$id] = $agent;
            }
        }
        if ($agents === []) {
            echo PluginPrintgestionUi::emptyState(__('Sonde introuvable.', 'printgestion'));
            return;
        }
        $interrupted = [];
        foreach (array_keys($agents) as $id) {
            $state = self::readState($id);
            if ($state === null || (!empty($state['finished']) && !$followup)) {
                continue;
            }
            if (array_diff_key($agents, self::gesture($state)) === []) {
                self::showFollowUp($state);
                return;
            }
            if (empty($state['finished'])) {
                $interrupted[$id] = $state;
            }
        }
        self::showPreview($agents, $target, $interrupted, $ignored, $new_tag);
    }

    private static function statusStyle(string $status): array {
        return match ($status) {
            'done'    => ['ti-circle-check', 'text-success', __('Fait', 'printgestion')],
            'already' => ['ti-circle-check', 'text-muted', __('Rien à faire', 'printgestion')],
            'todo'    => ['ti-circle-arrow-right', 'text-muted', __('À faire', 'printgestion')],
            'blocked' => ['ti-ban', 'text-danger', __('Bloqué', 'printgestion')],
            'error'   => ['ti-alert-octagon', 'text-danger', __('Erreur', 'printgestion')],
            default   => ['ti-circle-dashed', 'text-muted', __('En attente', 'printgestion')],
        };
    }

    /**
     * Une ligne : icône d'état, titre, résumé, et un chevron qui ouvre le détail. <details> natif (clavier, lecteur
     * d'écran, sans script) ; sans détail, une ligne simple.
     */
    private static function foldHtml(string $status, string $title, string $summary, string $body, bool $open, string $note = ''): string {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        [$icon, $color, $label] = self::statusStyle($status);
        $head = "<i class='ti {$icon} {$color} fs-2' role='img' title='" . $esc($label) . "' aria-label='" . $esc($label) . "'></i>"
            . "<span class='fw-bold text-nowrap'>" . $esc($title) . "</span>"
            . "<span class='text-muted text-truncate' title='" . $esc($summary) . "'>" . $esc($summary) . "</span>"
            . "<span class='ms-auto small text-muted text-nowrap'>" . $esc(in_array($status, ['already', 'blocked', 'error'], true) ? $label : $note) . "</span>";
        if ($body === '') {
            return "<div class='list-group-item pg-fold d-flex align-items-center gap-2'>{$head}<i class='ti pg-fold-chevron'></i></div>";
        }
        return "<details class='list-group-item pg-fold'" . ($open ? ' open' : '') . "><summary class='d-flex align-items-center gap-2'>{$head}<i class='ti ti-chevron-down pg-fold-chevron'></i></summary>"
            . "<div class='pg-fold-body'>{$body}</div></details>";
    }

    /** Texte entre un liseré : rouge pour ce qui bloque, orange pour ce qu'il faut savoir avant de lancer. */
    private static function noteHtml(string $level, string $text): string {
        [$icon, $color] = $level === 'error' ? ['ti-hand-stop', 'danger'] : ['ti-alert-triangle', 'warning'];
        return "<div class='border-start border-3 border-{$color} ps-2 my-2 small'><i class='ti {$icon} text-{$color} me-1'></i>" . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "</div>";
    }

    /**
     * Une étape de l'aperçu ou du suivi : ouverte d'office si elle bloque ou si elle est en erreur, repliée sinon.
     *
     * @param array  $names noms complets d'entité => noms courts (shortNames)
     * @param string $extra HTML ajouté sous les blocages (bouton)
     */
    private static function stepHtml(int $n, string $status, string $summary, array $lines, array $blockers, array $names, string $extra = '', ?string $at = null): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $open = in_array($status, ['blocked', 'error'], true);
        $body = '';
        if ($status === 'error') {
            $blockers = array_merge([$summary], array_map([self::class, 'lineText'], $lines));
            $summary  = '';
            $lines    = [];
        }
        foreach ($blockers as $blocker) {
            $body .= self::noteHtml('error', strtr($blocker, $names));
        }
        $body .= $extra;
        if ($lines !== []) {
            $body .= "<ul class='small mb-0" . ($n === self::STEP_RANGES && count($lines) > 6 ? ' pg-fold-columns' : '') . "'>";
            foreach ($lines as $line) {
                $title = is_array($line) ? (string) ($line['title'] ?? '') : '';
                $body .= $title !== '' ? "<li title='" . $esc($title) . "'>" . $esc(self::lineText($line)) . "</li>" : '<li>' . $esc(strtr(self::lineText($line), $names)) . '</li>';
            }
            $body .= '</ul>';
        }
        return self::foldHtml($status, $n . '. ' . self::stepLabel($n), strtr($summary, $names), $body, $open, $at !== null && $at !== '' ? (string) Html::convDateTime($at) : '');
    }

    /** Noms complets d'entité => noms courts (la fin du chemin) ; rien quand deux entités finiraient par le même. */
    private static function shortNames(array $names): array {
        $short = [];
        foreach (array_unique($names) as $name) {
            $at           = strrpos($name, ' > ');
            $short[$name] = $at === false ? $name : substr($name, $at + 3);
        }
        return count(array_unique($short)) === count($short) ? $short : [];
    }

    /** « départ → cible » en noms courts, le chemin complet en bulle. */
    private static function routeHtml(array $sources, string $target, array $names): string {
        $name = static function (string $full) use ($names): string {
            $title = htmlspecialchars($full, ENT_QUOTES, 'UTF-8');
            return "<span title='{$title}' data-bs-toggle='tooltip'>" . htmlspecialchars($names[$full] ?? $full, ENT_QUOTES, 'UTF-8') . '</span>';
        };
        return "<div class='fs-2 fw-bold'>" . implode(', ', array_map($name, array_values(array_unique($sources)))) . " <i class='ti ti-arrow-right text-muted mx-1'></i> " . $name($target) . '</div>';
    }

    /** « 1 ordinateur · 18 plages · 2 tâches · 34 imprimantes retrouvées », d'après des plans ou des états. Un objet commun à deux sondes compte une fois. */
    private static function countsText(array $items): string {
        $computers = $ranges = $tasks = $printers = [];
        foreach ($items as $item) {
            $todo       = static fn(array $list): array => array_filter($list, static fn(array $row): bool => !empty($row['todo']));
            $computers += (int) $item['computers_id'] > 0 ? [(int) $item['computers_id'] => true] : [];
            $ranges    += $todo((array) $item['ranges']);
            $tasks     += $todo((array) $item['tasks']);
            $printers  += array_flip((array) ($item['printers'] ?? []));
        }
        $count = static fn(array $list, string $text): array => $list !== [] ? [sprintf($text, count($list))] : [];
        return implode(' · ', array_merge(
            $count($computers, _n('%d ordinateur', '%d ordinateurs', count($computers), 'printgestion')),
            $count($ranges, _n('%d plage', '%d plages', count($ranges), 'printgestion')),
            $count($tasks, _n('%d tâche', '%d tâches', count($tasks), 'printgestion')),
            $count($printers, _n('%d imprimante retrouvée', '%d imprimantes retrouvées', count($printers), 'printgestion'))
        ));
    }

    /** Avertissements : l'orange d'abord, toujours visible ; les informations ensuite, repliées au-delà de trois. */
    private static function warningsHtml(array $warnings, array $names): string {
        $orange = $infos = '';
        $count  = 0;
        foreach ($warnings as [$level, $text]) {
            if ($level === 'warning') {
                $orange .= self::noteHtml('warning', strtr($text, $names));
            } else {
                $count++;
                $infos .= "<div class='small text-muted my-1'><i class='ti ti-info-circle me-1'></i>" . htmlspecialchars(strtr($text, $names), ENT_QUOTES, 'UTF-8') . '</div>';
            }
        }
        return $orange . ($count > 3
            ? "<details class='pg-fold mt-2'><summary class='small text-muted'>" . htmlspecialchars(sprintf(__('%d informations', 'printgestion'), $count), ENT_QUOTES, 'UTF-8') . " <i class='ti ti-chevron-down pg-fold-chevron'></i></summary>{$infos}</details>"
            : $infos);
    }

    /** Avertissements de tout le geste, chacun une fois : sans nom quand il vaut pour toutes les sondes, sinon avec leurs noms. */
    private static function groupWarnings(array $group): array {
        $by_text = [];
        foreach ($group['plans'] as $plan) {
            foreach ($plan['warnings'] as [$level, $text]) {
                $by_text[$text] = ['level' => $level, 'names' => array_merge($by_text[$text]['names'] ?? [], [self::stateName($plan)])];
            }
        }
        $out = [];
        foreach ($by_text as $text => $warning) {
            $some  = count($warning['names']) < count($group['plans']);
            $out[] = [$warning['level'], ($some ? implode(', ', $warning['names']) . ' : ' : '') . $text];
        }
        return $out;
    }

    /** En-tête de la carte : titre, badge du suivi, aide, retour à la sonde (ou à la liste). */
    /** Page ouverte dans le menu d'une sonde (showInMenu()). */
    private static bool $in_menu = false;

    /** Page du déplacement d'une seule sonde : dans l'en-tête et le menu de cette sonde, comme ses autres parties. */
    public static function showInMenu(int $agents_id, int $target, bool $followup, int $ignored = 0, ?string $new_tag = null): void {
        $agent = new Agent();
        if (!$agent->getFromDB($agents_id)) {
            echo PluginPrintgestionUi::emptyState(__('Sonde introuvable.', 'printgestion'));
            return;
        }
        self::$in_menu = true;
        PluginPrintgestionAgentsetting::showMovePage($agent, static fn() => self::showPage($agents_id, $target, $followup, $ignored, $new_tag));
        self::$in_menu = false;
    }

    private static function headerHtml(string $title, string $extra = ''): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        // Une seule sonde : la page a déjà son en-tête et son menu, un retour n'aurait rien à dire.
        $back = self::$in_menu ? '' : "<a class='btn btn-sm btn-ghost-secondary' href='" . $esc(PluginPrintgestionAgentsetting::getPageURL()) . "'><i class='ti ti-arrow-left me-1'></i>" . $esc(__('Sondes', 'printgestion')) . "</a>";
        return "<div class='card-header d-flex flex-wrap align-items-center gap-2'><h3 class='card-title mb-0'>" . $esc($title) . "</h3>{$extra}"
            . "<div class='ms-auto d-flex gap-2'>{$back}"
            . PluginPrintgestionUi::infoButton(__('Ce que fait le déplacement', 'printgestion'), self::explainHtml(), true) . "</div></div>";
    }

    /** Champs cachés des sondes du geste : agents_id, ou agents_id[] quand elles sont plusieurs. */
    private static function idsHidden(array $ids): string {
        return Html::hidden('agents_id', ['value' => count($ids) === 1 ? (int) reset($ids) : array_values($ids)]);
    }

    /**
     * @param array<int, Agent> $agents      sondes du geste
     * @param array             $interrupted celles dont un autre déplacement est interrompu (agents_id => état)
     */
    private static function showPreview(array $agents, int $target, array $interrupted, int $ignored, ?string $new_tag): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ids     = array_keys($agents);
        $sources = array_map(static fn(Agent $agent): int => self::detectSource($agent), $agents);
        $state   = count($ids) === 1 ? self::readState($ids[0]) : null;
        $title   = self::moveTitle(array_map(static fn(Agent $agent): string => self::pcName($agent->fields), $agents));

        echo "<div class='card mb-3'>" . self::headerHtml($title) . "<div class='card-body'>";
        if ($ignored > 0) {
            echo "<p class='text-muted small mb-2'><i class='ti ti-info-circle me-1'></i>" . $esc(sprintf(_n('%d agent choisi laissé de côté : pas une sonde de Print Gestion, ou hors de vos droits.', '%d agents choisis laissés de côté : pas des sondes de Print Gestion, ou hors de vos droits.', $ignored, 'printgestion'), $ignored)) . "</p>";
        }
        $access = self::activeAccess($sources);
        if ($access !== self::ACCESS_OK) {
            echo $access === self::ACCESS_ACTIVE
                ? self::activeEntityHtml(array_merge($sources, $target > 0 && self::entityExists($target) && self::activeAccess([$target]) !== self::ACCESS_NO ? [$target] : []))
                : PluginPrintgestionUi::statusLine('error', __('Une partie de la sonde (TAG, plages, tâches ou raccordement) est dans une entité hors de vos droits : demandez à quelqu\'un qui voit les deux entités.', 'printgestion'));
            echo "</div></div>";
            return;
        }
        if (count($ids) > self::MAX_PROBES) {
            echo PluginPrintgestionUi::statusLine('error', self::tooManyText()) . "</div></div>";
            return;
        }
        $proposed = $target <= 0 && count($ids) === 1 ? self::proposedTargetFor($ids[0], $sources[$ids[0]]) : 0;
        $target   = $proposed > 0 ? $proposed : $target;
        // Entité hors des droits (adresse de la page modifiée) : son nom n'est pas montré.
        $chooser  = self::chooserHtml($sources, self::activeAccess([$target]) === self::ACCESS_NO ? 0 : $target);
        if ($proposed > 0) {
            $chooser .= "<p class='text-muted small mt-2 mb-0'><i class='ti ti-bulb me-1'></i>" . $esc(__('Cible proposée d\'office : l\'entité où sont toutes les imprimantes « Dans une autre entité » de la sonde.', 'printgestion')) . "</p>";
        }
        $last = $state !== null && !empty($state['finished'])
            ? "<p class='text-muted small mt-2 mb-0'><i class='ti ti-history me-1'></i>" . $esc(sprintf(__('Dernier déplacement : vers « %1$s », le %2$s.', 'printgestion'),
                self::visibleName((int) $state['target'], (string) $state['target_name']), Html::convDateTime((string) $state['finished'])))
                . " <a href='" . $esc(self::getFollowUpUrl($ids[0])) . "'>" . $esc(__('Voir le suivi', 'printgestion')) . "</a></p>"
            : '';

        // Ce qui empêche même l'aperçu : la cible, ou un déplacement resté en plan.
        $refusal = match (true) {
            $target <= 0                                => $last,
            !self::entityExists($target)                => PluginPrintgestionUi::statusLine('error', __('Entité cible introuvable : choisissez-en une autre.', 'printgestion')),
            !Session::haveAccessToEntity($target)       => self::inProfile($target)
                ? self::activeEntityHtml(array_merge($sources, [$target]))
                : PluginPrintgestionUi::statusLine('error', __('Entité cible hors de vos droits : choisissez-en une autre.', 'printgestion')),
            array_diff($sources, [$target]) === []      => PluginPrintgestionUi::emptyState(count($ids) === 1
                ? __('La sonde est déjà rangée dans cette entité : rien à déplacer.', 'printgestion')
                : __('Ces sondes sont déjà rangées dans cette entité : rien à déplacer.', 'printgestion')),
            $interrupted !== []                         => implode('', array_map(static fn(array $s): string => PluginPrintgestionUi::statusRow('warning',
                sprintf(__('%s : déplacement interrompu, à reprendre ou à oublier d\'abord.', 'printgestion'), self::stateName($s)),
                "<a class='btn btn-sm btn-outline-warning' href='" . $esc(self::getFollowUpUrl((int) $s['agents_id'])) . "'>" . $esc(__('Voir le suivi', 'printgestion')) . '</a>'), $interrupted)),
            default                                     => '',
        };
        if ($target <= 0 || $refusal !== '') {
            echo $chooser . $refusal . "</div></div>";
            return;
        }

        $group = self::buildGroup($ids, $target, $new_tag);
        $offer = self::changeOffer($ids, $target);
        $plans = $group['plans'];
        $first = reset($plans);
        $names = self::shortNames(array_merge(array_column($plans, 'source_name'), [$first['target_name']]));
        echo "<div class='d-flex flex-wrap align-items-center gap-3'><div>" . self::routeHtml(array_column($plans, 'source_name'), $first['target_name'], $names)
            . "<div class='text-muted'>" . $esc(self::countsText($plans)) . "</div></div>" . self::launchHtml($group, $ids, $names[$first['target_name']] ?? $first['target_name']) . "</div>"
            . "<details class='pg-fold mt-2'><summary class='small text-muted'>" . $esc(__('Changer de cible', 'printgestion')) . " <i class='ti ti-chevron-down pg-fold-chevron'></i></summary><div class='mt-2'>{$chooser}</div></details>" . $last . self::tagChoiceHtml($group, $ids, $offer);

        $rights = array_unique(array_merge(...array_values(array_column($plans, 'rights'))));
        foreach ($rights as $right) {
            echo self::noteHtml('error', strtr(sprintf(__('Droit manquant — %s', 'printgestion'), $right), $names));
        }
        foreach ($group['blockers'] as $blocker) {
            echo self::noteHtml('error', $blocker);
        }
        // Ce qui bloque en gardant le TAG se lève souvent en en changeant : le proposer là où c'est écrit.
        $change = $group['offer'] && $offer['reason'] === ''
            ? "<a class='btn btn-sm btn-outline-primary mt-1 mb-2' href='" . $esc(self::getMoveUrl($ids, $target, '')) . "'><i class='ti ti-tag me-1'></i>"
                . $esc($offer['target'] ? sprintf(__('Prendre plutôt le TAG « %s » de la cible', 'printgestion'), $offer['tag']) : __('Changer plutôt de TAG', 'printgestion')) . '</a>'
            : '';
        if ($change !== '' && !in_array(true, array_column($plans, 'offer'), true)) {
            echo $change;
        }
        if ($group['there'] !== []) {
            echo "<div class='small my-2'><i class='ti ti-circle-check text-muted me-1'></i>" . $esc(sprintf(_n('Déjà dans la cible, laissée où elle est : %s.', 'Déjà dans la cible, laissées où elles sont : %s.', count($group['there']), 'printgestion'), implode(', ', $group['there']))) . "</div>";
        }
        echo self::warningsHtml(self::groupWarnings($group), $names) . "</div><div class='list-group list-group-flush border-top'>";
        foreach ($plans as $id => $plan) {
            $rows = '';
            foreach ($plan['steps'] as $n => $step) {
                $add   = (int) $n === self::STEP_TAG && $plan['add'] !== []
                    ? "<a class='btn btn-sm btn-primary mt-1 mb-2' href='" . $esc(self::getMoveUrl(self::parseIds(array_merge($ids, $plan['add'])), $target)) . "'><i class='ti ti-plus me-1'></i>"
                        . $esc(_n('L\'ajouter', 'Les ajouter', count($plan['add']), 'printgestion')) . '</a> '
                    : '';
                $add  .= (int) $n === self::STEP_TAG && $plan['offer'] ? $change : '';
                $rows .= self::stepHtml((int) $n, $step['status'], $step['summary'], $step['lines'], $step['blockers'], $names, $add);
            }
            $blocked = in_array('blocked', array_column($plan['steps'], 'status'), true);
            echo count($plans) === 1 ? $rows
                : self::foldHtml($blocked ? 'blocked' : 'todo', self::memberName($plan), self::countsText([$plan]), "<div class='list-group list-group-flush'>{$rows}</div>", $blocked);
        }
        echo "</div></div>";
    }

    /** Choix de la cible : formulaire GET, la page se recalcule ; rien n'est fait avant le bouton de lancement. */
    private static function chooserHtml(array $sources, int $target): string {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $from    = array_values(array_unique($sources));
        // Des sondes de plusieurs entités peuvent se retrouver dans l'une d'elles : celles qui y sont déjà sont écartées.
        $used    = count($from) === 1 ? [$from[0], 0] : [0];
        return "<form method='get' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/probemove.php') . "' class='row g-2 align-items-end'>" . self::idsHidden(array_keys($sources))
            . "<div class='col-md-4'><label class='form-label'>" . $esc(__('Depuis', 'printgestion')) . "</label><div class='form-control-plaintext fw-bold'>" . $esc(implode(', ', array_map([self::class, 'entityName'], $from))) . "</div></div>"
            . "<div class='col-md-5'><label class='form-label'>" . $esc(__('Vers', 'printgestion')) . "</label>"
            . Entity::dropdown(['name' => 'target', 'value' => $target > 0 ? $target : -1, 'display_emptychoice' => true, 'width' => '100%', 'used' => $used, 'display' => false])
            . "</div><div class='col-auto'><button type='submit' class='btn btn-outline-primary'><i class='ti ti-eye me-1'></i>" . $esc(__('Voir ce qui sera fait', 'printgestion')) . "</button></div></form>";
    }

    /**
     * « Garder le TAG » (d'office) ou « Changer de TAG » : formulaire GET, l'aperçu se refait. Rien à choisir quand la sonde
     * envoie déjà le TAG de la cible.
     *
     * @param array $offer changeOffer()
     */
    private static function tagChoiceHtml(array $group, array $ids, array $offer): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $tags = array_unique(array_map('mb_strtolower', array_column(array_column($group['plans'], 'tag'), 'value')));
        $sent = (string) (reset($group['plans'])['tag']['value'] ?? '');
        $on   = $group['new_tag'] !== null;
        if (!$on && !$group['offer'] && $offer['target'] && count($tags) === 1 && strcasecmp($sent, $offer['tag']) === 0) {
            return '';
        }
        // Choix ou TAG modifié : l'aperçu se refait, et le bouton de lancement, qui vaut pour l'ancien, se ferme tout de suite.
        // « autocomplete » : le navigateur ne remet pas l'ancien choix au retour sur la page, à côté d'un aperçu qui dit l'autre.
        $close  = "var b=document.getElementById('pg-move-launch');if(b){b.disabled=true;}";
        $choice = static fn(string $value, bool $checked, bool $disabled, string $label, string $hint): string => "<div class='form-check mb-1'>"
            . "<input class='form-check-input' type='radio' name='tag_choice' id='pg-tag-{$value}' value='{$value}' onchange=\"{$close}this.form.submit();\"" . ($checked ? ' checked' : '') . ($disabled ? ' disabled' : '') . ">"
            . "<label class='form-check-label d-inline' for='pg-tag-{$value}'>" . $esc($label) . '</label>' . PluginPrintgestionUi::hint($hint) . '</div>';
        $closed = !$on && $offer['reason'] !== '';
        $html   = "<form method='get' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/probemove.php') . "' class='mt-3' autocomplete='off'>" . self::idsHidden($ids) . Html::hidden('target', ['value' => $group['target']])
            . $choice('keep', !$on, false, match (true) {
                count($tags) > 1 => __('Garder leurs TAG', 'printgestion'),
                $sent === ''     => __('Garder le TAG (aucun)', 'printgestion'),
                default          => sprintf(__('Garder le TAG « %s »', 'printgestion'), $sent),
            }, __('Le TAG part avec la sonde : l\'entité de départ n\'en a plus.', 'printgestion'))
            . $choice('change', $on, $closed, $offer['target'] ? sprintf(__('Prendre le TAG de la cible « %s »', 'printgestion'), $offer['tag']) : __('Changer de TAG', 'printgestion'),
                __('La sonde reçoit le nouveau TAG par son script, au prochain passage (30 minutes au plus). L\'entité de départ garde le sien s\'il sert encore à d\'autres PC ; sinon il est retiré.', 'printgestion'));
        if ($closed) {
            $html .= "<div class='text-muted small ms-4'><i class='ti ti-ban me-1'></i>" . $esc($offer['reason']) . '</div>';
        } elseif ($on && !$offer['target']) {
            $html .= "<div class='d-flex flex-wrap gap-2 ms-4'><input type='text' class='form-control w-auto' name='new_tag' maxlength='100' pattern='[A-Za-z0-9][A-Za-z0-9._\\-]*' required value='" . $esc($group['new_tag'])
                . "' aria-label='" . $esc(__('Nouveau TAG', 'printgestion')) . "' oninput=\"{$close}\">"
                . "<button type='submit' class='btn btn-outline-primary'><i class='ti ti-eye me-1'></i>" . $esc(__('Voir ce qui sera fait', 'printgestion')) . '</button></div>';
        }
        return $html . '</form>';
    }

    /** Un bouton, une action : lancer exactement ce qui est affiché (empreinte revérifiée au clic). */
    private static function launchHtml(array $group, array $ids, string $target_name): string {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $count = count($group['plans']);
        $label = "<i class='ti ti-arrows-exchange me-1'></i>" . $esc($count > 1 ? sprintf(__('Déplacer les %d sondes', 'printgestion'), $count) : __('Déplacer la sonde', 'printgestion'));
        if (!$group['can_run']) {
            return "<div class='ms-auto text-end'><button type='button' class='btn btn-primary' disabled>{$label}</button><div class='text-muted small mt-1'>" . $esc(__('Levez d\'abord ce qui bloque.', 'printgestion')) . "</div></div>";
        }
        $question = $count > 1
            ? sprintf(__('Déplacer %1$d sondes vers « %2$s » ? Elles passent l\'une après l\'autre ; à la première erreur, tout s\'arrête et l\'étape se reprend.', 'printgestion'), $count, $target_name)
            : sprintf(__('Déplacer la sonde vers « %s » ? Les étapes s\'enchaînent ; à la première erreur, tout s\'arrête et l\'étape se reprend.', 'printgestion'), $target_name);
        $choice = '';
        if ($group['new_tag'] !== null) {
            $question .= ' ' . sprintf(__('Nouveau TAG : « %s ».', 'printgestion'), $group['new_tag']);
            $choice    = Html::hidden('tag_choice', ['value' => 'change']) . Html::hidden('new_tag', ['value' => $group['new_tag']]);
        }
        return "<form method='post' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/probemove.php') . "' class='ms-auto d-flex align-items-center'>"
            . self::idsHidden($ids) . Html::hidden('target', ['value' => $group['target']]) . Html::hidden('plan', ['value' => $group['signature']]) . $choice
            . "<button type='submit' id='pg-move-launch' name='start' value='1' class='btn btn-primary' data-pg-submit-once='1' onclick=\"return confirm(" . $esc(json_encode($question, JSON_UNESCAPED_UNICODE)) . ");\">{$label}</button>"
            . PluginPrintgestionUi::hint(__('Chaque étape est relue dans la base après coup. À la première erreur, tout s\'arrête ; l\'étape se reprend d\'un bouton, une fois la cause levée.', 'printgestion'))
            . Html::closeForm(false);
    }

    /** Fenêtre « i » : ce que fait le déplacement, et les réglages du transfert natif. */
    private static function explainHtml(): string {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        return '<p>' . $esc(__('GLPI Inventory ne relève que les imprimantes de l\'entité de la plage IP, ou de ses entités parentes. Une sonde installée depuis une entité, pour des imprimantes rangées dans une autre, ne relève donc rien : il faut déplacer la sonde avec tout ce qui la fait fonctionner.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('Ordre : le TAG (les prochains inventaires du PC iront dans la cible), l\'ordinateur et l\'agent, les plages IP, les tâches, les données de Print Gestion, puis la relance. Chaque étape reconnaît ce qui est déjà fait, relit la base, et tout s\'arrête à la première erreur.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('Changer de TAG : la sonde prend celui de la cible, ou un nouveau. Son script le pose sur le PC au prochain passage (30 minutes au plus). D\'ici là, GLPI reconnaît la sonde à l\'identifiant de son agent et range ce qu\'elle envoie dans la cible ; les autres PC au même TAG ne changent pas. Une fois le nouveau TAG reçu, l\'ancien peut servir à une autre entité.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('Transfert natif de l\'ordinateur : historique, composants, disques, ports et liens réseau, réservations, informations financières et lieu sont gardés ; les tickets automatiques de la sonde suivent le PC. Contrats, documents, certificats et tickets venus d\'ailleurs, logiciels et appareils branchés à la main bloquent l\'étape : le transfert les supprimerait ou les emporterait. Les liens que l\'inventaire a posés (logiciels, écrans) sont retirés, puis remis par l\'inventaire suivant, sauf les logiciels d\'un PC sonde, que son inventaire allégé ne remonte plus.', 'printgestion')) . '</p>'
            . '<p>' . $esc(__('Non copiés : les rythmes de relevé, qui sont des réglages d\'entité.', 'printgestion')) . '</p>';
    }

    /** Suivi d'un geste, à partir de l'état de l'une de ses sondes : ce qui est fait, ce qui reste, et où reprendre. */
    private static function showFollowUp(array $state): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $page    = PLUGIN_PRINTGESTION_WEBDIR . '/front/probemove.php';
        $states  = self::gesture($state);
        $ids     = array_keys($states);
        $waiting = array_filter($states, static fn(array $s): bool => empty($s['finished']));
        $current = $waiting !== [] ? reset($waiting) : null;
        $next    = (int) ($current['next'] ?? 0);
        $several = count($states) > 1;
        $source  = array_map(static fn(array $s): string => self::visibleName((int) $s['source'], (string) $s['source_name']), $states);
        $target  = self::visibleName((int) $state['target'], (string) $state['target_name']);
        $names   = self::shortNames(array_merge(array_values($source), [$target]));
        [$badge_text, $badge_class] = match (true) {
            $current === null                   => [sprintf(__('Terminé le %s', 'printgestion'), Html::convDateTime(max(array_column($states, 'finished')))), 'bg-green text-green-fg'],
            (int) ($current['failed'] ?? 0) > 0 => [sprintf(__('Arrêté à l\'étape %d', 'printgestion'), $next), 'bg-red text-red-fg'],
            default                             => [sprintf(__('Interrompu avant la fin de l\'étape %d', 'printgestion'), $next), 'bg-orange text-orange-fg'],
        };
        $title = $several ? sprintf(__('Déplacement de %d sondes', 'printgestion'), count($states)) : sprintf(__('Déplacement de la sonde %s', 'printgestion'), self::stateName($state));

        echo "<div class='card mb-3'>" . self::headerHtml($title, "<span class='badge {$badge_class}'>" . $esc($badge_text) . "</span>") . "<div class='card-body'>";
        if ($current !== null && self::activeAccess(array_merge(array_column($waiting, 'source'), [(int) $state['target']])) === self::ACCESS_ACTIVE) {
            echo self::activeEntityHtml(array_merge(array_column($waiting, 'source'), [(int) $state['target']]));
        }
        $users_id = (int) ($state['users_id'] ?? 0);
        echo "<div class='d-flex flex-wrap align-items-center gap-3'><div>" . self::routeHtml(array_values($source), $target, $names)
            . "<div class='text-muted'>" . $esc(self::countsText($states)) . "</div>"
            . "<div class='text-muted small'>" . $esc(sprintf(__('Lancé le %1$s par %2$s.', 'printgestion'), Html::convDateTime((string) $state['started']), $users_id > 0 ? getUserName($users_id) : '—')) . "</div></div>";
        if ($current !== null) {
            // Boutons seulement sur une sonde que la page ouvrirait (droits, toujours une sonde) : sinon, « page introuvable ».
            $agents_id = (int) $current['agents_id'];
            $usable    = array_values(array_filter(array_keys($waiting), static fn(int $id): bool => self::canOpen($id) || self::blockedByActiveEntity($id)));
            $lost      = self::lostEntity($waiting);
            $resumable = !$lost && in_array($agents_id, $usable, true);
            echo "<div class='ms-auto d-flex flex-wrap align-items-center gap-2'>";
            if ($resumable) {
                echo "<form method='post' action='" . $esc($page) . "' class='d-inline'>" . Html::hidden('agents_id', ['value' => $agents_id]) . Html::hidden('step', ['value' => $next])
                    . "<button type='submit' name='resume' value='1' class='btn btn-primary' data-pg-submit-once='1'><i class='ti ti-player-play me-1'></i>"
                    . $esc(sprintf(__('Reprendre à l\'étape %d', 'printgestion'), $next)) . "</button>" . Html::closeForm(false);
            }
            if ($usable !== [] && self::agentsAccess(array_keys($waiting)) !== self::ACCESS_NO) {
                echo "<form method='post' action='" . $esc($page) . "' class='d-inline'>" . Html::hidden('agents_id', ['value' => $resumable ? $agents_id : $usable[0]])
                    . "<button type='submit' name='forget' value='1' class='btn btn-outline-secondary' onclick=\"return confirm("
                    . $esc(json_encode(__('Oublier ce déplacement ? Rien n\'est défait : les objets restent où ils sont.', 'printgestion'), JSON_UNESCAPED_UNICODE)) . ");\">"
                    . "<i class='ti ti-eraser me-1'></i>" . $esc(__('Oublier', 'printgestion')) . "</button>" . Html::closeForm(false)
                    . PluginPrintgestionUi::hint(__('Pour repartir d\'un nouvel aperçu (autre cible, situation changée). Rien n\'est défait : les étapes faites le restent.', 'printgestion'));
            }
            echo "</div>";
        }
        echo "</div>" . ($current !== null && !$resumable
            ? self::noteHtml('warning', $lost && $usable !== []
                ? __('Reprise impossible : une entité de ce déplacement a été supprimée. Oubliez-le, puis refaites l\'aperçu.', 'printgestion')
                : __('Reprise impossible d\'ici : la sonde arrêtée est hors de vos droits, ou n\'est plus une sonde de Print Gestion.', 'printgestion')) : '')
            . "</div><div class='list-group list-group-flush border-top'>";
        foreach ($states as $id => $member) {
            $rows = '';
            for ($n = 1; $n <= self::STEPS; $n++) {
                $step  = $member['steps'][$n] ?? [];
                $rows .= self::stepHtml($n, (string) ($step['status'] ?? 'pending'), (string) ($step['message'] ?? ''), (array) ($step['lines'] ?? []), [], $names, '', $step['at'] ?? null);
            }
            if (!$several) {
                echo $rows;
                continue;
            }
            // Une sonde d'une entité que l'utilisateur ne voit pas (geste d'un autre) : sa ligne, sans son nom. Une entité
            // quittée puis supprimée n'est plus dans aucun droit : la cible décide seule.
            $seen    = self::activeAccess(array_filter([(int) $member['source'], (int) $member['target']], static fn(int $e): bool => $e === (int) $member['target'] || self::entityExists($e))) !== self::ACCESS_NO;
            $stopped = $current !== null && $id === (int) $current['agents_id'] && ($next > 1 || (int) ($current['failed'] ?? 0) > 0);
            [$status, $summary] = match (true) {
                !empty($member['finished']) => ['done', self::countsText([$member])],
                $stopped                    => ['error', sprintf(__('étape %d', 'printgestion'), $next)],
                default                     => ['pending', self::countsText([$member])],
            };
            echo self::foldHtml($status, $seen ? self::memberName($member) : __('Sonde hors de vos droits', 'printgestion'), $summary,
                $seen && $status !== 'pending' ? "<div class='list-group list-group-flush'>{$rows}</div>" : '', $stopped, $status === 'pending' ? __('En attente', 'printgestion') : '');
        }
        echo "</div></div>";
        if ($current !== null) {
            return;
        }

        $rows = '';
        foreach ($states as $id => $member) {
            $agent = new Agent();
            // Transférée depuis dans une entité que l'utilisateur ne voit pas : ni son nom, ni ses contacts.
            if ($agent->getFromDB($id) && self::activeAccess([(int) $agent->fields['entities_id']]) !== self::ACCESS_NO) {
                $rows .= ($several ? "<div class='list-group-item px-0 text-muted small'>" . $esc(self::stateName($member)) . '</div>' : '') . implode('', self::waitingRows($agent, $member));
            }
        }
        $raccordements = array_merge(...array_values(array_map(static fn(array $s): array => (array) ($s['raccordements'] ?? []), $states)));
        echo "<div class='card mb-3'><div class='card-header d-flex align-items-center'><h3 class='card-title mb-0'>" . $esc(__('Ce qu\'il reste à attendre', 'printgestion')) . "</h3>"
            . ($raccordements !== [] ? PluginPrintgestionUi::hint(__('Après le passage de la sonde, « Vérifier le raccordement » met ses adresses à jour. GLPI le fait seul pendant les 24 heures qui suivent ce déplacement.', 'printgestion')) : '')
            . "<a class='btn btn-sm btn-outline-secondary ms-auto' href='" . $esc(self::getMoveUrl($ids)) . "'><i class='ti ti-arrows-exchange me-1'></i>" . $esc(__('Préparer un nouveau déplacement', 'printgestion')) . "</a>"
            . "</div><div class='card-body'><div class='list-group list-group-flush'>{$rows}</div></div></div>";
    }

    /** Ce qu'une sonde déplacée attend encore : son prochain contact, l'inventaire immédiat, les relevés préparés, ses raccordements. */
    private static function waitingRows(Agent $agent, array $state): array {
        global $DB;

        $esc       = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $agents_id = (int) $agent->getID();
        $rows = [];
        // Nouveau TAG de cette sonde : envoyé, puis reçu (avec sa date).
        $line = isset($state['tag']['new']) ? (PluginPrintgestionTagrename::getProbeLines([$agents_id], false)[$agents_id] ?? null) : null;
        if ($line !== null) {
            $rows[] = PluginPrintgestionUi::statusRow($line[0], $line[1], PluginPrintgestionUi::hint($line[2]));
        }
        $last = trim((string) ($agent->fields['last_contact'] ?? ''));
        if ($last !== '' && $last >= (string) $state['finished']) {
            $rows[] = PluginPrintgestionUi::statusRow('ok', sprintf(__('La sonde a contacté GLPI depuis le déplacement (le %s).', 'printgestion'), Html::convDateTime($last)));
        } else {
            $next_contact = PluginPrintgestionCollectsetup::getNextContact($agent);
            $rows[] = PluginPrintgestionUi::statusRow('info', $next_contact['deadline'] !== ''
                ? sprintf(__('Prochain contact de la sonde avec GLPI : au plus tard le %s.', 'printgestion'), Html::convDateTime($next_contact['deadline']))
                : __('La sonde n\'a encore jamais contacté GLPI.', 'printgestion'));
        }
        $command_id = (int) ($state['command_id'] ?? 0);
        if ($command_id > 0 && $DB->tableExists(PluginPrintgestionProbecommand::TABLE)) {
            $command = $DB->request(['SELECT' => ['status', 'date_sent', 'date_done', 'error'], 'FROM' => PluginPrintgestionProbecommand::TABLE, 'WHERE' => ['id' => $command_id]])->current();
            if (is_array($command)) {
                $rows[] = match ((string) $command['status']) {
                    PluginPrintgestionProbecommand::STATUS_PENDING => PluginPrintgestionUi::statusRow('info', __('« Inventaire immédiat » : en attente du prochain passage du script de sonde (trente minutes au plus).', 'printgestion')),
                    PluginPrintgestionProbecommand::STATUS_SENT    => PluginPrintgestionUi::statusRow('info', sprintf(__('« Inventaire immédiat » : remis au PC le %s.', 'printgestion'), Html::convDateTime((string) $command['date_sent']))),
                    PluginPrintgestionProbecommand::STATUS_DONE    => self::contactRow($agents_id, $command, $last),
                    default                                        => PluginPrintgestionUi::statusRow('warning', sprintf(__('« Inventaire immédiat » : non abouti (%s). La sonde se manifestera à son prochain contact.', 'printgestion'), (string) ($command['error'] ?? $command['status']))),
                };
            }
        }
        // Relevés des niveaux préparés par la relance : ceux d'après le repère de l'étape 6, pas les anciens restés en
        // attente (imprimantes que la sonde ne relève plus). Sans repère (déplacement plus ancien) : tous.
        $task_ids = array_values(array_unique(array_merge(
            array_map('intval', array_keys((array) ($state['tasks'] ?? []))),
            array_map('intval', (array) ($state['relaunched_tasks'] ?? []))
        )));
        if ($task_ids !== [] && self::inventoryPresent() && $DB->tableExists(self::JOBSTATES_TABLE) && class_exists('PluginGlpiinventoryTaskjobstate')) {
            $jobs = [];
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => self::JOBS_TABLE, 'WHERE' => ['plugin_glpiinventory_tasks_id' => $task_ids, 'method' => 'networkinventory']]) as $row) {
                $jobs[] = (int) $row['id'];
            }
            if ($jobs !== []) {
                $marked  = isset($state['jobstates_from']);
                $where   = ['plugin_glpiinventory_taskjobs_id' => $jobs, 'agents_id' => $agents_id] + ($marked ? ['id' => ['>', (int) $state['jobstates_from']]] : []);
                $waiting = countElementsInTable(self::JOBSTATES_TABLE, $where + ['state' => [PluginGlpiinventoryTaskjobstate::PREPARED, PluginGlpiinventoryTaskjobstate::SERVER_HAS_SENT_DATA, PluginGlpiinventoryTaskjobstate::AGENT_HAS_SENT_DATA]]);
                $total   = $marked ? countElementsInTable(self::JOBSTATES_TABLE, $where) : $waiting;
                $rows[]  = match (true) {
                    $waiting > 0 => PluginPrintgestionUi::statusRow('info', sprintf(_n('%d relevé préparé au déplacement, en attente du prochain contact de la sonde.', '%d relevés préparés au déplacement, en attente du prochain contact de la sonde.', $waiting, 'printgestion'), $waiting)),
                    $total > 0   => PluginPrintgestionUi::statusRow('ok', sprintf(_n('Relevé préparé au déplacement : fait (%d).', 'Relevés préparés au déplacement : faits (%d).', $total, 'printgestion'), $total)),
                    $marked      => PluginPrintgestionUi::statusRow('info', __('Aucun relevé préparé au déplacement : aucune imprimante à portée des plages pour l\'instant.', 'printgestion')),
                    default      => PluginPrintgestionUi::statusRow('ok', __('Aucun relevé en attente pour la sonde.', 'printgestion')),
                };
            }
        }
        // Raccordements déplacés : où en sont leurs adresses, et « Vérifier » (le geste de leur page, sans y aller).
        foreach (array_map('intval', $state['raccordements'] ?? []) as $id) {
            $racc = new PluginPrintgestionRaccordement();
            if (!$racc->getFromDB($id) || !Session::haveAccessToEntity((int) $racc->fields['entities_id'])) {
                continue;
            }
            $counts = $racc->getResultCounts();
            $level  = PluginPrintgestionRaccordement::hasWaiting($counts) ? 'info' : (!empty($counts['wrong_entity']) ? 'warning' : 'ok');
            $action = "<a class='btn btn-sm btn-ghost-secondary' href='" . $esc(PluginPrintgestionRaccordement::getPageURL($id)) . "'>" . $esc(__('Ouvrir', 'printgestion')) . "</a>";
            if (in_array((string) $racc->fields['status'], [PluginPrintgestionRaccordement::STATUS_TRIGGERED, PluginPrintgestionRaccordement::STATUS_CLOSED], true)) {
                $action = "<form method='post' action='" . $esc(PluginPrintgestionRaccordement::getPageURL()) . "' class='d-inline-flex gap-2'>"
                    . Html::hidden('id', ['value' => $id]) . Html::hidden('step', ['value' => 4])
                    . $action
                    . "<button type='submit' name='verify' value='1' class='btn btn-sm btn-outline-primary' data-pg-submit-once='1'><i class='ti ti-refresh me-1'></i>" . $esc(__('Vérifier le raccordement', 'printgestion')) . "</button>"
                    . Html::closeForm(false);
            }
            $rows[] = PluginPrintgestionUi::statusRow($level, sprintf(__('Raccordement n° %1$d : %2$s', 'printgestion'), $id, PluginPrintgestionRaccordement::formatCounts($counts)), $action);
        }
        return $rows;
    }

    /**
     * « Inventaire immédiat » que GLPI Agent a accepté : fait seulement si l'agent a contacté GLPI depuis. Sinon, au bout de
     * dix minutes, ce qu'il faut faire et la page de la sonde, où sont ses commandes.
     */
    private static function contactRow(int $agents_id, array $command, string $last_contact): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $date = Html::convDateTime((string) $command['date_done']);
        $hint = PluginPrintgestionUi::hint((string) (PluginPrintgestionProbecommand::getContactLabel($command, $last_contact)[2] ?? ''));
        return match (PluginPrintgestionProbecommand::contactState($command, $last_contact, time())) {
            'wait'   => PluginPrintgestionUi::statusRow('info', sprintf(__('« Inventaire immédiat » : accepté le %s, contact attendu.', 'printgestion'), $date), $hint),
            'silent' => PluginPrintgestionUi::statusRow('warning', sprintf(__('« Inventaire immédiat » : accepté le %s, aucun contact reçu depuis : envoyez « Relancer GLPI Agent ».', 'printgestion'), $date),
                "<a class='btn btn-sm btn-ghost-secondary' href='" . $esc(PluginPrintgestionAgentsetting::getPageURL($agents_id)) . "'>" . $esc(__('Ouvrir la sonde', 'printgestion')) . '</a>' . $hint),
            default  => PluginPrintgestionUi::statusRow('ok', sprintf(__('« Inventaire immédiat » : fait le %s.', 'printgestion'), $date)),
        };
    }

    /**
     * Bouton de la page d'une sonde (onglet « Sonde Print Gestion » de l'agent) : déplacer, ou reprendre un
     * déplacement interrompu. Rien sans les droits du geste ; montré aussi quand seule l'entité active manque (la
     * page dit d'en changer).
     */
    public static function getButtonHtml(int $agents_id): string {
        if (self::moveAccess($agents_id, 0) === self::ACCESS_NO) {
            return '';
        }
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $state = self::readState($agents_id);
        if ($state !== null && empty($state['finished'])) {
            $button = "<a class='btn btn-sm btn-outline-warning' href='" . $esc(self::getFollowUpUrl($agents_id)) . "'><i class='ti ti-player-play me-1'></i>"
                . $esc(__('Déplacement interrompu : reprendre', 'printgestion')) . "</a>";
        } else {
            $button = (self::hasOtherTarget($agents_id)
                    ? "<a class='btn btn-sm btn-outline-secondary' href='" . $esc(self::getMoveUrl($agents_id)) . "'><i class='ti ti-arrows-exchange me-1'></i>"
                        . $esc(__('Déplacer vers une autre entité…', 'printgestion')) . "</a>"
                    : '')
                . ($state !== null ? "<a class='btn btn-sm btn-ghost-secondary' href='" . $esc(self::getFollowUpUrl($agents_id)) . "'><i class='ti ti-history me-1'></i>" . $esc(__('Suivi du dernier déplacement', 'printgestion')) . "</a>" : '');
            if ($button === '') {
                return '';
            }
        }
        return "<div class='d-flex flex-wrap justify-content-end gap-2 mb-2'>" . $button . "</div>";
    }

    /**
     * Entrée « Déplacement » du menu d'une sonde : [adresse, interrompu]. Déplacement interrompu : son suivi ; sinon
     * l'aperçu d'un nouveau, ou le suivi du dernier quand il n'y a aucune autre entité où aller. Adresse vide : rien à
     * montrer, ou pas les droits du geste (mêmes règles que getButtonHtml()).
     */
    public static function getMenuLink(int $agents_id): array {
        if (self::moveAccess($agents_id, 0) === self::ACCESS_NO) {
            return ['', false];
        }
        $state  = self::readState($agents_id);
        $halted = $state !== null && empty($state['finished']);
        return match (true) {
            $halted                           => [self::getFollowUpUrl($agents_id), true],
            self::hasOtherTarget($agents_id)  => [self::getMoveUrl($agents_id), false],
            $state !== null                   => [self::getFollowUpUrl($agents_id), false],
            default                           => ['', false],
        };
    }

    /**
     * Bloc de l'onglet « Déploiement Agent » d'une entité, seulement quand il y a quelque chose à y faire : un
     * déplacement interrompu à reprendre, et les sondes d'ailleurs qui ont trouvé des imprimantes rangées ici (« Dans une
     * autre entité ») — les faire venir, jamais quand la sonde y perdrait des imprimantes qu'elle relève déjà (sonde déjà
     * déplacée, vue depuis son ancienne entité). Déplacer une sonde d'ici : bouton « Actions » du tableau des sondes, ou
     * la page de la sonde.
     */
    public static function showForEntity(Entity $entity): void {
        global $DB;

        try {
            if (!self::canUse()) {
                return;
            }
            $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
            $id  = (int) $entity->getID();

            // Sondes de l'entité : celles de ses raccordements et de ses clés de sonde.
            $here = [];
            foreach ($DB->request(['SELECT' => ['agents_id'], 'DISTINCT' => true, 'FROM' => PluginPrintgestionRaccordement::getTable(), 'WHERE' => ['entities_id' => $id, 'agents_id' => ['>', 0]]]) as $row) {
                $here[(int) $row['agents_id']] = true;
            }
            if ($DB->tableExists(PluginPrintgestionProbekey::getTable())) {
                foreach ($DB->request(['SELECT' => ['agents_id'], 'DISTINCT' => true, 'FROM' => PluginPrintgestionProbekey::getTable(), 'WHERE' => ['entities_id' => $id, 'agents_id' => ['>', 0]]]) as $row) {
                    $here[(int) $row['agents_id']] = true;
                }
            }
            // Sondes d'ailleurs dont le raccordement a trouvé des imprimantes rangées ici.
            $from_elsewhere = [];
            $raccordements  = [];
            foreach ($DB->request([
                'SELECT'     => ['r.id', 'r.agents_id', 'r.entities_id'],
                'FROM'       => PluginPrintgestionRaccordement::IPS_TABLE . ' AS i',
                'INNER JOIN' => [PluginPrintgestionRaccordement::getTable() . ' AS r' => ['ON' => ['i' => 'plugin_printgestion_raccordements_id', 'r' => 'id']]],
                'WHERE'      => ['i.result' => 'wrong_entity', 'i.items_entities_id' => $id, 'r.agents_id' => ['>', 0], 'NOT' => ['r.entities_id' => $id]],
            ]) as $row) {
                $from_elsewhere[(int) $row['agents_id']] = ($from_elsewhere[(int) $row['agents_id']] ?? 0) + 1;
                $raccordements[(int) $row['agents_id']]  = max($raccordements[(int) $row['agents_id']] ?? 0, (int) $row['id']);
            }

            $rows = [];
            foreach (array_keys($here) as $agents_id) {
                $agent = new Agent();
                if (!$agent->getFromDB($agents_id) || self::moveAccess($agents_id, 0) === self::ACCESS_NO || self::detectSource($agent) !== $id) {
                    continue;
                }
                $state = self::readState($agents_id);
                if ($state === null || !empty($state['finished'])) {
                    continue; // rien d'interrompu : le tableau des sondes a déjà « Déplacer vers… » (bouton « Actions »)
                }
                $name   = PluginPrintgestionAgentsetting::getHostName($agent->fields);
                $rows[] = PluginPrintgestionUi::statusRow('warning', sprintf(__('Sonde « %s » : déplacement interrompu', 'printgestion'), $name !== '' ? $name : (string) $agent->fields['name']),
                    "<a class='btn btn-sm btn-outline-warning' href='" . $esc(self::getFollowUpUrl($agents_id)) . "'><i class='ti ti-player-play me-1'></i>" . $esc(__('Reprendre le déplacement', 'printgestion')) . "</a>");
            }
            foreach ($from_elsewhere as $agents_id => $count) {
                // Sonde rangée hors de l'entité active : bouton gardé, la page dit d'en changer.
                if (isset($here[$agents_id]) || self::moveAccess($agents_id, $id) === self::ACCESS_NO) {
                    continue;
                }
                $agent = new Agent();
                if (!$agent->getFromDB($agents_id)) {
                    continue;
                }
                $name = PluginPrintgestionAgentsetting::getHostName($agent->fields);
                $name = $name !== '' ? $name : (string) $agent->fields['name'];
                // La sonde relève déjà des imprimantes là où elle est, et les perdrait ici : jamais « La faire venir ici ».
                if (PluginPrintgestionRaccordement::countLostByMove($agents_id, $id) > 0) {
                    $rows[] = PluginPrintgestionUi::statusRow('info', sprintf(_n(
                        'La sonde « %1$s » (rangée dans « %2$s ») a trouvé %3$d imprimante d\'ici. Elle en relève déjà d\'autres là où elle est : la garder là-bas, et relever celle-ci en plus.',
                        'La sonde « %1$s » (rangée dans « %2$s ») a trouvé %3$d imprimantes d\'ici. Elle en relève déjà d\'autres là où elle est : la garder là-bas, et relever celles-ci en plus.',
                        $count,
                        'printgestion'
                    ), $name, self::entityName(self::detectSource($agent)), $count),
                        PluginPrintgestionDirecttarget::countEligible($raccordements[$agents_id]) > 0
                            ? "<a class='btn btn-sm btn-outline-primary' href='" . $esc(PluginPrintgestionDirecttarget::getUrl($raccordements[$agents_id])) . "'><i class='ti ti-target-arrow me-1'></i>" . $esc(__('Relever quand même…', 'printgestion')) . "</a>"
                            : '');
                    continue;
                }
                $rows[] = PluginPrintgestionUi::statusRow('warning', sprintf(_n(
                    'La sonde « %1$s » (rangée dans « %2$s ») a trouvé %3$d imprimante d\'ici : elle ne la relèvera pas tant qu\'elle n\'est pas ici.',
                    'La sonde « %1$s » (rangée dans « %2$s ») a trouvé %3$d imprimantes d\'ici : elle ne les relèvera pas tant qu\'elle n\'est pas ici.',
                    $count,
                    'printgestion'
                ), $name, self::entityName(self::detectSource($agent)), $count),
                    "<a class='btn btn-sm btn-primary' href='" . $esc(self::getMoveUrl($agents_id, $id)) . "'><i class='ti ti-arrows-exchange me-1'></i>" . $esc(__('La faire venir ici', 'printgestion')) . "</a>");
            }
            if ($rows === []) {
                return;
            }
            echo "<div class='card mb-3'><div class='card-header d-flex align-items-center'><h3 class='card-title mb-0'>" . $esc(__('Déplacer une sonde', 'printgestion')) . "</h3>"
                . PluginPrintgestionUi::hint(__('Déplace une sonde vers une autre entité avec tout ce qui va avec : TAG, ordinateur, agent, plages IP, tâches, raccordement. Aperçu exact avant de lancer.', 'printgestion'))
                . "</div><div class='card-body'><div class='list-group list-group-flush'>" . implode('', $rows) . "</div></div></div>";
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('probemove', sprintf('Onglet Déploiement Agent de l\'entité %d : bloc « Déplacer une sonde » non affiché.', (int) $entity->getID()), $e);
        }
    }
}
