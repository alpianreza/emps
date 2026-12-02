<?php

namespace App\Modules\Scoring\Enums;

enum PeriodType: string
{
    case MONTHLY = 'monthly';
    case QUARTERLY = 'quarterly';
    case ANNUAL = 'annual';

    public function label(): string
    {
        return match ($this) {
            self::MONTHLY => 'Bulanan',
            self::QUARTERLY => 'Kuartalan',
            self::ANNUAL => 'Tahunan',
        };
    }
}
