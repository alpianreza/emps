<?php

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Models\WorkingHour;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ProductionScoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Section $cutSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $opEasy;

    private ProductionOperation $opHard;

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

        $this->admin = User::factory()->create(['email' => 'prod.unit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->cutSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $ps = app(ProductionService::class);
        $this->order = $ps->saveOrder(null, [
            'order_number' => 'PO-UNIT-PROD-01',
            'buyer_name' => 'Buyer Prod Unit',
            'style_code' => 'ST-UP-01',
            'style_name' => 'Jacket Unit Test',
            'order_qty' => 2000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $this->opEasy = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-UP-1',
            'operation_name' => 'Simple Stitch (SMV 1.0)',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->admin->id);

        $this->opHard = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-UP-2',
            'operation_name' => 'Complex Welt Pocket (SMV 2.5)',
            'standard_smv' => '2.5000',
            'difficulty_level' => OperationDifficulty::HARD,
        ], $this->admin->id);
    }

    private function makeEmp(string $code, string $nik, ?int $sectionId): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'Prod Unit '.$code,
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $sectionId,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);
    }

    public function test_smv_fairness_overtime_and_non_operator_vs_operator_downtime(): void
    {
        $ps = app(ProductionService::class);
        $scorer = app(ProductionScoringService::class);
        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        $empA = $this->makeEmp('UP001', '3215048100000001', $this->sewSec->id);
        $empB = $this->makeEmp('UP002', '3215048100000002', $this->cutSec->id);

        // Overtime 120m + regular 480m = 600m; non-op section downtime (SEW) 60m => 540m available for empA only
        $ps->recordWorkingHour($empA, [
            'work_date' => '2026-11-10',
            'scheduled_minutes' => 480,
            'effective_working_minutes' => 480,
            'overtime_minutes' => 120,
        ], $this->admin->id);

        $ps->recordDowntime([
            'employee_id' => null,
            'section_id' => $this->sewSec->id,
            'record_date' => '2026-11-10',
            'downtime_minutes' => 60,
            'category' => DowntimeCategory::MACHINE_BREAKDOWN,
            'reason' => 'Mesin line sewing rusak',
        ], $this->admin->id);

        // empA executes 2 operations same day: 240*1.0 (240m) + 120*2.5 (300m) = 540m earned == 540m available
        $ps->recordProductionOutput($empA, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->opEasy->id,
            'record_date' => '2026-11-10',
            'actual_output' => 240,
        ], $this->admin->id);
        $ps->recordProductionOutput($empA, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->opHard->id,
            'record_date' => '2026-11-10',
            'actual_output' => 120,
        ], $this->admin->id);

        // empB in CUT section MUST NOT inherit SEW section downtime (remains 480m available)
        $ps->recordProductionOutput($empB, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->opEasy->id,
            'record_date' => '2026-11-10',
            'actual_output' => 480,
        ], $this->admin->id);

        $evalA = $scorer->evaluate($empA, '2026-11-01', '2026-11-30', $profile);
        $evalB = $scorer->evaluate($empB, '2026-11-01', '2026-11-30', $profile);

        // Actual working minutes = 480 + 120 = 600m (downtime stored as operational log only, NOT subtracted from score)
        // Earned = 240*1.0 + 120*2.5 = 540m => 540/600 = 90.00% on TGT (45%) & PRD (35%), RWK (20%) = 100.00% => 92.00
        $this->assertEquals(600, $evalA['metrics']['available_working_minutes']);
        $this->assertEquals('540.00', $evalA['metrics']['earned_standard_minutes']);
        $this->assertEquals('90.00', $evalA['indicators']['PROD-TGT']['score']);
        $this->assertEquals('90.00', $evalA['indicators']['PROD-PRD']['score']);
        $this->assertEquals('100.00', $evalA['indicators']['PROD-RWK']['score']);
        $this->assertArrayNotHasKey('PROD-UTL', $evalA['indicators']);
        $this->assertArrayNotHasKey('PROD-FLX', $evalA['indicators']);
        $this->assertEquals('92.00', $evalA['total_score']);
        $this->assertTrue($evalA['metrics']['downtime_excluded_from_score']);

        // empB executes 480m in 480m actual working minutes = 100.00%
        $this->assertEquals(480, $evalB['metrics']['available_working_minutes']);
        $this->assertEquals('100.00', $evalB['indicators']['PROD-TGT']['score']);
        $this->assertEquals('100.00', $evalB['total_score']);
    }

    public function test_missing_working_hours_coverage_returns_pending_assessment_never_fabricates_480(): void
    {
        $emp = $this->makeEmp('UP003', '3215048100000003', $this->sewSec->id);

        // Insert a ProductionRecord directly WITHOUT a matching WorkingHour row (simulates legacy/incomplete import)
        ProductionRecord::query()->create([
            'employee_id' => $emp->id,
            'production_order_id' => $this->order->id,
            'operation_id' => $this->opEasy->id,
            'record_date' => '2026-11-12',
            'actual_output' => 480,
            'rework_qty' => 0,
            'smv_applied' => '1.0000',
            'earned_standard_minutes' => '480.0000',
            'adjusted_target_snapshot' => '480.00',
            'sop_compliance_flag' => true,
            'order_completed_on_time' => true,
            'is_locked' => false,
            'recorded_by' => $this->admin->id,
        ]);

        $this->assertEquals(0, WorkingHour::query()->where('employee_id', $emp->id)->count());

        $eval = app(ProductionScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $eval['status']);
        $this->assertNull($eval['total_score']);
        $this->assertContains('2026-11-12', $eval['metrics']['missing_working_hour_dates']);
    }

    public function test_zero_output_with_rework_scores_zero_and_invalid_bounds_are_rejected(): void
    {
        $ps = app(ProductionService::class);
        $emp = $this->makeEmp('UP004', '3215048100000004', $this->sewSec->id);

        // Zero output + rework=5 => PROD-RWK = 0.00, PROD-FLX = 0.00
        $ps->recordProductionOutput($emp, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->opEasy->id,
            'record_date' => '2026-11-10',
            'actual_output' => 0,
            'rework_qty' => 5,
            'sop_compliance_flag' => false,
            'order_completed_on_time' => false,
        ], $this->admin->id);

        $eval = app(ProductionScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('0.00', $eval['indicators']['PROD-RWK']['score']);
        $this->assertEquals('0.00', $eval['total_score']);
        $this->assertArrayNotHasKey('PROD-FLX', $eval['indicators']);

        // Reject negative output, negative overtime, excessive overtime (>720m), and mismatched downtime section
        foreach ([
            fn () => $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->opEasy->id, 'record_date' => '2026-11-11', 'actual_output' => -10], $this->admin->id),
            fn () => $ps->recordWorkingHour($emp, ['work_date' => '2026-11-11', 'effective_working_minutes' => 480, 'overtime_minutes' => 900], $this->admin->id),
            fn () => $ps->recordDowntime(['employee_id' => $emp->id, 'section_id' => $this->cutSec->id, 'record_date' => '2026-11-11', 'downtime_minutes' => 30, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Spoofed section'], $this->admin->id),
        ] as $idx => $attempt) {
            $caught = false;
            try {
                $attempt();
            } catch (ValidationException) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected ValidationException for invalid production attempt #{$idx}");
        }
    }
}
