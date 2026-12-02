<?php

namespace App\Modules\Hse\Enums;

enum ViolationStatus: string
{
    case REPORTED = 'reported';
    case VERIFIED = 'verified';
    case DISMISSED = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::REPORTED => 'Dilaporkan (Menunggu Verifikasi)',
            self::VERIFIED => 'Terverifikasi (Berlaku Penalti)',
            self::DISMISSED => 'Dibatalkan (0 Penalti)',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::REPORTED => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::VERIFIED => 'bg-red-50 text-red-700 ring-red-600/20',
            self::DISMISSED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
