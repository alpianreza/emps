<?php

namespace App\Modules\PermanentEmployment\Enums;

enum SystemRecommendation: string
{
    case RECOMMEND_PERMANENT = 'recommend_permanent';
    case RECOMMEND_WITH_REVIEW = 'recommend_with_review';
    case EXTEND_CONTRACT = 'extend_contract';
    case NOT_RECOMMENDED = 'not_recommended';
    case BLOCKED_INCOMPLETE_DATA = 'blocked_incomplete_data';

    public function label(): string
    {
        return match ($this) {
            self::RECOMMEND_PERMANENT => 'Direkomendasikan Karyawan Tetap (PKWTT)',
            self::RECOMMEND_WITH_REVIEW => 'Pertimbangan Khusus Manajemen',
            self::EXTEND_CONTRACT => 'Disarankan Perpanjang Kontrak (PKWT)',
            self::NOT_RECOMMENDED => 'Belum Direkomendasikan',
            self::BLOCKED_INCOMPLETE_DATA => 'Diblokir — Data Belum Lengkap',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::RECOMMEND_PERMANENT => 'Rekomendasi PKWTT',
            self::RECOMMEND_WITH_REVIEW => 'Perlu Review',
            self::EXTEND_CONTRACT => 'Perpanjang PKWT',
            self::NOT_RECOMMENDED => 'Tidak Direkomendasi',
            self::BLOCKED_INCOMPLETE_DATA => 'Diblokir (Pending)',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::RECOMMEND_PERMANENT => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::RECOMMEND_WITH_REVIEW => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::EXTEND_CONTRACT => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::NOT_RECOMMENDED => 'bg-red-50 text-red-700 ring-red-600/20',
            self::BLOCKED_INCOMPLETE_DATA => 'bg-slate-100 text-slate-700 ring-slate-500/20',
        };
    }
}
