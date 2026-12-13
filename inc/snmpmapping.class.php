<?php
/**
 * PluginPrintgestionSnmpmapping — mapping SNMP par constructeur.
 *
 * Table simple stockant : manufacturer + snmp_property → cartridge_type + toner_color.
 * Utilisée pour savoir quelle cartouche commander quand une propriété toner baisse.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionSnmpmapping extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_config';

    static function getTypeName($nb = 0) {
        return _n('Mapping SNMP', 'Mappings SNMP', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_snmp_mapping';
        }
        return parent::getTable($classname);
    }

    /**
     * Détecte automatiquement la couleur d'un toner depuis le nom de la propriété SNMP
     * ou le nom d'un type de cartouche. Utilisé pour colorer la barre de progression
     * dans le dashboard alertes (pas de logique métier dessus).
     */
    public static function detectColor(string $text): string {
        $lower = mb_strtolower($text);
        if (preg_match('/noir|black|schwarz|\bnero\b|\bnegro\b/u', $lower) === 1) {
            return 'black';
        }
        if (str_contains($lower, 'cyan')) {
            return 'cyan';
        }
        if (str_contains($lower, 'magenta')) {
            return 'magenta';
        }
        if (preg_match('/jaune|yellow|gelb|giallo|amarillo/u', $lower) === 1) {
            return 'yellow';
        }
        return 'other';
    }

    /**
     * Pré-remplit la table vide avec les propriétés des consommables commandés, sous leur nom
     * réel dans l'inventaire GLPI (glpi_printers_cartridgeinfos.property, voir
     * Glpi\Inventory\Asset\Cartridge::knownTags()), sans type de cartouche : l'administrateur
     * choisit le type par propriété. Ne fait rien si la table contient déjà des entrées.
     */
    public static function seedDefaults(): void {
        global $DB;

        if (!$DB->tableExists(self::getTable())) {
            return;
        }

        $count = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::getTable(),
        ])->current();

        if (is_array($count) && (int)($count['cpt'] ?? 0) > 0) {
            return;
        }

        // Une ligne par propriété, peu importe le constructeur. L'inventaire GLPI nomme les
        // emplacements colorés type + couleur (tonerblack, drumcyan…) ; unité de
        // développement, bac de récupération et kits n'ont pas de couleur (developer,
        // wastetoner, fuserkit…).
        $default = [
            'tonerblack'     => 'black',
            'tonercyan'      => 'cyan',
            'tonermagenta'   => 'magenta',
            'toneryellow'    => 'yellow',
            'fuserkit'       => 'other',
            'transferkit'    => 'other',
            'maintenancekit' => 'other',
        ];

        foreach ($default as $property => $color) {
            $DB->insert(self::getTable(), [
                'snmp_property' => $property,
                'toner_color'   => $color,
            ]);
        }
    }

    /** Référence non résolue : imprimante ou propriété introuvable. */
    const REF_NO_PRINTER = 'no_printer';
    /** Référence non résolue : modèle d'imprimante non renseigné. */
    const REF_NO_MODEL   = 'no_model';
    /** Référence non résolue : aucune cartouche liée et compatible avec le modèle. */
    const REF_NOT_FOUND  = 'not_found';
    /** Référence non résolue : plusieurs cartouches possibles, aucune n'est choisie. */
    const REF_AMBIGUOUS  = 'ambiguous';

    /** Résolutions calculées pendant la requête courante : "printers_id|property" => résultat. */
    private static array $resolved = [];

    /** Mapping SNMP de la requête (table globale, quelques lignes) : propriété en minuscules => ligne. */
    private static ?array $mappings = null;

    /** Noms des cartouches et des types de cartouche déjà lus pendant la requête : id => nom. */
    private static array $item_names = [];
    private static array $type_names = [];

    /** Oublie les résolutions de la requête : une cartouche vient d'être créée ou liée. */
    public static function clearResolved(): void {
        self::$resolved   = [];
        self::$mappings   = null;
        self::$item_names = [];
        self::$type_names = [];
    }

    /**
     * Résout la cartouche (CartridgeItem) à commander pour une imprimante et une
     * propriété SNMP. Résolution STRICTE : le modèle d'imprimante est obligatoire et
     * seule une cartouche déclarée compatible avec ce modèle peut être retenue.
     *
     *   1. Liaison directe cartouche ↔ propriété (onglet Print Gestion de la cartouche),
     *      restreinte aux cartouches compatibles avec le modèle de l'imprimante.
     *   2. À défaut, type de cartouche du mapping SNMP, restreint aux cartouches de ce
     *      type compatibles avec le modèle.
     *
     * Plusieurs candidates à la même étape : celle de l'entité de l'imprimante si elle
     * est seule dans ce cas, sinon aucune — l'ambiguïté est signalée, jamais tranchée
     * au hasard (cartouche standard et XL liées à la même propriété, par exemple).
     * Aucun repli sans modèle : ni liaison directe toutes imprimantes confondues, ni type
     * seul toutes marques. Une référence non résolue rend la cartouche non commandable.
     *
     * Pour tout un parc, preloadResolutions() calcule les mêmes résultats en quatre requêtes ;
     * ils sont ensuite lus ici, sans requête.
     *
     * @return array ['cartridgeitems_id' => int (0 si non résolue),
     *                'error'             => ?string (REF_*, null si résolue),
     *                'message'           => string (motif lisible, vide si résolue)]
     */
    public static function resolveCartridge(int $printers_id, string $property): array {
        global $DB;

        $key = $printers_id . '|' . $property;
        if (isset(self::$resolved[$key])) {
            return self::$resolved[$key];
        }

        $printer = $DB->request([
            'SELECT'    => ['p.printermodels_id', 'p.entities_id', 'pm.name AS model_name'],
            'FROM'      => 'glpi_printers AS p',
            'LEFT JOIN' => [
                'glpi_printermodels AS pm' => ['ON' => ['p' => 'printermodels_id', 'pm' => 'id']],
            ],
            'WHERE'     => ['p.id' => $printers_id],
            'LIMIT'     => 1,
        ])->current();

        return self::$resolved[$key] = self::decide(
            is_array($printer) ? $printer : null,
            $property,
            static fn(int $model_id): array => self::compatibleCartridges(
                $model_id,
                ['glpi_plugin_printgestion_cartridge_snmp AS pcs' => ['ON' => ['ci' => 'id', 'pcs' => 'cartridgeitems_id']]],
                ['pcs.snmp_property' => $property]
            ),
            static fn(int $model_id, int $type_id): array => self::compatibleCartridges($model_id, [], ['ci.cartridgeitemtypes_id' => $type_id])
        );
    }

    /**
     * Résout d'un coup les cartouches de nombreux couples (imprimante, propriété) — un parc entier : quatre requêtes
     * au lieu de quatre par couple. Mêmes résultats que resolveCartridge() (même décision, decide()), gardés pour la
     * requête : les appels suivants à resolveCartridge(), getCartridgeLabelForProperty() ne lisent plus la base.
     *
     * @param array $pairs [[printers_id, property], ...]
     */
    public static function preloadResolutions(array $pairs): void {
        global $DB;

        $todo = [];
        foreach ($pairs as [$printers_id, $property]) {
            $key = (int) $printers_id . '|' . (string) $property;
            if (!isset(self::$resolved[$key])) {
                $todo[$key] = [(int) $printers_id, (string) $property];
            }
        }
        if (empty($todo)) {
            return;
        }

        // 1. Imprimantes : modèle, entité, nom du modèle.
        $printers = [];
        foreach (array_chunk(array_values(array_unique(array_filter(array_column($todo, 0)))), 1000) as $ids) {
            foreach ($DB->request([
                'SELECT'    => ['p.id', 'p.printermodels_id', 'p.entities_id', 'pm.name AS model_name'],
                'FROM'      => 'glpi_printers AS p',
                'LEFT JOIN' => ['glpi_printermodels AS pm' => ['ON' => ['p' => 'printermodels_id', 'pm' => 'id']]],
                'WHERE'     => ['p.id' => $ids],
            ]) as $row) {
                $printers[(int) $row['id']] = $row;
            }
        }
        $models     = array_values(array_unique(array_filter(array_map(static fn(array $p) => (int) $p['printermodels_id'], $printers))));
        $properties = array_values(array_unique(array_filter(array_column($todo, 1), static fn(string $p) => $p !== '')));

        // 2. Liaisons directes cartouche ↔ propriété, compatibles avec ces modèles (tri par nom, comme compatibleCartridges()).
        $direct = [];
        // 3. Cartouches des types du mapping SNMP, compatibles avec ces modèles.
        $by_type = [];
        if (!empty($models) && !empty($properties)) {
            foreach ($DB->request([
                'SELECT'     => ['ci.id', 'ci.name', 'ci.entities_id', 'pcs.snmp_property', 'cpm.printermodels_id'],
                'FROM'       => 'glpi_cartridgeitems AS ci',
                'INNER JOIN' => [
                    'glpi_plugin_printgestion_cartridge_snmp AS pcs'  => ['ON' => ['ci' => 'id', 'pcs' => 'cartridgeitems_id']],
                    'glpi_cartridgeitems_printermodels AS cpm' => ['ON' => ['ci' => 'id', 'cpm' => 'cartridgeitems_id']],
                ],
                'WHERE'      => ['ci.is_deleted' => 0, 'cpm.printermodels_id' => $models, 'pcs.snmp_property' => $properties],
                'ORDER'      => ['ci.name'],
            ]) as $row) {
                $direct[(int) $row['printermodels_id'] . '|' . mb_strtolower((string) $row['snmp_property'])][(int) $row['id']]
                    = ['id' => $row['id'], 'name' => $row['name'], 'entities_id' => $row['entities_id']];
                self::$item_names[(int) $row['id']] = (string) $row['name'];
            }
            $types = [];
            foreach ($properties as $property) {
                $type_id = (int) (self::mappingFor($property)['cartridgeitemtypes_id'] ?? 0);
                if ($type_id > 0) {
                    $types[$type_id] = $type_id;
                }
            }
            if (!empty($types)) {
                foreach ($DB->request([
                    'SELECT'     => ['ci.id', 'ci.name', 'ci.entities_id', 'ci.cartridgeitemtypes_id', 'cpm.printermodels_id'],
                    'FROM'       => 'glpi_cartridgeitems AS ci',
                    'INNER JOIN' => ['glpi_cartridgeitems_printermodels AS cpm' => ['ON' => ['ci' => 'id', 'cpm' => 'cartridgeitems_id']]],
                    'WHERE'      => ['ci.is_deleted' => 0, 'cpm.printermodels_id' => $models, 'ci.cartridgeitemtypes_id' => array_values($types)],
                    'ORDER'      => ['ci.name'],
                ]) as $row) {
                    $by_type[(int) $row['printermodels_id'] . '|' . (int) $row['cartridgeitemtypes_id']][(int) $row['id']]
                        = ['id' => $row['id'], 'name' => $row['name'], 'entities_id' => $row['entities_id']];
                    self::$item_names[(int) $row['id']] = (string) $row['name'];
                }
                foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_cartridgeitemtypes', 'WHERE' => ['id' => array_values($types)]]) as $row) {
                    self::$type_names[(int) $row['id']] = (string) $row['name'];
                }
            }
        }

        // 4. Même décision que resolveCartridge(), sur les données chargées.
        foreach ($todo as $key => [$printers_id, $property]) {
            self::$resolved[$key] = self::decide(
                $printers[$printers_id] ?? null,
                $property,
                static fn(int $model_id): array => $direct[$model_id . '|' . mb_strtolower($property)] ?? [],
                static fn(int $model_id, int $type_id): array => $by_type[$model_id . '|' . $type_id] ?? []
            );
        }
    }

    /**
     * Décision de résolution (commune à resolveCartridge() et preloadResolutions()) : modèle obligatoire, liaison
     * directe, sinon type du mapping ; plusieurs candidates : celle de l'entité de l'imprimante si elle est seule.
     *
     * @param ?array   $printer  printermodels_id, entities_id, model_name ; null si l'imprimante n'existe pas
     * @param callable $direct   fn(int $model_id): array  candidates liées à la propriété (id => id, name, entities_id)
     * @param callable $by_type  fn(int $model_id, int $type_id): array  candidates du type
     */
    private static function decide(?array $printer, string $property, callable $direct, callable $by_type): array {
        if ($printer === null || $property === '') {
            return self::refResult(
                0,
                self::REF_NO_PRINTER,
                __('Imprimante ou propriété SNMP introuvable.', 'printgestion')
            );
        }

        $model_id    = (int) $printer['printermodels_id'];
        $entities_id = (int) $printer['entities_id'];
        if ($model_id <= 0) {
            return self::refResult(
                0,
                self::REF_NO_MODEL,
                __('Modèle d\'imprimante non renseigné sur la fiche : la cartouche ne peut pas être déterminée.', 'printgestion')
            );
        }

        // 1. Liaison directe, restreinte au modèle.
        $candidates = $direct($model_id);

        // 2. Type de cartouche du mapping SNMP, restreint au modèle.
        if (empty($candidates)) {
            $type_id = (int) (self::mappingFor($property)['cartridgeitemtypes_id'] ?? 0);
            if ($type_id > 0) {
                $candidates = $by_type($model_id, $type_id);
            }
        }

        $model_name = (string) ($printer['model_name'] ?? '');
        if (empty($candidates)) {
            return self::refResult(
                0,
                self::REF_NOT_FOUND,
                sprintf(
                    __('Aucune cartouche liée à la propriété « %1$s » et déclarée compatible avec le modèle « %2$s » (onglet Print Gestion de la cartouche, ou type du mapping SNMP).', 'printgestion'),
                    $property,
                    $model_name
                )
            );
        }

        if (count($candidates) > 1) {
            $same_entity = array_filter(
                $candidates,
                static fn(array $c) => (int) $c['entities_id'] === $entities_id
            );
            if (count($same_entity) !== 1) {
                return self::refResult(
                    0,
                    self::REF_AMBIGUOUS,
                    sprintf(
                        __('Plusieurs cartouches possibles pour la propriété « %1$s » et le modèle « %2$s » (%3$s) : ne liez qu\'une seule cartouche à cette propriété pour ce modèle.', 'printgestion'),
                        $property,
                        $model_name,
                        implode(', ', array_column($candidates, 'name'))
                    )
                );
            }
            $candidates = $same_entity;
        }

        return self::refResult((int) array_key_first($candidates), null, '');
    }

    /**
     * ID de la cartouche résolue (résolution stricte, voir resolveCartridge()),
     * 0 si aucune référence n'est déterminée.
     */
    public static function resolveCartridgeItemForSnmp(int $printers_id, string $property): int {
        return (int) self::resolveCartridge($printers_id, $property)['cartridgeitems_id'];
    }

    /**
     * Cartouches non supprimées déclarées compatibles avec un modèle d'imprimante,
     * filtrées par les jointures et conditions données. Clé = id.
     */
    private static function compatibleCartridges(int $printermodels_id, array $join, array $where): array {
        global $DB;

        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['ci.id', 'ci.name', 'ci.entities_id'],
            'FROM'       => 'glpi_cartridgeitems AS ci',
            'INNER JOIN' => $join + [
                'glpi_cartridgeitems_printermodels AS cpm' => ['ON' => ['ci' => 'id', 'cpm' => 'cartridgeitems_id']],
            ],
            'WHERE'      => $where + [
                'ci.is_deleted'        => 0,
                'cpm.printermodels_id' => $printermodels_id,
            ],
            'ORDER'      => ['ci.name'],
        ]) as $row) {
            $out[(int) $row['id']] = $row;
            self::$item_names[(int) $row['id']] = (string) $row['name'];
        }
        return $out;
    }

    private static function refResult(int $cartridgeitems_id, ?string $error, string $message): array {
        return [
            'cartridgeitems_id' => $cartridgeitems_id,
            'error'             => $error,
            'message'           => $message,
        ];
    }

    /**
     * Retourne un libellé lisible pour la cartouche associée à une propriété SNMP.
     *
     * Cascade :
     *   1. Nom du cartridgeitem GLPI résolu via resolveCartridgeItemForSnmp (binding direct OU type)
     *   2. Nom du type GLPI (cartridgeitemtypes_id) si défini dans le mapping SNMP
     *   3. La propriété SNMP elle-même (ex. : tonerblack)
     *
     * Noms lus une fois par requête (déjà connus après preloadResolutions()). Utilisé pour l'affichage dashboard et
     * pour la balise ##printgestion.cartridge## dans les emails.
     */
    public static function getCartridgeLabelForProperty(int $printers_id, string $property): string {
        global $DB;

        // 1. Essai via le résolveur intelligent → nom du cartridgeitem
        $cartridgeitems_id = self::resolveCartridgeItemForSnmp($printers_id, $property);
        if ($cartridgeitems_id > 0) {
            if (!array_key_exists($cartridgeitems_id, self::$item_names)) {
                $row = $DB->request([
                    'SELECT' => ['name'],
                    'FROM'   => 'glpi_cartridgeitems',
                    'WHERE'  => ['id' => $cartridgeitems_id],
                    'LIMIT'  => 1,
                ])->current();
                self::$item_names[$cartridgeitems_id] = is_array($row) ? (string) $row['name'] : '';
            }
            if (self::$item_names[$cartridgeitems_id] !== '') {
                return self::$item_names[$cartridgeitems_id];
            }
        }

        // 2. Fallback : nom du type GLPI si défini
        $type_id = (int) (self::mappingFor($property)['cartridgeitemtypes_id'] ?? 0);
        if ($type_id > 0) {
            if (!array_key_exists($type_id, self::$type_names)) {
                $row = $DB->request([
                    'SELECT' => ['name'],
                    'FROM'   => 'glpi_cartridgeitemtypes',
                    'WHERE'  => ['id' => $type_id],
                    'LIMIT'  => 1,
                ])->current();
                self::$type_names[$type_id] = is_array($row) ? (string) $row['name'] : '';
            }
            if (self::$type_names[$type_id] !== '') {
                return self::$type_names[$type_id];
            }
        }

        // 3. Dernier fallback : la propriété SNMP brute
        return $property;
    }

    /**
     * Ligne du mapping SNMP d'une propriété (cartridgeitemtypes_id, toner_color), ou null. La table, globale et de
     * quelques lignes, est lue une fois par requête ; comparaison sans casse, comme la base.
     */
    private static function mappingFor(string $property): ?array {
        global $DB;

        if (self::$mappings === null) {
            self::$mappings = [];
            foreach ($DB->request([
                'SELECT' => ['snmp_property', 'cartridgeitemtypes_id', 'toner_color'],
                'FROM'   => self::getTable(),
                'ORDER'  => ['id'],
            ]) as $row) {
                self::$mappings[mb_strtolower((string) $row['snmp_property'])] ??= [
                    'cartridgeitemtypes_id' => $row['cartridgeitemtypes_id'],
                    'toner_color'           => $row['toner_color'],
                ];
            }
        }
        return $property === '' ? null : (self::$mappings[mb_strtolower($property)] ?? null);
    }

    /**
     * Résout une propriété SNMP (globale, indépendante du constructeur).
     * Retourne ['cartridgeitemtypes_id' => int, 'toner_color' => string] ou null.
     */
    public static function resolveForPrinter(int $printers_id, string $property): ?array {
        return self::mappingFor($property);
    }

    // Table créée et pré-remplie (seedDefaults) par le schéma versionné
    // (PluginPrintgestionSchema, étape 1.0.0).

    static function uninstall(Migration $migration) {
        return true;
    }
}
