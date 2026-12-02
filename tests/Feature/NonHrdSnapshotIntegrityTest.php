<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Services\HseService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeService;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Services\QcService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class NonHrdSnapshotIntegrityTest extends TestCase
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
            QcMasterSeeder::class,
            IeMasterSeeder::class,
        ]);

        SystemSetting::setBoolean('enable_smv_module', true);

        $this->admin = User::factory()->create(['email' => 'snap.test@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    public function test_snapshot_contains_all_nine_mandatory_fields_and_preserves_v1_unchanged_after_recalculation(): void
    {
        $emp = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'SNAP001',
            'nik' => '3215047500000001',
            'full_name' => 'Snapshot Integrity Operator',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);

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
        $order = $ps->saveOrder(null, ['order_number' => 'PO-SNAP-01', 'buyer_name' => 'Buyer Snap', 'style_code' => 'ST-SNAP', 'style_name' => 'Style Snap', 'order_qty' => 500, 'difficulty_factor' => '1.0000', 'start_date' => '2026-11-01', 'due_date' => '2026-11-30'], $this->admin->id);
        $op = $ps->saveOperation(null, ['department_id' => $this->prodDept->id, 'section_id' => $this->sewSec->id, 'operation_code' => 'OP-SNAP-1', 'operation_name' => 'Op Snap', 'standard_smv' => '1.0000', 'difficulty_level' => OperationDifficulty::EASY], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $order->id, 'operation_id' => $op->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        app(QcService::class)->recordInspection($emp, ['production_order_id' => $order->id, 'operation_id' => $op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200], [], $this->admin->id);
        $skill = SkillCategory::query()->where('code', 'SKL-MCH-SNLS')->firstOrFail();
        app(IeService::class)->recordSkillAssessment($emp, $skill, ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        app(IeService::class)->recordEfficiency($emp, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
        app(HseService::class)->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'hazard_reported_count' => 2], HseService::defaultChecklist(), null, $this->admin->id);
        app(FiveSService::class)->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);

        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => 'PER-SNAP-01',
            'name' => 'Snapshot Integrity Period',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);

        // 1. Create Snapshot v1
        $res1 = $engine->calculateEmployeeForPeriod($emp, $period, null, $this->admin->id);
        $snapV1 = $res1->latestSnapshot;
        $this->assertNotNull($snapV1);
        $this->assertEquals(1, $snapV1->version_number);
        $this->assertEquals(CompletenessStatus::COMPLETE, $snapV1->completeness_status);

        // Verify ALL 9 required fields from Section 8 exist and are accurate
        // 1) Source scores, 2) Indicator breakdown, 3) Formula version, 4) KPI profile version,
        // 5) Source weights, 6) Weighted contribution, 7) Calculation timestamp, 8) Calculation run ID, 9) Snapshot hash
        $this->assertNotEmpty($snapV1->source_metrics_json);
        $this->assertArrayHasKey('production', $snapV1->indicator_breakdown_json);
        $this->assertArrayHasKey('qc', $snapV1->indicator_breakdown_json);
        $this->assertArrayHasKey('ie', $snapV1->indicator_breakdown_json);
        $this->assertArrayHasKey('hse', $snapV1->indicator_breakdown_json);
        $this->assertArrayHasKey('five_s', $snapV1->indicator_breakdown_json);

        $this->assertArrayHasKey('_meta', $snapV1->formula_versions_json);
        $this->assertEquals('KPI-SEWING', $snapV1->formula_versions_json['_meta']['profile_code']);
        $this->assertNotNull($snapV1->formula_versions_json['_meta']['profile_version']);
        $this->assertArrayHasKey('PROD-TGT', $snapV1->formula_versions_json);
        $this->assertArrayHasKey('QC-DEF', $snapV1->formula_versions_json);
        $this->assertArrayHasKey('IE-SKL', $snapV1->formula_versions_json);
        $this->assertArrayHasKey('HSE-PPE', $snapV1->formula_versions_json);
        $this->assertArrayHasKey('5R-RINGKAS', $snapV1->formula_versions_json);

        $this->assertArrayHasKey('production', $snapV1->weights_snapshot_json);
        $this->assertEquals('25.00', $snapV1->weights_snapshot_json['production']['weight_pct']);
        $this->assertNotNull($snapV1->weights_snapshot_json['production']['weighted_contribution']);
        $this->assertNotNull($snapV1->created_at);
        $this->assertNotNull($snapV1->calculation_run_id);
        $this->assertEquals(64, strlen($snapV1->snapshot_hash));
        $this->assertTrue($snapV1->verifyIntegrity());

        $v1OriginalHash = $snapV1->snapshot_hash;
        $v1OriginalFinalScore = (string) $snapV1->final_score_snapshot;
        $v1OriginalFormulas = $snapV1->formula_versions_json;

        // 2. Mutate source data (add Critical HSE violation) AND publish a KPI formula change
        app(HseService::class)->recordViolation($emp, [
            'violation_date' => '2026-11-18',
            'violation_type' => ViolationType::UNSAFE_ACT,
            'severity' => ViolationSeverity::CRITICAL,
            'description' => 'Pelanggaran kritis setelah snapshot v1',
        ], null, true, $this->admin->id);

        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        $sewDef = AssessmentIndicator::query()->where('assessment_profile_id', $profile->id)->where('code', 'SEW-DEF')->firstOrFail();
        app(KpiConfigurationService::class)->publishFormulaVersion($sewDef, [
            'formula_type' => FormulaType::DEFECT_RATE,
            'formula_expression' => 'max(0, 100 - ((weighted_operator_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))',
            'parameters_json' => ['penalty_multiplier' => 15],
            'effective_date' => '2026-11-01',
            'change_notes' => 'Perubahan v2 setelah snapshot v1',
        ], $this->admin->id);

        // 3. Recalculate -> Snapshot v2 created
        $res2 = $engine->calculateEmployeeForPeriod($emp, $period, null, $this->admin->id);
        $snapV2 = $res2->latestSnapshot;

        $this->assertEquals(2, $snapV2->version_number);
        $this->assertNotEquals($v1OriginalFinalScore, (string) $snapV2->final_score_snapshot);
        $this->assertNotEquals($v1OriginalHash, $snapV2->snapshot_hash);
        $this->assertEquals(2, $snapV2->formula_versions_json['QC-DEF']['version']);
        $this->assertTrue($snapV2->verifyIntegrity());

        // 4. Snapshot v1 MUST remain byte-for-byte identical and hash valid!
        $snapV1Fresh = AssessmentSnapshot::query()->findOrFail($snapV1->id);
        $this->assertEquals($v1OriginalHash, $snapV1Fresh->snapshot_hash);
        $this->assertEquals($v1OriginalFinalScore, (string) $snapV1Fresh->final_score_snapshot);
        $this->assertEquals($v1OriginalFormulas, $snapV1Fresh->formula_versions_json);
        $this->assertTrue($snapV1Fresh->verifyIntegrity());

        // 5. Eloquent update/delete on Snapshot v1 MUST throw LogicException
        try {
            $snapV1Fresh->update(['final_score_snapshot' => '100.0000']);
            $this->fail('Expected LogicException mutating snapshot');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // 6. Verify hash integrity check catches in-memory payload tampering
        $snapV1Fresh->final_score_snapshot = '12.3456';
        $this->assertFalse($snapV1Fresh->verifyIntegrity());
    }
}
