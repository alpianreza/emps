<?php

namespace App\Modules\Scoring\Enums;

enum CompletenessStatus: string
{
    case COMPLETE = 'complete';
    case PENDING_ASSESSMENT = 'pending_assessment';

    public function label(): string
    {
        return match ($this) {
            self::COMPLETE => 'COMPLETE',
            self::PENDING_ASSESSMENT => 'PENDING ASSESSMENT',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::COMPLETE => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::PENDING_ASSESSMENT => 'bg-amber-50 text-amber-700 ring-amber-600/20',
        };
    }
}
