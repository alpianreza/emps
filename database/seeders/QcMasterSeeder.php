<?php

namespace Database\Seeders;

use App\Modules\Qc\Enums\DefectSeverity;
use App\Modules\Qc\Enums\RootCauseGroup;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRootCause;
use Illuminate\Database\Seeder;

class QcMasterSeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['DEF-SKP', 'Skip Stitch / Jahitan Loncat', DefectSeverity::MAJOR, '1.0000', 'Benang tidak terkait sempurna pada alur jahitan'],
            ['DEF-BRK', 'Broken Stitch / Benang Putus', DefectSeverity::MAJOR, '1.0000', 'Jahitan terputus pada komponen garmen'],
            ['DEF-OPN', 'Open Seam / Jahitan Terbuka', DefectSeverity::CRITICAL, '2.0000', 'Sambungan panel terbuka dan tidak terkunci'],
            ['DEF-PCK', 'Puckering / Kerutan Jahitan', DefectSeverity::MAJOR, '1.0000', 'Permukaan kain berkerut akibat tarikan atau tension tidak sesuai'],
            ['DEF-UNV', 'Uneven Collar / Asimetris Komponen', DefectSeverity::MAJOR, '1.0000', 'Posisi kerah, saku, atau lengan tidak simetris melebihi toleransi'],
            ['DEF-OIL', 'Oil Stain / Noda Minyak Mesin', DefectSeverity::MAJOR, '1.0000', 'Noda oli pada kain akibat kebocoran mesin atau kebersihan'],
            ['DEF-SLB', 'Fabric Hole / Slub Kain', DefectSeverity::CRITICAL, '2.0000', 'Lubang, benang putus tenun, atau cacat bawaan roll kain'],
            ['DEF-SHD', 'Shade Variation / Belang Warna', DefectSeverity::MAJOR, '1.0000', 'Perbedaan warna panel antar lot kain atau hasil cuci'],
            ['DEF-LBL', 'Wrong / Missing Size Label & Barcode', DefectSeverity::CRITICAL, '2.0000', 'Kesalahan ukuran hangtag, care label, atau barcode packing'],
            ['DEF-THR', 'Untrimmed Loose Thread / Benang Sisa', DefectSeverity::MINOR, '0.5000', 'Sisa ujung benang belum dirapikan melebihi 3 mm'],
        ];

        foreach ($categories as $c) {
            DefectCategory::query()->updateOrCreate(
                ['code' => $c[0]],
                [
                    'name' => $c[1],
                    'severity' => $c[2],
                    'weight_multiplier' => $c[3],
                    'description' => $c[4],
                    'is_active' => true,
                ]
            );
        }

        // All 6 Mandatory Root Causes (Section 9) — ONLY 'operator' sets affects_operator_score = true
        $rootCauses = [
            ['RCA-OP', 'Kesalahan Pengerjaan Operator', RootCauseGroup::OPERATOR, true, 'Cacat terbukti berasal dari teknik penanganan, ketelitian, atau kepatuhan operator'],
            ['RCA-MCH', 'Gangguan / Kalibrasi Mesin', RootCauseGroup::MACHINE, false, 'Tension, jarum aus, feed dog, kebocoran oli mesin (bukan tanggung jawab operator)'],
            ['RCA-MAT', 'Cacat Material / Kain / Trim', RootCauseGroup::MATERIAL, false, 'Slub kain, shading lot, benang rapuh, atau aksesoris cacat dari supplier'],
            ['RCA-MTH', 'Ketidaktepatan Metode / Pola / Spec', RootCauseGroup::METHOD, false, 'Kesalahan pola, marker, techpack, atau instruksi kerja dari engineering'],
            ['RCA-PRV', 'Cacat dari Proses Sebelumnya', RootCauseGroup::PREVIOUS_PROCESS, false, 'Panel datang sudah miring/rusak dari stasiun sebelumnya (mis. Cutting ke Sewing)'],
            ['RCA-ENV', 'Faktor Lingkungan Kerja', RootCauseGroup::ENVIRONMENT, false, 'Pencahayaan kurang, kelembaban, debu, atau suhu area produksi tidak standar'],
        ];

        foreach ($rootCauses as $r) {
            DefectRootCause::query()->updateOrCreate(
                ['code' => $r[0]],
                [
                    'name' => $r[1],
                    'cause_group' => $r[2],
                    'affects_operator_score' => $r[3],
                    'description' => $r[4],
                    'is_active' => true,
                ]
            );
        }
    }
}
