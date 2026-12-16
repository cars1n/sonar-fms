<?php

namespace App\Exports;

use Brick\Money\Currency;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class ReceivablesWorkbook
{
    public function build(StudentReceivables $report): Spreadsheet
    {
        $rows = $report->rows();
        $school = $report->school;
        $code = $school->currency->code;
        $digits = Currency::of($code)->getDefaultFractionDigits();
        $scale = 10 ** $digits;
        $format = '#,##0'.($digits ? '.'.str_repeat('0', $digits) : '');
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $sheet = $book->getActiveSheet()->setTitle('Receivables');
        $sheet->setShowGridlines(false);
        $sheet->freezePane('C6');
        $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 5);
        $sheet->getDefaultRowDimension()->setRowHeight(18);
        foreach (['A' => 21, 'B' => 34, 'C' => 18, 'D' => 17, 'E' => 16, 'F' => 18, 'G' => 17, 'H' => 16, 'I' => 19, 'J' => 16] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $asOf = $report->end->subDay()->format('d M Y');
        $provisional = now($school->timezone)->lt($report->end) ? '   •   Provisional' : '';
        $sheet->mergeCells('A1:J1')->setCellValueExplicit('A1', $school->name.'   /   Student receivables   /   '.$asOf.'   ('.$code.')'.$provisional, DataType::TYPE_STRING);
        $sheet->getRowDimension(1)->setRowHeight(28);
        $this->band($sheet, 'A1:J1', '164E63', 'FFFFFF');
        $sheet->getStyle('A1')->getFont()->setSize(14);
        $sheet->mergeCells('A2:J2')->setCellValue('A2', 'Opening balance + charges (including tax) − discounts + adjustments − payments + refunds = closing balance. Parentheses indicate a credit or reduction.');
        $sheet->mergeCells('A3:J3')->setCellValue('A3', 'Includes students with activity or a balance carried forward. Adjustments reflect payment schedules and reversals. Filter Status to find outstanding balances.');
        $sheet->getStyle('A2:J3')->getFont()->getColor()->setRGB('475569');
        $sheet->mergeCells('A4:B4')->setCellValue('A4', 'School total  ·  '.count($rows).' students');
        $this->band($sheet, 'A4:J4', 'CFFAFE', '164E63');
        $sheet->fromArray(['Student number', 'Student', 'Opening balance', 'Charges', 'Discounts', 'Adjustments', 'Payments', 'Refunds', 'Closing balance', 'Status'], null, 'A5');
        $this->band($sheet, 'A5:J5', '0E7490', 'FFFFFF');
        $sheet->getRowDimension(5)->setRowHeight(23);
        $last = count($rows) + 5;
        foreach ($rows as $index => $row) {
            $r = $index + 6;
            // Treat identifiers and names as text, including leading zeros and formula-like input.
            $sheet->setCellValueExplicit("A$r", $row['number'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B$r", $row['name'], DataType::TYPE_STRING);
            foreach (['C' => 'opening', 'D' => 'charges', 'E' => 'discounts', 'F' => 'adjustments', 'G' => 'payments', 'H' => 'refunds'] as $column => $field) {
                $sheet->setCellValue($column.$r, $row[$field] / $scale);
            }
            $sheet->setCellValue("I$r", "=ROUND(C$r+D$r-E$r+F$r-G$r+H$r,$digits)");
            $sheet->setCellValue("J$r", "=IF(I$r>0,\"Outstanding\",IF(I$r<0,\"Credit\",\"Settled\"))");
            if ($index % 2 === 0) {
                $sheet->getStyle("A$r:J$r")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F1F5F9');
            }
        }
        foreach (range('C', 'I') as $column) {
            $sheet->setCellValue($column.'4', $rows ? "=ROUND(SUM({$column}6:$column$last),$digits)" : 0);
        }
        if ($rows) {
            $sheet->setAutoFilter("A5:J$last");
            $sheet->getStyle("I6:I$last")->getFont()->setBold(true)->getColor()->setRGB('155E75');
        } else {
            $sheet->mergeCells('A6:J6')->setCellValue('A6', 'No balances or activity for this month.');
        }
        $sheet->getStyle("C4:I$last")->getNumberFormat()->setFormatCode($format.';[Red]('.$format.');"-"');
        $sheet->getStyle("A1:J$last")->getAlignment()->setVertical('center');

        return $book;
    }

    private function band(Worksheet $sheet, string $range, string $fill, string $text): void
    {
        $style = $sheet->getStyle($range);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($fill);
        $style->getFont()->setBold(true)->getColor()->setRGB($text);
    }
}
