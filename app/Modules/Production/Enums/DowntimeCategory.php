<?php

namespace App\Modules\Production\Enums;

enum DowntimeCategory: string
{
    case MACHINE_BREAKDOWN = 'machine_breakdown';
    case MATERIAL_WAIT = 'material_wait';
    case POWER_OUTAGE = 'power_outage';
    case STYLE_CHANGEOVER = 'style_changeover';
    case QUALITY_HOLD = 'quality_hold';
    case OPERATOR_CAUSED = 'operator_caused';

    public function label(): string
    {
        return match ($this) {
            self::MACHINE_BREAKDOWN => 'Kerusakan Mesin (Non-Operator)',
            self::MATERIAL_WAIT => 'Menunggu Kain / Trim (Non-Operator)',
            self::POWER_OUTAGE => 'Gangguan Listrik / Utilitas (Non-Operator)',
            self::STYLE_CHANGEOVER => 'Pergantian Style / Setup (Non-Operator)',
            self::QUALITY_HOLD => 'Hold Inspeksi Buyer / QA (Non-Operator)',
            self::OPERATOR_CAUSED => 'Kelalaian / Idle Operator (Atribusi Operator)',
        };
    }

    public function isAttributableToOperator(): bool
    {
        return $this === self::OPERATOR_CAUSED;
    }

    public function badgeClasses(): string
    {
        return $this === self::OPERATOR_CAUSED
            ? 'bg-red-50 text-red-700 ring-red-600/20'
            : 'bg-blue-50 text-blue-700 ring-blue-600/20';
    }
}
