<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Enums\ProductionOrderStatus;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\ProductionService;
use Illuminate\Database\Seeder;

class ProductionDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (ProductionOrder::query()->exists()) {
            return;
        }

        /** @var ProductionService $prodService */
        $prodService = app(ProductionService::class);

        $prodAdmin = User::query()->where('email', 'prod.admin@ptyhs.com')->first();
        $actorId = $prodAdmin?->id ?? User::query()->first()?->id;

        $prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $sections = Section::query()->pluck('id', 'code');

        // 1. Seed Garment Production Orders (PT YoungHyun Star export buyers)
        $orderTee = $prodService->saveOrder(null, [
            'order_number' => 'PO-YHS-2026-101',
            'buyer_name' => 'Global Apparel Japan',
            'style_code' => 'STY-TEE-401',
            'style_name' => 'Combed Cotton Crewneck Tee',
            'order_qty' => 15000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
            'status' => ProductionOrderStatus::IN_PROGRESS,
        ], $actorId);

        $orderJacket = $prodService->saveOrder(null, [
            'order_number' => 'PO-YHS-2026-102',
            'buyer_name' => 'Nordic Fashion Group',
            'style_code' => 'STY-JKT-882',
            'style_name' => 'Tailored Woven Twill Jacket',
            'order_qty' => 6000,
            'difficulty_factor' => '1.1500',
            'start_date' => '2026-11-01',
            'due_date' => '2026-12-10',
            'status' => ProductionOrderStatus::IN_PROGRESS,
        ], $actorId);

        $orderHoodie = $prodService->saveOrder(null, [
            'order_number' => 'PO-YHS-2026-103',
            'buyer_name' => 'Seoul Streetwear Co.',
            'style_code' => 'STY-HDY-512',
            'style_name' => 'Heavyweight Fleece Pullover Hoodie',
            'order_qty' => 9500,
            'difficulty_factor' => '1.0800',
            'start_date' => '2026-11-05',
            'due_date' => '2026-12-05',
            'status' => ProductionOrderStatus::IN_PROGRESS,
        ], $actorId);

        // 2. Seed Standardized Garment Operations & SMV
        $opsSpec = [
            ['PROD-CUT', 'OP-CUT-01', 'Auto-Cutter Panel Cutting & Bundling', 'Gerber Auto Cutter', '0.6500', OperationDifficulty::MEDIUM],
            ['PROD-CUT', 'OP-CUT-02', 'Fabric Spreading & Marker Alignment', 'Spreading Table', '0.5000', OperationDifficulty::EASY],
            ['PROD-SEW', 'OP-SEW-01', 'Collar Set & Topstitch (Jarum 1)', 'Single Needle Lockstitch', '2.4000', OperationDifficulty::HARD],
            ['PROD-SEW', 'OP-SEW-02', 'Welt Pocket Construction', 'Double Needle / Welt Machine', '3.1000', OperationDifficulty::CRITICAL],
            ['PROD-SEW', 'OP-SEW-03', 'Side Seam Overlock 4-Thread', 'Overlock 4T', '0.9500', OperationDifficulty::EASY],
            ['PROD-SEW', 'OP-SEW-04', 'Sleeve Attach & Armhole Binding', 'Overlock / Feed-off-arm', '1.8500', OperationDifficulty::MEDIUM],
            ['PROD-FIN', 'OP-FIN-01', 'Steam Pressing & Final Trim', 'Vacuum Steam Iron', '1.2000', OperationDifficulty::MEDIUM],
            ['PROD-PCK', 'OP-PCK-01', 'Assortment Folding, Barcode & Polybag', 'Packing Station + Scanner', '0.8000', OperationDifficulty::EASY],
            ['PROD-EMB', 'OP-EMB-01', 'Multi-Head Chest Logo Embroidery', 'Tajima 12-Head', '2.2000', OperationDifficulty::HARD],
            ['PROD-PRT', 'OP-PRT-01', 'Front Graphic Screen Print & Curing', 'Auto Carousel Print', '1.5000', OperationDifficulty::MEDIUM],
        ];

        $ops = [];
        foreach ($opsSpec as $o) {
            $ops[$o[1]] = $prodService->saveOperation(null, [
                'department_id' => $prodDept->id,
                'section_id' => $sections[$o[0]] ?? null,
                'operation_code' => $o[1],
                'operation_name' => $o[2],
                'machine_type' => $o[3],
                'standard_smv' => $o[4],
                'difficulty_level' => $o[5],
            ], $actorId);
        }

        $empByCode = Employee::query()->get()->keyBy('employee_code');
        $sampleDays = ['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-09', '2026-11-10', '2026-11-13'];

        // Record a Non-Operator Machine Breakdown (90 min) on 2026-11-04 for Ani Lestari (YHS12345)
        // Proves system fairly reduces Available Working Minutes (480 -> 390) & Adjusted Target without punishing her!
        if ($ani = $empByCode->get('YHS12345')) {
            $prodService->recordDowntime([
                'employee_id' => $ani->id,
                'section_id' => $ani->section_id,
                'production_order_id' => $orderJacket->id,
                'record_date' => '2026-11-04',
                'downtime_minutes' => 90,
                'category' => DowntimeCategory::MACHINE_BREAKDOWN,
                'reason' => 'Motor servo mesin jarum 1 gangguan teknis; perbaikan mekanik 90 menit (bukan kesalahan operator).',
            ], $actorId);

            foreach ($sampleDays as $i => $d) {
                $isSecondOp = $i >= 4; // Multi-skill: executes Collar Attach AND Welt Pocket!
                $op = $isSecondOp ? $ops['OP-SEW-02'] : $ops['OP-SEW-01'];
                $actualOutput = match (true) {
                    $d === '2026-11-04' => 140, // During 90m breakdown day -> 140 * 2.76 SMV = 386.4m / 390m = 99.1%!
                    $isSecondOp => 132,        // 132 * 3.565 = 470.58m / 480m = 98.0%
                    default => 172,            // 172 * 2.76 = 474.72m / 480m = 98.9%
                };

                $prodService->recordProductionOutput($ani, [
                    'production_order_id' => $orderJacket->id,
                    'operation_id' => $op->id,
                    'record_date' => $d,
                    'actual_output' => $actualOutput,
                    'rework_qty' => $i === 2 ? 1 : 0,
                    'sop_compliance_flag' => true,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }

        // Dedi Kurniawan (YHS10102 — Cutting, multi-op)
        if ($dedi = $empByCode->get('YHS10102')) {
            foreach ($sampleDays as $i => $d) {
                $op = $i < 4 ? $ops['OP-CUT-01'] : $ops['OP-CUT-02'];
                $prodService->recordProductionOutput($dedi, [
                    'production_order_id' => $orderTee->id,
                    'operation_id' => $op->id,
                    'record_date' => $d,
                    'actual_output' => $i < 4 ? 710 : 920,
                    'rework_qty' => $i === 5 ? 4 : 0,
                    'sop_compliance_flag' => true,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }

        // Rina Marlina (YHS10103 — Sewing Overlock, 1 op, moderate rework)
        if ($rina = $empByCode->get('YHS10103')) {
            foreach ($sampleDays as $i => $d) {
                $prodService->recordProductionOutput($rina, [
                    'production_order_id' => $orderTee->id,
                    'operation_id' => $ops['OP-SEW-03']->id,
                    'record_date' => $d,
                    'actual_output' => 455,
                    'rework_qty' => 8,
                    'sop_compliance_flag' => $i !== 3,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }

        // Yulia Puspita (YHS10104 — Sewing Sleeve + Overlock, strong multi-skill)
        if ($yulia = $empByCode->get('YHS10104')) {
            foreach ($sampleDays as $i => $d) {
                $op = $i % 2 === 0 ? $ops['OP-SEW-04'] : $ops['OP-SEW-03'];
                $prodService->recordProductionOutput($yulia, [
                    'production_order_id' => $orderHoodie->id,
                    'operation_id' => $op->id,
                    'record_date' => $d,
                    'actual_output' => $i % 2 === 0 ? 228 : 445,
                    'rework_qty' => 2,
                    'sop_compliance_flag' => true,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }

        // Nurhayati (YHS10105 — Finishing)
        if ($nur = $empByCode->get('YHS10105')) {
            foreach ($sampleDays as $i => $d) {
                $prodService->recordProductionOutput($nur, [
                    'production_order_id' => $orderTee->id,
                    'operation_id' => $ops['OP-FIN-01']->id,
                    'record_date' => $d,
                    'actual_output' => 382,
                    'rework_qty' => 3,
                    'sop_compliance_flag' => true,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }

        // Fajar Nugroho (YHS10106 — Packing, with 1 operator-caused idle downtime 45m)
        if ($fajar = $empByCode->get('YHS10106')) {
            $prodService->recordDowntime([
                'employee_id' => $fajar->id,
                'section_id' => $fajar->section_id,
                'production_order_id' => $orderTee->id,
                'record_date' => '2026-11-05',
                'downtime_minutes' => 45,
                'category' => DowntimeCategory::OPERATOR_CAUSED,
                'reason' => 'Meninggalkan meja packing di luar jam istirahat tanpa koordinasi leader.',
            ], $actorId);

            foreach ($sampleDays as $i => $d) {
                $prodService->recordProductionOutput($fajar, [
                    'production_order_id' => $orderTee->id,
                    'operation_id' => $ops['OP-PCK-01']->id,
                    'record_date' => $d,
                    'actual_output' => 495,
                    'rework_qty' => 12,
                    'sop_compliance_flag' => $i !== 4,
                    'order_completed_on_time' => $i !== 6,
                ], $actorId);
            }
        }

        // Wahyu Hidayat (YHS10107 — Embroidery) & Taufik Rahman (YHS10108 — Printing)
        if ($wahyu = $empByCode->get('YHS10107')) {
            foreach ($sampleDays as $d) {
                $prodService->recordProductionOutput($wahyu, [
                    'production_order_id' => $orderHoodie->id,
                    'operation_id' => $ops['OP-EMB-01']->id,
                    'record_date' => $d,
                    'actual_output' => 190,
                    'rework_qty' => 2,
                    'sop_compliance_flag' => true,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }

        if ($taufik = $empByCode->get('YHS10108')) {
            foreach ($sampleDays as $d) {
                $prodService->recordProductionOutput($taufik, [
                    'production_order_id' => $orderHoodie->id,
                    'operation_id' => $ops['OP-PRT-01']->id,
                    'record_date' => $d,
                    'actual_output' => 270,
                    'rework_qty' => 6,
                    'sop_compliance_flag' => true,
                    'order_completed_on_time' => true,
                ], $actorId);
            }
        }
    }
}
