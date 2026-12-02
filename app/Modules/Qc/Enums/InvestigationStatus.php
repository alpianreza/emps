<?php

namespace App\Modules\Qc\Enums;

enum InvestigationStatus: string
{
    case VERIFIED = 'verified';
    case UNDER_INVESTIGATION = 'under_investigation';
    case REATTRIBUTED = 'reattributed';
    case DISMISSED = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::VERIFIED => 'Terverifikasi',
            self::UNDER_INVESTIGATION => 'Dalam Investigasi',
            self::REATTRIBUTED => 'Diubah Atribusi (Koreksi)',
            self::DISMISSED => 'Dibatalkan / Bukan Defect',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::VERIFIED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::UNDER_INVESTIGATION => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::REATTRIBUTED => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::DISMISSED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
