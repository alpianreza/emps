<?php

namespace Tests\Feature;

use App\Livewire\Production\ProductionAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class ProductionAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private User $prodAdmin;

    private User $employeeUser;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $simpleOp;

    private ProductionOperation $complexOp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
        ]);

        SystemSetting::setBoolean('enable_smv_module', true);

        $this->prodAdmin = User::factory()->create(['is_active' => true]);
        $this->prodAdmin->assignRole(RoleName::PRODUCTION_ADMIN->value);

        $this->employeeUser = User::factory()->create(['is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $prodService = app(ProductionService::class);
        $this->order = $prodService->saveOrder(null, [
            'order_number' => 'PO-TEST-001',
            'buyer_name' => 'Buyer Test',
            'style_code' => 'STY-001',
            'style_name' => 'Test Garment',
            'order_qty' => 5000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->prodAdmin->id);

        $this->simpleOp = $prodService->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SIMPLE',
            'operation_name' => 'Simple Hemming',
            'standard_smv' => '0.5000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->prodAdmin->id);

        $this->complexOp = $prodService->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-COMPLEX',
            'operation_name' => 'Tailored Welt Pocket',
            'standard_smv' => '4.0000',
            'difficulty_level' => OperationDifficulty::CRITICAL,
        ], $this->prodAdmin->id);
    }

    private function makeOperator(string $code, string $nik, string $name): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => $name,
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->prodAdmin->id);
    }

    public function test_missing_production_records_flags_pending_assessment_never_zero(): void
    {
        $op = $this->makeOperator('YHS90001', '3215049000000001', 'Operator Kosong');
        $eval = app(ProductionScoringService::class)->evaluate($op, '2026-11-01', '2026-11-30');

        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $eval['status']);
        $this->assertNull($eval['total_score']);
    }

    public function test_smv_fairness_gives_equal_score_across_different_operations_not_raw_output(): void
    {
        $prodService = app(ProductionService::class);
        $scorer = app(ProductionScoringService::class);

        $opSimple = $this->makeOperator('YHS90002', '3215049000000002', 'Operator Simple');
        $opComplex = $this->makeOperator('YHS90003', '3215049000000003', 'Operator Complex');

        // Operator A: 960 pcs × 0.50 SMV = 480 Earned SMV
        $prodService->recordProductionOutput($opSimple, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->simpleOp->id,
            'record_date' => '2026-11-05',
            'actual_output' => 960,
            'effective_working_minutes' => 480,
        ], $this->prodAdmin->id);

        // Operator B: 120 pcs × 4.00 SMV = 480 Earned SMV (8x fewer raw pcs, SAME exact effort!)
        $prodService->recordProductionOutput($opComplex, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->complexOp->id,
            'record_date' => '2026-11-05',
            'actual_output' => 120,
            'effective_working_minutes' => 480,
        ], $this->prodAdmin->id);

        $evalA = $scorer->evaluate($opSimple, '2026-11-01', '2026-11-30');
        $evalB = $scorer->evaluate($opComplex, '2026-11-01', '2026-11-30');

        $this->assertEquals('480.00', $evalA['metrics']['earned_standard_minutes']);
        $this->assertEquals('480.00', $evalB['metrics']['earned_standard_minutes']);
        $this->assertEquals('100.00', $evalA['indicators']['PROD-TGT']['score']);
        $this->assertEquals('100.00', $evalB['indicators']['PROD-TGT']['score']);
        $this->assertEquals('100.00', $evalA['indicators']['PROD-PRD']['score']);
        $this->assertEquals('100.00', $evalB['indicators']['PROD-PRD']['score']);
        $this->assertEquals($evalA['total_score'], $evalB['total_score']);
    }

    public function test_non_operator_machine_breakdown_never_penalizes_operator_score(): void
    {
        $prodService = app(ProductionService::class);
        $scorer = app(ProductionScoringService::class);

        $op = $this->makeOperator('YHS90004', '3215049000000004', 'Operator Mesin Rusak');

        // 120 minutes machine breakdown (non-operator) -> Available working minutes = 480 - 120 = 360 min
        $prodService->recordDowntime([
            'employee_id' => $op->id,
            'section_id' => $op->section_id,
            'production_order_id' => $this->order->id,
            'record_date' => '2026-11-06',
            'downtime_minutes' => 120,
            'category' => DowntimeCategory::MACHINE_BREAKDOWN,
            'reason' => 'Motor mesin putus',
        ], $this->prodAdmin->id);

        // Operator completes 90 pcs × 4.00 SMV = 360 Earned SMV in the remaining 360 available minutes
        $prodService->recordProductionOutput($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->complexOp->id,
            'record_date' => '2026-11-06',
            'actual_output' => 90,
            'effective_working_minutes' => 480,
        ], $this->prodAdmin->id);

        $eval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');

        // Simplified evidence-based Production: downtime is recorded in DB for operational logs ONLY, NOT subtracted from score!
        // 90 pcs × 4.00 SMV = 360 earned / 480 actual working minutes = 75.00% (TGT 45%, PRD 35%), RWK 100% (20%) => 80.00
        $this->assertEquals(480, $eval['metrics']['available_working_minutes']);
        $this->assertEquals('360.00', $eval['metrics']['earned_standard_minutes']);
        $this->assertEquals('75.00', $eval['indicators']['PROD-TGT']['score']);
        $this->assertEquals('75.00', $eval['indicators']['PROD-PRD']['score']);
        $this->assertEquals('100.00', $eval['indicators']['PROD-RWK']['score']);
        $this->assertEquals('80.00', $eval['total_score']);
        $this->assertTrue($eval['metrics']['downtime_excluded_from_score']);
        $this->assertArrayNotHasKey('PROD-UTL', $eval['indicators']);
        $this->assertDatabaseHas('downtime_records', ['employee_id' => $op->id, 'downtime_minutes' => 120]);
    }

    public function test_operator_downtime_rework_sop_and_multi_op_flexibility_bcmath_precision(): void
    {
        $prodService = app(ProductionService::class);
        $scorer = app(ProductionScoringService::class);

        $op = $this->makeOperator('YHS90005', '3215049000000005', 'Operator Multi Op');

        // 48 minutes operator downtime logged in DB (operational history only — 0% effect on score!)
        $prodService->recordDowntime([
            'employee_id' => $op->id,
            'section_id' => $op->section_id,
            'production_order_id' => $this->order->id,
            'record_date' => '2026-11-09',
            'downtime_minutes' => 48,
            'category' => DowntimeCategory::OPERATOR_CAUSED,
            'reason' => 'Idle tanpa alasan operasional',
        ], $this->prodAdmin->id);

        // Day 1: Simple op (960 pcs * 0.50 SMV = 480m earned, 20 rework)
        $prodService->recordProductionOutput($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->simpleOp->id,
            'record_date' => '2026-11-09',
            'actual_output' => 960,
            'rework_qty' => 20,
            'sop_compliance_flag' => true,
            'order_completed_on_time' => true,
        ], $this->prodAdmin->id);

        // Day 2: Complex op (120 pcs * 4.00 SMV = 480m earned, 7 rework)
        $prodService->recordProductionOutput($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->complexOp->id,
            'record_date' => '2026-11-10',
            'actual_output' => 120,
            'rework_qty' => 7,
            'sop_compliance_flag' => false,
            'order_completed_on_time' => true,
        ], $this->prodAdmin->id);

        $eval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');

        // TGT & PRD: 960m / 960m = 100.00; RWK: 27 / 1080 = 2.50% * 8 = 20 penalty => 80.00
        // Total = 100*0.45 + 100*0.35 + 80*0.20 = 96.00 (downtime, SOP flag, flexibility excluded from score!)
        $this->assertEquals('100.00', $eval['indicators']['PROD-TGT']['score']);
        $this->assertEquals('100.00', $eval['indicators']['PROD-PRD']['score']);
        $this->assertEquals('80.00', $eval['indicators']['PROD-RWK']['score']);
        $this->assertEquals('96.00', $eval['total_score']);
        $this->assertArrayNotHasKey('PROD-UTL', $eval['indicators']);
        $this->assertArrayNotHasKey('PROD-SOP', $eval['indicators']);
        $this->assertArrayNotHasKey('PROD-FLX', $eval['indicators']);
    }

    public function test_production_immutability_and_rbac_livewire_center(): void
    {
        $op = $this->makeOperator('YHS90006', '3215049000000006', 'Operator RBAC');
        $rec = app(ProductionService::class)->recordProductionOutput($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->simpleOp->id,
            'record_date' => '2026-11-05',
            'actual_output' => 900,
        ], $this->prodAdmin->id);

        try {
            $rec->delete();
            $this->fail('Expected LogicException deleting ProductionRecord');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // Employee cannot access /production
        $this->actingAs($this->employeeUser)->get('/production')->assertForbidden();

        // Production Admin can access /production and record output via Livewire
        $this->actingAs($this->prodAdmin)
            ->get('/production')
            ->assertOk()
            ->assertSee('Penilaian Produksi Berbasis SMV');

        Livewire::actingAs($this->prodAdmin)
            ->test(ProductionAssessmentCenter::class)
            ->call('openOutputModal')
            ->set('out_employee_id', (string) $op->id)
            ->set('out_order_id', (string) $this->order->id)
            ->set('out_operation_id', (string) $this->complexOp->id)
            ->set('out_date', '2026-11-12')
            ->set('out_actual_output', '115')
            ->set('out_rework_qty', '1')
            ->call('saveOutput')
            ->assertHasNoErrors();
    }
}
