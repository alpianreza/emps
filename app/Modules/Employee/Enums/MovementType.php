<?php

namespace App\Modules\Employee\Enums;

enum MovementType: string
{
    case HIRING = 'hiring';
    case TRANSFER = 'transfer';
    case PROMOTION = 'promotion';
    case DEMOTION = 'demotion';
    case MUTATION = 'mutation';
    case STATUS_CHANGE = 'status_change';
    case CONTRACT_RENEWAL = 'contract_renewal';
    case KARTAP_CONVERSION = 'kartap_conversion';

    public function label(): string
    {
        return match ($this) {
            self::HIRING => 'Penerimaan Awal',
            self::TRANSFER => 'Transfer Bagian',
            self::PROMOTION => 'Promosi Jabatan',
            self::DEMOTION => 'Demosi Jabatan',
            self::MUTATION => 'Mutasi Departemen',
            self::STATUS_CHANGE => 'Perubahan Status Kerja',
            self::CONTRACT_RENEWAL => 'Perpanjangan Kontrak',
            self::KARTAP_CONVERSION => 'Pengangkatan Karyawan Tetap',
        };
    }

    public function badgeClasses(): string
    {
        return match ($this) {
            self::HIRING => 'bg-slate-100 text-slate-700 ring-slate-600/20',
            self::TRANSFER, self::MUTATION => 'bg-blue-50 text-blue-700 ring-blue-600/20',
            self::PROMOTION, self::KARTAP_CONVERSION => 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
            self::DEMOTION => 'bg-red-50 text-red-700 ring-red-600/20',
            self::STATUS_CHANGE, self::CONTRACT_RENEWAL => 'bg-amber-50 text-amber-700 ring-amber-600/20',
        };
    }
}
