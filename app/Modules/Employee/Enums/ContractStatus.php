<?php

namespace App\Modules\Employee\Enums;

enum ContractStatus: string
{
    case ACTIVE = 'active';
    case COMPLETED = 'completed';
    case RENEWED = 'renewed';
    case CONVERTED_KARTAP = 'converted_kartap';
    case TERMINATED = 'terminated';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Aktif',
            self::COMPLETED => 'Selesai',
            self::RENEWED => 'Diperpanjang',
            self::CONVERTED_KARTAP => 'Diangkat Karyawan Tetap',
            self::TERMINATED => 'Diakhiri',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::ACTIVE => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::COMPLETED, self::RENEWED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
            self::CONVERTED_KARTAP => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::TERMINATED => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
