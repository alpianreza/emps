<?php

namespace App\Modules\Governance\Enums;

enum CorrectionStatus: string
{
    case PENDING_L1 = 'pending_l1';
    case PENDING_L2 = 'pending_l2';
    case APPROVED_APPLIED = 'approved_applied';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::PENDING_L1 => 'Menunggu Persetujuan Tahap 1 (HRD Manager)',
            self::PENDING_L2 => 'Menunggu Persetujuan Tahap 2 (Manajemen)',
            self::APPROVED_APPLIED => 'Disetujui & Diterapkan (Rekalkulasi Selesai)',
            self::REJECTED => 'Ditolak',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::PENDING_L1 => 'Menunggu Tahap 1',
            self::PENDING_L2 => 'Menunggu Tahap 2',
            self::APPROVED_APPLIED => 'Disetujui & Diterapkan',
            self::REJECTED => 'Ditolak',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PENDING_L1 => 'bg-amber-50 text-amber-800 ring-amber-600/20',
            self::PENDING_L2 => 'bg-blue-50 text-blue-800 ring-blue-600/20',
            self::APPROVED_APPLIED => 'bg-emerald-50 text-emerald-800 ring-emerald-600/20',
            self::REJECTED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
