<?php

namespace App\Modules\FiveS\Enums;

enum FindingStatus: string
{
    case OPEN = 'open';
    case IN_PROGRESS = 'in_progress';
    case CLOSED = 'closed';
    case DISMISSED = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Terbuka',
            self::IN_PROGRESS => 'Dalam Perbaikan',
            self::CLOSED => 'Ditutup / Selesai',
            self::DISMISSED => 'Dibatalkan',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::OPEN => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::IN_PROGRESS => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::CLOSED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::DISMISSED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
