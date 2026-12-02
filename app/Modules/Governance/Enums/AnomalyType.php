<?php

namespace App\Modules\Governance\Enums;

enum AnomalyType: string
{
    case OUTPUT_ON_ABSENT_DAY = 'output_on_absent_day';
    case EXTREME_SMV_OUTPUT = 'extreme_smv_output';
    case QC_EXCEEDS_PRODUCTION = 'qc_exceeds_production';
    case SUDDEN_SCORE_SPIKE = 'sudden_score_spike';
    case MISSING_REQUIRED_SOURCES = 'missing_required_sources';
    case SNAPSHOT_HASH_MISMATCH = 'snapshot_hash_mismatch';

    public function label(): string
    {
        return match ($this) {
            self::OUTPUT_ON_ABSENT_DAY => 'Output Produksi Tercatat pada Hari Mangkir / Cuti',
            self::EXTREME_SMV_OUTPUT => 'Lonjakan Output SMV Ekstrem (>140% Target)',
            self::QC_EXCEEDS_PRODUCTION => 'Qty Inspeksi QC Melebihi Output Produksi',
            self::SUDDEN_SCORE_SPIKE => 'Lonjakan / Penurunan Skor Drastis (>20 Poin)',
            self::MISSING_REQUIRED_SOURCES => 'Sumber Data Penilaian Wajib Belum Lengkap',
            self::SNAPSHOT_HASH_MISMATCH => 'Ketidakcocokan Hash SHA-256 Snapshot',
        };
    }
}
