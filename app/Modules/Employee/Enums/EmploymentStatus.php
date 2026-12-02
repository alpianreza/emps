<?php

namespace App\Modules\Employee\Enums;

enum EmploymentStatus: string
{
    case ACTIVE = 'active';
    case PROBATION = 'probation';
    case SUSPENDED = 'suspended';
    case RESIGNED = 'resigned';
    case TERMINATED = 'terminated';
    case RETIRED = 'retired';

    public function label(): string
    {
        return match ($this) {
            self::ACTIVE => 'Aktif',
            self::PROBATION => 'Percobaan',
            self::SUSPENDED => 'Skorsing',
            self::RESIGNED => 'Mengundurkan Diri',
            self::TERMINATED => 'PHK',
            self::RETIRED => 'Pensiun',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::ACTIVE => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::PROBATION => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::SUSPENDED => 'bg-orange-50 text-orange-700 ring-orange-600/20',
            self::RESIGNED => 'bg-slate-100 text-slate-600 ring-slate-500/20',
            self::TERMINATED => 'bg-red-50 text-red-700 ring-red-600/20',
            self::RETIRED => 'bg-indigo-50 text-indigo-700 ring-indigo-600/20',
        };
    }
}
