<?php

namespace App\Modules\Hrd\Enums;

enum LeaveType: string
{
    case ANNUAL = 'annual';
    case SICK_DOCTOR = 'sick_doctor';
    case MATERNITY = 'maternity';
    case PATERNITY = 'paternity';
    case OFFICIAL_DUTY = 'official_duty';
    case BEREAVEMENT = 'bereavement';
    case UNPAID = 'unpaid';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::ANNUAL => 'Cuti Tahunan',
            self::SICK_DOCTOR => 'Sakit (Surat Dokter)',
            self::MATERNITY => 'Cuti Melahirkan',
            self::PATERNITY => 'Izin Istri Melahirkan',
            self::OFFICIAL_DUTY => 'Tugas / Dinas Resmi',
            self::BEREAVEMENT => 'Izin Duka Keluarga',
            self::UNPAID => 'Izin Tidak Dibayar (Resmi)',
            self::OTHER => 'Izin Resmi Lainnya',
        };
    }

    public function attendanceStatus(): AttendanceStatus
    {
        return $this === self::SICK_DOCTOR
            ? AttendanceStatus::SICK_VERIFIED
            : AttendanceStatus::EXCUSED_LEAVE;
    }
}
