<?php
/**
 * PluginPrintgestionCartridgefill — bac de récupération, tambours, kits : là où GLPI les montre (1.0.3).
 *
 * L'onglet natif « Cartouches » d'une imprimante (« Cartouche – informations inventoriées », table
 * glpi_printers_cartridgeinfos) montre ce que GLPI Agent a su ranger. L'agent range un consommable par son type
 * (Printer-MIB) et, pour le type « autre », seulement si sa description dit maintenance, fuser ou transfer : un bac de
 * récupération, un tambour ou une unité de fusion que le fabricant déclare « autre » (« Waste Toner Box »,
 * « Drum Black », « Unité de fixation »…) ne remonte jamais.
 *
 * Le relevé de la sonde lit toute la table des consommables : ce que l'agent n'a pas rangé est ajouté ici, dans la
 * même table, sous le nom de GLPI (wastetoner = « Corbeille », drumblack = « Tambour Noir », fuserkit…) et avec la
 * même valeur que l'agent aurait donnée (pourcentage du maximum, WARNING pour « inconnu », OK pour « il en reste »).
 * Tout l'aval du plugin (alertes toner, graphique) s'en sert sans rien savoir de plus.
 *
 * Deux règles, pour ne jamais contredire l'agent :
 *  - une propriété que l'agent remonte lui-même n'est jamais écrite ici ; si l'agent se met à remonter une propriété
 *    ajoutée ici (nouvelle version), sa valeur l'emporte et la ligne n'appartient plus au plugin ;
 *  - l'inventaire de GLPI efface ce que l'agent n'a pas envoyé (Glpi\Inventory\Asset\Cartridge::handle()) : les
 *    lignes ajoutées ici sont protégées de cet effacement-là seulement (hook pre_item_purge, appel venu de
 *    l'inventaire). Une imprimante supprimée emporte ses lignes, comme d'habitude.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionCartridgefill {

    const TABLE = 'glpi_plugin_printgestion_cartridgefills';

    /** Types de consommables que l'agent range lui-même (GLPI::Agent::SNMP::Hardware, %consumable_types). */
    const AGENT_TYPES = [3, 4, 5, 6, 8, 9, 10, 12, 15, 18, 20, 21, 32];

    /**
     * Propriété GLPI d'un consommable que l'agent n'a pas rangé, d'après sa description ; null : on ne sait pas, rien
     * n'est écrit. Les couleurs suivent la même règle que l'agent (cyan, magenta, jaune, noir par défaut).
     */
    public static function propertyFor(array $supply): ?string {
        $type = (int) ($supply['type'] ?? 0);
        $desc = mb_strtolower(trim((string) ($supply['desc'] ?? '')));
        if ($desc === '') {
            return null;
        }
        // Finisseur : le bac de chutes de perforation n'est pas le bac de récupération de toner.
        if (preg_match('/punch|perforat/u', $desc) === 1) {
            return null;
        }
        // Ce que l'agent range déjà : type connu, ou description maintenance / fuser / transfer.
        if (($type !== 1 && in_array($type, self::AGENT_TYPES, true))
            || preg_match('/maintenance|fuser|transfer/', $desc) === 1) {
            return null;
        }
        $color = match (true) {
            str_contains($desc, 'cyan')                                   => 'cyan',
            str_contains($desc, 'magenta')                                => 'magenta',
            preg_match('/yellow|jaune|gelb|giallo|amarillo/u', $desc) === 1 => 'yellow',
            default                                                       => 'black',
        };
        return match (true) {
            preg_match('/waste|\bwt ?box|r[ée]cup|r[ée]sid|resttoner|alttoner|tonersammel|collect|usag|bo[iî]te.*toner|toner.*(box|bottle|container)|bac.*toner/u', $desc) === 1 => 'wastetoner',
            preg_match('/drum|tambour|photo ?cond|photo ?r[ée]cept|imag(?:ing|e) (?:unit|kit)|unité d.image|bildeinheit|\bopc\b|\bpcd?u\b|trommel|cylindre|tamburo|tambor\b/u', $desc) === 1                                     => 'drum' . $color,
            preg_match('/develop|d[ée]velop/u', $desc) === 1                                                                    => 'developer' . $color,
            preg_match('/fixing|fixation|fusion|fixage|\bfour\b/u', $desc) === 1                                                => 'fuserkit',
            preg_match('/belt|courroie|transfert/u', $desc) === 1                                                               => 'transferkit',
            preg_match('/clean|nettoy/u', $desc) === 1                                                                          => 'cleaningkit',
            preg_match('/staple|agrafe/u', $desc) === 1                                                                         => 'staples',
            preg_match('/toner|encre|\bink\b/u', $desc) === 1 && $type === 1                                                    => 'toner' . $color,
            default                                                                                                             => null,
        };
    }

    /** Valeur comme l'agent l'aurait écrite : pourcentage du maximum, WARNING pour -2, OK pour -3. */
    public static function valueFor(array $supply): ?string {
        $level = isset($supply['level']) && is_numeric($supply['level']) ? (int) $supply['level'] : null;
        $max   = isset($supply['max']) && is_numeric($supply['max']) ? (int) $supply['max'] : null;
        if ($level === null || $max === null) {
            return null;
        }
        if ($level === -2) {
            return 'WARNING';
        }
        if ($level === -3) {
            return 'OK';
        }
        if ($level < 0 || $max <= 0) {
            return null;
        }
        return (string) min(100, intdiv(100 * $level, $max));
    }

    /**
     * Range dans glpi_printers_cartridgeinfos les consommables de la lecture que l'agent n'a pas rangés.
     *
     * @return int lignes écrites ou mises à jour
     */
    public static function apply(int $printers_id, array $supplies): int {
        global $DB;

        if ($printers_id <= 0 || empty($supplies) || !$DB->tableExists(self::TABLE)) {
            return 0;
        }
        $native = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'property', 'value'],
            'FROM'   => Printer_CartridgeInfo::getTable(),
            'WHERE'  => ['printers_id' => $printers_id],
        ]) as $row) {
            $native[mb_strtolower((string) $row['property'])] = $row;
        }
        $mine = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['printers_id' => $printers_id]]) as $row) {
            $mine[(string) $row['property']] = $row;
        }
        $wanted = [];
        foreach ($supplies as $supply) {
            // Comme l'agent : la première imprimante de la table (hrDeviceIndex 1).
            if (!is_array($supply) || !preg_match('/^1\.\d+$/', (string) ($supply['i'] ?? ''))) {
                continue;
            }
            $property = self::propertyFor($supply);
            $value    = self::valueFor($supply);
            if ($property === null || $value === null || isset($wanted[$property])) {
                continue;
            }
            $wanted[$property] = [$value, mb_substr((string) ($supply['desc'] ?? ''), 0, 255)];
        }
        $now     = date('Y-m-d H:i:s');
        $written = 0;
        foreach ($wanted as $property => [$value, $desc]) {
            $row = $native[$property] ?? null;
            if ($row !== null && !isset($mine[$property])) {
                continue; // l'agent la remonte : sa valeur fait foi
            }
            if ($row !== null && (int) $mine[$property]['printers_cartridgeinfos_id'] !== (int) $row['id']) {
                continue; // ligne qui n'est plus la nôtre (remplacée par l'inventaire)
            }
            if ($row === null) {
                $DB->insert(Printer_CartridgeInfo::getTable(), [
                    'printers_id'   => $printers_id,
                    'property'      => $property,
                    'value'         => $value,
                    'date_creation' => $now,
                    'date_mod'      => $now,
                ]);
                $info_id = (int) $DB->insertId();
                $DB->delete(self::TABLE, ['printers_id' => $printers_id, 'property' => $property]);
                $DB->insert(self::TABLE, [
                    'printers_id'                => $printers_id,
                    'printers_cartridgeinfos_id' => $info_id,
                    'property'                   => $property,
                    'description'                => $desc,
                    'date_creation'              => $now,
                    'date_mod'                   => $now,
                ]);
                $written++;
            } elseif ((string) $row['value'] !== $value) {
                $DB->update(Printer_CartridgeInfo::getTable(), ['value' => $value, 'date_mod' => $now], ['id' => (int) $row['id']]);
                $DB->update(self::TABLE, ['description' => $desc, 'date_mod' => $now], ['id' => (int) $mine[$property]['id']]);
                $written++;
            }
        }
        if ($written > 0) {
            PluginPrintgestionSnmpadapter::resetCache();
        }
        return $written;
    }

    /** Ligne native ajoutée par le plugin ? */
    private static function isMine(int $info_id): bool {
        global $DB;

        return $info_id > 0 && $DB->tableExists(self::TABLE)
            && countElementsInTable(self::TABLE, ['printers_cartridgeinfos_id' => $info_id]) > 0;
    }

    /** L'appel vient-il du nettoyage de l'inventaire (Cartridge::handle) ? */
    private static function fromInventory(): bool {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12) as $frame) {
            if (($frame['class'] ?? '') === 'Glpi\\Inventory\\Asset\\Cartridge' && ($frame['function'] ?? '') === 'handle') {
                return true;
            }
        }
        return false;
    }

    /**
     * Hook pre_item_purge de Printer_CartridgeInfo : l'inventaire efface ce que l'agent n'a pas envoyé — mais l'agent
     * n'envoie jamais ce que le plugin a ajouté. La suppression est donc annulée, pour ces lignes et pour cet appel
     * seulement ($item->input non tableau : CommonDBTM::delete() s'arrête sans rien supprimer).
     */
    public static function protectFromInventory(CommonDBTM $item): void {
        try {
            if (self::isMine((int) $item->getID()) && self::fromInventory()) {
                $item->input = false;
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cartridgefill', 'Protection d\'une ligne de consommable ajoutée par le plugin non évaluée.', $e);
        }
    }

    /**
     * Hook pre_item_update de Printer_CartridgeInfo : le plugin écrit ses lignes directement en base, sans passer par
     * ici. Une mise à jour qui arrive par l'objet vient donc de l'inventaire (ou d'un relevé manuel) : l'agent remonte
     * désormais cette propriété, sa valeur l'emporte et la ligne n'appartient plus au plugin.
     */
    public static function releaseOnUpdate(CommonDBTM $item): void {
        global $DB;

        try {
            $id = (int) $item->getID();
            if (self::isMine($id)) {
                $DB->delete(self::TABLE, ['printers_cartridgeinfos_id' => $id]);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('cartridgefill', 'Reprise par l\'inventaire d\'une ligne de consommable non notée.', $e);
        }
    }

    /** Propriétés ajoutées par le plugin, pour une imprimante (affichage : « ajouté par Print Gestion »). */
    public static function getForPrinter(int $printers_id): array {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['printers_id' => $printers_id]]) as $row) {
            $out[(string) $row['property']] = $row;
        }
        return $out;
    }

    // ── Ce que remonte chaque modèle ──────────────────────────────────────────

    /** Familles du rapport : clé => [libellé, motif de propriété]. */
    public static function getFamilies(): array {
        return [
            'toner'       => [__('Toner', 'printgestion'), '/^(toner|cartridge|ink)/'],
            'drum'        => [__('Tambour', 'printgestion'), '/^(drum|photoconductor)/'],
            'wastetoner'  => [__('Bac de récupération', 'printgestion'), '/^wastetoner/'],
            'kits'        => [__('Kits (entretien, fusion, transfert)', 'printgestion'), '/^(maintenancekit|fuserkit|transferkit|cleaningkit)/'],
        ];
    }

    /** Page du rapport : une ligne par modèle, une colonne par famille ; « ajouté » = venu du relevé de la sonde. */
    public static function showModelReport(): void {
        $esc  = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $rows = self::getModelReport();
        echo "<div class='card mb-3'><div class='card-header d-flex flex-wrap align-items-center gap-2'><h3 class='card-title mb-0'>"
            . $esc(__('Ce que remonte chaque modèle', 'printgestion')) . "</h3>"
            . PluginPrintgestionUi::hint(__('Pour chaque modèle d\'imprimante : sur combien d\'imprimantes l\'onglet natif « Cartouches » montre un niveau chiffré, un état sans chiffre (WARNING, OK) ou rien, par famille de consommable. « dont ajoutés » : lignes venues du relevé de la sonde, que l\'agent ne range pas. Un modèle sans bac ni kit est souvent un modèle qui ne les publie pas en SNMP.', 'printgestion'))
            . "<a class='btn btn-sm btn-ghost-secondary ms-auto' href='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/collect.php') . "'><i class='ti ti-arrow-left me-1'></i>"
            . $esc(__('Imprimantes collectées', 'printgestion')) . "</a></div><div class='card-body p-0'>";
        if (empty($rows)) {
            echo "<p class='text-muted m-3'>" . $esc(__('Aucune imprimante.', 'printgestion')) . "</p></div></div>";
            return;
        }
        echo "<div class='table-responsive'><table class='table table-sm table-hover align-middle mb-0'><thead><tr><th>" . $esc(__('Fabricant', 'printgestion')) . "</th><th>"
            . $esc(__('Modèle', 'printgestion')) . "</th><th class='text-end'>" . $esc(__('Imprimantes', 'printgestion')) . "</th>";
        foreach (self::getFamilies() as [$label]) {
            echo "<th>" . $esc($label) . "</th>";
        }
        echo "</tr></thead><tbody>";
        foreach ($rows as $row) {
            echo "<tr><td>" . $esc($row['manufacturer'] !== '' ? $row['manufacturer'] : '—') . "</td><td>" . $esc($row['model'] !== '' ? $row['model'] : __('sans modèle', 'printgestion'))
                . "</td><td class='text-end'>" . (int) $row['printers'] . "</td>";
            foreach ($row['families'] as $family) {
                $parts = [];
                if ($family['number'] > 0) {
                    $parts[] = "<span class='text-success'><i class='ti ti-circle-check me-1'></i>" . (int) $family['number'] . "</span>";
                }
                if ($family['state'] > 0) {
                    $parts[] = "<span class='text-warning' title='" . $esc(__('niveau sans chiffre (WARNING, OK)', 'printgestion')) . "'><i class='ti ti-help-circle me-1'></i>" . (int) $family['state'] . "</span>";
                }
                if ($family['none'] > 0) {
                    $parts[] = "<span class='text-muted' title='" . $esc(__('rien de remonté', 'printgestion')) . "'><i class='ti ti-minus me-1'></i>" . (int) $family['none'] . "</span>";
                }
                $filled = $family['filled'] > 0 ? "<div class='small text-muted'>" . $esc(sprintf(__('dont %d ajouté(s)', 'printgestion'), (int) $family['filled'])) . "</div>" : '';
                echo "<td class='text-nowrap'>" . implode(' ', $parts) . $filled . "</td>";
            }
            echo "</tr>";
        }
        echo "</tbody></table></div></div></div>";
    }

    /**
     * Pour chaque modèle d'imprimante : combien d'imprimantes, et par famille combien remontent un niveau chiffré,
     * un niveau sans chiffre (WARNING / OK) ou rien, et combien de lignes viennent du relevé de la sonde.
     *
     * @return array [['manufacturer', 'model', 'printers', 'families' => [clé => ['number', 'state', 'none', 'filled']]]]
     */
    public static function getModelReport(): array {
        global $DB;

        $models = [];
        $printer_model = [];
        foreach ($DB->request([
            'SELECT'    => ['p.id', 'p.printermodels_id', 'p.manufacturers_id', 'pm.name AS model', 'm.name AS manufacturer'],
            'FROM'      => Printer::getTable() . ' AS p',
            'LEFT JOIN' => [
                PrinterModel::getTable() . ' AS pm' => ['ON' => ['p' => 'printermodels_id', 'pm' => 'id']],
                Manufacturer::getTable() . ' AS m'  => ['ON' => ['p' => 'manufacturers_id', 'm' => 'id']],
            ],
            'WHERE'     => ['p.is_deleted' => 0, 'p.is_template' => 0] + getEntitiesRestrictCriteria('p', '', '', true),
        ]) as $row) {
            $key = (int) $row['manufacturers_id'] . ':' . (int) $row['printermodels_id'];
            $models[$key] ??= [
                'manufacturer' => (string) ($row['manufacturer'] ?? ''),
                'model'        => (string) ($row['model'] ?? ''),
                'printers'     => 0,
                'families'     => array_fill_keys(array_keys(self::getFamilies()), ['number' => 0, 'state' => 0, 'none' => 0, 'filled' => 0]),
            ];
            $models[$key]['printers']++;
            $printer_model[(int) $row['id']] = $key;
        }
        if (empty($printer_model)) {
            return [];
        }
        $seen   = [];
        $filled = [];
        if ($DB->tableExists(self::TABLE)) {
            foreach ($DB->request(['SELECT' => ['printers_id', 'property'], 'FROM' => self::TABLE]) as $row) {
                $filled[(int) $row['printers_id']][(string) $row['property']] = true;
            }
        }
        foreach (array_chunk(array_keys($printer_model), 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['printers_id', 'property', 'value'],
                'FROM'   => Printer_CartridgeInfo::getTable(),
                'WHERE'  => ['printers_id' => $chunk],
            ]) as $row) {
                $pid      = (int) $row['printers_id'];
                $property = mb_strtolower((string) $row['property']);
                foreach (self::getFamilies() as $family => [, $pattern]) {
                    if (preg_match($pattern, $property) !== 1) {
                        continue;
                    }
                    $parsed = PluginPrintgestionSnmpadapter::parseRaw((string) $row['value']);
                    $rank   = $parsed['usable'] ? 2 : 1;
                    if (($seen[$pid][$family]['rank'] ?? 0) < $rank) {
                        $seen[$pid][$family] = ['rank' => $rank, 'filled' => isset($filled[$pid][(string) $row['property']])];
                    }
                }
            }
        }
        foreach ($printer_model as $pid => $key) {
            foreach (array_keys(self::getFamilies()) as $family) {
                $hit = $seen[$pid][$family] ?? null;
                if ($hit === null) {
                    $models[$key]['families'][$family]['none']++;
                } else {
                    $models[$key]['families'][$family][$hit['rank'] === 2 ? 'number' : 'state']++;
                    if ($hit['filled']) {
                        $models[$key]['families'][$family]['filled']++;
                    }
                }
            }
        }
        $out = array_values($models);
        usort($out, static fn($a, $b) => [$a['manufacturer'], $a['model']] <=> [$b['manufacturer'], $b['model']]);
        return $out;
    }
}
