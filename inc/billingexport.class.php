<?php
/**
 * PluginPrintgestionBillingexport — le classeur Excel du coût à la page.
 *
 * Un seul endroit le fabrique : l'export de l'écran Facturation (ajax/export_excel.php, tout ou lignes cochées) et
 * l'envoi programmé des compteurs au commercial (PluginPrintgestionBillingschedule) produisent le même fichier, cellule
 * pour cellule. Vue par imprimante : un tableau regroupé par client, prix du contrat sur sa ligne, totaux en formules ;
 * vue par client : une ligne par client.
 */

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBillingexport {

    /**
     * @param array  $rows         lignes de PluginPrintgestionBilling::computeForPeriod()
     * @param string $view         « printer » ou « client »
     * @param string $period_label période écrite à côté de chaque client (PluginPrintgestionPeriod::exportLabel())
     */
    public static function build(array $rows, string $view, string $period_label): Spreadsheet {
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

            // Colonne « Prix du contrat » seulement si au moins un client en a un (forfait rare) : sinon le fichier ne change pas.
            $with_price = false;
            foreach ($rows_by_client as $c) {
                $with_price = $with_price || (float) ($c['contract_price_total'] ?? 0) > 0;
            }
            $last_col = $with_price ? 'G' : 'F';

            $sheet->fromArray(array_merge(
                [__('Client', 'printgestion'), __('Période', 'printgestion'), __('Imprimantes', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion')],
                $with_price ? [__('Prix du contrat (€)', 'printgestion')] : [],
                [__('Coût total (€)', 'printgestion')]
            ), null, 'A1');
            $sheet->getStyle("A1:{$last_col}1")->applyFromArray($headerStyle);

            $r = 2;
            $tot_cost  = 0.0;
            $tot_price = 0.0;
            foreach ($rows_by_client as $c) {
                // Zéros écrits (comparaison stricte : sans elle, fromArray() saute les 0 comme des cellules vides).
                $price = round((float) ($c['contract_price_total'] ?? 0), 2);
                $sheet->fromArray(array_merge([
                    $c['entity_name'],
                    $period_label,
                    (int)$c['printers'],
                    (int)$c['pages_nb'],
                    (int)$c['pages_color'],
                ], $with_price ? [$price > 0 ? $price : null] : [], [
                    round((float)$c['total_cost'], 2),
                ]), null, "A{$r}", true);
                $tot_cost  += (float)$c['total_cost'];
                $tot_price += $price;
                $r++;
            }
            $sheet->setCellValue("A{$r}", 'TOTAL');
            if ($with_price) {
                $sheet->setCellValue("F{$r}", round($tot_price, 2));
            }
            $sheet->setCellValue("{$last_col}{$r}", round($tot_cost, 2));
            $sheet->getStyle("A{$r}:{$last_col}{$r}")->applyFromArray($totalStyle);
            $sheet->getStyle("F2:{$last_col}{$r}")->getNumberFormat()->setFormatCode($euro);

            foreach (range('A', $last_col) as $col) {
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
                        // Coût de l'imprimante : ses pages seules ; le prix du contrat a sa propre ligne juste dessous.
                        $sheet->fromArray([
                            $p['printer_name'],
                            $p['contract_name'],
                            (int)$p['pages_nb'],
                            (int)$p['pages_color'],
                            round((float)$p['rate_nb'], 6),
                            round((float)$p['rate_color'], 6),
                            round((float)($p['pages_cost'] ?? $p['total_cost']), 2),
                        ], null, "A{$r}", true);
                        $r++;
                        // Prix du contrat (forfait mensuel × mois de la période) : une ligne seulement s'il y en a un, comptée
                        // dans le total du client par la même SOMME de la colonne G.
                        $price = round((float) ($p['contract_price_total'] ?? 0), 2);
                        if ($price > 0) {
                            $sheet->setCellValue("A{$r}", sprintf(__('Prix du contrat : %s', 'printgestion'),
                                PluginPrintgestionPrinterrate::describeContractPrice((float) $p['contract_price'], (int) $p['months'], false)));
                            $sheet->mergeCells("A{$r}:F{$r}");
                            $sheet->setCellValue("G{$r}", $price);
                            $sheet->getStyle("A{$r}:G{$r}")->getFont()->setItalic(true);
                            $sheet->getStyle("A{$r}")->getAlignment()->setIndent(2);
                            $r++;
                        }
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

        return $spreadsheet;
    }

    /**
     * Feuille « Compteurs » : les relevés de début et de fin de période de chaque imprimante, N&B et couleur, à côté de
     * son numéro de série. Ajoutée au classeur de l'envoi programmé seulement : l'export de l'écran ne change pas.
     *
     * @param array $rows lignes de PluginPrintgestionBilling::computeForPeriod() (start_nb, end_nb, start_color, end_color)
     */
    public static function addCountersSheet(Spreadsheet $spreadsheet, array $rows, string $period_label): void {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(__('Compteurs', 'printgestion'));
        $sheet->fromArray([
            __('Client', 'printgestion'), __('Imprimante', 'printgestion'), __('N° de série', 'printgestion'),
            __('Compteur N&B début', 'printgestion'), __('Compteur N&B fin', 'printgestion'), __('Pages N&B', 'printgestion'),
            __('Compteur couleur début', 'printgestion'), __('Compteur couleur fin', 'printgestion'), __('Pages Couleur', 'printgestion'),
        ], null, 'A1');
        $sheet->getStyle('A1:I1')->applyFromArray([
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $r = 2;
        foreach ($rows as $row) {
            $sheet->setCellValue("A{$r}", (string) $row['entity_name']);
            $sheet->setCellValue("B{$r}", (string) $row['printer_name']);
            // Texte explicite : un numéro de série tout en chiffres garde ses zéros.
            $sheet->setCellValueExplicit("C{$r}", (string) ($row['serial'] ?? ''), DataType::TYPE_STRING);
            // Zéros écrits (comparaison stricte : sans elle, fromArray() saute les 0 comme des cellules vides).
            $sheet->fromArray([
                (int) ($row['start_nb'] ?? 0), (int) ($row['end_nb'] ?? 0), (int) $row['pages_nb'],
                (int) ($row['start_color'] ?? 0), (int) ($row['end_color'] ?? 0), (int) $row['pages_color'],
            ], null, "D{$r}", true);
            $r++;
        }
        if ($r > 2) {
            $sheet->getStyle('D2:I' . ($r - 1))->getNumberFormat()->setFormatCode('#,##0');
        }
        $sheet->setCellValue('A' . ($r + 1), $period_label);
        $sheet->getStyle('A' . ($r + 1))->getFont()->setItalic(true);
        foreach (range('A', 'I') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->freezePane('A2');
        $spreadsheet->setActiveSheetIndex(0);
    }
}
