<?php
/**
 * PluginPrintgestionProbefilter — les découvertes réseau des sondes n'importent que les imprimantes (1.0.2).
 *
 * Une sonde balaie des adresses, parfois tout le réseau de son PC (254 adresses) : ce qui y répond peut entrer dans le
 * parc par les règles d'import de GLPI — PC sans agent, téléphones, box, switches. Print Gestion ne suit que les
 * imprimantes : le reste n'a rien à faire dans le parc à cause d'une sonde. Les règles d'origine de GLPI refusent déjà
 * un ordinateur ou un téléphone découvert sans nom ; si une règle les laisse passer, GLPI y rattache l'agent qui les a
 * trouvés (MainAsset::rulepassed) et retire l'agent que cet ordinateur avait déjà : la sonde perdrait son PC.
 *
 * Une règle d'import de GLPI, gérée par le plugin, en tête des « Règles d'import et de liaison des équipements » :
 * découverte réseau envoyée par une sonde, type autre qu'Imprimante → import refusé. Ne sont jamais concernés :
 *  - un agent installé autrement (ce n'est pas une sonde) ;
 *  - l'inventaire du PC sonde lui-même, avec ses écrans et périphériques (ce n'est pas une découverte) ;
 *  - le relevé SNMP des équipements déjà dans GLPI (inventaire réseau, pas découverte) : un switch créé par une sonde
 *    avant la 1.0.2 reste tel quel et continue d'être relevé comme avant.
 *
 * Qui est une sonde : un critère ajouté par le plugin aux règles d'import, calculé à chaque import d'après l'agent qui
 * envoie (son Device_id), pour l'équipement principal de l'envoi seulement : un agent que Print Gestion utilise — cité
 * par un raccordement, ou acteur d'une tâche de collecte créée par Print Gestion (« Print Gestion · … », qui reste
 * quand un raccordement est supprimé) : PluginPrintgestionProbe::isUsedByPrintgestion. Un agent installé autrement
 * n'est ni l'un ni l'autre, même avec les modules réseau. Ne dépend ni du type du PC (une sonde posée sur un poste qui
 * garde son statut est filtrée aussi), ni du type que GLPI écrit sur la fiche de l'agent quand une découverte rapporte
 * un téléphone (Agent::handleAgent).
 *
 * Sûr par défaut : plugin désactivé, module « Collecte SNMP / Déploiement Agent » coupé ou interrupteur coupé, le
 * plugin n'entre pas dans l'import des équipements (setup.php) et la règle, désactivée, ne refuse rien. Rien n'est
 * jamais supprimé du parc : ce qui a été créé avant reste.
 *
 * Les refus sont inscrits par GLPI (Administration → Inventaire → Équipements refusés) et par GLPI Inventory dans le
 * journal de la tâche (« ==importdenied== », avec l'adresse et le type) : le raccordement s'en sert pour son
 * diagnostic. Une sonde qui balaie chaque jour le même réseau refuse chaque jour les mêmes équipements : la tâche
 * automatique des raccordements ne garde que le dernier refus de chacun (cleanRefused). Les refus anciens partent par
 * la purge native de GLPI (Configuration → Générale → Journaux, « Équipements refusés » : un mois par défaut).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionProbefilter {

    /** Interrupteur, rangé dans le contexte de configuration du plugin (aucune colonne) ; absent = allumé. */
    const SETTING = 'probe_filter';

    /** Critère ajouté aux règles d'import : l'équipement vient d'une découverte réseau d'une sonde. */
    const CRITERION = '_printgestion_probe_discovery';

    /** Identifiant stable de la règle (colonne uuid de glpi_rules). */
    const UUID = 'printgestion_probe_filter';

    /** Refus répétés retirés au plus par passage de la tâche automatique (purge par la classe, fichier compris). */
    const CLEAN_BATCH = 500;

    private static ?bool $active = null;

    /** Sonde ou pas, par Device_id, pour la requête en cours. */
    private static array $probes = [];

    private static ?ReflectionProperty $discovery_property = null;

    // ── Interrupteur ────────────────────────────────────────────────────────────

    public static function isSettingOn(): bool {
        $value = Config::getConfigurationValue(PluginPrintgestionSchema::CONFIG_CONTEXT, self::SETTING);
        return $value === null || $value === '' || (int) $value === 1;
    }

    public static function setSetting(bool $on): void {
        Config::setConfigurationValues(PluginPrintgestionSchema::CONFIG_CONTEXT, [self::SETTING => $on ? '1' : '0']);
        self::$active = null;
    }

    /** Filtre en service : module des sondes allumé ET interrupteur allumé. */
    public static function isActive(): bool {
        if (self::$active === null) {
            try {
                self::$active = PluginPrintgestionConfig::isFeatureEnabled('deploiement') && self::isSettingOn();
            } catch (Throwable $e) {
                self::$active = false;
            }
        }
        return self::$active;
    }

    /**
     * GLPI sait si l'envoi en cours est une découverte réseau (MainAsset::$is_discovery) sans le montrer : lu par
     * réflexion. Faux si une version de GLPI renomme cette propriété : le filtre ne refuse alors plus rien, et l'écran
     * et la santé de la configuration le disent.
     */
    public static function isSupported(): bool {
        return property_exists(\Glpi\Inventory\MainAsset\MainAsset::class, 'is_discovery');
    }

    // ── Critère des règles d'import (hooks du plugin) ───────────────────────────

    /** Hook getRuleCriteria : le critère, pour les règles d'import d'équipements seulement. */
    public static function getRuleCriteria(array $params): array {
        if ((string) ($params['rule_itemtype'] ?? '') !== RuleImportAsset::class) {
            return [];
        }
        return [
            self::CRITERION => [
                'name'            => __('Découverte réseau par une sonde Print Gestion', 'printgestion'),
                'type'            => 'yesno',
                'allow_condition' => [Rule::PATTERN_IS],
            ],
        ];
    }

    /**
     * Hook ruleCollectionPrepareInputDataForProcess : valeur du critère pour l'équipement à importer. Pour
     * l'équipement principal d'un envoi seulement (les écrans, périphériques ou ports d'un équipement passent aussi
     * par ces règles : jamais concernés). Ne lève jamais d'exception : GLPI refuserait l'inventaire.
     */
    public static function prepareRuleInput(array $params): array {
        // Chaînes, comme le motif de la règle (« 1 ») : la comparaison de GLPI n'a rien à convertir.
        $none = [self::CRITERION => '0'];
        try {
            if ((string) ($params['rule_itemtype'] ?? '') !== RuleImportAsset::class || !self::isActive()) {
                return $none;
            }
            $input = $params['values']['input'] ?? [];
            $class = $params['values']['params']['class'] ?? null;
            if (!is_array($input) || !($class instanceof \Glpi\Inventory\MainAsset\MainAsset) || !self::isDiscovery($class)) {
                return $none;
            }
            $deviceid = (string) ($input['deviceid'] ?? '');
            if ($deviceid === '' || !self::isProbe($deviceid)) {
                return $none;
            }
            return [self::CRITERION => '1'];
        } catch (Throwable $e) {
            return $none;
        }
    }

    /** Agent utilisé par Print Gestion (PluginPrintgestionProbe::isUsedByPrintgestion), par Device_id. */
    private static function isProbe(string $deviceid): bool {
        global $DB;

        if (!array_key_exists($deviceid, self::$probes)) {
            $is = false;
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Agent::getTable(), 'WHERE' => ['deviceid' => $deviceid], 'LIMIT' => 1]) as $agent) {
                $is = PluginPrintgestionProbe::isUsedByPrintgestion((int) $agent['id']);
            }
            self::$probes[$deviceid] = $is;
        }
        return self::$probes[$deviceid];
    }

    private static function isDiscovery(object $main): bool {
        try {
            if (self::$discovery_property === null) {
                self::$discovery_property = new ReflectionProperty(\Glpi\Inventory\MainAsset\MainAsset::class, 'is_discovery');
            }
            return self::$discovery_property->getValue($main) === true;
        } catch (Throwable $e) {
            return false;
        }
    }

    // ── La règle ────────────────────────────────────────────────────────────────

    /** Contenu attendu : nom et critères [critère, condition, motif]. */
    private static function definition(): array {
        return [
            'name'     => 'Print Gestion — sondes : seulement les imprimantes',
            'criteria' => [
                [self::CRITERION, Rule::PATTERN_IS, '1'],
                ['itemtype', Rule::PATTERN_IS_NOT, Printer::class],
            ],
        ];
    }

    private static function comment(): string {
        return 'Règle gérée par Print Gestion (Configuration → Print Gestion → Collecte, « Sondes : n\'importer que les '
            . 'imprimantes »). Ce qu\'une sonde Print Gestion trouve en découverte réseau n\'est importé que si c\'est une '
            . 'imprimante. Pas concernés : les agents installés autrement, l\'inventaire du PC sonde lui-même et le relevé '
            . 'des équipements déjà dans GLPI.';
    }

    /** Ligne glpi_rules de la règle, ou null. */
    private static function findRule(): ?array {
        global $DB;

        foreach ($DB->request([
            'FROM'  => Rule::getTable(),
            'WHERE' => ['sub_type' => RuleImportAsset::class, 'uuid' => self::UUID],
            'LIMIT' => 1,
        ]) as $row) {
            return $row;
        }
        return null;
    }

    /** Identifiant de la règle, 0 si elle n'existe pas. */
    public static function getRuleId(): int {
        $row = self::findRule();
        return $row === null ? 0 : (int) $row['id'];
    }

    /** Critères et action de la règle : exactement ceux attendus ? */
    private static function hasExpectedContent(int $rules_id): bool {
        global $DB;

        $have = [];
        foreach ($DB->request(['FROM' => RuleCriteria::getTable(), 'WHERE' => ['rules_id' => $rules_id]]) as $row) {
            $have[] = $row['criteria'] . '|' . (int) $row['condition'] . '|' . $row['pattern'];
        }
        $want = array_map(static fn(array $c): string => $c[0] . '|' . (int) $c[1] . '|' . $c[2], self::definition()['criteria']);
        sort($have);
        sort($want);
        if ($have !== $want) {
            return false;
        }
        $actions = [];
        foreach ($DB->request(['FROM' => RuleAction::getTable(), 'WHERE' => ['rules_id' => $rules_id]]) as $row) {
            $actions[] = $row['action_type'] . '|' . $row['field'] . '|' . $row['value'];
        }
        return $actions === ['assign|_ignore_import|1'];
    }

    /** Critères et action réécrits à l'identique de la définition. */
    private static function writeContent(int $rules_id): void {
        global $DB;

        $DB->delete(RuleCriteria::getTable(), ['rules_id' => $rules_id]);
        $DB->delete(RuleAction::getTable(), ['rules_id' => $rules_id]);
        $criteria = new RuleCriteria();
        foreach (self::definition()['criteria'] as [$name, $condition, $pattern]) {
            $criteria->add(['rules_id' => $rules_id, 'criteria' => $name, 'condition' => $condition, 'pattern' => $pattern]);
        }
        (new RuleAction())->add(['rules_id' => $rules_id, 'action_type' => 'assign', 'field' => '_ignore_import', 'value' => 1]);
    }

    /** La règle est-elle avant toutes les autres règles d'import ? */
    private static function isFirst(int $rules_id): bool {
        global $DB;

        $ours   = $DB->request(['SELECT' => ['ranking'], 'FROM' => Rule::getTable(), 'WHERE' => ['id' => $rules_id]])->current();
        $others = $DB->request([
            'SELECT' => ['MIN' => 'ranking AS m'],
            'FROM'   => Rule::getTable(),
            'WHERE'  => ['sub_type' => RuleImportAsset::class, 'NOT' => ['id' => $rules_id]],
        ])->current();
        return ($others['m'] ?? null) === null || (int) ($ours['ranking'] ?? 0) < (int) $others['m'];
    }

    /**
     * Pose la règle (idempotent).
     *
     * @param bool      $full   aussi son contenu, son état (allumée selon le filtre) et sa place en tête. Sinon,
     *                          seulement si elle manque (tâche automatique : une règle coupée ou déplacée à la main
     *                          dans GLPI le reste ; l'écran du plugin le signale).
     * @param bool|null $active état voulu ; null : celui du filtre (isActive)
     * @return array ['created' => int, 'changed' => int]
     */
    public static function ensureRules(bool $full = true, ?bool $active = null): array {
        $active     = $active ?? self::isActive();
        $done       = ['created' => 0, 'changed' => 0];
        $definition = self::definition();
        $row        = self::findRule();
        if ($row === null) {
            $rules_id = (int) (new RuleImportAsset())->add([
                'sub_type'     => RuleImportAsset::class,
                'entities_id'  => 0,
                'is_recursive' => 1,
                'match'        => Rule::AND_MATCHING,
                'condition'    => 0,
                'is_active'    => $active ? 1 : 0,
                'name'         => $definition['name'],
                'comment'      => self::comment(),
                'uuid'         => self::UUID,
            ]);
            if ($rules_id <= 0) {
                PluginPrintgestionLogger::error('sonde', sprintf('Règle d\'import « %s » non créée.', $definition['name']));
                return $done;
            }
            self::writeContent($rules_id);
            $done['created']++;
        } else {
            $rules_id = (int) $row['id'];
            if (!$full) {
                return $done;
            }
            $input = [];
            if ((int) $row['is_active'] !== ($active ? 1 : 0)) {
                $input['is_active'] = $active ? 1 : 0;
            }
            if ((string) $row['name'] !== $definition['name'] || (string) $row['match'] !== Rule::AND_MATCHING
                || (int) $row['entities_id'] !== 0 || (int) $row['is_recursive'] !== 1) {
                $input += ['name' => $definition['name'], 'match' => Rule::AND_MATCHING, 'entities_id' => 0, 'is_recursive' => 1];
            }
            if ($input !== []) {
                (new RuleImportAsset())->update(['id' => $rules_id] + $input);
                $done['changed']++;
            }
            if (!self::hasExpectedContent($rules_id)) {
                self::writeContent($rules_id);
                $done['changed']++;
            }
        }
        if (!self::isFirst($rules_id)) {
            (new RuleImportAssetCollection())->moveRule($rules_id, 0, RuleCollection::MOVE_BEFORE);
            $done['changed']++;
        }
        return $done;
    }

    /**
     * État de la règle, pour l'écran et la santé de la configuration.
     *
     * @return array ['setting' => bool, 'active' => bool, 'supported' => bool, 'missing' => bool,
     *                'inactive' => bool, 'altered' => bool, 'first' => bool, 'ok' => bool]
     */
    public static function getStatus(): array {
        $status = ['setting' => self::isSettingOn(), 'active' => self::isActive(), 'supported' => self::isSupported(),
            'missing' => false, 'inactive' => false, 'altered' => false, 'first' => true, 'ok' => true];
        $row = self::findRule();
        if ($row === null) {
            $status['missing'] = true;
        } else {
            $status['inactive'] = (int) $row['is_active'] !== 1;
            $status['altered']  = !self::hasExpectedContent((int) $row['id']);
            $status['first']    = self::isFirst((int) $row['id']);
        }
        // Filtre voulu : la règle présente, intacte, allumée, en tête, sur une version de GLPI prise en charge. Filtre
        // coupé : rien à exiger.
        $status['ok'] = !$status['active']
            || ($status['supported'] && !$status['missing'] && !$status['inactive'] && !$status['altered'] && $status['first']);
        return $status;
    }

    /** Le constat en une phrase, et ce qu'il faut faire. */
    public static function describeStatus(array $status): string {
        if (!$status['setting']) {
            return __('Coupé : les découvertes des sondes importent tout ce que les règles de GLPI acceptent.', 'printgestion');
        }
        if (!$status['active']) {
            return __('Sans effet : le module « Collecte SNMP / Déploiement Agent » est coupé.', 'printgestion');
        }
        if (!$status['supported']) {
            return __('Sans effet sur cette version de GLPI : une découverte réseau n\'y est plus reconnaissable. Les sondes importent tout ce que les règles de GLPI acceptent.', 'printgestion');
        }
        if ($status['ok']) {
            return __('En service : la règle de Print Gestion est en tête des règles d\'import de GLPI.', 'printgestion');
        }
        $parts = [];
        if ($status['missing']) {
            $parts[] = __('règle absente', 'printgestion');
        }
        if ($status['inactive']) {
            $parts[] = __('règle désactivée dans GLPI', 'printgestion');
        }
        if ($status['altered']) {
            $parts[] = __('règle modifiée dans GLPI', 'printgestion');
        }
        if (!$status['first']) {
            $parts[] = __('règle plus en tête de liste', 'printgestion');
        }
        return sprintf(__('À remettre en état (%s) : une sonde peut encore importer autre chose que des imprimantes.', 'printgestion'), implode(', ', $parts));
    }

    /** Bouton « Remettre la règle en état » utile : filtre voulu, version prise en charge, règle pas en ordre. */
    public static function canRepair(array $status): bool {
        return $status['active'] && $status['supported'] && !$status['ok'];
    }

    // ── Ménage, installation, désinstallation ───────────────────────────────────

    /**
     * Refus répétés de la règle du plugin : pour chaque équipement reconnaissable — même type, nom, adresses IP et MAC,
     * entité, avec au moins une adresse —, seul le dernier refus est gardé ; les précédents sont purgés comme GLPI le
     * fait (RefusedEquipment, fichier d'inventaire compris). Jamais un refus d'une autre règle ; jamais un refus sans
     * adresse (GLPI n'en garde rien qui dise que c'est le même équipement : un PC ou un téléphone découvert).
     *
     * @return int refus retirés
     */
    public static function cleanRefused(): int {
        global $DB;

        $rules_id = self::getRuleId();
        if ($rules_id <= 0 || !$DB->tableExists(RefusedEquipment::getTable())) {
            return 0;
        }
        $table = RefusedEquipment::getTable();
        $ids   = [];
        foreach ($DB->request([
            'SELECT'  => ['itemtype', 'name', 'ip', 'mac', 'entities_id', 'MAX' => 'id AS keep', 'COUNT' => 'id AS n'],
            'FROM'    => $table,
            'WHERE'   => ['rules_id' => $rules_id, 'OR' => [['NOT' => ['ip' => '']], ['NOT' => ['mac' => '']]]],
            'GROUPBY' => ['itemtype', 'name', 'ip', 'mac', 'entities_id'],
        ]) as $group) {
            if ((int) $group['n'] < 2) {
                continue;
            }
            foreach ($DB->request([
                'SELECT' => ['id'],
                'FROM'   => $table,
                'WHERE'  => [
                    'rules_id'    => $rules_id,
                    'itemtype'    => $group['itemtype'],
                    'name'        => $group['name'],
                    'ip'          => $group['ip'],
                    'mac'         => $group['mac'],
                    'entities_id' => $group['entities_id'],
                    'id'          => ['<', (int) $group['keep']],
                ],
            ]) as $row) {
                $ids[] = (int) $row['id'];
                if (count($ids) >= self::CLEAN_BATCH) {
                    break 2;
                }
            }
        }
        $removed = 0;
        $refused = new RefusedEquipment();
        foreach ($ids as $id) {
            if ($refused->delete(['id' => $id], true)) {
                $removed++;
            }
        }
        return $removed;
    }

    /** Tâche automatique des raccordements : règle reposée si elle manque, refus répétés retirés. */
    public static function maintain(): array {
        $done            = self::ensureRules(false);
        $done['cleaned'] = self::cleanRefused();
        return $done;
    }

    /** Installation et mise à jour : règle posée, à jour, en tête, allumée selon le filtre. Jamais bloquant. */
    public static function install(): void {
        try {
            self::$active = null;
            self::ensureRules(true);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('sonde', 'Règle d\'import des sondes non posée : la prochaine tâche automatique la reposera.', $e);
        }
    }

    /** Désinstallation : la règle et ses refus partent avec le plugin. */
    public static function uninstall($migration = null): void {
        global $DB;

        try {
            $rules_id = self::getRuleId();
            if ($rules_id <= 0) {
                return;
            }
            // Refus de la règle purgés comme GLPI le fait (fichier d'inventaire compris), puis la règle.
            if ($DB->tableExists(RefusedEquipment::getTable())) {
                $refused = new RefusedEquipment();
                foreach ($DB->request(['SELECT' => ['id'], 'FROM' => RefusedEquipment::getTable(), 'WHERE' => ['rules_id' => $rules_id]]) as $row) {
                    $refused->delete(['id' => (int) $row['id']], true);
                }
            }
            (new RuleImportAsset())->delete(['id' => $rules_id], true);
        } catch (Throwable $e) {
            // Désinstallation jamais bloquée : la règle restante se supprime à la main (Administration → Règles).
        }
    }
}
