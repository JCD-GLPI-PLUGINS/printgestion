<?php
/**
 * PluginPrintgestionBilling — Point 6 : calcul coût à la page + consolidation.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBilling extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_billing';

    static function getTypeName($nb = 0) {
        return __('Facturation Print Gestion', 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_billing';
        }
        return parent::getTable($classname);
    }

    /**
     * Calcule les coûts par imprimante pour une période donnée.
     * Retourne une liste de lignes consolidées.
     */
    /**
     * @param array $filters critères de l'écran Facturation (jamais un réglage) : 'contract', 'counter', 'activity'
     *                       (bool, vrai par défaut) — imprimantes liées à un contrat, avec un compteur, avec de l'activité.
     * @param int[]|null $scope null : les entités de l'utilisateur connecté (écrans, export). Une liste d'entités :
     *                       exactement celles-là, sans session — l'envoi programmé des compteurs, lancé par une tâche
     *                       automatique (PluginPrintgestionBillingschedule), qui a déjà contrôlé le client à sa création.
     */
    public static function computeForPeriod(string $start, string $end, ?int $entities_id = null, array $filters = [], ?array $scope = null): array {
        global $DB;

        $require_contract = (bool) ($filters['contract'] ?? true);
        $require_counter  = (bool) ($filters['counter']  ?? true);
        $require_activity = (bool) ($filters['activity'] ?? true);

        $rows = [];

        $criteria = [
            'SELECT' => [
                'p.id AS printers_id',
                'p.name AS printer_name',
                'p.serial',
                'p.entities_id',
                'e.completename AS entity_name',
            ],
            'FROM'      => 'glpi_printers AS p',
            'LEFT JOIN' => [
                'glpi_entities AS e' => [
                    'ON' => ['p' => 'entities_id', 'e' => 'id'],
                ],
            ],
            'WHERE' => [
                'p.is_deleted'  => 0,
                'p.is_template' => 0,
            ],
            'ORDER' => ['e.completename', 'p.name'],
        ];

        if ($scope !== null) {
            // Envoi programmé : les entités du client, rien d'autre (liste vide : aucune imprimante).
            $criteria['WHERE']['p.entities_id'] = array_values(array_map('intval', $scope)) ?: [-1];
        } else {
            if ($entities_id !== null && $entities_id >= 0) {
                $criteria['WHERE']['p.entities_id'] = $entities_id;
            }
            // Calcul destiné à l'affichage et à l'export : toujours limité aux entités
            // de l'utilisateur connecté, même si le filtre d'entité est vide ou manipulé.
            $criteria['WHERE'][] = getEntitiesRestrictCriteria('p', '', '', true);
        }

        // Tout ce que la boucle lit est chargé d'avance, en quelques requêtes pour tout le parc : contrats liés,
        // compteurs de début et de fin, noms des contrats ; tarifs une fois par contrat. Plus aucune requête par
        // imprimante (2 500 imprimantes : moins d'une seconde au lieu de 8 à 10).
        $printers = iterator_to_array($DB->request($criteria), false);
        $ids      = array_map(static fn(array $p) => (int) $p['printers_id'], $printers);
        PluginPrintgestionContractrate::preloadLinkedContracts($ids);
        try {
            $contracts = [];
            foreach ($ids as $printers_id) {
                $contracts[$printers_id] = PluginPrintgestionContractrate::getContractIdForPrinter($printers_id);
            }
        } finally {
            PluginPrintgestionContractrate::clearLinkedContracts();
        }

        // Imprimante écartée de toute façon (filtre contrat) : inutile de lire ses compteurs.
        $kept         = $require_contract ? array_keys(array_filter($contracts)) : $ids;
        $all_counters = PluginPrintgestionPrinterCostsTab::getCountersForPrinters($kept, $start, $end);

        $names_by_contract = [0 => '—'];
        foreach (array_chunk(array_values(array_unique(array_filter($contracts))), 500) as $chunk) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_contracts', 'WHERE' => ['id' => $chunk]]) as $c) {
                $names_by_contract[(int) $c['id']] = (string) $c['name'];
            }
        }
        // Tarifs de tous les contrats en une requête (une par contrat avant : 300 clients, 300 requêtes).
        $rates_by_contract = PluginPrintgestionContractrate::getRatesForContracts(array_values(array_unique(array_filter($contracts))));
        $zero              = ['start_nb' => 0, 'end_nb' => 0, 'start_color' => 0, 'end_color' => 0];
        // Prix du contrat (forfait mensuel, rare) : × mois entamés de la période (1 pour un mois, 3 pour un trimestre).
        $months            = PluginPrintgestionPeriod::monthsCovered($start, $end);

        foreach ($printers as $p) {
            $printers_id  = (int)$p['printers_id'];
            $contracts_id = $contracts[$printers_id] ?? 0;

            if ($require_contract && $contracts_id === 0) {
                continue;
            }

            // Tarif de l'imprimante s'il en a un (type par type), sinon celui du contrat, lu une fois par contrat.
            $rates        = PluginPrintgestionPrinterrate::getRatesForPrinter(
                $printers_id,
                $rates_by_contract[$contracts_id] ??= PluginPrintgestionContractrate::getRatesForContract($contracts_id)
            );
            $counters     = $all_counters[$printers_id] ?? $zero;

            $delta_nb    = max(0, $counters['end_nb']    - $counters['start_nb']);
            $delta_color = max(0, $counters['end_color'] - $counters['start_color']);
            $pages_cost  = $delta_nb * $rates['nb'] + $delta_color * $rates['color'];
            $price       = PluginPrintgestionPrinterrate::contractPriceFor($rates['price'], $months);
            $cost        = $pages_cost + $price;

            $contract_name = $names_by_contract[$contracts_id] ?? '—';

            // Filtres de l'écran Facturation (3 interrupteurs, ON par défaut) :
            //   - contract : n'affiche que les imprimantes avec contrat
            //   - counter  : n'affiche que celles avec au moins un log
            //   - activity : n'affiche que celles avec N&B ou Couleur > 0
            $has_counter  = ($counters['end_nb'] > 0 || $counters['end_color'] > 0
                          || $counters['start_nb'] > 0 || $counters['start_color'] > 0);

            // Activité = au moins une page imprimée (N&B OU couleur) sur la période.
            // Une imprimante couleur qui n'imprime qu'en N&B ce mois-ci compte quand même.
            $has_activity = ($delta_nb > 0 || $delta_color > 0);

            // Un prix du contrat est dû même sans page imprimée ni compteur : l'imprimante reste dans la liste.
            $has_price    = $price > 0;

            if ($require_counter && !$has_counter && !$has_price) {
                continue;
            }
            if ($require_activity && !$has_activity && !$has_price) {
                continue;
            }
            // Aucun filtre de sécurité : si l'admin décoche tout, toutes les imprimantes
            // (y compris celles sans contrat ET sans compteur) sont affichées.

            $rows[] = [
                'printers_id'          => $printers_id,
                'printer_name'         => (string)$p['printer_name'],
                'serial'               => (string)($p['serial'] ?? ''),
                'entities_id'          => (int)$p['entities_id'],
                'entity_name'          => (string)($p['entity_name'] ?? ''),
                'contracts_id'         => $contracts_id,
                'contract_name'        => $contract_name,
                'pages_nb'             => $delta_nb,
                'pages_color'          => $delta_color,
                // Relevés de début et de fin de période (feuille « Compteurs » de l'envoi programmé).
                'start_nb'             => (int) $counters['start_nb'],
                'end_nb'               => (int) $counters['end_nb'],
                'start_color'          => (int) $counters['start_color'],
                'end_color'            => (int) $counters['end_color'],
                'rate_nb'              => $rates['nb'],
                'rate_color'           => $rates['color'],
                // Pages × tarifs, puis prix du contrat de la période (prix mensuel × mois, 0 sans prix du contrat).
                'pages_cost'           => $pages_cost,
                'contract_price'       => $rates['price'],
                'months'               => $months,
                'contract_price_total' => $price,
                'total_cost'           => $cost,
            ];
        }

        return $rows;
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
        // Version counter pour invalidation manuelle (refresh dashboard)
        $ver = self::cacheVersion();
        // Le périmètre d'entités de l'utilisateur fait partie de la clé : les lignes
        // calculées sont restreintes à ce périmètre.
        $key = 'plugin_printgestion_billing_v4_' . $ver . '_'
             . md5($start . '|' . $end . '|' . ($entities_id ?? 'all') . '|' . $filters_sig
                 . '|' . PluginPrintgestionSecurity::sessionEntityScopeKey());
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
            sprintf('%d imprimante(s) retenue(s), du %s au %s', count($rows), $start, $end)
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

    /**
     * Consolide les lignes par client (entité GLPI).
     */
    public static function groupByClient(array $rows): array {
        $out = [];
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
                ];
            }
            $out[$eid]['printers']++;
            $out[$eid]['pages_nb']    += $r['pages_nb'];
            $out[$eid]['pages_color'] += $r['pages_color'];
            $out[$eid]['contract_price_total'] += (float) ($r['contract_price_total'] ?? 0);
            $out[$eid]['total_cost']  += $r['total_cost'];
        }
        usort($out, fn($a, $b) => $b['total_cost'] <=> $a['total_cost']);
        return array_values($out);
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
