<?php

namespace App\Modules\Ie\Enums;

enum SkillType: string
{
    case OPERATION = 'operation';
    case MACHINE = 'machine';
    case QUALITY = 'quality';
    case TECHNICAL = 'technical';
    case ADMINISTRATIVE = 'administrative';

    public function label(): string
    {
        return match ($this) {
            self::OPERATION => 'Operasi Proses',
            self::MACHINE => 'Kompetensi Mesin',
            self::QUALITY => 'Kualitas & Inspeksi',
            self::TECHNICAL => 'Teknik / Engineering',
            self::ADMINISTRATIVE => 'Administrasi & Sistem',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::OPERATION => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::MACHINE => 'bg-indigo-50 text-indigo-700 ring-indigo-600/20',
            self::QUALITY => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::TECHNICAL => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::ADMINISTRATIVE => 'bg-slate-100 text-slate-700 ring-slate-500/20',
        };
    }
}
