<?php

namespace App\Enums;

enum ReportStatus: string
{
    case Draft = 'draft';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
        };
    }
}
