<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Services\HseService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeService;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Models\AssessmentWeight;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Services\QcService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NonHrdAssessmentCompletenessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private AssessmentPeriod $period;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
            QcMasterSeeder::class,
            IeMasterSeeder::class,
        ]);

        SystemSetting::setBoolean('enable_smv_module', true);

        $this->admin = User::factory()->create(['email' => 'complete.test@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $this->period = app(AutomatedScoringEngine::class)->createPeriod([
            'code' => 'PER-COMP-2026-11',
            'name' => 'Periode Uji Completeness P1',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);
    }

    private function seedFiveSourcesWithoutFiveS(Employee $emp): void
    {
        AttendanceSchedule::query()->create([
            'employee_id' => $emp->id,
            'work_date' => '2026-11-10',
            'shift_code' => 'SHIFT-1',
            'scheduled_start' => '07:30:00',
            'scheduled_end' => '16:30:00',
            'scheduled_minutes' => 480,
            'is_working_day' => true,
            'source' => 'manual',
        ]);
        AttendanceRecord::query()->create([
            'employee_id' => $emp->id,
            'attendance_date' => '2026-11-10',
            'clock_in' => '07:25:00',
            'clock_out' => '16:35:00',
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'actual_work_minutes' => 480,
            'status' => AttendanceStatus::PRESENT,
        ]);

        $ps = app(ProductionService::class);
        $order = $ps->saveOrder(null, [
            'order_number' => 'PO-CMP-'.$emp->employee_code,
            'buyer_name' => 'Buyer CMP',
            'style_code' => 'ST-CMP',
            'style_name' => 'Style CMP',
            'order_qty' => 500,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);
        $op = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-CMP-'.$emp->employee_code,
            'operation_name' => 'Op CMP',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->admin->id);

        $ps->recordProductionOutput($emp, ['production_order_id' => $order->id, 'operation_id' => $op->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        app(QcService::class)->recordInspection($emp, ['production_order_id' => $order->id, 'operation_id' => $op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200], [], $this->admin->id);
        $skill = SkillCategory::query()->where('code', 'SKL-MCH-SNLS')->firstOrFail();
        app(IeService::class)->recordSkillAssessment($emp, $skill, ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        app(IeService::class)->recordEfficiency($emp, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
        app(HseService::class)->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'hazard_reported_count' => 2], HseService::defaultChecklist(), null, $this->admin->id);
    }

    private function makeEmp(string $code, string $nik, ?int $deptId = null, ?int $posId = null): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'Completeness '.$code,
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $deptId ?? $this->prodDept->id,
            'section_id' => $deptId ? null : $this->sewSec->id,
            'position_id' => $posId ?? $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);
    }

    /**
     * Insert a new immutable version (v2) of assessment_weights for the given profile
     * (respects PostgreSQL epms_guard_assessment_weights() immutability trigger).
     *
     * @param  array<string, array{weight_pct: string, is_required: bool}>  $overrides
     */
    private function publishVersion2Weights(AssessmentProfile $profile, array $overrides): void
    {
        $base = [
            AssessmentSource::HRD->value => ['weight_pct' => '20.00', 'is_required' => true],
            AssessmentSource::PRODUCTION->value => ['weight_pct' => '25.00', 'is_required' => true],
            AssessmentSource::QC->value => ['weight_pct' => '20.00', 'is_required' => true],
            AssessmentSource::IE->value => ['weight_pct' => '15.00', 'is_required' => true],
            AssessmentSource::HSE->value => ['weight_pct' => '10.00', 'is_required' => true],
            AssessmentSource::FIVE_S->value => ['weight_pct' => '10.00', 'is_required' => true],
        ];

        $nextVersion = ((int) AssessmentWeight::query()->where('assessment_profile_id', $profile->id)->max('version')) + 1;

        foreach ($base as $source => $cfg) {
            $merged = array_merge($cfg, $overrides[$source] ?? []);
            AssessmentWeight::query()->create([
                'assessment_profile_id' => $profile->id,
                'source_module' => $source,
                'weight_pct' => $merged['weight_pct'],
                'is_required' => $merged['is_required'],
                'version' => $nextVersion,
                'effective_date' => '2026-11-01',
                'is_active' => true,
                'created_by' => $this->admin->id,
            ]);
        }
    }

    public function test_optional_source_with_zero_weight_does_not_block_completion_and_total_weight_stays_100(): void
    {
        $emp = $this->makeEmp('CMP001', '3215047600000001');
        $this->seedFiveSourcesWithoutFiveS($emp);

        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        // Make 5S optional with weight=0.00 and shift its 10% to HSE (20%) -> Total remains exact 100.00%
        $this->publishVersion2Weights($profile, [
            AssessmentSource::FIVE_S->value => ['weight_pct' => '0.00', 'is_required' => false],
            AssessmentSource::HSE->value => ['weight_pct' => '20.00', 'is_required' => true],
        ]);

        $result = app(AutomatedScoringEngine::class)->calculateEmployeeForPeriod($emp, $this->period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::COMPLETE, $result->completeness_status);
        $this->assertNotNull($result->final_score);
        $this->assertEmpty($result->missing_sources);
        $this->assertNull($result->five_s_score);
    }

    public function test_optional_source_with_positive_weight_blocks_completion_without_silent_renormalization(): void
    {
        $emp = $this->makeEmp('CMP002', '3215047600000002');
        $this->seedFiveSourcesWithoutFiveS($emp);

        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        // Make 5S optional (is_required=false) BUT keep positive weight=10.00% -> MUST NOT silently drop 10% or renormalize!
        $this->publishVersion2Weights($profile, [
            AssessmentSource::FIVE_S->value => ['weight_pct' => '10.00', 'is_required' => false],
        ]);

        $result = app(AutomatedScoringEngine::class)->calculateEmployeeForPeriod($emp, $this->period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $result->completeness_status);
        $this->assertNull($result->final_score);
        $this->assertNotEmpty($result->missing_sources);
        $reasonsJoined = implode(' ', (array) ($result->missing_sources[0]['reasons'] ?? []));
        $this->assertStringContainsString('bobot', strtolower($reasonsJoined));
    }

    public function test_required_source_with_zero_weight_still_blocks_when_incomplete(): void
    {
        $emp = $this->makeEmp('CMP003', '3215047600000003');
        $this->seedFiveSourcesWithoutFiveS($emp);

        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        $this->publishVersion2Weights($profile, [
            AssessmentSource::FIVE_S->value => ['weight_pct' => '0.00', 'is_required' => true],
            AssessmentSource::HSE->value => ['weight_pct' => '20.00', 'is_required' => true],
        ]);

        $result = app(AutomatedScoringEngine::class)->calculateEmployeeForPeriod($emp, $this->period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $result->completeness_status);
        $this->assertNull($result->final_score);
    }

    public function test_invalid_source_weight_sum_not_100_blocks_misleading_final_score(): void
    {
        $emp = $this->makeEmp('CMP004', '3215047600000004');
        $this->seedFiveSourcesWithoutFiveS($emp);
        app(FiveSService::class)->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);

        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        // Publish invalid v2 weights whose sum = 90.00% != 100.00%
        $this->publishVersion2Weights($profile, [
            AssessmentSource::FIVE_S->value => ['weight_pct' => '0.00', 'is_required' => false],
        ]);

        $result = app(AutomatedScoringEngine::class)->calculateEmployeeForPeriod($emp, $this->period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $result->completeness_status);
        $this->assertNull($result->final_score);
        $this->assertEquals('weight_configuration', $result->missing_sources[0]['source']);
    }

    public function test_missing_kpi_profile_does_not_silently_fallback_to_wrong_weights(): void
    {
        $unmappedDept = Department::query()->create(['code' => 'UNMAPPED-X', 'name' => 'Departemen Tanpa KPI', 'is_active' => true]);
        $unmappedPos = Position::query()->create(['department_id' => $unmappedDept->id, 'code' => 'POS-UNMAP-X', 'name' => 'Staff Tanpa KPI', 'job_family' => 'unmapped_custom', 'is_active' => true]);
        $emp = $this->makeEmp('CMP005', '3215047600000005', $unmappedDept->id, $unmappedPos->id);
        $this->seedFiveSourcesWithoutFiveS($emp);
        app(FiveSService::class)->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);

        $result = app(AutomatedScoringEngine::class)->calculateEmployeeForPeriod($emp, $this->period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $result->completeness_status);
        $this->assertNull($result->final_score);
        $this->assertEquals('kpi_profile', $result->missing_sources[0]['source']);
    }
}
