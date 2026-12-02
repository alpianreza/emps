<?php

namespace App\Modules\Employee\Enums;

enum DocumentType: string
{
    case KTP = 'ktp';
    case KK = 'kk';
    case IJAZAH = 'ijazah';
    case PKWT = 'pkwt';
    case SK_PENGANGKATAN = 'sk_pengangkatan';
    case SERTIFIKAT = 'sertifikat';
    case SKCK = 'skck';
    case SURAT_KESEHATAN = 'surat_kesehatan';
    case LAINNYA = 'lainnya';

    public function label(): string
    {
        return match ($this) {
            self::KTP => 'KTP',
            self::KK => 'Kartu Keluarga',
            self::IJAZAH => 'Ijazah Terakhir',
            self::PKWT => 'Dokumen PKWT',
            self::SK_PENGANGKATAN => 'SK Pengangkatan / Mutasi',
            self::SERTIFIKAT => 'Sertifikat Pelatihan / Kompetensi',
            self::SKCK => 'SKCK',
            self::SURAT_KESEHATAN => 'Surat Keterangan Sehat',
            self::LAINNYA => 'Dokumen Lainnya',
        };
    }
}
