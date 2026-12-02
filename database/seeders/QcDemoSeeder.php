<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Services\QcService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class QcDemoSeeder extends Seeder
{
    public function run(): void
    {
        $qcAdmin = User::query()->updateOrCreate(
            ['email' => 'qc.admin@ptyhs.com'],
            [
                'name' => 'Agus Setiawan (QC Admin)',
                'username' => 'YHS10008',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $qcAdmin->syncRoles([RoleName::QC_ADMIN->value]);

        $spvQcEmp = Employee::query()->where('employee_code', 'YHS10008')->first();
        if ($spvQcEmp && ! $qcAdmin->employee_id) {
            $qcAdmin->update(['employee_id' => $spvQcEmp->id]);
        }

        if (QcInspection::query()->exists()) {
            return;
        }

        /** @var QcService $qcService */
        $qcService = app(QcService::class);

        $empByCode = Employee::query()->get()->keyBy('employee_code');
        $orders = ProductionOrder::query()->get()->keyBy('order_number');
        $ops = ProductionOperation::query()->get()->keyBy('operation_code');
        $cats = DefectCategory::query()->get()->keyBy('code');
        $rcas = DefectRootCause::query()->get()->keyBy('code');

        if ($orders->isEmpty() || $ops->isEmpty() || $cats->isEmpty() || $rcas->isEmpty()) {
            return;
        }

        $orderTee = $orders['PO-YHS-2026-101'];
        $orderJacket = $orders['PO-YHS-2026-102'];
        $orderHoodie = $orders['PO-YHS-2026-103'];

        // 1. Ani Lestari (YHS12345): Zero operator defects; 2 non-operator defects (Material & Machine) -> 100.00 QC Score!
        if ($ani = $empByCode->get('YHS12345')) {
            $qcService->recordInspection($ani, [
                'production_order_id' => $orderJacket->id,
                'operation_id' => $ops['OP-SEW-01']->id,
                'inspection_date' => '2026-11-04',
                'inspection_qty' => 150,
                'self_detected_qty' => 2,
                'quality_compliance_flag' => true,
                'notes' => 'Ditemukan 1 slub kain (Material) & 1 skip stitch akibat motor servo (Mesin) — bukan kesalahan operator.',
            ], [
                [
                    'defect_category_id' => $cats['DEF-SLB']->id,
                    'root_cause_id' => $rcas['RCA-MAT']->id,
                    'defect_qty' => 1,
                    'rework_qty' => 0,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                    'investigation_notes' => 'Roll kain cacat tenun dari gudang material.',
                ],
                [
                    'defect_category_id' => $cats['DEF-SKP']->id,
                    'root_cause_id' => $rcas['RCA-MCH']->id,
                    'defect_qty' => 1,
                    'rework_qty' => 1,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                    'investigation_notes' => 'Terkait gangguan mekanik mesin jarum 1 (dikonfirmasi teknisi).',
                ],
            ], $qcAdmin->id);

            $qcService->recordInspection($ani, [
                'production_order_id' => $orderJacket->id,
                'operation_id' => $ops['OP-SEW-02']->id,
                'inspection_date' => '2026-11-10',
                'inspection_qty' => 130,
                'self_detected_qty' => 1,
                'quality_compliance_flag' => true,
                'notes' => 'Inspeksi endline bersih tanpa cacat.',
            ], [], $qcAdmin->id);
        }

        // 2. Dedi Kurniawan (YHS10102 — Cutting): 1 minor operator defect out of 400 inspected
        if ($dedi = $empByCode->get('YHS10102')) {
            $qcService->recordInspection($dedi, [
                'production_order_id' => $orderTee->id,
                'operation_id' => $ops['OP-CUT-01']->id,
                'inspection_date' => '2026-11-06',
                'inspection_qty' => 400,
                'self_detected_qty' => 2,
                'quality_compliance_flag' => true,
            ], [
                [
                    'defect_category_id' => $cats['DEF-THR']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 2,
                    'rework_qty' => 2,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                ],
            ], $qcAdmin->id);
        }

        // 3. Rina Marlina (YHS10103 — Sewing): 1 verified operator defect + 1 defect UNDER INVESTIGATION (disputed machine tension!)
        if ($rina = $empByCode->get('YHS10103')) {
            $qcService->recordInspection($rina, [
                'production_order_id' => $orderTee->id,
                'operation_id' => $ops['OP-SEW-03']->id,
                'inspection_date' => '2026-11-05',
                'inspection_qty' => 250,
                'self_detected_qty' => 1,
                'quality_compliance_flag' => true,
            ], [
                [
                    'defect_category_id' => $cats['DEF-PCK']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 3,
                    'rework_qty' => 3,
                    'investigation_status' => InvestigationStatus::UNDER_INVESTIGATION,
                    'investigation_notes' => 'Operator mengajukan keberatan — sedang diperiksa mekanik apakah disebabkan tension overlock.',
                ],
                [
                    'defect_category_id' => $cats['DEF-BRK']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 2,
                    'rework_qty' => 2,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                ],
            ], $qcAdmin->id);
        }

        // 4. Yulia Puspita (YHS10104 — Sewing): Clean high quality + 1 previous-process defect (no penalty)
        if ($yulia = $empByCode->get('YHS10104')) {
            $qcService->recordInspection($yulia, [
                'production_order_id' => $orderHoodie->id,
                'operation_id' => $ops['OP-SEW-04']->id,
                'inspection_date' => '2026-11-06',
                'inspection_qty' => 220,
                'self_detected_qty' => 3,
                'quality_compliance_flag' => true,
            ], [
                [
                    'defect_category_id' => $cats['DEF-UNV']->id,
                    'root_cause_id' => $rcas['RCA-PRV']->id,
                    'defect_qty' => 2,
                    'rework_qty' => 0,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                    'investigation_notes' => 'Panel lengan dari Cutting tidak presisi (Previous Process).',
                ],
            ], $qcAdmin->id);
        }

        // 5. Nurhayati (YHS10105 — Finishing): 2 minor loose threads
        if ($nur = $empByCode->get('YHS10105')) {
            $qcService->recordInspection($nur, [
                'production_order_id' => $orderTee->id,
                'operation_id' => $ops['OP-FIN-01']->id,
                'inspection_date' => '2026-11-09',
                'inspection_qty' => 300,
                'self_detected_qty' => 2,
                'quality_compliance_flag' => true,
            ], [
                [
                    'defect_category_id' => $cats['DEF-THR']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 2,
                    'rework_qty' => 2,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                ],
            ], $qcAdmin->id);
        }

        // 6. Fajar Nugroho (YHS10106 — Packing): Critical label error + REPEATED defect + rework
        if ($fajar = $empByCode->get('YHS10106')) {
            $qcService->recordInspection($fajar, [
                'production_order_id' => $orderTee->id,
                'operation_id' => $ops['OP-PCK-01']->id,
                'inspection_date' => '2026-11-09',
                'inspection_qty' => 200,
                'self_detected_qty' => 0,
                'quality_compliance_flag' => false,
                'notes' => 'Kesalahan tempel barcode size M pada polybag size L (terulang dari audit sebelumnya).',
            ], [
                [
                    'defect_category_id' => $cats['DEF-LBL']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 4,
                    'rework_qty' => 4,
                    'is_repeated_defect' => true,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                ],
            ], $qcAdmin->id);
        }

        // 7. Wahyu Hidayat (YHS10107 — Embroidery) & Taufik Rahman (YHS10108 — Printing)
        if ($wahyu = $empByCode->get('YHS10107')) {
            $qcService->recordInspection($wahyu, [
                'production_order_id' => $orderHoodie->id,
                'operation_id' => $ops['OP-EMB-01']->id,
                'inspection_date' => '2026-11-10',
                'inspection_qty' => 180,
                'self_detected_qty' => 2,
                'quality_compliance_flag' => true,
            ], [
                [
                    'defect_category_id' => $cats['DEF-BRK']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 1,
                    'rework_qty' => 1,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                ],
            ], $qcAdmin->id);
        }

        if ($taufik = $empByCode->get('YHS10108')) {
            $qcService->recordInspection($taufik, [
                'production_order_id' => $orderHoodie->id,
                'operation_id' => $ops['OP-PRT-01']->id,
                'inspection_date' => '2026-11-10',
                'inspection_qty' => 220,
                'self_detected_qty' => 1,
                'quality_compliance_flag' => true,
            ], [
                [
                    'defect_category_id' => $cats['DEF-SHD']->id,
                    'root_cause_id' => $rcas['RCA-OP']->id,
                    'defect_qty' => 3,
                    'rework_qty' => 3,
                    'investigation_status' => InvestigationStatus::VERIFIED,
                ],
            ], $qcAdmin->id);
        }
    }
}
