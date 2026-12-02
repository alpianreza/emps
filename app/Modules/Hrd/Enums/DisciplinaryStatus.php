<?php

namespace App\Modules\Hrd\Enums;

enum DisciplinaryStatus: string
{
    case ACTIVE = 'active';
    case EXPIRED = 'expired';
    case REVOKED = 'revoked';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Berlaku (Aktif)',
            self::EXPIRED => 'Kadaluarsa',
            self::REVOKED => 'Dicabut',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::ACTIVE => 'bg-red-50 text-red-700 ring-red-600/20',
            self::EXPIRED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
            self::REVOKED => 'bg-blue-50 text-blue-700 ring-blue-600/20',
        };
    }
}
