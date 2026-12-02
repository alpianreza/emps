<?php

namespace Database\Seeders;

use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use Illuminate\Database\Seeder;

class KpiTemplateSeeder extends Seeder
{
    public function run(): void
    {
        if (AssessmentProfile::query()->exists()) {
            return;
        }

        /** @var KpiConfigurationService $kpiService */
        $kpiService = app(KpiConfigurationService::class);

        $departments = Department::query()->pluck('id', 'code');
        $sections = Section::query()->pluck('id', 'code');

        $standardWeights = [
            'hrd' => ['weight_pct' => '20.00', 'is_required' => true],
            'production' => ['weight_pct' => '25.00', 'is_required' => true],
            'qc' => ['weight_pct' => '20.00', 'is_required' => true],
            'ie' => ['weight_pct' => '15.00', 'is_required' => true],
            'hse' => ['weight_pct' => '10.00', 'is_required' => true],
            'five_s' => ['weight_pct' => '10.00', 'is_required' => true],
        ];

        $supportWeights = [
            'hrd' => ['weight_pct' => '25.00', 'is_required' => true],
            'production' => ['weight_pct' => '35.00', 'is_required' => true],
            'qc' => ['weight_pct' => '15.00', 'is_required' => true],
            'ie' => ['weight_pct' => '5.00', 'is_required' => false],
            'hse' => ['weight_pct' => '10.00', 'is_required' => true],
            'five_s' => ['weight_pct' => '10.00', 'is_required' => true],
        ];

        $templates = [
            // 1. CUTTING
            [
                'code' => 'KPI-CUTTING',
                'name' => 'Template KPI — Cutting',
                'dept' => 'PROD',
                'sec' => 'PROD-CUT',
                'family' => 'cutting',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian operator & leader Cutting (akurasi potong, utilisasi kain, output, cacat panel, bundling).',
                'indicators' => [
                    ['production', 'CUT-ACC', 'Cutting Accuracy', 'Persentase kesesuaian potongan panel terhadap pola standar', 'cutting_qc_logs', '25.00', FormulaType::PERCENTAGE, '(accurate_panels / inspected_panels) * 100', ['target_min' => 98]],
                    ['production', 'CUT-FAB', 'Fabric Utilization', 'Efisiensi penggunaan marker & pengurangan waste kain', 'cutting_marker_records', '20.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_utilization_pct / marker_target_pct) * 100', ['cap_max' => 100]],
                    ['production', 'CUT-OUT', 'Production Output', 'Pencapaian output pemotongan terhadap target terkalibrasi', 'production_records', '25.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_output / adjusted_target) * 100', ['cap_max' => 100]],
                    ['qc', 'CUT-DEF', 'Panel Defect', 'Tingkat cacat panel yang diatribusikan ke operator cutting', 'defect_records (root_cause=operator)', '40.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_panel_defects / inspected_panels * 100 * 10))', ['penalty_multiplier' => 10]],
                    ['qc', 'CUT-BND', 'Bundling Accuracy', 'Akurasi jumlah, ukuran, dan penomoran bundle panel', 'cutting_bundling_checks', '35.00', FormulaType::PERCENTAGE, '(accurate_bundles / total_bundles) * 100', []],
                    ['production', 'CUT-SOP', 'SOP Compliance', 'Kepatuhan prosedur spreading, mesin potong, dan urutan kerja', 'production_sop_audits', '15.00', FormulaType::PERCENTAGE, '(compliant_checks / total_checks) * 100', []],
                ],
            ],
            // 2. SEWING
            [
                'code' => 'KPI-SEWING',
                'name' => 'Template KPI — Sewing',
                'dept' => 'PROD',
                'sec' => 'PROD-SEW',
                'family' => 'sewing',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian operator & line Sewing berbasis SMV, efisiensi, defect operator, rework, dan skill matrix.',
                'indicators' => [
                    ['production', 'SEW-TGT', 'Target Achievement', 'Pencapaian output aktual terhadap adjusted target per style & operasi', 'production_records + production_targets', '30.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_output / adjusted_target) * 100', ['cap_max' => 100]],
                    ['production', 'SEW-EFF', 'Efficiency / Productivity (SMV)', 'Earned Standard Minutes dibagi Available Working Minutes efektif', 'production_records + working_hours + downtime_records', '25.00', FormulaType::PRODUCTIVITY, '(sum(actual_output * smv) / available_working_minutes) * 100', ['exclude_non_operator_downtime' => true]],
                    ['qc', 'SEW-DEF', 'Defect Rate (Operator)', 'Penalti tingkat defect yang terbukti disebabkan oleh operator', 'qc_inspections + defect_records (root_cause=operator)', '35.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_defect_qty / inspection_qty * 100 * 12))', ['penalty_multiplier' => 12, 'operator_only' => true]],
                    ['qc', 'SEW-RWK', 'Rework Rate', 'Rasio perbaikan ulang yang disebabkan kesalahan proses jahit operator', 'rework_records + production_records', '20.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_rework_qty / actual_output * 100 * 8))', ['penalty_multiplier' => 8]],
                    ['ie', 'SEW-SKL', 'Skill Competency (Matrix L0–L4)', 'Skor kompetensi operasi & multi-skill terverifikasi IE', 'employee_skills + skill_assessments', '60.00', FormulaType::SKILL_BASED, 'avg(verified_skill_scores_L0_to_L4)', ['scale' => [0, 25, 50, 75, 100]]],
                    ['production', 'SEW-SOP', 'SOP Compliance', 'Kepatuhan instruksi kerja operasi dan standar jahitan', 'production_records.sop_compliance_flag', '15.00', FormulaType::PERCENTAGE, '(sop_compliant_days / total_observed_days) * 100', []],
                ],
            ],
            // 3. FINISHING
            [
                'code' => 'KPI-FINISHING',
                'name' => 'Template KPI — Finishing',
                'dept' => 'PROD',
                'sec' => 'PROD-FIN',
                'family' => 'finishing',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Finishing (trimming, pressing, ironing, kualitas permukaan & penanganan produk).',
                'indicators' => [
                    ['production', 'FIN-PRD', 'Productivity', 'Earned Standard Minutes proses finishing dibanding jam kerja efektif', 'production_records + working_hours', '35.00', FormulaType::PRODUCTIVITY, '(earned_standard_minutes / available_working_minutes) * 100', []],
                    ['qc', 'FIN-QLT', 'Finishing Quality (FPY)', 'Persentase garmen lolos inspeksi finishing pada pemeriksaan pertama', 'qc_inspections', '35.00', FormulaType::PERCENTAGE, '(passed_first_pass_qty / inspection_qty) * 100', []],
                    ['qc', 'FIN-DEF', 'Defect Rate', 'Tingkat cacat finishing (gosong, noda, benang sisa) tanggung jawab operator', 'defect_records (root_cause=operator)', '35.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_defect_qty / inspection_qty * 100 * 12))', ['penalty_multiplier' => 12]],
                    ['qc', 'FIN-RWK', 'Rework Rate', 'Rasio re-pressing / re-trimming akibat kelalaian operator', 'rework_records', '20.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_rework_qty / actual_output * 100 * 8))', ['penalty_multiplier' => 8]],
                    ['production', 'FIN-HND', 'Product Handling', 'Kepatuhan standar penanganan produk agar tidak kusut atau kotor', 'finishing_handling_audits', '25.00', FormulaType::PERCENTAGE, '(compliant_batches / total_batches) * 100', []],
                    ['production', 'FIN-SOP', 'SOP Compliance', 'Kepatuhan suhu setrika, standar lipatan, dan alur finishing', 'production_records.sop_compliance_flag', '20.00', FormulaType::PERCENTAGE, '(sop_compliant_days / total_observed_days) * 100', []],
                ],
            ],
            // 4. PACKING
            [
                'code' => 'KPI-PACKING',
                'name' => 'Template KPI — Packing',
                'dept' => 'PROD',
                'sec' => 'PROD-PCK',
                'family' => 'packing',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Packing (akurasi assortment size/warna, barcode/label, kecepatan & kualitas karton).',
                'indicators' => [
                    ['production', 'PCK-ACC', 'Packing Accuracy', 'Kesesuaian isi karton terhadap packing list buyer', 'packing_audit_logs', '25.00', FormulaType::PERCENTAGE, '(accurate_cartons / audited_cartons) * 100', []],
                    ['production', 'PCK-PRD', 'Productivity', 'Output karton/pcs terkemas dibanding target terkalibrasi', 'production_records + production_targets', '30.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_output / adjusted_target) * 100', []],
                    ['qc', 'PCK-SZC', 'Size & Color Accuracy', 'Akurasi rasio ukuran dan warna per polybag/karton', 'qc_inspections + defect_records', '35.00', FormulaType::PERCENTAGE, '(correct_assortment_units / inspected_units) * 100', []],
                    ['qc', 'PCK-LBL', 'Label / Barcode Accuracy', 'Ketepatan hangtag, care label, price ticket, dan barcode scan', 'qc_inspections + defect_records', '35.00', FormulaType::PERCENTAGE, '(valid_barcode_units / scanned_units) * 100', []],
                    ['qc', 'PCK-QLT', 'Packing Quality', 'Kerapihan lipatan, segel karton, dan ketiadaan defect kemasan', 'qc_inspections', '30.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (packing_defects / inspected_cartons * 100 * 10))', ['penalty_multiplier' => 10]],
                    ['production', 'PCK-SOP', 'SOP Compliance', 'Kepatuhan standar buyer packing manual & metal detector pass', 'production_records.sop_compliance_flag', '20.00', FormulaType::PERCENTAGE, '(sop_compliant_days / total_observed_days) * 100', []],
                ],
            ],
            // 5. EMBROIDERY
            [
                'code' => 'KPI-EMBROIDERY',
                'name' => 'Template KPI — Embroidery',
                'dept' => 'PROD',
                'sec' => 'PROD-EMB',
                'family' => 'embroidery',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Embroidery (kualitas bordir, akurasi posisi, output stitch, defect, kompetensi mesin).',
                'indicators' => [
                    ['qc', 'EMB-QLT', 'Embroidery Quality', 'Kerapatan stitch, ketegangan benang, dan kebersihan hasil bordir', 'qc_inspections', '40.00', FormulaType::PERCENTAGE, '(passed_first_pass_qty / inspection_qty) * 100', []],
                    ['production', 'EMB-PRD', 'Productivity', 'Realisasi output panel bordir dibanding target stitch standar', 'production_records + production_targets', '45.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_output / adjusted_target) * 100', []],
                    ['qc', 'EMB-DEF', 'Defect Rate', 'Persentase cacat bordir (benang putus tidak diperbaiki, loncat) akibat operator', 'defect_records (root_cause=operator)', '35.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_defect_qty / inspection_qty * 100 * 12))', ['penalty_multiplier' => 12]],
                    ['qc', 'EMB-POS', 'Position Accuracy', 'Ketepatan koordinat penempatan bordir sesuai toleransi buyer', 'qc_inspections', '25.00', FormulaType::PERCENTAGE, '(in_tolerance_panels / inspected_panels) * 100', []],
                    ['ie', 'EMB-MCH', 'Machine Competency', 'Penguasaan setup frame, ganti warna, dan troubleshooting mesin bordir', 'employee_skills + skill_assessments', '60.00', FormulaType::SKILL_BASED, 'avg(machine_skill_scores_L0_to_L4)', []],
                ],
            ],
            // 6. PRINTING
            [
                'code' => 'KPI-PRINTING',
                'name' => 'Template KPI — Printing',
                'dept' => 'PROD',
                'sec' => 'PROD-PRT',
                'family' => 'printing',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Printing (kualitas sablon, akurasi posisi, konsistensi warna, produktivitas, defect).',
                'indicators' => [
                    ['qc', 'PRT-QLT', 'Printing Quality', 'Hasil curing, daya rekat tinta, dan kelulusan uji wash/rubbing', 'qc_inspections', '35.00', FormulaType::PERCENTAGE, '(passed_first_pass_qty / inspection_qty) * 100', []],
                    ['qc', 'PRT-POS', 'Position Accuracy', 'Ketepatan registrasi screen dan posisi cetak terhadap pola', 'qc_inspections', '25.00', FormulaType::PERCENTAGE, '(accurate_position_qty / inspection_qty) * 100', []],
                    ['qc', 'PRT-CLR', 'Color Consistency', 'Kesesuaian shade warna cetak terhadap standar Pantone/buyer', 'qc_inspections', '20.00', FormulaType::PERCENTAGE, '(approved_shade_batches / total_batches) * 100', []],
                    ['production', 'PRT-PRD', 'Productivity', 'Output panel tercetak terhadap target produksi terkalibrasi', 'production_records + production_targets', '55.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_output / adjusted_target) * 100', []],
                    ['qc', 'PRT-DEF', 'Defect Rate', 'Tingkat cacat sablon (bleeding, retak, miring) tanggung jawab operator', 'defect_records (root_cause=operator)', '20.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_defect_qty / inspection_qty * 100 * 12))', ['penalty_multiplier' => 12]],
                ],
            ],
            // 7. WAREHOUSE
            [
                'code' => 'KPI-WAREHOUSE',
                'name' => 'Template KPI — Warehouse',
                'dept' => 'WH',
                'sec' => null,
                'family' => 'warehouse',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian Warehouse (akurasi stok, picking, distribusi, produktivitas bongkar muat, manajemen rak).',
                'indicators' => [
                    ['qc', 'WH-STK', 'Stock Accuracy', 'Kesesuaian stok fisik cycle count terhadap catatan sistem', 'warehouse_stock_audits', '40.00', FormulaType::PERCENTAGE, '(matched_sku_items / audited_sku_items) * 100', []],
                    ['qc', 'WH-PCK', 'Picking Accuracy', 'Ketepatan roll kain / aksesoris yang disiapkan sesuai issue slip', 'warehouse_picking_logs', '35.00', FormulaType::PERCENTAGE, '(accurate_picks / total_picks) * 100', []],
                    ['production', 'WH-DST', 'Distribution Accuracy', 'Ketepatan waktu dan tujuan distribusi material ke lini produksi', 'warehouse_dispatch_logs', '35.00', FormulaType::PERCENTAGE, '(ontime_accurate_dispatches / total_dispatches) * 100', []],
                    ['production', 'WH-PRD', 'Productivity', 'Volume penerimaan/pengeluaran material per jam kerja efektif', 'warehouse_activity_logs', '35.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_handled_units / target_handled_units) * 100', []],
                    ['production', 'WH-STG', 'Storage Management', 'Kepatuhan FIFO/FEFO, bin labeling, dan tata letak penyimpanan', 'warehouse_storage_audits', '30.00', FormulaType::PERCENTAGE, '(compliant_locations / audited_locations) * 100', []],
                ],
            ],
            // 8. MAINTENANCE
            [
                'code' => 'KPI-MAINTENANCE',
                'name' => 'Template KPI — Maintenance',
                'dept' => 'MTC',
                'sec' => null,
                'family' => 'maintenance',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Teknisi Maintenance (MTTR, efektivitas perbaikan, preventive maintenance, penurunan downtime).',
                'indicators' => [
                    ['production', 'MTC-MTTR', 'MTTR (Mean Time To Repair)', 'Kecepatan rata-rata perbaikan mesin dibanding SLA target', 'maintenance_work_orders', '30.00', FormulaType::THRESHOLD, 'threshold_score(avg_repair_minutes, sla_minutes)', ['sla_minutes' => 30, 'max_penalty_minutes' => 120]],
                    ['qc', 'MTC-EFF', 'Repair Effectiveness (No Repeat Breakdown)', 'Persentase perbaikan yang tidak mengalami kerusakan berulang dalam 7 hari', 'maintenance_work_orders', '50.00', FormulaType::PERCENTAGE, '(first_time_fix_orders / total_repair_orders) * 100', []],
                    ['production', 'MTC-PM', 'Preventive Maintenance Adherence', 'Realisasi jadwal perawatan berkala mesin sesuai rencana', 'preventive_maintenance_logs', '35.00', FormulaType::PERCENTAGE, '(completed_pm_tasks / scheduled_pm_tasks) * 100', []],
                    ['production', 'MTC-DWN', 'Downtime Reduction', 'Kontribusi pengendalian rasio machine downtime pada area tanggung jawab', 'downtime_records (category=machine_breakdown)', '35.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (machine_downtime_pct * 10))', ['penalty_multiplier' => 10]],
                    ['ie', 'MTC-TEC', 'Technical Competency', 'Penguasaan mekanikal/elektrikal berbagai tipe mesin garmen (L0–L4)', 'employee_skills + skill_assessments', '60.00', FormulaType::SKILL_BASED, 'avg(technical_skill_scores_L0_to_L4)', []],
                ],
            ],
            // 9. PPIC
            [
                'code' => 'KPI-PPIC',
                'name' => 'Template KPI — PPIC',
                'dept' => 'PPIC',
                'sec' => null,
                'family' => 'ppic',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian PPIC (akurasi rencana produksi, kesiapan material, kepatuhan jadwal pengiriman).',
                'indicators' => [
                    ['production', 'PPIC-PLN', 'Plan Realization Accuracy', 'Kesesuaian realisasi produksi terhadap master production schedule', 'production_orders + ppic_schedules', '35.00', FormulaType::TARGET_ACHIEVEMENT, '(realized_schedule_qty / planned_schedule_qty) * 100', []],
                    ['production', 'PPIC-MAT', 'Material Availability Timeliness', 'Ketepatan ketersediaan kain & trim sebelum tanggal mulai cutting', 'ppic_material_readiness', '35.00', FormulaType::PERCENTAGE, '(ready_orders_on_time / total_scheduled_orders) * 100', []],
                    ['qc', 'PPIC-INV', 'Inventory & WIP Control Accuracy', 'Akurasi pengendalian stok WIP dan pencegahan selisih alokasi', 'ppic_wip_audits', '50.00', FormulaType::PERCENTAGE, '(accurate_wip_records / audited_wip_records) * 100', []],
                    ['production', 'PPIC-SOP', 'Schedule Adherence & SOP', 'Kepatuhan prosedur revisi jadwal dan koordinasi lintas lini', 'ppic_compliance_logs', '30.00', FormulaType::PERCENTAGE, '(compliant_schedules / total_schedules) * 100', []],
                ],
            ],
            // 10. SAMPLE ROOM
            [
                'code' => 'KPI-SAMPLE-ROOM',
                'name' => 'Template KPI — Sample Room',
                'dept' => 'SMP',
                'sec' => null,
                'family' => 'sample_room',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Sample Room (approval buyer pertama kali, ketepatan waktu, akurasi pola & spec).',
                'indicators' => [
                    ['qc', 'SMP-APR', 'First-Time Sample Approval Rate', 'Persentase sampel disetujui buyer pada pengiriman pertama', 'sample_approvals', '45.00', FormulaType::PERCENTAGE, '(approved_first_submission / total_submitted_samples) * 100', []],
                    ['production', 'SMP-OTD', 'On-Time Sample Delivery', 'Ketepatan penyelesaian sampel terhadap tenggat buyer', 'sample_orders', '45.00', FormulaType::PERCENTAGE, '(delivered_on_time / total_sample_orders) * 100', []],
                    ['qc', 'SMP-SPC', 'Pattern & Measurement Accuracy', 'Kesesuaian ukuran sampel terhadap techpack & toleransi spec', 'sample_qc_checks', '55.00', FormulaType::PERCENTAGE, '(within_tolerance_points / total_measurement_points) * 100', []],
                    ['production', 'SMP-PRD', 'Sample Productivity', 'Realisasi jumlah sampel terproduksi dibanding kapasitas standar', 'production_records', '55.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_samples_completed / target_samples) * 100', []],
                ],
            ],
            // 11. QA
            [
                'code' => 'KPI-QA',
                'name' => 'Template KPI — Quality Assurance (QA)',
                'dept' => 'QA',
                'sec' => null,
                'family' => 'qa',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian QA (kepatuhan audit buyer, akurasi AQL, penutupan CAPA, pengendalian sistem mutu).',
                'indicators' => [
                    ['qc', 'QA-AUD', 'Buyer Audit Compliance', 'Skor kelulusan audit teknis & kualitas buyer', 'qa_audit_records', '40.00', FormulaType::PERCENTAGE, '(passed_audit_clauses / total_audit_clauses) * 100', []],
                    ['qc', 'QA-AQL', 'Final AQL Inspection Pass Rate', 'Tingkat kelulusan inspeksi AQL sebelum shipment', 'qc_inspections', '35.00', FormulaType::PERCENTAGE, '(passed_aql_lots / inspected_aql_lots) * 100', []],
                    ['production', 'QA-CAPA', 'CAPA Closure Timeliness', 'Ketepatan penyelesaian tindakan korektif & preventif (CAPA)', 'qa_capa_records', '50.00', FormulaType::PERCENTAGE, '(closed_on_time_capa / total_assigned_capa) * 100', []],
                    ['production', 'QA-SOP', 'Quality System SOP Compliance', 'Kepatuhan verifikasi standar mutu dan kalibrasi alat ukur', 'qa_sop_checks', '50.00', FormulaType::PERCENTAGE, '(compliant_verifications / total_verifications) * 100', []],
                ],
            ],
            // 12. LAUNDRY
            [
                'code' => 'KPI-LAUNDRY',
                'name' => 'Template KPI — Laundry',
                'dept' => 'LND',
                'sec' => null,
                'family' => 'laundry',
                'weights' => $standardWeights,
                'description' => 'Profil penilaian Laundry (kualitas wash & konsistensi warna, tingkat rewash, kepatuhan resep kimia).',
                'indicators' => [
                    ['qc', 'LND-SHD', 'Wash Quality & Shade Consistency', 'Kesesuaian hasil cuci & shade terhadap standar buyer', 'qc_inspections', '45.00', FormulaType::PERCENTAGE, '(approved_wash_batches / total_wash_batches) * 100', []],
                    ['qc', 'LND-RWK', 'Rewash / Defect Rate', 'Persentase batch cuci ulang akibat kesalahan proses operator', 'defect_records (root_cause=operator)', '55.00', FormulaType::DEFECT_RATE, 'max(0, 100 - (operator_rewash_qty / total_washed_qty * 100 * 10))', ['penalty_multiplier' => 10]],
                    ['production', 'LND-CHM', 'Chemical & Recipe Compliance', 'Kepatuhan takaran kimia, waktu, dan temperatur mesin cuci', 'laundry_batch_logs', '45.00', FormulaType::PERCENTAGE, '(compliant_recipe_batches / total_batches) * 100', []],
                    ['production', 'LND-PRD', 'Productivity', 'Realisasi kapasitas batch cuci dibanding target harian', 'production_records + production_targets', '55.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_output / adjusted_target) * 100', []],
                ],
            ],
            // 13. PURCHASING
            [
                'code' => 'KPI-PURCHASING',
                'name' => 'Template KPI — Purchasing',
                'dept' => 'PUR',
                'sec' => null,
                'family' => 'purchasing',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian Purchasing (ketepatan pengiriman supplier, pengendalian harga, akurasi PO).',
                'indicators' => [
                    ['production', 'PUR-OTD', 'Supplier On-Time Delivery (OTD)', 'Persentase PO bahan/aksesoris diterima tepat waktu', 'purchasing_po_logs', '40.00', FormulaType::PERCENTAGE, '(ontime_po_deliveries / total_po_deliveries) * 100', []],
                    ['production', 'PUR-CST', 'Cost Variance Control', 'Kesesuaian realisasi harga pembelian terhadap budget standar', 'purchasing_cost_records', '35.00', FormulaType::THRESHOLD, 'threshold_score(cost_variance_pct, 0)', ['tolerance_pct' => 2]],
                    ['qc', 'PUR-ACC', 'PO & Spec Accuracy', 'Ketepatan spesifikasi, kuantitas, dan kelengkapan dokumen PO', 'purchasing_audits', '60.00', FormulaType::PERCENTAGE, '(error_free_pos / total_issued_pos) * 100', []],
                    ['production', 'PUR-SLA', 'PR-to-PO Lead Time', 'Kepatuhan SLA penerbitan PO dari tanggal Purchase Request', 'purchasing_po_logs', '25.00', FormulaType::PERCENTAGE, '(po_within_sla / total_prs) * 100', []],
                ],
            ],
            // 14. ENGINEERING
            [
                'code' => 'KPI-ENGINEERING',
                'name' => 'Template KPI — Engineering',
                'dept' => 'ENG',
                'sec' => null,
                'family' => 'engineering',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian Engineering fasilitas (uptime peralatan, efisiensi energi, penyelesaian proyek).',
                'indicators' => [
                    ['production', 'ENG-UPT', 'Facility & Equipment Uptime', 'Ketersediaan operasional sistem kelistrikan & fasilitas pabrik', 'engineering_uptime_logs', '40.00', FormulaType::PERCENTAGE, '(uptime_hours / scheduled_operating_hours) * 100', []],
                    ['production', 'ENG-PRJ', 'Project Completion Timeliness', 'Ketepatan penyelesaian proyek modifikasi/instalasi pabrik', 'engineering_projects', '30.00', FormulaType::PERCENTAGE, '(completed_on_time_projects / total_projects) * 100', []],
                    ['production', 'ENG-ENR', 'Energy Efficiency Compliance', 'Kepatuhan target konsumsi energi listrik per unit output', 'engineering_energy_logs', '30.00', FormulaType::TARGET_ACHIEVEMENT, '(baseline_kwh_per_unit / actual_kwh_per_unit) * 100', []],
                    ['qc', 'ENG-QA', 'Technical Inspection Quality', 'Kelulusan uji kelayakan teknis tanpa temuan ulang', 'engineering_inspections', '100.00', FormulaType::PERCENTAGE, '(passed_inspections / total_inspections) * 100', []],
                ],
            ],
            // 15. UTILITY
            [
                'code' => 'KPI-UTILITY',
                'name' => 'Template KPI — Utility',
                'dept' => 'UTL',
                'sec' => null,
                'family' => 'utility',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian Utility (ketersediaan boiler & kompresor, kepatuhan WWTP/IPAL, respons gangguan).',
                'indicators' => [
                    ['production', 'UTL-AVL', 'Boiler & Compressor Availability', 'Ketersediaan uap & udara bertekanan sepanjang jam produksi', 'utility_operation_logs', '45.00', FormulaType::PERCENTAGE, '(available_minutes / scheduled_production_minutes) * 100', []],
                    ['qc', 'UTL-WWTP', 'WWTP & Environmental Compliance', 'Kepatuhan baku mutu air limbah & parameter lingkungan', 'utility_env_logs', '100.00', FormulaType::PERCENTAGE, '(compliant_lab_parameters / total_tested_parameters) * 100', []],
                    ['production', 'UTL-RSP', 'Breakdown Response Time', 'Kecepatan respons terhadap gangguan suplai utilitas', 'utility_incident_logs', '30.00', FormulaType::THRESHOLD, 'threshold_score(avg_response_minutes, 15)', ['sla_minutes' => 15]],
                    ['production', 'UTL-EFF', 'Utility Consumption Control', 'Pengendalian rasio pemakaian air & bahan bakar boiler', 'utility_consumption_logs', '25.00', FormulaType::TARGET_ACHIEVEMENT, '(target_ratio / actual_ratio) * 100', []],
                ],
            ],
            // 16. ADMINISTRATION
            [
                'code' => 'KPI-ADMINISTRATION',
                'name' => 'Template KPI — Administration',
                'dept' => 'ADM',
                'sec' => null,
                'family' => 'administration',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian Administration (akurasi dokumen & laporan, ketepatan SLA, kepatuhan audit administrasi).',
                'indicators' => [
                    ['qc', 'ADM-ACC', 'Document & Reporting Accuracy', 'Ketepatan data laporan operasional/ekspor-impor tanpa revisi kesalahan', 'admin_document_audits', '100.00', FormulaType::PERCENTAGE, '(error_free_documents / total_submitted_documents) * 100', []],
                    ['production', 'ADM-SLA', 'SLA Completion Timeliness', 'Persentase permintaan layanan administrasi selesai tepat SLA', 'admin_service_logs', '50.00', FormulaType::PERCENTAGE, '(completed_within_sla / total_requests) * 100', []],
                    ['production', 'ADM-AUD', 'Compliance & Audit Readiness', 'Kesiapan kelengkapan berkas saat pemeriksaan internal/eksternal', 'admin_compliance_checks', '50.00', FormulaType::PERCENTAGE, '(compliant_records / audited_records) * 100', []],
                ],
            ],
            // Additional operational department profiles so 100% of organization departments map cleanly
            [
                'code' => 'KPI-QC',
                'name' => 'Template KPI — Quality Control (QC Inspector)',
                'dept' => 'QC',
                'sec' => null,
                'family' => 'qc',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian personel QC (akurasi deteksi defect, audit AQL, ketepatan pelaporan root cause).',
                'indicators' => [
                    ['qc', 'QC-DET', 'Inspection Detection Accuracy', 'Ketepatan identifikasi defect tanpa lolos ke proses berikutnya (escape rate)', 'qc_audit_verification', '60.00', FormulaType::PERCENTAGE, '(correctly_detected_units / audited_units) * 100', []],
                    ['qc', 'QC-RCA', 'Root Cause Documentation Accuracy', 'Kesesuaian klasifikasi 6 root cause dengan hasil verifikasi SPV/QA', 'defect_records', '40.00', FormulaType::PERCENTAGE, '(verified_accurate_rca / total_logged_defects) * 100', []],
                    ['production', 'QC-COV', 'Inspection Volume Coverage', 'Realisasi target kuantitas inspeksi inline/endline harian', 'qc_inspections', '100.00', FormulaType::TARGET_ACHIEVEMENT, '(actual_inspected_qty / target_inspection_qty) * 100', []],
                ],
            ],
            [
                'code' => 'KPI-IE',
                'name' => 'Template KPI — Industrial Engineering (IE)',
                'dept' => 'IE',
                'sec' => null,
                'family' => 'ie',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian staf IE (akurasi studi SMV, line balancing, pemutakhiran skill matrix).',
                'indicators' => [
                    ['production', 'IE-SMV', 'SMV Study Timeliness & Accuracy', 'Ketepatan penyelesaian standar SMV sebelum style naik produksi', 'smv_standards', '50.00', FormulaType::PERCENTAGE, '(completed_smv_on_time / total_new_styles) * 100', []],
                    ['production', 'IE-BAL', 'Line Balancing Improvement', 'Pencapaian keseimbangan lini produksi target (>= 85%)', 'efficiency_records', '50.00', FormulaType::TARGET_ACHIEVEMENT, '(achieved_line_balance_pct / target_line_balance_pct) * 100', []],
                    ['qc', 'IE-MTX', 'Skill Matrix Verification Completeness', 'Kelengkapan pembaruan asesmen skill matrix berbukti per periode', 'skill_assessments', '100.00', FormulaType::PERCENTAGE, '(verified_assessments / scheduled_assessments) * 100', []],
                ],
            ],
            [
                'code' => 'KPI-HRD',
                'name' => 'Template KPI — HRD',
                'dept' => 'HRD',
                'sec' => null,
                'family' => 'hrd',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian tim HRD (akurasi rekonsiliasi absensi, ketepatan administrasi kontrak & pelatihan).',
                'indicators' => [
                    ['production', 'HRD-OPS-REC', 'Attendance Reconciliation Timeliness', 'Ketepatan rekonsiliasi data fingerprint & jadwal kerja sebelum closing', 'attendance_records', '50.00', FormulaType::PERCENTAGE, '(reconciled_on_time_days / total_working_days) * 100', []],
                    ['production', 'HRD-OPS-TRN', 'Training Program Execution', 'Realisasi pelaksanaan pelatihan wajib sesuai jadwal tahunan', 'training_records', '50.00', FormulaType::PERCENTAGE, '(executed_trainings / planned_trainings) * 100', []],
                    ['qc', 'HRD-OPS-DOC', 'Contract & Employee File Accuracy', 'Kelengkapan & akurasi arsip kontrak PKWT/PKWTT tanpa temuan', 'employee_contracts + employee_documents', '100.00', FormulaType::PERCENTAGE, '(complete_files / audited_files) * 100', []],
                ],
            ],
            [
                'code' => 'KPI-HSE',
                'name' => 'Template KPI — HSE',
                'dept' => 'HSE',
                'sec' => null,
                'family' => 'hse',
                'weights' => $supportWeights,
                'description' => 'Profil penilaian HSE Officer (realisasi inspeksi K3, penutupan temuan bahaya, kepatuhan K3).',
                'indicators' => [
                    ['production', 'HSE-OPS-INS', 'Safety Inspection Realization', 'Realisasi jadwal inspeksi K3 seluruh area pabrik', 'safety_inspections', '50.00', FormulaType::PERCENTAGE, '(completed_inspections / scheduled_inspections) * 100', []],
                    ['production', 'HSE-OPS-HAZ', 'Hazard Closure Timeliness', 'Ketepatan penyelesaian tindak lanjut laporan bahaya K3', 'safety_violations + safety_inspections', '50.00', FormulaType::PERCENTAGE, '(closed_hazards_on_time / total_reported_hazards) * 100', []],
                    ['qc', 'HSE-OPS-CMP', 'Safety Audit Accuracy', 'Kelengkapan dokumentasi bukti & kepatuhan standar regulasi K3', 'safety_inspections', '100.00', FormulaType::PERCENTAGE, '(compliant_audit_reports / total_audit_reports) * 100', []],
                ],
            ],
        ];

        // Shared standardized cross-company indicators attached to every KPI profile
        $sharedHrdIndicators = [
            ['hrd', 'HRD-ATT', 'Attendance', 'Kehadiran aktual; cuti resmi & sakit berdokumen tidak mengurangi skor', 'attendance_records + leave_records', '25.00', FormulaType::PERCENTAGE, '((scheduled_working_days - unexcused_absent_days) / scheduled_working_days) * 100', ['excused_leave_penalty' => 0]],
            ['hrd', 'HRD-PNC', 'Punctuality', 'Ketepatan waktu kedatangan berdasarkan log mesin fingerprint', 'attendance_records + attendance_schedules', '20.00', FormulaType::PERCENTAGE, '((present_days - late_days) / present_days) * 100', ['grace_minutes' => 5]],
            ['hrd', 'HRD-DSP', 'Disciplinary Record', 'Kepatuhan disiplin berdasarkan SP resmi yang masih berlaku', 'disciplinary_records (status=active)', '20.00', FormulaType::THRESHOLD, 'max(0, 100 - sum(active_sp_penalty))', ['sp1_penalty' => 15, 'sp2_penalty' => 30, 'sp3_penalty' => 50]],
            ['hrd', 'HRD-REG', 'Company Regulation Compliance', 'Kepatuhan terhadap Peraturan Perusahaan selama periode berjalan', 'disciplinary_records', '10.00', FormulaType::PERCENTAGE, 'max(0, 100 - (verified_regulation_violations * 10))', ['penalty_per_violation' => 10]],
            ['hrd', 'HRD-TRN', 'Training Completion', 'Penyelesaian pelatihan wajib sesuai peran karyawan', 'training_records', '10.00', FormulaType::PERCENTAGE, '(completed_mandatory_trainings / assigned_mandatory_trainings) * 100', []],
            ['hrd', 'HRD-ADM', 'Administrative Compliance', 'Kelengkapan berkas administrasi wajib karyawan', 'employee_documents', '5.00', FormulaType::PERCENTAGE, '(complete_required_docs / total_required_docs) * 100', []],
            ['hrd', 'HRD-WHC', 'Working Hour Compliance', 'Kepatuhan pemenuhan jam kerja terjadwal (tanpa pulang awal tanpa izin)', 'attendance_records + working_hours', '10.00', FormulaType::PERCENTAGE, 'min(100, (compliant_work_minutes / scheduled_work_minutes) * 100)', []],
        ];

        $sharedHseIndicators = [
            ['hse', 'HSE-PPE', 'PPE Compliance (APD)', 'Kepatuhan penggunaan APD wajib sesuai risiko area kerja', 'safety_inspections (individual)', '30.00', FormulaType::PERCENTAGE, '(ppe_compliant_checks / total_individual_checks) * 100', []],
            ['hse', 'HSE-SOP', 'Safety SOP Compliance', 'Kepatuhan prosedur keselamatan kerja operasional mesin & alat', 'safety_inspections (individual)', '25.00', FormulaType::PERCENTAGE, '(safety_sop_compliant_checks / total_individual_checks) * 100', []],
            ['hse', 'HSE-VIO', 'Safety Violation Record', 'Catatan pelanggaran keselamatan kerja terverifikasi pada periode', 'safety_violations', '20.00', FormulaType::THRESHOLD, 'max(0, 100 - sum(verified_safety_violation_penalties))', ['minor' => 10, 'major' => 25, 'critical' => 50]],
            ['hse', 'HSE-TRN', 'Safety Training', 'Penyelesaian pelatihan keselamatan kerja & tanggap darurat', 'training_records (category=hse)', '15.00', FormulaType::PERCENTAGE, '(completed_hse_trainings_as_of_period_end / assigned_hse_trainings) * 100', []],
            ['hse', 'HSE-HZD', 'Hazard Reporting', 'Partisipasi pelaporan potensi bahaya & near-miss terverifikasi', 'safety_inspections + safety_violations', '10.00', FormulaType::THRESHOLD, 'clamp(base_score + (bonus_per_report * hazard_reported) - (penalty_per_unreported * unreported_hazards), 0, 100)', ['base_score' => 80, 'bonus_per_report' => 10, 'penalty_per_unreported' => 25]],
        ];

        $sharedFiveSIndicators = [
            ['five_s', '5S-SEIRI', 'Seiri (Ringkas)', 'Pemilahan barang perlu dan tidak perlu di area kerja individu', 'five_s_audits (attribution=individual)', '20.00', FormulaType::PERCENTAGE, 'avg(seiri_score)', []],
            ['five_s', '5S-SEITON', 'Seiton (Rapi)', 'Penataan alat kerja & komponen sesuai tempat dan label', 'five_s_audits (attribution=individual)', '20.00', FormulaType::PERCENTAGE, 'avg(seiton_score)', []],
            ['five_s', '5S-SEISO', 'Seiso (Resik)', 'Kebersihan mesin, meja kerja, dan lingkungan sekitar stasiun', 'five_s_audits (attribution=individual)', '20.00', FormulaType::PERCENTAGE, 'avg(seiso_score)', []],
            ['five_s', '5S-SEIKETSU', 'Seiketsu (Rawat)', 'Konsistensi standar visual dan pemeliharaan kebersihan harian', 'five_s_audits (attribution=individual)', '20.00', FormulaType::PERCENTAGE, 'avg(seiketsu_score)', []],
            ['five_s', '5S-SHITSUKE', 'Shitsuke (Rajin)', 'Kedisiplinan menjalankan budaya 5S dan penutupan temuan audit', 'five_s_audits + audit_findings', '20.00', FormulaType::PERCENTAGE, 'avg(shitsuke_score)', []],
        ];

        foreach ($templates as $tpl) {
            $profile = $kpiService->createProfile([
                'code' => $tpl['code'],
                'name' => $tpl['name'],
                'department_id' => $departments[$tpl['dept']] ?? null,
                'section_id' => $tpl['sec'] ? ($sections[$tpl['sec']] ?? null) : null,
                'position_id' => null,
                'job_family' => $tpl['family'],
                'description' => $tpl['description'],
                'effective_date' => '2023-01-01',
                'is_active' => true,
                'reason' => "Inisialisasi template KPI standar departemen {$tpl['name']}.",
            ], $tpl['weights'], null);

            $allIndicators = array_merge(
                $tpl['indicators'],
                $sharedHrdIndicators,
                $sharedHseIndicators,
                $sharedFiveSIndicators
            );

            foreach ($allIndicators as $ind) {
                $kpiService->createIndicator($profile, [
                    'source_module' => AssessmentSource::from($ind[0]),
                    'code' => $ind[1],
                    'name' => $ind[2],
                    'description' => $ind[3],
                    'data_source' => $ind[4],
                    'weight_pct' => $ind[5],
                    'min_score' => '0.00',
                    'max_score' => '100.00',
                    'effective_date' => '2023-01-01',
                    'is_active' => true,
                ], [
                    'formula_type' => $ind[6],
                    'formula_expression' => $ind[7],
                    'parameters_json' => $ind[8],
                    'effective_date' => '2023-01-01',
                    'change_notes' => 'Formula standar awal versi 1 sesuai blueprint EPMS garment.',
                ], null);
            }
        }
    }
}
