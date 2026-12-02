<?php

namespace App\Modules\PermanentEmployment\Enums;

enum ScoreCategory: string
{
    case OUTSTANDING = 'outstanding';
    case PRIORITY_RECOMMENDED = 'priority_recommended';
    case RECOMMENDED = 'recommended';
    case CONSIDERATION = 'consideration';
    case FURTHER_EVALUATION = 'further_evaluation';
    case NOT_RECOMMENDED = 'not_recommended';
    case PENDING_DATA = 'pending_data';

    public static function fromScore(?string $score): self
    {
        if ($score === null) {
            return self::PENDING_DATA;
        }

        if (bccomp($score, '95.00', 2) >= 0) {
            return self::OUTSTANDING;
        }
        if (bccomp($score, '90.00', 2) >= 0) {
            return self::PRIORITY_RECOMMENDED;
        }
        if (bccomp($score, '85.00', 2) >= 0) {
            return self::RECOMMENDED;
        }
        if (bccomp($score, '80.00', 2) >= 0) {
            return self::CONSIDERATION;
        }
        if (bccomp($score, '70.00', 2) >= 0) {
            return self::FURTHER_EVALUATION;
        }

        return self::NOT_RECOMMENDED;
    }

    public function label(): string
    {
        return match ($this) {
            self::OUTSTANDING => 'Outstanding (95–100)',
            self::PRIORITY_RECOMMENDED => 'Priority Recommended (90–94.99)',
            self::RECOMMENDED => 'Recommended (85–89.99)',
            self::CONSIDERATION => 'Consideration (80–84.99)',
            self::FURTHER_EVALUATION => 'Further Evaluation (70–79.99)',
            self::NOT_RECOMMENDED => 'Not Recommended (< 70)',
            self::PENDING_DATA => 'Data Belum Lengkap',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::OUTSTANDING => 'Outstanding',
            self::PRIORITY_RECOMMENDED => 'Priority Recommended',
            self::RECOMMENDED => 'Recommended',
            self::CONSIDERATION => 'Consideration',
            self::FURTHER_EVALUATION => 'Further Evaluation',
            self::NOT_RECOMMENDED => 'Not Recommended',
            self::PENDING_DATA => 'Pending Data',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::OUTSTANDING => 'bg-emerald-100 text-emerald-800 ring-emerald-700/20',
            self::PRIORITY_RECOMMENDED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::RECOMMENDED => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::CONSIDERATION => 'bg-sky-50 text-sky-700 ring-sky-600/20',
            self::FURTHER_EVALUATION => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::NOT_RECOMMENDED => 'bg-red-50 text-red-700 ring-red-600/20',
            self::PENDING_DATA => 'bg-slate-100 text-slate-600 ring-slate-500/20',
        };
    }
}
