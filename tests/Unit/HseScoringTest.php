<?php

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\InspectionStatus;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Hse\Services\HseService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class HseScoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
        ]);

        $this->admin = User::factory()->create(['email' => 'hse.unit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    private function makeEmp(string $code, string $nik): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'HSE Unit '.$code,
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);
    }

    public function test_hse_strict_six_item_checklist_validation_rejects_empty_partial_null_and_contradiction(): void
    {
        $hse = app(HseService::class);
        $emp = $this->makeEmp('UHSE001', '3215048400000001');

        $invalidChecklists = [
            // 1. Empty checklist (was previously auto-defaulted to true!)
            [],
            // 2. Partial checklist missing emergency_access
            ['ppe_worn' => true, 'machine_guard' => true, 'safety_sop' => true, 'cable_electrical' => true, 'ergonomic_posture' => true],
            // 3. Null value instead of explicit boolean
            ['ppe_worn' => true, 'machine_guard' => null, 'safety_sop' => true, 'cable_electrical' => true, 'ergonomic_posture' => true, 'emergency_access' => true],
            // 4. Unknown key
            ['ppe_worn' => true, 'machine_guard' => true, 'safety_sop' => true, 'cable_electrical' => true, 'ergonomic_posture' => true, 'emergency_access' => true, 'extra' => true],
        ];

        foreach ($invalidChecklists as $idx => $chk) {
            $caught = false;
            try {
                $hse->recordInspection([
                    'employee_id' => $emp->id,
                    'inspection_date' => '2026-11-10',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                ], $chk, null, $this->admin->id);
            } catch (ValidationException $e) {
                $caught = array_key_exists('checklist', $e->errors());
            }
            $this->assertTrue($caught, "Expected checklist ValidationException for invalid HSE payload #{$idx}");
        }

        // Contradiction between ppe_compliant=true and checklist['ppe_worn']=false MUST fail
        try {
            $hse->recordInspection([
                'employee_id' => $emp->id,
                'inspection_date' => '2026-11-10',
                'attribution_scope' => AttributionScope::INDIVIDUAL,
                'ppe_compliant' => true,
            ], HseService::defaultChecklist(false, true), null, $this->admin->id);
            $this->fail('Expected ValidationException on ppe_compliant contradiction');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ppe_compliant', $e->errors());
        }
    }

    public function test_incomplete_db_checklist_row_is_excluded_from_scoring_and_area_only_never_penalizes(): void
    {
        $emp = $this->makeEmp('UHSE002', '3215048400000002');

        // Insert a legacy/corrupted row directly with empty checklist_results -> scoring MUST exclude it (PENDING!)
        SafetyInspection::query()->create([
            'inspector_id' => $this->admin->id,
            'inspection_date' => '2026-11-05',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'employee_id' => $emp->id,
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'ppe_compliant' => true,
            'safety_sop_compliant' => true,
            'hazard_reported_count' => 0,
            'checklist_results' => [],
            'compliance_score' => '100.00',
            'status' => InspectionStatus::CLOSED,
        ]);

        // Also record failing AREA_ONLY inspection
        app(HseService::class)->recordInspection([
            'inspection_date' => '2026-11-06',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'attribution_scope' => AttributionScope::AREA_ONLY,
        ], HseService::defaultChecklist(false, false, false), null, $this->admin->id);

        $eval = app(HseScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $eval['status']);
        $this->assertNull($eval['total_score']);
        $this->assertEquals(1, $eval['metrics']['incomplete_inspections_excluded']);
    }

    public function test_verified_violations_point_in_time_training_and_hazard_bounds(): void
    {
        $hse = app(HseService::class);
        $scorer = app(HseScoringService::class);
        $emp = $this->makeEmp('UHSE003', '3215048400000003');

        // 1 inspection: PPE=true, SOP=true, hazard_reported=5 (capped at 100.00)
        $hse->recordInspection([
            'employee_id' => $emp->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'hazard_reported_count' => 5,
        ], HseService::defaultChecklist(true, true), null, $this->admin->id);

        // 1 Minor verified violation (-10) + 1 Critical unverified violation (0)
        $hse->recordViolation($emp, [
            'violation_date' => '2026-11-12',
            'violation_type' => ViolationType::PPE,
            'severity' => ViolationSeverity::MINOR,
            'description' => 'Minor PPE',
        ], null, true, $this->admin->id);
        $hse->recordViolation($emp, [
            'violation_date' => '2026-11-13',
            'violation_type' => ViolationType::UNSAFE_ACT,
            'severity' => ViolationSeverity::CRITICAL,
            'description' => 'Unverified Critical',
        ], null, false, $this->admin->id);

        // Training scheduled Nov 10, completed Dec 2 -> NOT completed in Nov (0.00%)
        TrainingRecord::query()->create([
            'employee_id' => $emp->id,
            'training_code' => 'TRN-U-01',
            'training_name' => 'K3 Wajib',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-11-10',
            'completed_date' => '2026-12-02',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::COMPLETED,
        ]);

        $eval = $scorer->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('100.00', $eval['indicators']['HSE-PPE']['score']);
        $this->assertEquals('100.00', $eval['indicators']['HSE-SOP']['score']);
        $this->assertEquals('100.00', $eval['indicators']['HSE-CHK']['score']);
        $this->assertEquals('90.00', $eval['indicators']['HSE-VIO']['score']);
        $this->assertArrayNotHasKey('HSE-TRN', $eval['indicators']);
        $this->assertArrayNotHasKey('HSE-HZD', $eval['indicators']);
        // 30 + 25 + 25 + 18 = 98.00 (hazard reporting & training excluded from HSE score)
        $this->assertEquals('98.00', $eval['total_score']);
    }
}
