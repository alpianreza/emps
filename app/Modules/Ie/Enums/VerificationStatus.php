<?php

namespace App\Modules\Ie\Enums;

enum VerificationStatus: string
{
    case PENDING = 'pending';
    case VERIFIED = 'verified';
    case REJECTED = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Menunggu Verifikasi',
            self::VERIFIED => 'Terverifikasi',
            self::REJECTED => 'Ditolak',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PENDING => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::VERIFIED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::REJECTED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
