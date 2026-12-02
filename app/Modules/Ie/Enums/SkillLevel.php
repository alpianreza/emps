<?php

namespace App\Modules\Ie\Enums;

enum SkillLevel: int
{
    case L0 = 0;
    case L1 = 1;
    case L2 = 2;
    case L3 = 3;
    case L4 = 4;

    public function code(): string
    {
        return 'L'.$this->value;
    }

    public function label(): string
    {
        return match ($this) {
            self::L0 => 'L0 — Not Skilled',
            self::L1 => 'L1 — Assisted',
            self::L2 => 'L2 — Supervised',
            self::L3 => 'L3 — Independent',
            self::L4 => 'L4 — Expert / Trainer',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::L0 => 'Not Skilled',
            self::L1 => 'Assisted',
            self::L2 => 'Supervised',
            self::L3 => 'Independent',
            self::L4 => 'Expert / Trainer',
        };
    }

    public function score(): string
    {
        return match ($this) {
            self::L0 => '0.00',
            self::L1 => '25.00',
            self::L2 => '50.00',
            self::L3 => '75.00',
            self::L4 => '100.00',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::L0 => 'bg-slate-100 text-slate-600 ring-slate-500/20',
            self::L1 => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::L2 => 'bg-sky-50 text-sky-700 ring-sky-600/20',
            self::L3 => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::L4 => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        };
    }
}
