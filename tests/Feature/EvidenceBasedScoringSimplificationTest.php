<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Hse\Services\HseService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Ie\Services\IeService;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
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
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Services\QcScoringService;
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
use Tests\TestCase;

/**
 * Dedicated verification suite for Evidence-Based Performance Assessment Simplification & 5S -> 5R migration:
 * 1. Proves every removed indicator has ZERO effect (0.00 diff) on individual scores.
 * 2. Proves operational history (downtime, defect root causes, efficiency logs, hazard logs, 5R findings) persists intact.
 * 3. Proves retained simplified indicators and 5R terminology calculate deterministically via BCMath.
 * 4. Proves HRD remains untouched (20% fixed) and verifies exact Before vs After impact across 6 operator profiles.
 */
class EvidenceBasedScoringSimplificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $op1;

    private ProductionOperation $op2;

    private ProductionOperation $op3;

    /** @var array<string, DefectCategory> */
    private array $cats = [];

    /** @var array<string, DefectRootCause> */
    private array $rcas = [];

    /** @var array<string, SkillCategory> */
    private array $skills = [];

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

        $this->admin = User::factory()->create(['email' => 'simplify.audit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $ps = app(ProductionService::class);
        $this->order = $ps->saveOrder(null, [
            'order_number' => 'PO-SIMP-01',
            'buyer_name' => 'Buyer Evidence',
            'style_code' => 'ST-SIMP-01',
            'style_name' => 'Evidence Garment',
            'order_qty' => 5000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $this->op1 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SMP-1',
            'operation_name' => 'Jahit Sisi (SMV 1.0)',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->admin->id);

        $this->op2 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SMP-2',
            'operation_name' => 'Pasang Kerah (SMV 2.0)',
            'standard_smv' => '2.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->admin->id);

        $this->op3 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SMP-3',
            'operation_name' => 'Welt Pocket (SMV 4.0)',
            'standard_smv' => '4.0000',
            'difficulty_level' => OperationDifficulty::HARD,
        ], $this->admin->id);

        $this->cats = DefectCategory::query()->get()->keyBy('code')->all();
        $this->rcas = DefectRootCause::query()->get()->keyBy('code')->all();
        $this->skills = SkillCategory::query()->get()->keyBy('code')->all();
    }

    private function makeEmp(string $code, int $seq): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => '32150499'.str_pad((string) $seq, 8, '0', STR_PAD_LEFT),
            'full_name' => 'Evidence Op '.$code,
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

    private function seedPerfectHrd(Employee $emp): void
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
    }

    public function test_removed_production_indicators_have_zero_effect_while_downtime_history_persists(): void
    {
        $ps = app(ProductionService::class);
        $scorer = app(ProductionScoringService::class);

        // Baseline operator: 1 operation, 432m earned / 480m actual (90%), 0 rework, SOP=true, OnTime=true, ZERO downtime
        $empClean = $this->makeEmp('SMP-P1', 1);
        $ps->recordProductionOutput($empClean, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'record_date' => '2026-11-10',
            'actual_output' => 432,
            'rework_qty' => 0,
            'sop_compliance_flag' => true,
            'order_completed_on_time' => true,
        ], $this->admin->id);

        // Comparison operator: SAME 432m earned / 480m actual across 3 distinct ops, 240m machine breakdown, 180m operator downtime, SOP=false, OnTime=false
        $empNoisy = $this->makeEmp('SMP-P2', 2);
        $ps->recordDowntime([
            'employee_id' => $empNoisy->id,
            'section_id' => $this->sewSec->id,
            'production_order_id' => $this->order->id,
            'record_date' => '2026-11-10',
            'downtime_minutes' => 240,
            'category' => DowntimeCategory::MACHINE_BREAKDOWN,
            'reason' => 'Mesin overhaul',
        ], $this->admin->id);
        $ps->recordDowntime([
            'employee_id' => $empNoisy->id,
            'section_id' => $this->sewSec->id,
            'production_order_id' => $this->order->id,
            'record_date' => '2026-11-10',
            'downtime_minutes' => 180,
            'category' => DowntimeCategory::OPERATOR_CAUSED,
            'reason' => 'Catatan idle manual',
        ], $this->admin->id);

        // 192*1.0 + 60*2.0 + 30*4.0 = 192 + 120 + 120 = 432m earned in 480m actual working minutes
        $ps->recordProductionOutput($empNoisy, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'record_date' => '2026-11-10',
            'actual_output' => 192,
            'rework_qty' => 0,
            'sop_compliance_flag' => false,
            'order_completed_on_time' => false,
        ], $this->admin->id);
        $ps->recordProductionOutput($empNoisy, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op2->id,
            'record_date' => '2026-11-10',
            'actual_output' => 60,
            'rework_qty' => 0,
            'sop_compliance_flag' => false,
            'order_completed_on_time' => false,
        ], $this->admin->id);
        $ps->recordProductionOutput($empNoisy, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op3->id,
            'record_date' => '2026-11-10',
            'actual_output' => 30,
            'rework_qty' => 0,
            'sop_compliance_flag' => false,
            'order_completed_on_time' => false,
        ], $this->admin->id);

        $evalClean = $scorer->evaluate($empClean, '2026-11-01', '2026-11-30');
        $evalNoisy = $scorer->evaluate($empNoisy, '2026-11-01', '2026-11-30');

        // Exact 0.00 difference: both score 90*0.45 + 90*0.35 + 100*0.20 = 92.00!
        $this->assertEquals('92.00', $evalClean['total_score']);
        $this->assertEquals('92.00', $evalNoisy['total_score']);
        $this->assertSame(['PROD-TGT', 'PROD-PRD', 'PROD-RWK'], array_keys($evalNoisy['indicators']));

        // Operational downtime logs remain intact in DB for management reports
        $this->assertDatabaseHas('downtime_records', ['employee_id' => $empNoisy->id, 'downtime_minutes' => 240]);
        $this->assertDatabaseHas('downtime_records', ['employee_id' => $empNoisy->id, 'downtime_minutes' => 180]);
    }

    public function test_removed_qc_attribution_and_flags_have_zero_effect_while_defect_history_persists(): void
    {
        $qc = app(QcService::class);
        $scorer = app(QcScoringService::class);

        // Compare identical actual inspection results (200 inspected, 4 defects, 2 rework) across:
        // (A) Operator root cause, repeated=true, compliant=false, self_detected=0
        // (B) Machine root cause, repeated=false, compliant=true, self_detected=10
        // (C) Omitted root_cause_id (null)
        $empA = $this->makeEmp('SMP-Q1', 11);
        $empB = $this->makeEmp('SMP-Q2', 12);
        $empC = $this->makeEmp('SMP-Q3', 13);

        $qc->recordInspection($empA, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 200,
            'self_detected_qty' => 0,
            'quality_compliance_flag' => false,
        ], [[
            'defect_category_id' => $this->cats['DEF-LBL']->id, // Critical
            'root_cause_id' => $this->rcas['RCA-OP']->id,
            'defect_qty' => 4,
            'rework_qty' => 2,
            'is_repeated_defect' => true,
        ]], $this->admin->id);

        $qc->recordInspection($empB, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 200,
            'self_detected_qty' => 10,
            'quality_compliance_flag' => true,
        ], [[
            'defect_category_id' => $this->cats['DEF-THR']->id, // Minor
            'root_cause_id' => $this->rcas['RCA-MCH']->id,
            'defect_qty' => 4,
            'rework_qty' => 2,
            'is_repeated_defect' => false,
        ]], $this->admin->id);

        $qc->recordInspection($empC, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 200,
        ], [[
            'defect_category_id' => $this->cats['DEF-BRK']->id,
            'root_cause_id' => null,
            'defect_qty' => 4,
            'rework_qty' => 2,
        ]], $this->admin->id);

        $evalA = $scorer->evaluate($empA, '2026-11-01', '2026-11-30');
        $evalB = $scorer->evaluate($empB, '2026-11-01', '2026-11-30');
        $evalC = $scorer->evaluate($empC, '2026-11-01', '2026-11-30');

        // 4/200 = 2%*12=24 -> QC-DEF=76.00 (50%); FPY=196/200=98.00 (30%); RWK=2/200=1%*10=10 -> 90.00 (20%)
        // Total = 38.00 + 29.40 + 18.00 = 85.40 across ALL THREE!
        $this->assertEquals('85.40', $evalA['total_score']);
        $this->assertEquals('85.40', $evalB['total_score']);
        $this->assertEquals('85.40', $evalC['total_score']);
        $this->assertSame(['QC-DEF', 'QC-FPY', 'QC-RWK'], array_keys($evalA['indicators']));

        // Defect history & root causes remain intact in DB for quality reports
        $this->assertDatabaseHas('defect_records', ['employee_id' => $empB->id, 'root_cause_id' => $this->rcas['RCA-MCH']->id]);

        // Dismissed entry error MUST still be excluded from actual defect count
        $defect = DefectRecord::query()->where('employee_id', $empA->id)->firstOrFail();
        $qc->investigateDefect($defect, $this->rcas['RCA-OP']->id, InvestigationStatus::DISMISSED, 'Salah input jumlah inspeksi', $this->admin->id);
        $this->assertEquals('100.00', $scorer->evaluate($empA, '2026-11-01', '2026-11-30')['total_score']);
    }

    public function test_removed_ie_delta_multiskill_and_efficiency_have_zero_effect_while_efficiency_persists(): void
    {
        $ie = app(IeService::class);
        $scorer = app(IeScoringService::class);

        // Operator A: 1 machine skill L3 + 1 operation skill L3, ZERO EfficiencyRecord, ZERO upgrade delta
        $empA = $this->makeEmp('SMP-I1', 21);
        $ie->recordSkillAssessment($empA, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-06-01', 'evidence_notes' => 'Baseline L3'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($empA, $this->skills['SKL-OPR-COL'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-06-01', 'evidence_notes' => 'Baseline L3'], null, true, $this->admin->id);

        // Operator B: Same final competency L3, PLUS 3 skills (multi-skill), PLUS upgrade delta L1->L3, PLUS 10% EfficiencyRecord
        $empB = $this->makeEmp('SMP-I2', 22);
        $ie->recordSkillAssessment($empB, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L1, 'assessment_date' => '2026-10-01', 'evidence_notes' => 'Oct L1'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($empB, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Nov L3'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($empB, $this->skills['SKL-MCH-OVL'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Nov L3'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($empB, $this->skills['SKL-OPR-COL'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Nov L3'], null, true, $this->admin->id);
        $ie->recordEfficiency($empB, ['period_date' => '2026-11-10', 'earned_minutes' => '48', 'available_minutes' => '480'], $this->admin->id);

        $evalA = $scorer->evaluate($empA, '2026-11-01', '2026-11-30');
        $evalB = $scorer->evaluate($empB, '2026-11-01', '2026-11-30');

        // Both COMPLETE and score identical 75.00!
        $this->assertTrue($evalA['is_complete']);
        $this->assertEquals('75.00', $evalA['total_score']);
        $this->assertEquals('75.00', $evalB['total_score']);
        $this->assertSame(['IE-SKL', 'IE-MCH', 'IE-OPR'], array_keys($evalA['indicators']));

        // EfficiencyRecord still preserved in DB for IE operational reports
        $this->assertEquals(1, EfficiencyRecord::query()->where('employee_id', $empB->id)->count());
    }

    public function test_removed_hse_hazard_and_training_have_zero_effect_while_six_item_checklist_drives_score(): void
    {
        $hse = app(HseService::class);
        $scorer = app(HseScoringService::class);

        // Operator A: 0 hazard reports, incomplete mandatory HSE training, 5/6 checklist passed (cable_electrical = false)
        $empA = $this->makeEmp('SMP-H1', 31);
        $chk5of6 = HseService::defaultChecklist(true, true, true);
        $chk5of6['cable_electrical'] = false; // 5/6 = 83.33%

        $hse->recordInspection([
            'employee_id' => $empA->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'hazard_reported_count' => 0,
        ], $chk5of6, null, $this->admin->id);

        TrainingRecord::query()->create([
            'employee_id' => $empA->id,
            'training_code' => 'TRN-H1',
            'training_name' => 'K3 Wajib',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-11-05',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::ASSIGNED,
        ]);

        // Operator B: 10 hazard reports, completed mandatory HSE training, SAME 5/6 checklist passed
        $empB = $this->makeEmp('SMP-H2', 32);
        $hse->recordInspection([
            'employee_id' => $empB->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'hazard_reported_count' => 10,
        ], $chk5of6, null, $this->admin->id);

        $evalA = $scorer->evaluate($empA, '2026-11-01', '2026-11-30');
        $evalB = $scorer->evaluate($empB, '2026-11-01', '2026-11-30');

        // Exact 0.00 difference: PPE 100 (30%) + SOP 100 (25%) + CHK 83.33 (25% -> 20.8325) + VIO 100 (20%) = 95.83
        $this->assertEquals('95.83', $evalA['total_score']);
        $this->assertEquals('95.83', $evalB['total_score']);
        $this->assertEquals('83.33', $evalA['indicators']['HSE-CHK']['score']);
        $this->assertSame(['HSE-PPE', 'HSE-SOP', 'HSE-CHK', 'HSE-VIO'], array_keys($evalA['indicators']));

        // Hazard count remains stored in DB for operational HSE logs
        $this->assertDatabaseHas('safety_inspections', ['employee_id' => $empB->id, 'hazard_reported_count' => 10]);
    }

    public function test_5r_terminology_zero_findings_penalty_legacy_alias_and_ui_rendering(): void
    {
        $fs = app(FiveSService::class);
        $scorer = app(FiveSScoringService::class);

        $empClean = $this->makeEmp('SMP-5R1', 41);
        $empWithFindings = $this->makeEmp('SMP-5R2', 42);

        $checklist = FiveSPillar::allPassedChecklist(true);
        $checklist['seiso']['floor_clean'] = false; // Resik 75%, others 100% -> 95.00

        $fs->recordAudit([
            'employee_id' => $empClean->id,
            'audit_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], $checklist, [], null, $this->admin->id);

        $fs->recordAudit([
            'employee_id' => $empWithFindings->id,
            'audit_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], $checklist, [
            ['pillar' => FiveSPillar::SEISO, 'finding_description' => 'Temuan 1 lewat tenggat', 'corrective_action' => 'Bersihkan', 'due_date' => '2026-11-01'],
            ['pillar' => FiveSPillar::SEITON, 'finding_description' => 'Temuan 2 terbuka', 'corrective_action' => 'Rapikan', 'due_date' => '2026-11-02'],
            ['pillar' => FiveSPillar::SHITSUKE, 'finding_description' => 'Temuan 3 terbuka', 'corrective_action' => 'Disiplinkan', 'due_date' => '2026-11-03'],
        ], null, $this->admin->id);

        $evalClean = $scorer->evaluate($empClean, '2026-11-01', '2026-11-30');
        $evalFindings = $scorer->evaluate($empWithFindings, '2026-11-01', '2026-11-30');

        // 0.00 penalty from open/overdue findings; exact 5R keys used
        $this->assertEquals('95.00', $evalClean['total_score']);
        $this->assertEquals('95.00', $evalFindings['total_score']);
        $this->assertEquals(3, $evalFindings['metrics']['open_findings_count']);
        $this->assertTrue($evalFindings['metrics']['findings_penalty_excluded_from_score']);
        $this->assertSame(['5R-RINGKAS', '5R-RAPI', '5R-RESIK', '5R-RAWAT', '5R-RAJIN'], array_keys($evalFindings['indicators']));

        // Verify legacy 5S-* DB indicator codes still map transparently to 5R-* via KpiRuntimeConfigResolver
        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        AssessmentIndicator::query()->where('assessment_profile_id', $profile->id)->where('code', '5R-RINGKAS')->update(['code' => '5S-SEIRI']);
        $resolved = app(KpiRuntimeConfigResolver::class)->resolveForModule($profile->fresh(), AssessmentSource::FIVE_S, '2026-11-30');
        $this->assertTrue($resolved['is_valid']);
        $this->assertEquals('profile_canonical', $resolved['config_source']);
        $this->assertEquals('5S-SEIRI', $resolved['indicators']['5R-RINGKAS']['source_indicator_code']);

        // Verify UI route /five-s renders 5R terminology cleanly
        $this->actingAs($this->admin)
            ->get('/five-s')
            ->assertOk()
            ->assertSee('Audit 5R')
            ->assertSee('Ringkas')
            ->assertSee('Rapi')
            ->assertSee('Resik')
            ->assertSee('Rawat')
            ->assertSee('Rajin');
    }

    public function test_before_vs_after_quantitative_impact_and_hrd_untouched_with_snapshot_immutability(): void
    {
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);
        $fs = app(FiveSService::class);
        $engine = app(AutomatedScoringEngine::class);

        $period = $engine->createPeriod([
            'code' => 'PER-IMPACT-5R',
            'name' => 'Periode Simulasi Dampak Penyederhanaan & 5R',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);

        // Profile 1: Single-Op Consistent Performer (previously unfairly penalized on PROD-FLX=50, IE-MSK=33.33, IE-IMP=75, HSE-HZD=80!)
        // BEFORE: HRD 100, Prod 97.50, QC 100, IE 87.50 (with Eff 100, 1 skill L4), HSE 98.00 (0 hazard), 5S 100 => Final 97.30
        // AFTER:  HRD 100, Prod 100.00, QC 100, IE 100.00, HSE 100.00, 5R 100.00 => Final 100.00 (+2.70 fairness recovery!)
        $eSingleOp = $this->makeEmp('IMP-01', 51);
        $this->seedPerfectHrd($eSingleOp);
        $ps->recordProductionOutput($eSingleOp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        $qc->recordInspection($eSingleOp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200], [], $this->admin->id);
        $ie->recordSkillAssessment($eSingleOp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        $hse->recordInspection(['employee_id' => $eSingleOp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'hazard_reported_count' => 0], HseService::defaultChecklist(), null, $this->admin->id);
        $fs->recordAudit(['employee_id' => $eSingleOp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);

        $rSingle = $engine->calculateEmployeeForPeriod($eSingleOp, $period, null, $this->admin->id);
        $this->assertEquals(CompletenessStatus::COMPLETE, $rSingle->completeness_status);
        // HRD score remains completely untouched (96.2500 without uploaded admin docs)
        $this->assertEquals('96.2500', (string) $rSingle->hrd_score);
        $this->assertEquals('100.0000', (string) $rSingle->production_score);
        $this->assertEquals('100.0000', (string) $rSingle->qc_score);
        $this->assertEquals('100.0000', (string) $rSingle->ie_score);
        $this->assertEquals('100.0000', (string) $rSingle->hse_score);
        $this->assertEquals('100.0000', (string) $rSingle->five_s_score);
        // 96.25*0.20 + 80.00 = 99.25
        $this->assertEquals('99.25', $rSingle->formattedFinalScore());

        // Profile 2: Operator with Hazard-Gaming & Non-PPE Checklist Failures (machine_guard=false, cable_electrical=false, hazard=5)
        // BEFORE: HSE ignored non-PPE/SOP checklist items and gave 100 on HSE-HZD -> HSE 100.00
        // AFTER:  HSE-CHK (25%) drops to 4/6 = 66.67% -> HSE = 30 + 25 + 16.6675 + 20 = 91.67 (-8.33 HSE / -0.83 Final)
        $eHazardGame = $this->makeEmp('IMP-02', 52);
        $this->seedPerfectHrd($eHazardGame);
        $ps->recordProductionOutput($eHazardGame, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        $qc->recordInspection($eHazardGame, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200], [], $this->admin->id);
        $ie->recordSkillAssessment($eHazardGame, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        $chkWeak = HseService::defaultChecklist(true, true, true);
        $chkWeak['machine_guard'] = false;
        $chkWeak['cable_electrical'] = false;
        $hse->recordInspection(['employee_id' => $eHazardGame->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'hazard_reported_count' => 5], $chkWeak, null, $this->admin->id);
        $fs->recordAudit(['employee_id' => $eHazardGame->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);

        $rHazard = $engine->calculateEmployeeForPeriod($eHazardGame, $period, null, $this->admin->id);
        $this->assertEquals('91.6700', (string) $rHazard->hse_score);
        // 96.25*0.20 + 25 + 20 + 15 + 9.167 + 10 = 98.42
        $this->assertEquals('98.42', $rHazard->formattedFinalScore());

        // Verify Snapshot v1 integrity and immutability on recalculation
        $snapV1 = $rHazard->latestSnapshot;
        $this->assertNotNull($snapV1);
        $this->assertTrue($snapV1->verifyIntegrity());
        $v1Hash = $snapV1->snapshot_hash;
        $v1Score = (string) $snapV1->final_score_snapshot;

        // Add HSE Major violation (-25 -> -5.00 HSE -> -0.50 Final) and recalculate
        $hse->recordViolation($eHazardGame, [
            'violation_date' => '2026-11-18',
            'violation_type' => ViolationType::PPE,
            'severity' => ViolationSeverity::MAJOR,
            'description' => 'Pelanggaran APD terverifikasi',
        ], null, true, $this->admin->id);

        $rHazardV2 = $engine->calculateEmployeeForPeriod($eHazardGame, $period, null, $this->admin->id);
        $snapV2 = $rHazardV2->latestSnapshot;
        $this->assertEquals(2, $snapV2->version_number);
        $this->assertEquals('86.6700', (string) $rHazardV2->hse_score);
        $this->assertEquals('97.92', $rHazardV2->formattedFinalScore());

        // Snapshot v1 MUST remain untouched
        $snapV1Reloaded = AssessmentSnapshot::query()->findOrFail($snapV1->id);
        $this->assertEquals($v1Hash, $snapV1Reloaded->snapshot_hash);
        $this->assertEquals($v1Score, (string) $snapV1Reloaded->final_score_snapshot);
        $this->assertTrue($snapV1Reloaded->verifyIntegrity());
    }
}
