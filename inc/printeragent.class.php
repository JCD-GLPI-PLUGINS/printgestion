<?php
/**
 * PluginPrintgestionPrinteragent — sonde responsable d'une imprimante inventoriée en SNMP (module Collecte
 * SNMP / Déploiement Agent, phase 4).
 *
 * La carte native « Informations d'inventaire » d'une imprimante n'indique aucun agent : GLPI ne garde le
 * lien agent ↔ actif que pour les ordinateurs. Ce bloc retrouve les sondes par preuves (cibles directes, plages IP
 * et tâches de GLPI Inventory, raccordements, dernier inventaire réseau), dit pour chacune si elle relève vraiment
 * l'imprimante selon la règle de GLPI Inventory (PluginPrintgestionEntityscope), et n'affiche que ce qui manque :
 * nom de l'agent (lien vers sa fiche native), version, dernier contact, date du dernier inventaire réseau réussi de
 * l'imprimante. Une sonde qui la voit sans la relever le dit, avec la raison et les gestes (déplacer la sonde, puis
 * « Relever quand même »). Noms masqués hors des entités de l'utilisateur.
 *
 * Emplacement : dans la carte native quand l'utilisateur la voit (droit Inventaire en lecture, imprimante
 * dynamique), sinon sous le formulaire de l'imprimante. Droit : Déploiement en lecture.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinteragent {

    /** Module actif, droit Déploiement en lecture, imprimante enregistrée et visible. */
    private static function canShow(CommonGLPI $item): bool {
        return $item instanceof Printer
            && (int) $item->getID() > 0
            && PluginPrintgestionConfig::isFeatureEnabled('deploiement')
            && Session::haveRight('plugin_printgestion_deploiement', READ)
            && $item->canViewItem();
    }

    /** La carte native « Informations d'inventaire » est-elle affichée pour cet utilisateur ? */
    private static function nativeCardShown(Printer $printer): bool {
        return Session::haveRight('inventory', READ) && $printer->isDynamic();
    }

    /** Hook AUTOINVENTORY_INFORMATION : bloc dans la carte native. */
    public static function showInInventoryCard($item): void {
        if (self::canShow($item) && self::nativeCardShown($item)) {
            self::render($item, true);
        }
    }

    /** Hook POST_ITEM_FORM : bloc sous le formulaire, quand la carte native n'est pas affichée. */
    public static function showAfterForm(array $params): void {
        $item = $params['item'] ?? null;
        if ($item instanceof CommonGLPI && self::canShow($item) && !self::nativeCardShown($item)) {
            self::render($item, false);
        }
    }

    /** L'identifiant SNMP de la fiche existe-t-il (corbeille des identifiants comprise, comme GLPI Inventory) ? */
    private static function hasSnmpCredential(Printer $printer): bool {
        $credentials_id = (int) ($printer->fields['snmpcredentials_id'] ?? 0);
        return $credentials_id > 0 && countElementsInTable(SNMPCredential::getTable(), ['id' => $credentials_id]) > 0;
    }

    /**
     * Sondes liées à l'imprimante, trouvées par preuves (lectures indexées, aucune recherche dans le texte des
     * journaux) :
     *  - jobs GLPI Inventory qui la ciblent directement ;
     *  - jobs dont une plage contient une de ses adresses IPv4 : à portée selon la règle de Print Gestion
     *    (Entityscope::probeReaches : celle de GLPI Inventory, et pour une imprimante d'une entité mère, une sonde qui
     *    l'a vue), ou hors de portée — seulement pour une sonde qui l'a vue par ailleurs, les adresses privées se
     *    répétant d'un client à l'autre ;
     *  - raccordements dont la découverte l'a trouvée (adresses du raccordement, index par imprimante) ;
     *  - sonde de son dernier inventaire réseau, à défaut de sa dernière découverte (journaux d'import).
     *
     * @param array $dates PluginPrintgestionCollect::getImportDates() de l'imprimante
     * @return array agents_id => ['agent' => ligne glpi_agents, 'sources' => string[], 'resume' => string[],
     *     'reads' => bool (une tâche d'inventaire réseau active la relève), 'outside' => bool (relevée par cible directe
     *     hors de la règle des plages), 'entity' => int (entité des plages, tâches ou raccordement en cause, -1 si
     *     inconnue), 'raccordements' => int[], 'why' => string (pourquoi elle n'est pas relevée)]
     */
    public static function getProbes(Printer $printer, array $dates = []): array {
        global $DB;

        $printers_id    = (int) $printer->getID();
        $printer_entity = (int) $printer->fields['entities_id'];
        $has_snmp       = self::hasSnmpCredential($printer);
        $index          = PluginPrintgestionEntityscope::getInventoryJobs();
        $hit_ranges     = self::getHitRanges(self::getIps($printers_id), $index);
        // Preuve qu'exige une imprimante d'une entité mère de la plage (Entityscope::probeReaches()) : lue seulement
        // si une plage qui la contient est dans une de ses entités filles.
        $seen           = [];
        foreach (array_keys($hit_ranges) as $range_id) {
            if (PluginPrintgestionEntityscope::isStrictAncestor($index['ranges'][$range_id]['entities_id'], $printer_entity)) {
                $seen = PluginPrintgestionEntityscope::getSightings([$printers_id], isset($dates['agents_id']) ? [$printers_id => $dates] : null);
                break;
            }
        }
        $evidence       = [];
        $unreached      = [];
        $add            = static function (int $agents_id, int $entity) use (&$evidence): void {
            $evidence[$agents_id] ??= [
                'sources' => [], 'resume' => [], 'reads' => false, 'outside' => false, 'entity' => $entity,
                'raccordements' => [], 'unreached' => [], 'inactive' => false,
            ];
            if ($evidence[$agents_id]['entity'] < 0) {
                $evidence[$agents_id]['entity'] = $entity;
            }
        };
        $task_label   = static fn(array $job): string => Session::haveAccessToEntity($job['task_entities_id'])
            ? sprintf(__('tâche « %s »', 'printgestion'), $job['task_name'])
            : __('tâche d\'une entité hors de vos droits', 'printgestion');
        $range_label  = static fn(array $range): string => Session::haveAccessToEntity($range['entities_id'])
            ? sprintf(__('plage « %s »', 'printgestion'), $range['name'])
            : __('plage d\'une entité hors de vos droits', 'printgestion');
        $method_label = static fn(array $job): string => PluginPrintgestionCollectsetup::getMethodLabel($job['method'])
            . ($job['task_active'] ? '' : ' ' . __('(désactivée)', 'printgestion'));

        // Cibles directes : relevée quelle que soit son entité (« Relever quand même »).
        foreach ($index['by_printer'][$printers_id] ?? [] as $jobs_id) {
            $job = $index['jobs'][$jobs_id];
            foreach ($job['agent_ids'] as $agents_id) {
                $add($agents_id, $job['task_entities_id']);
                $evidence[$agents_id]['sources'][] = sprintf(__('%1$s : %2$s, imprimante ciblée directement', 'printgestion'), $method_label($job), $task_label($job));
                $evidence[$agents_id]['resume'][]  = $method_label($job);
                if ($job['method'] === 'networkinventory' && $job['task_active']) {
                    $evidence[$agents_id]['reads']   = $evidence[$agents_id]['reads'] || $has_snmp;
                    $evidence[$agents_id]['outside'] = $evidence[$agents_id]['outside']
                        || !PluginPrintgestionEntityscope::inventoryReaches($job['task_entities_id'], $printer_entity);
                } elseif ($job['method'] === 'networkinventory') {
                    $evidence[$agents_id]['inactive'] = true;
                }
            }
        }

        // Plages qui contiennent une de ses adresses : à portée, la sonde la relève ; hors de portée, gardé pour plus bas.
        // Plage d'une entité fille et sonde qui ne l'a jamais vue : ni relevée, ni « hors de portée » — l'adresse est
        // sans doute celle d'un autre appareil chez ce client ; rien à dire de cette sonde.
        foreach ($index['jobs'] as $job) {
            foreach ($job['range_ids'] as $range_id) {
                if (!isset($hit_ranges[$range_id])) {
                    continue;
                }
                $range  = $index['ranges'][$range_id];
                $within = PluginPrintgestionEntityscope::inventoryReaches($range['entities_id'], $printer_entity);
                foreach ($job['agent_ids'] as $agents_id) {
                    $reach = !$job['restrict']
                        || PluginPrintgestionEntityscope::probeReaches($range['entities_id'], $printer_entity, isset($seen[$agents_id][$printers_id]));
                    if (!$reach && $within) {
                        continue;
                    }
                    if (!$reach) {
                        $unreached[$agents_id][] = [$job, $range];
                        continue;
                    }
                    $add($agents_id, $range['entities_id']);
                    $evidence[$agents_id]['sources'][] = sprintf(__('%1$s : %2$s, %3$s', 'printgestion'), $method_label($job), $task_label($job), $range_label($range));
                    $evidence[$agents_id]['resume'][]  = $method_label($job);
                    if ($job['method'] === 'networkinventory' && $job['task_active']) {
                        $evidence[$agents_id]['reads'] = $evidence[$agents_id]['reads'] || $has_snmp;
                    } elseif ($job['method'] === 'networkinventory') {
                        $evidence[$agents_id]['inactive'] = true;
                    }
                }
            }
        }

        // Raccordements dont la découverte l'a trouvée (index sur l'imprimante), abandonnés exceptés.
        foreach ($DB->request([
            'SELECT'     => ['r.id', 'r.agents_id', 'r.entities_id'],
            'DISTINCT'   => true,
            'FROM'       => PluginPrintgestionRaccordement::IPS_TABLE . ' AS i',
            'INNER JOIN' => [
                PluginPrintgestionRaccordement::getTable() . ' AS r' => ['ON' => ['i' => 'plugin_printgestion_raccordements_id', 'r' => 'id']],
            ],
            'WHERE'      => [
                'i.itemtype'  => Printer::class,
                'i.items_id'  => $printers_id,
                'r.agents_id' => ['>', 0],
                'NOT'         => ['r.status' => PluginPrintgestionRaccordement::STATUS_ABANDONED],
            ],
            'ORDER'      => ['r.id DESC'],
        ]) as $row) {
            $agents_id = (int) $row['agents_id'];
            $add($agents_id, (int) $row['entities_id']);
            $evidence[$agents_id]['raccordements'][] = (int) $row['id'];
            $evidence[$agents_id]['sources'][]       = sprintf(__('Trouvée par la découverte du raccordement n° %d', 'printgestion'), (int) $row['id']);
        }

        // Journaux d'import : sonde de son dernier inventaire réseau, à défaut de sa dernière découverte.
        if ((int) ($dates['agents_id'] ?? 0) > 0) {
            $agents_id = (int) $dates['agents_id'];
            $add($agents_id, -1);
            $evidence[$agents_id]['sources'][] = !empty($dates['snmp'])
                ? __('Sonde de son dernier inventaire réseau', 'printgestion')
                : __('Sonde de sa dernière découverte', 'printgestion');
        }

        // Plages hors de portée : dites seulement pour une sonde qui l'a vue par ailleurs.
        foreach ($unreached as $agents_id => $pairs) {
            if (!isset($evidence[$agents_id])) {
                continue;
            }
            foreach ($pairs as [$job, $range]) {
                // La découverte n'est filtrée par entité nulle part dans GLPI Inventory : c'est souvent elle qui a
                // trouvé l'imprimante. Seul l'inventaire réseau est « hors de portée ».
                if ($job['method'] !== 'networkinventory') {
                    $evidence[$agents_id]['sources'][] = sprintf(__('%1$s : %2$s, %3$s', 'printgestion'), $method_label($job), $task_label($job), $range_label($range));
                    continue;
                }
                $evidence[$agents_id]['unreached'][$range['entities_id']] = true;
                if (!$evidence[$agents_id]['reads']) {
                    // L'entité qui explique qu'elle ne soit pas relevée : celle de ses plages.
                    $evidence[$agents_id]['entity'] = $range['entities_id'];
                }
                $evidence[$agents_id]['sources'][] = sprintf(
                    __('%1$s : %2$s, %3$s — hors de portée (%4$s)', 'printgestion'),
                    $method_label($job),
                    $task_label($job),
                    $range_label($range),
                    PluginPrintgestionEntityscope::relationLabel(PluginPrintgestionEntityscope::relation($printer_entity, $range['entities_id']))
                );
            }
        }

        $sources = [];
        $resumes = [];
        foreach ($evidence as $agents_id => $e) {
            $sources[$agents_id] = $e['sources'];
            $resumes[$agents_id] = $e['resume'];
        }
        $probes = self::loadAgents($sources, $resumes);
        foreach (array_keys($probes) as $agents_id) {
            $e = $evidence[$agents_id];
            $probes[$agents_id] += [
                'reads'         => $e['reads'],
                'outside'       => $e['reads'] && $e['outside'],
                'entity'        => $e['entity'],
                'raccordements' => array_values(array_unique($e['raccordements'])),
                'why'           => $e['reads'] ? '' : self::whyNotRead($e, $has_snmp, $printer_entity),
            ];
        }
        return $probes;
    }

    /** Pourquoi une sonde qui voit l'imprimante ne la relève pas : la première raison qui bloque. */
    private static function whyNotRead(array $e, bool $has_snmp, int $printer_entity): string {
        if ($e['unreached'] !== []) {
            $entity = (int) array_key_first($e['unreached']);
            return sprintf(
                __('ses plages sont dans %1$s (%2$s) : GLPI Inventory ne relève depuis une plage que son entité et ses entités mères', 'printgestion'),
                PluginPrintgestionEntityscope::entityLabel($entity),
                PluginPrintgestionEntityscope::relationLabel(PluginPrintgestionEntityscope::relation($printer_entity, $entity))
            );
        }
        if (!$has_snmp) {
            return __('pas d\'identifiant SNMP sur sa fiche : GLPI Inventory ne la relève pas', 'printgestion');
        }
        if ($e['inactive']) {
            return __('sa tâche d\'inventaire réseau est désactivée', 'printgestion');
        }
        if ($e['entity'] >= 0 && !PluginPrintgestionEntityscope::inventoryReaches((int) $e['entity'], $printer_entity)) {
            return sprintf(
                __('la sonde travaille pour %1$s (%2$s) : GLPI Inventory ne relève depuis une plage que son entité et ses entités mères', 'printgestion'),
                PluginPrintgestionEntityscope::entityLabel((int) $e['entity']),
                PluginPrintgestionEntityscope::relationLabel(PluginPrintgestionEntityscope::relation($printer_entity, (int) $e['entity']))
            );
        }
        return __('aucune de ses tâches d\'inventaire réseau actives ne la vise aujourd\'hui', 'printgestion');
    }

    /** Adresses IPv4 de l'imprimante : entier => adresse. */
    private static function getIps(int $printers_id): array {
        global $DB;

        $ips = [];
        foreach ($DB->request([
            'SELECT'   => ['name'],
            'DISTINCT' => true,
            'FROM'     => 'glpi_ipaddresses',
            'WHERE'    => ['mainitemtype' => Printer::class, 'mainitems_id' => $printers_id, 'version' => 4, 'is_deleted' => 0],
        ]) as $row) {
            $long = ip2long(trim((string) $row['name']));
            if ($long !== false) {
                $ips[$long] = trim((string) $row['name']);
            }
        }
        return $ips;
    }

    /** Plages de GLPI Inventory (toutes entités) qui contiennent une de ces adresses : range_id => adresse. */
    private static function getHitRanges(array $ips, array $index): array {
        $hits = [];
        if ($ips === []) {
            return $hits;
        }
        foreach ($index['ranges'] as $range_id => $range) {
            foreach ($ips as $long => $ip) {
                if (PluginPrintgestionEntityscope::rangeContains($range, (int) $long)) {
                    $hits[$range_id] = $ip;
                    break;
                }
            }
        }
        return $hits;
    }

    /** Lignes glpi_agents des sondes trouvées, avec leurs sources. */
    private static function loadAgents(array $sources, array $resumes = []): array {
        global $DB;

        if (empty($sources)) {
            return [];
        }
        $probes = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name', 'version', 'last_contact', 'entities_id'],
            'FROM'   => Agent::getTable(),
            'WHERE'  => ['id' => array_keys($sources)],
            'ORDER'  => ['last_contact DESC'],
        ]) as $agent) {
            $detail = array_values(array_unique($sources[(int) $agent['id']]));
            $court  = array_values(array_unique($resumes[(int) $agent['id']] ?? []));
            $probes[(int) $agent['id']] = [
                'agent'   => $agent,
                'sources' => $detail,
                // Sans résumé (sonde retrouvée par un raccordement ou les journaux d'import), la première phrase du
                // détail est déjà courte.
                'resume'  => $court !== [] ? $court : array_slice($detail, 0, 1),
            ];
        }
        return $probes;
    }

    /**
     * Aucune sonde : la vraie raison, au niveau de l'imprimante (corbeille, GLPI Inventory absent, pas d'adresse,
     * plage à portée sans tâche, aucune plage à portée), et l'identifiant SNMP manquant en plus.
     */
    private static function noProbeReason(Printer $printer): string {
        $printer_entity = (int) $printer->fields['entities_id'];
        if ((int) $printer->fields['is_deleted'] === 1) {
            return __('À la corbeille : GLPI Inventory ne la relève plus.', 'printgestion');
        }
        $index = PluginPrintgestionEntityscope::getInventoryJobs();
        if (!$index['available']) {
            return __('GLPI Inventory n\'est pas actif sur ce serveur : aucune sonde ne la relève.', 'printgestion');
        }
        $ips = self::getIps((int) $printer->getID());
        if ($ips === []) {
            return __('Aucune adresse IPv4 sur sa fiche : aucune plage IP ne peut la contenir.', 'printgestion');
        }
        $snmp_note = self::hasSnmpCredential($printer)
            ? ''
            : ' ' . __('Sa fiche n\'a pas non plus d\'identifiant SNMP : GLPI Inventory ne la relèverait pas.', 'printgestion');
        // Plages qu'une tâche d'inventaire réseau active confie à une sonde, restreinte à l'entité de la tâche.
        $active = [];
        foreach ($index['jobs'] as $job) {
            if ($job['method'] === 'networkinventory' && $job['task_active'] && $job['restrict'] && $job['agent_ids'] !== []) {
                $active += array_fill_keys($job['range_ids'], true);
            }
        }
        $unseen = null;
        foreach (array_keys(self::getHitRanges($ips, $index)) as $range_id) {
            $range = $index['ranges'][$range_id];
            if (!PluginPrintgestionEntityscope::inventoryReaches($range['entities_id'], $printer_entity)) {
                continue;
            }
            // Plage d'une entité fille, avec ses sondes : aucune ne l'a vue (Entityscope::probeReaches()).
            if (isset($active[$range_id]) && PluginPrintgestionEntityscope::isStrictAncestor($range['entities_id'], $printer_entity)) {
                $unseen ??= $range;
                continue;
            }
            return (Session::haveAccessToEntity($range['entities_id'])
                ? sprintf(__('La plage « %s » contient son adresse, mais aucune tâche d\'inventaire réseau active ne la confie à une sonde.', 'printgestion'), $range['name'])
                : __('Une plage d\'une entité hors de vos droits contient son adresse, mais aucune tâche d\'inventaire réseau active ne la confie à une sonde.', 'printgestion'))
                . $snmp_note;
        }
        if ($unseen !== null) {
            return sprintf(
                __('Une plage de %s (entité fille) contient son adresse, mais aucune de ses sondes ne l\'a trouvée : une imprimante d\'une entité mère n\'est confiée qu\'à une sonde qui l\'a vue.', 'printgestion'),
                PluginPrintgestionEntityscope::entityLabel((int) $unseen['entities_id'])
            ) . $snmp_note;
        }
        return sprintf(
            __('Aucune plage IP de son entité ou de ses entités filles ne contient son adresse %s : GLPI Inventory ne la relève pas depuis les plages d\'une autre entité.', 'printgestion'),
            implode(', ', array_slice($ips, 0, 3))
        ) . $snmp_note;
    }

    /** Conséquence de la relation entre l'entité de l'imprimante et celle des plages de la sonde, pour la bulle. */
    private static function relationConsequence(string $relation): string {
        return match ($relation) {
            'same'       => __('Plages de la même entité : GLPI Inventory la relève.', 'printgestion'),
            'descendant' => __('Plages d\'une entité fille : GLPI Inventory relève aussi les imprimantes des entités mères.', 'printgestion'),
            'ancestor'   => __('Plages d\'une entité mère : GLPI Inventory ne relève pas les imprimantes des entités filles.', 'printgestion'),
            'sister'     => __('Plages d\'une entité sœur : GLPI Inventory ne la relève pas depuis là.', 'printgestion'),
            default      => __('Plages d\'une autre entité : GLPI Inventory ne la relève pas depuis là.', 'printgestion'),
        };
    }

    private static function render(Printer $printer, bool $in_card): void {
        $esc            = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $printers_id    = (int) $printer->getID();
        $printer_entity = (int) $printer->fields['entities_id'];
        $dates          = PluginPrintgestionCollect::getImportDates([$printers_id])[$printers_id] ?? ['snmp' => null, 'discovery' => null, 'agents_id' => 0];
        $probes         = self::getProbes($printer, $dates);
        // Sonde muette : délai global ; imprimante muette : délai porté à la fréquence de relevé de son entité.
        $cutoff         = date('Y-m-d H:i:s', time() - PluginPrintgestionCollect::getSilentDays() * DAY_TIMESTAMP);
        $printer_days   = PluginPrintgestionCollectfrequency::getSilentDaysForEntity($printer_entity);
        $printer_cutoff = date('Y-m-d H:i:s', time() - $printer_days * DAY_TIMESTAMP);
        $date           = static fn($value): string => empty($value) ? '—' : Html::convDateTime((string) $value);

        if ($in_card) {
            echo "<div class='card-body row border-top'>";
        } else {
            echo "<div class='card mt-3'><div class='card-header'><h4 class='card-title mb-0'><i class='ti ti-antenna me-1'></i>"
                . $esc(__('Sonde responsable (Print Gestion)', 'printgestion')) . "</h4></div><div class='card-body row'>";
        }
        if ($in_card) {
            echo "<div class='col-12 mb-2 fw-bold'><i class='ti ti-antenna me-1'></i>" . $esc(__('Sonde responsable (Print Gestion)', 'printgestion')) . "</div>";
        }

        // Dernier inventaire réseau réussi : de l'imprimante, une seule fois.
        $inventory = $esc($date($dates['snmp']));
        if (empty($dates['snmp'])) {
            $inventory = $esc(__('aucun connu', 'printgestion'));
        } elseif ((string) $dates['snmp'] < $printer_cutoff) {
            $inventory .= " <span class='badge bg-red text-red-fg'>" . $esc(sprintf(__('plus de %d jours', 'printgestion'), $printer_days)) . "</span>";
        }
        if (!empty($dates['discovery']) && (empty($dates['snmp']) || (string) $dates['discovery'] > (string) $dates['snmp'])) {
            $inventory .= "<div class='text-muted small'>" . $esc(sprintf(__('Découverte seule le %s : elle fait avancer la date d\'inventaire de la carte sans relire les niveaux.', 'printgestion'), $date($dates['discovery']))) . "</div>";
        }

        if (empty($probes)) {
            echo "<div class='mb-3 col-12 col-sm-8'><span class='text-muted'>" . $esc(__('Aucune sonde ne la relève.', 'printgestion')) . "</span>"
                . "<div class='text-muted small'>" . $esc(self::noProbeReason($printer)) . "</div></div>";
        }
        $first = true;
        foreach ($probes as $agents_id => $probe) {
            $agent      = $probe['agent'];
            $visible    = Session::haveAccessToEntity((int) $agent['entities_id']);
            $agent_name = $visible ? (string) $agent['name'] : __('Sonde d\'une entité hors de vos droits', 'printgestion');
            $name       = $visible && Agent::canView()
                ? "<a href='" . $esc(Agent::getFormURLWithID((int) $agent['id'])) . "'>" . $esc($agent_name) . "</a>"
                : $esc($agent_name);
            $modules    = importArrayFromDB((string) $agent['version']);
            $version    = is_array($modules) && !empty($modules) ? (string) reset($modules) : trim((string) $agent['version']);
            $is_silent  = empty($agent['last_contact']) || (string) $agent['last_contact'] < $cutoff;
            // Où travaille la sonde, vu de l'imprimante (même, mère, fille, sœur), et ce que cela change.
            $relation   = (int) $probe['entity'] >= 0 ? PluginPrintgestionEntityscope::relation($printer_entity, (int) $probe['entity']) : '';
            $resume     = $probe['resume'];
            if ($relation !== '' && $relation !== 'same') {
                $resume[] = PluginPrintgestionEntityscope::relationLabel($relation);
            }
            echo "<div class='mb-3 col-12 col-sm-3'><label class='form-label'>" . $esc(__('Agent', 'printgestion')) . "</label><span>{$name}</span>"
                . "<div class='text-muted small' title='" . $esc(implode("\n", $probe['sources'])) . "'>"
                . $esc(implode(' · ', $resume))
                . ($relation !== '' && $relation !== 'same' && !$probe['outside'] ? PluginPrintgestionUi::hint(self::relationConsequence($relation)) : '')
                . "</div></div>";
            echo "<div class='mb-3 col-12 col-sm-3'><label class='form-label'>" . $esc(__('Version', 'printgestion')) . "</label><span>" . $esc($version !== '' ? $version : '—') . "</span></div>";
            echo "<div class='mb-3 col-12 col-sm-3'><label class='form-label'>" . $esc(__('Dernier contact', 'printgestion')) . "</label><span>" . $esc($date($agent['last_contact']))
                . ($is_silent ? " <span class='badge bg-red text-red-fg'>" . $esc(__('Muette', 'printgestion')) . "</span>" : '') . "</span></div>";
            echo "<div class='mb-3 col-12 col-sm-3'>" . ($first
                ? "<label class='form-label'>" . $esc(__('Dernier inventaire réseau réussi', 'printgestion')) . "</label><span>{$inventory}</span>"
                : '') . "</div>";
            $first = false;
            echo self::renderState($printer, (int) $agents_id, $probe, $agent_name);
        }
        if (empty($probes)) {
            echo "<div class='mb-3 col-12 col-sm-4'><label class='form-label'>" . $esc(__('Dernier inventaire réseau réussi', 'printgestion')) . "</label><span>{$inventory}</span></div>";
        }
        // 1.0.3 : « Ne plus remonter » — la supprimer ne suffit pas, la sonde la retrouverait.
        $button = PluginPrintgestionPrinterexclusion::renderButton($printer);
        $row    = PluginPrintgestionPrinterexclusion::findForPrinter($printers_id);
        if ($row !== null) {
            echo "<div class='mb-3 col-12'><span class='text-muted'><i class='ti ti-eye-off me-1'></i>"
                . $esc(sprintf(__('Ne remonte plus par l\'inventaire depuis le %s (règle d\'import de Print Gestion).', 'printgestion'), Html::convDateTime((string) $row['date_creation'])))
                . "</span> <a class='ms-2' href='" . $esc(PluginPrintgestionPrinterexclusion::getPageURL()) . "'>" . $esc(__('Imprimantes exclues', 'printgestion')) . "</a></div>";
        } elseif ($button !== '') {
            echo "<div class='mb-3 col-12'>" . $button . PluginPrintgestionUi::hint(__('La supprimer ne suffit pas : la sonde la retrouverait au passage suivant. « Ne plus remonter » pose une règle d\'import de GLPI qui la refuse, puis la met à la corbeille.', 'printgestion')) . "</div>";
        }
        echo $in_card ? "</div>" : "</div></div>";
    }

    /**
     * Ligne d'état d'une sonde, quand elle n'est pas la règle : relevée hors de son entité (cible directe), ou vue sans
     * être relevée — avec d'abord le déplacement de la sonde, puis « Relever quand même ». Icône et liseré, pas de rouge.
     */
    private static function renderState(Printer $printer, int $agents_id, array $probe, string $agent_name): string {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $visible = Session::haveAccessToEntity((int) ($probe['agent']['entities_id'] ?? -1));
        if ($probe['reads'] && !$probe['outside']) {
            return '';
        }
        $racc    = null;
        foreach ($probe['raccordements'] as $raccordements_id) {
            $racc = PluginPrintgestionDirecttarget::loadRaccordement((int) $raccordements_id);
            if ($racc !== null) {
                break;
            }
        }
        if ($probe['outside']) {
            $link = $racc !== null
                ? "<a class='btn btn-sm btn-ghost-secondary ms-auto' href='" . $esc(PluginPrintgestionDirecttarget::getUrl((int) $racc->getID())) . "'><i class='ti ti-target-arrow me-1'></i>" . $esc(__('Gérer', 'printgestion')) . "</a>"
                : '';
            return "<div class='mb-3 col-12'><div class='d-flex align-items-center gap-2 border-start border-warning border-3 ps-2 py-1'><i class='ti ti-alert-triangle text-warning fs-2'></i>"
                . "<span class='fw-bold'>" . $esc($visible
                    ? sprintf(__('Relevée hors de son entité par la sonde « %s »', 'printgestion'), $agent_name)
                    : __('Relevée hors de son entité par une sonde d\'une entité hors de vos droits', 'printgestion')) . "</span>"
                . PluginPrintgestionUi::hint(__('Cible directe ajoutée par « Relever quand même » : relevée dans son entité actuelle, hors de la règle des plages de GLPI Inventory.', 'printgestion'))
                . $link . "</div></div>";
        }

        $printer_entity = (int) $printer->fields['entities_id'];
        $buttons        = '';
        // Le meilleur geste d'abord : déplacer la sonde vers l'entité de l'imprimante — jamais quand elle y perdrait des
        // imprimantes qu'elle relève déjà (Raccordement::countLostByMove()).
        if ((int) $probe['entity'] >= 0 && (int) $probe['entity'] !== $printer_entity
            && !PluginPrintgestionEntityscope::inventoryReaches((int) $probe['entity'], $printer_entity)
            && PluginPrintgestionRaccordement::countLostByMove($agents_id, $printer_entity) === 0
            && PluginPrintgestionProbemove::canMove($agents_id, $printer_entity)) {
            $buttons .= "<a class='btn btn-sm btn-outline-primary' href='" . $esc(PluginPrintgestionProbemove::getMoveUrl($agents_id, $printer_entity)) . "'><i class='ti ti-arrows-move me-1'></i>"
                . $esc(__('Déplacer la sonde…', 'printgestion')) . "</a>";
        }
        // Puis le recours : la relever dans son entité actuelle, si elle passe les garde-fous.
        if ($racc !== null && PluginPrintgestionDirecttarget::canEdit()
            && (PluginPrintgestionDirecttarget::getCandidates($racc)[(int) $printer->getID()]['state'] ?? '') === PluginPrintgestionDirecttarget::ELIGIBLE) {
            $buttons .= "<a class='btn btn-sm btn-outline-secondary' href='" . $esc(PluginPrintgestionDirecttarget::getUrl((int) $racc->getID())) . "'><i class='ti ti-target-arrow me-1'></i>"
                . $esc(__('Relever quand même…', 'printgestion')) . "</a>";
        }
        $why = (string) $probe['why'];
        return "<div class='mb-3 col-12'><div class='d-flex flex-wrap align-items-center gap-2 border-start border-info border-3 ps-2 py-1'><i class='ti ti-info-circle text-info fs-2'></i>"
            . "<span class='fw-bold'>" . $esc($visible
                ? sprintf(__('Vue par la sonde « %s », pas relevée', 'printgestion'), $agent_name)
                : __('Vue par une sonde d\'une entité hors de vos droits, pas relevée : voyez avec un administrateur de cette entité', 'printgestion')) . "</span>"
            . ($why !== '' ? PluginPrintgestionUi::hint(mb_strtoupper(mb_substr($why, 0, 1)) . mb_substr($why, 1) . '.') : '')
            . ($buttons !== '' ? "<span class='ms-auto d-flex gap-2'>{$buttons}</span>" : '')
            . "</div></div>";
    }
}
