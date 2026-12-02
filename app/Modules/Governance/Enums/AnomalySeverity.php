<?php

namespace App\Modules\Governance\Enums;

enum AnomalySeverity: string
{
    case LOW = 'low';
    case MEDIUM = 'medium';
    case HIGH = 'high';
    case CRITICAL = 'critical';

    public function label(): string
    {
        return match ($this) {
            self::LOW => 'Rendah',
            self::MEDIUM => 'Sedang',
            self::HIGH => 'Tinggi',
            self::CRITICAL => 'Kritis',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::LOW => 'bg-slate-100 text-slate-700 ring-slate-500/20',
            self::MEDIUM => 'bg-amber-50 text-amber-800 ring-amber-600/20',
            self::HIGH => 'bg-orange-50 text-orange-800 ring-orange-600/20',
            self::CRITICAL => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
