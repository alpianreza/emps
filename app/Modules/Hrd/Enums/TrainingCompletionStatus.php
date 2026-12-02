<?php

namespace App\Modules\Hrd\Enums;

enum TrainingCompletionStatus: string
{
    case ASSIGNED = 'assigned';
    case IN_PROGRESS = 'in_progress';
    case COMPLETED = 'completed';
    case FAILED = 'failed';
    case EXCUSED = 'excused';

    public function label(): string
    {
        return match ($this) {
            self::ASSIGNED => 'Ditugaskan',
            self::IN_PROGRESS => 'Sedang Berlangsung',
            self::COMPLETED => 'Selesai (Lulus)',
            self::FAILED => 'Tidak Lulus / Tidak Hadir',
            self::EXCUSED => 'Dibebaskan (Resmi)',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::ASSIGNED => 'bg-slate-100 text-slate-700 ring-slate-500/20',
            self::IN_PROGRESS => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::COMPLETED => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::FAILED => 'bg-red-50 text-red-700 ring-red-600/20',
            self::EXCUSED => 'bg-amber-50 text-amber-700 ring-amber-600/20',
        };
    }
}
