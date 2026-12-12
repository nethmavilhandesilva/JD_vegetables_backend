<?php

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Excel file of the daily report: one sheet per report, every line of it. */
class DailyReportWorkbook
{
    public function make(array $r): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);
        foreach ($this->sheets($r) as $title => [$columns, $rows, $sum]) {
            if ($rows) {
                $this->sheet($book, $title, $columns, $rows, $sum);
            }
        }
        if (!$book->getSheetCount()) {
            $this->sheet($book, 'Daily report', ['date' => 'Date'], [['date' => $r['date']]], []);
        }
        $book->setActiveSheetIndex(0);
        $file = tempnam(sys_get_temp_dir(), 'rep');
        try {
            (new Xlsx($book))->save($file);
            return file_get_contents($file);
        } finally {
            @unlink($file);
            $book->disconnectWorksheets();
        }
    }

    /** title => [column key => heading, rows, columns added up at the bottom] */
    private function sheets(array $r): array
    {
        $status = ['cash' => 'Got cash', 'bank' => 'Deposited to bank', 'given' => 'Given to', 'credited' => 'Credited', 'returned' => 'Returned', '' => 'Waiting'];
        $cheques = array_map(fn ($c) => ['status' => trim(($status[$c['status']] ?? $c['status']) . ' ' . ($c['status'] === 'given' ? $c['given_to'] : ''))] + $c, $r['cheques']['rows'] ?? []);
        $lines = $r['lines']->map(fn ($l) => ['type' => $l['cash'] ? 'Cash' : 'Credit', 'bill_no' => $l['bill_no'] ?: 'Not printed'] + $l)->all();

        return [
            'Items' => [['code' => 'Code', 'item' => 'Item', 'weight' => 'Weight (kg)', 'packs' => 'Packs', 'price' => 'Average price', 'min_price' => 'Lowest price', 'max_price' => 'Highest price', 'price_before' => 'Last trading day price', 'sales' => 'Sales (Rs.)', 'profit' => 'Profit (Rs.)', 'margin' => 'Profit %'], $r['items'], ['weight', 'packs', 'sales', 'profit']],
            'Customers' => [['customer' => 'Customer', 'bills' => 'Bills', 'weight' => 'Weight (kg)', 'packs' => 'Packs', 'sales' => 'Sales (Rs.)', 'cash' => 'Of it cash (Rs.)', 'profit' => 'Profit (Rs.)'], $r['customers'], ['bills', 'weight', 'packs', 'sales', 'cash', 'profit']],
            'Customer bills' => [['bill_no' => 'Bill no', 'customer' => 'Customer', 'type' => 'Type', 'records' => 'Lines', 'weight' => 'Weight (kg)', 'packs' => 'Packs', 'sales' => 'Amount (Rs.)', 'profit' => 'Profit (Rs.)'], $r['bills'], ['records', 'weight', 'packs', 'sales', 'profit']],
            'Suppliers' => [['supplier' => 'Supplier', 'weight' => 'Weight (kg)', 'packs' => 'Packs', 'total' => 'Goods (Rs.)', 'bag_cost' => 'Bag cost (Rs.)', 'advance' => 'Advance (Rs.)', 'hire' => 'Hire (Rs.)', 'net' => 'To pay (Rs.)', 'profit' => 'Our profit (Rs.)'], $r['suppliers'], ['weight', 'packs', 'total', 'bag_cost', 'advance', 'hire', 'net', 'profit']],
            'All sales' => [['bill_no' => 'Bill no', 'customer' => 'Customer', 'type' => 'Type', 'supplier' => 'Supplier', 'supplier_bill_no' => 'Supplier bill', 'item' => 'Item', 'weight' => 'Weight (kg)', 'price' => 'Price', 'packs' => 'Packs', 'sales' => 'Amount (Rs.)', 'supplier_weight' => 'Supplier weight', 'supplier_price' => 'Supplier price', 'supplier_total' => 'Supplier total (Rs.)', 'profit' => 'Profit (Rs.)'], $lines, ['weight', 'packs', 'sales', 'supplier_weight', 'supplier_total', 'profit']],
            'Money owed to us' => [['customer' => 'Customer', 'name' => 'Name', 'bills' => 'Open bills', 'balance' => 'Balance (Rs.)', 'since' => 'Oldest open month', 'last_sale' => 'Last sale'], $r['debt']['rows'] ?? [], ['bills', 'balance']],
            'Payments received' => [['customer' => 'Customer', 'bill_no' => 'Bill no', 'amount' => 'Amount (Rs.)', 'note' => 'Note'], $r['received']['rows'] ?? [], ['amount']],
            'Cheques' => [['customer' => 'Customer', 'received' => 'Received', 'date' => 'Cheque date', 'amount' => 'Amount (Rs.)', 'status' => 'Status'], $cheques, ['amount']],
            'Stock' => [['supplier' => 'Supplier', 'item' => 'Item', 'bought' => 'Bought packs', 'sold' => 'Sold packs', 'sold_kg' => 'Sold (kg)', 'left' => 'Balance', 'note' => 'Note'], $r['stock']['rows'] ?? [], []],
            'Loans and expenses' => [['kind' => 'Type', 'who' => 'Code', 'description' => 'Description', 'way' => 'In / out', 'amount' => 'Amount (Rs.)'], $r['loans']['rows'] ?? [], []],
            'Supplier loans' => [['supplier' => 'Supplier', 'date' => 'Date', 'bill_no' => 'Bill no', 'amount' => 'Loan (Rs.)', 'received' => 'Received (Rs.)', 'balance' => 'Balance (Rs.)'], $r['supplier_loans']['rows'] ?? [], ['amount', 'received', 'balance']],
            'New Bills page' => [['bill_no' => 'Bill no', 'kind' => 'Bill type', 'code' => 'Code', 'packs' => 'Packs', 'weight' => 'Weight (kg)', 'gross' => 'Gross (Rs.)', 'commission' => 'Commission (Rs.)', 'net' => 'Net (Rs.)', 'paid' => 'Paid (Rs.)'], $r['new_bills']['rows'] ?? [], []],
            'Bag cost workers' => [['name' => 'Worker', 'salary' => 'Salary (Rs.)'], $r['workers']['rows'] ?? [], ['salary']],
            'Corrections' => [['type' => 'Change', 'bill_no' => 'Bill no', 'customer' => 'Customer', 'item' => 'Item', 'weight' => 'Weight (kg)', 'price' => 'Price', 'packs' => 'Packs', 'total' => 'Total (Rs.)'], $r['corrections']['rows'] ?? [], []],
        ];
    }

    private function sheet(Spreadsheet $book, string $title, array $columns, array $rows, array $sum): void
    {
        $sheet = $book->createSheet();
        $sheet->setTitle($title);
        $keys = array_keys($columns);
        $last = Coordinate::stringFromColumnIndex(count($keys));
        foreach (array_values($columns) as $i => $heading) {
            $sheet->setCellValueExplicit([$i + 1, 1], $heading, DataType::TYPE_STRING);
        }
        $y = 1;
        foreach ($rows as $row) {
            $y++;
            foreach ($keys as $i => $key) {
                $v = $row[$key] ?? null;
                if ($v === null || $v === '') {
                    continue;
                }
                // Text is always written as text: codes keep their zeros and nothing is read as a formula
                is_int($v) || is_float($v)
                    ? $sheet->setCellValueExplicit([$i + 1, $y], round($v, 3), DataType::TYPE_NUMERIC)
                    : $sheet->setCellValueExplicit([$i + 1, $y], (string) $v, DataType::TYPE_STRING);
            }
        }
        $end = $y;
        if ($sum) {
            $y++;
            $sheet->setCellValueExplicit([1, $y], 'Total', DataType::TYPE_STRING);
            foreach ($sum as $key) {
                $c = Coordinate::stringFromColumnIndex(array_search($key, $keys, true) + 1);
                $sheet->setCellValue("{$c}{$y}", "=SUM({$c}2:{$c}{$end})");
            }
            $sheet->getStyle("A{$y}:{$last}{$y}")->applyFromArray(['font' => ['bold' => true], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'DCEFF8']]]);
        }
        $sheet->getStyle("A2:{$last}{$y}")->getNumberFormat()->setFormatCode('#,##0.##;-#,##0.##;0');
        foreach ($keys as $i => $key) {
            $c = Coordinate::stringFromColumnIndex($i + 1);
            if (str_contains($columns[$key], 'Rs.') || str_contains($columns[$key], 'rice') || $key === 'margin') {
                $sheet->getStyle("{$c}2:{$c}{$y}")->getNumberFormat()->setFormatCode('#,##0.00');
            }
            $sheet->getColumnDimension($c)->setWidth(max(11, min(34, mb_strlen($columns[$key]) + 4)));
        }
        $sheet->getStyle("A1:{$last}1")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '0E4766']],
        ]);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$last}{$end}");
    }
}
