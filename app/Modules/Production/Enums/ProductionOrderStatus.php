<?php

namespace App\Modules\Production\Enums;

enum ProductionOrderStatus: string
{
    case PLANNED = 'planned';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case DELAYED = 'delayed';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PLANNED => 'Direncanakan',
            self::IN_PROGRESS => 'Sedang Berjalan',
            self::COMPLETED => 'Selesai',
            self::DELAYED => 'Terlambat',
            self::CANCELLED => 'Dibatalkan',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PLANNED => 'bg-slate-100 text-slate-700 ring-slate-500/20',
            self::IN_PROGRESS => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::COMPLETED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::DELAYED => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::CANCELLED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
