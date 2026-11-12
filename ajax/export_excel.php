<?php
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_billing', CREATE);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('cout')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$start = (isset($_GET['start']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['start']))
    ? $_GET['start'] : date('Y-m-01');
$end   = (isset($_GET['end']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['end']))
    ? $_GET['end'] : date('Y-m-d');
$view = $_GET['view'] ?? 'printer';
if (!in_array($view, ['printer', 'client'], true)) {
    $view = 'printer';
}
$entities_id = (isset($_GET['entities_id']) && $_GET['entities_id'] !== '' && (int)$_GET['entities_id'] >= 0)
    ? (int)$_GET['entities_id']
    : null;
// Période écrite à côté de chaque client : « Période du … au … », et le trimestre quand c'en est un.
$period_label = PluginPrintgestionPeriod::exportLabel((string) ($_GET['period'] ?? ''), $start, $end);

// Mêmes critères que l'écran Facturation (cochés par défaut).
$filters = [
    'contract' => (string) ($_GET['contract'] ?? '1') === '1',
    'counter'  => (string) ($_GET['counter']  ?? '1') === '1',
    'activity' => (string) ($_GET['activity'] ?? '1') === '1',
];
// Même calcul en cache que l'écran (clé : période, client, critères, périmètre
// d'entités de la session) : l'export reprend les chiffres affichés sans tout
// recalculer ; recalcul seulement si le cache a expiré ou a été invalidé.
$started        = microtime(true);
$rows           = PluginPrintgestionBilling::computeForPeriodCached($start, $end, $entities_id, $filters);
// « Actions → Exporter en Excel » : seulement les imprimantes (ou les clients) des lignes cochées, même présentation.
$selection = !empty($_GET['selection']) ? PluginPrintgestionBillingview::getExportSelection() : null;
if ($selection !== null) {
    $keep_printers = array_flip(array_map('intval', $selection['printers'] ?? []));
    $keep_entities = array_flip(array_map('intval', $selection['entities'] ?? []));
    $rows = array_values(array_filter($rows, static fn(array $row) => isset($keep_printers[(int) $row['printers_id']])
        || isset($keep_entities[(int) $row['entities_id']])));
}
$spreadsheet = PluginPrintgestionBillingexport::build($rows, $view, $period_label);

$filename = 'Print Gestion_' . $start . '_' . $end . ($selection !== null ? '_selection' : '') . '.xlsx';

while (ob_get_level() > 0) { ob_end_clean(); }
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');

PluginPrintgestionLogger::duration(
    'facturation',
    'Export Excel du coût à la page',
    $started,
    sprintf('%d imprimante(s), vue %s, du %s au %s%s', count($rows), $view, $start, $end, $selection !== null ? ', lignes cochées' : '')
);
exit;
