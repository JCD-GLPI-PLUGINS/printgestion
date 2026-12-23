<?php
/**
 * Print Gestion — Coût à la page.
 *
 * Tableau NATIF (moteur de recherche GLPI) sur la table matérialisée
 * glpi_plugin_printgestion_billing_view. Le formulaire de filtres (période /
 * client / vue) recalcule et matérialise les lignes de l'utilisateur courant,
 * puis Search::showList() prend le relais (tri / filtres / colonnes / export).
 *
 * Les paramètres du formulaire sont préfixés pg_* pour ne PAS entrer en conflit
 * avec les paramètres réservés du moteur Search (start = offset, sort, order…).
 * La sélection est mémorisée en session : elle survit donc à la pagination /
 * au tri natifs (qui ne renvoient pas les pg_*).
 */

include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_billing', READ);
if (!PluginPrintgestionConfig::isFeatureEnabled('cout')) { throw new \Glpi\Exception\Http\NotFoundHttpException(); }

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

Html::header(
    __('Print Gestion — Coût à la page', 'printgestion'),
    $_SERVER['PHP_SELF'],
    'management',
    'PluginPrintgestionMenu'
);

// ── Résolution des filtres : soumission du formulaire (pg_*) sinon session ────
$sess_key = 'plugin_printgestion_billing_filter';
$today    = new DateTime();

$has_filter = isset($_GET['pg_period']) || isset($_GET['pg_view'])
           || isset($_GET['pg_start'])  || isset($_GET['pg_entities']) || isset($_GET['pg_contract']);
$filtres_defaut = ['contract' => true, 'counter' => true, 'activity' => true];

if ($has_filter) {
    // Mois, trimestres ou période libre (PluginPrintgestionPeriod, commun avec l'onglet de la fiche imprimante).
    [$period, $start, $end] = PluginPrintgestionPeriod::resolve(
        (string) ($_GET['pg_period'] ?? 'current'),
        isset($_GET['pg_start']) ? (string) $_GET['pg_start'] : null,
        isset($_GET['pg_end']) ? (string) $_GET['pg_end'] : null
    );
    $entities_id = (isset($_GET['pg_entities']) && $_GET['pg_entities'] !== '' && (int) $_GET['pg_entities'] >= 0)
        ? (int) $_GET['pg_entities'] : null;
    $view = $_GET['pg_view'] ?? 'printer';
    if (!in_array($view, ['printer', 'client'], true)) {
        $view = 'printer';
    }
    // Critères d'affichage (anciens réglages « Dashboard Coût à la page — Filtres ») : cochés par défaut, décochables ici.
    $filters = [
        'contract' => (string) ($_GET['pg_contract'] ?? '1') === '1',
        'counter'  => (string) ($_GET['pg_counter']  ?? '1') === '1',
        'activity' => (string) ($_GET['pg_activity'] ?? '1') === '1',
    ];
    $_SESSION[$sess_key] = compact('period', 'start', 'end', 'entities_id', 'view', 'filters');
} elseif (!empty($_SESSION[$sess_key])) {
    $f           = $_SESSION[$sess_key];
    // Période prédéfinie recalculée (le « mois en cours » mémorisé hier reste le mois en cours) ; libre : ses dates.
    [$period, $start, $end] = PluginPrintgestionPeriod::resolve((string) $f['period'], (string) $f['start'], (string) $f['end']);
    $entities_id = $f['entities_id'];
    $view        = $f['view'];
    $filters     = is_array($f['filters'] ?? null) ? $f['filters'] : $filtres_defaut;
} else {
    $period      = 'current';
    $start       = (clone $today)->modify('first day of this month')->format('Y-m-d');
    $end         = $today->format('Y-m-d');
    $entities_id = null;
    $view        = 'printer';
    $filters     = $filtres_defaut;
}

// Vue courante exposée à addDefaultWhere (isolation imprimante|client).
$_SESSION['plugin_printgestion_billing_view'] = $view;

// ── (Re)matérialise les lignes de l'utilisateur courant ──────────────────────
// Pagination / tri / colonnes natifs : lignes déjà en place, pas de réécriture
// (voir rebuildForUser) ; réécrites si les filtres, le calcul en cache ou le
// compteur d'invalidation (« Rafraîchir ») ont changé.
$uid = (int) Session::getLoginUserID();
PluginPrintgestionBillingview::rebuildForUser($uid, $start, $end, $entities_id, $view, $filters);

echo "<div class='container-fluid mt-3'>";

// Export Excel (période et filtres affichés) : dans la barre du haut, à droite, à côté de « Rafraîchir ».
// Le moteur de recherche du tableau ajoute en plus ses propres exports (CSV, PDF).
$export_button = '';
if (Session::haveRight('plugin_printgestion_billing', CREATE)) {
    // La période choisie (mois, trimestre, libre) accompagne les dates : l'export l'écrit à côté de chaque client.
    $export_params = ['period' => $period, 'start' => $start, 'end' => $end, 'view' => $view,
        'contract' => (int) !empty($filters['contract']), 'counter' => (int) !empty($filters['counter']), 'activity' => (int) !empty($filters['activity'])];
    if ($entities_id !== null) {
        $export_params['entities_id'] = $entities_id;
    }
    $export_url    = PLUGIN_PRINTGESTION_WEBDIR . '/ajax/export_excel.php?' . http_build_query($export_params);
    $export_button = "<a href='" . htmlspecialchars($export_url, ENT_QUOTES, 'UTF-8')
        . "' class='btn btn-sm btn-success flex-shrink-0 align-self-center'><i class='fa-solid fa-file-excel me-1'></i>"
        . htmlspecialchars(__('Exporter Excel', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</a>";
    // « Actions → Exporter en Excel » : le fichier des seules lignes cochées part au retour ici, même période.
    PluginPrintgestionBillingview::emitQueuedExport($export_url);
}
PluginPrintgestionMenu::showTabBar('co_bill', true, '', $export_button);

// ── Formulaire de filtres (GET, params pg_*) ─────────────────────────────────
echo "<form method='get' class='card mb-3' id='pc-filters-billing'>";
echo "<div class='card-body'>";
echo "<div class='row g-3 align-items-end'>";

echo "<div class='col-md-3'><label class='form-label mb-1'>" . __('Période', 'printgestion') . "</label>";
Dropdown::showFromArray('pg_period', PluginPrintgestionPeriod::getChoices(null, $period), ['value' => $period, 'width' => '100%']);
// Dates de chaque période prédéfinie, calculées par le serveur, pour remplir les champs Début / Fin.
echo PluginPrintgestionUi::jsonData('pc-billing-periods', PluginPrintgestionPeriod::getBounds(null, $period), 'PC_BILLING_PERIODS');
echo "</div>";

$dates_display = ($period === 'custom') ? '' : 'display:none;';
echo "<div class='col-md-2' id='pc-billing-col-start' style='{$dates_display}'>"
    . "<label class='form-label mb-1'>" . __('Début', 'printgestion') . "</label>";
echo "<input type='date' class='form-control' name='pg_start' value='"
    . htmlspecialchars($start, ENT_QUOTES, 'UTF-8') . "'></div>";
echo "<div class='col-md-2' id='pc-billing-col-end' style='{$dates_display}'>"
    . "<label class='form-label mb-1'>" . __('Fin', 'printgestion') . "</label>";
echo "<input type='date' class='form-control' name='pg_end' value='"
    . htmlspecialchars($end, ENT_QUOTES, 'UTF-8') . "'></div>";

echo "<div class='col-md-3'><label class='form-label mb-1'>" . __('Client', 'printgestion')
    . PluginPrintgestionUi::hint(__('Le client choisi et ses sous-entités, comme dans les envois programmés.', 'printgestion')) . "</label>";
Entity::dropdown([
    'name'                => 'pg_entities',
    'value'               => $entities_id ?? -1,
    'display_emptychoice' => true,
    'emptylabel'          => __('Tous', 'printgestion'),
]);
echo "</div>";

echo "<div class='col-md-2'><label class='form-label mb-1'>" . __('Vue', 'printgestion') . "</label>";
Dropdown::showFromArray('pg_view', [
    'printer' => __('Par imprimante', 'printgestion'),
    'client'  => __('Par client', 'printgestion'),
], ['value' => $view]);
echo "</div>";

echo "<div class='col-md-1'>"
    . "<button type='submit' class='btn btn-primary w-100'><i class='fa-solid fa-magnifying-glass'></i></button></div>";

// Critères d'affichage : cochés par défaut (imprimantes sous contrat, avec compteur, avec activité) ; décocher élargit.
echo "<div class='col-12'><div class='d-flex flex-wrap gap-4'>";
foreach ([
    'contract' => __('Liées à un contrat seulement', 'printgestion'),
    'counter'  => __('Avec au moins un compteur de pages', 'printgestion'),
    'activity' => __('Avec au moins une page imprimée sur la période', 'printgestion'),
] as $cle => $libelle) {
    echo "<div class='form-check form-switch mb-0'><input type='hidden' name='pg_{$cle}' value='0'>"
        . "<input type='checkbox' class='form-check-input' id='pg_{$cle}' name='pg_{$cle}' value='1'" . (!empty($filters[$cle]) ? ' checked' : '') . ">"
        . "<label class='form-check-label' for='pg_{$cle}'>" . htmlspecialchars($libelle, ENT_QUOTES, 'UTF-8') . "</label>"
        . ($cle === 'activity' && PluginPrintgestionBilling::getSettings()['show_unread']
            ? PluginPrintgestionUi::hint(__('Une imprimante sans relevé sur la période reste affichée, signalée « aucun relevé sur la période » : une absence de relevé ne se cache pas.', 'printgestion'))
            : '')
        . "</div>";
}
echo "</div></div>";

echo "</div></div></form>";

// ── Barre de stats (sur les lignes matérialisées) ────────────────────────────
$m = PluginPrintgestionBillingview::metricsForUser($uid, $view);
$cards = [
    ['count' => number_format($m['nb_printers'], 0, ',', ' '),
     'label' => __('Imprimantes', 'printgestion'), 'icon' => 'ti ti-printer', 'color' => 'primary'],
    ['count' => number_format($m['nb_clients'], 0, ',', ' '),
     'label' => __('Clients', 'printgestion'), 'icon' => 'ti ti-users', 'color' => 'azure'],
    ['count' => number_format($m['total_nb'] + $m['total_color'], 0, ',', ' '),
     'label'   => __('Pages totales', 'printgestion'),
     'tooltip' => __('Pages noir et blanc et couleur cumulées sur la période', 'printgestion'),
     'icon' => 'ti ti-file-text', 'color' => 'secondary'],
    ['count' => number_format($m['total_cost'], 2, ',', ' ') . ' €',
     'label' => __('Coût total', 'printgestion'), 'icon' => 'ti ti-cash', 'color' => 'green'],
];
// Lignes à regarder avant de facturer : la vignette n'apparaît que s'il y en a, et filtre le tableau sur elles.
if ($m['nb_flagged'] > 0) {
    $cards[] = [
        'count'   => number_format($m['nb_flagged'], 0, ',', ' '),
        'label'   => __('À vérifier', 'printgestion'),
        'tooltip' => __('Relevé sans compteur couleur, compteur remis à zéro, saut anormal, relevé client douteux, aucun relevé sur la période… La colonne « À vérifier » dit pourquoi ; aucune page n\'est retirée.', 'printgestion'),
        'icon'    => 'ti ti-alert-triangle', 'color' => 'orange',
        'url'     => PLUGIN_PRINTGESTION_WEBDIR . '/front/dashboard_billing.php?' . http_build_query(['criteria' => [['field' => 13, 'searchtype' => 'contains', 'value' => '!']]]),
    ];
}
PluginPrintgestionUi::statsBar($cards, 'printgestionBillingStatsBar');

// Rien à montrer : dire d'où vient le coût, pas un tableau vide.
if ((int) $m['nb_printers'] === 0) {
    echo PluginPrintgestionUi::emptyState(
        __('Aucun coût calculé sur la période. Le coût à la page se calcule à partir des compteurs de pages relevés par les sondes (un relevé par jour et par imprimante) et des tarifs du contrat (fiche du contrat, onglet Print Gestion). Si les relevés existent, élargir la période ou décocher un critère.', 'printgestion'),
        [
            __('Contrôle de la remontée', 'printgestion') => PLUGIN_PRINTGESTION_WEBDIR . '/front/collect.php',
            __('Liste contrats', 'printgestion')          => PLUGIN_PRINTGESTION_WEBDIR . '/front/list.php',
        ]
    );
}

// ── Tableau NATIF (moteur de recherche GLPI) ─────────────────────────────────
$itemtype = 'PluginPrintgestionBillingview';
$params   = Search::manageParams($itemtype, $_GET);
$params['target'] = PLUGIN_PRINTGESTION_WEBDIR . '/front/dashboard_billing.php';
if (!isset($_GET['sort'])) {
    $params['sort']  = 8;       // Coût total
    $params['order'] = 'DESC';
}
$forced = ($view === 'client')
    ? [80, 3, 4, 5, 8]              // Client, Imprimantes, Pages N&B, Pages Couleur, Coût
    : [1, 80, 2, 4, 5, 6, 7, 8];    // Imprimante, Client, Contrat, N&B, Couleur, Tarif N&B, Tarif Couleur, Coût
// Prix du contrat (forfait mensuel, rare) : colonne avant le coût seulement si la liste en contient un.
if ($m['total_price'] > 0) {
    array_splice($forced, count($forced) - 1, 0, [12]);
}
// Après le coût : le dernier relevé (vue par imprimante) et « À vérifier ».
if ($view !== 'client') {
    $forced[] = 14;
}
$forced[] = 13;
// « Dernière note » : seulement quand une imprimante de la liste en a une.
if ($view !== 'client' && PluginPrintgestionPrinternote::lastNotes($itemtype) !== []) {
    $forced[] = 15;
}

echo "<div class='search_page row'>";
echo "<div class='col search-container' data-glpi-search-container>";
// forcetoview (et non forcedisplay) : GLPI le garde quand le tableau se recharge (tri, filtre, page).
$params['forcetoview'] = $forced;
Search::showList($itemtype, $params);
echo "</div></div>";

echo "</div>"; // container-fluid

// ── Toggle dates selon la période (le submit reste un GET natif) ─────────────
echo <<<HTML
<script>
(function() {
  const periodEl = document.querySelector('#pc-filters-billing [name=pg_period]');
  const colStart = document.getElementById('pc-billing-col-start');
  const colEnd   = document.getElementById('pc-billing-col-end');
  const startEl  = document.querySelector('#pc-filters-billing [name=pg_start]');
  const endEl    = document.querySelector('#pc-filters-billing [name=pg_end]');
  function syncPeriodBounds() {
    if (!periodEl) return;
    const p = periodEl.value;
    const show = (p === 'custom');
    if (colStart) colStart.style.display = show ? '' : 'none';
    if (colEnd)   colEnd.style.display   = show ? '' : 'none';
    // Période prédéfinie (mois, trimestres) : les dates du serveur.
    const b = window.PC_BILLING_PERIODS && window.PC_BILLING_PERIODS[p];
    if (b) {
      if (startEl) startEl.value = b.start;
      if (endEl)   endEl.value   = b.end;
    }
  }
  if (periodEl) {
    periodEl.addEventListener('change', syncPeriodBounds);
    if (typeof jQuery !== 'undefined') { jQuery(periodEl).on('change', syncPeriodBounds); }
    syncPeriodBounds();
  }
})();
</script>
HTML;

// Bouton « Rafraîchir » de la barre d'onglets (script partagé), puis le menu clic droit « Ouvrir la fiche
// imprimante » par-dessus le tableau natif (vue par imprimante ; rien sur une ligne de client).
PluginPrintgestionDashboardactions::renderSharedAssets('billing');
PluginPrintgestionContextmenu::render(PluginPrintgestionBillingview::class);
PluginPrintgestionTonerchart::renderForList();

Html::footer();
