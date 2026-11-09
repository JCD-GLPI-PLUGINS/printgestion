<?php
/**
 * PluginPrintgestionPrinterCostsTab — Point 2 : onglet "Coût à la page" sur fiche imprimante.
 * Lit glpi_printerlogs (itemtype='Printer', items_id=printer_id).
 * Prix et coûts : droit du module Coût à la page (facturation, commerciaux), jamais le seul droit
 * de lecture des imprimantes. Les seuils d'alerte ont leur propre onglet (PrinterThresholdsTab).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterCostsTab extends CommonGLPI {

    static string $rightname = 'plugin_printgestion_billing';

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
     * s'il n'y en a pas. Formulaire pour qui peut modifier les tarifs et l'imprimante.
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
        echo "<div class='fw-bold mb-1'><i class='ti ti-coin me-1'></i>" . $esc(__('Tarif propre à cette imprimante', 'printgestion')) . "</div>";
        echo "<p class='text-muted small mb-2'>" . $esc(sprintf(
            __('Prioritaire sur le tarif du contrat (N&B %1$s/page, couleur %2$s/page). Laisser un champ vide pour garder le tarif du contrat.', 'printgestion'),
            PluginPrintgestionBilling::formatRate((float) $contract['nb']),
            PluginPrintgestionBilling::formatRate((float) $contract['color'])
        )) . ' ' . $esc(__('Prix du contrat : forfait mensuel facturé en plus des pages (Easy Print par exemple), vide s\'il n\'y en a pas.', 'printgestion'))
            . "</p><div class='row g-2 align-items-end'>";
        foreach (['rate_nb' => [__('Tarif N&B (€/page)', 'printgestion'), $own['nb']], 'rate_color' => [__('Tarif Couleur (€/page)', 'printgestion'), $own['color']]] as $name => [$label, $rate]) {
            echo "<div class='col-md-3'><label class='form-label'>" . $esc($label) . "</label>"
                . "<input type='text' inputmode='decimal' class='form-control' name='{$name}' value='" . $esc($value($rate)) . "'"
                . " placeholder='" . $esc(__('tarif du contrat', 'printgestion')) . "'></div>";
        }
        echo "<div class='col-md-3'><label class='form-label'>" . $esc(__('Prix du contrat (€/mois)', 'printgestion')) . "</label>"
            . "<input type='text' inputmode='decimal' class='form-control' name='contract_price' value='"
            . $esc($own['price'] === null ? '' : number_format($own['price'], 2, ',', '')) . "'"
            . " placeholder='" . $esc(__('aucun', 'printgestion')) . "'></div>";
        echo "<div class='col-md-3'>" . Html::hidden('printers_id', ['value' => (int) $printer->getID()])
            . "<button type='submit' name='save_rate' value='1' class='btn btn-primary'><i class='ti ti-device-floppy me-1'></i>"
            . $esc(__('Enregistrer', 'printgestion')) . "</button></div></div>";
        Html::closeForm();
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

        // Contrat lié + tarifs
        $contracts_id = PluginPrintgestionContractrate::getContractIdForPrinter($printers_id);
        $rates        = PluginPrintgestionPrinterrate::getRatesForPrinter($printers_id, PluginPrintgestionContractrate::getRatesForContract($contracts_id));

        $contract_name = '—';
        if ($contracts_id > 0) {
            $c = new Contract();
            if ($c->getFromDB($contracts_id)) {
                $contract_name = (string)$c->fields['name'];
            }
        }

        $counters = self::getCountersForPeriod($printers_id, $start, $end);

        $delta_nb    = max(0, $counters['end_nb']    - $counters['start_nb']);
        $delta_color = max(0, $counters['end_color'] - $counters['start_color']);
        // Prix du contrat (forfait mensuel) : × mois entamés de la période, compris dans le coût total.
        $months      = PluginPrintgestionPeriod::monthsCovered($start, $end);
        $price       = PluginPrintgestionPrinterrate::contractPriceFor($rates['price'], $months);
        $cost        = $delta_nb * $rates['nb'] + $delta_color * $rates['color'] + $price;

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

        // Fiche de valeurs rendue par le gabarit natif (components/datatable.html.twig) : deux colonnes, sans ligne
        // d'en-tête. Le script ci-dessous retrouve le tableau par son id ({$uid}-table) et réécrit chaque valeur par
        // son data-pc-field : le gabarit ne pose aucun attribut sur les cellules, l'attribut est donc porté par un
        // <span> qui enveloppe la valeur. Le libellé, ancien <th> de tête de ligne, reste en gras. Aucun lien : la
        // ligne ne s'ouvre pas d'un clic (comme avant).
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $line = static fn(string $label, string $field, string $html) => [
            'label' => "<span class='fw-bold'>" . $esc($label) . "</span>",
            'value' => "<span data-pc-field='{$field}'>{$html}</span>",
        ];
        $entries = [
            $line(__('Contrat lié', 'printgestion'), 'contract_name', $esc($contract_name)),
            // D'où vient chaque tarif : celui de l'imprimante, sinon celui du contrat (PluginPrintgestionPrinterrate).
            $line($rates['nb_own'] ? __('Tarif N&B (propre à l\'imprimante)', 'printgestion') : __('Tarif N&B (contrat)', 'printgestion'),
                'rate_nb', PluginPrintgestionBilling::formatRate((float) $rates['nb']) . '/page'),
            $line($rates['color_own'] ? __('Tarif Couleur (propre à l\'imprimante)', 'printgestion') : __('Tarif Couleur (contrat)', 'printgestion'),
                'rate_color', PluginPrintgestionBilling::formatRate((float) $rates['color']) . '/page'),
            $line(__('Compteur N&B début → fin', 'printgestion'), 'counter_nb',
                number_format($counters['start_nb'], 0, '', ' ') . " → "
                . number_format($counters['end_nb'], 0, '', ' ')
                . " <strong>(+" . number_format($delta_nb, 0, '', ' ') . ")</strong>"),
            $line(__('Compteur Couleur début → fin', 'printgestion'), 'counter_color',
                number_format($counters['start_color'], 0, '', ' ') . " → "
                . number_format($counters['end_color'], 0, '', ' ')
                . " <strong>(+" . number_format($delta_color, 0, '', ' ') . ")</strong>"),
        ];
        // Ligne du prix du contrat seulement s'il y en a un : sans forfait, l'onglet ne change pas.
        if ($rates['price'] !== null && $rates['price'] > 0) {
            $entries[] = $line(__('Prix du contrat', 'printgestion'), 'contract_price',
                $esc(PluginPrintgestionPrinterrate::describeContractPrice($rates['price'], $months)));
        }
        $entries[] = $line(__('Coût total sur la période', 'printgestion'), 'cost',
            "<strong style='font-size:1.3em;color:#1F4E79'>" . number_format($cost, 2, ',', ' ') . " €</strong>")
            + ['row_class' => 'tab_bg_2'];
        echo PluginPrintgestionUi::datatable(
            ['label' => '', 'value' => ''],
            $entries,
            ['label' => 'raw_html', 'value' => 'raw_html'],
            null,
            false,
            ['datatable_id' => "{$uid}-table", 'no_header' => true]
        );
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
  const table    = document.getElementById(cfg.uid + '-table');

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

  function fmtInt(n)  { return Number(n || 0).toLocaleString('fr-FR'); }
  function fmtCost(n) { return Number(n || 0).toLocaleString('fr-FR', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' €'; }
  function fmtRate(n) { return Number(n || 0).toLocaleString('fr-FR', {minimumFractionDigits: 2, maximumFractionDigits: 6}) + ' €/page'; }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }

  // La valeur est le <span data-pc-field> posé dans sa cellule par showCostTab (gabarit natif).
  function setField(name, html) {
    const el = table.querySelector('[data-pc-field="' + name + '"]');
    if (el) el.innerHTML = html;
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
        if (!d || !d.ok) return;
        setField('contract_name', esc(d.contract_name));
        setField('rate_nb',       esc(fmtRate(d.rate_nb)));
        setField('rate_color',    esc(fmtRate(d.rate_color)));
        // Prix du contrat : ligne présente seulement s'il y en a un (texte du serveur, mois de la période).
        setField('contract_price', esc(d.contract_price_text));
        setField('counter_nb',
          fmtInt(d.start_nb) + ' → ' + fmtInt(d.end_nb)
          + ' <strong>(+' + fmtInt(d.delta_nb) + ')</strong>');
        setField('counter_color',
          fmtInt(d.start_color) + ' → ' + fmtInt(d.end_color)
          + ' <strong>(+' + fmtInt(d.delta_color) + ')</strong>');
        setField('cost',
          '<strong style="font-size:1.3em;color:#1F4E79">' + fmtCost(d.cost) + '</strong>');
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
     * Compteurs de début et de fin de période de plusieurs imprimantes, en trois requêtes par paquet de 500 au lieu de
     * deux ou trois par imprimante (écran Facturation : 2 500 imprimantes en moins d'une seconde). Même règle que pour
     * une seule :
     *   - début : dernier relevé strictement avant le début, sinon premier relevé à partir du début ;
     *   - fin   : dernier relevé jusqu'à la fin de journée du dernier jour.
     * Jointure sur la date extrême (clé unique itemtype, items_id, date de glpi_printerlogs).
     *
     * @return array printers_id => ['start_nb', 'end_nb', 'start_color', 'end_color']
     */
    public static function getCountersForPrinters(array $printer_ids, string $start, string $end): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids), static fn(int $id) => $id > 0)));
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $columns = 'l.`items_id`, l.`total_pages`, l.`bw_pages`, l.`color_pages`, l.`bw_prints`, l.`color_prints`, l.`bw_copies`, l.`color_copies`';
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
                $rows[(int) $row['items_id']] ??= $row;
            }
            return $rows;
        };
        $before = '`date` < ' . $DB->quoteValue($start);
        $from   = '`date` >= ' . $DB->quoteValue($start);
        $until  = '`date` <= ' . $DB->quoteValue($end . ' 23:59:59');

        foreach (array_chunk($ids, 500) as $chunk) {
            $starts  = $fetch($chunk, 'MAX', $before);
            $missing = array_values(array_diff($chunk, array_keys($starts)));
            if (!empty($missing)) {
                $starts += $fetch($missing, 'MIN', $from);
            }
            $ends = $fetch($chunk, 'MAX', $until);
            foreach ($chunk as $printers_id) {
                $s = self::extractCounters($starts[$printers_id] ?? null);
                $e = self::extractCounters($ends[$printers_id] ?? null);
                $out[$printers_id] = [
                    'start_nb'    => $s['nb'],
                    'end_nb'      => $e['nb'],
                    'start_color' => $s['color'],
                    'end_color'   => $e['color'],
                ];
            }
        }
        return $out;
    }

    /**
     * Compteurs N&B et couleur d'un relevé natif — logique universelle pour toutes marques. GLPI stocke brut ce que
     * remonte l'agent, sans fusion : selon la marque, bw_pages direct (Canon, certains Ricoh), sous-compteurs
     * bw_prints + bw_copies (HP, Xerox) ou juste total_pages (inventaires partiels).
     *
     * 1. TOTAL : le plus grand des trois, pour ne rien rater — total_pages, bw_pages + color_pages, prints + copies ;
     * 2. COULEUR : le plus grand de color_pages et color_prints + color_copies ;
     * 3. N&B = TOTAL − COULEUR (toujours total = N&B + couleur, sans double comptage).
     */
    private static function extractCounters(?array $row): array {
        if (!is_array($row)) {
            return ['nb' => 0, 'color' => 0];
        }
        $total_pages  = (int) ($row['total_pages']  ?? 0);
        $bw_pages     = (int) ($row['bw_pages']     ?? 0);
        $color_pages  = (int) ($row['color_pages']  ?? 0);
        $bw_prints    = (int) ($row['bw_prints']    ?? 0);
        $color_prints = (int) ($row['color_prints'] ?? 0);
        $bw_copies    = (int) ($row['bw_copies']    ?? 0);
        $color_copies = (int) ($row['color_copies'] ?? 0);

        $total = max($total_pages, $bw_pages + $color_pages, $bw_prints + $color_prints + $bw_copies + $color_copies);
        $color = max($color_pages, $color_prints + $color_copies);
        return ['nb' => max(0, $total - $color), 'color' => $color];
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
