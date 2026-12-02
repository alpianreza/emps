<?php

namespace App\Modules\Production\Enums;

enum OperationDifficulty: string
{
    case EASY = 'easy';
    case MEDIUM = 'medium';
    case HARD = 'hard';
    case CRITICAL = 'critical';

    public function label(): string
    {
        return match ($this) {
            self::EASY => 'Mudah (1.00×)',
            self::MEDIUM => 'Menengah (1.05×)',
            self::HARD => 'Sulit (1.12×)',
            self::CRITICAL => 'Kritis / Kompleks (1.20×)',
        };
    }

    public function defaultMultiplier(): string
    {
        return match ($this) {
            self::EASY => '1.0000',
            self::MEDIUM => '1.0500',
            self::HARD => '1.1200',
            self::CRITICAL => '1.2000',
        };
    }
}
