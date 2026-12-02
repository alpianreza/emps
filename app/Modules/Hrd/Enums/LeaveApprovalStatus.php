<?php

namespace App\Modules\Hrd\Enums;

enum LeaveApprovalStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu Persetujuan',
            self::APPROVED => 'Disetujui',
            self::REJECTED => 'Ditolak',
            self::CANCELLED => 'Dibatalkan',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PENDING => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::APPROVED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::REJECTED => 'bg-red-50 text-red-700 ring-red-600/20',
            self::CANCELLED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
