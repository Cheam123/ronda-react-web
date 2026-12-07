<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\RegistersEventListeners;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;

class IFEReportExport implements FromArray, WithTitle, WithStyles, WithColumnFormatting, WithEvents, WithStrictNullComparison, ShouldAutoSize
{
    use RegistersEventListeners;

    protected $reports;

    public function __construct(array $reports)
    {
        $this->reports = $reports;
    }

    public function title(): string
    {
        return 'IFE Report';
    }

    public function array(): array
    {
        return $this->reports;
    }

    public function styles(Worksheet $sheet)
    {
    }

    public function columnFormats(): array
    {
        return [
            'A' => NumberFormat::FORMAT_GENERAL, // Created By
            'B' => NumberFormat::FORMAT_GENERAL, // Company Name
            'C' => NumberFormat::FORMAT_GENERAL, // Nature of Business
            'D' => NumberFormat::FORMAT_GENERAL, // Status
            'E' => NumberFormat::FORMAT_GENERAL, // Shop Name
            'F' => NumberFormat::FORMAT_GENERAL, // Problem Description
            'G' => NumberFormat::FORMAT_GENERAL, // Support Required
            'H' => NumberFormat::FORMAT_GENERAL, // Support Description
            'I' => NumberFormat::FORMAT_GENERAL, // Personal Remarks
            'J' => NumberFormat::FORMAT_GENERAL, // PIC Name
            'K' => NumberFormat::FORMAT_TEXT,    // Mobile Number
            'L' => NumberFormat::FORMAT_TEXT,    // Other Mobile Number
            'M' => NumberFormat::FORMAT_GENERAL, // Email
            'N' => NumberFormat::FORMAT_GENERAL, // Next Follow Up Date
            'O' => NumberFormat::FORMAT_GENERAL, // Next Follow Up Plan
            'P' => NumberFormat::FORMAT_GENERAL, // Location
            'Q' => NumberFormat::FORMAT_GENERAL, // Attachments
            'R' => NumberFormat::FORMAT_DATE_DATETIME, // Created At
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                // Style the header row
                $event->sheet->getStyle('A1:R1')->getFill()
                            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                            ->getStartColor()->setARGB('ECC608');

                $event->sheet->getDelegate()->getStyle('A1:R1')
                            ->getFont()
                            ->getColor()
                            ->setARGB('000000');
                
                $event->sheet->getDelegate()->getStyle('A1:R1')
                            ->getFont()
                            ->setBold(true);

                // Wrap text for all columns to ensure height autofit
                $event->sheet->getStyle('A:R')->getAlignment()->setWrapText(true);
                $event->sheet->getStyle('A:R')->getAlignment()->setVertical(\PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_TOP);
            },
        ];
    }
}
