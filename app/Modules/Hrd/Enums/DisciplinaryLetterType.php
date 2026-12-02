<?php

namespace App\Modules\Hrd\Enums;

enum DisciplinaryLetterType: string
{
    case COACHING = 'coaching';
    case SP1 = 'sp1';
    case SP2 = 'sp2';
    case SP3 = 'sp3';
    case REGULATION_VIOLATION = 'regulation_violation';
    case SUSPENSION = 'suspension';

    public function label(): string
    {
        return match ($this) {
            self::COACHING => 'Teguran Lisan / Coaching',
            self::SP1 => 'Surat Peringatan 1 (SP 1)',
            self::SP2 => 'Surat Peringatan 2 (SP 2)',
            self::SP3 => 'Surat Peringatan 3 (SP 3)',
            self::REGULATION_VIOLATION => 'Pelanggaran Peraturan Perusahaan',
            self::SUSPENSION => 'Skorsing Resmi',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::COACHING => 'bg-slate-100 text-slate-700 ring-slate-500/20',
            self::REGULATION_VIOLATION => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::SP1 => 'bg-orange-50 text-orange-700 ring-orange-600/20',
            self::SP2, self::SP3, self::SUSPENSION => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }

    /**
     * Standardized penalty deduction for formal disciplinary record (HRD-DSP).
     */
    public function disciplinaryPenalty(): string
    {
        return match ($this) {
            self::COACHING => '5.00',
            self::SP1 => '15.00',
            self::SP2 => '30.00',
            self::SP3 => '50.00',
            self::SUSPENSION => '60.00',
            self::REGULATION_VIOLATION => '0.00',
        };
    }

    /**
     * Penalty deduction for Company Regulation Compliance (HRD-REG).
     */
    public function regulationPenalty(): string
    {
        return match ($this) {
            self::REGULATION_VIOLATION => '15.00',
            self::SP1 => '5.00',
            self::SP2 => '10.00',
            self::SP3, self::SUSPENSION => '20.00',
            self::COACHING => '0.00',
        };
    }
}
