<?php

namespace App\Modules\Qc\Enums;

enum RootCauseGroup: string
{
    case OPERATOR = 'operator';
    case MACHINE = 'machine';
    case MATERIAL = 'material';
    case METHOD = 'method';
    case PREVIOUS_PROCESS = 'previous_process';
    case ENVIRONMENT = 'environment';

    public function label(): string
    {
        return match ($this) {
            self::OPERATOR => 'Operator (Memengaruhi Skor)',
            self::MACHINE => 'Mesin / Peralatan (Non-Operator)',
            self::MATERIAL => 'Bahan / Kain / Trim (Non-Operator)',
            self::METHOD => 'Metode / Pola / Spec (Non-Operator)',
            self::PREVIOUS_PROCESS => 'Proses Sebelumnya (Non-Operator)',
            self::ENVIRONMENT => 'Lingkungan Kerja (Non-Operator)',
        };
    }

    public function affectsOperatorScore(): bool
    {
        return $this === self::OPERATOR;
    }

    public function badgeClasses(): string
    {
        return $this === self::OPERATOR
            ? 'bg-red-50 text-red-700 ring-red-600/20'
            : 'bg-blue-50 text-blue-700 ring-blue-600/20';
    }
}
