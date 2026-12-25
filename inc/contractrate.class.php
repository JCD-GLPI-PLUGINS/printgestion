<?php
/**
 * PluginPrintgestionContractrate — Point 1 : tarifs N&B / Couleur par contrat.
 * En haut de l'onglet natif « Coûts » de la fiche Contrat (hook PRE_SHOW_TAB), à côté des forfaits mensuels
 * (PluginPrintgestionContractfee).
 *
 * Tarifs datés : chaque tarif s'applique du « applicable à partir du » (le 1er du mois en cours par défaut) à son
 * remplacement. Ajouter un tarif clôt la veille celui du même type encore en vigueur ; supprimer le dernier rouvre
 * celui qu'il avait clos. Une période passée se facture donc toujours aux tarifs de l'époque, et l'export d'un mois
 * déjà facturé redonne les chiffres envoyés.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionContractrate extends CommonDBTM {

    static $rightname = 'contract';

    /** Fiche contrat : imprimantes à tarif propre listées au plus. */
    const OWN_RATES_SHOWN = 100;

    static function getTypeName($nb = 0) {
        return _n('Tarif à la page', 'Tarifs à la page', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_contractrates';
        }
        return parent::getTable($classname);
    }

    /** Affichage et formulaire : droit natif sur les contrats ET droit du plugin (« Contrats », éditer les tarifs pour écrire). */
    public static function canViewRates(): bool {
        return Session::haveRight('contract', READ) && Session::haveRight('plugin_printgestion_contrats', READ);
    }

    /** Sur un modèle de contrat, rien ne se saisit : GLPI ne recopie ni les tarifs ni les forfaits dans le contrat créé. */
    public static function canEditRates(Contract $contract): bool {
        return (int) ($contract->fields['is_template'] ?? 0) === 0 && Session::haveRight('plugin_printgestion_contrats', UPDATE) && $contract->can((int) $contract->getID(), UPDATE);
    }

    static function getIcon() {
        return 'ti ti-coin';
    }

    /**
     * En haut de l'onglet natif « Coûts » d'un contrat : le coût à la page, les forfaits mensuels, puis un titre pour la liste
     * de GLPI qui suit (suivi budgétaire, jamais repris dans la facturation). Rien sans le module ou sans les droits.
     */
    public static function showInCosts(Contract $contract): void {
        $contracts_id = (int) $contract->getID();
        if ($contracts_id <= 0 || !PluginPrintgestionConfig::isFeatureEnabled('contrats') || !self::canViewRates() || !$contract->can($contracts_id, READ)) {
            return;
        }
        $title = "<h3 class='card-title mb-2'>" . htmlspecialchars(__('Autres coûts (suivi GLPI, hors facturation Print Gestion)', 'printgestion'), ENT_QUOTES, 'UTF-8') . '</h3>';
        if ((int) ($contract->fields['is_template'] ?? 0) === 1) {
            echo "<div class='text-muted mb-3'>" . htmlspecialchars(__('Coût à la page et forfaits mensuels : à saisir sur le contrat, pas sur son modèle.', 'printgestion'), ENT_QUOTES, 'UTF-8') . '</div>' . $title;
            return;
        }
        $canedit = self::canEditRates($contract);
        $fees    = PluginPrintgestionContractfee::renderCard($contract, $canedit);
        // Contrat terminé, pas commencé ou sans dates : ses tarifs et ses forfaits ne servent à rien tant qu'il n'est pas en cours.
        $reason = self::notInForceReason($contract->fields, date('Y-m-d'));
        if ($reason !== '' && (self::getLinkedPrinters($contracts_id) !== [] || countElementsInTable(self::getTable(), ['contracts_id' => $contracts_id]) > 0
            || PluginPrintgestionContractfee::of([$contracts_id]) !== [])) {
            echo "<div class='mb-2'>" . PluginPrintgestionUi::statusLine('warning', sprintf(__('Contrat pas en cours (%s) : ses tarifs et ses forfaits ne s\'appliquent pas aujourd\'hui.', 'printgestion'), $reason), '', false, self::inForceHint()) . '</div>';
        }
        // Côte à côte quand les deux tableaux tiennent en largeur, sinon l'un sous l'autre.
        echo "<div class='d-flex flex-wrap gap-3 mb-3'><div class='flex-fill mw-100'>";
        self::showForContract($contract, $canedit);
        echo "</div><div class='flex-fill mw-100'>{$fees}</div></div>";
        echo $title;
    }

    /** « depuis le 01/11/2026 », « du 01/01/2026 au 31/10/2026 », « toujours » : les jours où un tarif s'applique. */
    public static function describeDates(?string $from, ?string $to): string {
        $from = ($from === null || $from === '') ? null : substr($from, 0, 10);
        $to   = ($to === null || $to === '') ? null : substr($to, 0, 10);
        if ($from === null && $to === null) {
            return __('toujours', 'printgestion');
        }
        if ($to === null) {
            return sprintf(__('depuis le %s', 'printgestion'), Html::convDate($from));
        }
        if ($from === null) {
            return sprintf(__('jusqu\'au %s', 'printgestion'), Html::convDate($to));
        }
        if ($to < $from) {
            return __('remplacé avant d\'avoir servi', 'printgestion');
        }
        return sprintf(__('du %1$s au %2$s', 'printgestion'), Html::convDate($from), Html::convDate($to));
    }

    /** Carte « Coût à la page » : les tarifs du contrat, celui en vigueur d'abord. */
    private static function showForContract(Contract $contract, bool $canedit): void {
        global $DB;

        $contracts_id = (int)$contract->getID();

        $rates = [];
        foreach ($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['contracts_id' => $contracts_id],
            'ORDER' => 'id ASC',
        ]) as $r) {
            $rates[] = $r;
        }
        // Tarif en vigueur d'abord, les anciens ensuite (du plus récent au plus ancien) : on lit ce qui s'applique.
        $today = date('Y-m-d');
        usort($rates, static function (array $a, array $b) use ($today): int {
            $rank = static fn(array $r): int => self::rowInForce($r, $today) ? 0 : 1;
            return [$rank($a), (string) ($b['date_start'] ?? ''), (int) $b['id']] <=> [$rank($b), (string) ($a['date_start'] ?? ''), (int) $a['id']];
        });

        echo "<div class='card h-100'>";
        echo "<div class='card-header'><h3 class='card-title mb-0'>"
            . __('Coût à la page', 'printgestion')
            . PluginPrintgestionUi::hint(__('Un nouveau tarif s\'applique à partir de la date choisie (le 1er du mois en cours par défaut) ; celui qu\'il remplace s\'arrête la veille et reste pour refacturer les périodes passées. Supprimer le dernier tarif rouvre celui qu\'il avait remplacé.', 'printgestion'))
            . "</h3></div>";
        echo "<div class='card-body'>";

        if ($canedit) {
            echo "<form method='post' action='" . PLUGIN_PRINTGESTION_WEBDIR . "/front/contractrate.form.php'>";
            // CSRF auto-injecté par Html::closeForm() en fin de form.
            echo Html::hidden('contracts_id', ['value' => $contracts_id]);
        }

        $columns = [
            'type'   => __('Type', 'printgestion'),
            'rate'   => __('Tarif (€/page)', 'printgestion'),
            'dates'  => __('Période', 'printgestion'),
            'active' => __('Actif', 'printgestion'),
        ];
        if ($canedit) $columns['action'] = __('Action', 'printgestion');

        $type_labels = [
            'nb'    => __('N&B', 'printgestion'),
            'color' => __('Couleur', 'printgestion'),
            'both'  => __('Les deux', 'printgestion'),
        ];
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

        // Toutes les cellules en HTML : la ligne de saisie y met ses champs. Texte échappé ici.
        $entries = [];
        if (empty($rates)) {
            // Ligne « Aucun tarif défini » sur toute la largeur, comme avant : jamais l'état vide du gabarit
            // (« No results found » sans en-tête, faute de lignes, pour qui ne peut pas éditer).
            $entries[] = [
                'type'         => "<div class='text-muted text-center'>" . $esc(__('Aucun tarif défini', 'printgestion')) . "</div>",
                'type_colspan' => count($columns),
            ];
        }

        foreach ($rates as $rate) {
            $id       = (int)$rate['id'];
            $in_force = self::rowInForce($rate, $today);
            $entry    = [
                'type'   => $esc($type_labels[$rate['type_cout']] ?? $rate['type_cout']),
                'rate'   => PluginPrintgestionBilling::formatRate((float) $rate['rate']),
                'dates'  => "<span class='" . ($in_force ? '' : 'text-muted') . "'>" . $esc(self::describeDates($rate['date_start'] ?? null, $rate['date_end'] ?? null)) . '</span>',
                // Badges clairs (texte foncé sur fond pâle) : lisibles quel que soit le thème.
                'active' => (int)$rate['actif'] === 1
                    ? '<span class="badge bg-green-lt">' . __('Oui', 'printgestion') . '</span>'
                    : '<span class="badge bg-secondary-lt">' . __('Non', 'printgestion') . '</span>',
            ];
            if ($canedit) {
                $entry['action'] = "<button type='submit' class='btn btn-sm btn-outline-danger' name='delete_rate' value='{$id}' "
                    . "onclick='return confirm(" . $esc(json_encode(__('Supprimer ce tarif ? Les périodes qu\'il couvrait seront recalculées avec le tarif d\'avant.', 'printgestion'), JSON_HEX_APOS | JSON_HEX_QUOT)) . ")'>"
                    . __('Supprimer', 'printgestion') . "</button>";
            }
            $entries[] = $entry;
        }

        if ($canedit) {
            // Ligne de saisie d'un tarif : mêmes champs type_cout, rate, actif et bouton add_rate qu'avant, plus la date.
            $entries[] = [
                'type'   => Dropdown::showFromArray('type_cout', $type_labels, ['value' => 'both', 'display' => false]),
                'rate'   => "<input type='number' step='0.000001' min='0' name='rate' value='0' class='form-control'>",
                'dates'  => "<div class='input-group flex-nowrap'><label class='input-group-text' for='pg-rate-from'>" . $esc(__('À partir du', 'printgestion'))
                    . "</label><input type='date' id='pg-rate-from' name='date_start' value='" . $esc(date('Y-m-01')) . "' class='form-control'></div>",
                'active' => Dropdown::showYesNo('actif', 1, -1, ['display' => false]),
                'action' => "<button type='submit' class='btn btn-sm btn-primary' name='add_rate' value='1'>"
                    . _x('button', 'Add') . "</button>",
            ];
        }

        // Champs et boutons du formulaire des tarifs, lus par front/contractrate.form.php : $massive à null.
        // data-pg-noclick : la ligne ne s'ouvre pas d'un clic, comme avant. mb-3 : la marge sous le tableau, que
        // le gabarit retire (mb-0) — dans le formulaire seulement : sans droit, le tableau était le dernier enfant
        // de la carte, sans marge (card-body > :last-child de Tabler), et mb-3 (!important) en ajouterait une.
        echo "<div" . ($canedit ? " class='mb-3'" : '') . " data-pg-noclick='1'>" . PluginPrintgestionUi::datatable(
            $columns,
            $entries,
            array_fill_keys(array_keys($columns), 'raw_html')
        ) . "</div>";
        if ($canedit) {
            Html::closeForm();
        }
        echo self::renderOwnRates($contracts_id);
        echo "</div></div>";
    }

    /** Ce qui met un contrat en cours, quelle que soit la raison (bulle de la fiche contrat et de l'onglet de l'imprimante). */
    public static function inForceHint(): string {
        return __('Pour l\'appliquer : vérifiez la date de début, la durée et la reconduction dans la fiche du contrat. Les périodes où il était en cours gardent ses tarifs.', 'printgestion');
    }

    /**
     * Imprimantes liées à un contrat, dans le périmètre de l'utilisateur : id => ['name', 'own' (null, ou son tarif propre du
     * jour, sinon le prochain prévu, avec ses propres dates)]. $own_only : celles qui en ont un ; un forfait seul
     * n'en est pas un.
     */
    private static function getLinkedPrinters(int $contracts_id, bool $own_only = false): array {
        global $DB;

        $out   = [];
        $today = date('Y-m-d');
        foreach ($DB->request([
            'SELECT'     => ['glpi_printers.id', 'glpi_printers.name'],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_contracts_items',
            'INNER JOIN' => [
                'glpi_printers' => [
                    'ON' => ['glpi_contracts_items' => 'items_id', 'glpi_printers' => 'id'],
                ],
            ],
            'WHERE'      => [
                'glpi_contracts_items.itemtype'     => 'Printer',
                'glpi_contracts_items.contracts_id' => $contracts_id,
                'glpi_printers.is_deleted'          => 0,
                'glpi_printers.is_template'         => 0,
            ] + PluginPrintgestionSecurity::getPrinterCriteria(),
            'ORDER'      => ['glpi_printers.name', 'glpi_printers.id'],
        ]) as $row) {
            $own      = null;
            $versions = PluginPrintgestionPrinterrate::getOverrideVersions((int) $row['id']);
            foreach ($versions === [] ? [] : array_merge([$today], PluginPrintgestionPrinterrate::boundaries((int) $row['id'], $today, '9999-12-31')) as $day) {
                $version = PluginPrintgestionPrinterrate::versionAt($versions, $day);
                if ($version['nb'] !== null || $version['color'] !== null) {
                    $own = array_merge($version, PluginPrintgestionPrinterrate::stretch($versions, ['nb', 'color'], $day));
                    break;
                }
            }
            if (!$own_only || $own !== null) {
                $out[(int) $row['id']] = ['name' => (string) $row['name'], 'own' => $own];
            }
        }
        return $out;
    }

    /**
     * Imprimantes liées qui n'utilisent pas le tarif du contrat (repliées), chacune avec un lien vers son onglet « Coût à
     * la page ». Mêmes conditions que cet onglet : module Coût à la page, droit Facturation, droit sur les imprimantes.
     */
    private static function renderOwnRates(int $contracts_id): string {
        if (!PluginPrintgestionConfig::isFeatureEnabled('cout') || !Session::haveRight('plugin_printgestion_billing', READ) || !Printer::canView()) {
            return '';
        }
        $printers = self::getLinkedPrinters($contracts_id, true);
        if ($printers === []) {
            return '';
        }
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rate    = static fn(?float $value): string => $value === null ? __('contrat', 'printgestion') : PluginPrintgestionBilling::formatRate($value);
        $entries = [];
        foreach (array_slice($printers, 0, self::OWN_RATES_SHOWN, true) as $id => $printer) {
            $url       = Printer::getFormURLWithID($id) . '&forcetab=' . urlencode('PluginPrintgestionPrinterCostsTab$1');
            $entries[] = [
                'name'  => "<a href='" . $esc($url) . "'>" . $esc($printer['name'] !== '' ? $printer['name'] : '#' . $id) . '</a>',
                'nb'    => $esc($rate($printer['own']['nb'])),
                'color' => $esc($rate($printer['own']['color'])),
                'dates' => $esc(self::describeDates($printer['own']['from'], $printer['own']['to'])),
            ];
        }
        $count = count($printers);
        $label = sprintf(_n('%d imprimante liée a son propre tarif', '%d imprimantes liées ont leur propre tarif', $count, 'printgestion'), $count);
        if ($count > self::OWN_RATES_SHOWN) {
            $label .= ' ' . sprintf(__('(les %d premières)', 'printgestion'), self::OWN_RATES_SHOWN);
        }
        return PluginPrintgestionUi::foldedNote($label, PluginPrintgestionUi::datatable([
            'name'  => __('Imprimante', 'printgestion'),
            'nb'    => __('N&B', 'printgestion'),
            'color' => __('Couleur', 'printgestion'),
            'dates' => __('Période', 'printgestion'),
        ], $entries, ['name' => 'raw_html', 'nb' => 'raw_html', 'color' => 'raw_html', 'dates' => 'raw_html']));
    }

    // ── Tarifs datés ──────────────────────────────────────────────────────────

    /** Une ligne de tarif s'applique-t-elle ce jour-là ? Dates vides : sans borne. */
    public static function rowInForce(array $row, string $date): bool {
        $from = substr((string) ($row['date_start'] ?? ''), 0, 10);
        $to   = substr((string) ($row['date_end'] ?? ''), 0, 10);
        return ($from === '' || $from <= $date) && ($to === '' || $to >= $date);
    }

    /**
     * Tarifs d'un contrat à partir de ses lignes actives : un tarif N&B ou couleur propre l'emporte, « Les deux » vaut
     * pour le type qui n'a pas de ligne propre. Un tarif propre à 0 € reste à 0 € : il n'est pas remplacé par « Les
     * deux » (un 0 voulu n'est pas un tarif manquant). Plusieurs lignes d'un même type : la dernière saisie.
     */
    public static function foldRates(array $rates): array {
        $own  = ['nb' => null, 'color' => null];
        $both = null;
        foreach ($rates as $row) {
            $rate = (float)$row['rate'];
            switch ($row['type_cout']) {
                case 'nb':
                    $own['nb'] = $rate;
                    break;
                case 'color':
                    $own['color'] = $rate;
                    break;
                case 'both':
                    $both = $rate;
                    break;
            }
        }
        return ['nb' => $own['nb'] ?? $both ?? 0.0, 'color' => $own['color'] ?? $both ?? 0.0];
    }

    /** Tarifs en vigueur le jour donné, à partir des lignes actives d'un contrat (dates comprises). */
    public static function ratesAt(array $rows, string $date): array {
        return self::foldRates(array_values(array_filter($rows, static fn(array $row) => self::rowInForce($row, $date))));
    }

    /** Jours de ]début, fin] où les tarifs d'un contrat changent : une période se coupe là pour être facturée juste. */
    public static function rateBoundaries(array $rows, string $start, string $end): array {
        $out = [];
        foreach ($rows as $row) {
            $from = substr((string) ($row['date_start'] ?? ''), 0, 10);
            $to   = substr((string) ($row['date_end'] ?? ''), 0, 10);
            foreach ([$from, $to !== '' ? date('Y-m-d', strtotime($to . ' +1 day')) : ''] as $day) {
                if ($day !== '' && $day > $start && $day <= $end) {
                    $out[$day] = $day;
                }
            }
        }
        sort($out);
        return array_values($out);
    }

    /** Lignes de tarif actives lues d'avance (preloadLinkedContracts) : contracts_id => lignes. */
    private static array $rates_preload = [];

    /**
     * Lignes de tarif actives de plusieurs contrats, dates comprises, en une requête par paquet de 1 000 :
     * contracts_id => lignes (ordre de saisie). Celles déjà lues d'avance ne sont pas relues.
     */
    public static function getRateRows(array $contracts_ids): array {
        global $DB;

        $ids     = array_values(array_unique(array_filter(array_map('intval', $contracts_ids), static fn(int $id) => $id > 0)));
        $out     = [];
        $missing = [];
        foreach ($ids as $id) {
            if (isset(self::$rates_preload[$id])) {
                $out[$id] = self::$rates_preload[$id];
            } else {
                $missing[] = $id;
                $out[$id]  = [];
            }
        }
        foreach (array_chunk($missing, 1000) as $chunk) {
            foreach ($DB->request([
                'FROM'  => self::getTable(),
                'WHERE' => ['contracts_id' => $chunk, 'actif' => 1],
                'ORDER' => ['contracts_id', 'id'],
            ]) as $row) {
                if ((int) ($row['actif'] ?? 1) === 1 && in_array((int) $row['contracts_id'], $chunk, true)) {
                    $out[(int) $row['contracts_id']][] = $row;
                }
            }
        }
        return $out;
    }

    /**
     * Récupère les tarifs actifs d'un contrat sous forme ['nb' => float, 'color' => float], ceux en vigueur le jour
     * donné (aujourd'hui par défaut). « both » vaut pour le type qui n'a pas de tarif propre.
     */
    public static function getRatesForContract(int $contracts_id, ?string $date = null): array {
        if ($contracts_id <= 0) {
            return ['nb' => 0.0, 'color' => 0.0];
        }
        return self::ratesAt(self::getRateRows([$contracts_id])[$contracts_id] ?? [], $date ?? date('Y-m-d'));
    }

    /**
     * Tarifs actifs de plusieurs contrats, en une requête (un écran sur tout le parc lisait les tarifs contrat par
     * contrat) : contracts_id => ['nb' => float, 'color' => float], mêmes règles que getRatesForContract().
     */
    public static function getRatesForContracts(array $contracts_ids, ?string $date = null): array {
        $out = [];
        foreach (self::getRateRows($contracts_ids) as $id => $rows) {
            $out[$id] = self::ratesAt($rows, $date ?? date('Y-m-d'));
        }
        return $out;
    }

    /**
     * Ce qu'ajouter un tarif change (règle sans base, testée seule). Ferme la veille ce qui est en vigueur ce jour-là
     * pour ce type (« Les deux » remplace aussi les tarifs N&B et couleur propres) ; s'arrête lui-même la veille d'un
     * tarif déjà prévu plus tard qui le remplacera : « Les deux » seulement par un « Les deux » à venir (un N&B à venir ne
     * remplace pas la couleur), N&B ou couleur par un tarif à venir du même type ou par un « Les deux ».
     *
     * @param array $rows lignes actives du contrat
     * @return array ['close' => [ids], 'end' => ?Y-m-d]
     */
    public static function planAdd(array $rows, string $type, string $from): array {
        $closes = $type === 'both' ? ['nb', 'color', 'both'] : [$type];
        $caps   = $type === 'both' ? ['both'] : [$type, 'both'];
        $out    = ['close' => [], 'end' => null];
        foreach ($rows as $row) {
            $start = substr((string) ($row['date_start'] ?? ''), 0, 10);
            if ($start !== '' && $start > $from) {
                if (in_array($row['type_cout'], $caps, true)) {
                    $limit      = date('Y-m-d', strtotime($start . ' -1 day'));
                    $out['end'] = $out['end'] === null ? $limit : min($out['end'], $limit);
                }
                continue;
            }
            // En vigueur ce jour-là : s'arrête la veille (un tarif qui commençait le même jour est ainsi remplacé
            // avant d'avoir servi, et revient si l'on supprime le nouveau).
            if (in_array($row['type_cout'], $closes, true) && self::rowInForce($row, $from)) {
                $out['close'][] = (int) $row['id'];
            }
        }
        return $out;
    }

    /**
     * Ce que supprimer un tarif change (règle sans base) : les tarifs qu'il avait arrêtés, et seulement eux (closed_by),
     * reprennent jusqu'à sa propre fin et passent à celui qui l'avait arrêté lui-même. Un tarif arrêté par un autre
     * reste arrêté : supprimer un N&B ne fait pas revenir l'ancien N&B qu'un « Les deux » a remplacé.
     *
     * @return array id => ['date_end' => ?Y-m-d, 'closed_by' => int]
     */
    public static function planDelete(array $rows, array $deleted): array {
        $out = [];
        foreach ($rows as $row) {
            if ((int) ($row['closed_by'] ?? 0) > 0 && (int) $row['closed_by'] === (int) $deleted['id']) {
                $out[(int) $row['id']] = [
                    'date_end'  => ($deleted['date_end'] ?? null) ?: null,
                    'closed_by' => (int) ($deleted['closed_by'] ?? 0),
                ];
            }
        }
        return $out;
    }

    /**
     * Ajoute un tarif applicable à partir d'une date (planAdd()) : le tarif remplacé s'arrête la veille et garde la
     * trace de celui qui l'a remplacé.
     *
     * @return int identifiant de la ligne ajoutée (0 : refusée)
     */
    public static function addRate(int $contracts_id, string $type, float $rate, int $actif, string $from): int {
        global $DB;

        $rows = $actif === 1
            ? iterator_to_array($DB->request(['FROM' => self::getTable(), 'WHERE' => ['contracts_id' => $contracts_id, 'actif' => 1]]), false)
            : [];
        $plan = $actif === 1 ? self::planAdd($rows, $type, $from) : ['close' => [], 'end' => null];
        $DB->insert(self::getTable(), PluginPrintgestionEntityscope::forContract($contracts_id) + [
            'contracts_id'  => $contracts_id,
            'type_cout'     => $type,
            'rate'          => $rate,
            'actif'         => $actif,
            'date_start'    => $from,
            'date_end'      => $plan['end'],
            'date_creation' => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $DB->insertId();
        if ($id > 0 && $plan['close'] !== []) {
            $DB->update(self::getTable(), ['date_end' => date('Y-m-d', strtotime($from . ' -1 day')), 'closed_by' => $id], ['id' => $plan['close']]);
        }
        self::$rates_preload = [];
        return $id;
    }

    /**
     * Supprime un tarif (planDelete()) : ceux qu'il avait arrêtés reprennent jusqu'à sa propre fin — supprimer une
     * saisie erronée remet le tarif d'avant, sans trou.
     *
     * @return bool vrai si une ligne de ce contrat a été supprimée
     */
    public static function deleteRate(int $contracts_id, int $rate_id): bool {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $rate_id, 'contracts_id' => $contracts_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return false;
        }
        $DB->delete(self::getTable(), ['id' => $rate_id, 'contracts_id' => $contracts_id]);
        $rows = iterator_to_array($DB->request(['FROM' => self::getTable(), 'WHERE' => ['contracts_id' => $contracts_id, 'closed_by' => $rate_id]]), false);
        foreach (self::planDelete($rows, $row) as $id => $update) {
            $DB->update(self::getTable(), $update, ['id' => $id]);
        }
        self::$rates_preload = [];
        return true;
    }

    // ── Contrat de la période ─────────────────────────────────────────────────

    /** Un contrat est-il en cours ce jour-là ? Même règle que notInForceReason(), sans libellé. */
    public static function isInForce(array $contract, string $date): bool {
        $begin = substr((string) ($contract['begin_date'] ?? ''), 0, 10);
        if ($begin === '' || $begin > $date) {
            return false;
        }
        if ((int) ($contract['renewal'] ?? 0) === self::renewalTacit()) {
            return true;
        }
        $duration = (int) ($contract['duration'] ?? 0);
        return $duration > 0 && self::contractEndDate($begin, $duration) > $date;
    }

    /** Valeur de la reconduction tacite : constante native de Contract (1 dans GLPI 11 et 12), 1 hors GLPI (tests). */
    private static function renewalTacit(): int {
        return class_exists('Contract') && defined('Contract::RENEWAL_TACIT') ? (int) Contract::RENEWAL_TACIT : 1;
    }

    /**
     * Jours où un contrat est en cours, bornés à la période : [premier, dernier], null s'il ne l'est aucun jour. Fin
     * d'un contrat : la veille de début + durée (le jour de fin calculé par GLPI n'est plus couvert).
     */
    public static function inForceSpan(array $contract, string $start, string $end): ?array {
        $begin = substr((string) ($contract['begin_date'] ?? ''), 0, 10);
        if ($begin === '' || $begin > $end) {
            return null;
        }
        $first = max($begin, $start);
        if ((int) ($contract['renewal'] ?? 0) === self::renewalTacit()) {
            return [$first, $end];
        }
        $duration = (int) ($contract['duration'] ?? 0);
        if ($duration <= 0) {
            return null;
        }
        $last = min($end, date('Y-m-d', strtotime(self::contractEndDate($begin, $duration) . ' -1 day')));
        return $last >= $first ? [$first, $last] : null;
    }

    /**
     * Contrat d'une imprimante pour une période (règle sans base, testée seule) : celui en cours le dernier jour, sinon
     * le dernier à avoir été en cours pendant la période. Entre plusieurs, un contrat qui a des tarifs sur la période
     * l'emporte sur un contrat plus récent qui n'en a pas ; à égalité, le plus récemment commencé. Un contrat choisi pour
     * l'imprimante passe avant, s'il est parmi eux, en cours le dernier jour et a un tarif ; sinon, le choix automatique.
     *
     * @param array $linked contrats liés, du plus récemment commencé au plus ancien (getLinkedContracts())
     * @param array $rated  contracts_id => true : contrats qui ont un tarif actif sur la période
     * @param int   $chosen contrat choisi pour l'imprimante (PluginPrintgestionPrinterrate), 0 : aucun
     */
    public static function chooseContract(array $linked, array $rated, string $start, string $end, int $chosen = 0): int {
        foreach ($chosen > 0 && isset($rated[$chosen]) ? $linked : [] as $contract) {
            if ((int) $contract['id'] === $chosen && self::isInForce($contract, $end)) {
                return $chosen;
            }
        }
        $pick = static function (array $candidates) use ($rated): int {
            foreach ($candidates as $contract) {
                if (isset($rated[(int) $contract['id']])) {
                    return (int) $contract['id'];
                }
            }
            return $candidates === [] ? 0 : (int) $candidates[0]['id'];
        };
        $at_end = array_values(array_filter($linked, static fn(array $c) => self::isInForce($c, $end)));
        if ($at_end !== []) {
            return $pick($at_end);
        }
        $during = [];
        foreach ($linked as $rank => $contract) {
            $span = self::inForceSpan($contract, $start, $end);
            if ($span !== null) {
                $during[] = ['last' => $span[1], 'rank' => $rank, 'contract' => $contract];
            }
        }
        // Le dernier en cours d'abord ; à égalité, l'ordre de getLinkedContracts() (le plus récemment commencé).
        usort($during, static fn(array $a, array $b) => [$b['last'], $a['rank']] <=> [$a['last'], $b['rank']]);
        return $pick(array_column($during, 'contract'));
    }

    /**
     * ID du contrat lié à une imprimante pour une période (par défaut : aujourd'hui) — voir chooseContract(). 0 si
     * aucun contrat n'est en cours sur la période : un contrat terminé avant n'est plus retenu (voir notInForceReason()).
     * Parmi les mêmes contrats que la Facturation (candidates()) : jamais celui d'un autre client tant qu'il y en a un visible.
     *
     * @param ?int $entities_id entité de l'imprimante ; null : lue ici, à donner dans une boucle
     */
    public static function getContractIdForPrinter(int $printers_id, ?string $start = null, ?string $end = null, ?int $entities_id = null): int {
        global $DB;

        $end           = $end ?? date('Y-m-d');
        $start         = $start ?? $end;
        $entities_id ??= $DB->request(['SELECT' => ['entities_id'], 'FROM' => 'glpi_printers', 'WHERE' => ['id' => $printers_id]])->current()['entities_id'] ?? null;
        $linked        = $entities_id === null ? self::getLinkedContracts($printers_id) : self::candidates($printers_id, (int) $entities_id)['contracts'];
        if ($linked === []) {
            return 0;
        }
        $rated = [];
        foreach (self::getRateRows(array_column($linked, 'id')) as $contracts_id => $rows) {
            foreach ($rows as $row) {
                $from = substr((string) ($row['date_start'] ?? ''), 0, 10);
                $to   = substr((string) ($row['date_end'] ?? ''), 0, 10);
                if (($from === '' || $from <= $end) && ($to === '' || $to >= $start)) {
                    $rated[(int) $contracts_id] = true;
                    break;
                }
            }
        }
        return self::chooseContract($linked, $rated, $start, $end, (int) PluginPrintgestionPrinterrate::overrideAt($printers_id, $end)['contract']);
    }

    /**
     * Contrats que la Facturation peut prendre pour une imprimante : ceux visibles depuis son entité. Aucun : les contrats
     * liés quand même, et 'other' vrai (imprimante transférée avec son contrat), que la Facturation signale.
     *
     * @return array ['contracts' => array, 'other' => bool]
     */
    private static function candidates(int $printers_id, int $entities_id): array {
        $linked = self::getLinkedContracts($printers_id);
        if ($linked === []) {
            return ['contracts' => [], 'other' => false];
        }
        $parents = self::$parents_preload[$entities_id] ?? array_map('intval', getAncestorsOf('glpi_entities', $entities_id));
        if (self::$linked_preload !== []) {
            self::$parents_preload[$entities_id] = $parents;
        }
        $visible = self::visibleFrom($linked, $entities_id, $parents);
        return $visible !== [] ? ['contracts' => $visible, 'other' => false] : ['contracts' => $linked, 'other' => true];
    }

    /** Contrats que la Facturation peut prendre pour une imprimante (candidates()), sans dire s'ils sont d'une autre entité. */
    public static function visibleContracts(int $printers_id, int $entities_id): array {
        return self::candidates($printers_id, $entities_id)['contracts'];
    }

    /** Type (nb ou color) que le contrat n'a pas ce jour-là, alors qu'il a l'autre ; vide s'il a les deux, ou aucun. */
    private static function missingType(array $rows, string $date): array {
        $types   = array_column(array_filter($rows, static fn(array $row): bool => self::rowInForce($row, $date)), 'type_cout');
        $missing = in_array('both', $types, true) ? [] : array_values(array_diff(['nb', 'color'], $types));
        return count($missing) === 1 ? $missing : [];
    }

    /**
     * Contrats en cours un jour donné, parmi lesquels choisir celui du coût à la page ; le premier est celui du choix
     * automatique. Un contrat sans tarif ('rated' faux) est montré, mais ne se choisit pas : il mettrait les pages à 0 €.
     *
     * @return array id => ['name' => string, 'rated' => bool, 'nb' => float, 'color' => float, 'missing' => string[]]
     */
    public static function choicesFor(int $printers_id, int $entities_id, string $date): array {
        ['contracts' => $contracts, 'other' => $other] = self::candidates($printers_id, $entities_id);
        $contracts = array_filter($contracts, static fn(array $contract): bool => self::isInForce($contract, $date));
        $rows      = $contracts === [] ? [] : self::getRateRows(array_column($contracts, 'id'));
        $rated     = self::ratedOn($rows, $date);
        $out       = [];
        foreach ([true, false] as $with_rate) {
            foreach ($contracts as $contract) {
                $id = (int) $contract['id'];
                if (isset($rated[$id]) === $with_rate) {
                    $out[$id] = ['name' => $other ? self::shownName($contract) : self::nameOf($contract), 'rated' => $with_rate, 'missing' => self::missingType($rows[$id] ?? [], $date)]
                        + self::ratesAt($rows[$id] ?? [], $date);
                }
            }
        }
        // Deux contrats du même nom : leur numéro les distingue.
        $same = array_count_values(array_column($out, 'name'));
        foreach ($out as $id => $choice) {
            $out[$id]['name'] .= $same[$choice['name']] > 1 ? ' (#' . $id . ')' : '';
        }
        return $out;
    }

    /** Noms des contrats liés à une imprimante (id => nom) ; un contrat d'une autre entité, seulement si l'utilisateur la voit. */
    public static function linkedNames(int $printers_id, int $entities_id): array {
        ['contracts' => $contracts, 'other' => $other] = self::candidates($printers_id, $entities_id);
        $out = [];
        foreach (self::getLinkedContracts($printers_id) as $contract) {
            $out[(int) $contract['id']] = self::shownName($contract);
        }
        foreach ($other ? [] : $contracts as $contract) {
            $out[(int) $contract['id']] = self::nameOf($contract);
        }
        return $out;
    }

    /**
     * Tarif du contrat d'une imprimante un jour donné, choisi comme dans la Facturation (contrats visibles depuis son
     * entité, en cours ce jour-là, un contrat avec tarif d'abord), et sinon la raison pour laquelle il n'y en a pas.
     *
     * @return array state    : 'ok', 'no_rate' (contrat en cours, aucun tarif), 'not_in_force' (contrats liés, aucun en
     *                          cours) ou 'none' (aucun contrat lié) ;
     *               contracts : id => ['name', 'reason'], le contrat retenu, ou ceux qui ne sont pas en cours et pourquoi ;
     *               nb, color : tarifs du contrat (0 sans tarif) ;
     *               missing   : seulement si le contrat a un tarif pour un seul type : celui qui n'en a pas (['color']) ;
     *               other     : true, seulement quand aucun contrat n'est visible depuis l'entité de l'imprimante ;
     *               running   : nombre de contrats en cours, seulement s'il y en a plusieurs ;
     *               chosen    : seulement si un contrat est choisi : ['name', 'reason'], reason vide quand il s'applique, sinon
     *                          pourquoi le choix automatique le remplace
     */
    public static function explainForPrinter(int $printers_id, int $entities_id, ?string $date = null, int $chosen = 0): array {
        $date = $date ?? date('Y-m-d');
        $out  = ['state' => 'none', 'contracts' => [], 'nb' => 0.0, 'color' => 0.0];
        ['contracts' => $visible, 'other' => $other] = self::candidates($printers_id, $entities_id);
        if ($visible === []) {
            return $out;
        }
        if ($other) {
            $out['other'] = true;
        }
        $rows    = self::getRateRows(array_column($visible, 'id'));
        $rated   = self::ratedOn($rows, $date);
        $id      = self::chooseContract($visible, $rated, $date, $date, $chosen);
        $running = count(array_filter($visible, static fn(array $contract): bool => self::isInForce($contract, $date)));
        if ($running > 1) {
            $out['running'] = $running;
        }
        $name    = static fn(array $contract): string => $other ? self::shownName($contract) : self::nameOf($contract);
        if ($chosen > 0) {
            $out['chosen'] = ['name' => self::linkedNames($printers_id, $entities_id)[$chosen] ?? '#' . $chosen, 'reason' => ''];
            if ($id !== $chosen) {
                $found                   = array_column($visible, null, 'id')[$chosen] ?? null;
                $linked                  = in_array($chosen, array_map('intval', array_column(self::getLinkedContracts($printers_id), 'id')), true);
                $out['chosen']['reason'] = match (true) {
                    $found !== null => self::notInForceReason($found, $date) ?: __('pas de tarif en vigueur', 'printgestion'),
                    $linked         => __('contrat d\'une autre entité', 'printgestion'),
                    default         => __('plus lié à cette imprimante', 'printgestion'),
                };
            }
        }
        foreach ($visible as $contract) {
            if ($id === 0) {
                $out['contracts'][(int) $contract['id']] = ['name' => $name($contract), 'reason' => self::notInForceReason($contract, $date)];
            } elseif ((int) $contract['id'] === $id) {
                $out['contracts'][$id] = ['name' => $name($contract), 'reason' => ''];
            }
        }
        if ($id === 0) {
            $out['state'] = 'not_in_force';
            return $out;
        }
        $out['state'] = isset($rated[$id]) ? 'ok' : 'no_rate';
        $missing      = self::missingType($rows[$id] ?? [], $date);
        if ($missing !== []) {
            $out['missing'] = $missing;
        }
        return self::ratesAt($rows[$id] ?? [], $date) + $out;
    }

    /** Nom d'un contrat, son numéro s'il n'en a pas. */
    private static function nameOf(array $contract): string {
        return trim((string) $contract['name']) !== '' ? (string) $contract['name'] : '#' . (int) $contract['id'];
    }

    /** Nom d'un contrat d'une autre entité que l'imprimante : jamais celui d'un client que l'utilisateur ne voit pas. */
    public static function shownName(array $contract): string {
        return Session::haveAccessToEntity((int) $contract['entities_id'], !empty($contract['is_recursive']))
            ? self::nameOf($contract)
            : __('contrat d\'une autre entité', 'printgestion');
    }

    /** Contrats (ni supprimés ni modèles) liés à une imprimante, du plus récemment commencé au plus ancien. */
    public static function getLinked(int $printers_id): array {
        return self::getLinkedContracts($printers_id);
    }

    /**
     * Jours de ]début, fin] où un contrat commence ou cesse d'être en cours (renouvellement saisi comme un nouveau
     * contrat, contrat terminé) : la période se coupe là, chaque partie est facturée au contrat de ses jours.
     */
    public static function contractBoundaries(array $contracts, string $start, string $end): array {
        $out = [];
        foreach ($contracts as $contract) {
            $begin = substr((string) ($contract['begin_date'] ?? ''), 0, 10);
            if ($begin === '') {
                continue;
            }
            $days = [$begin];
            if ((int) ($contract['renewal'] ?? 0) !== self::renewalTacit() && (int) ($contract['duration'] ?? 0) > 0) {
                $days[] = self::contractEndDate($begin, (int) $contract['duration']);
            }
            foreach ($days as $day) {
                if ($day > $start && $day <= $end) {
                    $out[$day] = $day;
                }
            }
        }
        sort($out);
        return array_values($out);
    }

    /**
     * Contrats visibles depuis une entité, comme dans GLPI : ceux de l'entité, et ceux d'une entité parente déclarés
     * récursifs. $ancestors : entités parentes (getAncestorsOf()). Un contrat sans entité connue reste visible.
     */
    public static function visibleFrom(array $contracts, int $entities_id, array $ancestors): array {
        $parents = array_fill_keys(array_map('intval', $ancestors), true);
        return array_values(array_filter($contracts, static function (array $contract) use ($entities_id, $parents): bool {
            if (!array_key_exists('entities_id', $contract)) {
                return true;
            }
            $entity = (int) $contract['entities_id'];
            return $entity === $entities_id || (!empty($contract['is_recursive']) && isset($parents[$entity]));
        }));
    }

    /** Contrats qui ont au moins un tarif actif en vigueur le jour donné : contracts_id => true. */
    public static function ratedOn(array $rate_rows, string $date): array {
        $out = [];
        foreach ($rate_rows as $contracts_id => $rows) {
            foreach ($rows as $row) {
                if (self::rowInForce($row, $date)) {
                    $out[(int) $contracts_id] = true;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Jours de la période où au moins un contrat lié à l'imprimante est en cours ([premier, dernier] par contrat), pour
     * le prorata du forfait d'une imprimante ; null si l'imprimante n'est liée à aucun contrat (le prix vaut alors toute la période).
     */
    public static function getInForceIntervals(int $printers_id, string $start, string $end): ?array {
        $linked = self::getLinkedContracts($printers_id);
        if ($linked === []) {
            return null;
        }
        $out = [];
        foreach ($linked as $contract) {
            $span = self::inForceSpan($contract, $start, $end);
            if ($span !== null) {
                $out[] = $span;
            }
        }
        return $out;
    }

    /**
     * Couverture des consommables d'une imprimante, pour une ligne de commande.
     *
     * SOUS CONTRAT : un contrat en cours lié à l'imprimante a un type natif paramétré
     * « consommables inclus » (configuration) ; si plusieurs, le plus récemment
     * commencé est retenu. HORS CONTRAT dans tous les autres cas, y compris quand aucun
     * type n'est paramétré : le doute ne produit jamais un prix à 0.
     *
     * @return array ['under_contract' => bool,
     *                'contracts_id'   => int (contrat retenu, 0 hors contrat),
     *                'contract_name'  => string,
     *                'message'        => string (motif lisible, texte brut)]
     */
    public static function getConsumablesCoverage(int $printers_id): array {
        $out = ['under_contract' => false, 'contracts_id' => 0, 'contract_name' => '', 'message' => ''];

        $types = PluginPrintgestionConfig::getConsumablesContractTypes();
        if (empty($types)) {
            $out['message'] = __('Hors contrat : aucun type de contrat « consommables inclus » n\'est paramétré (Configuration → Print Gestion).', 'printgestion');
            return $out;
        }

        $today          = date('Y-m-d');
        $linked         = self::getLinkedContracts($printers_id);
        $covering_ended = null;
        $other_in_force = null;
        foreach ($linked as $contract) {
            $reason = self::notInForceReason($contract, $today);
            $covers = in_array((int)$contract['contracttypes_id'], $types, true);
            if ($covers && $reason === '') {
                return [
                    'under_contract' => true,
                    'contracts_id'   => (int)$contract['id'],
                    'contract_name'  => (string)$contract['name'],
                    'message'        => sprintf(__('Sous contrat : « %s ».', 'printgestion'), (string)$contract['name']),
                ];
            }
            if ($covers && $covering_ended === null) {
                $covering_ended = [$contract, $reason];
            } elseif (!$covers && $reason === '' && $other_in_force === null) {
                $other_in_force = $contract;
            }
        }

        if ($covering_ended !== null) {
            $out['message'] = sprintf(
                __('Hors contrat : le contrat « %1$s » n\'est pas en cours (%2$s).', 'printgestion'),
                (string)$covering_ended[0]['name'],
                $covering_ended[1]
            );
        } elseif ($other_in_force !== null) {
            $out['message'] = sprintf(
                __('Hors contrat : le contrat en cours « %s » n\'a pas un type « consommables inclus ».', 'printgestion'),
                (string)$other_in_force['name']
            );
        } elseif (empty($linked)) {
            $out['message'] = __('Hors contrat : aucun contrat lié à l\'imprimante.', 'printgestion');
        } else {
            $out['message'] = __('Hors contrat : aucun contrat en cours lié à l\'imprimante.', 'printgestion');
        }
        return $out;
    }

    /**
     * Contrats (ni supprimés ni modèles) liés à une imprimante, du plus récemment
     * commencé au plus ancien ; date de début absente en dernier.
     */
    /** Contrats liés lus d'avance pour un lot d'imprimantes (preloadLinkedContracts) : printers_id => lignes. */
    private static array $linked_preload = [];

    /** Entités parentes déjà lues pendant ce lot : entities_id => ids. */
    private static array $parents_preload = [];

    /**
     * Lit d'avance les contrats liés d'un lot d'imprimantes, une requête par paquet de 500 au lieu d'une par
     * imprimante (écran Facturation), et les tarifs de ces contrats. Mêmes lignes, même ordre que
     * getLinkedContracts(). À vider après usage (clearLinkedContracts) : un contrat lié ensuite dans la même requête ne
     * serait pas vu.
     */
    public static function preloadLinkedContracts(array $printer_ids): void {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids), static fn(int $id) => $id > 0)));
        $contracts = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            foreach ($chunk as $id) {
                self::$linked_preload[$id] = [];
            }
            foreach ($DB->request([
                'SELECT'     => ['ci.items_id', 'c.id', 'c.name', 'c.contracttypes_id', 'c.begin_date', 'c.duration', 'c.renewal', 'c.entities_id', 'c.is_recursive'],
                'FROM'       => 'glpi_contracts_items AS ci',
                'INNER JOIN' => [
                    'glpi_contracts AS c' => [
                        'ON' => ['ci' => 'contracts_id', 'c' => 'id'],
                    ],
                ],
                'WHERE'      => [
                    'ci.items_id'   => $chunk,
                    'ci.itemtype'   => 'Printer',
                    'c.is_deleted'  => 0,
                    'c.is_template' => 0,
                ],
                'ORDER'      => ['c.begin_date DESC', 'c.id DESC'],
            ]) as $row) {
                $printers_id = (int) $row['items_id'];
                if (!in_array($printers_id, $chunk, true)) {
                    continue;
                }
                unset($row['items_id']);
                self::$linked_preload[$printers_id][] = $row;
                $contracts[(int) $row['id']] = (int) $row['id'];
            }
        }
        // Tarifs de ces contrats, lus une fois : le choix du contrat (tarifs sur la période) n'interroge plus la base.
        $rows = self::getRateRows(array_values($contracts));
        foreach ($rows as $contracts_id => $list) {
            self::$rates_preload[$contracts_id] = $list;
        }
    }

    /**
     * Contrats dont des imprimantes ont été retirées depuis le début d'une période. GLPI efface le lien : c'est l'historique du
     * contrat qui le dit, en une requête pour tout le parc. Un lien retiré le jour où il a été mis (erreur de saisie) ne compte pas.
     * Un transfert efface le lien sans rien y écrire : voir PluginPrintgestionContractfee::endLostLinks().
     *
     * @param array $changes changements d'entité des imprimantes depuis ce début (PluginPrintgestionBilling::getEntityChanges())
     * @return array printers_id => contrats (lignes de getLinkedContracts(), même ordre), 'left' : jour du retrait
     */
    public static function leftContracts(array $printer_ids, string $start, array $changes = []): array {
        global $DB;

        $wanted = array_fill_keys(array_map('intval', $printer_ids), true);
        $linked = static fn(int $id, int $printers_id): bool => in_array($id, array_map('intval', array_column(self::getLinkedContracts($printers_id), 'id')), true);
        $parse  = static fn($value): int => preg_match('/\((\d+)\)\s*$/', (string) $value, $m) ? (int) $m[1] : 0;
        $where  = ['itemtype' => 'Contract', 'itemtype_link' => 'Printer'];
        $left   = [];
        $out    = [];
        try {
            foreach ($DB->request(['SELECT' => ['items_id', 'old_value'], 'FROM' => 'glpi_logs',
                'WHERE' => $where + ['linked_action' => Log::HISTORY_DEL_RELATION, 'date_mod' => ['>=', $start . ' 00:00:00']]]) as $row) {
                $printers_id = $parse($row['old_value'] ?? '');
                if (isset($wanted[$printers_id])) {
                    $left[(int) $row['items_id']][$printers_id] = [];
                }
            }
            foreach (array_chunk(array_keys(array_intersect_key($changes, $wanted)), 100) as $chunk) {
                foreach ($DB->request(['SELECT' => ['items_id', 'new_value'], 'FROM' => 'glpi_logs', 'WHERE' => $where + ['linked_action' => Log::HISTORY_ADD_RELATION,
                    'OR' => array_map(static fn(int $id): array => ['new_value' => ['LIKE', '%(' . $id . ')']], $chunk)]]) as $row) {
                    $printers_id = $parse($row['new_value'] ?? '');
                    if (in_array($printers_id, $chunk, true)) {
                        $left[(int) $row['items_id']][$printers_id] = [];
                    }
                }
            }
            foreach (array_chunk(array_keys($left), 500) as $chunk) {
                foreach ($DB->request(['SELECT' => ['items_id', 'date_mod', 'linked_action', 'old_value', 'new_value'], 'FROM' => 'glpi_logs',
                    'WHERE' => $where + ['items_id' => $chunk, 'linked_action' => [Log::HISTORY_ADD_RELATION, Log::HISTORY_DEL_RELATION]], 'ORDER' => ['date_mod', 'id']]) as $row) {
                    $added       = (int) $row['linked_action'] === Log::HISTORY_ADD_RELATION;
                    $printers_id = $parse($row[$added ? 'new_value' : 'old_value'] ?? '');
                    if (isset($left[(int) $row['items_id']][$printers_id])) {
                        $left[(int) $row['items_id']][$printers_id][] = [substr((string) $row['date_mod'], 0, 10), $added, (string) $row['date_mod']];
                    }
                }
                $left = PluginPrintgestionContractfee::endLostLinks($left, $linked);
                foreach ($DB->request(['SELECT' => ['id', 'name', 'contracttypes_id', 'begin_date', 'duration', 'renewal', 'entities_id', 'is_recursive'], 'FROM' => 'glpi_contracts',
                    'WHERE' => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0]]) as $contract) {
                    foreach ($left[(int) $contract['id']] ?? [] as $printers_id => $moves) {
                        $spans = array_filter(PluginPrintgestionContractfee::linkedSpans($moves, false), static fn(array $span): bool => $span[0] < $span[1]);
                        $day   = $spans === [] ? '' : end($spans)[1];
                        // Toujours lié (retiré puis remis) : le lien d'aujourd'hui suffit. Retiré le premier jour : le relevé de ce jour-là lui revient.
                        if ($day >= $start && !$linked((int) $contract['id'], $printers_id)) {
                            $out[$printers_id][] = $contract + ['left' => $day];
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('facturation', 'Historique des contrats illisible : une imprimante retirée de son contrat n\'est plus comptée.', $e);
            return [];
        }
        return array_map(static function (array $contracts): array {
            usort($contracts, static fn(array $a, array $b): int => [(string) $b['begin_date'], (int) $b['id']] <=> [(string) $a['begin_date'], (int) $a['id']]);
            return $contracts;
        }, $out);
    }

    /** Oublie les contrats et les tarifs lus d'avance (fin du calcul qui les a demandés). */
    public static function clearLinkedContracts(): void {
        self::$linked_preload  = [];
        self::$parents_preload = [];
        self::$rates_preload   = [];
    }

    private static function getLinkedContracts(int $printers_id): array {
        global $DB;

        if ($printers_id <= 0) {
            return [];
        }
        if (isset(self::$linked_preload[$printers_id])) {
            return self::$linked_preload[$printers_id];
        }

        $out = [];
        foreach ($DB->request([
            'SELECT'     => ['c.id', 'c.name', 'c.contracttypes_id', 'c.begin_date', 'c.duration', 'c.renewal', 'c.entities_id', 'c.is_recursive'],
            'FROM'       => 'glpi_contracts_items AS ci',
            'INNER JOIN' => [
                'glpi_contracts AS c' => [
                    'ON' => ['ci' => 'contracts_id', 'c' => 'id'],
                ],
            ],
            'WHERE'      => [
                'ci.items_id'   => $printers_id,
                'ci.itemtype'   => 'Printer',
                'c.is_deleted'  => 0,
                'c.is_template' => 0,
            ],
            'ORDER'      => ['c.begin_date DESC', 'c.id DESC'],
        ]) as $row) {
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Motif pour lequel un contrat n'est pas en cours à la date donnée, chaîne vide
     * s'il l'est. Règle alignée sur Contract::getNotExpiredCriteria() du cœur GLPI, avec
     * en plus la date de début : début renseigné et atteint, puis reconduction tacite ou
     * fin (début + durée en mois) strictement postérieure à la date. Sans durée et sans
     * reconduction tacite, GLPI considère le contrat expiré : il n'est pas en cours.
     */
    private static function notInForceReason(array $contract, string $today): string {
        $begin = substr((string)($contract['begin_date'] ?? ''), 0, 10);
        if ($begin === '') {
            return __('date de début non renseignée', 'printgestion');
        }
        if ($begin > $today) {
            return sprintf(__('commence le %s', 'printgestion'), Html::convDate($begin));
        }
        if ((int)$contract['renewal'] === Contract::RENEWAL_TACIT) {
            return '';
        }
        $duration = (int)$contract['duration'];
        if ($duration <= 0) {
            return __('sans durée ni reconduction tacite', 'printgestion');
        }
        $end = self::contractEndDate($begin, $duration);
        if ($end <= $today) {
            // Dernier jour couvert, la veille : la date de fin que GLPI affiche (Infocom::getWarrantyExpir()).
            return sprintf(__('terminé le %s', 'printgestion'), Html::convDate(date('Y-m-d', strtotime($end . ' -1 day'))));
        }
        return '';
    }

    /**
     * Fin d'un contrat : début + durée en mois, jour ramené au dernier jour du mois si
     * besoin — même calcul que DATE_ADD(… INTERVAL n MONTH) utilisé par GLPI.
     */
    private static function contractEndDate(string $begin_date, int $months): string {
        $begin  = new DateTimeImmutable($begin_date);
        $target = $begin->modify('first day of this month')->modify('+' . $months . ' months');
        $day    = min((int)$begin->format('j'), (int)$target->format('t'));
        return $target->setDate((int)$target->format('Y'), (int)$target->format('n'), $day)->format('Y-m-d');
    }

    static function install(Migration $migration) {
        // Table créée par le schéma versionné (PluginPrintgestionSchema)
        return true;
    }

    static function uninstall(Migration $migration) {
        // Table supprimée dans PluginPrintgestionConfig::uninstall()
        return true;
    }
}
