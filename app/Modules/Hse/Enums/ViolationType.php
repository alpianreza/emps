<?php

namespace App\Modules\Hse\Enums;

enum ViolationType: string
{
    case PPE = 'ppe';
    case SAFETY_SOP = 'safety_sop';
    case UNSAFE_ACT = 'unsafe_act';
    case HAZARD_UNREPORTED = 'hazard_unreported';

    public function label(): string
    {
        return match ($this) {
            self::PPE => 'Ketidakpatuhan APD / PPE',
            self::SAFETY_SOP => 'Pelanggaran Safety SOP',
            self::UNSAFE_ACT => 'Tindakan Tidak Aman (Unsafe Act)',
            self::HAZARD_UNREPORTED => 'Bahaya Tidak Dilaporkan',
        };
    }
}
