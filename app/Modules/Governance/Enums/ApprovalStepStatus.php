<?php

namespace App\Modules\Governance\Enums;

enum ApprovalStepStatus: string
{
    case WAITING = 'waiting';
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::WAITING => 'Menunggu Tahap Sebelumnya',
            self::PENDING => 'Menunggu Persetujuan',
            self::APPROVED => 'Disetujui',
            self::REJECTED => 'Ditolak',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::WAITING => 'bg-slate-100 text-slate-600 ring-slate-500/20',
            self::PENDING => 'bg-amber-50 text-amber-800 ring-amber-600/20',
            self::APPROVED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::REJECTED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
