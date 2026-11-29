<?php
/**
 * PluginPrintgestionPrinterCostsTab — Point 2 : onglet "Coût à la page" sur fiche imprimante.
 * Lit glpi_printerlogs (itemtype='Printer', items_id=printer_id).
 * Prix et coûts : droit du module Coût à la page (facturation, commerciaux), jamais le seul droit
 * de lecture des imprimantes. Les seuils d'alerte ont leur propre onglet (PrinterThresholdsTab).
 *
 * L'onglet montre exactement la ligne de la Facturation (PluginPrintgestionBilling::computeForPeriod(), filtrée sur
 * l'imprimante) : mêmes pages, mêmes tarifs, mêmes signalements. Une période coupée (changement de client, de tarif)
 * y montre chacune de ses parties.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterCostsTab extends CommonGLPI {

    static string $rightname = 'plugin_printgestion_billing';

    /** Jours lus après la période pour juger son dernier relevé (relevés qui le démentent ou le confirment). */
    const LOOKAHEAD_DAYS = 31;

    static function getTypeName($nb = 0) {
        return __('Coût à la page', 'printgestion');
    }

    /**
     * Icône de l'onglet. Onglet « Coût à la page » de la fiche Imprimante : ce qu'elle coûte.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui vaut « fa-empty-icon » et que
     * createTabEntry() remplace alors par rien.
     */
    static function getIcon() {
        return 'ti ti-coin';
    }

    function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) {
        if ($item instanceof Printer && self::canViewCosts($item)) {
            return self::createTabEntry(__('Coût à la page', 'printgestion'));
        }
        return '';
    }

    static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
        // Contenu joignable par l'URL de l'onglet : module, droit et accès à l'imprimante revérifiés.
        if (!$item instanceof Printer || !self::canViewCosts($item)) {
            return false;
        }
        self::showCostTab($item);
        return true;
    }

    /** Module Coût à la page actif, droit Facturation en lecture, imprimante visible. */
    public static function canViewCosts(Printer $printer): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('cout')
            && Session::haveRight(self::$rightname, READ)
            && $printer->canViewItem();
    }

    /**
     * Tarif propre à l'imprimante (PluginPrintgestionPrinterrate) : prioritaire sur celui du contrat, type par type ;
     * un champ vide garde le tarif du contrat. Prix du contrat : forfait mensuel en plus des pages (Easy Print), vide
     * s'il n'y en a pas. Applicable à partir d'une date (le 1er du mois en cours par défaut) : le tarif d'avant reste
     * celui des jours d'avant. Formulaire pour qui peut modifier les tarifs et l'imprimante.
     */
    private static function showRateForm(Printer $printer): void {
        if (!PluginPrintgestionPrinterrate::canEditFor($printer)) {
            return;
        }
        $esc      = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $own      = PluginPrintgestionPrinterrate::getOverride((int) $printer->getID());
        $contract = PluginPrintgestionContractrate::getRatesForContract(PluginPrintgestionContractrate::getContractIdForPrinter((int) $printer->getID()));
        $value    = static fn(?float $rate) => $rate === null ? '' : rtrim(rtrim(number_format($rate, 6, ',', ''), '0'), ',');

        echo "<form method='post' action='" . $esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/printerrate.form.php') . "' class='border-top pt-3 mt-3'>";
        echo "<div class='fw-bold mb-1'><i class='ti ti-coin me-1'></i>" . $esc(__('Tarif propre à cette imprimante', 'printgestion'))
            . PluginPrintgestionUi::hint(sprintf(
                __('Prioritaire sur le tarif du contrat (N&B %1$s/page, couleur %2$s/page). Laisser un champ vide pour garder le tarif du contrat. Prix du contrat : forfait mensuel facturé en plus des pages (Easy Print par exemple), vide s\'il n\'y en a pas. Le nouveau tarif vaut à partir de la date choisie ; l\'ancien reste celui des jours d\'avant.', 'printgestion'),
                PluginPrintgestionBilling::formatRate((float) $contract['nb']),
                PluginPrintgestionBilling::formatRate((float) $contract['color'])
            ))
            . "</div><div class='row g-2 align-items-end'>";
        foreach (['rate_nb' => [__('Tarif N&B (€/page)', 'printgestion'), $own['nb']], 'rate_color' => [__('Tarif Couleur (€/page)', 'printgestion'), $own['color']]] as $name => [$label, $rate]) {
            echo "<div class='col-md-2'><label class='form-label'>" . $esc($label) . "</label>"
                . "<input type='text' inputmode='decimal' class='form-control' name='{$name}' value='" . $esc($value($rate)) . "'"
                . " placeholder='" . $esc(__('tarif du contrat', 'printgestion')) . "'></div>";
        }
        echo "<div class='col-md-2'><label class='form-label'>" . $esc(__('Prix du contrat (€/mois)', 'printgestion')) . "</label>"
            . "<input type='text' inputmode='decimal' class='form-control' name='contract_price' value='"
            . $esc($own['price'] === null ? '' : number_format($own['price'], 2, ',', '')) . "'"
            . " placeholder='" . $esc(__('aucun', 'printgestion')) . "'></div>";
        echo "<div class='col-md-3'><label class='form-label'>" . $esc(__('Applicable à partir du', 'printgestion')) . "</label>"
            . "<input type='date' class='form-control' name='date_start' value='" . $esc(date('Y-m-01')) . "'></div>";
        echo "<div class='col-md-3'>" . Html::hidden('printers_id', ['value' => (int) $printer->getID()])
            . "<button type='submit' name='save_rate' value='1' class='btn btn-primary'><i class='ti ti-device-floppy me-1'></i>"
            . $esc(__('Enregistrer', 'printgestion')) . "</button></div></div>";
        // Versions d'avant : repliées, on les ouvre pour comprendre une ancienne facture.
        $versions = PluginPrintgestionPrinterrate::getOverrideVersions((int) $printer->getID());
        if (count($versions) > 1 || ($versions !== [] && $versions[0]['from'] !== null)) {
            $show = static fn(?float $v, callable $format) => $v === null ? __('contrat', 'printgestion') : $format($v);
            echo "<details class='mt-2'><summary class='small text-muted'>" . $esc(sprintf(__('Historique du tarif (%d)', 'printgestion'), count($versions))) . "</summary><ul class='small mb-0 mt-1'>";
            foreach (array_reverse($versions) as $version) {
                echo '<li>' . $esc(PluginPrintgestionContractrate::describeDates($version['from'], $version['to'])) . ' : '
                    . $esc(sprintf(__('N&B %1$s, couleur %2$s, prix du contrat %3$s', 'printgestion'),
                        $show($version['nb'], [PluginPrintgestionBilling::class, 'formatRate']),
                        $show($version['color'], [PluginPrintgestionBilling::class, 'formatRate']),
                        $version['price'] === null ? __('aucun', 'printgestion') : PluginPrintgestionBilling::formatMoney($version['price']))) . '</li>';
            }
            echo '</ul></details>';
        }
        Html::closeForm();
    }

    /**
     * Lignes de facturation de l'imprimante sur la période : celles de l'écran Facturation, critères décochés (une
     * ligne même à zéro), dans le périmètre de l'utilisateur et l'entité de l'imprimante (imprimante récursive d'une
     * entité parente comprise).
     */
    public static function computeRows(Printer $printer, string $start, string $end): array {
        $scope = array_values(array_unique(array_merge(
            array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [])),
            [(int) $printer->fields['entities_id']]
        )));
        return PluginPrintgestionBilling::computeForPeriod($start, $end, null, [
            'contract' => false, 'counter' => false, 'activity' => false, 'printers' => [(int) $printer->getID()],
        ], $scope);
    }

    /** Le tableau des coûts de la période (onglet et réponse de ajax/printer_costs.php) : HTML échappé ici. */
    public static function renderResult(Printer $printer, string $start, string $end, string $uid, ?array $rows = null): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rows ??= self::computeRows($printer, $start, $end);
        if ($rows === []) {
            return "<div class='text-muted'>" . $esc(__('Rien à facturer sur la période pour cette imprimante.', 'printgestion')) . '</div>';
        }
        $line = static fn(string $label, string $html) => [
            'label' => "<span class='fw-bold'>" . $esc($label) . "</span>",
            'value' => $html,
        ];
        $num     = static fn($n) => number_format((int) $n, 0, '', ' ');
        $entries = [];
        $total   = 0.0;
        foreach ($rows as $row) {
            if ($row['segment_label'] !== '') {
                $entries[] = $line(__('Partie de la période', 'printgestion'), "<strong>" . $esc($row['segment_label']) . "</strong> — " . $esc($row['entity_name']))
                    + ['row_class' => 'tab_bg_2'];
            }
            $entries[] = $line(__('Contrat lié', 'printgestion'), $esc($row['contract_name']));
            // D'où vient chaque tarif : celui de l'imprimante, sinon celui du contrat (PluginPrintgestionPrinterrate).
            $entries[] = $line(!empty($row['nb_own']) ? __('Tarif N&B (propre à l\'imprimante)', 'printgestion') : __('Tarif N&B (contrat)', 'printgestion'),
                $esc(PluginPrintgestionBilling::formatRate((float) $row['rate_nb']) . '/page'));
            $entries[] = $line(!empty($row['color_own']) ? __('Tarif Couleur (propre à l\'imprimante)', 'printgestion') : __('Tarif Couleur (contrat)', 'printgestion'),
                $esc(PluginPrintgestionBilling::formatRate((float) $row['rate_color']) . '/page'));
            $entries[] = $line(__('Compteur N&B début → fin', 'printgestion'),
                $num($row['start_nb']) . ' → ' . $num($row['end_nb']) . ' <strong>(+' . $num($row['pages_nb']) . ')</strong>');
            $entries[] = $line(__('Compteur Couleur début → fin', 'printgestion'),
                $num($row['start_color']) . ' → ' . $num($row['end_color']) . ' <strong>(+' . $num($row['pages_color']) . ')</strong>');
            $entries[] = $line(__('Dernier relevé', 'printgestion'), $row['last_reading'] !== null ? $esc(Html::convDate($row['last_reading'])) : $esc(__('aucun', 'printgestion')));
            // Ligne du prix du contrat seulement s'il y en a un : sans forfait, l'onglet ne change pas.
            if ($row['contract_price'] !== null && $row['contract_price'] > 0) {
                $entries[] = $line(__('Prix du contrat', 'printgestion'), $esc(PluginPrintgestionPrinterrate::describeContractPrice((float) $row['contract_price'], (float) $row['months'])));
            }
            if ($row['flags'] !== []) {
                $entries[] = $line(__('À vérifier', 'printgestion'), PluginPrintgestionBillingview::renderFlags((string) $row['flags_codes'], (string) $row['flags_text'], true));
            }
            if (count($rows) > 1) {
                $entries[] = $line(__('Coût de la partie', 'printgestion'), '<strong>' . $esc(PluginPrintgestionBilling::formatMoney((float) $row['total_cost'])) . '</strong>');
            }
            $total = round($total + (float) $row['total_cost'], 2);
        }
        $entries[] = $line(__('Coût total sur la période', 'printgestion'),
            "<strong style='font-size:1.3em;color:#1F4E79'>" . $esc(PluginPrintgestionBilling::formatMoney($total)) . "</strong>")
            + ['row_class' => 'tab_bg_2'];
        // Fiche de valeurs rendue par le gabarit natif (components/datatable.html.twig) : deux colonnes, sans ligne
        // d'en-tête. Aucun lien : la ligne ne s'ouvre pas d'un clic (comme avant).
        return PluginPrintgestionUi::datatable(
            ['label' => '', 'value' => ''],
            $entries,
            ['label' => 'raw_html', 'value' => 'raw_html'],
            null,
            false,
            ['datatable_id' => "{$uid}-table", 'no_header' => true]
        );
    }

    static function showCostTab(Printer $printer) {
        $printers_id = (int)$printer->getID();

        // Période (via GET, validée) : mois, trimestres ou période libre (PluginPrintgestionPeriod, commun avec la
        // Facturation).
        [$period, $start, $end] = PluginPrintgestionPeriod::resolve(
            (string) ($_GET['period'] ?? 'current'),
            isset($_GET['start']) ? (string) $_GET['start'] : null,
            isset($_GET['end']) ? (string) $_GET['end'] : null
        );

        $ajax_url = PLUGIN_PRINTGESTION_WEBDIR . '/ajax/printer_costs.php';
        $uid = 'pc-cost-' . $printers_id;

        echo "<div class='card mt-3' id='{$uid}-card'>";
        echo "<div class='card-header'><h3 class='card-title mb-0'>"
            . __('Coût à la page', 'printgestion') . "</h3></div>";
        echo "<div class='card-body'>";

        // Formulaire période — submit JS (pas de rechargement de page pour ne pas
        // perdre les filtres à cause du système d'onglets AJAX de GLPI)
        echo "<form class='row g-2 mb-3' id='{$uid}-form' onsubmit='return false;'>";

        echo "<div class='col-md-3'><label class='form-label'>" . __('Période', 'printgestion') . "</label>";
        Dropdown::showFromArray('period', PluginPrintgestionPeriod::getChoices(null, $period), ['value' => $period]);
        echo "</div>";

        $dates_display = ($period === 'custom') ? 'block' : 'none';
        echo "<div class='col-md-3' id='{$uid}-col-start' style='display:{$dates_display}'>"
            . "<label class='form-label'>" . __('Début', 'printgestion') . "</label>";
        echo "<input type='date' class='form-control' name='start' value='"
            . htmlspecialchars($start, ENT_QUOTES, 'UTF-8') . "'></div>";
        echo "<div class='col-md-3' id='{$uid}-col-end' style='display:{$dates_display}'>"
            . "<label class='form-label'>" . __('Fin', 'printgestion') . "</label>";
        echo "<input type='date' class='form-control' name='end' value='"
            . htmlspecialchars($end, ENT_QUOTES, 'UTF-8') . "'></div>";
        echo "<div class='col-md-3 d-flex align-items-end'>"
            . "<button type='submit' class='btn btn-primary' id='{$uid}-submit'>"
            . _sx('button', 'Search') . "</button></div>";
        echo "</form>";

        // Le tableau vient du serveur, au premier affichage comme à chaque changement de période : une seule façon de
        // le rendre, celle de la Facturation.
        echo "<div id='{$uid}-result'>" . self::renderResult($printer, $start, $end, $uid) . "</div>";
        self::showRateForm($printer);
        echo "</div></div>";

        // JS : toggle dates selon période + submit AJAX + restauration sessionStorage
        echo PluginPrintgestionUi::jsonData($uid . '-init', [
            'uid'            => $uid,
            'printers_id'    => $printers_id,
            'ajaxUrl'        => $ajax_url,
            'initPeriod'     => $period,
            'initStart'      => $start,
            'initEnd'        => $end,
            // Dates de chaque période prédéfinie, calculées par le serveur (mois, trimestres).
            'bounds'         => PluginPrintgestionPeriod::getBounds(null, $period),
        ], 'PC_COST_INIT');
        echo <<<'HTML'
<script>
(function() {
  const cfg = window.PC_COST_INIT;
  if (!cfg) return;
  const card = document.getElementById(cfg.uid + '-card');
  if (!card) return;

  const form     = document.getElementById(cfg.uid + '-form');
  const periodEl = form.querySelector('[name=period]');
  const startEl  = form.querySelector('[name=start]');
  const endEl    = form.querySelector('[name=end]');
  const colStart = document.getElementById(cfg.uid + '-col-start');
  const colEnd   = document.getElementById(cfg.uid + '-col-end');
  const result   = document.getElementById(cfg.uid + '-result');

  const STORAGE_KEY = 'pc_cost_filter_' + cfg.printers_id;

  function toggleDates() {
    const p = periodEl.value;
    const show = (p === 'custom');
    colStart.style.display = show ? 'block' : 'none';
    colEnd.style.display   = show ? 'block' : 'none';
  }

  // Dates d'une période prédéfinie (mois, trimestres) : celles du serveur ; période libre : les dates saisies.
  function computeBounds(period) {
    const b = cfg.bounds && cfg.bounds[period];
    return b ? { start: b.start, end: b.end } : { start: startEl.value, end: endEl.value };
  }

  function fetchAndRender() {
    const bounds = computeBounds(periodEl.value);
    if (periodEl.value === 'custom') {
      bounds.start = startEl.value;
      bounds.end   = endEl.value;
    } else {
      // Sync les inputs cachés pour cohérence lors du submit
      startEl.value = bounds.start;
      endEl.value   = bounds.end;
    }
    // Sauvegarde en sessionStorage pour restauration à la prochaine visite du tab
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
        period: periodEl.value, start: bounds.start, end: bounds.end,
      }));
    } catch (e) {}

    const url = cfg.ajaxUrl + '?printers_id=' + encodeURIComponent(cfg.printers_id)
              + '&start=' + encodeURIComponent(bounds.start)
              + '&end='   + encodeURIComponent(bounds.end);

    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(r => r.json())
      .then(d => {
        if (!d || !d.ok || typeof d.html !== 'string') return;
        // HTML rendu et échappé par le serveur (renderResult), comme au premier affichage.
        result.innerHTML = d.html;
        if (window.bootstrap && bootstrap.Tooltip) {
          result.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => bootstrap.Tooltip.getOrCreateInstance(el));
        }
      })
      .catch(() => {});
  }

  // Restauration depuis sessionStorage si disponible
  try {
    const saved = sessionStorage.getItem(STORAGE_KEY);
    if (saved) {
      const s = JSON.parse(saved);
      if (s && s.period) {
        // Période mémorisée qui n'est plus proposée (trimestre trop ancien) : mois en cours.
        if (s.period !== 'custom' && !(cfg.bounds && cfg.bounds[s.period])) { s.period = 'current'; }
        periodEl.value = s.period;
        if (typeof jQuery !== 'undefined') { jQuery(periodEl).trigger('change.select2'); }
        if (s.period === 'custom') {
          if (s.start) startEl.value = s.start;
          if (s.end)   endEl.value   = s.end;
        }
        toggleDates();
        fetchAndRender();
      }
    }
  } catch (e) {}

  periodEl.addEventListener('change', toggleDates);
  if (typeof jQuery !== 'undefined') {
    jQuery(periodEl).on('change', toggleDates);
  }
  form.addEventListener('submit', function(e) {
    e.preventDefault();
    fetchAndRender();
  });
  toggleDates();
})();
</script>
HTML;
    }

    /**
     * Compteurs N&B / Couleur début et fin de période pour une imprimante.
     * GLPI 11 : glpi_printerlogs utilise `itemtype`='Printer' + `items_id`.
     */
    public static function getCountersForPeriod(int $printers_id, string $start, string $end): array {
        return self::getCountersForPrinters([$printers_id], $start, $end)[$printers_id]
            ?? ['start_nb' => 0, 'end_nb' => 0, 'start_color' => 0, 'end_color' => 0];
    }

    /**
     * Compteurs de début et de fin de période de plusieurs imprimantes (relevés bruts, sans les règles de la
     * facturation : getReadingsForPrinters() + PluginPrintgestionBillingcounters pour cela).
     *
     * @return array printers_id => ['start_nb', 'end_nb', 'start_color', 'end_color']
     */
    public static function getCountersForPrinters(array $printer_ids, string $start, string $end): array {
        $out = [];
        foreach (self::getReadingsForPrinters($printer_ids, $start, $end, [], false) as $printers_id => $data) {
            // Relevés lus autour de la période : départ = dernier avant le début (sinon premier de la période), fin =
            // dernier jusqu'à la fin.
            $first = null;
            $last  = null;
            foreach ($data['readings'] as $reading) {
                if ($reading['date'] < $start || ($first === null && $reading['date'] <= $end)) {
                    $first = $reading;
                }
                if ($reading['date'] <= $end) {
                    $last = $reading;
                }
            }
            $out[$printers_id] = [
                'start_nb'    => (int) ($first['nb'] ?? 0),
                'end_nb'      => (int) ($last['nb'] ?? 0),
                'start_color' => (int) ($first['color'] ?? 0),
                'end_color'   => (int) ($last['color'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Relevés utiles à la facturation d'un lot d'imprimantes, quatre requêtes par paquet de 500 dans le cas courant :
     *   - départ : dernier relevé avant le début, sinon premier relevé de la période ;
     *   - fin    : dernier relevé jusqu'à la fin de journée du dernier jour ;
     *   - rythme : premier relevé des 90 jours d'avant (détection des sauts) ;
     * puis, pour les seules imprimantes qui le demandent (période coupée, compteur en baisse, relevé sans couleur
     * d'une imprimante couleur — PluginPrintgestionBillingcounters::needsDetail()), tous leurs relevés de la période et
     * le dernier relevé complet d'avant. Jointure sur la date extrême (clé unique itemtype, items_id, date).
     *
     * @param array $split printers_id => true : période coupée en parties pour cette imprimante
     * @return array printers_id => ['readings' => [relevés triés], 'lookback' => ?relevé, 'last' => ?date (dernier
     *               relevé jusqu'à la fin, partiel compris), 'in_period' => bool, 'is_color' => bool]
     */
    public static function getReadingsForPrinters(array $printer_ids, string $start, string $end, array $split = [], bool $skip_partial = true): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids), static fn(int $id) => $id > 0)));
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $columns = 'l.`items_id`, l.`date`, l.`total_pages`, l.`bw_pages`, l.`color_pages`, l.`bw_prints`, l.`color_prints`, l.`bw_copies`, l.`color_copies`';
        $fetch   = static function (array $chunk, string $extreme, string $condition) use ($DB, $columns): array {
            $rows   = [];
            $result = $DB->doQuery(
                "SELECT {$columns} FROM `glpi_printerlogs` l"
                . " INNER JOIN (SELECT `items_id`, {$extreme}(`date`) AS `d` FROM `glpi_printerlogs`"
                . " WHERE `itemtype` = 'Printer' AND `items_id` IN (" . implode(',', $chunk) . ") AND {$condition}"
                . " GROUP BY `items_id`) m ON m.`items_id` = l.`items_id` AND m.`d` = l.`date`"
                . " WHERE l.`itemtype` = 'Printer'"
            );
            while ($result && ($row = $DB->fetchAssoc($result))) {
                $rows[(int) $row['items_id']] ??= PluginPrintgestionBillingcounters::extract($row);
            }
            return $rows;
        };
        $q        = static fn(string $date) => $DB->quoteValue($date);
        $lookback = date('Y-m-d', strtotime($start . ' -' . PluginPrintgestionBillingcounters::LOOKBACK_DAYS . ' days'));
        // Après la période : de quoi juger son dernier relevé (une faute de frappe démentie par les relevés suivants).
        $after    = date('Y-m-d', strtotime($end . ' +' . self::LOOKAHEAD_DAYS . ' days'));
        $before   = '`date` < ' . $q($start);
        $from     = '`date` >= ' . $q($start) . ' AND `date` <= ' . $q($end . ' 23:59:59');
        $until    = '`date` <= ' . $q($end . ' 23:59:59');
        $rhythm   = '`date` >= ' . $q($lookback) . ' AND `date` < ' . $q($start);
        $next     = '`date` > ' . $q($end . ' 23:59:59') . ' AND `date` <= ' . $q($after . ' 23:59:59');
        // Relevé complet d'une imprimante couleur : un compteur couleur, sous l'une ou l'autre forme.
        $complete = 'GREATEST(`color_pages`, `color_prints` + `color_copies`) > 0';

        foreach (array_chunk($ids, 500) as $chunk) {
            $starts  = $fetch($chunk, 'MAX', $before);
            $missing = array_values(array_diff($chunk, array_keys($starts)));
            if (!empty($missing)) {
                $starts += $fetch($missing, 'MIN', $from);
            }
            $ends   = $fetch($chunk, 'MAX', $until);
            $looks  = $fetch($chunk, 'MIN', $rhythm);
            $nexts  = $fetch($chunk, 'MIN', $next);
            $detail = [];
            $redo   = [];
            foreach ($chunk as $printers_id) {
                $s = $starts[$printers_id] ?? null;
                $e = $ends[$printers_id] ?? null;
                $l = $looks[$printers_id] ?? null;
                $n = $nexts[$printers_id] ?? null;
                $is_color = max($s['color'] ?? 0, $e['color'] ?? 0, $l['color'] ?? 0) > 0;
                // Relevé du rythme (90 jours avant), départ, fin, relevé suivant : tout ce que le calcul compare.
                $readings = [];
                foreach ([$l, $s, $e, $n] as $reading) {
                    if ($reading !== null) {
                        $readings[$reading['date']] = $reading;
                    }
                }
                ksort($readings);
                $out[$printers_id] = [
                    'readings'  => array_values($readings),
                    'last'      => $e['date'] ?? null,
                    'in_period' => $e !== null && $e['date'] >= $start,
                    'is_color'  => $is_color,
                ];
                if (PluginPrintgestionBillingcounters::needsDetail($s, $e, $is_color, isset($split[$printers_id]), $skip_partial, $l, $n)) {
                    $detail[] = $printers_id;
                    if ($is_color && $skip_partial && $s !== null && $s['date'] < $start && PluginPrintgestionBillingcounters::isPartial($s)) {
                        $redo[] = $printers_id;
                    }
                }
            }
            if ($detail === []) {
                continue;
            }
            // Tous les relevés autour de la période (90 jours avant, un mois après), pour ces imprimantes seulement.
            $period = [];
            $result = $DB->doQuery(
                "SELECT {$columns} FROM `glpi_printerlogs` l WHERE l.`itemtype` = 'Printer' AND l.`items_id` IN (" . implode(',', $detail) . ")"
                . " AND l.`date` >= " . $q($lookback) . " AND l.`date` <= " . $q($after . ' 23:59:59') . " ORDER BY l.`items_id`, l.`date`"
            );
            while ($result && ($row = $DB->fetchAssoc($result))) {
                $period[(int) $row['items_id']][] = PluginPrintgestionBillingcounters::extract($row);
            }
            // Départ sans compteur couleur : le dernier relevé complet d'avant la période prend sa place.
            $complete_starts = $redo !== [] ? $fetch($redo, 'MAX', $before . ' AND ' . $complete) : [];
            foreach ($detail as $printers_id) {
                $readings = [];
                foreach (array_merge(
                    isset($complete_starts[$printers_id]) ? [$complete_starts[$printers_id]] : [],
                    $out[$printers_id]['readings'],
                    $period[$printers_id] ?? []
                ) as $reading) {
                    $readings[$reading['date']] = $reading;
                }
                ksort($readings);
                $out[$printers_id]['readings'] = array_values($readings);
                foreach ($readings as $reading) {
                    if ($reading['color'] > 0) {
                        $out[$printers_id]['is_color'] = true;
                    }
                }
            }
            unset($period);
        }
        return $out;
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
