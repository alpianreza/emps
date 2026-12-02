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
use App\Modules\Ie\Enums\VerificationStatus;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Ie\Services\IeService;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\PermanentEmployment\Services\EmployeeRankingService;
use App\Modules\PermanentEmployment\Services\PermanentRecommendationService;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Models\DefectCategory;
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
 * Independent Mathematical Audit & Regression Suite for Production, QC, IE, HSE, 5S,
 * Final Score Aggregation (20/25/20/15/10/10), Ranking Isolation, and Snapshot Immutability.
 */
class ScoringAccuracyAndFairnessAuditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Department $admDept;

    private Section $sewSec;

    private Position $sewPos;

    private Position $admPos;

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

        $this->admin = User::factory()->create(['email' => 'audit.reg@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->admDept = Department::query()->where('code', 'ADM')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->admPos = Position::query()->where('department_id', $this->admDept->id)->first()
            ?? Position::query()->create([
                'department_id' => $this->admDept->id,
                'code' => 'POS-ADM-REG',
                'name' => 'Staff Admin',
                'job_family' => 'administration',
                'is_active' => true,
            ]);
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $ps = app(ProductionService::class);
        $this->order = $ps->saveOrder(null, [
            'order_number' => 'PO-REG-01',
            'buyer_name' => 'Audit Buyer',
            'style_code' => 'STY-REG-01',
            'style_name' => 'Audit Jacket',
            'order_qty' => 5000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $this->op1 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-REG-1',
            'operation_name' => 'Op 1 (1.0 SMV)',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->admin->id);

        $this->op2 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-REG-2',
            'operation_name' => 'Op 2 (2.0 SMV)',
            'standard_smv' => '2.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->admin->id);

        $this->op3 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-REG-3',
            'operation_name' => 'Op 3 (4.0 SMV)',
            'standard_smv' => '4.0000',
            'difficulty_level' => OperationDifficulty::CRITICAL,
        ], $this->admin->id);

        $this->cats = DefectCategory::query()->get()->keyBy('code')->all();
        $this->rcas = DefectRootCause::query()->get()->keyBy('code')->all();
        $this->skills = SkillCategory::query()->get()->keyBy('code')->all();
    }

    private function makeEmp(string $code, string $name, ?int $sectionId = null, ?int $deptId = null, ?int $posId = null): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => '3202'.str_pad((string) preg_replace('/\D/', '', $code), 12, '0', STR_PAD_LEFT),
            'full_name' => $name,
            'gender' => 'P',
            'join_date' => '2023-01-01',
            'department_id' => $deptId ?? $this->prodDept->id,
            'section_id' => $sectionId,
            'position_id' => $posId ?? $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => strtolower($code).'@audit.test',
        ], null, $this->admin->id);
    }

    private function seedHrdAttendance(Employee $emp, string $date = '2026-11-10'): void
    {
        AttendanceSchedule::query()->create([
            'employee_id' => $emp->id,
            'work_date' => $date,
            'shift_code' => 'SHIFT-1',
            'scheduled_start' => '07:30:00',
            'scheduled_end' => '16:30:00',
            'scheduled_minutes' => 480,
            'is_working_day' => true,
            'source' => 'manual',
        ]);
        AttendanceRecord::query()->create([
            'employee_id' => $emp->id,
            'attendance_date' => $date,
            'clock_in' => '07:25:00',
            'clock_out' => '16:35:00',
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'actual_work_minutes' => 480,
            'status' => AttendanceStatus::PRESENT,
        ]);
    }

    /**
     * Independent pure-math Final Score calculator (does NOT call AutomatedScoringEngine).
     * Standard production weights: HRD 20%, Production 25%, QC 20%, IE 15%, HSE 10%, 5S 10%.
     */
    private function independentFinalScore(float $hrd, float $prod, float $qc, float $ie, float $hse, float $fiveS): string
    {
        $total = $hrd * 0.20 + $prod * 0.25 + $qc * 0.20 + $ie * 0.15 + $hse * 0.10 + $fiveS * 0.10;

        return number_format(round(max(0.0, min(100.0, $total)), 2, PHP_ROUND_HALF_UP), 2, '.', '');
    }

    public function test_extreme_all_100_all_0_single_0_clamping_empty_and_partial_match_independent_math(): void
    {
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);
        $fs = app(FiveSService::class);
        $engine = app(AutomatedScoringEngine::class);
        $ranking = app(EmployeeRankingService::class);

        $period = $engine->createPeriod([
            'code' => 'PER-AUDIT-EXT',
            'name' => 'Audit Extreme Nov 2026',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);

        // S1: All 5 operational modules = 100.00
        $e1 = $this->makeEmp('REG001', 'S1 All 100', $this->sewSec->id);
        $this->seedHrdAttendance($e1);
        $ps->recordProductionOutput($e1, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        $ps->recordProductionOutput($e1, ['production_order_id' => $this->order->id, 'operation_id' => $this->op2->id, 'record_date' => '2026-11-11', 'actual_output' => 240], $this->admin->id);
        $qc->recordInspection($e1, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200, 'self_detected_qty' => 2], [], $this->admin->id);
        foreach (['SKL-MCH-SNLS', 'SKL-MCH-OVL', 'SKL-OPR-COL'] as $sk) {
            $ie->recordSkillAssessment($e1, $this->skills[$sk], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        }
        $ie->recordEfficiency($e1, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
        $hse->recordInspection(['employee_id' => $e1->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'hazard_reported_count' => 2], HseService::defaultChecklist(), null, $this->admin->id);
        $fs->recordAudit(['employee_id' => $e1->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);
        $r1 = $engine->calculateEmployeeForPeriod($e1, $period, null, $this->admin->id);

        $this->assertEquals('100.0000', (string) $r1->production_score);
        $this->assertEquals('100.0000', (string) $r1->qc_score);
        $this->assertEquals('100.0000', (string) $r1->ie_score);
        $this->assertEquals('100.0000', (string) $r1->hse_score);
        $this->assertEquals('100.0000', (string) $r1->five_s_score);
        $this->assertEquals(
            $this->independentFinalScore((float) $r1->hrd_score, 100.0, 100.0, 100.0, 100.0, 100.0),
            $r1->formattedFinalScore()
        );

        // S2: All 5 operational modules = 0.00 (including regression: actual_output=0 must yield 0.00 on PROD-RWK & PROD-FLX!)
        $e2 = $this->makeEmp('REG002', 'S2 All 0', $this->sewSec->id);
        $this->seedHrdAttendance($e2);
        $ps->recordDowntime(['employee_id' => $e2->id, 'section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 480, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Full idle'], $this->admin->id);
        $ps->recordProductionOutput($e2, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 0, 'rework_qty' => 0, 'sop_compliance_flag' => false, 'order_completed_on_time' => false], $this->admin->id);
        $qc->recordInspection($e2, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100, 'self_detected_qty' => 0, 'quality_compliance_flag' => false], [
            ['defect_category_id' => $this->cats['DEF-LBL']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 20, 'rework_qty' => 20, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-SKP']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-PCK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-UNV']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-OIL']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 20, 'rework_qty' => 20, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-THR']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 20, 'rework_qty' => 20, 'is_repeated_defect' => true],
        ], $this->admin->id);
        $ie->recordSkillAssessment($e2, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-10-01', 'evidence_notes' => 'Prior L3'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($e2, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L0, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Downgrade L0'], null, true, $this->admin->id);
        $ie->recordEfficiency($e2, ['period_date' => '2026-11-10', 'earned_minutes' => '0', 'available_minutes' => '480'], $this->admin->id);
        $hse->recordInspection(['employee_id' => $e2->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'ppe_compliant' => false, 'safety_sop_compliant' => false, 'hazard_reported_count' => 0], HseService::defaultChecklist(false, false, false), null, $this->admin->id);
        TrainingRecord::query()->create(['employee_id' => $e2->id, 'training_code' => 'TRN-0', 'training_name' => 'HSE 0', 'category' => TrainingCategory::HSE, 'scheduled_date' => '2026-11-05', 'is_mandatory' => true, 'completion_status' => TrainingCompletionStatus::ASSIGNED]);
        for ($i = 0; $i < 4; $i++) {
            $hse->recordViolation($e2, ['violation_date' => '2026-11-10', 'violation_type' => ViolationType::HAZARD_UNREPORTED, 'severity' => ViolationSeverity::CRITICAL, 'description' => 'Critical unreported #'.$i], null, true, $this->admin->id);
        }
        $zero5s = [];
        foreach (FiveSPillar::cases() as $p) {
            foreach (array_keys($p->checklistItems()) as $k) {
                $zero5s[$p->value][$k] = false;
            }
        }
        $fs->recordAudit(['employee_id' => $e2->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], $zero5s, [], null, $this->admin->id);
        $r2 = $engine->calculateEmployeeForPeriod($e2, $period, null, $this->admin->id);

        $this->assertEquals('0.0000', (string) $r2->production_score);
        $this->assertEquals('0.0000', (string) $r2->qc_score);
        $this->assertEquals('0.0000', (string) $r2->ie_score);
        $this->assertEquals('0.0000', (string) $r2->hse_score);
        $this->assertEquals('0.0000', (string) $r2->five_s_score);
        $this->assertEquals(
            $this->independentFinalScore((float) $r2->hrd_score, 0.0, 0.0, 0.0, 0.0, 0.0),
            $r2->formattedFinalScore()
        );

        // S3: Single degraded indicator per module under simplified evidence-based formulas
        $e3 = $this->makeEmp('REG003', 'S3 Single Zero', $this->sewSec->id);
        $this->seedHrdAttendance($e3);
        // Prod: 480m earned / 480m actual (TGT=100, PRD=100), rework 60/480 = 12.5% * 8 = 100 -> RWK=0 => 80.00
        $ps->recordProductionOutput($e3, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480, 'rework_qty' => 60], $this->admin->id);
        // QC: 20 actual defects / 200 inspected = 10% * 12 = 120 -> QC-DEF=0, QC-FPY=90.00, QC-RWK=100.00 => 47.00
        $qc->recordInspection($e3, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200, 'defect_qty' => 20], [], $this->admin->id);
        // IE: 1 Machine skill L4 (100) + 1 Operation skill L0 (0) => IE-SKL=50 (40%), IE-MCH=100 (30%), IE-OPR=0 (30%) => 50.00
        $ie->recordSkillAssessment($e3, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($e3, $this->skills['SKL-OPR-COL'], ['new_level' => SkillLevel::L0, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L0'], null, true, $this->admin->id);
        // HSE: All checks 100, HSE-VIO=0 (2 critical violations) => 80.00
        $hse->recordInspection(['employee_id' => $e3->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        $hse->recordViolation($e3, ['violation_date' => '2026-11-10', 'violation_type' => ViolationType::PPE, 'severity' => ViolationSeverity::CRITICAL, 'description' => 'C1'], null, true, $this->admin->id);
        $hse->recordViolation($e3, ['violation_date' => '2026-11-11', 'violation_type' => ViolationType::PPE, 'severity' => ViolationSeverity::CRITICAL, 'description' => 'C2'], null, true, $this->admin->id);
        // 5R: Ringkas=0, others=100 => 80.00
        $seiriZero = FiveSPillar::allPassedChecklist();
        $seiriZero['seiri'] = ['no_unused_items' => false, 'reject_bin_clear' => false, 'tools_essential_only' => false, 'aisle_clear' => false];
        $fs->recordAudit(['employee_id' => $e3->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], $seiriZero, [], null, $this->admin->id);
        $r3 = $engine->calculateEmployeeForPeriod($e3, $period, null, $this->admin->id);

        $this->assertEquals('80.0000', (string) $r3->production_score);
        $this->assertEquals('47.0000', (string) $r3->qc_score);
        $this->assertEquals('50.0000', (string) $r3->ie_score);
        $this->assertEquals('80.0000', (string) $r3->hse_score);
        $this->assertEquals('80.0000', (string) $r3->five_s_score);
        $this->assertEquals(
            $this->independentFinalScore((float) $r3->hrd_score, 80.0, 47.0, 50.0, 80.0, 80.0),
            $r3->formattedFinalScore()
        );

        // S4 & S5: Empty & Partial data MUST be PENDING (NULL) and NEVER enter ranking!
        $e4 = $this->makeEmp('REG004', 'S4 Empty', $this->sewSec->id);
        $e5 = $this->makeEmp('REG005', 'S5 Partial', $this->sewSec->id);
        $this->seedHrdAttendance($e5);
        $r4 = $engine->calculateEmployeeForPeriod($e4, $period, null, $this->admin->id);
        $r5 = $engine->calculateEmployeeForPeriod($e5, $period, null, $this->admin->id);

        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $r4->completeness_status);
        $this->assertNull($r4->final_score);
        $this->assertCount(6, $r4->missing_sources);
        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $r5->completeness_status);
        $this->assertNull($r5->final_score);
        $this->assertCount(5, $r5->missing_sources);

        $rankData = $ranking->rankPeers($period, ['basis' => 'period']);
        $this->assertEquals(3, $rankData['peer_count']);
        $this->assertEquals(2, $rankData['pending_count']);
        $rankedCodes = array_map(static fn ($x) => $x['employee']->employee_code, $rankData['ranked']);
        $this->assertEquals(['REG001', 'REG003', 'REG002'], $rankedCodes);
    }

    public function test_regression_zero_output_with_rework_unclassified_qc_defect_and_null_section_downtime_leak(): void
    {
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $prodScorer = app(ProductionScoringService::class);

        // 1. Zero output with rework=10 MUST score 0.00 on PROD-RWK and 0.00 total (never 100!)
        $eZero = $this->makeEmp('REG007', 'Zero Output Rework', $this->sewSec->id);
        $ps->recordProductionOutput($eZero, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'record_date' => '2026-11-10',
            'actual_output' => 0,
            'rework_qty' => 10,
            'sop_compliance_flag' => false,
            'order_completed_on_time' => false,
        ], $this->admin->id);
        $evalZero = $prodScorer->evaluate($eZero, '2026-11-01', '2026-11-30');
        $this->assertEquals('0.00', $evalZero['indicators']['PROD-RWK']['score']);
        $this->assertEquals('0.00', $evalZero['total_score']);
        $this->assertEquals('100.00', $evalZero['metrics']['rework_rate_pct']);

        // 2. Direct QC defect_qty > 0 without speculative root cause IS scored directly on actual count (never phantom 100!)
        $qc->recordInspection($eZero, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 100,
            'defect_qty' => 10,
        ], [], $this->admin->id);
        $evalQcDirect = app(QcScoringService::class)->evaluate($eZero, '2026-11-01', '2026-11-30');
        $this->assertEquals(10, $evalQcDirect['metrics']['actual_defect_qty']);
        $this->assertEquals('0.00', $evalQcDirect['indicators']['QC-DEF']['score']);
        $this->assertEquals('90.00', $evalQcDirect['indicators']['QC-FPY']['score']);

        // 3. Employee with section_id = NULL (all Masterlist employees!) MUST NOT be affected by unrelated downtime
        $eNullSec = $this->makeEmp('REG010', 'Null Section Masterlist', null);
        $ps->recordDowntime([
            'employee_id' => null,
            'section_id' => null,
            'record_date' => '2026-11-15',
            'downtime_minutes' => 240,
            'category' => DowntimeCategory::OPERATOR_CAUSED,
            'reason' => 'Unassigned general downtime',
        ], $this->admin->id);
        $ps->recordProductionOutput($eNullSec, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'record_date' => '2026-11-15',
            'actual_output' => 480,
        ], $this->admin->id);

        $evalNullSec = $prodScorer->evaluate($eNullSec, '2026-11-01', '2026-11-30');
        $this->assertTrue($evalNullSec['metrics']['downtime_excluded_from_score']);
        $this->assertEquals('100.00', $evalNullSec['indicators']['PROD-TGT']['score']);
        $this->assertEquals('100.00', $evalNullSec['total_score']);
    }

    public function test_regression_same_day_multi_operation_overtime_section_downtime_and_ie_sync_exact_match(): void
    {
        $ps = app(ProductionService::class);
        $ie = app(IeService::class);

        $emp = $this->makeEmp('REG009', 'SameDay MultiOp OT', $this->sewSec->id);

        // 480m regular + 120m overtime = 600m actual working minutes (downtime is operational log only, NOT subtracted!)
        $ps->recordWorkingHour($emp, [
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
            'category' => DowntimeCategory::POWER_OUTAGE,
            'reason' => 'Listrik padam 1 jam',
        ], $this->admin->id);

        // Same day 2 operations: 300*1.0 (300m) + 120*2.0 (240m) = 540 earned SMV / 600 actual minutes = 90.00% TGT & PRD!
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 300], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op2->id, 'record_date' => '2026-11-10', 'actual_output' => 120], $this->admin->id);

        $prodEval = app(ProductionScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals(600, $prodEval['metrics']['available_working_minutes']);
        $this->assertEquals('540.00', $prodEval['metrics']['earned_standard_minutes']);
        $this->assertEquals('600.00', $prodEval['metrics']['target_standard_minutes']);
        $this->assertEquals('90.00', $prodEval['indicators']['PROD-TGT']['score']);
        $this->assertEquals('90.00', $prodEval['indicators']['PROD-PRD']['score']);
        $this->assertEquals('92.00', $prodEval['total_score']);

        // Sync IE operational efficiency from Production -> MUST match Production actual working minutes (600) and 90.00%!
        $ie->syncEfficiencyFromProduction('2026-11-01', '2026-11-30', $this->admin->id);
        $eff = EfficiencyRecord::query()->where('employee_id', $emp->id)->firstOrFail();
        $this->assertEquals('600.0000', (string) $eff->available_minutes);
        $this->assertEquals('540.0000', (string) $eff->earned_minutes);
        $this->assertEquals('90.0000', (string) $eff->efficiency_pct);

        // IE scoring relies purely on verified competency (L4 = 100.00), NOT operational efficiency
        $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        $ieEval = app(IeScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('100.00', $ieEval['total_score']);
    }

    public function test_regression_high_precision_rounding_1_over_300_ie_net_delta_and_hse_point_in_time_training(): void
    {
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);

        $emp = $this->makeEmp('REG011', 'Precision & PIT', $this->sewSec->id);

        // 1. 1/300 non-terminating rate: exact PROD-RWK = 97.33, QC-DEF = 96.00, QC-RWK = 96.67
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 300, 'rework_qty' => 1], $this->admin->id);
        $prodEval = app(ProductionScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('97.33', $prodEval['indicators']['PROD-RWK']['score']);

        $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 300], [
            ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 1, 'rework_qty' => 1],
        ], $this->admin->id);
        $qcEval = app(QcScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('96.00', $qcEval['indicators']['QC-DEF']['score']);
        $this->assertEquals('96.67', $qcEval['indicators']['QC-RWK']['score']);

        // 2. IE multiple verified upgrades on same skill resolve strictly to latest verified level at period end (L3 = 75.00), no delta bonus
        $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L1, 'assessment_date' => '2026-10-01', 'evidence_notes' => 'Oct baseline L1'], null, true, $this->admin->id);
        $p1 = $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L2, 'assessment_date' => '2026-11-05', 'evidence_notes' => 'Pending L2'], null, false, $this->admin->id);
        $p2 = $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-20', 'evidence_notes' => 'Pending L3'], null, false, $this->admin->id);
        $ie->verifySkillAssessment($p1, VerificationStatus::VERIFIED, 'Approved L2', $this->admin->id);
        $ie->verifySkillAssessment($p2, VerificationStatus::VERIFIED, 'Approved L3', $this->admin->id);
        $ieEval = app(IeScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('75.00', $ieEval['indicators']['IE-SKL']['score']);
        $this->assertEquals('75.00', $ieEval['total_score']);

        // 3. HSE ignores HRD TrainingRecord (already scored in HRD) and scores purely on 4 verified K3 indicators
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-12-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        TrainingRecord::query()->create([
            'employee_id' => $emp->id,
            'training_code' => 'TRN-PIT-01',
            'training_name' => 'HSE Point In Time',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-11-10',
            'completed_date' => '2026-12-05',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::COMPLETED,
        ]);

        $hseNov = app(HseScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $hseDec = app(HseScoringService::class)->evaluate($emp, '2026-12-01', '2026-12-31');
        $this->assertEquals('100.00', $hseNov['total_score']);
        $this->assertEquals('100.00', $hseDec['total_score']);
    }

    public function test_regression_department_kpi_resolution_and_snapshot_immutability_on_recalculation(): void
    {
        $kpi = app(KpiConfigurationService::class);
        $engine = app(AutomatedScoringEngine::class);

        // Real Masterlist-style sewing line department (SEW-L09) with job_family = production_sewing MUST resolve to KPI-SEWING
        $sewLineDept = Department::query()->create(['code' => 'SEW-L09', 'name' => 'Sewing L09', 'is_active' => true]);
        $sewMasterPos = Position::query()->create(['department_id' => $sewLineDept->id, 'code' => 'POS-SEW-ML', 'name' => 'Operator', 'job_family' => 'production_sewing', 'is_active' => true]);
        $emp = $this->makeEmp('REG012', 'Sewing Line 09 Op', null, $sewLineDept->id, $sewMasterPos->id);

        $resolved = $kpi->resolveProfileForEmployeeAt($emp, '2026-11-30');
        $this->assertEquals('KPI-SEWING', $resolved?->code);

        // Verify recalculation appends Snapshot v2 WITHOUT mutating Snapshot v1 hash or values
        $this->seedHrdAttendance($emp);
        app(ProductionService::class)->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        app(QcService::class)->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200], [], $this->admin->id);
        app(IeService::class)->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        app(IeService::class)->recordEfficiency($emp, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
        app(HseService::class)->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        app(FiveSService::class)->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);

        $period = $engine->createPeriod([
            'code' => 'PER-SNAP-REG',
            'name' => 'Snapshot Immutability Check',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);

        $r1 = $engine->calculateEmployeeForPeriod($emp, $period, null, $this->admin->id);
        $snapV1 = $r1->latestSnapshot;
        $v1Hash = $snapV1->snapshot_hash;
        $v1Score = (string) $snapV1->final_score_snapshot;

        // Add HSE Major violation (-25 -> -5 HSE -> -0.5 Final) & recalculate
        app(HseService::class)->recordViolation($emp, [
            'violation_date' => '2026-11-18',
            'violation_type' => ViolationType::PPE,
            'severity' => ViolationSeverity::MAJOR,
            'description' => 'Pelanggaran APD',
        ], null, true, $this->admin->id);
        $r2 = $engine->calculateEmployeeForPeriod($emp, $period, null, $this->admin->id);
        $snapV2 = $r2->latestSnapshot;

        $this->assertEquals(1, $snapV1->fresh()->version_number);
        $this->assertEquals($v1Hash, $snapV1->fresh()->snapshot_hash);
        $this->assertEquals($v1Score, (string) $snapV1->fresh()->final_score_snapshot);
        $this->assertTrue($snapV1->fresh()->verifyIntegrity());
        $this->assertEquals(2, $snapV2->version_number);
        $this->assertTrue($snapV2->verifyIntegrity());
        $this->assertEquals('0.50', bcsub($r1->formattedFinalScore(), $r2->formattedFinalScore(), 2));
        $this->assertEquals(2, AssessmentSnapshot::query()->where('assessment_result_id', $r2->id)->count());

        // Critical HSE blocks PKWTT eligibility while scoring impact stays exact
        app(HseService::class)->recordViolation($emp, [
            'violation_date' => '2026-11-20',
            'violation_type' => ViolationType::UNSAFE_ACT,
            'severity' => ViolationSeverity::CRITICAL,
            'description' => 'Bypass pelindung mesin',
        ], null, true, $this->admin->id);
        $perm = app(PermanentRecommendationService::class)->evaluateEmployeeForPeriod($emp, $period, $this->admin->id);
        $this->assertFalse($perm->eligibility_passed);
    }
}
