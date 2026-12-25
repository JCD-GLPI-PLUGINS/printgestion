<?php
/**
 * PluginPrintgestionBilling — Point 6 : calcul coût à la page + consolidation.
 *
 * Une ligne par imprimante et par partie de période : la période se coupe quand l'imprimante change de client
 * (historique natif de GLPI) ou quand son tarif change (tarifs datés) ; chaque partie est facturée au client et aux
 * tarifs de ces jours-là, avec les relevés qui l'entourent. Le contrat est celui de la période (en cours le dernier
 * jour, sinon le dernier en cours pendant). Une imprimante mise à la corbeille (ou « Ne plus remonter ») garde les
 * pages de la période si elle a été relevée pendant.
 *
 * Chaque ligne est arrondie au centime ici, une fois : écran, totaux, exports et envoi programmé additionnent les
 * mêmes lignes arrondies. Les forfaits mensuels d'un contrat (PluginPrintgestionContractfee) sont des lignes à part, sans
 * imprimante, comptées une fois pour tout le contrat. Ce qui mérite un regard avant de facturer (relevé partiel, compteur remis à zéro, saut
 * anormal, relevé client douteux, aucun relevé…) est signalé sur la ligne (« À vérifier »), sans jamais retirer de pages.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBilling extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_billing';

    /** Option de recherche native de l'entité d'une imprimante : c'est sous ce numéro que GLPI note un changement de client. */
    const ENTITY_SEARCH_OPTION = 80;

    /** Réglages lus pour la requête (getSettings()). */
    private static ?array $settings = null;

    static function getTypeName($nb = 0) {
        return __('Facturation Print Gestion', 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_billing';
        }
        return parent::getTable($classname);
    }

    // ── Réglages ───────────────────────────────────────────────────────────────

    /**
     * Réglages du coût à la page (Configuration → Print Gestion → Coût à la page). Valeurs par défaut : celles qui
     * corrigent l'audit de facturation ; hors GLPI (tests), les valeurs par défaut.
     */
    public static function getSettings(): array {
        if (self::$settings !== null) {
            return self::$settings;
        }
        $fields = [];
        try {
            if (class_exists('PluginPrintgestionConfig')) {
                $fields = (array) (PluginPrintgestionConfig::getInstance()->fields ?? []);
            }
        } catch (Throwable $e) {
            $fields = [];
        }
        $on = static fn(string $key): bool => (int) ($fields[$key] ?? 1) === 1;
        return self::$settings = [
            'skip_partial'   => $on('billing_skip_partial'),
            'reset_segments' => $on('billing_reset_segments'),
            'jump_factor'    => max(0, min(100, (int) ($fields['billing_jump_factor'] ?? 5))),
            'jump_min_pages' => max(0, min(1000000, (int) ($fields['billing_jump_min_pages'] ?? 1000))),
            'require_color'  => $on('billing_require_color'),
            'split_entity'   => $on('billing_split_entity'),
            'prorate_price'  => $on('billing_prorate_price'),
            'show_unread'    => $on('billing_show_unread'),
            'catchup_max'    => max(0, min(60, (int) ($fields['billing_catchup_max'] ?? 12))),
        ];
    }

    /** Remplace les réglages (tests sans base) ; null : relus de la configuration. */
    public static function setSettings(?array $settings): void {
        self::$settings = $settings === null ? null : array_merge(self::getDefaultSettings(), $settings);
    }

    /** Valeurs par défaut des réglages, sans lire la configuration. */
    public static function getDefaultSettings(): array {
        return [
            'skip_partial' => true, 'reset_segments' => true, 'jump_factor' => 5, 'jump_min_pages' => 1000, 'require_color' => true,
            'split_entity' => true, 'prorate_price' => true, 'show_unread' => true, 'catchup_max' => 12,
        ];
    }

    // ── Entités ────────────────────────────────────────────────────────────────

    /**
     * Entités dont on facture les imprimantes — une seule règle pour l'écran, l'export et l'envoi programmé : un client
     * choisi compte avec ses sous-entités, toujours dans les entités de l'utilisateur ; l'envoi programmé (sans session)
     * passe ses entités dans $scope, déjà contrôlées à sa création.
     *
     * @return array entities_id => true
     */
    public static function allowedEntities(?int $entities_id, ?array $scope): array {
        if ($scope !== null) {
            return array_fill_keys(array_map('intval', $scope), true);
        }
        $allowed = array_fill_keys(array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [])), true);
        if ($entities_id !== null && $entities_id >= 0) {
            $client  = function_exists('getSonsOf') ? array_map('intval', getSonsOf('glpi_entities', $entities_id)) : [$entities_id];
            $allowed = array_intersect_key($allowed, array_fill_keys($client, true));
        }
        return $allowed;
    }

    /** Entité notée dans l'historique natif : son identifiant, ou à défaut celui écrit dans « Nom (12) ». */
    private static function logEntityId($id, $value): ?int {
        if ($id !== null && $id !== '') {
            return (int) $id;
        }
        return preg_match('/\((\d+)\)\s*$/', (string) $value, $m) ? (int) $m[1] : null;
    }

    /**
     * Changements de client des imprimantes depuis le début de la période (historique natif de GLPI : transfert ou
     * changement d'entité), en une requête pour tout le parc : printers_id => [['date', 'old', 'new'], …].
     */
    public static function getEntityChanges(string $start, string $itemtype = 'Printer'): array {
        global $DB;

        $out = [];
        try {
            foreach ($DB->request([
                'SELECT' => ['items_id', 'itemtype', 'id_search_option', 'date_mod', 'old_value', 'new_value', 'old_id', 'new_id'],
                'FROM'   => 'glpi_logs',
                'WHERE'  => [
                    'itemtype'         => $itemtype,
                    'id_search_option' => self::ENTITY_SEARCH_OPTION,
                    'date_mod'         => ['>=', $start . ' 00:00:00'],
                ],
                'ORDER'  => ['date_mod', 'id'],
            ]) as $row) {
                if ((string) ($row['itemtype'] ?? '') !== $itemtype || (int) ($row['id_search_option'] ?? 0) !== self::ENTITY_SEARCH_OPTION
                    || (string) $row['date_mod'] < $start) {
                    continue;
                }
                $old = self::logEntityId($row['old_id'] ?? null, $row['old_value'] ?? '');
                $new = self::logEntityId($row['new_id'] ?? null, $row['new_value'] ?? '');
                if ($old === null || $new === null || $old === $new) {
                    continue;
                }
                $out[(int) $row['items_id']][] = ['date' => (string) $row['date_mod'], 'old' => $old, 'new' => $new];
            }
        } catch (Throwable $e) {
            // Historique illisible : chaque imprimante est facturée à son client actuel, comme avant.
            if (class_exists('PluginPrintgestionLogger')) {
                PluginPrintgestionLogger::error('facturation', 'Historique des changements de client illisible : chaque imprimante est facturée à son client actuel.', $e);
            }
            return [];
        }
        return $out;
    }

    // ── Calcul ─────────────────────────────────────────────────────────────────

    /**
     * Calcule les coûts par imprimante (et par partie de période) pour une période donnée.
     *
     * @param array $filters critères de l'écran Facturation (jamais un réglage) : 'contract', 'counter', 'activity'
     *                       (bool, vrai par défaut) — imprimantes liées à un contrat, avec un compteur, avec de l'activité ;
     *                       'printers' (ids) : ces imprimantes seulement (onglet de la fiche imprimante).
     * @param int[]|null $scope null : les entités de l'utilisateur connecté (écrans, export). Une liste d'entités :
     *                       exactement celles-là, sans session — l'envoi programmé des compteurs, lancé par une tâche
     *                       automatique (PluginPrintgestionBillingschedule), qui a déjà contrôlé le client à sa création.
     */
    public static function computeForPeriod(string $start, string $end, ?int $entities_id = null, array $filters = [], ?array $scope = null): array {
        $rows = self::computePrinters($start, $end, $entities_id, $filters, $scope);
        if (!isset($filters['printers'])) {
            // Dus même sans imprimante ni page à compter : aucun critère de l'écran ne les cache.
            $rows = array_merge($rows, PluginPrintgestionContractfee::linesFor($start, $end, self::allowedEntities($entities_id, $scope)));
        }
        // Ordre de la liste : client, imprimante, partie de période ; les forfaits du client après ses imprimantes.
        $rank = static fn(array $row): array => PluginPrintgestionContractfee::isLine($row)
            ? [$row['entity_name'], 1, $row['contract_name'], $row['fee_root'], $row['period_start']]
            : [$row['entity_name'], 0, $row['printer_name'], $row['printers_id'], $row['period_start']];
        usort($rows, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
        return $rows;
    }

    /** Lignes des imprimantes (computeForPeriod()), sans les forfaits des contrats. */
    private static function computePrinters(string $start, string $end, ?int $entities_id, array $filters, ?array $scope): array {
        global $DB;

        $settings         = self::getSettings();
        $require_contract = (bool) ($filters['contract'] ?? true);
        $require_counter  = (bool) ($filters['counter']  ?? true);
        $require_activity = (bool) ($filters['activity'] ?? true);
        $only             = isset($filters['printers']) ? array_fill_keys(array_map('intval', (array) $filters['printers']), true) : null;

        $allowed = self::allowedEntities($entities_id, $scope);
        if ($allowed === []) {
            return [];
        }
        // Imprimantes passées par un client permis pendant la période, ailleurs aujourd'hui : retenues aussi, chaque
        // client reçoit sa part plus bas.
        $changes = $settings['split_entity'] ? self::getEntityChanges($start) : [];
        $moved   = [];
        foreach ($changes as $printers_id => $list) {
            foreach ($list as $change) {
                if (isset($allowed[$change['old']]) || isset($allowed[$change['new']])) {
                    $moved[$printers_id] = $printers_id;
                }
            }
        }

        $where = ['p.entities_id' => array_keys($allowed)];
        if ($moved !== []) {
            $where = ['OR' => [$where, ['p.id' => array_values($moved)]]];
        }
        // Corbeille comprise : une imprimante retirée (ou « Ne plus remonter ») garde les pages relevées sur la période.
        $criteria = [
            'SELECT' => [
                'p.id AS printers_id',
                'p.name AS printer_name',
                'p.serial',
                'p.entities_id',
                'p.is_deleted',
                'e.completename AS entity_name',
            ],
            'FROM'      => 'glpi_printers AS p',
            'LEFT JOIN' => [
                'glpi_entities AS e' => [
                    'ON' => ['p' => 'entities_id', 'e' => 'id'],
                ],
            ],
            'WHERE' => ['p.is_template' => 0, $where],
            'ORDER' => ['e.completename', 'p.name'],
        ];
        if ($only !== null) {
            $criteria['WHERE']['p.id'] = array_keys($only) ?: [-1];
        }

        // Tout ce que la boucle lit est chargé d'avance, en quelques requêtes pour tout le parc : contrats liés et leurs
        // tarifs, relevés, historique des clients, relevés manuels douteux. Plus aucune requête par imprimante.
        $printers = [];
        foreach ($DB->request($criteria) as $p) {
            $printers_id = (int) $p['printers_id'];
            // Revérifié ici : le périmètre ne dépend pas de la seule requête.
            if (($only !== null && !isset($only[$printers_id]))
                || (!isset($allowed[(int) $p['entities_id']]) && !isset($moved[$printers_id]))) {
                continue;
            }
            $printers[$printers_id] = $p;
        }
        if ($printers === []) {
            return [];
        }
        $ids = array_keys($printers);

        // Contrats liés et leurs tarifs, lus d'avance pour tout le lot ; le contrat se choisit ensuite partie par partie.
        $linked    = [];
        $intervals = [];
        PluginPrintgestionContractrate::preloadLinkedContracts($ids);
        try {
            $contract_ids = [];
            foreach ($ids as $printers_id) {
                $linked[$printers_id]    = PluginPrintgestionContractrate::getLinked($printers_id);
                $intervals[$printers_id] = PluginPrintgestionContractrate::getInForceIntervals($printers_id, $start, $end);
                foreach ($linked[$printers_id] as $contract) {
                    $contract_ids[(int) $contract['id']] = (int) $contract['id'];
                }
            }
            // Contrats dont une imprimante a été retirée depuis : ses jours d'avant leur restent (voir plus bas).
            $left = PluginPrintgestionContractrate::leftContracts($ids, $start, $settings['split_entity'] ? $changes : self::getEntityChanges($start));
            foreach ($left as $contracts) {
                $contract_ids += array_column($contracts, 'id', 'id');
            }
            // Où était le contrat quitté ces jours-là (un transfert a pu l'emporter) ; et, pour celles qui ont plusieurs contrats, quels jours
            // elles étaient dans chacun.
            $contract_moves = $left === [] || !$settings['split_entity'] ? [] : self::getEntityChanges($start, 'Contract');
            $several        = array_filter(array_map(static fn(int $id): array => array_merge($linked[$id] ?? [], $left[$id] ?? []), $ids), static fn(array $contracts): bool => count($contracts) > 1);
            $arrived        = PluginPrintgestionContractfee::daysLinked(array_values(array_unique(array_map('intval', array_column(array_merge([], ...array_values($several)), 'id')))));
            $rate_rows = PluginPrintgestionContractrate::getRateRows(array_values($contract_ids));
            $fees      = PluginPrintgestionContractfee::of(array_values($contract_ids));
        } finally {
            PluginPrintgestionContractrate::clearLinkedContracts();
        }

        // Parties de chaque imprimante : coupées au changement de client, au début ou à la fin d'un contrat, au
        // changement d'un tarif ; puis les parties voisines qui ont le même client, le même contrat et les mêmes tarifs
        // sont réunies (une ligne de plus seulement quand quelque chose change vraiment).
        $ancestors = [];
        $plans     = [];
        $client_of = null;
        foreach ($ids as $printers_id) {
            $p       = $printers[$printers_id];
            $current = (int) $p['entities_id'];
            $known   = array_merge($linked[$printers_id], $left[$printers_id] ?? []);
            $eparts  = $settings['split_entity']
                ? PluginPrintgestionBillingcounters::entityParts($current, $changes[$printers_id] ?? [], $start, $end)
                : [[$start, $end, $current]];
            $cuts    = array_merge(
                array_map(static fn(array $part) => $part[0], array_slice($eparts, 1)),
                PluginPrintgestionContractrate::contractBoundaries($known, $start, $end),
                array_column($known, 'left'),
                // Plusieurs contrats : là où elle entre dans chacun ou en sort ; là où un contrat quitté a changé de client.
                array_filter(array_merge(
                    ...array_map(static fn(array $c): array => PluginPrintgestionContractfee::linkBoundaries($arrived[(int) $c['id']][$printers_id] ?? []), count($known) > 1 ? $known : []),
                    ...array_map(static fn(array $c): array => array_map(static fn(array $change): string => substr((string) $change['date'], 0, 10), $contract_moves[(int) $c['id']] ?? []), $left[$printers_id] ?? [])
                ), static fn(string $day): bool => $day > $start && $day <= $end),
                PluginPrintgestionPrinterrate::boundaries($printers_id, $start, $end)
            );
            foreach ($known as $contract) {
                $cuts = array_merge($cuts, PluginPrintgestionContractrate::rateBoundaries($rate_rows[(int) $contract['id']] ?? [], $start, $end));
            }
            // Imprimante qui a son propre forfait : la période se coupe aussi là où le contrat en a un (jamais comptés ensemble).
            $has_price = array_filter(array_column(PluginPrintgestionPrinterrate::getOverrideVersions($printers_id), 'price')) !== [];
            foreach ($has_price ? PluginPrintgestionContractfee::coveredDays($known, $fees, $start, $end) : [] as [$first, $last]) {
                foreach ([$first, date('Y-m-d', strtotime($last . ' +1 day'))] as $day) {
                    if ($day > $start && $day <= $end) {
                        $cuts[] = $day;
                    }
                }
            }
            // Et, pour une imprimante passée par un autre client, là où les forfaits de ses contrats changent de client : voir $covering.
            if ($has_price && $fees !== [] && array_filter($eparts, static fn(array $part): bool => $part[2] !== $current) !== []) {
                $client_of ??= PluginPrintgestionContractfee::clientsOf(array_filter(array_column(array_merge(...array_values($linked), ...array_values($left)), null, 'id'), static fn(array $c): bool => isset($fees[(int) $c['id']])), $start, $end);
                foreach ($known as $contract) {
                    $cuts = array_merge($cuts, array_column(array_slice($client_of[(int) $contract['id']] ?? [], 1), 0));
                }
            }
            $part_at = static function (string $from, string $to, int $entity) use (&$ancestors, $linked, $left, $arrived, $contract_moves, $rate_rows, $known, $printers_id, $settings, $current, $client_of, $fees): array {
                $ancestors[$entity] ??= function_exists('getAncestorsOf') ? array_map('intval', getAncestorsOf('glpi_entities', $entity)) : [];
                // Contrats visibles depuis le client de ces jours-là ; aucun : les contrats liés, signalé.
                $visible = PluginPrintgestionContractrate::visibleFrom($linked[$printers_id], $entity, $ancestors[$entity]);
                $own     = PluginPrintgestionPrinterrate::overrideAt($printers_id, $from);
                $rated   = PluginPrintgestionContractrate::ratedOn(array_intersect_key($rate_rows, array_flip(array_map(static fn(array $c) => (int) $c['id'], $known))), $from);
                $choose  = static fn(array $contracts): int => PluginPrintgestionContractrate::chooseContract($contracts, $rated, $from, $to, (int) $own['contract']);
                // Contrat où elle était ce jour-là, ou choisi pour elle ?
                $was  = static fn(int $id): bool => $id === (int) $own['contract'] || PluginPrintgestionContractfee::isLinkedOn($arrived[$id][$printers_id] ?? [], $from);
                // Le meilleur d'une liste : parmi ceux-là d'abord, sinon de toute la liste (un seul contrat vaut tous les jours).
                $best = static function (array $contracts) use ($choose, $was, $rated): int {
                    $found = $choose(array_values(array_filter($contracts, static fn(array $c): bool => $was((int) $c['id']))));
                    return isset($rated[$found]) ? $found : $choose($contracts);
                };
                $contracts_id = $best($visible);
                $other        = false;
                $removed      = '';
                // Contrats dont elle a été retirée depuis (imprimante remplacée avant l'envoi du mois), avec l'entité qu'ils avaient ces jours-là.
                $gone = [];
                foreach ($left[$printers_id] ?? [] as $contract) {
                    if ($contract['left'] > $from) {
                        $later  = array_filter($contract_moves[(int) $contract['id']] ?? [], static fn(array $change): bool => substr((string) $change['date'], 0, 10) > $from);
                        // Déplacé depuis : son réglage « sous-entités » de ces jours-là n'est pas connu, l'ancien client est gardé.
                        $gone[] = ($later === [] ? [] : ['entities_id' => (int) current($later)['old'], 'is_recursive' => 1]) + $contract;
                    }
                }
                // Un contrat d'une de ces listes, si celui trouvé jusqu'ici ne convient pas : aucun, sans tarif, ou où elle n'est entrée que
                // plus tard (sauf contrat choisi). Ses pages d'avant le retrait restent dues au contrat quitté, et la ligne est signalée.
                $take = static function (array $contracts, bool $hidden) use (&$contracts_id, &$visible, &$other, &$removed, $rated, $was, $best): void {
                    $found = isset($rated[$contracts_id]) && $was($contracts_id) ? 0 : $best($contracts);
                    if ($found > 0 && ($contracts_id === 0 || isset($rated[$found]))) {
                        [$contracts_id, $visible, $other, $removed] = [$found, $contracts, $hidden, array_column($contracts, 'left', 'id')[$found] ?? ''];
                    }
                };
                $take(PluginPrintgestionContractrate::visibleFrom($gone, $entity, $ancestors[$entity]), false);
                if ($visible === []) {
                    // Rien de visible depuis ce client : les contrats liés quand même, signalé.
                    $take($linked[$printers_id], true);
                }
                if (!$settings['split_entity']) {
                    // Sans coupe au changement de client, le client d'aujourd'hui ne voit pas toujours celui qu'elle a quitté : lui aussi.
                    $take($gone, true);
                }
                $in_force = array_values(array_filter($rate_rows[$contracts_id] ?? [], static fn(array $row) => PluginPrintgestionContractrate::rowInForce($row, $from)));
                // Forfait du contrat ces jours-là : celui de l'imprimante n'est pas compté en plus. Chez un ancien client, seul
                // compte un forfait facturé à ce client (ou au groupe qui le contient) : pas celui du nouveau.
                $covering = (float) $own['price'] > 0 ? array_filter($visible, static fn(array $c): bool => (int) $c['id'] === $contracts_id || $was((int) $c['id'])) : [];
                if ($covering !== [] && $entity !== $current) {
                    $covering = array_filter($covering, static fn(array $c): bool => isset($client_of[(int) $c['id']]) && in_array(self::entityAt($client_of[(int) $c['id']], $from), array_merge($ancestors[$entity], [$entity]), true));
                }
                $covered  = $covering !== [] && PluginPrintgestionContractfee::coveredDays($covering, $fees, $from, $from) !== [];
                // Le contrat retenu compte, pas la façon dont il l'a été : choisir celui que l'automatique prenait ne coupe rien.
                $key      = json_encode([$entity, $contracts_id, $other, PluginPrintgestionContractrate::foldRates($in_force), $in_force === [],
                    $own['nb'], $own['color'], $own['price'], $covered, $removed]);
                return ['from' => $from, 'to' => $to, 'entity' => $entity, 'contract' => $contracts_id, 'other' => $other,
                    'rates' => $in_force, 'covered' => $covered, 'removed' => $removed, 'key' => $key];
            };
            $parts = [];
            foreach (PluginPrintgestionBillingcounters::split($start, $end, $cuts) as [$from, $to]) {
                $part = $part_at($from, $to, self::entityAt($eparts, $from));
                $last = count($parts) - 1;
                if ($last >= 0 && $parts[$last]['key'] === $part['key']) {
                    $parts[$last]['to'] = $to;
                    continue;
                }
                $parts[] = $part;
            }
            // Retirée le premier jour de la période, sans contrat tarifé ensuite : le relevé de ce jour-là clôt encore le contrat quitté
            // (readingWindows()), aux conditions de la veille. Le rapport d'avant est peut-être déjà parti : c'est celui-ci qui le compte.
            if (in_array($start, array_column($left[$printers_id] ?? [], 'left'), true) && $parts[0]['rates'] === []) {
                $eve     = date('Y-m-d', strtotime($start . ' -1 day'));
                $closing = $part_at($eve, $eve, $settings['split_entity'] ? (int) ($changes[$printers_id][0]['old'] ?? $current) : $current);
                if ($closing['removed'] === $start) {
                    array_unshift($parts, ['from' => $start, 'to' => $start, 'covered' => false, 'closing' => $eve] + $closing);
                }
            }
            // Imprimante écartée de toute façon (filtre contrat) : inutile de lire ses compteurs.
            if ($require_contract && array_filter(array_column($parts, 'contract')) === []) {
                continue;
            }
            $plans[$printers_id] = $parts;
        }
        if ($plans === []) {
            return [];
        }

        $names_by_contract = [0 => '—'];
        $used              = array_values(array_unique(array_filter(array_merge(...array_map(static fn(array $parts) => array_column($parts, 'contract'), array_values($plans))))));
        foreach (array_chunk($used, 500) as $chunk) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_contracts', 'WHERE' => ['id' => $chunk]]) as $c) {
                $names_by_contract[(int) $c['id']] = (string) $c['name'];
            }
        }
        // Noms des clients d'avant (imprimante déplacée) : une requête pour tous.
        $entity_names = [];
        foreach ($printers as $p) {
            $entity_names[(int) $p['entities_id']] = (string) ($p['entity_name'] ?? '');
        }
        $other = [];
        foreach ($plans as $parts) {
            foreach ($parts as $part) {
                if (!isset($entity_names[$part['entity']])) {
                    $other[$part['entity']] = $part['entity'];
                }
            }
        }
        if ($other !== []) {
            foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => 'glpi_entities', 'WHERE' => ['id' => array_values($other)]]) as $e) {
                $entity_names[(int) $e['id']] ??= (string) $e['completename'];
            }
        }

        $empty = ['readings' => [], 'last' => null, 'in_period' => false, 'is_color' => false];
        $rows  = [];
        // Par paquets de 500 imprimantes : les relevés d'un paquet sont lus, mesurés puis oubliés avant le suivant (un
        // parc dont beaucoup d'imprimantes ont une période coupée ne garde pas tous ses relevés en mémoire).
        foreach (array_chunk(array_keys($plans), 500) as $chunk) {
            $split = [];
            foreach ($chunk as $printers_id) {
                if (count($plans[$printers_id]) > 1) {
                    $split[$printers_id] = true;
                }
            }
            $all_readings = PluginPrintgestionPrinterCostsTab::getReadingsForPrinters($chunk, $start, $end, $split, $settings['skip_partial']);
            // Relevés manuels signalés à la saisie (compteur plus bas qu'avant, total incohérent) : avant la période aussi,
            // le relevé de départ peut en être un.
            $doubtful = PluginPrintgestionManualreading::getWarningsForPrinters($chunk, date('Y-m-d', strtotime($start . ' -' . PluginPrintgestionBillingcounters::LOOKBACK_DAYS . ' days')), $end);
            foreach ($chunk as $printers_id) {
                $p       = $printers[$printers_id];
                $data    = $all_readings[$printers_id] ?? $empty;
                $deleted = (int) ($p['is_deleted'] ?? 0) === 1;
                if ($deleted && !$data['in_period']) {
                    // À la corbeille et pas relevée sur la période : plus rien à facturer.
                    continue;
                }
                $plan     = $plans[$printers_id];
                $measures = PluginPrintgestionBillingcounters::measure($data['readings'], self::readingWindows($plan), [
                    'is_color'       => $data['is_color'],
                    'skip_partial'   => $settings['skip_partial'],
                    'reset_segments' => $settings['reset_segments'],
                ]);
                // Forfait sans prorata : chaque mois une fois, dans la dernière partie sous contrat qui le touche.
                $in_contract = array_filter($plan, static fn(array $part): bool => $part['contract'] > 0 && !isset($part['closing']));
                $whole       = $settings['prorate_price'] ? [] : PluginPrintgestionContractfee::monthsWithoutProrata($in_contract === [] ? $plan : $in_contract);
                foreach ($plan as $index => $part) {
                    if (!isset($allowed[$part['entity']])) {
                        // Partie facturée à un autre client, hors du périmètre demandé.
                        continue;
                    }
                    // Relevé du jour du retrait : une ligne seulement s'il apporte des pages, ou s'il a été écarté (à vérifier).
                    if (($require_contract && $part['contract'] === 0) || (isset($part['closing']) && $measures[$index]['nb'] + $measures[$index]['color'] === 0
                        && !in_array($part['from'], array_merge([], ...array_column($measures[$index]['flags'], 'dates')), true))) {
                        continue;
                    }
                    $row = self::buildRow($p, $printers_id, $part, $plan, $index, $measures[$index], $data, $doubtful[$printers_id] ?? [], $deleted, match (true) {
                        isset($part['closing'])    => 0.0,
                        $settings['prorate_price'] => PluginPrintgestionPeriod::monthsInForce($part['from'], $part['to'], $part['removed'] !== '' ? null : ($intervals[$printers_id] ?? null)),
                        default                    => (float) ($whole[$index] ?? 0),
                    }, $settings, $names_by_contract, $entity_names);
                    // Filtres de l'écran Facturation (3 interrupteurs, ON par défaut) :
                    //   - contract : n'affiche que les imprimantes (les parties) avec contrat
                    //   - counter  : n'affiche que celles avec au moins un relevé jusqu'à la fin de la période
                    //   - activity : n'affiche que celles avec N&B ou Couleur > 0 — sauf celles à vérifier (aucun relevé sur la
                    //                période, relevé écarté, compteur en baisse…), gardées et signalées (réglage) : ce qui
                    //                manque ne se cache pas.
                    $has_counter  = $data['last'] !== null || $measures[$index]['start'] !== null;
                    $has_activity = ($row['pages_nb'] > 0 || $row['pages_color'] > 0);
                    // Un forfait est dû même sans page imprimée ni compteur : l'imprimante reste dans la liste.
                    $has_price    = $row['contract_price_total'] > 0;
                    if ($require_counter && !$has_counter && !$has_price) {
                        continue;
                    }
                    if ($require_activity && !$has_activity && !$has_price && !($settings['show_unread'] && $row['to_check'])) {
                        continue;
                    }
                    $rows[] = $row;
                }
            }
            unset($all_readings, $doubtful);
        }
        return $rows;
    }

    /**
     * Jours de relevés de chaque partie (règle sans base). Retirée de son contrat sans en rejoindre un autre qui ait un tarif : le relevé
     * fait le jour du retrait clôt le contrat quitté, sinon ces pages ne seraient à personne. Une copie du contrat faite par un transfert
     * de GLPI n'a pas de tarif.
     *
     * @param array $plan parties d'une imprimante, dans l'ordre (from, to, rates, removed)
     * @return array liste de [du, au]
     */
    public static function readingWindows(array $plan): array {
        $out = array_map(static fn(array $part): array => [$part['from'], $part['to']], $plan);
        foreach ($plan as $index => $part) {
            $next = $plan[$index + 1] ?? null;
            if ($part['removed'] !== '' && $next !== null && $next['rates'] === [] && $next['from'] === $part['removed']) {
                $out[$index][1]     = $next['from'];
                $out[$index + 1][0] = date('Y-m-d', strtotime($next['from'] . ' +1 day'));
            }
        }
        return $out;
    }

    /** Une ligne de facturation : une partie de période d'une imprimante, chiffrée, arrondie et signalée. $months : mois de forfait dus. */
    private static function buildRow(array $p, int $printers_id, array $part, array $plan, int $index, array $m, array $data, array $doubtful,
        bool $deleted, float $months, array $settings, array $names_by_contract, array $entity_names): array {
        $from         = $part['from'];
        $to           = $part['to'];
        $entity       = $part['entity'];
        $contracts_id = $part['contract'];
        // Tarifs de ces jours-là : celui de l'imprimante type par type, sinon celui du contrat de ces jours-là.
        $rates      = PluginPrintgestionPrinterrate::getRatesForPrinter($printers_id, PluginPrintgestionContractrate::foldRates($part['rates']), $part['closing'] ?? $from);
        // Deux arrondis, comme dans l'Excel : 86,415 € fait 86,42 €, pas 86,41 € (le calcul de l'ordinateur donne 86,41499…).
        $pages_cost = round(round($m['nb'] * $rates['nb'] + $m['color'] * $rates['color'], 6), 2);
        $ignored = $part['covered'] ? $rates['price'] : null;
        if ($ignored !== null) {
            $rates['price'] = null;
        }
        $price  = PluginPrintgestionPrinterrate::contractPriceFor($rates['price'], $months);
        $cost   = round($pages_cost + $price, 2);

        $flags = $m['flags'];
        // Relevé du jour du retrait : ses pages datent du relevé d'avant, pas de ce seul jour.
        $first = isset($part['closing']) && $m['start'] !== null ? min($from, substr((string) $m['start']['date'], 0, 10)) : $from;
        $days  = (int) (new DateTimeImmutable($first))->diff(new DateTimeImmutable($to))->days + 1;
        $daily = $m['daily'];
        if (PluginPrintgestionBillingcounters::isJump($m['total'], $daily, $days, (float) $settings['jump_factor'], (int) $settings['jump_min_pages'])) {
            $flags[] = ['code' => 'jump', 'level' => 'warning', 'dates' => [], 'pages' => $m['total'], 'ratio' => $daily > 0 ? $m['total'] / ($daily * $days) : 0];
            // Le saut tient dans le dernier relevé et aucun relevé ne suit encore : rien ne le confirme ni ne le dément.
            if (!$m['confirmed'] && $m['end'] !== null && 2 * $m['last_step'] >= $m['total']) {
                $flags[] = ['code' => 'end_unconfirmed', 'level' => 'warning', 'dates' => [$m['end']['date']]];
            }
        }
        $since = $m['start']['date'] ?? $from;
        foreach ($doubtful as $warning) {
            if ($warning['date'] >= $since && $warning['date'] <= $to) {
                $flags[] = ['code' => $warning['source'] === 'client' ? 'client' : 'manual', 'level' => 'warning', 'dates' => [$warning['date']], 'text' => $warning['text']];
            }
        }
        if ($m['readings'] === 0 && !self::hasFlag($flags, 'partial')) {
            $flags[] = ['code' => 'no_reading', 'level' => 'warning', 'dates' => []];
        }
        if ($contracts_id > 0 && $part['rates'] === [] && !$rates['nb_own'] && !$rates['color_own']) {
            // Contrat de ces jours-là sans aucun tarif (renouvellement saisi sans ses tarifs) : 0 € ne se facture pas en silence.
            $flags[] = ['code' => 'no_rate', 'level' => 'warning', 'dates' => [$from, $to], 'text' => $names_by_contract[$contracts_id] ?? ''];
        }
        if ($ignored !== null) {
            $flags[] = ['code' => 'price_ignored', 'level' => 'warning', 'dates' => [], 'text' => self::formatMoney($ignored)];
        }
        if ($part['other']) {
            $flags[] = ['code' => 'contract_entity', 'level' => 'warning', 'dates' => [], 'text' => $names_by_contract[$contracts_id] ?? ''];
        }
        if ($part['removed'] !== '') {
            $flags[] = ['code' => 'contract_left', 'level' => 'warning', 'dates' => [$part['removed']], 'text' => $names_by_contract[$contracts_id] ?? ''];
        }
        if ($deleted) {
            $flags[] = ['code' => 'deleted', 'level' => 'info', 'dates' => []];
        }
        if (count($plan) > 1) {
            // Pourquoi la période est coupée ici : changement de client, de contrat, ou de tarif.
            $near = array_filter([$plan[$index - 1] ?? null, $plan[$index + 1] ?? null]);
            $code = 'rate_change';
            foreach ($near as $other) {
                if ($other['entity'] !== $entity) {
                    $code = 'moved';
                    break;
                }
                if ($other['contract'] !== $contracts_id) {
                    $code = 'contract_change';
                }
            }
            $flags[] = ['code' => $code, 'level' => 'info', 'dates' => [$from, $to]];
        }

        return [
            'printers_id'          => $printers_id,
            'printer_name'         => (string) $p['printer_name'],
            'serial'               => (string) ($p['serial'] ?? ''),
            'entities_id'          => $entity,
            'entity_name'          => (string) ($entity_names[$entity] ?? ''),
            'contracts_id'         => $contracts_id,
            'contract_name'        => $names_by_contract[$contracts_id] ?? '—',
            // Partie de période (toute la période si rien n'a changé : client, contrat, tarif).
            'period_start'         => $from,
            'period_end'           => $to,
            'segment_label'        => count($plan) > 1 ? PluginPrintgestionPeriod::describe($from, $to) : '',
            'pages_nb'             => $m['nb'],
            'pages_color'          => $m['color'],
            // Relevés de début et de fin de période (feuille « Compteurs » de l'envoi programmé).
            'start_nb'             => (int) ($m['start']['nb'] ?? 0),
            'end_nb'               => (int) ($m['end']['nb'] ?? 0),
            'start_color'          => (int) ($m['start']['color'] ?? 0),
            'end_color'            => (int) ($m['end']['color'] ?? 0),
            'start_date'           => (string) ($m['start']['date'] ?? ''),
            'end_date'             => (string) ($m['end']['date'] ?? ''),
            // Dernier relevé connu jusqu'à la fin de la période (partiel compris) : vide s'il n'y en a jamais eu.
            'last_reading'         => $data['last'],
            'rate_nb'              => $rates['nb'],
            'rate_color'           => $rates['color'],
            'nb_own'               => $rates['nb_own'],
            'color_own'            => $rates['color_own'],
            // Pages × tarifs, puis forfait de l'imprimante sur la période (prix mensuel × mois, 0 sans forfait),
            // chacun arrondi au centime une fois : tous les documents additionnent ces montants-là.
            'pages_cost'           => $pages_cost,
            'contract_price'       => $rates['price'],
            'months'               => $months,
            'contract_price_total' => $price,
            'total_cost'           => $cost,
            'is_deleted'           => $deleted,
            // Relevé du jour du retrait seulement : plus un seul jour dans ce contrat.
            'closing'              => isset($part['closing']),
            'flags'                => $flags,
            'flags_codes'          => implode(',', array_values(array_unique(array_column($flags, 'code')))),
            'flags_text'           => implode(' ; ', array_map([self::class, 'flagText'], $flags)),
            'to_check'             => self::hasWarning($flags),
        ];
    }

    /** Client d'un jour, d'après les parties par client d'une imprimante. */
    private static function entityAt(array $eparts, string $day): int {
        foreach ($eparts as [$from, $to, $entity]) {
            if ($day >= $from && $day <= $to) {
                return $entity;
            }
        }
        return (int) ($eparts[0][2] ?? 0);
    }

    private static function hasFlag(array $flags, string $code): bool {
        return in_array($code, array_column($flags, 'code'), true);
    }

    /** Un signalement à regarder avant de facturer (et non une simple information) ? */
    public static function hasWarning(array $flags): bool {
        return in_array('warning', array_column($flags, 'level'), true);
    }

    /** Libellés courts des signalements (colonne « À vérifier »). */
    public static function flagLabels(): array {
        return [
            'partial'          => __('relevé sans couleur écarté', 'printgestion'),
            'reset'            => __('compteur remis à zéro', 'printgestion'),
            'reset_before'     => __('compteur en baisse avant la période', 'printgestion'),
            'anomaly'          => __('relevé incohérent écarté', 'printgestion'),
            'backwards'        => __('compteur en baisse', 'printgestion'),
            'color_over_total' => __('couleur supérieure au total', 'printgestion'),
            'jump'             => __('saut anormal', 'printgestion'),
            'client'           => __('relevé client à vérifier', 'printgestion'),
            'manual'           => __('relevé manuel à vérifier', 'printgestion'),
            'no_reading'       => __('aucun relevé sur la période', 'printgestion'),
            'deleted'          => __('imprimante à la corbeille', 'printgestion'),
            'moved'            => __('changement de client', 'printgestion'),
            'rate_change'      => __('changement de tarif', 'printgestion'),
            'contract_change'  => __('changement de contrat', 'printgestion'),
            'no_rate'          => __('contrat sans tarif', 'printgestion'),
            'contract_entity'  => __('contrat d\'une autre entité', 'printgestion'),
            'contract_left'    => __('retirée du contrat', 'printgestion'),
            'price_ignored'    => __('forfait de l\'imprimante non compté', 'printgestion'),
            'end_unconfirmed'  => __('dernier relevé à confirmer', 'printgestion'),
        ];
    }

    /** Signalements qui informent sans demander de vérification (période coupée, corbeille). */
    const INFO_FLAGS = ['deleted', 'moved', 'rate_change', 'contract_change'];

    /** Ce qu'un signalement veut dire, en une phrase (bulle de l'écran, colonne des exports). */
    public static function flagText(array $flag): string {
        $dates = implode(', ', array_map(static fn(string $d) => Html::convDate($d), array_slice((array) ($flag['dates'] ?? []), 0, 5)));
        switch ($flag['code']) {
            case 'partial':
                return sprintf(__('Relevé sans compteur couleur écarté (%s) : le relevé complet le plus proche sert à sa place.', 'printgestion'), $dates);
            case 'reset':
                return sprintf(__('Compteur revenu en arrière le %s (remise à zéro ?) : les pages sont comptées de part et d\'autre.', 'printgestion'), $dates);
            case 'reset_before':
                return sprintf(__('Compteur de départ (%s) plus bas que les relevés d\'avant la période : remise à zéro ou relevé faux.', 'printgestion'), $dates);
            case 'anomaly':
                return sprintf(__('Relevé incohérent écarté (%s) : le compteur reprend ensuite sa course.', 'printgestion'), $dates);
            case 'backwards':
                return sprintf(__('Compteur plus bas en fin de période (%s) : aucune page comptée pour la baisse.', 'printgestion'), $dates);
            case 'color_over_total':
                return __('Plus de pages couleur que de pages en tout : compteurs incohérents, pages N&B mises à 0.', 'printgestion');
            case 'jump':
                if ((float) ($flag['ratio'] ?? 0) <= 0) {
                    return sprintf(__('Saut anormal : %s pages, alors que l\'imprimante n\'imprimait plus les 90 jours d\'avant.', 'printgestion'),
                        number_format((int) ($flag['pages'] ?? 0), 0, ',', ' '));
                }
                return sprintf(__('Saut anormal : %1$s pages, %2$s fois le rythme des 90 jours d\'avant.', 'printgestion'),
                    number_format((int) ($flag['pages'] ?? 0), 0, ',', ' '), number_format((float) ($flag['ratio'] ?? 0), 1, ',', ' '));
            case 'client':
                return sprintf(__('Relevé saisi par le client le %1$s à vérifier : %2$s', 'printgestion'), $dates, (string) ($flag['text'] ?? ''));
            case 'manual':
                return sprintf(__('Relevé manuel du %1$s à vérifier : %2$s', 'printgestion'), $dates, (string) ($flag['text'] ?? ''));
            case 'no_reading':
                return __('Aucun relevé sur la période : pages non comptées, relevé à obtenir.', 'printgestion');
            case 'deleted':
                return __('Imprimante à la corbeille : les pages relevées sur la période sont comptées.', 'printgestion');
            case 'moved':
                return sprintf(__('Changement de client : cette ligne couvre %s.', 'printgestion'), PluginPrintgestionPeriod::describe((string) ($flag['dates'][0] ?? ''), (string) ($flag['dates'][1] ?? '')));
            case 'rate_change':
                return sprintf(__('Changement de tarif : cette ligne couvre %s.', 'printgestion'), PluginPrintgestionPeriod::describe((string) ($flag['dates'][0] ?? ''), (string) ($flag['dates'][1] ?? '')));
            case 'contract_change':
                return sprintf(__('Changement de contrat : cette ligne couvre %s.', 'printgestion'), PluginPrintgestionPeriod::describe((string) ($flag['dates'][0] ?? ''), (string) ($flag['dates'][1] ?? '')));
            case 'no_rate':
                return sprintf(__('Contrat « %1$s » sans tarif %2$s : pages comptées à 0 €, tarif à saisir.', 'printgestion'), (string) ($flag['text'] ?? ''),
                    PluginPrintgestionPeriod::describe((string) ($flag['dates'][0] ?? ''), (string) ($flag['dates'][1] ?? '')));
            case 'contract_entity':
                return sprintf(__('Contrat « %s » d\'une autre entité que le client de ces jours-là (imprimante transférée avec son contrat ?).', 'printgestion'), (string) ($flag['text'] ?? ''));
            case 'contract_left':
                return sprintf(__('Retirée du contrat « %1$s » le %2$s : ses pages d\'avant le retrait sont comptées à ce contrat.', 'printgestion'), (string) ($flag['text'] ?? ''), $dates);
            case 'price_ignored':
                return sprintf(__('Forfait de l\'imprimante (%s/mois) non compté : son contrat a déjà un forfait ces jours-là. À retirer de l\'imprimante.', 'printgestion'), (string) ($flag['text'] ?? ''));
            case 'end_unconfirmed':
                return sprintf(__('Le saut tient dans le dernier relevé (%s), qu\'aucun relevé suivant ne confirme encore : à vérifier avant de facturer.', 'printgestion'), $dates);
        }
        return (string) ($flag['code'] ?? '');
    }

    /** Tarif à la page lisible : « 0,008 € », « 0,065 € », « 0,0065 € » (2 à 6 décimales, sans zéros inutiles). */
    public static function formatRate(float $rate): string {
        $text = rtrim(number_format($rate, 6, ',', ' '), '0');
        [$int, $dec] = explode(',', $text) + [1 => ''];
        return $int . ',' . str_pad($dec, 2, '0') . ' €';
    }

    /** Montant lisible : « 1 332,54 € ». */
    public static function formatMoney(float $amount): string {
        return number_format($amount, 2, ',', ' ') . ' €';
    }

    /**
     * Version cachée de computeForPeriod via $GLPI_CACHE (fichiers dans files/_cache/).
     * TTL 10min — suffisant pour un dashboard consulté.
     */
    public static function computeForPeriodCached(string $start, string $end, ?int $entities_id = null, array $filters = []): array {
        global $GLPI_CACHE;

        // Les critères de l'écran font partie de la clé.
        $filters_sig = (int) (bool) ($filters['contract'] ?? true)
            . '_' . (int) (bool) ($filters['counter']  ?? true)
            . '_' . (int) (bool) ($filters['activity'] ?? true);
        // v3 = formule universelle total = max(sources), color = max, bw = total - color
        // v4 = prix du contrat (pages_cost, contract_price, months, contract_price_total) dans chaque ligne
        // v5 = parties de période, signalements, dernier relevé, lignes arrondies ; réglages dans la clé
        // v6 = lignes des forfaits de contrat, sans imprimante (contractfees_id)
        // v7 = pages d'une imprimante retirée de son contrat, jusqu'à la veille
        // Version counter pour invalidation manuelle (refresh dashboard)
        $ver = self::cacheVersion();
        // Le périmètre d'entités de l'utilisateur fait partie de la clé : les lignes
        // calculées sont restreintes à ce périmètre.
        $key = 'plugin_printgestion_billing_v8_' . $ver . '_'
             . md5($start . '|' . $end . '|' . ($entities_id ?? 'all') . '|' . $filters_sig
                 . '|' . PluginPrintgestionSecurity::sessionEntityScopeKey() . '|' . json_encode(self::getSettings()));
        if (isset($GLPI_CACHE) && $GLPI_CACHE->has($key)) {
            $cached = $GLPI_CACHE->get($key);
            if (is_array($cached)) {
                return $cached;
            }
        }

        $started = microtime(true);
        $rows    = self::computeForPeriod($start, $end, $entities_id, $filters);
        PluginPrintgestionLogger::duration(
            'facturation',
            'Calcul du coût à la page',
            $started,
            sprintf('%d ligne(s) retenue(s), du %s au %s', count($rows), $start, $end)
        );
        if (isset($GLPI_CACHE)) {
            $GLPI_CACHE->set($key, $rows, 600);
        }
        return $rows;
    }

    /**
     * Compteur d'invalidation manuelle (bouton « Rafraîchir »), inclus dans la clé du
     * calcul en cache et dans l'empreinte des lignes matérialisées par utilisateur
     * (PluginPrintgestionBillingview::rebuildForUser) : l'incrémenter force les deux.
     */
    public static function cacheVersion(): int {
        global $GLPI_CACHE;
        if (!isset($GLPI_CACHE)) {
            return 0;
        }
        return (int)($GLPI_CACHE->get('plugin_printgestion_billing_ver') ?? 0);
    }

    public static function invalidateCache(): void {
        global $GLPI_CACHE;
        self::$settings = null;
        if (!isset($GLPI_CACHE)) {
            return;
        }
        // PSR-16 ne supporte pas delete-by-pattern : on bump un compteur inclus
        // dans la clé de cache. Toutes les variantes en cache deviennent
        // orphelines et expirent via leur TTL de 10min. Le même compteur entre dans
        // l'empreinte des lignes matérialisées : chaque utilisateur est reconstruit
        // à son prochain affichage.
        $ver = (int)($GLPI_CACHE->get('plugin_printgestion_billing_ver') ?? 0);
        $GLPI_CACHE->set('plugin_printgestion_billing_ver', $ver + 1, 86400);
    }

    // ── Crochets : ce qui change un calcul déjà en cache ───────────────────────

    /** Imprimante liée à un contrat ou déliée (Contract_Item ajouté ou purgé) : la facturation est recalculée. */
    public static function onContractItemChange(CommonDBTM $item): void {
        if ((string) ($item->fields['itemtype'] ?? $item->input['itemtype'] ?? '') === 'Printer') {
            self::invalidateCache();
        }
    }

    /** Contrat modifié (dates, durée, reconduction, corbeille) : la période d'un contrat change ce qui est facturé. */
    public static function onContractPreUpdate(CommonDBTM $item): void {
        foreach (['begin_date', 'duration', 'renewal', 'is_deleted', 'entities_id', 'is_recursive'] as $field) {
            if (array_key_exists($field, (array) $item->input) && (string) $item->input[$field] !== (string) ($item->fields[$field] ?? '')) {
                self::invalidateCache();
                return;
            }
        }
    }

    /** Imprimante ou contrat mis à la corbeille : recalcul. */
    public static function onItemDelete(CommonDBTM $item): void {
        self::invalidateCache();
    }

    /** Transfert vers une autre entité (crochet natif item_transfer) : une imprimante change de client. */
    public static function onTransfer($params): void {
        if (is_array($params) && in_array((string) ($params['type'] ?? ''), ['Printer', 'Contract'], true)) {
            self::invalidateCache();
        }
    }

    /**
     * Consolide les lignes par client (entité GLPI) : sommes des lignes déjà arrondies (le total d'un client est
     * exactement la somme de ce qu'affiche le détail), imprimantes à vérifier.
     */
    public static function groupByClient(array $rows): array {
        $out     = [];
        $counted = [];
        foreach ($rows as $r) {
            $eid = (int)$r['entities_id'];
            if (!isset($out[$eid])) {
                $out[$eid] = [
                    'entities_id' => $eid,
                    'entity_name' => $r['entity_name'],
                    'printers'    => 0,
                    'pages_nb'    => 0,
                    'pages_color' => 0,
                    'contract_price_total' => 0.0,
                    'total_cost'  => 0.0,
                    'flagged'     => 0,
                    'flags_text'  => '',
                    'to_check'    => false,
                ];
            }
            // Une imprimante coupée en deux parties (changement de tarif) reste une imprimante ; un forfait n'en est pas une.
            if (!PluginPrintgestionContractfee::isLine($r) && !isset($counted[$eid][(int) $r['printers_id']])) {
                $counted[$eid][(int) $r['printers_id']] = true;
                $out[$eid]['printers']++;
            }
            $out[$eid]['pages_nb']    += $r['pages_nb'];
            $out[$eid]['pages_color'] += $r['pages_color'];
            $out[$eid]['contract_price_total'] = round($out[$eid]['contract_price_total'] + (float) ($r['contract_price_total'] ?? 0), 2);
            $out[$eid]['total_cost']  = round($out[$eid]['total_cost'] + (float) $r['total_cost'], 2);
            if (!empty($r['to_check'])) {
                $out[$eid]['flagged']++;
                $out[$eid]['to_check'] = true;
                // Les CLIENT_FLAGS_MAX premières imprimantes nommées, les autres comptées : un client de 2 000 imprimantes
                // ne fait pas déborder la cellule ni la colonne de la table.
                if ($out[$eid]['flagged'] <= self::CLIENT_FLAGS_MAX) {
                    $short = array_intersect_key(self::flagLabels(), array_fill_keys(explode(',', (string) ($r['flags_codes'] ?? '')), true));
                    $out[$eid]['flags_text'] .= ($out[$eid]['flags_text'] !== '' ? ' ; ' : '') . $r['printer_name'] . ' : ' . implode(', ', $short);
                }
            }
        }
        foreach ($out as $eid => $client) {
            if ($client['flagged'] > self::CLIENT_FLAGS_MAX) {
                $out[$eid]['flags_text'] .= ' ; ' . sprintf(__('… et %d autres', 'printgestion'), $client['flagged'] - self::CLIENT_FLAGS_MAX);
            }
        }
        usort($out, fn($a, $b) => $b['total_cost'] <=> $a['total_cost']);
        return array_values($out);
    }

    /** Imprimantes à vérifier nommées sur la ligne d'un client (vue par client), les autres comptées. */
    const CLIENT_FLAGS_MAX = 20;

    // ── Réglages : carte de la configuration ───────────────────────────────────

    /** Bornes des réglages enregistrés (front/config.form.php) : nom du champ => valeur bornée. */
    public static function settingsFromForm(array $post): array {
        $bool = static fn(string $key): int => ((int) ($post[$key] ?? 0) === 1) ? 1 : 0;
        return [
            'billing_skip_partial'   => $bool('billing_skip_partial'),
            'billing_reset_segments' => $bool('billing_reset_segments'),
            'billing_jump_factor'    => max(0, min(100, (int) ($post['billing_jump_factor'] ?? 5))),
            'billing_jump_min_pages' => max(0, min(1000000, (int) ($post['billing_jump_min_pages'] ?? 1000))),
            'billing_require_color'  => $bool('billing_require_color'),
            'billing_split_entity'   => $bool('billing_split_entity'),
            'billing_prorate_price'  => $bool('billing_prorate_price'),
            'billing_show_unread'    => $bool('billing_show_unread'),
            'billing_catchup_max'    => max(0, min(60, (int) ($post['billing_catchup_max'] ?? 12))),
        ];
    }

    /**
     * Carte « Coût à la page » de la configuration : ce qui protège une facture. Peu de texte : chaque réglage dit le
     * détail dans sa bulle. Champs lus par front/config.form.php (settingsFromForm()), témoin billing_posted.
     */
    public static function showConfigCard(array $fields): void {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $switch = static function (string $name, string $label, string $tip) use ($fields): void {
            PluginPrintgestionConfig::configField('checkbox', $name, $fields[$name] ?? 1, $label, [
                'id' => 'pg-' . $name, 'helper' => $tip,
            ]);
        };
        $number = static function (string $name, string $label, string $tip, int $value, int $min, int $max): void {
            PluginPrintgestionConfig::configField('number', $name, $value, $label, [
                'id' => 'pg-' . $name, 'min' => $min, 'max' => $max, 'helper' => $tip,
            ]);
        };
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-report-money me-2'></i>"
            . $esc(__('Facturation à la page', 'printgestion')) . "</h3></div><div class='card-body'>";
        echo "<input type='hidden' name='billing_posted' value='1'><div class='row'>";
        $switch('billing_skip_partial', __('Relevé sans compteur couleur : prendre le relevé complet le plus proche', 'printgestion'),
            __('Imprimante couleur : un relevé qui n\'a qu\'un total (page client incomplète, saisie partielle, inventaire partiel) ferait passer toutes ses pages en N&B, puis en couleur le mois suivant. Il est écarté, la ligne est signalée.', 'printgestion'));
        $switch('billing_reset_segments', __('Compteur remis à zéro : compter les pages de part et d\'autre', 'printgestion'),
            __('Carte remplacée, compteur réinitialisé : les pages d\'avant et d\'après la chute sont additionnées au lieu de 0. Jusqu\'à deux relevés incohérents de suite sont écartés (au-delà, c\'est une vraie chute). Toujours signalé.', 'printgestion'));
        $switch('billing_require_color', __('Compteur couleur obligatoire pour une imprimante couleur', 'printgestion'),
            __('Relevé manuel du technicien et page du client : un compteur total sans compteur couleur est refusé sur une imprimante couleur.', 'printgestion'));
        $switch('billing_split_entity', __('Imprimante changée de client : couper la période', 'printgestion'),
            __('Chaque client reçoit les pages de ses jours, d\'après l\'historique de l\'imprimante (transfert, changement d\'entité).', 'printgestion'));
        $switch('billing_prorate_price', __('Forfaits mensuels au prorata des jours', 'printgestion'),
            __('Mois entier = 1 mois ; mois entamé = jours couverts / jours du mois, seulement les jours où un contrat est en cours. Coupé : chaque mois entamé compte pour un mois entier.', 'printgestion'));
        $switch('billing_show_unread', __('Montrer les imprimantes à vérifier, même sans page', 'printgestion'),
            __('Le critère « avec au moins une page imprimée » ne cache plus une imprimante qui n\'a pas été relevée sur la période, ou dont le relevé a été écarté : elle reste, signalée (« aucun relevé sur la période »…), avec la date de son dernier relevé.', 'printgestion'));
        echo "</div><div class='row mt-1'>";
        $number('billing_jump_factor', __('Saut anormal : fois le rythme habituel', 'printgestion'),
            __('Pages de la période au-delà de ce nombre de fois le rythme des 90 jours d\'avant (pages par jour × jours de la période) : ligne signalée « saut anormal ». 0 : pas de détection.', 'printgestion'),
            (int) ($fields['billing_jump_factor'] ?? 5), 0, 100);
        $number('billing_jump_min_pages', __('Saut anormal : au moins (pages)', 'printgestion'),
            __('En dessous de ce nombre de pages, jamais de saut signalé : une petite imprimante qui double son volume n\'est pas une erreur.', 'printgestion'),
            (int) ($fields['billing_jump_min_pages'] ?? 1000), 0, 1000000);
        $number('billing_catchup_max', __('Envois programmés en retard : périodes rattrapées par passage', 'printgestion'),
            __('Une tâche arrêtée plusieurs mois envoie ensuite chaque période manquée, au plus ce nombre par passage. 0 : seulement la dernière période, comme avant.', 'printgestion'),
            (int) ($fields['billing_catchup_max'] ?? 12), 0, 60);
        echo "</div></div></div>";
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
