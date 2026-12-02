<?php

namespace App\Modules\Governance\Enums;

enum AnomalyStatus: string
{
    case OPEN = 'open';
    case INVESTIGATING = 'investigating';
    case RESOLVED = 'resolved';
    case DISMISSED = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Terbuka (Perlu Tinjauan)',
            self::INVESTIGATING => 'Sedang Diinvestigasi',
            self::RESOLVED => 'Terselesaikan',
            self::DISMISSED => 'Dinyatakan Wajar (Dismissed)',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::OPEN => 'bg-red-50 text-red-700 ring-red-600/20',
            self::INVESTIGATING => 'bg-amber-50 text-amber-800 ring-amber-600/20',
            self::RESOLVED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::DISMISSED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
