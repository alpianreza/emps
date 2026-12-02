<?php

namespace App\Modules\Historical\Enums;

enum TrendDirection: string
{
    case IMPROVING = 'improving';
    case STABLE = 'stable';
    case DECLINING = 'declining';
    case INSUFFICIENT_DATA = 'insufficient_data';

    public function label(): string
    {
        return match ($this) {
            self::IMPROVING => 'Meningkat (Improving)',
            self::STABLE => 'Stabil (Stable)',
            self::DECLINING => 'Menurun (Declining)',
            self::INSUFFICIENT_DATA => 'Data 1 Tahun',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::IMPROVING => 'Meningkat',
            self::STABLE => 'Stabil',
            self::DECLINING => 'Menurun',
            self::INSUFFICIENT_DATA => '1 Tahun',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::IMPROVING => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::STABLE => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::DECLINING => 'bg-red-50 text-red-700 ring-red-600/20',
            self::INSUFFICIENT_DATA => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
