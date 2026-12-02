<?php

namespace App\Modules\Hrd\Enums;

enum TrainingCategory: string
{
    case HRD = 'hrd';
    case SOP = 'sop';
    case HSE = 'hse';
    case TECHNICAL = 'technical';
    case FIVE_S = 'five_s';

    public function label(): string
    {
        return match ($this) {
            self::HRD => 'Orientasi & HRD',
            self::SOP => 'SOP Operasional',
            self::HSE => 'Keselamatan Kerja (K3 / HSE)',
            self::TECHNICAL => 'Teknis & Mesin Garmen',
            self::FIVE_S => 'Budaya Kerja 5R',
        };
    }
}
