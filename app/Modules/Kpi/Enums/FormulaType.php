<?php

namespace App\Modules\Kpi\Enums;

enum FormulaType: string
{
    case PERCENTAGE = 'percentage';
    case TARGET_ACHIEVEMENT = 'target_achievement';
    case DEFECT_RATE = 'defect_rate';
    case PRODUCTIVITY = 'productivity';
    case SKILL_BASED = 'skill_based';
    case THRESHOLD = 'threshold';
    case WEIGHTED_AVERAGE = 'weighted_average';
    case HISTORICAL_WEIGHTED = 'historical_weighted';

    public function label(): string
    {
        return match ($this) {
            self::PERCENTAGE => 'Persentase Capaian',
            self::TARGET_ACHIEVEMENT => 'Pencapaian Target',
            self::DEFECT_RATE => 'Pengurangan Poin Cacat / Defect',
            self::PRODUCTIVITY => 'Produktivitas Kerja (SMV)',
            self::SKILL_BASED => 'Penilaian Keahlian (Level L0–L4)',
            self::THRESHOLD => 'Batas Standar / Penalti Bertingkat',
            self::WEIGHTED_AVERAGE => 'Rata-rata Berbobot',
            self::HISTORICAL_WEIGHTED => 'Skor Historis Berbobot',
        };
    }
}
