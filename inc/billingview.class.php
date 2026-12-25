<?php
/**
 * PluginPrintgestionBillingview — table MATÉRIALISÉE du « coût à la page », pour
 * le moteur de recherche natif GLPI.
 *
 * Particularité vs alertview : le billing dépend d'une PÉRIODE choisie par
 * l'utilisateur (deltas de compteurs sur un intervalle) → impossible de
 * matérialiser une seule fois pour tous. On matérialise donc PAR UTILISATEUR :
 * le formulaire de filtres (période / client / vue) déclenche un recalcul
 * (PluginPrintgestionBilling::computeForPeriodCached, mis en cache 10 min) puis
 * réécrit les lignes de CET utilisateur dans la table. Search::showList() lit
 * alors la table avec tri / filtres / colonnes / export natifs.
 *
 * Isolation : addDefaultWhere restreint à users_id = utilisateur courant ET
 * view_mode = vue courante (stockée en session). La colonne entities_id permet
 * en plus la restriction d'entité native.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBillingview extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_billing';

    /**
     * Icône de l'itemtype, reprise par GLPI dans les listes, les en-têtes et les onglets. Écran de facturation : ce que le parc a coûté sur la période.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui ne montre rien.
     */
    static function getIcon() {
        return 'ti ti-report-money';
    }

    static function getTypeName($nb = 0) {
        return __('Coût à la page', 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_billing_view';
        }
        return parent::getTable($classname);
    }

    public static function canView(): bool {
        return Session::haveRight('plugin_printgestion_billing', READ);
    }

    /** Restriction d'entité native : la table porte entities_id (entité imprimante). */
    function isEntityAssign() {
        return true;
    }

    /**
     * URL de la liste : pagination / tri / recherche natifs doivent revenir au
     * dashboard billing (sinon GLPI génère front/billingview.php → 404).
     */
    static function getSearchURL($full = true) {
        $dir = $full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR;
        return $dir . '/front/dashboard_billing.php';
    }

    // ── Actions de masse : export Excel des lignes cochées ────────────────────

    /** Lignes cochées à exporter (session) : ['view', 'printers' => ids, 'entities' => ids, 'pending' => bool]. */
    const SESSION_EXPORT = 'plugin_printgestion_billing_export_selection';

    /**
     * Lignes calculées pour l'utilisateur : modifier, supprimer ou transférer n'a aucun sens (une ligne supprimée
     * revient au calcul suivant, une valeur modifiée ne serait pas la vraie). Seul l'export Excel est proposé.
     */
    public function getForbiddenStandardMassiveAction() {
        return array_merge(parent::getForbiddenStandardMassiveAction(), [
            'update', 'clone', 'delete', 'purge', 'restore', 'add_transfer_list', 'amend_comment', 'add_note',
        ]);
    }

    /** « Exporter en Excel » : même droit que le bouton « Exporter Excel » (Facturation, création). */
    function getSpecificMassiveActions($checkitem = null) {
        $actions = parent::getSpecificMassiveActions($checkitem);
        if (Session::haveRight(self::$rightname, CREATE)) {
            $actions[__CLASS__ . MassiveAction::CLASS_ACTION_SEPARATOR . 'pg_export_excel']
                = "<i class='ti ti-file-spreadsheet me-1'></i>" . __('Exporter en Excel', 'printgestion');
        }
        // Vue par client : une ligne n'a pas d'imprimante, donc pas de note.
        if (PluginPrintgestionPrinternote::canWrite() && ($_SESSION['plugin_printgestion_billing_view'] ?? 'printer') !== 'client') {
            $actions[__CLASS__ . MassiveAction::CLASS_ACTION_SEPARATOR . PluginPrintgestionPrinternote::ACTION] = PluginPrintgestionPrinternote::getActionLabel();
        }
        return $actions;
    }

    static function showMassiveActionsSubForm(MassiveAction $ma) {
        if ($ma->getAction() === PluginPrintgestionPrinternote::ACTION) {
            return PluginPrintgestionPrinternote::showForm($ma, self::class);
        }
        if ($ma->getAction() !== 'pg_export_excel') {
            return parent::showMassiveActionsSubForm($ma);
        }
        $nb = count($ma->getItems()[self::class] ?? []);
        echo "<p class='text-start'>" . htmlspecialchars(sprintf(
            _n(
                'Le fichier Excel de la ligne cochée, comme « Exporter Excel » : même période, même présentation. Le téléchargement part au retour sur la Facturation.',
                'Le fichier Excel des %d lignes cochées, comme « Exporter Excel » : même période, même présentation. Le téléchargement part au retour sur la Facturation.',
                $nb,
                'printgestion'
            ),
            $nb
        ), ENT_QUOTES, 'UTF-8') . "</p>";
        echo Html::submit(__('Exporter', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
        return true;
    }

    /**
     * Garde en session les imprimantes (vue par imprimante) ou les clients (vue par client) des lignes cochées, ses
     * lignes à lui seulement ; le téléchargement part au retour sur la Facturation (emitQueuedExport).
     */
    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {
        global $DB;

        if ($ma->getAction() === PluginPrintgestionPrinternote::ACTION) {
            PluginPrintgestionPrinternote::process($ma, self::class, $ids);
            return;
        }
        if ($ma->getAction() !== 'pg_export_excel') {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }
        $found     = [];
        $selection = ['view' => 'printer', 'printers' => [], 'lines' => [], 'entities' => [], 'pending' => true];
        if (Session::haveRight(self::$rightname, CREATE)) {
            foreach ($DB->request([
                'SELECT' => ['id', 'view_mode', 'printers_id', 'entities_id', 'period_start', 'contractfees_id'],
                'FROM'   => self::getTable(),
                'WHERE'  => ['id' => array_map('intval', $ids), 'users_id' => (int) Session::getLoginUserID()],
            ]) as $row) {
                $found[(int) $row['id']] = true;
                $selection['view']       = (string) $row['view_mode'];
                if ($row['view_mode'] === 'client') {
                    $selection['entities'][] = (int) $row['entities_id'];
                } else {
                    $selection['printers'][] = (int) $row['printers_id'];
                    // Une imprimante coupée en deux parties (deux clients) : seule la partie cochée part.
                    $selection['lines'][]    = self::lineKey((int) $row['printers_id'], (string) $row['period_start'], (int) $row['contractfees_id']);
                }
            }
        }
        foreach ($ids as $id) {
            $ma->itemDone($item->getType(), $id, isset($found[(int) $id]) ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
        }
        if (!empty($found)) {
            $_SESSION[self::SESSION_EXPORT] = $selection;
        }
    }

    /** Clé d'une ligne de la vue par imprimante : l'imprimante (ou le forfait) et le début de sa partie de période. */
    public static function lineKey(int $printers_id, string $period_start, int $contractfees_id = 0): string {
        return ($contractfees_id > 0 ? 'f' . $contractfees_id : $printers_id) . '|' . substr($period_start, 0, 10);
    }

    /**
     * Garde les lignes cochées : clients cochés (vue par client), ou imprimantes cochées partie par partie (vue par
     * imprimante ; une sélection d'avant les parties de période garde toute l'imprimante).
     */
    public static function filterSelection(array $rows, array $selection): array {
        $keep_lines    = array_flip(array_map('strval', $selection['lines'] ?? []));
        $keep_printers = isset($selection['lines']) ? [] : array_flip(array_map('intval', $selection['printers'] ?? []));
        $keep_entities = array_flip(array_map('intval', $selection['entities'] ?? []));
        return array_values(array_filter($rows, static fn(array $row) => isset($keep_lines[self::lineKey((int) $row['printers_id'], (string) ($row['period_start'] ?? ''), (int) ($row['contractfees_id'] ?? 0))])
            || isset($keep_printers[(int) $row['printers_id']])
            || isset($keep_entities[(int) $row['entities_id']])));
    }

    /** Lignes cochées à exporter, null sans sélection (lien rouvert plus tard : la dernière sélection). */
    public static function getExportSelection(): ?array {
        $selection = $_SESSION[self::SESSION_EXPORT] ?? null;
        return is_array($selection) ? $selection : null;
    }

    /** Lance une fois le téléchargement de l'export des lignes cochées, au retour sur la Facturation. */
    public static function emitQueuedExport(string $export_url): void {
        if (empty($_SESSION[self::SESSION_EXPORT]['pending'])) {
            return;
        }
        $_SESSION[self::SESSION_EXPORT]['pending'] = false;
        echo "<script>window.addEventListener('load', function () { window.location.href = "
            . json_encode($export_url . '&selection=1', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES)
            . "; });</script>";
    }

    // La table est créée par le schéma versionné (PluginPrintgestionSchema).

    static function uninstall(Migration $migration) {
        global $DB;
        $DB->dropTable(self::getTable(), true);
        return true;
    }

    /** Longueur gardée du motif « À vérifier » (colonne TEXT de 64 Ko) : la réécriture ne casse jamais sur un long motif. */
    const FLAGS_TEXT_MAX = 8000;

    /** Durée de vie de l'empreinte des lignes matérialisées d'un utilisateur ($GLPI_CACHE). */
    const MARKER_TTL = 86400;

    /**
     * Recalcule (cache 10 min) puis matérialise les lignes de billing pour
     * l'utilisateur courant, selon période / entité / vue. Remplace TOUTES les
     * lignes de cet utilisateur (les deux vues confondues), puis insère la vue
     * demandée — addDefaultWhere filtre ensuite sur view_mode.
     *
     * Appelée à chaque affichage du dashboard, pagination / tri / colonnes natifs
     * compris : l'effacement + réinsertion n'a lieu que si les lignes à écrire
     * diffèrent de celles déjà en place. L'empreinte de ce qui a été écrit
     * (lignes calculées, vue, période, compteur d'invalidation) est gardée dans
     * $GLPI_CACHE par utilisateur ; identique et même nombre de lignes en table,
     * seule la date de calcul est remise à l'heure, comme le faisait la réécriture.
     *
     * @return int Nombre de lignes matérialisées.
     */
    public static function rebuildForUser(
        int $users_id,
        string $start,
        string $end,
        ?int $entities_id,
        string $view,
        array $filters = []
    ): int {
        global $DB, $GLPI_CACHE;

        $started = microtime(true);
        if (!in_array($view, ['printer', 'client'], true)) {
            $view = 'printer';
        }
        $table = self::getTable();
        $now   = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

        // Calcul (lourd, mais mis en cache par computeForPeriodCached).
        $rows = PluginPrintgestionBilling::computeForPeriodCached($start, $end, $entities_id, $filters);
        if ($view === 'client') {
            $rows = PluginPrintgestionBilling::groupByClient($rows);
        }

        // Empreinte de ce que la réécriture produirait (hors date de calcul). Le
        // compteur d'invalidation y entre : « Rafraîchir » force la reconstruction.
        $signature  = md5(serialize([PluginPrintgestionBilling::cacheVersion(), $view, $start, $end, $rows]));
        $marker_key = 'plugin_printgestion_billingview_u' . $users_id;
        if (isset($GLPI_CACHE)) {
            $marker = $GLPI_CACHE->get($marker_key);
            if (is_array($marker)
                && ($marker['signature'] ?? '') === $signature
                && (int) ($marker['count'] ?? -1) === count($rows)
                && self::countRowsForUser($users_id) === count($rows)) {
                if (count($rows) > 0) {
                    $DB->update($table, ['date_compute' => $now], ['users_id' => $users_id]);
                }
                return count($rows);
            }
            // Réécriture : l'empreinte n'est reposée qu'après succès complet.
            $GLPI_CACHE->delete($marker_key);
        }

        // Une seule réécriture à la fois par utilisateur (deux onglets, double clic) :
        // dans une transaction, un seul commit au lieu d'un par ligne. Verrou déjà pris :
        // réécriture comme avant, sans transaction ni empreinte (prochain affichage = reconstruction).
        $lock = 'billingview_' . $users_id;
        if (PluginPrintgestionLogger::lock($lock)) {
            try {
                $DB->beginTransaction();
                try {
                    self::writeRows($table, $users_id, $view, $rows, $start, $end, $now);
                    $DB->commit();
                } catch (Throwable $e) {
                    $DB->rollBack();
                    throw $e;
                }
                if (isset($GLPI_CACHE)) {
                    $GLPI_CACHE->set($marker_key, ['signature' => $signature, 'count' => count($rows)], self::MARKER_TTL);
                }
            } finally {
                PluginPrintgestionLogger::releaseLock($lock);
            }
        } else {
            self::writeRows($table, $users_id, $view, $rows, $start, $end, $now);
            if (isset($GLPI_CACHE)) {
                $GLPI_CACHE->delete($marker_key);
            }
        }

        PluginPrintgestionLogger::duration(
            'facturation',
            'Matérialisation du coût à la page',
            $started,
            sprintf('%d ligne(s), vue %s, du %s au %s, utilisateur %d', count($rows), $view, $start, $end, $users_id)
        );

        return count($rows);
    }

    /** Nombre de lignes matérialisées de l'utilisateur, toutes vues confondues. */
    private static function countRowsForUser(int $users_id): int {
        global $DB;
        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::getTable(),
            'WHERE' => ['users_id' => $users_id],
        ])->current();
        return (int) ($row['cpt'] ?? 0);
    }

    /**
     * Efface les lignes de l'utilisateur puis insère celles de la vue demandée
     * ($rows déjà regroupées par client pour la vue client).
     */
    private static function writeRows(
        string $table,
        int $users_id,
        string $view,
        array $rows,
        string $start,
        string $end,
        string $now
    ): void {
        global $DB;

        // On efface uniquement les lignes de cet utilisateur (isolation par session).
        $DB->delete($table, ['users_id' => $users_id]);

        // Lignes préparées puis insérées par paquets de 500 (2 500 imprimantes en 5 requêtes, pas 2 500).
        $records = [];
        if ($view === 'client') {
            foreach ($rows as $r) {
                $records[] = [
                    'users_id'       => $users_id,
                    'view_mode'      => 'client',
                    'entities_id'    => (int) ($r['entities_id'] ?? 0),
                    'printers_id'    => 0,
                    'printer_name'   => null,
                    'entity_name'    => $r['entity_name'] ?? '',
                    'contracts_id'   => 0,
                    'contract_name'  => null,
                    'printers_count' => (int) ($r['printers'] ?? 0),
                    'pages_nb'       => (int) ($r['pages_nb'] ?? 0),
                    'pages_color'    => (int) ($r['pages_color'] ?? 0),
                    'rate_nb'        => 0,
                    'rate_color'     => 0,
                    'contract_price' => round((float) ($r['contract_price_total'] ?? 0), 2),
                    'total_cost'     => round((float) ($r['total_cost'] ?? 0), 2),
                    'period_start'   => $start,
                    'period_end'     => $end,
                    'date_compute'   => $now,
                    // Imprimantes du client à vérifier : « ACCUEIL : saut anormal ; … ».
                    // « ! » en tête : une ligne à regarder avant de facturer (compteur « À vérifier » de l'écran).
                    'flags'          => !empty($r['to_check']) ? '!to_check' : null,
                    'flags_text'     => ($r['flags_text'] ?? '') !== '' ? mb_substr((string) $r['flags_text'], 0, self::FLAGS_TEXT_MAX) : null,
                    'last_reading'   => null,
                    'contractfees_id' => 0,
                ];
            }
        } else {
            foreach ($rows as $r) {
                $records[] = [
                    'users_id'       => $users_id,
                    'view_mode'      => 'printer',
                    'entities_id'    => (int) ($r['entities_id'] ?? 0),
                    'printers_id'    => (int) ($r['printers_id'] ?? 0),
                    'printer_name'   => $r['printer_name'] ?? '',
                    'entity_name'    => $r['entity_name'] ?? '',
                    'contracts_id'   => (int) ($r['contracts_id'] ?? 0),
                    // Forfait d'un contrat : pas d'imprimante, son nom est écrit après celui du contrat.
                    'contract_name'  => ($r['contract_name'] ?? '') === '—' ? null : (PluginPrintgestionContractfee::isLine($r)
                        ? mb_substr($r['contract_name'] . ' — ' . PluginPrintgestionContractfee::label((string) $r['fee_name']) . ($r['segment_label'] !== '' ? ' (' . $r['segment_label'] . ')' : ''), 0, 255) : ($r['contract_name'] ?? null)),
                    'printers_count' => null,
                    'pages_nb'       => (int) ($r['pages_nb'] ?? 0),
                    'pages_color'    => (int) ($r['pages_color'] ?? 0),
                    'rate_nb'        => (float) ($r['rate_nb'] ?? 0),
                    'rate_color'     => (float) ($r['rate_color'] ?? 0),
                    'contract_price' => round((float) ($r['contract_price_total'] ?? 0), 2),
                    'total_cost'     => round((float) ($r['total_cost'] ?? 0), 2),
                    // Partie de période de la ligne (toute la période, sauf changement de client ou de tarif).
                    'period_start'   => (string) ($r['period_start'] ?? $start),
                    'period_end'     => (string) ($r['period_end'] ?? $end),
                    'date_compute'   => $now,
                    'flags'          => ($r['flags_codes'] ?? '') !== '' ? mb_substr((!empty($r['to_check']) ? '!' : '') . $r['flags_codes'], 0, 255) : null,
                    'flags_text'     => ($r['flags_text'] ?? '') !== '' ? mb_substr((string) $r['flags_text'], 0, self::FLAGS_TEXT_MAX) : null,
                    'last_reading'   => $r['last_reading'] ?? null,
                    'contractfees_id' => (int) ($r['contractfees_id'] ?? 0),
                ];
            }
        }
        PluginPrintgestionSchema::insertBulk($table, $records);
    }

    /**
     * Métriques agrégées (cartes du haut) à partir des lignes matérialisées de
     * l'utilisateur courant. Cohérent avec ce qu'affiche le tableau natif.
     */
    public static function metricsForUser(int $users_id, string $view): array {
        global $DB;
        $table = self::getTable();

        $row = $DB->request([
            'SELECT' => [
                new \Glpi\DBAL\QueryExpression('COUNT(*) AS nb_rows'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`pages_nb`),0) AS total_nb'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`pages_color`),0) AS total_color'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`total_cost`),0) AS total_cost'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`contract_price`),0) AS total_price'),
                new \Glpi\DBAL\QueryExpression('COALESCE(SUM(`printers_count`),0) AS sum_printers'),
                new \Glpi\DBAL\QueryExpression('COUNT(DISTINCT `entities_id`) AS nb_entities'),
                new \Glpi\DBAL\QueryExpression('COUNT(DISTINCT NULLIF(`printers_id`, 0)) AS nb_distinct_printers'),
                new \Glpi\DBAL\QueryExpression("COALESCE(SUM(CASE WHEN `flags` LIKE '!%' THEN 1 ELSE 0 END),0) AS nb_flagged"),
            ],
            'FROM'  => $table,
            // Défense en profondeur : les lignes sont déjà calculées sur le périmètre
            // de l'utilisateur, les totaux ne doivent pas pouvoir le dépasser.
            'WHERE' => array_merge(
                ['users_id' => $users_id, 'view_mode' => $view],
                getEntitiesRestrictCriteria($table, '', '', false)
            ),
        ])->current();

        $row = is_array($row) ? $row : [];
        if ($view === 'client') {
            $nb_clients  = (int) ($row['nb_rows'] ?? 0);
            $nb_printers = (int) ($row['sum_printers'] ?? 0);
        } else {
            // Une imprimante coupée en deux parties (changement de client, de tarif) reste une imprimante.
            $nb_printers = (int) ($row['nb_distinct_printers'] ?? 0);
            $nb_clients  = (int) ($row['nb_entities'] ?? 0);
        }

        return [
            'nb_rows'     => (int) ($row['nb_rows'] ?? 0),
            'nb_printers' => $nb_printers,
            'nb_clients'  => $nb_clients,
            'total_nb'    => (int) ($row['total_nb'] ?? 0),
            'total_color' => (int) ($row['total_color'] ?? 0),
            'total_cost'  => (float) ($row['total_cost'] ?? 0),
            // Forfaits de la période (contrats et imprimantes), compris dans total_cost (colonne affichée seulement s'il y en a un).
            'total_price' => (float) ($row['total_price'] ?? 0),
            // Lignes à regarder avant de facturer (relevé partiel, remise à zéro, saut, relevé douteux, aucun relevé).
            'nb_flagged'  => (int) ($row['nb_flagged'] ?? 0),
        ];
    }

    /**
     * Colonne « À vérifier » : icône (attention ou information), libellés courts, la phrase complète en bulle. Une
     * information seule (changement de client, corbeille) n'a pas l'icône d'attention. $inline : sous forme de liste
     * (onglet de l'imprimante), la phrase complète visible.
     */
    public static function renderFlags(string $codes, string $text, bool $inline = false): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $warn = str_starts_with($codes, '!');
        $list = array_values(array_filter(explode(',', ltrim($codes, '!'))));
        if ($list === [] && $text === '') {
            return '';
        }
        $labels = PluginPrintgestionBilling::flagLabels();
        if (!$warn) {
            // Lignes arrivées des lignes calculées (onglet) : niveau déduit des codes.
            $warn = array_diff($list, array_merge(PluginPrintgestionBilling::INFO_FLAGS, ['to_check'])) !== [] || in_array('to_check', $list, true);
        }
        $icon = $warn ? "<i class='ti ti-alert-triangle text-warning me-1'></i>" : "<i class='ti ti-info-circle text-info me-1'></i>";
        if ($inline) {
            return $icon . implode('<br>', array_map($esc, array_filter(explode(' ; ', $text))));
        }
        $short = $list === ['to_check'] ? [__('à vérifier', 'printgestion')] : array_map(static fn(string $code) => $labels[$code] ?? $code, $list);
        return "<span class='text-nowrap' data-bs-toggle='tooltip' data-bs-placement='left' title='" . $esc($text) . "' aria-label='" . $esc($text) . "'>"
            . $icon . $esc(implode(', ', array_slice($short, 0, 2)) . (count($short) > 2 ? ' +' . (count($short) - 2) : '')) . '</span>';
    }

    /** Export natif (CSV, tableur) : un nombre brut, que le tableur lit comme un nombre ; PDF et écran : le texte. */
    private static function isSpreadsheetExport(): bool {
        return in_array((int) Search::$output_type, [Search::CSV_OUTPUT, Search::ODS_OUTPUT, Search::XLSX_OUTPUT], true);
    }

    // ── Affichage spécifique des tarifs (6 décimales + €) ─────────────────────
    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $spreadsheet = self::isSpreadsheetExport();
        switch ($field) {
            case 'rate_nb':
            case 'rate_color':
                $v = (float) ($values[$field] ?? 0);
                if ($spreadsheet) {
                    return rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
                }
                if ($v <= 0) {
                    return '—';
                }
                return PluginPrintgestionBilling::formatRate($v);

            case 'total_cost':
                // « 1 332,54 € » à l'écran, 1332.54 dans un export CSV / tableur : une somme se fait sans retouche.
                return $spreadsheet
                    ? number_format((float) ($values[$field] ?? 0), 2, '.', '')
                    : PluginPrintgestionBilling::formatMoney((float) ($values[$field] ?? 0));

            case 'contract_price':
                $v = (float) ($values[$field] ?? 0);
                if ($spreadsheet) {
                    return number_format($v, 2, '.', '');
                }
                return $v > 0 ? PluginPrintgestionBilling::formatMoney($v) : '—';

            case 'flags':
                // Codes dans « flags », phrase complète dans « flags_text » (champ additionnel de l'option 13).
                $codes = (string) ($values[$field] ?? '');
                $text  = (string) ($values['flags_text'] ?? '');
                if ($codes === '' && $text === '') {
                    return '';
                }
                if ((int) Search::$output_type !== Search::HTML_OUTPUT) {
                    // Exports : la phrase, lisible sans l'écran.
                    return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
                }
                return self::renderFlags($codes, $text);

            case 'printers_id':
                return PluginPrintgestionPrinternote::renderCell(self::class, (int) ($values[$field] ?? 0));
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    public function rawSearchOptions() {
        $tab = [];

        $tab[] = ['id' => 'common', 'name' => self::getTypeName()];

        $tab[] = [
            'id'            => '1',
            'table'         => 'glpi_printers',
            'field'         => 'name',
            'name'          => _n('Imprimante', 'Imprimantes', 1, 'printgestion'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '80',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => '2',
            'table'    => self::getTable(),
            'field'    => 'contract_name',
            'name'     => Contract::getTypeName(1),
            'datatype' => 'string',
        ];
        $tab[] = [
            'id'       => '3',
            'table'    => self::getTable(),
            'field'    => 'printers_count',
            'name'     => _n('Imprimante', 'Imprimantes', 2, 'printgestion'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'       => '4',
            'table'    => self::getTable(),
            'field'    => 'pages_nb',
            'name'     => __('Pages N&B', 'printgestion'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'       => '5',
            'table'    => self::getTable(),
            'field'    => 'pages_color',
            'name'     => __('Pages Couleur', 'printgestion'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'            => '6',
            'table'         => self::getTable(),
            'field'         => 'rate_nb',
            'name'          => __('Tarif N&B', 'printgestion'),
            'datatype'      => 'specific',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '7',
            'table'         => self::getTable(),
            'field'         => 'rate_color',
            'name'          => __('Tarif Couleur', 'printgestion'),
            'datatype'      => 'specific',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => '8',
            'table'    => self::getTable(),
            'field'         => 'total_cost',
            'name'          => __('Coût total', 'printgestion'),
            // « 1 332,54 € » ; tri et filtre sur le nombre en base.
            'datatype'      => 'specific',
            'searchtype'    => ['contains', 'equals'],
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '12',
            'table'         => self::getTable(),
            'field'         => 'contract_price',
            // Forfait de la période (prix mensuel × mois), déjà compris dans le coût total.
            'name'          => __('Forfait', 'printgestion'),
            'datatype'      => 'specific',
            'searchtype'    => ['contains', 'equals'],
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => '9',
            'table'    => self::getTable(),
            'field'    => 'period_start',
            'name'     => __('Début période', 'printgestion'),
            'datatype' => 'date',
        ];
        $tab[] = [
            'id'       => '10',
            'table'    => self::getTable(),
            'field'    => 'period_end',
            'name'     => __('Fin période', 'printgestion'),
            'datatype' => 'date',
        ];
        $tab[] = [
            'id'       => '11',
            'table'    => self::getTable(),
            'field'    => 'date_compute',
            'name'     => __('Calculé le', 'printgestion'),
            'datatype' => 'datetime',
        ];
        $tab[] = [
            'id'               => '13',
            'table'            => self::getTable(),
            'field'            => 'flags',
            // Relevé partiel, remise à zéro, saut anormal, relevé client douteux, aucun relevé… : l'icône dit s'il faut
            // regarder la ligne avant de facturer, la bulle dit pourquoi.
            'name'             => __('À vérifier', 'printgestion'),
            'datatype'         => 'specific',
            'additionalfields' => ['flags_text'],
            'searchtype'       => ['contains'],
            'massiveaction'    => false,
        ];
        $tab[] = [
            'id'            => '14',
            'table'         => self::getTable(),
            'field'         => 'last_reading',
            // Dernier relevé connu jusqu'à la fin de la période : une imprimante sans relevé récent se voit.
            'name'          => __('Dernier relevé', 'printgestion'),
            'datatype'      => 'date',
            'massiveaction' => false,
        ];
        // Dernier commentaire de l'imprimante (Notes natives de GLPI) : lu à part, en une requête pour tout le tableau.
        if (PluginPrintgestionPrinternote::canRead()) {
            $tab[] = [
                'id'            => '15',
                'table'         => self::getTable(),
                'field'         => 'printers_id',
                'name'          => __('Commentaire', 'printgestion'),
                'datatype'      => 'specific',
                'nosearch'      => true,
                'nosort'        => true,
                'massiveaction' => false,
            ];
        }

        return $tab;
    }
}
