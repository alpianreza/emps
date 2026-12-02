<?php

namespace App\Modules\Hse\Enums;

enum InspectionStatus: string
{
    case OPEN = 'open';
    case IN_PROGRESS = 'in_progress';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::OPEN => 'Temuan Terbuka',
            self::IN_PROGRESS => 'Tindak Lanjut Berjalan',
            self::CLOSED => 'Selesai / Ditutup',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::OPEN => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::IN_PROGRESS => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::CLOSED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        };
    }
}
