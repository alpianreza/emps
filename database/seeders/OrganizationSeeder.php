<?php

namespace Database\Seeders;

use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Database\Seeder;

class OrganizationSeeder extends Seeder
{
    public function run(): void
    {
        $locations = [
            ['code' => 'PLANT-01', 'name' => 'Plant 1 — Utama Karawang', 'address' => 'Kawasan Industri KIIC Lot C-12, Karawang', 'city' => 'Karawang'],
            ['code' => 'PLANT-02', 'name' => 'Plant 2 — Ekspansi Subang', 'address' => 'Jl. Raya Cipeundeuy KM 8, Subang', 'city' => 'Subang'],
        ];

        foreach ($locations as $loc) {
            WorkLocation::query()->updateOrCreate(['code' => $loc['code']], array_merge($loc, ['is_active' => true]));
        }

        $departmentsData = [
            ['code' => 'PROD', 'name' => 'Production', 'description' => 'Operasional manufaktur garmen inti (Cutting hingga Packing)'],
            ['code' => 'QC', 'name' => 'Quality Control', 'description' => 'Inspeksi kualitas inline, endline, dan final inspection'],
            ['code' => 'QA', 'name' => 'Quality Assurance', 'description' => 'Penjaminan mutu, audit buyer, dan standar kualitas'],
            ['code' => 'IE', 'name' => 'Industrial Engineering', 'description' => 'Pengukuran SMV, line balancing, efisiensi, dan skill matrix'],
            ['code' => 'WH', 'name' => 'Warehouse', 'description' => 'Penyimpanan kain, aksesoris, dan barang jadi'],
            ['code' => 'PPIC', 'name' => 'PPIC', 'description' => 'Perencanaan produksi dan pengendalian persediaan'],
            ['code' => 'MTC', 'name' => 'Maintenance', 'description' => 'Perawatan mesin jahit, cutting, dan fasilitas produksi'],
            ['code' => 'SMP', 'name' => 'Sample Room', 'description' => 'Pengembangan pola dan sampel garment sebelum bulk'],
            ['code' => 'LND', 'name' => 'Laundry', 'description' => 'Proses pencucian, garment dye, dan treatment kain'],
            ['code' => 'PUR', 'name' => 'Purchasing', 'description' => 'Pengadaan bahan baku, trim, dan suku cadang'],
            ['code' => 'ENG', 'name' => 'Engineering', 'description' => 'Rekayasa fasilitas dan kelistrikan pabrik'],
            ['code' => 'UTL', 'name' => 'Utility', 'description' => 'Operasional boiler, kompresor, dan pengolahan air'],
            ['code' => 'HRD', 'name' => 'HRD', 'description' => 'Sumber daya manusia, absensi, pelatihan, dan hubungan industrial'],
            ['code' => 'HSE', 'name' => 'HSE', 'description' => 'Keselamatan, kesehatan kerja, dan kepatuhan lingkungan'],
            ['code' => 'ADM', 'name' => 'Administration', 'description' => 'Administrasi umum, ekspor-impor, dan keuangan operasional'],
        ];

        $departments = [];
        foreach ($departmentsData as $dept) {
            $departments[$dept['code']] = Department::query()->updateOrCreate(
                ['code' => $dept['code']],
                array_merge($dept, ['is_active' => true])
            );
        }

        $sectionsData = [
            ['dept' => 'PROD', 'code' => 'PROD-CUT', 'name' => 'Cutting', 'description' => 'Spreading, pemotongan panel kain, dan bundling'],
            ['dept' => 'PROD', 'code' => 'PROD-SEW', 'name' => 'Sewing', 'description' => 'Lini jahit perakitan komponen garmen'],
            ['dept' => 'PROD', 'code' => 'PROD-FIN', 'name' => 'Finishing', 'description' => 'Trimming, pressing, ironing, dan perapihan akhir'],
            ['dept' => 'PROD', 'code' => 'PROD-PCK', 'name' => 'Packing', 'description' => 'Folding, tagging, barcode, polybag, dan kartoning'],
            ['dept' => 'PROD', 'code' => 'PROD-EMB', 'name' => 'Embroidery', 'description' => 'Bordir komputerisasi pada panel garmen'],
            ['dept' => 'PROD', 'code' => 'PROD-PRT', 'name' => 'Printing', 'description' => 'Sablon manual/otomatis dan heat transfer'],
            ['dept' => 'QC', 'code' => 'QC-INL', 'name' => 'Inline & Endline QC', 'description' => 'Pemeriksaan cacat langsung pada lini produksi'],
            ['dept' => 'QC', 'code' => 'QC-FIN', 'name' => 'Final QC', 'description' => 'Inspeksi AQL pra-pengiriman'],
            ['dept' => 'WH', 'code' => 'WH-FAB', 'name' => 'Fabric & Trim Store', 'description' => 'Gudang kain dan aksesoris'],
            ['dept' => 'WH', 'code' => 'WH-FG', 'name' => 'Finished Goods', 'description' => 'Gudang barang jadi dan distribusi ekspor'],
            ['dept' => 'MTC', 'code' => 'MTC-MC', 'name' => 'Sewing Machine Maintenance', 'description' => 'Perbaikan dan preventive maintenance mesin garmen'],
            ['dept' => 'HRD', 'code' => 'HRD-OPS', 'name' => 'HR Operations & IR', 'description' => 'Administrasi SDM, absensi, kontrak, dan kepatuhan'],
        ];

        $sections = [];
        foreach ($sectionsData as $sec) {
            $sections[$sec['code']] = Section::query()->updateOrCreate(
                ['code' => $sec['code']],
                [
                    'department_id' => $departments[$sec['dept']]->id,
                    'name' => $sec['name'],
                    'description' => $sec['description'],
                    'is_active' => true,
                ]
            );
        }

        $positionsData = [
            // Production - Cutting
            ['dept' => 'PROD', 'sec' => 'PROD-CUT', 'code' => 'POS-CUT-OP', 'name' => 'Operator Cutting', 'level' => 1, 'family' => 'cutting'],
            ['dept' => 'PROD', 'sec' => 'PROD-CUT', 'code' => 'POS-CUT-LDR', 'name' => 'Leader Cutting', 'level' => 2, 'family' => 'cutting'],
            // Production - Sewing
            ['dept' => 'PROD', 'sec' => 'PROD-SEW', 'code' => 'POS-SEW-OP', 'name' => 'Operator Sewing', 'level' => 1, 'family' => 'sewing'],
            ['dept' => 'PROD', 'sec' => 'PROD-SEW', 'code' => 'POS-SEW-SR', 'name' => 'Senior Operator Sewing (Multi-Skill)', 'level' => 2, 'family' => 'sewing'],
            ['dept' => 'PROD', 'sec' => 'PROD-SEW', 'code' => 'POS-SEW-SPV', 'name' => 'Supervisor Line Sewing', 'level' => 4, 'family' => 'sewing'],
            // Production - Finishing
            ['dept' => 'PROD', 'sec' => 'PROD-FIN', 'code' => 'POS-FIN-OP', 'name' => 'Operator Finishing', 'level' => 1, 'family' => 'finishing'],
            // Production - Packing
            ['dept' => 'PROD', 'sec' => 'PROD-PCK', 'code' => 'POS-PCK-OP', 'name' => 'Operator Packing', 'level' => 1, 'family' => 'packing'],
            // Production - Embroidery & Printing
            ['dept' => 'PROD', 'sec' => 'PROD-EMB', 'code' => 'POS-EMB-OP', 'name' => 'Operator Embroidery', 'level' => 1, 'family' => 'embroidery'],
            ['dept' => 'PROD', 'sec' => 'PROD-PRT', 'code' => 'POS-PRT-OP', 'name' => 'Operator Printing', 'level' => 1, 'family' => 'printing'],
            // QC
            ['dept' => 'QC', 'sec' => 'QC-INL', 'code' => 'POS-QC-INSP', 'name' => 'QC Inspector Inline/Endline', 'level' => 2, 'family' => 'qc'],
            ['dept' => 'QC', 'sec' => 'QC-FIN', 'code' => 'POS-QC-SPV', 'name' => 'Supervisor Quality Control', 'level' => 4, 'family' => 'qc'],
            // IE
            ['dept' => 'IE', 'sec' => null, 'code' => 'POS-IE-STF', 'name' => 'Staff Industrial Engineering', 'level' => 3, 'family' => 'ie'],
            // Warehouse
            ['dept' => 'WH', 'sec' => 'WH-FAB', 'code' => 'POS-WH-OP', 'name' => 'Operator Warehouse', 'level' => 1, 'family' => 'warehouse'],
            // Maintenance
            ['dept' => 'MTC', 'sec' => 'MTC-MC', 'code' => 'POS-MTC-TECH', 'name' => 'Teknisi Mekanik Mesin', 'level' => 2, 'family' => 'maintenance'],
            // PPIC & Sample Room
            ['dept' => 'PPIC', 'sec' => null, 'code' => 'POS-PPIC-STF', 'name' => 'Staff PPIC', 'level' => 3, 'family' => 'ppic'],
            ['dept' => 'SMP', 'sec' => null, 'code' => 'POS-SMP-MKR', 'name' => 'Sample Maker', 'level' => 2, 'family' => 'sample_room'],
            // HRD, HSE, Admin
            ['dept' => 'HRD', 'sec' => 'HRD-OPS', 'code' => 'POS-HRD-ADM', 'name' => 'HRD Admin Staff', 'level' => 3, 'family' => 'hrd'],
            ['dept' => 'HRD', 'sec' => 'HRD-OPS', 'code' => 'POS-HRD-MGR', 'name' => 'HRD Manager', 'level' => 5, 'family' => 'hrd'],
            ['dept' => 'HSE', 'sec' => null, 'code' => 'POS-HSE-OFF', 'name' => 'HSE Officer', 'level' => 3, 'family' => 'hse'],
            ['dept' => 'ADM', 'sec' => null, 'code' => 'POS-ADM-DIR', 'name' => 'Plant General Manager', 'level' => 5, 'family' => 'administration'],
        ];

        foreach ($positionsData as $pos) {
            Position::query()->updateOrCreate(
                ['code' => $pos['code']],
                [
                    'department_id' => $departments[$pos['dept']]->id,
                    'section_id' => $pos['sec'] ? $sections[$pos['sec']]->id : null,
                    'name' => $pos['name'],
                    'level' => $pos['level'],
                    'job_family' => $pos['family'],
                    'is_active' => true,
                ]
            );
        }
    }
}
