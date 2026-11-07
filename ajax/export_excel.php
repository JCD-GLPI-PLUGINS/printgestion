<?php
include('../../../inc/includes.php');

Session::checkLoginUser();
Session::checkRight('plugin_printgestion_billing', CREATE);

$plugin = new Plugin();
if (!$plugin->isInstalled('printgestion') || !$plugin->isActivated('printgestion')
    || !PluginPrintgestionConfig::isFeatureEnabled('cout')) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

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
$rows_by_client = PluginPrintgestionBilling::groupByClient($rows);

$spreadsheet = new Spreadsheet();

$headerStyle = [
    'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
    'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
];
$totalStyle = ['font' => ['bold' => true]];
// Vue par imprimante : ligne du client (nom, période), total du client, total de tous les clients.
$clientStyle = [
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'DDEBF7']],
    'font' => ['bold' => true, 'color' => ['rgb' => '1F4E79'], 'size' => 12],
];
$clientTotalStyle = [
    'font'    => ['bold' => true],
    'borders' => ['top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '1F4E79']]],
];
$grandTotalStyle = [
    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
];
$euro = '#,##0.00 "€"';

if ($view === 'client') {
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle(__('Par client', 'printgestion'));

    $sheet->fromArray(
        [__('Client', 'printgestion'), __('Période', 'printgestion'), __('Imprimantes', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion'), __('Coût total (€)', 'printgestion')],
        null,
        'A1'
    );
    $sheet->getStyle('A1:F1')->applyFromArray($headerStyle);

    $r = 2;
    $tot_cost = 0.0;
    foreach ($rows_by_client as $c) {
        // Zéros écrits (comparaison stricte : sans elle, fromArray() saute les 0 comme des cellules vides).
        $sheet->fromArray([
            $c['entity_name'],
            $period_label,
            (int)$c['printers'],
            (int)$c['pages_nb'],
            (int)$c['pages_color'],
            round((float)$c['total_cost'], 2),
        ], null, "A{$r}", true);
        $tot_cost += (float)$c['total_cost'];
        $r++;
    }
    $sheet->setCellValue("A{$r}", 'TOTAL');
    $sheet->setCellValue("F{$r}", round($tot_cost, 2));
    $sheet->getStyle("A{$r}:F{$r}")->applyFromArray($totalStyle);
    $sheet->getStyle("F2:F{$r}")->getNumberFormat()->setFormatCode($euro);

    foreach (range('A', 'F') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

} else {
    // Vue par imprimante : un seul tableau, regroupé par client — son nom et la période, ses imprimantes, son total —,
    // une ligne vide entre deux clients, et le total de tous les clients tout en bas à partir de deux. Totaux en
    // formules (SOMME) : ils suivent une correction faite à la main dans le fichier.
    $byEntity = [];
    foreach ($rows as $row) {
        $byEntity[(string) $row['entity_name']][] = $row;
    }

    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle(__('Par imprimante', 'printgestion'));
    if (empty($byEntity)) {
        $sheet->setCellValue('A1', __('Aucune donnée sur la période', 'printgestion'));
    } else {
        $sheet->fromArray([
            __('Imprimante', 'printgestion'), __('Contrat', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion'),
            __('Tarif N&B', 'printgestion'), __('Tarif Couleur', 'printgestion'), __('Coût total (€)', 'printgestion'),
        ], null, 'A1');
        $sheet->getStyle('A1:G1')->applyFromArray($headerStyle);

        $r      = 2;
        $totals = [];
        foreach ($byEntity as $entity_name => $printers) {
            // Nom du client à gauche, période à droite, sur la même ligne.
            $sheet->setCellValue("A{$r}", $entity_name);
            $sheet->mergeCells("A{$r}:D{$r}");
            $sheet->setCellValue("E{$r}", $period_label);
            $sheet->mergeCells("E{$r}:G{$r}");
            $sheet->getStyle("A{$r}:G{$r}")->applyFromArray($clientStyle);
            $sheet->getStyle("E{$r}")->getFont()->setBold(false)->setSize(11);
            $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $r++;

            $first = $r;
            foreach ($printers as $p) {
                // Zéros écrits (comparaison stricte : sans elle, fromArray() saute les 0 comme des cellules vides).
                $sheet->fromArray([
                    $p['printer_name'],
                    $p['contract_name'],
                    (int)$p['pages_nb'],
                    (int)$p['pages_color'],
                    round((float)$p['rate_nb'], 6),
                    round((float)$p['rate_color'], 6),
                    round((float)$p['total_cost'], 2),
                ], null, "A{$r}", true);
                $r++;
            }
            $last = $r - 1;

            $sheet->setCellValue("A{$r}", sprintf(__('Total %s', 'printgestion'), $entity_name));
            foreach (['C', 'D', 'G'] as $col) {
                $sheet->setCellValue("{$col}{$r}", "=SUM({$col}{$first}:{$col}{$last})");
            }
            $sheet->getStyle("A{$r}:G{$r}")->applyFromArray($clientTotalStyle);
            $sheet->getStyle("E{$first}:F{$last}")->getNumberFormat()->setFormatCode('0.000000');
            $sheet->getStyle("G{$first}:G{$r}")->getNumberFormat()->setFormatCode($euro);
            $sheet->getStyle("C{$first}:D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $totals[] = $r;
            $r += 2;    // une ligne vide avant le client suivant
        }

        // Total de tous les clients, à partir de deux, après la ligne vide qui suit le dernier client.
        if (count($totals) >= 2) {
            $sheet->setCellValue("A{$r}", __('TOTAL DES CLIENTS', 'printgestion'));
            foreach (['C', 'D', 'G'] as $col) {
                $sheet->setCellValue("{$col}{$r}", '=' . implode('+', array_map(static fn(int $row) => $col . $row, $totals)));
            }
            $sheet->getStyle("A{$r}:G{$r}")->applyFromArray($grandTotalStyle);
            $sheet->getStyle("C{$r}:D{$r}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode($euro);
        }

        foreach (range('A', 'G') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
    }
}

$filename = 'Print Gestion_' . $start . '_' . $end . '.xlsx';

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
    sprintf('%d imprimante(s), vue %s, du %s au %s', count($rows), $view, $start, $end)
);
exit;
