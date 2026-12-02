<?php

namespace App\Modules\Reporting\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class EpmsStyledExcelExport implements FromArray, ShouldAutoSize, WithStyles, WithTitle
{
    /**
     * @param  array{
     *   company_name: string,
     *   report_title: string,
     *   report_code: string,
     *   period_label: string,
     *   data_sources: string,
     *   snapshot_reference: string,
     *   formula_versions: string,
     *   generated_at: string,
     *   generated_by: string
     * }  $metadata
     * @param  list<string>  $headings
     * @param  list<list<mixed>>  $rows
     */
    public function __construct(
        private readonly string $sheetTitle,
        private readonly array $metadata,
        private readonly array $headings,
        private readonly array $rows,
    ) {}

    public function title(): string
    {
        return mb_substr(preg_replace('/[\\\\\\/\\?\\*\\[\\]:]/', '-', $this->sheetTitle) ?: 'Laporan', 0, 31);
    }

    /**
     * @return list<list<mixed>>
     */
    public function array(): array
    {
        $output = [
            [$this->metadata['company_name'].' — EPMS (Employee Performance Management System)'],
            [$this->metadata['report_title'].' ['.$this->metadata['report_code'].']'],
            ['Periode Kalkulasi', $this->metadata['period_label'], 'Dicetak Pada', $this->metadata['generated_at']],
            ['Sumber Data', $this->metadata['data_sources'], 'Dicetak Oleh', $this->metadata['generated_by']],
            ['Referensi Snapshot SHA-256', $this->metadata['snapshot_reference'], 'Versi Rumus', $this->metadata['formula_versions']],
            ['Prinsip Tata Kelola', 'THE SYSTEM MEASURES. DATA PROVES. MANAGEMENT DECIDES. (Data belum lengkap berstatus PENDING ASSESSMENT, bukan 0)'],
            [],
            $this->headings,
        ];

        foreach ($this->rows as $row) {
            $output[] = $row;
        }

        return $output;
    }

    public function styles(Worksheet $sheet): array
    {
        $colCount = max(4, count($this->headings));
        $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCount);
        $headerRow = 8;
        $lastRow = $headerRow + count($this->rows);

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->mergeCells("A2:{$lastCol}2");
        $sheet->mergeCells("B6:{$lastCol}6");

        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '0F172A']],
        ]);

        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '1E3A8A']],
        ]);

        $sheet->getStyle("A3:{$lastCol}6")->applyFromArray([
            'font' => ['size' => 9, 'color' => ['rgb' => '334155']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => 'F8FAFC'],
            ],
            'borders' => [
                'outline' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'CBD5E1']],
            ],
        ]);

        foreach ([3, 4, 5, 6] as $metaRow) {
            $sheet->getStyle("A{$metaRow}")->getFont()->setBold(true);
            if ($metaRow <= 5) {
                $sheet->getStyle("C{$metaRow}")->getFont()->setBold(true);
            }
        }

        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '0F172A'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(24);

        if ($lastRow > $headerRow) {
            $sheet->getStyle("A{$headerRow}:{$lastCol}{$lastRow}")->applyFromArray([
                'borders' => [
                    'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'E2E8F0']],
                ],
            ]);
            $sheet->getStyle('A'.($headerRow + 1).":{$lastCol}{$lastRow}")->getFont()->setSize(9.5);
        }

        $sheet->freezePane('A'.($headerRow + 1));

        return [];
    }
}
