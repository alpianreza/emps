<?php

namespace App\Modules\Hse\Enums;

enum ViolationSeverity: string
{
    case MINOR = 'minor';
    case MAJOR = 'major';
    case CRITICAL = 'critical';

    public function label(): string
    {
        return match ($this) {
            self::MINOR => 'Minor (-10)',
            self::MAJOR => 'Major (-25)',
            self::CRITICAL => 'Critical (-50)',
        };
    }

    public function defaultPenalty(): string
    {
        return match ($this) {
            self::MINOR => '10.00',
            self::MAJOR => '25.00',
            self::CRITICAL => '50.00',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::MINOR => 'bg-amber-50 text-amber-700 ring-amber-600/20',
            self::MAJOR => 'bg-orange-50 text-orange-700 ring-orange-600/20',
            self::CRITICAL => 'bg-red-50 text-red-700 ring-red-600/20',
        };
    }
}
