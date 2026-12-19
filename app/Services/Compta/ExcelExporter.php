<?php

namespace App\Services\Compta;

use App\Interfaces\Compta\AccountingExporterInterface;
use App\Models\PME\Invoice;
use App\Services\PME\CurrencyService;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ExcelExporter implements AccountingExporterInterface
{
    private const ACCOUNT_SALES = '710000';

    private const ACCOUNT_CLIENTS = '411000';

    private const ACCOUNT_VAT_COLLECTED = '445710';

    /** @param Collection<int, Invoice> $invoices */
    public function export(Collection $invoices): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Écritures comptables');

        $this->writeHeader($sheet);
        $row = 2;

        foreach ($invoices as $invoice) {
            $row = $this->writeInvoiceEntries($sheet, $invoice, $row);
        }

        $this->autoSizeColumns($sheet);

        $tempFile = tempnam(sys_get_temp_dir(), 'export_').'.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->save($tempFile);

        return $tempFile;
    }

    public function mimeType(): string
    {
        return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }

    public function filename(string $period): string
    {
        return sprintf('export-comptable-%s-%s.xlsx', $period, now()->format('Ymd-His'));
    }

    private function writeHeader(Worksheet $sheet): void
    {
        $headers = [
            'Date pièce',
            'Code journal',
            'N° pièce',
            'N° compte',
            'Libellé écriture',
            'Débit',
            'Crédit',
            'Devise',
            'Client',
            'Entreprise',
        ];

        foreach ($headers as $col => $header) {
            $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($col + 1).'1');
            $cell->setValue($header);
        }

        $headerRange = 'A1:J1';
        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF'], 'size' => 11],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '024D4D']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN]],
        ]);

        $sheet->getRowDimension(1)->setRowHeight(28);
    }

    private function writeInvoiceEntries(
        Worksheet $sheet,
        Invoice $invoice,
        int $row,
    ): int {
        $date = $invoice->issued_at?->format('d/m/Y') ?? '';
        $journal = 'VE';
        $reference = $invoice->reference ?? '';
        $clientName = $invoice->client?->name ?? '';
        $companyName = $invoice->company?->name ?? '';
        // Montants stockés dans la plus petite unité de la devise : le FCFA tel
        // quel, l'EUR/USD en centimes. Le cabinet attend les valeurs réelles.
        $currency = $invoice->currency ?? 'XOF';
        $subtotal = CurrencyService::toMajorUnits((int) $invoice->subtotal, $currency);
        $taxAmount = CurrencyService::toMajorUnits((int) $invoice->tax_amount, $currency);
        $total = CurrencyService::toMajorUnits((int) $invoice->total, $currency);
        $amountFormat = CurrencyService::hasDecimals($currency) ? '#,##0.00' : '#,##0';

        // Ligne 1 : Débit 411000 Clients (TTC)
        $this->writeRow($sheet, $row, [
            $date,
            $journal,
            $reference,
            self::ACCOUNT_CLIENTS,
            'Facture '.$reference.' - '.$clientName,
            $total,
            '',
            $currency,
            $clientName,
            $companyName,
        ], $amountFormat);
        $row++;

        // Ligne 2 : Crédit 710000 Ventes (HT)
        $this->writeRow($sheet, $row, [
            $date,
            $journal,
            $reference,
            self::ACCOUNT_SALES,
            'Facture '.$reference.' - '.$clientName,
            '',
            $subtotal,
            $currency,
            $clientName,
            $companyName,
        ], $amountFormat);
        $row++;

        // Ligne 3 : Crédit 445710 TVA collectée (si TVA > 0)
        if ($taxAmount > 0) {
            $this->writeRow($sheet, $row, [
                $date,
                $journal,
                $reference,
                self::ACCOUNT_VAT_COLLECTED,
                'TVA Facture '.$reference.' - '.$clientName,
                '',
                $taxAmount,
                $currency,
                $clientName,
                $companyName,
            ], $amountFormat);
            $row++;
        }

        return $row;
    }

    /** @param array<int, mixed> $values */
    /** @param array<int, string|int|float> $values */
    private function writeRow(
        Worksheet $sheet,
        int $row,
        array $values,
        string $amountFormat,
    ): void {
        foreach ($values as $col => $value) {
            $colLetter = Coordinate::stringFromColumnIndex($col + 1);
            $cell = $sheet->getCell($colLetter.$row);

            // Tout texte est écrit en chaîne explicite : les noms de client,
            // d'entreprise et les références viennent des PME et ne doivent
            // jamais être interprétés comme formule (« =HYPERLINK(...) ») dans
            // le tableur du cabinet. Les codes comptables (colonne D) aussi.
            if (is_string($value) || $colLetter === 'D') {
                $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);
            } else {
                $cell->setValue($value);
            }
        }

        // Format montant columns (Débit = F, Crédit = G)
        $sheet->getStyle("F{$row}")->getNumberFormat()->setFormatCode($amountFormat);
        $sheet->getStyle("G{$row}")->getNumberFormat()->setFormatCode($amountFormat);

        if ($row % 2 === 0) {
            $sheet->getStyle("A{$row}:J{$row}")->applyFromArray([
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'F8FAFA']],
            ]);
        }
    }

    private function autoSizeColumns(Worksheet $sheet): void
    {
        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }
}
