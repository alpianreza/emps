<?php

namespace App\Modules\Employee\Enums;

enum ContractType: string
{
    case PROBATION = 'probation';
    case PKWT_1 = 'pkwt_1';
    case PKWT_2 = 'pkwt_2';
    case PKWT_3 = 'pkwt_3';
    case PKWTT = 'pkwtt';

    public function label(): string
    {
        return match ($this) {
            self::PROBATION => 'Masa Percobaan',
            self::PKWT_1 => 'PKWT Tahap 1',
            self::PKWT_2 => 'PKWT Tahap 2',
            self::PKWT_3 => 'PKWT Tahap 3',
            self::PKWTT => 'PKWTT (Karyawan Tetap)',
        };
    }

    public function employmentType(): EmploymentType
    {
        return match ($this) {
            self::PROBATION => EmploymentType::PROBATION,
            self::PKWT_1, self::PKWT_2, self::PKWT_3 => EmploymentType::PKWT,
            self::PKWTT => EmploymentType::PKWTT,
        };
    }
}
