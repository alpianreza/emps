<?php

namespace App\Modules\Employee\Enums;

enum EmploymentType: string
{
    case PKWT = 'pkwt';
    case PKWTT = 'pkwtt';
    case PROBATION = 'probation';
    case DAILY = 'daily';

    public function label(): string
    {
        return match ($this) {
            self::PKWT => 'Kontrak (PKWT)',
            self::PKWTT => 'Karyawan Tetap (PKWTT)',
            self::PROBATION => 'Masa Percobaan',
            self::DAILY => 'Harian Lepas',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PKWT => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::PKWTT => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::PROBATION => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::DAILY => 'bg-slate-100 text-slate-700 ring-slate-600/20',
        };
    }
}
