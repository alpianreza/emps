<?php

namespace App\Modules\Qc\Enums;

enum DefectSeverity: string
{
    case MINOR = 'minor';
    case MAJOR = 'major';
    case CRITICAL = 'critical';

    public function label(): string
    {
        return match ($this) {
            self::MINOR => 'Minor (0.5×)',
            self::MAJOR => 'Major (1.0×)',
            self::CRITICAL => 'Critical (2.0×)',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::MINOR => 'bg-slate-100 text-slate-700 ring-slate-500/20',
            self::MAJOR => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::CRITICAL => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
