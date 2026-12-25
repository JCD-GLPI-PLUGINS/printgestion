<?php
/**
 * PluginPrintgestionBillingexport — le classeur Excel du coût à la page.
 *
 * Un seul endroit le fabrique : l'export de l'écran Facturation (ajax/export_excel.php, tout ou lignes cochées) et
 * l'envoi programmé des compteurs au commercial (PluginPrintgestionBillingschedule) produisent le même fichier, cellule
 * pour cellule. Vue par imprimante : un tableau regroupé par client, chaque forfait sur sa ligne, coût de chaque ligne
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

    /**
     * Largeur du plus long texte écrit dans chaque colonne, par feuille : les colonnes prennent leur largeur à la fin
     * (applyWidths()). La largeur automatique du tableur mesurait chaque cellule à l'écriture : 9 s pour 2 500
     * imprimantes, contre quelques centièmes ici.
     */
    private static array $widths = [];

    /** Note la longueur d'un texte affiché dans la colonne de cette cellule (cellules fusionnées : jamais notées). */
    private static function measure(Worksheet $sheet, string $cell, string $shown): void {
        $key = spl_object_id($sheet) . '|' . preg_replace('/\d+$/', '', $cell);
        self::$widths[$key] = max(self::$widths[$key] ?? 0, mb_strlen($shown));
    }

    /** Largeur de ces colonnes d'après les textes notés (8 à 60 caractères), comme le ferait la largeur automatique. */
    private static function applyWidths(Worksheet $sheet, array $columns): void {
        foreach ($columns as $col) {
            $len = self::$widths[spl_object_id($sheet) . '|' . $col] ?? 0;
            $sheet->getColumnDimension($col)->setWidth(min(60, max(8, (int) ceil($len * 1.15) + 2)));
        }
    }

    /** Nombre tel que le tableur l'affichera (séparateur des milliers, décimales), pour la largeur de sa colonne. */
    private static function number(Worksheet $sheet, string $cell, $value, int $decimals = 0, string $suffix = ''): void {
        $sheet->setCellValue($cell, $value);
        self::measure($sheet, $cell, number_format((float) $value, $decimals, ',', ' ') . $suffix);
    }

    /** Texte libre, écrit comme tel (jamais une formule, un nombre ou un booléen deviné par le tableur). */
    private static function text(Worksheet $sheet, string $cell, string $value, bool $measure = true): void {
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
        if ($measure) {
            self::measure($sheet, $cell, $value);
        }
    }

    /**
     * Date d'un relevé (Y-m-d) en vraie date du tableur ; vide s'il n'y en a pas. Le format jj/mm/aaaa est posé une
     * fois sur toute la colonne par l'appelant (un style par cellule coûtait cher sur un gros parc).
     */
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
        self::measure($sheet, $cell, '00/00/0000');
    }

    /** Ligne d'en-tête (textes notés pour la largeur des colonnes, en gras : un peu plus larges). */
    private static function header(Worksheet $sheet, array $labels): void {
        $sheet->fromArray($labels, null, 'A1');
        $col = 'A';
        foreach ($labels as $label) {
            self::measure($sheet, $col . '1', $label . '  ');
            $col++;
        }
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
        self::$widths = [];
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

            // Colonne « Forfaits » seulement si au moins un client en a un : sinon le fichier ne change pas.
            $with_price = false;
            foreach ($rows_by_client as $c) {
                $with_price = $with_price || (float) ($c['contract_price_total'] ?? 0) > 0;
            }
            $cost_col  = $with_price ? 'G' : 'F';
            $check_col = $with_price ? 'H' : 'G';

            self::header($sheet, array_merge(
                [__('Client', 'printgestion'), __('Période', 'printgestion'), __('Imprimantes', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion')],
                $with_price ? [__('Forfaits (€)', 'printgestion')] : [],
                [__('Coût total (€)', 'printgestion'), __('À vérifier', 'printgestion')]
            ));
            $sheet->getStyle("A1:{$check_col}1")->applyFromArray($headerStyle);

            $r = 2;
            foreach ($rows_by_client as $c) {
                // Montants du client : sommes des lignes arrondies (PluginPrintgestionBilling::groupByClient()).
                self::text($sheet, "A{$r}", (string) $c['entity_name']);
                self::text($sheet, "B{$r}", $period_label);
                self::number($sheet, "C{$r}", (int) $c['printers']);
                self::number($sheet, "D{$r}", (int) $c['pages_nb']);
                self::number($sheet, "E{$r}", (int) $c['pages_color']);
                if ($with_price) {
                    $price = round((float) ($c['contract_price_total'] ?? 0), 2);
                    if ($price > 0) {
                        self::number($sheet, "F{$r}", $price, 2, ' €');
                    }
                }
                self::number($sheet, "{$cost_col}{$r}", round((float) $c['total_cost'], 2), 2, ' €');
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

            self::applyWidths($sheet, range('A', $check_col));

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
                self::header($sheet, [
                    __('Imprimante', 'printgestion'), __('Contrat', 'printgestion'), __('Pages N&B', 'printgestion'), __('Pages Couleur', 'printgestion'),
                    __('Tarif N&B', 'printgestion'), __('Tarif Couleur', 'printgestion'), __('Coût total (€)', 'printgestion'),
                    __('Dernier relevé', 'printgestion'), __('À vérifier', 'printgestion'),
                ]);
                $sheet->getStyle('A1:I1')->applyFromArray($headerStyle);

                $r      = 2;
                $totals = [];
                // Style orange des lignes à vérifier : créé une fois, puis repris tel quel (un style par cellule coûtait
                // cher sur un gros parc).
                $orange = null;
                // Lignes de client et de total : style posé sur la première, puis repris cellule par cellule.
                $xf = [];
                $rowStyle = static function (string $kind, int $r, callable $apply) use ($sheet, &$xf): void {
                    if (!isset($xf[$kind])) {
                        $apply();
                        foreach (range('A', 'I') as $c) {
                            $xf[$kind][$c] = $sheet->getCell("{$c}{$r}")->getXfIndex();
                        }
                        return;
                    }
                    foreach ($xf[$kind] as $c => $index) {
                        $sheet->getCell("{$c}{$r}")->setXfIndex($index);
                    }
                };
                foreach ($byEntity as $printers) {
                    $entity_name = (string) $printers[0]['entity_name'];
                    // Nom du client à gauche, période à droite, sur la même ligne (fusionnées : hors largeur des colonnes).
                    self::text($sheet, "A{$r}", $entity_name, false);
                    $sheet->mergeCells("A{$r}:D{$r}");
                    self::text($sheet, "E{$r}", $period_label, false);
                    $sheet->mergeCells("E{$r}:I{$r}");
                    $rowStyle('client', $r, static function () use ($sheet, $r, $clientStyle): void {
                        $sheet->getStyle("A{$r}:I{$r}")->applyFromArray($clientStyle);
                        $sheet->getStyle("E{$r}")->getFont()->setBold(false)->setSize(11);
                        $sheet->getStyle("E{$r}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    });
                    $r++;

                    $first = $r;
                    foreach ($printers as $p) {
                        if (PluginPrintgestionContractfee::isLine($p)) {
                            // Forfait d'un contrat, après les imprimantes du client : compté une fois, dans la même SOMME de la colonne G.
                            self::text($sheet, "A{$r}", PluginPrintgestionContractfee::label((string) $p['fee_name'])
                                . ((string) $p['segment_label'] !== '' ? ' (' . $p['segment_label'] . ')' : '') . ' : '
                                . PluginPrintgestionPrinterrate::describeContractPrice((float) $p['contract_price'], (float) $p['months'], false));
                            self::text($sheet, "B{$r}", (string) $p['contract_name']);
                            self::number($sheet, "G{$r}", round((float) $p['contract_price_total'], 2), 2, ' €');
                            $r++;
                            continue;
                        }
                        // Coût de l'imprimante : ses pages seules, en formule (pages × tarifs, arrondi au centime comme le
                        // calcul) ; son forfait a sa propre ligne juste dessous.
                        self::text($sheet, "A{$r}", self::printerLabel($p));
                        self::text($sheet, "B{$r}", (string) $p['contract_name']);
                        self::number($sheet, "C{$r}", (int) $p['pages_nb']);
                        self::number($sheet, "D{$r}", (int) $p['pages_color']);
                        self::number($sheet, "E{$r}", round((float) $p['rate_nb'], 6), 6);
                        self::number($sheet, "F{$r}", round((float) $p['rate_color'], 6), 6);
                        $sheet->setCellValue("G{$r}", "=ROUND(ROUND(C{$r}*E{$r}+D{$r}*F{$r},6),2)");
                        self::measure($sheet, "G{$r}", number_format((float) ($p['pages_cost'] ?? $p['total_cost'] ?? 0), 2, ',', ' ') . ' €');
                        self::date($sheet, "H{$r}", $p['last_reading'] ?? null);
                        if ((string) ($p['flags_text'] ?? '') !== '') {
                            self::text($sheet, "I{$r}", (string) $p['flags_text']);
                            if (!empty($p['to_check'])) {
                                if ($orange === null) {
                                    $sheet->getStyle("I{$r}")->getFont()->getColor()->setRGB('B45309');
                                    $orange = $sheet->getCell("I{$r}")->getXfIndex();
                                } else {
                                    $sheet->getCell("I{$r}")->setXfIndex($orange);
                                }
                            }
                        }
                        $r++;
                        // Forfait de l'imprimante (prix mensuel × mois de la période) : une ligne seulement s'il y en a un, comptée
                        // dans le total du client par la même SOMME de la colonne G.
                        $price = round((float) ($p['contract_price_total'] ?? 0), 2);
                        if ($price > 0) {
                            self::text($sheet, "A{$r}", sprintf(__('Forfait de l\'imprimante : %s', 'printgestion'),
                                PluginPrintgestionPrinterrate::describeContractPrice((float) $p['contract_price'], (float) $p['months'], false)), false);
                            $sheet->mergeCells("A{$r}:F{$r}");
                            self::number($sheet, "G{$r}", $price, 2, ' €');
                            $sheet->getStyle("A{$r}:G{$r}")->getFont()->setItalic(true);
                            $sheet->getStyle("A{$r}")->getAlignment()->setIndent(2);
                            $r++;
                        }
                    }
                    $last = $r - 1;

                    self::text($sheet, "A{$r}", sprintf(__('Total %s', 'printgestion'), $entity_name), false);
                    // SOUS.TOTAL : le total de tous les clients l'ignore, une seule plage suffit (jamais une formule trop longue).
                    foreach (['C', 'D', 'G'] as $col) {
                        $sheet->setCellValue("{$col}{$r}", "=SUBTOTAL(9,{$col}{$first}:{$col}{$last})");
                    }
                    $rowStyle('total', $r, static function () use ($sheet, $r, $clientTotalStyle): void {
                        $sheet->getStyle("A{$r}:I{$r}")->applyFromArray($clientTotalStyle);
                    });
                    $totals[] = $r;
                    $r += 2;    // une ligne vide avant le client suivant
                }

                // Formats des nombres : une fois pour toutes les lignes (pages, tarifs, coûts), pas client par client.
                if ($r > 2) {
                    $sheet->getStyle('C2:D' . ($r - 1))->getNumberFormat()->setFormatCode('#,##0');
                    $sheet->getStyle('E2:F' . ($r - 1))->getNumberFormat()->setFormatCode('0.000000');
                    $sheet->getStyle('G2:G' . ($r - 1))->getNumberFormat()->setFormatCode($euro);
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

                $sheet->getStyle('H2:H' . max(2, $r))->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                self::applyWidths($sheet, range('A', 'H'));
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
        self::header($sheet, [
            __('Client', 'printgestion'), __('Imprimante', 'printgestion'), __('N° de série', 'printgestion'),
            __('Compteur N&B début', 'printgestion'), __('Compteur N&B fin', 'printgestion'), __('Pages N&B', 'printgestion'),
            __('Compteur couleur début', 'printgestion'), __('Compteur couleur fin', 'printgestion'), __('Pages Couleur', 'printgestion'),
            __('Dernier relevé', 'printgestion'), __('À vérifier', 'printgestion'),
        ]);
        $sheet->getStyle('A1:K1')->applyFromArray([
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
        ]);
        $r = 2;
        foreach ($rows as $row) {
            if (PluginPrintgestionContractfee::isLine($row)) {
                // Un forfait n'a pas de compteur.
                continue;
            }
            self::text($sheet, "A{$r}", (string) $row['entity_name']);
            self::text($sheet, "B{$r}", self::printerLabel($row));
            // Texte explicite : un numéro de série tout en chiffres garde ses zéros.
            self::text($sheet, "C{$r}", (string) ($row['serial'] ?? ''));
            // Zéros écrits (comparaison stricte : sans elle, fromArray() saute les 0 comme des cellules vides).
            $counters = [
                (int) ($row['start_nb'] ?? 0), (int) ($row['end_nb'] ?? 0), (int) $row['pages_nb'],
                (int) ($row['start_color'] ?? 0), (int) ($row['end_color'] ?? 0), (int) $row['pages_color'],
            ];
            $sheet->fromArray($counters, null, "D{$r}", true);
            $col = 'D';
            foreach ($counters as $value) {
                self::measure($sheet, $col . $r, number_format($value, 0, ',', ' '));
                $col++;
            }
            self::date($sheet, "J{$r}", $row['last_reading'] ?? null);
            if ((string) ($row['flags_text'] ?? '') !== '') {
                self::text($sheet, "K{$r}", (string) $row['flags_text']);
            }
            $r++;
        }
        if ($r > 2) {
            $sheet->getStyle('D2:I' . ($r - 1))->getNumberFormat()->setFormatCode('#,##0');
        }
        self::text($sheet, 'A' . ($r + 1), $period_label, false);
        $sheet->getStyle('A' . ($r + 1))->getFont()->setItalic(true);
        $sheet->getStyle('J2:J' . max(2, $r))->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        self::applyWidths($sheet, range('A', 'J'));
        $sheet->getColumnDimension('K')->setWidth(60);
        $sheet->getStyle('K2:K' . max(2, $r))->getAlignment()->setWrapText(true);
        $sheet->freezePane('A2');
        $spreadsheet->setActiveSheetIndex(0);
    }
}
