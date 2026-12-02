<?php

namespace App\Modules\Scoring\Enums;

enum PeriodStatus: string
{
    case OPEN = 'open';
    case CALCULATING = 'calculating';
    case LOCKED = 'locked';
    case REOPENED = 'reopened';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Terbuka (Open)',
            self::CALCULATING => 'Menghitung...',
            self::LOCKED => 'Terkunci (Locked)',
            self::REOPENED => 'Dibuka Kembali (Audit)',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::OPEN => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::CALCULATING => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::LOCKED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::REOPENED => 'bg-orange-50 text-orange-700 ring-orange-600/20',
        };
    }

    public function allowsCalculation(): bool
    {
        return in_array($this, [self::OPEN, self::REOPENED], true);
    }
}
