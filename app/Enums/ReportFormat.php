<?php

namespace App\Enums;

enum ReportFormat: string
{
    case Csv = 'csv';
    case Pdf = 'pdf';

    public function label(): string
    {
        return match ($this) {
            self::Csv => 'CSV',
            self::Pdf => 'PDF',
        };
    }
}
