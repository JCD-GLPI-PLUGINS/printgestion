<?php
/**
 * PluginPrintgestionPrinterexclusion — « Ne plus remonter » une imprimante (1.0.3).
 *
 * Supprimer une imprimante ne suffit pas : la sonde la retrouve au passage suivant. À la corbeille, GLPI la reconnaît
 * à son numéro de série et continue de la mettre à jour ; purgée, elle revient comme neuve à la découverte suivante.
 * Et on ne peut pas la retirer de la liste de la sonde : la collecte vise des plages d'adresses, pas des imprimantes.
 *
 * Le geste pose une règle d'import native de GLPI, gérée par le plugin, en tête des « Règles d'import et de liaison
 * des équipements » : imprimante de ce numéro de série (ou, sans numéro, de cette adresse MAC) → import refusé. C'est
 * GLPI qui refuse : ni cette sonde, ni une autre, ni un inventaire déposé à la main ne la font revenir. Les refus
 * restent visibles dans Administration → Inventaire → Équipements refusés (les répétitions sont élaguées par la tâche
 * des raccordements). L'imprimante passe à la corbeille : son historique reste, elle n'est plus relevée, n'alerte plus
 * et ne compte plus dans la couverture des sondes.
 *
 * « Remonter à nouveau » (liste des imprimantes exclues) retire la règle et sort l'imprimante de la corbeille ; la
 * restaurer depuis la corbeille de GLPI fait de même (crochet item_restore). Quand une autre fiche hors corbeille porte
 * son numéro de série, la sortir de la corbeille ferait un doublon : « Remonter à nouveau » retire alors la règle seule
 * (elle bloquait aussi l'autre fiche) et la laisse à la corbeille, et la restauration native est refusée (crochet
 * pre_item_restore). La purger garde la règle : c'est bien qu'elle ne revienne pas.
 *
 * Droits : Collecte SNMP / Déploiement en modification, et le droit natif de mettre cette imprimante à la corbeille.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterexclusion extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_deploiement';

    const TABLE = 'glpi_plugin_printgestion_printerexclusions';

    /** Identifiant stable des règles (colonne uuid de glpi_rules) : préfixe + numéro de l'imprimante. */
    const UUID_PREFIX = 'printgestion_exclusion_';

    /** Refus répétés retirés au plus par passage de la tâche automatique. */
    const CLEAN_BATCH = 500;

    static function getTypeName($nb = 0) {
        return _n('Imprimante exclue', 'Imprimantes exclues', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return self::TABLE;
        }
        return parent::getTable($classname);
    }

    private static function now(): string {
        return date('Y-m-d H:i:s');
    }

    public static function getPageURL(?int $printers_id = null): string {
        return PLUGIN_PRINTGESTION_WEBDIR . '/front/exclusion.php' . ($printers_id !== null ? '?printers_id=' . $printers_id : '');
    }

    // ── Ce que la règle reconnaîtra ────────────────────────────────────────────

    /** Adresse MAC tenue pour vide : ni une vraie carte, ni utilisable par une règle. */
    private static function isUsableMac(string $mac): bool {
        $mac = strtolower(trim($mac));
        return preg_match('/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/', $mac) === 1 && $mac !== '00:00:00:00:00:00' && $mac !== 'ff:ff:ff:ff:ff:ff';
    }

    /**
     * Numéro de série tenu pour générique : trop court, un seul caractère répété, ou une valeur de remplissage. Une
     * règle sur lui refuserait aussi d'autres imprimantes, chez d'autres clients.
     */
    public static function isGenericSerial(string $serial): bool {
        $value = strtolower(trim($serial));
        if (mb_strlen($value) < 5 || preg_match('/^(.)\1*$/u', $value) === 1) {
            return true;
        }
        return in_array(preg_replace('/[^a-z0-9]/', '', $value), ['unknown', 'inconnu', 'none', 'null', 'na', 'serial', 'serialnumber', 'default',
            'notavailable', 'notset', 'tobefilled', 'tobefilledbyoem', '123456789', '0123456789', '1234567890', 'abcdefgh'], true);
    }

    /**
     * Numéro de série de l'imprimante (s'il n'est pas générique), sinon sa première adresse MAC : ce que l'inventaire
     * envoie, et ce que la règle compare (sans tenir compte des majuscules).
     *
     * @return array ['field' => serial|mac|'', 'value' => string]
     */
    public static function getIdentity(Printer $printer): array {
        global $DB;

        $serial = trim((string) ($printer->fields['serial'] ?? ''));
        if ($serial !== '' && !self::isGenericSerial($serial)) {
            return ['field' => 'serial', 'value' => $serial];
        }
        foreach ($DB->request([
            'SELECT' => ['mac'],
            'FROM'   => NetworkPort::getTable(),
            'WHERE'  => ['itemtype' => Printer::class, 'items_id' => (int) $printer->getID(), 'is_deleted' => 0],
            'ORDER'  => ['id'],
        ]) as $row) {
            if (self::isUsableMac((string) $row['mac'])) {
                return ['field' => 'mac', 'value' => strtolower(trim((string) $row['mac']))];
            }
        }
        return ['field' => '', 'value' => ''];
    }

    /** Ligne d'exclusion d'une imprimante, ou null. */
    public static function findForPrinter(int $printers_id): ?array {
        global $DB;

        if ($printers_id <= 0 || !PluginPrintgestionProbeevent::ensureSchema()) {
            return null;
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['printers_id' => $printers_id], 'LIMIT' => 1])->current();
        return is_array($row) ? $row : null;
    }

    /** Parmi ces imprimantes, celles qui ne remontent plus : printers_id => true, en une requête. */
    public static function getExcludedIds(array $printer_ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids))));
        if ($ids === [] || !PluginPrintgestionProbeevent::ensureSchema()) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['printers_id'], 'FROM' => self::TABLE, 'WHERE' => ['printers_id' => $ids]]) as $row) {
            $out[(int) $row['printers_id']] = true;
        }
        return $out;
    }

    /**
     * Le geste est-il possible pour cette imprimante et cet utilisateur ?
     *
     * @return array ['ok' => bool, 'reason' => string]
     */
    public static function canExclude(Printer $printer): array {
        $no = static fn(string $reason): array => ['ok' => false, 'reason' => $reason];
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !Session::haveRight(self::$rightname, UPDATE)) {
            return $no(__('Réservé au droit « Collecte SNMP / Déploiement Agent » en modification.', 'printgestion'));
        }
        if ((int) $printer->getID() <= 0 || !$printer->can((int) $printer->getID(), DELETE)) {
            return $no(__('Il faut aussi le droit de mettre cette imprimante à la corbeille.', 'printgestion'));
        }
        if (self::findForPrinter((int) $printer->getID()) !== null) {
            return $no(__('Cette imprimante ne remonte déjà plus.', 'printgestion'));
        }
        $identity = self::getIdentity($printer);
        if ($identity['field'] === '') {
            return $no(__('Ni numéro de série utilisable ni adresse MAC : GLPI n\'a rien pour la reconnaître à l\'import, elle ne peut pas être exclue. Retirez son adresse de la plage de la sonde.', 'printgestion'));
        }
        // La règle vaut pour tout GLPI : une autre imprimante qui porte le même identifiant (même série, même MAC), quelle
        // que soit son entité, serait refusée aussi, sans que personne le voie.
        $twin = self::findTwin($printer, $identity);
        if ($twin !== null) {
            return $no(sprintf(
                __('« %1$s » (%2$s) porte le même %3$s : l\'exclure bloquerait aussi celle-ci. Retirez plutôt l\'adresse de cette imprimante de la plage de la sonde.', 'printgestion'),
                (string) $twin['name'],
                Dropdown::getDropdownName('glpi_entities', (int) $twin['entities_id']),
                $identity['field'] === 'serial' ? __('numéro de série', 'printgestion') : __('adresse MAC', 'printgestion')
            ));
        }
        return ['ok' => true, 'reason' => ''];
    }

    /** Une autre imprimante (hors corbeille) qui porte le même identifiant, toutes entités : ['name', 'entities_id'] ou null. */
    private static function findTwin(Printer $printer, array $identity): ?array {
        global $DB;

        $id = (int) $printer->getID();
        if ($identity['field'] === 'serial') {
            $row = $DB->request([
                'SELECT' => ['name', 'entities_id'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['serial' => $identity['value'], 'is_deleted' => 0, 'is_template' => 0, 'NOT' => ['id' => $id]],
                'LIMIT'  => 1,
            ])->current();
        } else {
            $row = $DB->request([
                'SELECT'     => ['p.name', 'p.entities_id'],
                'FROM'       => NetworkPort::getTable() . ' AS np',
                'INNER JOIN' => [Printer::getTable() . ' AS p' => ['ON' => ['np' => 'items_id', 'p' => 'id']]],
                'WHERE'      => ['np.itemtype' => Printer::class, 'np.mac' => $identity['value'], 'np.is_deleted' => 0, 'p.is_deleted' => 0, 'p.is_template' => 0, 'NOT' => ['p.id' => $id]],
                'LIMIT'      => 1,
            ])->current();
        }
        return is_array($row) ? $row : null;
    }

    /**
     * Numéro de série comparé au plus près de la base : majuscules et espaces finaux ignorés. Espaces de tête,
     * tabulations et accents ne sont pas rapprochés : un doublon peut être manqué, jamais inventé.
     */
    public static function serialKey(string $serial): string {
        return mb_strtolower(rtrim($serial));
    }

    /**
     * Imprimantes qui portent ces numéros de série, corbeille comprise : serialKey() => [id => à la corbeille]. Par lots
     * de 500, quelques requêtes pour tout un tableau, jamais une par imprimante.
     */
    public static function getSerialHolders(array $serials): array {
        global $DB;

        $wanted = [];
        foreach ($serials as $serial) {
            $serial = trim((string) $serial);
            if ($serial !== '') {
                $wanted[$serial] = true;
            }
        }
        $rows = [];
        foreach (array_chunk(array_keys($wanted), 500) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'serial', 'is_deleted', 'is_template'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['serial' => $chunk, 'is_template' => 0],
            ]) as $row) {
                $rows[] = $row;
            }
        }
        return self::indexSerialHolders($rows);
    }

    /** Lignes d'imprimantes rangées par numéro de série (serialKey()) ; modèles et numéros vides écartés. */
    public static function indexSerialHolders(iterable $rows): array {
        $holders = [];
        foreach ($rows as $row) {
            if (!empty($row['is_template']) || trim((string) $row['serial']) === '') {
                continue;
            }
            $holders[self::serialKey((string) $row['serial'])][(int) $row['id']] = !empty($row['is_deleted']);
        }
        return $holders;
    }

    /**
     * Fiches en doublon : parmi $serials (id => numéro de série), celles dont le numéro est porté par une AUTRE imprimante
     * hors corbeille. Les restaurer ou les transférer ferait deux fiches actives pour un même appareil. Un numéro vide
     * ou générique (isGenericSerial() : 0000000000, UNKNOWN…) ne fait jamais un doublon : des appareils différents le
     * portent.
     *
     * @param array $holders getSerialHolders()
     * @return array<int, true>
     */
    public static function findActiveTwins(array $serials, array $holders): array {
        $twins = [];
        foreach ($serials as $id => $serial) {
            $serial = trim((string) $serial);
            if ($serial === '' || self::isGenericSerial($serial)) {
                continue;
            }
            foreach ($holders[self::serialKey($serial)] ?? [] as $holder_id => $deleted) {
                if ((int) $holder_id !== (int) $id && !$deleted) {
                    $twins[(int) $id] = true;
                    break;
                }
            }
        }
        return $twins;
    }

    // ── La règle ───────────────────────────────────────────────────────────────

    private static function ruleName(string $name, array $identity): string {
        return mb_substr(sprintf(
            'Print Gestion — ne plus remonter : %1$s (%2$s %3$s)',
            $name !== '' ? $name : '?',
            $identity['field'] === 'serial' ? 'n° de série' : 'MAC',
            $identity['value']
        ), 0, 255);
    }

    private static function ruleComment(): string {
        return 'Règle gérée par Print Gestion (Collecte SNMP / Déploiement Agent → Imprimantes collectées → Imprimantes exclues). '
            . 'Cette imprimante ne doit plus être importée ni mise à jour par l\'inventaire : « Remonter à nouveau » ou la '
            . 'restauration de l\'imprimante retire la règle (restauration refusée si une autre fiche hors corbeille porte '
            . 'le même numéro de série).';
    }

    /** La règle d'une exclusion, posée en tête des règles d'import. @return int identifiant, 0 en cas d'échec */
    private static function createRule(int $printers_id, string $name, array $identity): int {
        global $DB;

        // Une règle restée d'une exclusion précédente de la même imprimante : remplacée.
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Rule::getTable(), 'WHERE' => ['sub_type' => RuleImportAsset::class, 'uuid' => self::UUID_PREFIX . $printers_id]]) as $old) {
            (new RuleImportAsset())->delete(['id' => (int) $old['id']], true);
        }
        $rules_id = (int) (new RuleImportAsset())->add([
            'sub_type'     => RuleImportAsset::class,
            'entities_id'  => 0,
            'is_recursive' => 1,
            'match'        => Rule::AND_MATCHING,
            'condition'    => 0,
            'is_active'    => 1,
            'name'         => self::ruleName($name, $identity),
            'comment'      => self::ruleComment(),
            'uuid'         => self::UUID_PREFIX . $printers_id,
        ]);
        if ($rules_id <= 0) {
            return 0;
        }
        self::writeRuleContent($rules_id, $identity);
        (new RuleImportAssetCollection())->moveRule($rules_id, 0, RuleCollection::MOVE_BEFORE);
        return $rules_id;
    }

    private static function writeRuleContent(int $rules_id, array $identity): void {
        global $DB;

        $DB->delete(RuleCriteria::getTable(), ['rules_id' => $rules_id]);
        $DB->delete(RuleAction::getTable(), ['rules_id' => $rules_id]);
        $criteria = new RuleCriteria();
        $criteria->add(['rules_id' => $rules_id, 'criteria' => $identity['field'], 'condition' => Rule::PATTERN_IS, 'pattern' => $identity['value']]);
        $criteria->add(['rules_id' => $rules_id, 'criteria' => 'itemtype', 'condition' => Rule::PATTERN_IS, 'pattern' => Printer::class]);
        (new RuleAction())->add(['rules_id' => $rules_id, 'action_type' => 'assign', 'field' => '_ignore_import', 'value' => 1]);
    }

    /** Retire une règle d'exclusion et ses refus (purgés comme GLPI le fait, fichier d'inventaire compris). */
    private static function deleteRule(int $rules_id): void {
        global $DB;

        if ($rules_id <= 0) {
            return;
        }
        if ($DB->tableExists(RefusedEquipment::getTable())) {
            $refused = new RefusedEquipment();
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => RefusedEquipment::getTable(), 'WHERE' => ['rules_id' => $rules_id]]) as $row) {
                $refused->delete(['id' => (int) $row['id']], true);
            }
        }
        (new RuleImportAsset())->delete(['id' => $rules_id], true);
    }

    /** Règles d'exclusion présentes dans GLPI : rules_id => ligne glpi_rules. */
    private static function getRules(): array {
        global $DB;

        $out = [];
        foreach ($DB->request([
            'FROM'  => Rule::getTable(),
            'WHERE' => ['sub_type' => RuleImportAsset::class, 'uuid' => ['LIKE', self::UUID_PREFIX . '%']],
        ]) as $row) {
            $out[(int) $row['id']] = $row;
        }
        return $out;
    }

    // ── Les gestes ─────────────────────────────────────────────────────────────

    /**
     * « Ne plus remonter » : règle posée, imprimante à la corbeille.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function exclude(Printer $printer): array {
        global $DB;

        $check = self::canExclude($printer);
        if (!$check['ok']) {
            return ['ok' => false, 'message' => $check['reason']];
        }
        $printers_id = (int) $printer->getID();
        $name        = (string) $printer->fields['name'];
        $identity    = self::getIdentity($printer);
        $rules_id    = self::createRule($printers_id, $name, $identity);
        if ($rules_id <= 0) {
            PluginPrintgestionLogger::error('exclusion', sprintf('Imprimante %1$d « %2$s » : règle d\'import non créée, rien n\'est changé.', $printers_id, $name));
            return ['ok' => false, 'message' => __('La règle d\'import n\'a pas pu être créée : rien n\'est changé (détail dans le journal printgestion).', 'printgestion')];
        }
        $scope = PluginPrintgestionEntityscope::forPrinter($printers_id);
        $now   = self::now();
        if (!$DB->insert(self::TABLE, [
            'printers_id'   => $printers_id,
            'entities_id'   => $scope['entities_id'],
            'is_recursive'  => $scope['is_recursive'],
            'name'          => mb_substr($name, 0, 255),
            'serial'        => $identity['field'] === 'serial' ? mb_substr($identity['value'], 0, 255) : '',
            'mac'           => $identity['field'] === 'mac' ? $identity['value'] : '',
            'rules_id'      => $rules_id,
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => $now,
            'date_mod'      => $now,
        ])) {
            self::deleteRule($rules_id);
            return ['ok' => false, 'message' => __('L\'exclusion n\'a pas pu être enregistrée : rien n\'est changé.', 'printgestion')];
        }
        $trashed = (int) $printer->fields['is_deleted'] === 1 || $printer->delete(['id' => $printers_id]);
        if (!$trashed) {
            // Exclue mais hors de la corbeille, elle resterait dans la couverture des sondes et dans les alertes :
            // rien n'est changé. Une exclusion veut toujours dire « à la corbeille » (l'entretien s'y fie).
            self::deleteRule($rules_id);
            $DB->delete(self::TABLE, ['printers_id' => $printers_id]);
            return ['ok' => false, 'message' => __('La mise à la corbeille de l\'imprimante a été refusée par GLPI : rien n\'est changé.', 'printgestion')];
        }
        PluginPrintgestionAgentalert::invalidateCoverageCache();
        PluginPrintgestionLogger::info('exclusion', sprintf(
            'Imprimante %1$d « %2$s » : ne remonte plus (règle d\'import %3$d, %4$s %5$s), %6$s, par %7$s.',
            $printers_id,
            $name,
            $rules_id,
            $identity['field'],
            $identity['value'],
            $trashed ? 'mise à la corbeille' : 'PAS mise à la corbeille',
            getUserName((int) Session::getLoginUserID())
        ));
        self::history($printers_id, sprintf(__('Print Gestion : ne remonte plus par l\'inventaire (règle d\'import « %s »).', 'printgestion'), self::ruleName($name, $identity)));
        return ['ok' => true, 'message' => $trashed
            ? sprintf(__('« %s » ne remontera plus : règle d\'import posée, imprimante mise à la corbeille. « Remonter à nouveau » (Imprimantes exclues) la fait revenir.', 'printgestion'), $name)
            : sprintf(__('« %s » ne remontera plus (règle d\'import posée), mais la mise à la corbeille a été refusée : à faire depuis sa fiche.', 'printgestion'), $name)];
    }

    /**
     * « Remonter à nouveau » : règle retirée, imprimante sortie de la corbeille si elle y est encore. Une imprimante
     * purgée entre-temps revient comme neuve à la découverte suivante. Une autre fiche, hors corbeille, porte son numéro
     * de série : la règle part (elle refusait aussi l'inventaire de cette autre fiche), l'imprimante reste à la
     * corbeille — la sortir ferait un doublon.
     *
     * @return array ['ok' => bool, 'message' => string]
     */
    public static function readmit(int $exclusions_id): array {
        global $DB;

        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !Session::haveRight(self::$rightname, UPDATE) || !PluginPrintgestionProbeevent::ensureSchema()) {
            return ['ok' => false, 'message' => __('Réservé au droit « Collecte SNMP / Déploiement Agent » en modification.', 'printgestion')];
        }
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $exclusions_id], 'LIMIT' => 1])->current();
        if (!is_array($row) || !Session::haveAccessToEntity((int) $row['entities_id'], (bool) $row['is_recursive'])) {
            return ['ok' => false, 'message' => __('Exclusion introuvable.', 'printgestion')];
        }
        $printer = new Printer();
        $exists  = $printer->getFromDB((int) $row['printers_id']);
        if ($exists && !$printer->can((int) $row['printers_id'], DELETE)) {
            return ['ok' => false, 'message' => __('Il faut aussi le droit de sortir cette imprimante de la corbeille.', 'printgestion')];
        }
        // Une autre fiche, hors corbeille, porte son numéro de série : la règle part, l'imprimante reste à la corbeille.
        $twin = $exists && (int) $printer->fields['is_deleted'] === 1 && self::isActiveTwin($printer);
        if ($twin && !PluginPrintgestionProbefilter::isSettingOn()) {
            // Filtre des découvertes coupé : sans l'ordre « fiche active d'abord » (hook.php), l'inventaire pourrait
            // ressortir celle-ci de la corbeille.
            return ['ok' => false, 'message' => sprintf(__('« %s » reste exclue : une autre fiche, hors corbeille, porte le même numéro de série. Supprimez d\'abord celle-ci définitivement (corbeille des imprimantes), puis « Remonter à nouveau ».', 'printgestion'), (string) $row['name'])];
        }
        // Règle et ligne d'abord : la restauration ci-dessous appelle onPrinterRestore, qui n'a alors plus rien à faire.
        self::deleteRule((int) $row['rules_id']);
        $DB->delete(self::TABLE, ['id' => (int) $row['id']]);
        $restored = false;
        if ($exists && (int) $printer->fields['is_deleted'] === 1 && !$twin) {
            $restored = (bool) $printer->restore(['id' => (int) $row['printers_id']]);
        }
        PluginPrintgestionAgentalert::invalidateCoverageCache();
        PluginPrintgestionLogger::info('exclusion', sprintf(
            'Imprimante %1$d « %2$s » : remonte de nouveau (règle %3$d retirée%4$s), par %5$s.',
            (int) $row['printers_id'],
            (string) $row['name'],
            (int) $row['rules_id'],
            $exists ? ($restored ? ', sortie de la corbeille' : ($twin ? ', laissée à la corbeille : une autre fiche hors corbeille porte le même numéro de série' : '')) : ', imprimante purgée entre-temps',
            getUserName((int) Session::getLoginUserID())
        ));
        if ($exists) {
            self::history((int) $row['printers_id'], $twin
                ? __('Print Gestion : règle d\'import retirée ; laissée à la corbeille, une autre fiche porte le même numéro de série.', 'printgestion')
                : __('Print Gestion : remonte de nouveau par l\'inventaire (règle d\'import retirée).', 'printgestion'));
        }
        if ($twin) {
            return ['ok' => true, 'message' => sprintf(__('« %s » : règle retirée, l\'appareil peut de nouveau remonter. Cette fiche reste à la corbeille : une autre fiche, hors corbeille, porte le même numéro de série (la sortir ferait un doublon).', 'printgestion'), (string) $row['name'])];
        }
        return ['ok' => true, 'message' => $exists
            ? sprintf(__('« %s » remontera de nouveau : règle retirée, imprimante sortie de la corbeille. Le prochain inventaire de la sonde la met à jour.', 'printgestion'), (string) $row['name'])
            : sprintf(__('« %s » remontera de nouveau : règle retirée. Elle avait été purgée : elle reviendra comme neuve à la prochaine découverte.', 'printgestion'), (string) $row['name'])];
    }

    /** Une autre imprimante, hors corbeille, porte-t-elle le numéro de série de celle-ci ? */
    private static function isActiveTwin(Printer $printer): bool {
        $serials = [(int) $printer->getID() => (string) ($printer->fields['serial'] ?? '')];
        return self::findActiveTwins($serials, self::getSerialHolders($serials)) !== [];
    }

    /** Ce que fait « Remonter à nouveau » pour un doublon, en une phrase (bulle de la liste). */
    private static function getTwinReadmitText(): string {
        return __('Une autre fiche, hors corbeille, porte le même numéro de série : « Remonter à nouveau » retire la règle, qui bloque aussi cette autre fiche, et laisse celle-ci à la corbeille (la sortir ferait un doublon).', 'printgestion');
    }

    /**
     * Crochet pre_item_restore : une imprimante exclue ne sort pas de la corbeille de GLPI quand une autre fiche, hors
     * corbeille, porte son numéro de série — ce serait un doublon, et onPrinterRestore() retirerait sa règle. Restauration
     * annulée comme GLPI le prévoit (input vidé), avec un message. Les autres imprimantes ne sont pas concernées.
     */
    public static function onPrinterPreRestore(CommonDBTM $printer): void {
        try {
            if (!$printer instanceof Printer || self::findForPrinter((int) $printer->getID()) === null || !self::isActiveTwin($printer)) {
                return;
            }
        } catch (Throwable $e) {
            // Lecture en échec : la restauration native suit son cours, comme sans le plugin.
            PluginPrintgestionLogger::warning('exclusion', sprintf('Imprimante %d : doublon non vérifié avant sa restauration.', (int) $printer->getID()), $e);
            return;
        }
        $printer->input = false;
        PluginPrintgestionLogger::info('exclusion', sprintf('Imprimante exclue %d « %s » : restauration refusée, une autre fiche hors corbeille porte le même numéro de série.', (int) $printer->getID(), (string) ($printer->fields['name'] ?? '')));
        Session::addMessageAfterRedirect(htmlspecialchars(sprintf(
            __('« %s » reste à la corbeille : une autre fiche, hors corbeille, porte le même numéro de série (ce serait un doublon). « Remonter à nouveau » (Imprimantes exclues) retire sa règle sans la restaurer.', 'printgestion'),
            (string) ($printer->fields['name'] ?? '')
        ), ENT_QUOTES, 'UTF-8'), false, ERROR);
    }

    /** Crochet item_restore : une imprimante exclue, restaurée depuis la corbeille de GLPI, remonte de nouveau. */
    public static function onPrinterRestore(CommonDBTM $printer): void {
        global $DB;

        // Coût à la page : l'imprimante revient dans les calculs, les chiffres en cache se refont tout de suite.
        PluginPrintgestionBilling::invalidateCache();
        try {
            $row = self::findForPrinter((int) $printer->getID());
            if ($row === null) {
                return;
            }
            self::deleteRule((int) $row['rules_id']);
            $DB->delete(self::TABLE, ['id' => (int) $row['id']]);
            PluginPrintgestionAgentalert::invalidateCoverageCache();
            PluginPrintgestionLogger::info('exclusion', sprintf(
                'Imprimante %1$d « %2$s » restaurée depuis la corbeille : règle d\'exclusion %3$d retirée, elle remonte de nouveau.',
                (int) $row['printers_id'],
                (string) $row['name'],
                (int) $row['rules_id']
            ));
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('exclusion', sprintf('Imprimante %d restaurée : sa règle d\'exclusion n\'a pas été retirée (à faire depuis la liste des imprimantes exclues).', (int) $printer->getID()), $e);
        }
    }

    /** Exclusion retirée sans geste de l'utilisateur (imprimante restaurée ailleurs) : règle et ligne. */
    private static function forget(array $row): void {
        global $DB;

        $full = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => (int) $row['id']], 'LIMIT' => 1])->current();
        if (!is_array($full)) {
            return;
        }
        self::deleteRule((int) $full['rules_id']);
        $DB->delete(self::TABLE, ['id' => (int) $full['id']]);
        PluginPrintgestionAgentalert::invalidateCoverageCache();
        self::history((int) $full['printers_id'], __('Print Gestion : remonte de nouveau par l\'inventaire (imprimante sortie de la corbeille, règle d\'import retirée).', 'printgestion'));
    }

    private static function history(int $printers_id, string $message): void {
        try {
            Log::history($printers_id, Printer::class, [0, '', $message], '', Log::HISTORY_LOG_SIMPLE_MESSAGE);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::warning('exclusion', 'Historique de l\'imprimante non écrit.', $e);
        }
    }

    // ── Entretien (tâche des raccordements) ────────────────────────────────────

    /**
     * Règles des exclusions présentes et intactes (une règle supprimée ou modifiée à la main est reposée : l'exclusion
     * est la référence), règles orphelines retirées, refus répétés élagués.
     *
     * @return array ['repaired' => int, 'cleaned' => int]
     */
    public static function maintain(): array {
        global $DB;

        $done = ['repaired' => 0, 'cleaned' => 0];
        if (!PluginPrintgestionProbeevent::ensureSchema()) {
            return $done;
        }
        // Imprimante sortie de la corbeille sans passer par Print Gestion (plugin désactivé à ce moment-là, restauration
        // par lot) : elle remonte de nouveau, comme « Remonter à nouveau ». Une imprimante purgée, elle, garde sa règle.
        foreach ($DB->request([
            'SELECT'     => ['x.id', 'x.printers_id', 'x.name'],
            'FROM'       => self::TABLE . ' AS x',
            'INNER JOIN' => [Printer::getTable() . ' AS p' => ['ON' => ['x' => 'printers_id', 'p' => 'id']]],
            'WHERE'      => ['p.is_deleted' => 0],
        ]) as $row) {
            self::forget($row);
            PluginPrintgestionLogger::warning('exclusion', sprintf('Imprimante %1$d « %2$s » sortie de la corbeille hors de Print Gestion : elle remonte de nouveau (règle retirée).', (int) $row['printers_id'], (string) $row['name']));
            $done['repaired']++;
        }
        $rules = self::getRules();
        $kept  = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $row) {
            $identity = $row['serial'] !== '' ? ['field' => 'serial', 'value' => (string) $row['serial']] : ['field' => 'mac', 'value' => (string) $row['mac']];
            $rules_id = (int) $row['rules_id'];
            if (!isset($rules[$rules_id])) {
                $rules_id = self::createRule((int) $row['printers_id'], (string) $row['name'], $identity);
                if ($rules_id > 0) {
                    $DB->update(self::TABLE, ['rules_id' => $rules_id, 'date_mod' => self::now()], ['id' => (int) $row['id']]);
                    $done['repaired']++;
                    PluginPrintgestionLogger::warning('exclusion', sprintf('Imprimante %1$d : règle d\'exclusion absente de GLPI, reposée (%2$d).', (int) $row['printers_id'], $rules_id));
                }
            } elseif ((int) $rules[$rules_id]['is_active'] !== 1 || !self::hasExpectedContent($rules_id, $identity)) {
                (new RuleImportAsset())->update(['id' => $rules_id, 'is_active' => 1]);
                self::writeRuleContent($rules_id, $identity);
                $done['repaired']++;
            }
            $kept[$rules_id] = true;
        }
        foreach (array_keys($rules) as $rules_id) {
            if (!isset($kept[$rules_id])) {
                self::deleteRule($rules_id);
            }
        }
        $done['cleaned'] = self::cleanRefused(array_keys($kept));
        return $done;
    }

    private static function hasExpectedContent(int $rules_id, array $identity): bool {
        global $DB;

        $have = [];
        foreach ($DB->request(['FROM' => RuleCriteria::getTable(), 'WHERE' => ['rules_id' => $rules_id]]) as $row) {
            $have[] = $row['criteria'] . '|' . (int) $row['condition'] . '|' . strtolower((string) $row['pattern']);
        }
        $want = [
            $identity['field'] . '|' . Rule::PATTERN_IS . '|' . strtolower($identity['value']),
            'itemtype|' . Rule::PATTERN_IS . '|' . strtolower(Printer::class),
        ];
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

    /** Refus de ces règles : seul le dernier de chaque équipement est gardé (comme pour la règle des sondes). */
    private static function cleanRefused(array $rules_ids): int {
        global $DB;

        if ($rules_ids === [] || !$DB->tableExists(RefusedEquipment::getTable())) {
            return 0;
        }
        $table = RefusedEquipment::getTable();
        $ids   = [];
        foreach ($DB->request([
            'SELECT'  => ['rules_id', 'MAX' => 'id AS keep', 'COUNT' => 'id AS n'],
            'FROM'    => $table,
            'WHERE'   => ['rules_id' => $rules_ids],
            'GROUPBY' => ['rules_id'],
        ]) as $group) {
            if ((int) $group['n'] < 2) {
                continue;
            }
            foreach ($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['rules_id' => (int) $group['rules_id'], 'id' => ['<', (int) $group['keep']]]]) as $row) {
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

    // ── Écrans ─────────────────────────────────────────────────────────────────

    /** Imprimantes exclues du périmètre de l'utilisateur, les plus récentes d'abord. */
    public static function getList(): array {
        global $DB;

        if (!PluginPrintgestionProbeevent::ensureSchema()) {
            return [];
        }
        return iterator_to_array($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => getEntitiesRestrictCriteria(self::TABLE, '', '', true),
            'ORDER' => ['date_creation DESC'],
        ]), false);
    }

    public static function countForSession(): int {
        try {
            return count(self::getList());
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** Bouton « Ne plus remonter » (fiche de l'imprimante, carte de la sonde responsable) : grisé, avec la raison, s'il ne peut pas servir. */
    public static function renderButton(Printer $printer, string $size = 'btn-sm'): string {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if (!PluginPrintgestionConfig::isFeatureEnabled('deploiement') || !Session::haveRight(self::$rightname, UPDATE)) {
            return '';
        }
        $check = self::canExclude($printer);
        $label = "<i class='ti ti-eye-off me-1'></i>" . $esc(__('Ne plus remonter', 'printgestion'));
        if (!$check['ok']) {
            return "<span class='d-inline-block' title='" . $esc($check['reason']) . "'><button type='button' class='btn {$size} btn-outline-secondary' disabled>{$label}</button></span>";
        }
        return "<a class='btn {$size} btn-outline-secondary' href='" . $esc(self::getPageURL((int) $printer->getID())) . "'>{$label}</a>";
    }

    /** Page de confirmation du geste : ce qui va se passer, en trois lignes, et le bouton. */
    public static function showConfirm(Printer $printer): void {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $check    = self::canExclude($printer);
        $identity = self::getIdentity($printer);
        echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title mb-0'><i class='ti ti-eye-off me-1'></i>"
            . $esc(sprintf(__('Ne plus remonter « %s »', 'printgestion'), (string) $printer->fields['name'])) . "</h3></div><div class='card-body'>";
        if ($identity['field'] === '' || !$check['ok'] && self::findForPrinter((int) $printer->getID()) !== null) {
            // Rien à expliquer d'un geste impossible : la raison seule.
            echo "<div class='alert alert-warning mb-0'>" . $esc($check['reason']) . "</div></div></div>";
            return;
        }
        echo "<ul class='mb-3'>"
            . "<li>" . $esc($identity['field'] === 'serial'
                ? sprintf(__('Une règle d\'import de GLPI refusera toute imprimante de numéro de série %s : ni cette sonde ni une autre ne la feront revenir.', 'printgestion'), $identity['value'])
                : sprintf(__('Une règle d\'import de GLPI refusera toute imprimante d\'adresse MAC %s : ni cette sonde ni une autre ne la feront revenir.', 'printgestion'), $identity['value'])) . "</li>"
            . "<li>" . $esc(__('L\'imprimante passe à la corbeille : son historique reste, elle n\'est plus relevée et n\'alerte plus.', 'printgestion')) . "</li>"
            . "<li>" . $esc(__('Pour revenir en arrière : Imprimantes collectées → Imprimantes exclues → « Remonter à nouveau », ou la restaurer depuis la corbeille.', 'printgestion')) . "</li>"
            . "</ul>";
        if (!$check['ok']) {
            echo "<div class='alert alert-warning mb-0'>" . $esc($check['reason']) . "</div></div></div>";
            return;
        }
        echo "<form method='post' action='" . $esc(self::getPageURL()) . "' class='d-flex gap-2'>"
            . Html::hidden('printers_id', ['value' => (int) $printer->getID()])
            . "<button type='submit' name='exclude' value='1' data-pg-submit-once='1' class='btn btn-primary'><i class='ti ti-eye-off me-1'></i>" . $esc(__('Ne plus remonter', 'printgestion')) . "</button>"
            . "<a class='btn btn-ghost-secondary' href='" . $esc(Printer::getFormURLWithID((int) $printer->getID())) . "'>" . $esc(__('Annuler', 'printgestion')) . "</a>"
            . Html::closeForm(false);
        echo "</div></div>";
    }

    /** Liste « Imprimantes exclues » : qui, quand, la règle, et « Remonter à nouveau ». */
    public static function showList(): void {
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rows     = self::getList();
        $can_edit = Session::haveRight(self::$rightname, UPDATE);
        echo "<div class='card mb-3'><div class='card-header d-flex align-items-center'><h3 class='card-title mb-0'><i class='ti ti-eye-off me-1'></i>"
            . $esc(sprintf(__('Imprimantes exclues (%d)', 'printgestion'), count($rows))) . "</h3>"
            . "<div class='ms-auto'>" . PluginPrintgestionUi::infoButton(__('Imprimantes exclues', 'printgestion'),
                '<p>' . $esc(__('Ces imprimantes ne remontent plus : une règle d\'import de GLPI les refuse (Administration → Règles → Règles d\'import et de liaison des équipements), et elles sont à la corbeille. Les refus de l\'inventaire restent visibles dans Administration → Inventaire → Équipements refusés.', 'printgestion')) . '</p>'
                . '<p>' . $esc(__('« Ne plus remonter » se fait depuis la fiche d\'une imprimante (carte « Sonde responsable »), le clic droit de la liste des imprimantes collectées ou les résultats d\'un raccordement.', 'printgestion')) . '</p>', true) . "</div>"
            . "</div><div class='card-body'>";
        if ($rows === []) {
            echo "<p class='text-muted mb-0'>" . $esc(__('Aucune imprimante exclue.', 'printgestion')) . "</p></div></div>";
            return;
        }
        $printers = [];
        $trashed  = [];
        foreach ($rows as $row) {
            $printer = new Printer();
            if ($printer->getFromDB((int) $row['printers_id'])) {
                $printers[(int) $row['printers_id']] = $printer;
                if ((int) $printer->fields['is_deleted'] === 1) {
                    $trashed[(int) $row['printers_id']] = (string) $printer->fields['serial'];
                }
            }
        }
        // Une autre fiche, hors corbeille, porte le même numéro de série : « Remonter à nouveau » retire la règle seule
        // (readmit()), la bulle le dit.
        $twins   = self::findActiveTwins($trashed, self::getSerialHolders($trashed));
        $entries = [];
        foreach ($rows as $row) {
            $printer = $printers[(int) $row['printers_id']] ?? null;
            $exists  = $printer !== null;
            $name    = $exists
                ? "<a href='" . $esc(Printer::getFormURLWithID((int) $row['printers_id'])) . "'>" . $esc($row['name']) . "</a>" . ((int) $printer->fields['is_deleted'] === 1 ? " <span class='text-muted small'>" . $esc(__('(corbeille)', 'printgestion')) . "</span>" : '')
                : $esc($row['name']) . " <span class='text-muted small'>" . $esc(__('(purgée)', 'printgestion')) . "</span>";
            $action = '';
            if ($can_edit) {
                $action = "<form method='post' action='" . $esc(self::getPageURL()) . "' class='d-inline'>" . Html::hidden('id', ['value' => (int) $row['id']])
                    . "<button type='submit' name='readmit' value='1' data-pg-submit-once='1' class='btn btn-sm btn-outline-primary'><i class='ti ti-eye me-1'></i>" . $esc(__('Remonter à nouveau', 'printgestion')) . "</button>"
                    . Html::closeForm(false)
                    . (isset($twins[(int) $row['printers_id']]) ? PluginPrintgestionUi::hint(self::getTwinReadmitText()) : '');
            }
            $entries[] = [
                'printer' => $name,
                'entity'  => $esc(Dropdown::getDropdownName(Entity::getTable(), (int) $row['entities_id'])),
                'id'      => "<span class='font-monospace small'>" . $esc($row['serial'] !== '' ? sprintf(__('n° de série %s', 'printgestion'), $row['serial']) : sprintf(__('MAC %s', 'printgestion'), $row['mac'])) . "</span>",
                'by'      => $esc(sprintf(__('%1$s, le %2$s', 'printgestion'), getUserName((int) $row['users_id']), Html::convDateTime((string) $row['date_creation']))),
                'action'  => "<span class='d-block text-end text-nowrap'>" . $action . "</span>",
            ];
        }
        echo PluginPrintgestionUi::datatable([
            'printer' => _n('Imprimante', 'Imprimantes', 1, 'printgestion'),
            'entity'  => Entity::getTypeName(1),
            'id'      => __('Reconnue par', 'printgestion'),
            'by'      => __('Exclue par', 'printgestion'),
            'action'  => '',
        ], $entries, ['printer' => 'raw_html', 'entity' => 'raw_html', 'id' => 'raw_html', 'by' => 'raw_html', 'action' => 'raw_html']);
        echo "</div></div>";
    }

    /** Désinstallation : les règles d'exclusion et leurs refus partent avec le plugin (la table, par le schéma). */
    static function uninstall(Migration $migration) {
        try {
            foreach (array_keys(self::getRules()) as $rules_id) {
                self::deleteRule($rules_id);
            }
        } catch (Throwable $e) {
            // Désinstallation jamais bloquée : une règle restante se supprime à la main (Administration → Règles).
        }
        return true;
    }
}
