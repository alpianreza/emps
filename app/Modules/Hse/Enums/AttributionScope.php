<?php

namespace App\Modules\Hse\Enums;

enum AttributionScope: string
{
    case INDIVIDUAL = 'individual';
    case AREA_ONLY = 'area_only';

    public function label(): string
    {
        return match ($this) {
            self::INDIVIDUAL => 'Atribusi Individu (Pengaruhi Skor)',
            self::AREA_ONLY => 'Audit Area Saja (0 Penalti Individu)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::INDIVIDUAL => 'Individu',
            self::AREA_ONLY => 'Area Saja',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::INDIVIDUAL => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::AREA_ONLY => 'bg-slate-100 text-slate-700 ring-slate-500/20',
        };
    }
}
