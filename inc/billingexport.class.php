<?php
/**
 * PluginPrintgestionBillingexport — le classeur Excel du coût à la page.
 *
 * Un seul endroit le fabrique : l'export de l'écran Facturation (ajax/export_excel.php, tout ou lignes cochées) et
 * l'envoi programmé des compteurs au commercial (PluginPrintgestionBillingschedule) produisent le même fichier, cellule
 * pour cellule. Vue par imprimante : un tableau regroupé par client, prix du contrat sur sa ligne, coût de chaque ligne
 * et totaux en formules (SOUS.TOTAL) ; vue par client : une ligne par client.
 *
 * Tout texte libre (nom d'imprimante, de client, de contrat, période) est écrit comme du texte : un nom qui commence
 * par « = » ne devient pas une formule, « 0012 » garde ses zéros, « TRUE » reste un mot.
 */

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBillingexport {

    /** Texte libre, écrit comme tel (jamais une formule, un nombre ou un booléen deviné par le tableur). */
    private static function text(Worksheet $sheet, string $cell, string $value): void {
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
    }

    /** Date d'un relevé (Y-m-d) en vraie date du tableur, au format jj/mm/aaaa ; vide s'il n'y en a pas. */
    private static function date(Worksheet $sheet, string $cell, ?string $date): void {
        if ($date === null || $date === '') {
            return;
        }
        $value = ExcelDate::stringToExcel($date);
        if ($value === false) {
            self::text($sheet, $cell, $date);
            return;
        }
        $sheet->setCellValue($cell, $value);
        $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('dd/mm/yyyy');
    }

    /** Nom de l'imprimante d'une ligne, avec sa partie de période quand la période a été coupée. */
    private static function printerLabel(array $row): string {
        $segment = (string) ($row['segment_label'] ?? '');
        return (string) $row['printer_name'] . ($segment !== '' ? ' — ' . $segment : '');
    }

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
            $cost_col  = $with_price ? 'G' : 'F';
            $check_col = $with_price ? 'H' : 'G';

            $sheet->fromArray(array_merge(
                [__('Client', 'printgestion'), __('Période', 'printgestion'), __('Imprimantes', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion')],
                $with_price ? [__('Prix du contrat (€)', 'printgestion')] : [],
                [__('Coût total (€)', 'printgestion'), __('À vérifier', 'printgestion')]
            ), null, 'A1');
            $sheet->getStyle("A1:{$check_col}1")->applyFromArray($headerStyle);

            $r = 2;
            foreach ($rows_by_client as $c) {
                // Montants du client : sommes des lignes arrondies (PluginPrintgestionBilling::groupByClient()).
                self::text($sheet, "A{$r}", (string) $c['entity_name']);
                self::text($sheet, "B{$r}", $period_label);
                $sheet->setCellValue("C{$r}", (int) $c['printers']);
                $sheet->setCellValue("D{$r}", (int) $c['pages_nb']);
                $sheet->setCellValue("E{$r}", (int) $c['pages_color']);
                if ($with_price) {
                    $price = round((float) ($c['contract_price_total'] ?? 0), 2);
                    if ($price > 0) {
                        $sheet->setCellValue("F{$r}", $price);
                    }
                }
                $sheet->setCellValue("{$cost_col}{$r}", round((float) $c['total_cost'], 2));
                if ((string) ($c['flags_text'] ?? '') !== '') {
                    self::text($sheet, "{$check_col}{$r}", (string) $c['flags_text']);
                }
                $r++;
            }
            $sheet->setCellValue("A{$r}", 'TOTAL');
            // Totaux en formules : ils suivent une correction faite à la main dans le fichier.
            if ($r > 2) {
                if ($with_price) {
                    $sheet->setCellValue("F{$r}", '=SUM(F2:F' . ($r - 1) . ')');
                }
                $sheet->setCellValue("{$cost_col}{$r}", "=SUM({$cost_col}2:{$cost_col}" . ($r - 1) . ')');
            } else {
                $sheet->setCellValue("{$cost_col}{$r}", 0);
            }
            $sheet->getStyle("A{$r}:{$check_col}{$r}")->applyFromArray($totalStyle);
            $sheet->getStyle("F2:{$cost_col}{$r}")->getNumberFormat()->setFormatCode($euro);
            $sheet->getStyle("D2:E{$r}")->getNumberFormat()->setFormatCode('#,##0');

            foreach (range('A', $check_col) as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

        } else {
            // Vue par imprimante : un seul tableau, regroupé par client — son nom et la période, ses imprimantes, son total —,
            // une ligne vide entre deux clients, et le total de tous les clients tout en bas à partir de deux. Coût de chaque
            // ligne et totaux en formules : ils suivent une correction faite à la main dans le fichier.
            $byEntity = [];
            foreach ($rows as $row) {
                $byEntity[(int) $row['entities_id']][] = $row;
            }

            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle(__('Par imprimante', 'printgestion'));
            if (empty($byEntity)) {
                $sheet->setCellValue('A1', __('Aucune donnée sur la période', 'printgestion'));
            } else {
                $sheet->fromArray([
                    __('Imprimante', 'printgestion'), __('Contrat', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion'),
                    __('Tarif N&B', 'printgestion'), __('Tarif Couleur', 'printgestion'), __('Coût total (€)', 'printgestion'),
                    __('Dernier relevé', 'printgestion'), __('À vérifier', 'printgestion'),
                ], null, 'A1');
                $sheet->getStyle('A1:I1')->applyFromArray($headerStyle);

                $r      = 2;
                $totals = [];
                foreach ($byEntity as $printers) {
                    $entity_name = (string) $printers[0]['entity_name'];
                    // Nom du client à gauche, période à droite, sur la même ligne.
                    self::text($sheet, "A{$r}", $entity_name);
                    $sheet->mergeCells("A{$r}:D{$r}");
                    self::text($sheet, "E{$r}", $period_label);
                    $sheet->mergeCells("E{$r}:I{$r}");
                    $sheet->getStyle("A{$r}:I{$r}")->applyFromArray($clientStyle);
                    $sheet->getStyle("E{$r}")->getFont()->setBold(false)->setSize(11);
                    $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    $r++;

                    $first = $r;
                    foreach ($printers as $p) {
                        // Coût de l'imprimante : ses pages seules, en formule (pages × tarifs, arrondi au centime comme le
                        // calcul) ; le prix du contrat a sa propre ligne juste dessous.
                        self::text($sheet, "A{$r}", self::printerLabel($p));
                        self::text($sheet, "B{$r}", (string) $p['contract_name']);
                        $sheet->setCellValue("C{$r}", (int) $p['pages_nb']);
                        $sheet->setCellValue("D{$r}", (int) $p['pages_color']);
                        $sheet->setCellValue("E{$r}", round((float) $p['rate_nb'], 6));
                        $sheet->setCellValue("F{$r}", round((float) $p['rate_color'], 6));
                        $sheet->setCellValue("G{$r}", "=ROUND(C{$r}*E{$r}+D{$r}*F{$r},2)");
                        self::date($sheet, "H{$r}", $p['last_reading'] ?? null);
                        if ((string) ($p['flags_text'] ?? '') !== '') {
                            self::text($sheet, "I{$r}", (string) $p['flags_text']);
                            if (!empty($p['to_check'])) {
                                $sheet->getStyle("I{$r}")->getFont()->getColor()->setRGB('B45309');
                            }
                        }
                        $r++;
                        // Prix du contrat (forfait mensuel × mois de la période) : une ligne seulement s'il y en a un, comptée
                        // dans le total du client par la même SOMME de la colonne G.
                        $price = round((float) ($p['contract_price_total'] ?? 0), 2);
                        if ($price > 0) {
                            self::text($sheet, "A{$r}", sprintf(__('Prix du contrat : %s', 'printgestion'),
                                PluginPrintgestionPrinterrate::describeContractPrice((float) $p['contract_price'], (float) $p['months'], false)));
                            $sheet->mergeCells("A{$r}:F{$r}");
                            $sheet->setCellValue("G{$r}", $price);
                            $sheet->getStyle("A{$r}:G{$r}")->getFont()->setItalic(true);
                            $sheet->getStyle("A{$r}")->getAlignment()->setIndent(2);
                            $r++;
                        }
                    }
                    $last = $r - 1;

                    self::text($sheet, "A{$r}", sprintf(__('Total %s', 'printgestion'), $entity_name));
                    // SOUS.TOTAL : le total de tous les clients l'ignore, une seule plage suffit (jamais une formule trop longue).
                    foreach (['C', 'D', 'G'] as $col) {
                        $sheet->setCellValue("{$col}{$r}", "=SUBTOTAL(9,{$col}{$first}:{$col}{$last})");
                    }
                    $sheet->getStyle("A{$r}:I{$r}")->applyFromArray($clientTotalStyle);
                    $sheet->getStyle("E{$first}:F{$last}")->getNumberFormat()->setFormatCode('0.000000');
                    $sheet->getStyle("G{$first}:G{$r}")->getNumberFormat()->setFormatCode($euro);
                    $sheet->getStyle("C{$first}:D{$r}")->getNumberFormat()->setFormatCode('#,##0');
                    $totals[] = $r;
                    $r += 2;    // une ligne vide avant le client suivant
                }

                // Total de tous les clients, à partir de deux, après la ligne vide qui suit le dernier client.
                if (count($totals) >= 2) {
                    $sheet->setCellValue("A{$r}", __('TOTAL DES CLIENTS', 'printgestion'));
                    // Toute la colonne : les SOUS.TOTAL des clients n'y comptent pas deux fois (1 300 clients tiennent dans la
                    // formule, une somme des totaux un par un dépassait la longueur permise par Excel).
                    foreach (['C', 'D', 'G'] as $col) {
                        $sheet->setCellValue("{$col}{$r}", "=SUBTOTAL(9,{$col}2:{$col}" . ($r - 1) . ')');
                    }
                    $sheet->getStyle("A{$r}:I{$r}")->applyFromArray($grandTotalStyle);
                    $sheet->getStyle("C{$r}:D{$r}")->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle("G{$r}")->getNumberFormat()->setFormatCode($euro);
                }

                foreach (range('A', 'H') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
                // « À vérifier » peut être long : largeur fixe, texte à la ligne.
                $sheet->getColumnDimension('I')->setWidth(60);
                $sheet->getStyle('I2:I' . max(2, $r))->getAlignment()->setWrapText(true);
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
            __('Dernier relevé', 'printgestion'), __('À vérifier', 'printgestion'),
        ], null, 'A1');
        $sheet->getStyle('A1:K1')->applyFromArray([
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $r = 2;
        foreach ($rows as $row) {
            self::text($sheet, "A{$r}", (string) $row['entity_name']);
            self::text($sheet, "B{$r}", self::printerLabel($row));
            // Texte explicite : un numéro de série tout en chiffres garde ses zéros.
            self::text($sheet, "C{$r}", (string) ($row['serial'] ?? ''));
            // Zéros écrits (comparaison stricte : sans elle, fromArray() saute les 0 comme des cellules vides).
            $sheet->fromArray([
                (int) ($row['start_nb'] ?? 0), (int) ($row['end_nb'] ?? 0), (int) $row['pages_nb'],
                (int) ($row['start_color'] ?? 0), (int) ($row['end_color'] ?? 0), (int) $row['pages_color'],
            ], null, "D{$r}", true);
            self::date($sheet, "J{$r}", $row['last_reading'] ?? null);
            if ((string) ($row['flags_text'] ?? '') !== '') {
                self::text($sheet, "K{$r}", (string) $row['flags_text']);
            }
            $r++;
        }
        if ($r > 2) {
            $sheet->getStyle('D2:I' . ($r - 1))->getNumberFormat()->setFormatCode('#,##0');
        }
        self::text($sheet, 'A' . ($r + 1), $period_label);
        $sheet->getStyle('A' . ($r + 1))->getFont()->setItalic(true);
        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getColumnDimension('K')->setWidth(60);
        $sheet->getStyle('K2:K' . max(2, $r))->getAlignment()->setWrapText(true);
        $sheet->freezePane('A2');
        $spreadsheet->setActiveSheetIndex(0);
    }
}
