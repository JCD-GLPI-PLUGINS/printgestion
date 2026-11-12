<?php
/**
 * PluginPrintgestionCompatimport — import des consommables compatibles (fichier fournisseur), dans Import Sage.
 *
 * Le fichier liste, ligne par ligne : fabricant, modèle d'imprimante, nom du consommable, référence, capacité en pages
 * (ex. « Groupe JCD_Périphériques_Consommables »). L'import se fait en trois temps, comme les référentiels Sage :
 *   1. analyse du fichier (PluginPrintgestionSageimport::parseFile) ;
 *   2. écran de contrôle : modèles GLPI trouvés pour chaque modèle du fichier (modifiables), cartouches à créer ou
 *      reprises, emplacement déduit du nom (modifiable), avertissements ;
 *   3. import, tout ou rien : cartouches créées (ou reprises si la référence existe), déclarées compatibles avec les
 *      modèles retenus (onglet natif « Modèles d'imprimantes compatibles »), liées à leurs emplacements (onglet Print
 *      Gestion de la cartouche), capacité gardée par modèle. Rien n'est supprimé ni renommé.
 *
 * Rapprochement des modèles par famille : la lettre et les trois premiers chiffres d'un code HP (E77822 et E77830 sont
 * des E778, mêmes consommables), le code entier ailleurs (Toshiba 2010AC). « Flow », « MFP », « Enterprise », la marque
 * ne comptent pas : « Color LaserJet Flow E778 » = « HP Color LaserJet MFP E77822 ».
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionCompatimport {

    /** Capacité (pages) d'une cartouche sur un modèle d'imprimante. */
    const TABLE_CAPACITIES = 'glpi_plugin_printgestion_cartridgecapacities';

    /** Capacité plafond acceptée (pages) : au-delà, une erreur de saisie. */
    const MAX_CAPACITY = 10000000;

    /** Emplacements proposés (noms de l'inventaire GLPI), dans l'ordre d'affichage. */
    const SLOTS = [
        'tonerblack', 'tonercyan', 'tonermagenta', 'toneryellow',
        'drumblack', 'drumcyan', 'drummagenta', 'drumyellow',
        'cartridgeblack', 'cartridgecyan', 'cartridgemagenta', 'cartridgeyellow',
        'wastetoner', 'fuserkit', 'transferkit', 'maintenancekit', 'cleaningkit', 'developer',
    ];

    // ── Règles pures (testées sans base : .github/ci/test_compat.php) ─────────

    /** Texte normalisé : minuscules, sans accent, ponctuation → espace (comme les en-têtes de fichier). */
    public static function normalize(string $text): string {
        return PluginPrintgestionSageimport::normalizeLabel($text);
    }

    /**
     * Codes de famille d'un nom de modèle : « Color LaserJet MFP E77822 » → ['e778'], « e-STUDIO 2010AC » → ['2010ac'],
     * « LaserJet Pro M428-M429 » → ['m428', 'm429']. Un nombre seul (« LaserJet 600 M602 ») ne compte que s'il n'y a
     * pas d'autre code.
     *
     * @return string[]
     */
    public static function familyCodes(string $name): array {
        $text   = preg_replace('/\b(e )?studio ?/', ' ', self::normalize($name));
        $strong = [];
        $weak   = [];
        foreach (preg_split('/\s+/', trim((string) $text)) as $token) {
            if (preg_match('/^([a-z]{1,3})(\d{2,})[a-z]*$/', $token, $m)) {
                // HP : une lettre et cinq chiffres, les deux derniers sont la variante (E77822 → E778).
                $digits   = (strlen($m[1]) === 1 && strlen($m[2]) === 5) ? substr($m[2], 0, 3) : $m[2];
                $strong[] = $m[1] . $digits;
            } elseif (preg_match('/^\d{3,}[a-z]+$/', $token)) {
                $strong[] = $token;
            } elseif (preg_match('/^\d{3,}$/', $token)) {
                $weak[] = $token;
            }
        }
        return array_values(array_unique(!empty($strong) ? $strong : $weak));
    }

    /** Marques : deux modèles de marques différentes ne sont jamais de la même famille. */
    const BRANDS = ['hp', 'hewlett', 'toshiba', 'canon', 'kyocera', 'lexmark', 'brother', 'ricoh', 'xerox', 'sharp',
        'konica', 'minolta', 'epson', 'samsung', 'oki', 'develop', 'olivetti', 'sindoh', 'pantum'];

    /** Gammes : même règle (« LaserJet E600 » et « PageWide E600 » ne partagent pas leurs consommables). */
    const LINES = ['laserjet', 'pagewide', 'officejet', 'deskjet', 'designjet', 'studio', 'taskalfa', 'ecosys',
        'imagerunner', 'isensys', 'imageclass', 'bizhub', 'workcentre', 'versalink', 'altalink', 'phaser', 'aficio',
        'workforce', 'ecotank'];

    /**
     * Deux noms de modèles sont-ils de la même famille : un code de famille en commun (ou le même nom sans la marque),
     * et ni marque ni gamme qui se contredisent. Une marque ou une gamme absente d'un des deux noms ne contredit rien
     * (« Color LaserJet Flow E778 » du fichier et « HP Color LaserJet MFP E77822 » de l'inventaire).
     */
    public static function sameFamily(string $a, string $b): bool {
        $na = self::normalize($a);
        $nb = self::normalize($b);
        if ($na === '' || $nb === '') {
            return false;
        }
        // « e-STUDIO2010AC » : le nom de gamme collé au code compte comme la gamme.
        $words = static fn(string $n): array => preg_split('/\s+/', (string) preg_replace('/studio(?=\d)/', 'studio ', $n));
        $wa    = $words($na);
        $wb    = $words($nb);
        foreach ([self::BRANDS, self::LINES] as $list) {
            $in_a = array_intersect($list, $wa);
            $in_b = array_intersect($list, $wb);
            // « hp » et « hewlett » désignent la même marque.
            $alias = static fn(array $found): array => array_values(array_unique(array_map(
                static fn(string $w) => $w === 'hewlett' ? 'hp' : ($w === 'minolta' ? 'konica' : $w),
                $found
            )));
            if (!empty($in_a) && !empty($in_b) && empty(array_intersect($alias($in_a), $alias($in_b)))) {
                return false;
            }
        }
        if (!empty(array_intersect(self::familyCodes($a), self::familyCodes($b)))) {
            return true;
        }
        $bare = self::withoutBrand($a);
        return $bare !== '' && $bare === self::withoutBrand($b);
    }

    /**
     * Emplacements (noms de l'inventaire GLPI) déduits du nom d'un consommable : « Cartouche de noir HP W9190MC » →
     * ['tonerblack'], « Tambour cyan » → ['drumcyan'], « Color Drum » → les trois tambours couleur, « Unité de
     * récupération de toner » → ['wastetoner']. Pièces mécaniques (rouleaux, agrafes, chargeur) et unités de
     * développement par couleur : aucun (l'inventaire ne remonte pas leur niveau, ou pas par couleur).
     *
     * @return string[]
     */
    public static function guessSlots(string $name): array {
        $n   = ' ' . self::normalize($name) . ' ';
        $has = static fn(string $pattern): bool => (bool) preg_match('/\b(' . $pattern . ')\b/', $n);

        $colors = [];
        foreach (['black' => 'noire?s?|black|bk', 'cyan' => 'cyan', 'magenta' => 'magenta', 'yellow' => 'jaune|yellow'] as $color => $pattern) {
            if ($has($pattern)) {
                $colors[] = $color;
            }
        }
        $colored = static fn(string $kind): array => array_map(static fn(string $c) => $kind . $c, $colors);

        if ($has('agraf\w*|staples?|stapler|rouleaux?|roller|feeder|chargeur|alimentation|separation|entrainement|pickup|tray')) {
            return [];
        }
        if ($has('recuperat\w*|waste|usage|collecte\w*')) {
            return ['wastetoner'];
        }
        if ($has('fusion|fuser|four')) {
            return ['fuserkit'];
        }
        if ($has('maintenance')) {
            return ['maintenancekit'];
        }
        if ($has('nettoyage|cleaning')) {
            return ['cleaningkit'];
        }
        if ($has('transfert|transfer|courroie|belt')) {
            return ['transferkit'];
        }
        if ($has('developpeur|developer|developpement')) {
            return empty($colors) ? ['developer'] : [];
        }
        if ($has('tambour|drum|imaging|photoconducteur|photoconductor|opc')) {
            if (empty($colors)) {
                return $has('colou?r|couleur') ? ['drumcyan', 'drummagenta', 'drumyellow'] : ['drumblack'];
            }
            return $colored('drum');
        }
        if ($has('ink|encre')) {
            return $colored('cartridge');
        }
        if ($has('cartouche|toner|cartridge')) {
            return $colored('toner');
        }
        return [];
    }

    /**
     * Capacité lue dans une cellule : « 29000 », « 29 000 », « 29.000 pages » → 29000 ; vide → null ; illisible → false.
     *
     * @return int|null|false
     */
    public static function parseCapacity(string $raw) {
        $value = trim(str_replace("\u{00A0}", ' ', $raw));
        if ($value === '') {
            return null;
        }
        if (!preg_match('/^\d{1,3}([ .]?\d{3})*\s*(pages?|p)?$/i', $value) && !preg_match('/^\d+(\.0+)?$/', $value)) {
            return false;
        }
        $pages = (int) preg_replace('/\D/', '', preg_replace('/\.0+$/', '', $value));
        return ($pages > 0 && $pages <= self::MAX_CAPACITY) ? $pages : false;
    }

    /**
     * Noms du fichier qui désignent bien cette référence : ceux qui la citent (variante comprise), sinon tous (noms
     * Toshiba sans référence). Écarte un nom qui cite une autre référence (« … HP Z7Y80A » sur la ligne de W9058MC).
     *
     * @return string[]
     */
    public static function trustedNames(array $names, string $ref): array {
        $names = array_values(array_unique(array_filter(array_map(
            static fn($n) => trim((string) preg_replace('/\s+/u', ' ', (string) $n)),
            $names
        ), static fn(string $n) => $n !== '')));
        $flat    = static fn(string $s): string => (string) preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($s));
        $stem    = $flat(self::refStem($ref));
        $citing  = $stem === '' ? [] : array_values(array_filter($names, static fn(string $n) => str_contains($flat($n), $stem)));
        return !empty($citing) ? $citing : $names;
    }

    /**
     * Nom de la cartouche à créer : le nom du fichier qui cite la référence ; plusieurs noms qui ne diffèrent que par
     * la couleur (un tambour commun aux quatre couleurs) → sans la couleur ; les mêmes mots avec et sans accents → avec ;
     * un nom sans référence (« Black Toner » de Toshiba) → suivi de la référence.
     */
    public static function cartridgeName(array $names, string $ref): string {
        $names = self::trustedNames($names, $ref);
        if (empty($names)) {
            return $ref;
        }
        $name = $names[0];
        if (count($names) > 1) {
            $strip    = static fn(string $n): string => trim((string) preg_replace(
                ['/\b(de |d\')?(noire?|black|cyan|magenta|jaune|yellow)\b/iu', '/\s+/u'],
                ['', ' '],
                $n
            ));
            $stripped = array_values(array_unique(array_map($strip, $names)));
            if (count($stripped) === 1 && $stripped[0] !== '') {
                $name = $stripped[0];
            } elseif (count(array_unique(array_map([self::class, 'normalize'], $names))) === 1) {
                // Même nom, accents en plus ou en moins : celui qui en a le plus.
                usort($names, static fn(string $a, string $b) => (strlen($b) - mb_strlen($b)) <=> (strlen($a) - mb_strlen($a)));
                $name = $names[0];
            }
        }
        // Aucune référence dans le nom (aucun mot de 4 caractères ou plus avec un chiffre) : on l'ajoute.
        if (!preg_match('/(?=\S*\d)\S{4,}/u', $name)) {
            $name .= ' ' . $ref;
        }
        return mb_substr($name, 0, 255);
    }

    /**
     * Suites suspectes : au moins trois modèles qui se suivent dans le fichier, même nom à un numéro près, numéros
     * consécutifs, une seule ligne chacun après le premier — une recopie incrémentée d'Excel (« M880 », « M881 »…
     * « M890 » pour un seul M880).
     *
     * @param array $models clé => ['model' => string, 'lines' => int], dans l'ordre du fichier
     * @return array clé du groupe => ['first' => clé, 'members' => clés (premier compris), 'label' => string]
     */
    public static function suspectSequences(array $models): array {
        $groups = [];
        $run    = [];
        $flush  = static function () use (&$run, &$groups, $models): void {
            if (count($run) >= 3) {
                $first = $run[0];
                $last  = $run[count($run) - 1];
                $groups['g' . substr(md5('group|' . $first), 0, 12)] = [
                    'first'   => $first,
                    'members' => $run,
                    'label'   => sprintf('%s → %s', $models[$first]['model'], $models[$last]['model']),
                ];
            }
            $run = [];
        };
        $previous = null;
        foreach ($models as $key => $model) {
            $parts = preg_match('/^(.*?)(\d+)([a-z]*)$/i', trim((string) $model['model']), $m) ? [$m[1], (int) $m[2], $m[3]] : null;
            $chained = $parts !== null && $previous !== null
                && $previous[0] === $parts[0] && $previous[2] === $parts[2] && $parts[1] === $previous[1] + 1
                && (int) $model['lines'] === 1;
            if (!$chained) {
                $flush();
            }
            if ($parts !== null) {
                $run[] = $key;
            }
            $previous = $parts;
        }
        $flush();
        return $groups;
    }

    /** Emplacements proposés : nom de l'inventaire => libellé. */
    public static function slotOptions(): array {
        $out = [];
        foreach (self::SLOTS as $slot) {
            $label = PluginPrintgestionManualreading::labelFor($slot);
            if ($label === $slot) {
                $label = [
                    'cleaningkit' => __('Kit de nettoyage', 'printgestion'),
                ][$slot] ?? $slot;
            }
            $out[$slot] = $label;
        }
        return $out;
    }

    /** Clé d'un modèle du fichier : fabricant et modèle, casse et ponctuation ignorées. */
    public static function modelKey(array $row): string {
        // Préfixe littéral : une clé jamais purement numérique, que PHP garderait en entier dans un tableau.
        return 'm' . substr(md5(self::normalize((string) ($row['manufacturer'] ?? '')) . '|' . self::normalize((string) $row['model'])), 0, 12);
    }

    /** Clé d'une référence : casse ignorée, comme la base. */
    public static function refKey(string $ref): string {
        return 'r' . substr(md5(mb_strtoupper(trim($ref))), 0, 12);
    }

    // ── Analyse (lecture seule) ───────────────────────────────────────────────

    /**
     * Ce que l'import ferait, sans rien écrire : modèles du fichier et modèles GLPI de même famille, cartouches à créer
     * ou reprises, emplacements, capacités, suites suspectes, conflits d'emplacement.
     *
     * @param array $rows lignes analysées par PluginPrintgestionSageimport::parseFile (manufacturer, model, name, ref,
     *                    capacity, line)
     */
    public static function analyze(array $rows): array {
        global $DB;

        $out = ['models' => [], 'cartridges' => [], 'groups' => [], 'warnings' => [], 'glpi_models' => [], 'conflicts' => []];

        // 1. Modèles du fichier, dans l'ordre du fichier.
        foreach ($rows as $row) {
            $mkey = self::modelKey($row);
            $out['models'][$mkey] ??= [
                'manufacturer' => (string) ($row['manufacturer'] ?? ''),
                'model'        => (string) $row['model'],
                'codes'        => self::familyCodes((string) $row['model']),
                'lines'        => 0,
                'refs'         => [],
                'matches'      => [],
            ];
            $out['models'][$mkey]['lines']++;
            $out['models'][$mkey]['refs'][self::refKey((string) $row['ref'])] = true;
        }

        // 2. Modèles GLPI : codes de famille et nombre d'imprimantes (périmètre de l'utilisateur).
        $printers = [];
        foreach ($DB->request([
            'SELECT'  => ['printermodels_id', new \Glpi\DBAL\QueryExpression('COUNT(*) AS `nb`')],
            'FROM'    => 'glpi_printers',
            'WHERE'   => ['is_deleted' => 0, 'is_template' => 0] + getEntitiesRestrictCriteria('glpi_printers', '', '', true),
            'GROUPBY' => ['printermodels_id'],
        ]) as $row) {
            $printers[(int) $row['printermodels_id']] = (int) $row['nb'];
        }
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_printermodels', 'ORDER' => ['name']]) as $row) {
            $out['glpi_models'][(int) $row['id']] = [
                'name'     => (string) $row['name'],
                'codes'    => self::familyCodes((string) $row['name']),
                'norm'     => self::withoutBrand((string) $row['name']),
                'printers' => $printers[(int) $row['id']] ?? 0,
            ];
        }
        foreach ($out['models'] as &$model) {
            // Le fabricant du fichier compte dans la comparaison (« HP » + « Color LaserJet Flow E778 »).
            $file_name = trim($model['manufacturer'] . ' ' . $model['model']);
            foreach ($out['glpi_models'] as $id => $glpi_model) {
                if (self::sameFamily($file_name, $glpi_model['name'])) {
                    $model['matches'][$id] = true;
                }
            }
        }
        unset($model);

        // 3. Suites suspectes (recopie incrémentée).
        $out['groups'] = self::suspectSequences(array_map(
            static fn(array $m) => ['model' => $m['model'], 'lines' => $m['lines']],
            $out['models']
        ));

        // 4. Cartouches, une par référence.
        foreach ($rows as $row) {
            $rkey = self::refKey((string) $row['ref']);
            $mkey = self::modelKey($row);
            $out['cartridges'][$rkey] ??= [
                'ref'          => trim((string) $row['ref']),
                'names'        => [],
                'manufacturer' => (string) ($row['manufacturer'] ?? ''),
                'slots'        => [],
                'models'       => [],
                'lines'        => [],
            ];
            $cartridge = &$out['cartridges'][$rkey];
            if (trim((string) $row['name']) !== '') {
                $cartridge['names'][trim((string) $row['name'])] = true;
            }
            $capacity = ($row['capacity'] ?? '') === '' ? null : (int) $row['capacity'];
            if (!array_key_exists($mkey, $cartridge['models']) || ($cartridge['models'][$mkey] === null && $capacity !== null)) {
                $cartridge['models'][$mkey] = $capacity;
            }
            $cartridge['lines'][] = (int) ($row['line'] ?? 0);
            unset($cartridge);
        }

        $refs = array_column($out['cartridges'], 'ref');
        // Cartouches GLPI déjà présentes (non supprimées) pour ces références, et leurs emplacements liés.
        $existing = [];
        foreach (array_chunk($refs, 500) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'ref'],
                'FROM'   => 'glpi_cartridgeitems',
                'WHERE'  => ['is_deleted' => 0, 'ref' => $chunk],
                'ORDER'  => ['id'],
            ]) as $row) {
                $existing[self::refKey((string) $row['ref'])][(int) $row['id']] = (string) $row['name'];
            }
        }
        $bound = [];
        $existing_ids = [];
        foreach ($existing as $list) {
            $existing_ids = array_merge($existing_ids, array_keys($list));
        }
        if (!empty($existing_ids)) {
            foreach ($DB->request([
                'SELECT' => ['cartridgeitems_id', 'snmp_property'],
                'FROM'   => 'glpi_plugin_printgestion_cartridge_snmp',
                'WHERE'  => ['cartridgeitems_id' => $existing_ids],
            ]) as $row) {
                $bound[(int) $row['cartridgeitems_id']][] = (string) $row['snmp_property'];
            }
        }
        // Référentiel articles Sage (s'il a été importé) : une référence absente ferait refuser la commande Gesconso.
        $sage = null;
        if (PluginPrintgestionSage::hasReferential(PluginPrintgestionSageimport::TABLE_ARTICLES)) {
            $sage = [];
            foreach (array_chunk($refs, 500) as $chunk) {
                foreach ($DB->request([
                    'SELECT' => ['ref'],
                    'FROM'   => PluginPrintgestionSageimport::TABLE_ARTICLES,
                    'WHERE'  => ['is_in_last_import' => 1, 'ref' => $chunk],
                ]) as $row) {
                    $sage[self::refKey((string) $row['ref'])] = true;
                }
            }
        }
        $manufacturers = self::manufacturerIds();
        // Capacités corrigées à la main sur les cartouches déjà en base : gardées par l'import, signalées si le fichier
        // dit autre chose.
        $manual = [];
        if (!empty($existing_ids) && $DB->tableExists(self::TABLE_CAPACITIES)) {
            foreach ($DB->request([
                'SELECT' => ['cartridgeitems_id', 'printermodels_id', 'pages'],
                'FROM'   => self::TABLE_CAPACITIES,
                'WHERE'  => ['cartridgeitems_id' => $existing_ids, 'is_manual' => 1],
            ]) as $row) {
                $manual[(int) $row['cartridgeitems_id']][(int) $row['printermodels_id']] = (int) $row['pages'];
            }
        }

        foreach ($out['cartridges'] as $rkey => &$cartridge) {
            // Emplacements déduits des seuls noms qui citent cette référence (un nom fautif n'ajoute rien).
            $slots = [];
            foreach (self::trustedNames(array_keys($cartridge['names']), $cartridge['ref']) as $name) {
                foreach (self::guessSlots($name) as $slot) {
                    $slots[$slot] = true;
                }
            }
            $cartridge['name']             = self::cartridgeName(array_keys($cartridge['names']), $cartridge['ref']);
            $cartridge['slots']            = array_values(array_intersect(self::SLOTS, array_keys($slots)));
            $cartridge['existing']         = $existing[$rkey] ?? [];
            $cartridge['bound']            = count($cartridge['existing']) === 1 ? ($bound[(int) array_key_first($cartridge['existing'])] ?? []) : [];
            $cartridge['sage_unknown']     = $sage !== null && !isset($sage[$rkey]);
            $cartridge['manufacturers_id'] = $manufacturers[self::brandKey($cartridge['manufacturer'])] ?? 0;

            // Nom qui se termine par une autre référence que celle de la ligne (« … HP Z7Y80A » avec la réf. W9058MC).
            // Les variantes d'une même référence (CF287X / CF287JC, CF300A / CF300AH) ne comptent pas.
            foreach (array_keys($cartridge['names']) as $name) {
                if (preg_match('/\b(?:HP|TOSHIBA)\s+([A-Z0-9-]*\d[A-Z0-9-]*)$/iu', $name, $tail)
                    && self::refStem($tail[1]) !== self::refStem($cartridge['ref'])) {
                    $lines = array_unique($cartridge['lines']);
                    $out['warnings'][] = sprintf(
                        _n(
                            'Référence %1$s (ligne %2$s) : le nom « %3$s » cite une autre référence. Vérifiez le fichier.',
                            'Référence %1$s (lignes %2$s) : le nom « %3$s » cite une autre référence. Vérifiez le fichier.',
                            count($lines),
                            'printgestion'
                        ),
                        $cartridge['ref'],
                        PluginPrintgestionSageimport::describeLines($lines),
                        $name
                    );
                }
            }
            if (count($cartridge['existing']) === 1) {
                $kept = $manual[(int) array_key_first($cartridge['existing'])] ?? [];
                foreach ($cartridge['models'] as $mkey => $capacity) {
                    foreach (array_keys($out['models'][$mkey]['matches']) as $printermodels_id) {
                        if ($capacity !== null && isset($kept[$printermodels_id]) && $kept[$printermodels_id] !== $capacity) {
                            $out['warnings'][] = sprintf(
                                __('Référence %1$s sur « %2$s » : capacité corrigée à la main (%3$s pages) gardée ; le fichier indique %4$s pages.', 'printgestion'),
                                $cartridge['ref'],
                                $out['glpi_models'][$printermodels_id]['name'],
                                number_format($kept[$printermodels_id], 0, ',', ' '),
                                number_format($capacity, 0, ',', ' ')
                            );
                        }
                    }
                }
            }
            $capacities = array_values(array_unique(array_filter($cartridge['models'], static fn($c) => $c !== null)));
            if (count($capacities) > 1) {
                sort($capacities);
                $out['warnings'][] = sprintf(
                    __('Référence %1$s : capacité différente selon le modèle (%2$s pages) ; chaque modèle garde la sienne.', 'printgestion'),
                    $cartridge['ref'],
                    implode(' / ', array_map(static fn(int $c) => number_format($c, 0, ',', ' '), $capacities))
                );
            }
        }
        unset($cartridge);

        $out['conflicts'] = self::slotConflicts($out, self::defaultChoices($out));
        return $out;
    }

    /** Racine d'une référence, sans les lettres finales de variante : CF287X et CF287JC → CF287. */
    public static function refStem(string $ref): string {
        return (string) preg_replace('/[A-Z]+$/', '', mb_strtoupper(trim($ref)));
    }

    /** Nom de modèle sans la marque, normalisé : rapprochement exact quand aucun code ne ressort. */
    private static function withoutBrand(string $name): string {
        return trim((string) preg_replace('/\b(hp|hewlett|packard|toshiba|tec)\b/', ' ', self::normalize($name)), ' ');
    }

    /** Clé de marque : « Hewlett-Packard », « HP Inc. » et « HP » se valent. */
    private static function brandKey(string $name): string {
        $key = trim((string) preg_replace('/\b(inc|corporation|corp|co|ltd|sa|sas|gmbh|tec)\b/', ' ', self::normalize($name)));
        $key = (string) preg_replace('/\s+/', ' ', $key);
        return $key === 'hewlett packard' ? 'hp' : $key;
    }

    /** Fabricants GLPI par clé de marque (le plus ancien si plusieurs se valent). */
    private static function manufacturerIds(): array {
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_manufacturers', 'ORDER' => ['id']]) as $row) {
            $out[self::brandKey((string) $row['name'])] ??= (int) $row['id'];
        }
        return $out;
    }

    /** Choix par défaut de l'écran de contrôle : modèles trouvés, emplacements déduits, suites regroupées. */
    public static function defaultChoices(array $analysis): array {
        return [
            'models'  => array_map(static fn(array $m) => array_keys($m['matches']), $analysis['models']),
            'slots'   => array_map(static fn(array $c) => $c['slots'], $analysis['cartridges']),
            'exclude' => array_keys(array_filter($analysis['cartridges'], static fn(array $c) => count($c['existing']) > 1)),
            'merge'   => array_keys($analysis['groups']),
        ];
    }

    /**
     * Ce que l'import ferait pour chaque référence, avec les choix donnés (contrôlés : modèles GLPI existants,
     * emplacements connus, clés présentes dans l'analyse).
     *
     * @return array clé de référence => ['targets' => [printermodels_id => ?capacité], 'slots' => string[],
     *               'skip' => ?string (motif)]
     */
    public static function plan(array $analysis, array $choices): array {
        // Modèles GLPI retenus pour chaque modèle du fichier.
        $targets = [];
        foreach ($analysis['models'] as $mkey => $model) {
            $chosen = isset($choices['models'][$mkey]) && is_array($choices['models'][$mkey])
                ? $choices['models'][$mkey]
                : array_keys($model['matches']);
            $targets[$mkey] = array_values(array_unique(array_filter(
                array_map('intval', $chosen),
                static fn(int $id) => isset($analysis['glpi_models'][$id])
            )));
        }
        // Suites regroupées : les modèles suivants prennent aussi les modèles GLPI du premier.
        foreach ((array) ($choices['merge'] ?? []) as $gkey) {
            $group = $analysis['groups'][(string) $gkey] ?? null;
            if ($group === null) {
                continue;
            }
            foreach ($group['members'] as $mkey) {
                $targets[$mkey] = array_values(array_unique(array_merge($targets[$mkey], $targets[$group['first']])));
            }
        }

        $exclude = array_flip(array_map('strval', (array) ($choices['exclude'] ?? [])));
        $plan    = [];
        foreach ($analysis['cartridges'] as $rkey => $cartridge) {
            $slots = isset($choices['slots'][$rkey]) && is_array($choices['slots'][$rkey])
                ? array_values(array_intersect(self::SLOTS, array_map('strval', $choices['slots'][$rkey])))
                : $cartridge['slots'];
            $models = [];
            foreach ($cartridge['models'] as $mkey => $capacity) {
                foreach ($targets[$mkey] ?? [] as $printermodels_id) {
                    // Deux modèles du fichier sur un même modèle GLPI : la première capacité connue reste.
                    if (!array_key_exists($printermodels_id, $models) || ($models[$printermodels_id] === null && $capacity !== null)) {
                        $models[$printermodels_id] = $capacity;
                    }
                }
            }
            $skip = null;
            if (count($cartridge['existing']) > 1) {
                $skip = __('plusieurs cartouches GLPI portent cette référence', 'printgestion');
            } elseif (isset($exclude[$rkey])) {
                $skip = __('décochée', 'printgestion');
            } elseif (empty($models)) {
                $skip = __('aucun modèle GLPI retenu', 'printgestion');
            }
            $plan[$rkey] = ['targets' => $models, 'slots' => $slots, 'skip' => $skip];
        }
        return $plan;
    }

    /**
     * Emplacements qui deviendraient ambigus (plusieurs cartouches liées et compatibles pour un modèle : la commande
     * ne saurait pas laquelle prendre) : avec les cartouches de l'import et celles déjà en base.
     *
     * @return string[] lignes lisibles
     */
    public static function slotConflicts(array $analysis, array $choices): array {
        global $DB;

        $plan  = self::plan($analysis, $choices);
        $slots = [];
        foreach ($plan as $rkey => $step) {
            if ($step['skip'] !== null) {
                continue;
            }
            $cartridge = $analysis['cartridges'][$rkey];
            $id        = count($cartridge['existing']) === 1 ? (int) array_key_first($cartridge['existing']) : 0;
            foreach (array_keys($step['targets']) as $printermodels_id) {
                foreach (array_unique(array_merge($step['slots'], $cartridge['bound'])) as $slot) {
                    $slots[$printermodels_id . '|' . $slot][$id > 0 ? 'id' . $id : 'ref' . $rkey] = $cartridge['ref'];
                }
            }
        }
        $models = array_values(array_unique(array_map(static fn(string $k) => (int) strstr($k, '|', true), array_keys($slots))));
        if (!empty($models)) {
            foreach ($DB->request([
                'SELECT'     => ['ci.id', 'ci.ref', 'ci.name', 'cpm.printermodels_id', 'pcs.snmp_property'],
                'FROM'       => 'glpi_cartridgeitems AS ci',
                'INNER JOIN' => [
                    'glpi_cartridgeitems_printermodels AS cpm'       => ['ON' => ['ci' => 'id', 'cpm' => 'cartridgeitems_id']],
                    'glpi_plugin_printgestion_cartridge_snmp AS pcs' => ['ON' => ['ci' => 'id', 'pcs' => 'cartridgeitems_id']],
                ],
                'WHERE'      => ['ci.is_deleted' => 0, 'cpm.printermodels_id' => $models],
            ]) as $row) {
                $key = (int) $row['printermodels_id'] . '|' . mb_strtolower((string) $row['snmp_property']);
                if (isset($slots[$key])) {
                    $slots[$key]['id' . (int) $row['id']] = trim((string) $row['ref']) !== '' ? (string) $row['ref'] : (string) $row['name'];
                }
            }
        }
        $labels = self::slotOptions();
        $out    = [];
        foreach ($slots as $key => $cartridges) {
            if (count($cartridges) < 2) {
                continue;
            }
            [$printermodels_id, $slot] = explode('|', $key, 2);
            $out[] = sprintf(
                __('« %1$s » — %2$s : %3$s', 'printgestion'),
                $analysis['glpi_models'][(int) $printermodels_id]['name'] ?? $printermodels_id,
                $labels[$slot] ?? $slot,
                implode(', ', array_unique($cartridges))
            );
        }
        sort($out);
        return $out;
    }

    // ── Import ────────────────────────────────────────────────────────────────

    /** Droits natifs utiles : créer une cartouche, ou au moins modifier celles qui existent. */
    public static function canWrite(): bool {
        return Session::haveRight('cartridge', CREATE) || Session::haveRight('cartridge', UPDATE);
    }

    /**
     * Importe, tout ou rien : cartouches créées ou reprises, compatibilités, emplacements, capacités ; trace dans le
     * journal des imports.
     *
     * @return array ['ok' => bool, 'errors' => string[], 'counts' => array]
     */
    public static function apply(array $rows, string $filename, array $choices): array {
        global $DB;

        $counts   = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'links' => 0, 'slots' => 0, 'capacities' => 0];
        $refusal  = static fn(string $message) => ['ok' => false, 'errors' => [$message], 'counts' => $counts];
        if (!self::canWrite()) {
            return $refusal(__('Droit GLPI manquant : créer ou modifier une cartouche.', 'printgestion'));
        }

        $analysis    = self::analyze($rows);
        $plan        = self::plan($analysis, $choices);
        $entities_id = Session::getActiveEntity();
        $now         = $_SESSION['glpi_currenttime'];
        $types       = [];
        foreach ($DB->request(['SELECT' => ['snmp_property', 'cartridgeitemtypes_id'], 'FROM' => 'glpi_plugin_printgestion_snmp_mapping']) as $row) {
            if ((int) $row['cartridgeitemtypes_id'] > 0) {
                $types[mb_strtolower((string) $row['snmp_property'])] = (int) $row['cartridgeitemtypes_id'];
            }
        }
        $to_create = array_filter(
            array_keys($plan),
            static fn(string $rkey) => $plan[$rkey]['skip'] === null && empty($analysis['cartridges'][$rkey]['existing'])
        );
        $new_input = ['entities_id' => $entities_id];
        if (!empty($to_create) && !(new CartridgeItem())->can(-1, CREATE, $new_input)) {
            return $refusal(__('Droit GLPI manquant : créer une cartouche dans l\'entité active.', 'printgestion'));
        }

        try {
            PluginPrintgestionDemande::transactional(function () use ($analysis, $plan, $entities_id, $now, $types, $filename, &$counts) {
                global $DB;

                foreach ($plan as $rkey => $step) {
                    if ($step['skip'] !== null) {
                        $counts['skipped']++;
                        continue;
                    }
                    $cartridge = $analysis['cartridges'][$rkey];
                    $changed   = false;
                    $item      = new CartridgeItem();
                    if (count($cartridge['existing']) === 1) {
                        $id = (int) array_key_first($cartridge['existing']);
                        if (!$item->getFromDB($id) || !$item->can($id, UPDATE)) {
                            throw new RuntimeException(sprintf(__('Cartouche « %s » existante : vous ne pouvez pas la modifier.', 'printgestion'), $cartridge['ref']));
                        }
                    } else {
                        $type = 0;
                        foreach ($step['slots'] as $slot) {
                            if (isset($types[$slot])) {
                                $type = $types[$slot];
                                break;
                            }
                        }
                        $id = (int) $item->add([
                            'name'                  => $cartridge['name'],
                            'ref'                   => $cartridge['ref'],
                            'entities_id'           => $entities_id,
                            'is_recursive'          => 1,
                            'manufacturers_id'      => $cartridge['manufacturers_id'],
                            'cartridgeitemtypes_id' => $type,
                            'alarm_threshold'       => Entity::getUsedConfig('cartridges_alert_repeat', $entities_id, 'default_cartridges_alarm_threshold', 10),
                            'comment'               => sprintf(__('Créée par l\'import des consommables compatibles (fichier %s).', 'printgestion'), $filename),
                        ]);
                        if ($id <= 0) {
                            throw new RuntimeException(sprintf(__('Cartouche %s : création refusée par GLPI.', 'printgestion'), $cartridge['ref']));
                        }
                        $counts['created']++;
                    }

                    foreach ($step['targets'] as $printermodels_id => $capacity) {
                        $compat = ['cartridgeitems_id' => $id, 'printermodels_id' => (int) $printermodels_id];
                        if (countElementsInTable('glpi_cartridgeitems_printermodels', $compat) === 0) {
                            if (!(new CartridgeItem_PrinterModel())->add($compat)) {
                                throw new RuntimeException(sprintf(__('Cartouche %s : compatibilité avec un modèle non enregistrée.', 'printgestion'), $cartridge['ref']));
                            }
                            $counts['links']++;
                            $changed = true;
                        }
                        if ($capacity !== null) {
                            $current = $DB->request([
                                'SELECT' => ['id', 'pages', 'is_manual'],
                                'FROM'   => self::TABLE_CAPACITIES,
                                'WHERE'  => $compat,
                                'LIMIT'  => 1,
                            ])->current();
                            $values = ['pages' => (int) $capacity, 'is_manual' => 0, 'users_id' => (int) Session::getLoginUserID(), 'date_mod' => $now];
                            if (!is_array($current)) {
                                $DB->insert(self::TABLE_CAPACITIES, $compat + $values);
                                $counts['capacities']++;
                                $changed = true;
                            } elseif ((int) $current['is_manual'] === 1) {
                                // Corrigée à la main sur la fiche de la cartouche : le fichier ne la remplace pas.
                            } elseif ((int) $current['pages'] !== (int) $capacity) {
                                $DB->update(self::TABLE_CAPACITIES, $values, ['id' => (int) $current['id']]);
                                $counts['capacities']++;
                                $changed = true;
                            }
                        }
                    }
                    foreach ($step['slots'] as $slot) {
                        $binding = ['cartridgeitems_id' => $id, 'snmp_property' => $slot];
                        if (countElementsInTable('glpi_plugin_printgestion_cartridge_snmp', $binding) === 0) {
                            $DB->insert('glpi_plugin_printgestion_cartridge_snmp', $binding);
                            $counts['slots']++;
                            $changed = true;
                        }
                    }
                    if (count($cartridge['existing']) === 1) {
                        $counts[$changed ? 'updated' : 'unchanged']++;
                    }
                }

                $DB->insert(PluginPrintgestionSageimport::getTable(), [
                    'type'          => PluginPrintgestionSageimport::TYPE_COMPAT,
                    'filename'      => mb_substr($filename, 0, 255),
                    'users_id'      => (int) Session::getLoginUserID(),
                    'nb_created'    => $counts['created'],
                    'nb_updated'    => $counts['updated'],
                    'nb_unchanged'  => $counts['unchanged'],
                    'nb_absent'     => $counts['skipped'],
                    'nb_linked'     => $counts['links'],
                    'date_creation' => $now,
                ]);
            });
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('sage-import', sprintf('Import des consommables compatibles du fichier %s annulé.', $filename), $e);
            return $refusal($e instanceof RuntimeException
                ? $e->getMessage() . ' ' . __('Import annulé : rien n\'a été modifié.', 'printgestion')
                : __('Import annulé (erreur technique, détail dans le journal printgestion) : rien n\'a été modifié.', 'printgestion'));
        }

        // Résolutions des cartouches et estimations : à recalculer avec les nouvelles liaisons.
        PluginPrintgestionSnmpmapping::clearResolved();
        PluginPrintgestionAlert::invalidateCache();
        return ['ok' => true, 'errors' => [], 'counts' => $counts];
    }

    // ── Héritage par famille : un nouveau modèle reprend les cartouches de sa famille ─────────────────────────────

    /** Hook item_add de PrinterModel : l'inventaire vient de créer un modèle (« HP Color LaserJet MFP E77830 »). */
    public static function onModelAdded(CommonDBTM $model): void {
        if (!$model instanceof PrinterModel || !PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return;
        }
        try {
            self::inheritForModel((int) $model->getID(), (string) ($model->fields['name'] ?? ''));
        } catch (Throwable $e) {
            // Jamais d'échec de l'inventaire pour un héritage manqué : la passe quotidienne le reprendra.
            PluginPrintgestionLogger::error('consommables', sprintf('Modèle %d : cartouches de la famille non reprises à sa création.', (int) $model->getID()), $e);
        }
    }

    /**
     * Donne à un modèle SANS cartouche compatible celles des modèles de sa famille (sameFamily()) qui en ont, avec
     * leurs capacités : « HP Color LaserJet MFP E77830 », créé par l'inventaire, reprend ce que l'import a déclaré
     * pour « Color LaserJet MFP E778 ». Un modèle qui a déjà une cartouche n'est jamais touché (réglé à la main ou
     * par l'import). Rien n'est supprimé.
     *
     * @return array ['cartridges' => int, 'capacities' => int, 'from' => string[] (modèles sources)]
     */
    public static function inheritForModel(int $printermodels_id, string $name = ''): array {
        global $DB;

        $out = ['cartridges' => 0, 'capacities' => 0, 'from' => []];
        if ($printermodels_id <= 0) {
            return $out;
        }
        if ($name === '') {
            $name = (string) Dropdown::getDropdownName('glpi_printermodels', $printermodels_id);
        }
        if (trim($name) === '' || countElementsInTable('glpi_cartridgeitems_printermodels', ['printermodels_id' => $printermodels_id]) > 0) {
            return $out;
        }

        // Modèles de la même famille qui ont des cartouches (non supprimées).
        $sources = [];
        foreach ($DB->request([
            'SELECT'     => ['pm.id', 'pm.name'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_printermodels AS pm',
            'INNER JOIN' => [
                'glpi_cartridgeitems_printermodels AS cpm' => ['ON' => ['pm' => 'id', 'cpm' => 'printermodels_id']],
                'glpi_cartridgeitems AS ci'                => ['ON' => ['cpm' => 'cartridgeitems_id', 'ci' => 'id']],
            ],
            'WHERE'      => ['ci.is_deleted' => 0, ['NOT' => ['pm.id' => $printermodels_id]]],
            'ORDER'      => ['pm.id'],
        ]) as $row) {
            if (self::sameFamily($name, (string) $row['name'])) {
                $sources[(int) $row['id']] = (string) $row['name'];
            }
        }
        if (empty($sources)) {
            return $out;
        }

        $cartridges = [];
        foreach ($DB->request([
            'SELECT'     => ['cpm.cartridgeitems_id'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_cartridgeitems_printermodels AS cpm',
            'INNER JOIN' => ['glpi_cartridgeitems AS ci' => ['ON' => ['cpm' => 'cartridgeitems_id', 'ci' => 'id']]],
            'WHERE'      => ['ci.is_deleted' => 0, 'cpm.printermodels_id' => array_keys($sources)],
        ]) as $row) {
            $cartridges[] = (int) $row['cartridgeitems_id'];
        }
        // Capacité de chaque cartouche : celle du premier modèle source qui en a une.
        $capacities = [];
        if ($DB->tableExists(self::TABLE_CAPACITIES)) {
            foreach ($DB->request([
                'SELECT' => ['cartridgeitems_id', 'pages'],
                'FROM'   => self::TABLE_CAPACITIES,
                'WHERE'  => ['printermodels_id' => array_keys($sources), 'cartridgeitems_id' => $cartridges ?: [0], 'pages' => ['>', 0]],
                'ORDER'  => ['printermodels_id'],
            ]) as $row) {
                $capacities[(int) $row['cartridgeitems_id']] ??= (int) $row['pages'];
            }
        }

        $now = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        foreach ($cartridges as $cartridgeitems_id) {
            $link = ['cartridgeitems_id' => $cartridgeitems_id, 'printermodels_id' => $printermodels_id];
            // Table de liaison native : écrite directement, l'inventaire n'a pas de session (pas de droits à vérifier).
            if (countElementsInTable('glpi_cartridgeitems_printermodels', $link) === 0) {
                $DB->insert('glpi_cartridgeitems_printermodels', $link);
                $out['cartridges']++;
            }
            if (isset($capacities[$cartridgeitems_id]) && countElementsInTable(self::TABLE_CAPACITIES, $link) === 0) {
                $DB->insert(self::TABLE_CAPACITIES, $link + ['pages' => $capacities[$cartridgeitems_id], 'is_manual' => 0, 'users_id' => 0, 'date_mod' => $now]);
                $out['capacities']++;
            }
        }
        $out['from'] = array_values($sources);
        if ($out['cartridges'] > 0) {
            PluginPrintgestionLogger::info('consommables', sprintf(
                'Modèle « %1$s » (%2$d) : %3$d cartouche(s) et %4$d capacité(s) reprises de sa famille (%5$s).',
                $name,
                $printermodels_id,
                $out['cartridges'],
                $out['capacities'],
                implode(', ', array_slice($out['from'], 0, 5))
            ));
            PluginPrintgestionSnmpmapping::clearResolved();
            PluginPrintgestionAlert::invalidateCache();
        }
        return $out;
    }

    /**
     * Passe de rattrapage (tâche quotidienne) : chaque modèle porté par une imprimante active et sans aucune cartouche
     * compatible tente l'héritage. Couvre les modèles créés pendant que le plugin était désactivé, ou avant l'import.
     *
     * @return int modèles complétés
     */
    public static function inheritAllModels(): int {
        global $DB;

        $done = 0;
        foreach ($DB->request([
            'SELECT'     => ['pm.id', 'pm.name'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_printermodels AS pm',
            'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['p' => 'printermodels_id', 'pm' => 'id']]],
            'LEFT JOIN'  => ['glpi_cartridgeitems_printermodels AS cpm' => ['ON' => ['pm' => 'id', 'cpm' => 'printermodels_id']]],
            'WHERE'      => ['p.is_deleted' => 0, 'p.is_template' => 0, 'cpm.id' => null],
        ]) as $row) {
            if (self::inheritForModel((int) $row['id'], (string) $row['name'])['cartridges'] > 0) {
                $done++;
            }
        }
        return $done;
    }

    /**
     * Capacités connues pour ces modèles d'imprimante : « printermodels_id|cartridgeitems_id » => pages.
     *
     * @param int[] $printermodels_ids
     */
    public static function capacitiesFor(array $printermodels_ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printermodels_ids))));
        if (empty($ids) || !$DB->tableExists(self::TABLE_CAPACITIES)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['printermodels_id', 'cartridgeitems_id', 'pages'],
            'FROM'   => self::TABLE_CAPACITIES,
            'WHERE'  => ['printermodels_id' => $ids, 'pages' => ['>', 0]],
        ]) as $row) {
            $out[(int) $row['printermodels_id'] . '|' . (int) $row['cartridgeitems_id']] = (int) $row['pages'];
        }
        return $out;
    }

    // ── Écrans ────────────────────────────────────────────────────────────────

    /**
     * Capacités d'un consommable : une ligne par modèle d'imprimante compatible (ou qui garde une capacité), avec la
     * capacité connue (null si aucune).
     *
     * @return array printermodels_id => ['model', 'pages' => ?int, 'is_manual' => bool, 'users_id', 'date_mod']
     */
    public static function capacitiesOf(int $cartridgeitems_id): array {
        global $DB;

        $out = [];
        if ($cartridgeitems_id <= 0) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT'     => ['pm.id', 'pm.name'],
            'FROM'       => 'glpi_cartridgeitems_printermodels AS cpm',
            'INNER JOIN' => ['glpi_printermodels AS pm' => ['ON' => ['cpm' => 'printermodels_id', 'pm' => 'id']]],
            'WHERE'      => ['cpm.cartridgeitems_id' => $cartridgeitems_id],
        ]) as $row) {
            $out[(int) $row['id']] = ['model' => (string) $row['name'], 'pages' => null, 'is_manual' => false, 'users_id' => 0, 'date_mod' => null];
        }
        if ($DB->tableExists(self::TABLE_CAPACITIES)) {
            foreach ($DB->request([
                'SELECT'    => ['c.printermodels_id', 'c.pages', 'c.is_manual', 'c.users_id', 'c.date_mod', 'pm.name'],
                'FROM'      => self::TABLE_CAPACITIES . ' AS c',
                'LEFT JOIN' => ['glpi_printermodels AS pm' => ['ON' => ['c' => 'printermodels_id', 'pm' => 'id']]],
                'WHERE'     => ['c.cartridgeitems_id' => $cartridgeitems_id],
            ]) as $row) {
                $out[(int) $row['printermodels_id']] = [
                    'model'     => (string) ($row['name'] ?? ''),
                    'pages'     => (int) $row['pages'],
                    'is_manual' => (int) $row['is_manual'] === 1,
                    'users_id'  => (int) $row['users_id'],
                    'date_mod'  => $row['date_mod'],
                ];
            }
        }
        uasort($out, static fn(array $a, array $b) => strcasecmp($a['model'], $b['model']));
        return $out;
    }

    /**
     * Carte « Capacité de ce consommable » de l'onglet Print Gestion d'une cartouche : une ligne par modèle compatible,
     * capacité modifiable avec le droit de modifier les liaisons. Vide si la cartouche n'a aucun modèle compatible.
     */
    public static function renderCapacities(CartridgeItem $item, bool $can_edit): string {
        $cartridgeitems_id = (int) $item->getID();
        $rows              = self::capacitiesOf($cartridgeitems_id);
        if (empty($rows)) {
            return '';
        }
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ref     = trim((string) ($item->fields['ref'] ?? ''));
        $entries = [];
        foreach ($rows as $printermodels_id => $row) {
            $pages = $row['pages'] === null ? '' : number_format($row['pages'], 0, ',', ' ');
            $entries[] = [
                'model'  => $esc($row['model']),
                'ref'    => $ref !== '' ? "<code>" . $esc($ref) . "</code>" : "<span class='text-muted'>—</span>",
                'pages'  => $can_edit
                    ? "<input type='text' inputmode='numeric' class='form-control form-control-sm text-end ms-auto' style='max-width: 9rem'"
                        . " name='capacity[" . (int) $printermodels_id . "]' value='" . $esc($pages) . "' placeholder='" . $esc(__('aucune', 'printgestion')) . "'"
                        . " aria-label='" . $esc(sprintf(__('Capacité sur %s', 'printgestion'), $row['model'])) . "'>"
                    : "<span class='d-block text-end'>" . ($pages !== '' ? $esc($pages) : "<span class='text-muted'>—</span>") . "</span>",
                'origin' => $row['pages'] === null
                    ? "<span class='text-muted'>" . $esc(__('aucune', 'printgestion')) . "</span>"
                    : ($row['is_manual']
                        ? "<span class='badge bg-blue-lt'>" . $esc(__('corrigée à la main', 'printgestion')) . "</span>"
                        : "<span class='badge bg-secondary-lt'>" . $esc(__('fichier fournisseur', 'printgestion')) . "</span>"),
                'date'   => $row['date_mod'] !== null
                    ? $esc(Html::convDateTime((string) $row['date_mod'])) . ($row['users_id'] > 0 ? " <span class='text-muted small'>" . $esc(getUserName($row['users_id'])) . "</span>" : '')
                    : '',
            ];
        }
        // La capacité est celle du CONSOMMABLE (cartouche, tambour, bac…), pas un compteur de l'imprimante : rangée par
        // modèle seulement parce que le fournisseur en donne parfois une différente selon la machine.
        $html = "<div class='card mt-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(__('Capacité de ce consommable', 'printgestion'))
            . "</h3></div><div class='card-body'><p class='text-muted small'>" . $esc(__('Nombre de pages que fait ce consommable (cartouche, tambour, bac de récupération…), noté pour chaque modèle d\'imprimante compatible : le fournisseur en donne parfois un différent selon la machine. Il vient du fichier du fournisseur (import des consommables compatibles) ou d\'une correction ici ; une correction n\'est jamais remplacée par un nouvel import. Il sert à estimer quand le consommable sera vide, tant qu\'aucun cycle complet n\'a été mesuré sur l\'imprimante. Vide : pas de capacité, le rendement par défaut s\'applique.', 'printgestion'))
            . "</p>";
        if ($can_edit) {
            $html .= "<form method='post' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/cartridgesnmp.form.php') . "'>"
                . Html::hidden('cartridgeitems_id', ['value' => $cartridgeitems_id]);
        }
        $html .= "<div data-pg-noclick='1'>" . PluginPrintgestionUi::datatable([
            'model'  => __('Utilisé dans le modèle', 'printgestion'),
            'ref'    => __('Référence du consommable', 'printgestion'),
            'pages'  => ['label' => "<span class='d-block text-end'>" . $esc(__('Capacité du consommable (pages)', 'printgestion')) . "</span>", 'raw_header' => true],
            'origin' => __('Origine', 'printgestion'),
            'date'   => __('Mise à jour', 'printgestion'),
        ], $entries, ['model' => 'raw_html', 'ref' => 'raw_html', 'pages' => 'raw_html', 'origin' => 'raw_html', 'date' => 'raw_html']) . "</div>";
        if ($can_edit) {
            $html .= "<div class='text-center mt-3'><button type='submit' name='save_capacities' value='1' class='btn btn-primary'>"
                . "<i class='ti ti-device-floppy me-1'></i>" . $esc(__('Enregistrer les capacités', 'printgestion')) . "</button></div>";
            $html .= Html::closeForm(false);
        }
        return $html . "</div></div>";
    }

    /**
     * Enregistre les capacités saisies sur l'onglet d'une cartouche : seulement pour ses modèles compatibles (ou qui
     * gardent une capacité) ; vide = capacité retirée ; une valeur changée devient « corrigée à la main ».
     *
     * @param array $input printermodels_id => valeur saisie
     * @return array ['changed' => int, 'errors' => string[]]
     */
    public static function saveCapacities(int $cartridgeitems_id, array $input): array {
        global $DB;

        $out  = ['changed' => 0, 'errors' => []];
        $rows = self::capacitiesOf($cartridgeitems_id);
        $now  = $_SESSION['glpi_currenttime'];
        foreach ($input as $printermodels_id => $raw) {
            $printermodels_id = (int) $printermodels_id;
            if (!isset($rows[$printermodels_id]) || is_array($raw)) {
                continue;
            }
            $current = $rows[$printermodels_id]['pages'];
            $pages   = self::parseCapacity((string) $raw);
            if ($pages === false) {
                $out['errors'][] = sprintf(__('%1$s : « %2$s » n\'est pas un nombre de pages (de 1 à 10 000 000).', 'printgestion'), $rows[$printermodels_id]['model'], (string) $raw);
                continue;
            }
            $where = ['cartridgeitems_id' => $cartridgeitems_id, 'printermodels_id' => $printermodels_id];
            if ($pages === null) {
                if ($current !== null) {
                    $DB->delete(self::TABLE_CAPACITIES, $where);
                    $out['changed']++;
                }
                continue;
            }
            if ($pages === $current) {
                continue;
            }
            $values = ['pages' => $pages, 'is_manual' => 1, 'users_id' => (int) Session::getLoginUserID(), 'date_mod' => $now];
            if ($current === null) {
                $DB->insert(self::TABLE_CAPACITIES, $where + $values);
            } else {
                $DB->update(self::TABLE_CAPACITIES, $values, $where);
            }
            $out['changed']++;
        }
        if ($out['changed'] > 0) {
            // Les estimations des alertes s'appuient sur ces capacités.
            PluginPrintgestionAlert::invalidateCache();
        }
        return $out;
    }

    /** Écran de contrôle : modèles, cartouches, avertissements, puis « Importer ». */
    public static function showPreview(array $pending): void {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rows   = (array) $pending['rows'];
        $errors = (array) $pending['errors'];

        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'>" . $esc(sprintf(
            __('Contrôle avant import — Consommables compatibles — fichier %s', 'printgestion'),
            $pending['filename']
        )) . "</h3></div><div class='card-body'>";

        $list = static function (array $items) use ($esc): string {
            if (empty($items)) {
                return "<p class='text-muted small mb-2'>" . $esc(__('Aucun.', 'printgestion')) . "</p>";
            }
            $html = "<ul class='small mb-2'>";
            foreach (array_slice($items, 0, PluginPrintgestionSageimport::LIST_MAX) as $item) {
                $html .= '<li>' . $esc($item) . '</li>';
            }
            if (count($items) > PluginPrintgestionSageimport::LIST_MAX) {
                $html .= '<li>' . $esc(sprintf(__('… et %d autre(s)', 'printgestion'), count($items) - PluginPrintgestionSageimport::LIST_MAX)) . '</li>';
            }
            return $html . '</ul>';
        };

        if (!empty($errors)) {
            echo "<div class='alert alert-danger'><strong>" . $esc(sprintf(
                _n('%d erreur : import impossible, corrigez le fichier puis redéposez-le.', '%d erreurs : import impossible, corrigez le fichier puis redéposez-le.', count($errors), 'printgestion'),
                count($errors)
            )) . "</strong>" . $list($errors) . "</div>";
            self::closePreview($pending, false);
            return;
        }

        $analysis = self::analyze($rows);
        $models   = $analysis['models'];
        $carts    = $analysis['cartridges'];
        $new      = count(array_filter($carts, static fn(array $c) => empty($c['existing'])));
        PluginPrintgestionUi::statsBar([
            ['count' => count($rows), 'label' => __('Lignes retenues', 'printgestion'),
             'tooltip' => __('Lignes du fichier, une ligne répétée à l\'identique comptée une fois', 'printgestion'),
             'icon' => 'ti ti-file-spreadsheet', 'color' => 'secondary'],
            ['count' => count($models), 'label' => __('Modèles du fichier', 'printgestion'), 'icon' => 'ti ti-printer', 'color' => 'blue'],
            ['count' => count(array_filter($models, static fn(array $m) => empty($m['matches']))), 'label' => __('Sans modèle GLPI', 'printgestion'),
             'tooltip' => __('Aucun modèle GLPI de même famille : choisissez-en un, sinon leurs consommables sont ignorés', 'printgestion'),
             'icon' => 'ti ti-question-mark', 'color' => 'orange'],
            ['count' => $new, 'label' => __('Cartouches à créer', 'printgestion'), 'icon' => 'ti ti-plus', 'color' => 'green'],
            ['count' => count($carts) - $new, 'label' => __('Cartouches existantes', 'printgestion'), 'icon' => 'ti ti-equal', 'color' => 'secondary'],
        ]);

        if (!self::canWrite()) {
            echo "<div class='alert alert-warning'>" . $esc(__('Vous n\'avez pas le droit GLPI de créer ou de modifier une cartouche : l\'import sera refusé.', 'printgestion')) . "</div>";
        }
        if (!empty($pending['warnings'])) {
            echo "<div class='alert alert-warning'><strong>" . $esc(__('Avertissements de lecture (non bloquants)', 'printgestion')) . "</strong>"
                . $list((array) $pending['warnings']) . "</div>";
        }

        $form_id = 'pg-compat-' . bin2hex(random_bytes(4));
        echo "<form method='post' id='{$form_id}' action='" . $esc(PluginPrintgestionSageimport::getPageURL()) . "'>";
        echo Html::hidden('token', ['value' => (string) $pending['token']]);
        echo Html::hidden('pg_choices', ['value' => '']);

        // Suites suspectes.
        foreach ($analysis['groups'] as $gkey => $group) {
            echo "<div class='alert alert-warning'><div class='form-check mb-0'>"
                . "<input type='checkbox' class='form-check-input' id='{$form_id}-g{$gkey}' data-pg-merge='" . $esc($gkey) . "' checked>"
                . "<label class='form-check-label' for='{$form_id}-g{$gkey}'><strong>" . $esc(sprintf(
                    __('Modèles %1$s : %2$d modèles qui se suivent, une ligne chacun.', 'printgestion'),
                    $group['label'],
                    count($group['members'])
                )) . "</strong> " . $esc(sprintf(
                    __('Probablement une recopie incrémentée d\'Excel. Coché : les consommables de toute la suite vont aussi aux modèles GLPI de « %s ».', 'printgestion'),
                    $models[$group['first']]['model']
                )) . "</label></div></div>";
        }

        // Modèles du fichier.
        $in_group = [];
        foreach ($analysis['groups'] as $group) {
            foreach ($group['members'] as $mkey) {
                $in_group[$mkey] = true;
            }
        }
        echo "<h4>" . $esc(__('Modèles du fichier et modèles GLPI', 'printgestion')) . "</h4>"
            . "<p class='text-muted small'>" . $esc(__('Modèles GLPI de même famille trouvés pour chaque modèle du fichier (lettre et trois premiers chiffres : E77822 = E778). Ajoutez ou retirez-en : les consommables du modèle seront déclarés compatibles avec ceux qui restent.', 'printgestion')) . "</p>";
        $entries = [];
        foreach ($models as $mkey => $model) {
            $printers = 0;
            foreach (array_keys($model['matches']) as $id) {
                $printers += $analysis['glpi_models'][$id]['printers'];
            }
            $badges = '';
            if (empty($model['matches'])) {
                $badges .= " <span class='badge bg-warning text-warning-fg ms-1'>" . $esc(__('aucun modèle GLPI', 'printgestion')) . "</span>";
            }
            if (isset($in_group[$mkey])) {
                $badges .= " <span class='badge bg-orange-lt ms-1'>" . $esc(__('suite suspecte', 'printgestion')) . "</span>";
            }
            $entries[] = [
                'model'    => $esc(trim($model['manufacturer'] . ' ' . $model['model'])) . $badges
                    . "<span class='d-block text-muted small'>" . $esc(sprintf(_n('%d ligne', '%d lignes', $model['lines'], 'printgestion'), $model['lines']))
                    . ($model['codes'] ? ' — ' . $esc(sprintf(__('famille %s', 'printgestion'), mb_strtoupper(implode(', ', $model['codes'])))) : '') . "</span>",
                // Comme les emplacements : liste créée au clic sur « modifier », options tirées de pgCompatModels.
                'glpi'     => "<div data-pg-mkey='" . $esc($mkey) . "'><span data-pg-slot-text>"
                    . (empty($model['matches'])
                        ? "<span class='text-muted'>" . $esc(__('aucun', 'printgestion')) . "</span>"
                        : $esc(implode(', ', array_map(static fn(int $id) => $analysis['glpi_models'][$id]['name'], array_keys($model['matches'])))))
                    . "</span> <a href='#' class='small ms-1' data-pg-slot-edit>" . $esc(__('modifier', 'printgestion')) . "</a>"
                    . "<select multiple class='form-select d-none' aria-label='" . $esc(__('Modèles GLPI retenus', 'printgestion')) . "'>"
                    . implode('', array_map(static fn(int $id) => "<option value='" . $id . "' selected>" . $esc($analysis['glpi_models'][$id]['name']) . "</option>", array_keys($model['matches'])))
                    . "</select></div>",
                'printers' => "<span class='d-block text-end'>" . $printers . "</span>",
            ];
        }
        echo "<div class='mb-3' data-pg-noclick='1'>" . PluginPrintgestionUi::datatable([
            'model'    => __('Modèle du fichier', 'printgestion'),
            'glpi'     => __('Modèles GLPI retenus', 'printgestion'),
            'printers' => ['label' => "<span class='d-block text-end'>" . $esc(__('Imprimantes', 'printgestion')) . "</span>", 'raw_header' => true],
        ], $entries, ['model' => 'raw_html', 'glpi' => 'raw_html', 'printers' => 'raw_html']) . "</div>";

        // Cartouches.
        echo "<h4>" . $esc(__('Consommables', 'printgestion')) . "</h4>"
            . "<p class='text-muted small'>" . $esc(__('Une cartouche par référence : créée, ou reprise si une cartouche GLPI porte déjà cette référence (jamais renommée). L\'emplacement est déduit du nom : la commande de toner s\'en sert pour savoir quelle cartouche commander. Les emplacements déjà liés sont gardés.', 'printgestion')) . "</p>";
        $slot_options = self::slotOptions();
        $model_names  = array_map(static fn(array $m) => $m['model'], $models);
        $entries      = [];
        foreach ($carts as $rkey => $cartridge) {
            $blocked = count($cartridge['existing']) > 1;
            $state   = '';
            if ($blocked) {
                $state = "<span class='badge bg-danger text-danger-fg'>" . $esc(sprintf(
                    __('plusieurs cartouches GLPI ont cette référence (%s) : exclue', 'printgestion'),
                    implode(', ', array_map(static fn(int $id, string $n) => $n . ' #' . $id, array_keys($cartridge['existing']), $cartridge['existing']))
                )) . "</span>";
                $name = $esc($cartridge['name']);
            } elseif (!empty($cartridge['existing'])) {
                $id    = (int) array_key_first($cartridge['existing']);
                $state = "<span class='badge bg-blue-lt'>" . $esc(__('existante', 'printgestion')) . "</span>";
                $name  = "<a href='" . $esc(CartridgeItem::getFormURLWithID($id)) . "' target='_blank'>" . $esc($cartridge['existing'][$id]) . "</a>";
            } else {
                $state = "<span class='badge bg-green-lt'>" . $esc(__('à créer', 'printgestion')) . "</span>";
                $name  = $esc($cartridge['name']);
            }
            if ($cartridge['sage_unknown']) {
                $state .= " <span class='badge bg-warning text-warning-fg mt-1'>" . $esc(__('absente du référentiel articles Sage', 'printgestion')) . "</span>";
            }
            $capacities = array_values(array_unique(array_filter($cartridge['models'], static fn($c) => $c !== null)));
            sort($capacities);
            $bound = !empty($cartridge['bound'])
                ? "<span class='d-block text-muted small mt-1'>" . $esc(sprintf(__('déjà liée : %s', 'printgestion'), implode(', ', array_map(
                    static fn(string $s) => $slot_options[$s] ?? $s,
                    $cartridge['bound']
                )))) . "</span>"
                : '';
            $entries[] = [
                'import'   => "<div class='text-center'><input type='checkbox' class='form-check-input' data-pg-import='" . $esc($rkey) . "'"
                    . ($blocked ? ' disabled' : ' checked') . "></div>",
                'ref'      => "<code>" . $esc($cartridge['ref']) . "</code>",
                'name'     => $name,
                // Liste créée au clic sur « modifier » (271 listes complètes alourdissaient la page de plusieurs Mo) :
                // seules les valeurs retenues sont dans la page, les autres options viennent de pgCompatSlots.
                'slots'    => "<div data-pg-rkey='" . $esc($rkey) . "'><span data-pg-slot-text>"
                    . $esc(empty($cartridge['slots']) ? __('aucun', 'printgestion') : implode(', ', array_map(static fn(string $s) => $slot_options[$s] ?? $s, $cartridge['slots'])))
                    . "</span> <a href='#' class='small ms-1' data-pg-slot-edit>" . $esc(__('modifier', 'printgestion')) . "</a>"
                    . "<select multiple class='form-select d-none' aria-label='" . $esc(__('Emplacements', 'printgestion')) . "'>"
                    . implode('', array_map(static fn(string $s) => "<option value='" . $esc($s) . "' selected>" . $esc($slot_options[$s] ?? $s) . "</option>", $cartridge['slots']))
                    . "</select></div>" . $bound,
                'capacity' => "<span class='d-block text-end'>" . $esc(implode(' / ', array_map(static fn(int $c) => number_format($c, 0, ',', ' '), $capacities))) . "</span>",
                'models'   => "<span class='small'>" . $esc(implode(', ', array_map(static fn(string $k) => $model_names[$k] ?? $k, array_keys($cartridge['models'])))) . "</span>",
                'state'    => $state,
            ];
        }
        echo "<div class='mb-3' data-pg-noclick='1'>" . PluginPrintgestionUi::datatable([
            'import'   => ['label' => "<span class='d-block text-center'>" . $esc(__('Importer', 'printgestion')) . "</span>", 'raw_header' => true],
            'ref'      => __('Référence', 'printgestion'),
            'name'     => __('Nom', 'printgestion'),
            'slots'    => __('Emplacements', 'printgestion'),
            'capacity' => ['label' => "<span class='d-block text-end'>" . $esc(__('Capacité (pages)', 'printgestion')) . "</span>", 'raw_header' => true],
            'models'   => __('Modèles du fichier', 'printgestion'),
            'state'    => __('État', 'printgestion'),
        ], $entries, ['import' => 'raw_html', 'ref' => 'raw_html', 'name' => 'raw_html', 'slots' => 'raw_html', 'capacity' => 'raw_html', 'models' => 'raw_html', 'state' => 'raw_html']) . "</div>";

        echo "<h4 class='mt-3'>" . $esc(__('Points à vérifier', 'printgestion')) . "</h4>";
        echo "<div class='mb-2'><strong class='" . (empty($analysis['conflicts']) ? 'text-muted' : 'text-warning') . "'>" . $esc(sprintf(
            __('Emplacements ambigus après import (%d) : plusieurs cartouches liées au même emplacement d\'un même modèle, la commande ne saura pas laquelle prendre. Retirez l\'emplacement en trop.', 'printgestion'),
            count($analysis['conflicts'])
        )) . "</strong>" . $list($analysis['conflicts']) . "</div>";
        echo "<div class='mb-2'><strong class='" . (empty($analysis['warnings']) ? 'text-muted' : 'text-warning') . "'>" . $esc(sprintf(
            __('Remarques sur le fichier (%d)', 'printgestion'),
            count($analysis['warnings'])
        )) . "</strong>" . $list($analysis['warnings']) . "</div>";

        $glpi_models = [];
        foreach ($analysis['glpi_models'] as $id => $glpi_model) {
            $glpi_models[] = [(string) $id, $glpi_model['name']];
        }
        self::closePreview($pending, true, $form_id, $glpi_models);
    }

    /** Boutons Importer / Abandonner et regroupement des choix à l'envoi (un seul champ : pas de limite de champs PHP). */
    private static function closePreview(array $pending, bool $can_apply, string $form_id = '', array $glpi_models = []): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if ($form_id === '') {
            echo "<form method='post' action='" . $esc(PluginPrintgestionSageimport::getPageURL()) . "'>";
            echo Html::hidden('token', ['value' => (string) $pending['token']]);
        }
        echo "<div class='d-flex gap-2 mt-3'>";
        if ($can_apply) {
            echo "<button type='submit' data-pg-submit-once='1' name='apply' value='1' class='btn btn-success'>"
                . "<i class='ti ti-check me-1'></i>" . $esc(__('Importer', 'printgestion')) . "</button>";
        }
        echo "<button type='submit' name='abandon' value='1' class='btn btn-outline-secondary'>" . $esc(__('Abandonner', 'printgestion')) . "</button>";
        echo "</div>";
        Html::closeForm();
        echo "</div></div>";

        if ($form_id !== '') {
            $flags      = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
            $slots_json = json_encode(array_map(null, array_keys(self::slotOptions()), array_values(self::slotOptions())), $flags);
            $model_json = json_encode($glpi_models, $flags);
            // Les choix partent dans pg_choices (JSON) ; les listes elles-mêmes ne sont pas envoyées.
            echo Html::scriptBlock(<<<JS
                (function () {
                    const form = document.getElementById('{$form_id}');
                    if (!form) { return; }
                    // [valeur, libellé] : emplacements, et tous les modèles GLPI.
                    const pgCompatSlots  = {$slots_json};
                    const pgCompatModels = {$model_json};
                    // « modifier » : la liste est complétée et affichée à la demande (une seule liste par clic, pas
                    // 350 au chargement).
                    form.addEventListener('click', function (event) {
                        const link = event.target.closest('[data-pg-slot-edit]');
                        if (!link) { return; }
                        event.preventDefault();
                        const cell = link.closest('[data-pg-rkey], [data-pg-mkey]');
                        const select = cell.querySelector('select');
                        const chosen = Array.from(select.options).map((o) => o.value);
                        (cell.hasAttribute('data-pg-mkey') ? pgCompatModels : pgCompatSlots).forEach(([value, label]) => {
                            if (!chosen.includes(value)) { select.add(new Option(label, value, false, false)); }
                        });
                        cell.querySelector('[data-pg-slot-text]').remove();
                        link.remove();
                        select.classList.remove('d-none');
                        if (window.jQuery && jQuery.fn.select2) {
                            jQuery(select).select2({width: '100%'});
                        } else {
                            select.size = 6;
                        }
                    });
                    form.addEventListener('submit', function (event) {
                        if (event.submitter && event.submitter.name === 'abandon') { return; }
                        const values = (select) => select ? Array.from(select.selectedOptions).map((o) => o.value).filter((v) => v !== '' && v !== '0') : [];
                        const choices = {models: {}, slots: {}, exclude: [], merge: []};
                        form.querySelectorAll('[data-pg-mkey]').forEach((div) => { choices.models[div.dataset.pgMkey] = values(div.querySelector('select')); });
                        form.querySelectorAll('[data-pg-rkey]').forEach((div) => { choices.slots[div.dataset.pgRkey] = values(div.querySelector('select')); });
                        form.querySelectorAll('input[data-pg-import]').forEach((box) => { if (!box.checked) { choices.exclude.push(box.dataset.pgImport); } });
                        form.querySelectorAll('input[data-pg-merge]:checked').forEach((box) => { choices.merge.push(box.dataset.pgMerge); });
                        form.querySelector('input[name="pg_choices"]').value = JSON.stringify(choices);
                        form.querySelectorAll('[data-pg-mkey] select, [data-pg-mkey] input, [data-pg-rkey] select, [data-pg-rkey] input').forEach((el) => { el.disabled = true; });
                    });
                })();
JS);
        }
    }
}
