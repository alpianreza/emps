<?php

namespace App\Modules\Hrd\Enums;

enum AttendanceStatus: string
{
    case PRESENT = 'present';
    case LATE = 'late';
    case EXCUSED_LEAVE = 'excused_leave';
    case SICK_VERIFIED = 'sick_verified';
    case UNEXCUSED_ABSENT = 'unexcused_absent';
    case HOLIDAY = 'holiday';

    public function label(): string
    {
        return match ($this) {
            self::PRESENT => 'Hadir Tepat Waktu',
            self::LATE => 'Terlambat',
            self::EXCUSED_LEAVE => 'Cuti / Izin Resmi',
            self::SICK_VERIFIED => 'Sakit (Surat Dokter)',
            self::UNEXCUSED_ABSENT => 'Mangkir (Alpha)',
            self::HOLIDAY => 'Hari Libur',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::PRESENT => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::LATE => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::EXCUSED_LEAVE, self::SICK_VERIFIED => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::UNEXCUSED_ABSENT => 'bg-red-50 text-red-700 ring-red-600/20',
            self::HOLIDAY => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }

    public function countsAsAttended(): bool
    {
        return $this === self::PRESENT || $this === self::LATE;
    }

    public function isExcused(): bool
    {
        return $this === self::EXCUSED_LEAVE || $this === self::SICK_VERIFIED || $this === self::HOLIDAY;
    }
}
