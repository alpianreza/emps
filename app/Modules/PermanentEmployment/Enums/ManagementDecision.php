<?php

namespace App\Modules\PermanentEmployment\Enums;

enum ManagementDecision: string
{
    case PENDING = 'pending';
    case APPROVED_PERMANENT = 'approved_permanent';
    case EXTEND_CONTRACT = 'extend_contract';
    case DEFERRED = 'deferred';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu Keputusan Manajemen',
            self::APPROVED_PERMANENT => 'Disetujui — Karyawan Tetap (PKWTT)',
            self::EXTEND_CONTRACT => 'Perpanjang Kontrak (PKWT)',
            self::DEFERRED => 'Tunda Evaluasi',
            self::REJECTED => 'Tidak Disetujui',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu',
            self::APPROVED_PERMANENT => 'Disetujui PKWTT',
            self::EXTEND_CONTRACT => 'Perpanjang PKWT',
            self::DEFERRED => 'Ditunda',
            self::REJECTED => 'Ditolak',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PENDING => 'bg-slate-100 text-slate-700 ring-slate-500/20',
            self::APPROVED_PERMANENT => 'bg-emerald-100 text-emerald-800 ring-emerald-700/20',
            self::EXTEND_CONTRACT => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::DEFERRED => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::REJECTED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
