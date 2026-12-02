<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\FiveSAudit;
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
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Ie\Services\IeService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\PermanentEmployment\Services\EmployeeRankingService;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Services\QcScoringService;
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
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NonHrdAssessmentIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Section $cutSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $op1;

    private ProductionOperation $op2;

    /** @var array<string, DefectCategory> */
    private array $cats = [];

    /** @var array<string, DefectRootCause> */
    private array $rcas = [];

    /** @var array<string, SkillCategory> */
    private array $skills = [];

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

        $this->admin = User::factory()->create(['email' => 'sim15@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->cutSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $ps = app(ProductionService::class);
        $this->order = $ps->saveOrder(null, [
            'order_number' => 'PO-SIM15-01',
            'buyer_name' => 'Buyer Simulation 15',
            'style_code' => 'ST-SIM15',
            'style_name' => 'Export Jacket Sim15',
            'order_qty' => 5000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $this->op1 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SIM-01',
            'operation_name' => 'Collar Join (SMV 1.0)',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->admin->id);

        $this->op2 = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SIM-02',
            'operation_name' => 'Pocket Attach (SMV 2.0)',
            'standard_smv' => '2.0000',
            'difficulty_level' => OperationDifficulty::HARD,
        ], $this->admin->id);

        $this->cats = DefectCategory::query()->get()->keyBy('code')->all();
        $this->rcas = DefectRootCause::query()->get()->keyBy('code')->all();
        $this->skills = SkillCategory::query()->get()->keyBy('code')->all();

        $this->period = app(AutomatedScoringEngine::class)->createPeriod([
            'code' => 'PER-SIM15-2026-11',
            'name' => 'Simulasi 15 Karyawan Nov 2026',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);
    }

    private function makeEmp(string $code, int $seq, string $name, ?int $sectionId = null): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => sprintf('321504770000%04d', $seq),
            'full_name' => $name,
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $sectionId ?? $this->sewSec->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);
    }

    private function seedPerfectHrd(Employee $emp, string $date = '2026-11-10'): void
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

    private function seedPerfectProd(Employee $emp): void
    {
        $ps = app(ProductionService::class);
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op2->id, 'record_date' => '2026-11-11', 'actual_output' => 240], $this->admin->id);
    }

    private function seedPerfectQc(Employee $emp): void
    {
        app(QcService::class)->recordInspection($emp, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 200,
            'self_detected_qty' => 2,
        ], [], $this->admin->id);
    }

    private function seedPerfectIe(Employee $emp): void
    {
        $ie = app(IeService::class);
        foreach (['SKL-MCH-SNLS', 'SKL-MCH-OVL', 'SKL-OPR-COL'] as $sk) {
            $ie->recordSkillAssessment($emp, $this->skills[$sk], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);
        }
        $ie->recordEfficiency($emp, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
    }

    private function seedPerfectHse(Employee $emp): void
    {
        app(HseService::class)->recordInspection([
            'employee_id' => $emp->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'hazard_reported_count' => 2,
        ], HseService::defaultChecklist(), null, $this->admin->id);
    }

    private function seedPerfectFiveS(Employee $emp): void
    {
        app(FiveSService::class)->recordAudit([
            'employee_id' => $emp->id,
            'audit_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);
    }

    public function test_fifteen_employee_non_hrd_end_to_end_simulation_emp001_to_emp015(): void
    {
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);
        $fs = app(FiveSService::class);
        $engine = app(AutomatedScoringEngine::class);
        $ranking = app(EmployeeRankingService::class);

        // EMP001: Semua indikator sempurna
        $e1 = $this->makeEmp('EMP001', 1, 'EMP001 Perfect');
        $this->seedPerfectHrd($e1);
        $this->seedPerfectProd($e1);
        $this->seedPerfectQc($e1);
        $this->seedPerfectIe($e1);
        $this->seedPerfectHse($e1);
        $this->seedPerfectFiveS($e1);

        // EMP002: Semua indikator non-HRD buruk (0.00)
        $e2 = $this->makeEmp('EMP002', 2, 'EMP002 Poor');
        $this->seedPerfectHrd($e2);
        $ps->recordDowntime(['employee_id' => $e2->id, 'section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 480, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Idle full shift'], $this->admin->id);
        $ps->recordProductionOutput($e2, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 0, 'rework_qty' => 10, 'sop_compliance_flag' => false, 'order_completed_on_time' => false], $this->admin->id);
        $qc->recordInspection($e2, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100, 'self_detected_qty' => 0, 'quality_compliance_flag' => false], [
            ['defect_category_id' => $this->cats['DEF-LBL']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 20, 'rework_qty' => 20, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-SKP']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-PCK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-UNV']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 10, 'rework_qty' => 10, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-OIL']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 20, 'rework_qty' => 20, 'is_repeated_defect' => true],
            ['defect_category_id' => $this->cats['DEF-THR']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 20, 'rework_qty' => 20, 'is_repeated_defect' => true],
        ], $this->admin->id);
        $ie->recordSkillAssessment($e2, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-10-01', 'evidence_notes' => 'Oct L3'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($e2, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L0, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Nov L0'], null, true, $this->admin->id);
        $ie->recordEfficiency($e2, ['period_date' => '2026-11-10', 'earned_minutes' => '0', 'available_minutes' => '480'], $this->admin->id);
        $hse->recordInspection(['employee_id' => $e2->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL, 'ppe_compliant' => false, 'safety_sop_compliant' => false, 'hazard_reported_count' => 0], HseService::defaultChecklist(false, false, false), null, $this->admin->id);
        TrainingRecord::query()->create(['employee_id' => $e2->id, 'training_code' => 'TRN-E2', 'training_name' => 'HSE E2', 'category' => TrainingCategory::HSE, 'scheduled_date' => '2026-11-05', 'is_mandatory' => true, 'completion_status' => TrainingCompletionStatus::ASSIGNED]);
        for ($i = 0; $i < 4; $i++) {
            $hse->recordViolation($e2, ['violation_date' => '2026-11-10', 'violation_type' => ViolationType::HAZARD_UNREPORTED, 'severity' => ViolationSeverity::CRITICAL, 'description' => 'Crit '.$i], null, true, $this->admin->id);
        }
        $fs->recordAudit(['employee_id' => $e2->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(false), [], null, $this->admin->id);

        // EMP003: Production tinggi (100.00), QC rendah (24.50)
        $e3 = $this->makeEmp('EMP003', 3, 'EMP003 HighProd LowQC');
        $this->seedPerfectHrd($e3);
        $this->seedPerfectProd($e3);
        $qc->recordInspection($e3, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100, 'self_detected_qty' => 0, 'quality_compliance_flag' => false], [
            ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 15, 'rework_qty' => 15, 'is_repeated_defect' => true],
        ], $this->admin->id);
        $this->seedPerfectIe($e3);
        $this->seedPerfectHse($e3);
        $this->seedPerfectFiveS($e3);

        // EMP004: Production rendah (45.00), QC tinggi (100.00)
        $e4 = $this->makeEmp('EMP004', 4, 'EMP004 LowProd HighQC');
        $this->seedPerfectHrd($e4);
        $ps->recordProductionOutput($e4, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 120, 'rework_qty' => 24, 'sop_compliance_flag' => false, 'order_completed_on_time' => false], $this->admin->id);
        $this->seedPerfectQc($e4);
        $this->seedPerfectIe($e4);
        $this->seedPerfectHse($e4);
        $this->seedPerfectFiveS($e4);

        // EMP005: HSE pelanggaran minor (-10 on HSE-VIO -> HSE=98.00)
        $e5 = $this->makeEmp('EMP005', 5, 'EMP005 HSE Minor');
        $this->seedPerfectHrd($e5);
        $this->seedPerfectProd($e5);
        $this->seedPerfectQc($e5);
        $this->seedPerfectIe($e5);
        $this->seedPerfectHse($e5);
        $hse->recordViolation($e5, ['violation_date' => '2026-11-12', 'violation_type' => ViolationType::PPE, 'severity' => ViolationSeverity::MINOR, 'description' => 'Minor APD'], null, true, $this->admin->id);
        $this->seedPerfectFiveS($e5);

        // EMP006: HSE pelanggaran critical (-50 on HSE-VIO -> HSE=90.00)
        $e6 = $this->makeEmp('EMP006', 6, 'EMP006 HSE Critical');
        $this->seedPerfectHrd($e6);
        $this->seedPerfectProd($e6);
        $this->seedPerfectQc($e6);
        $this->seedPerfectIe($e6);
        $this->seedPerfectHse($e6);
        $hse->recordViolation($e6, ['violation_date' => '2026-11-12', 'violation_type' => ViolationType::UNSAFE_ACT, 'severity' => ViolationSeverity::CRITICAL, 'description' => 'Critical safety'], null, true, $this->admin->id);
        $this->seedPerfectFiveS($e6);

        // EMP007: 5S sempurna (100.00)
        $e7 = $this->makeEmp('EMP007', 7, 'EMP007 5S Perfect');
        $this->seedPerfectHrd($e7);
        $this->seedPerfectProd($e7);
        $this->seedPerfectQc($e7);
        $this->seedPerfectIe($e7);
        $this->seedPerfectHse($e7);
        $this->seedPerfectFiveS($e7);

        // EMP008: 5S checklist tidak lengkap (corrupted partial DB checklist -> excluded -> PENDING!)
        $e8 = $this->makeEmp('EMP008', 8, 'EMP008 5S Incomplete');
        $this->seedPerfectHrd($e8);
        $this->seedPerfectProd($e8);
        $this->seedPerfectQc($e8);
        $this->seedPerfectIe($e8);
        $this->seedPerfectHse($e8);
        FiveSAudit::query()->create([
            'auditor_id' => $this->admin->id,
            'audit_date' => '2026-11-10',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'employee_id' => $e8->id,
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'seiri_score' => '100.00',
            'seiton_score' => '100.00',
            'seiso_score' => '100.00',
            'seiketsu_score' => '100.00',
            'shitsuke_score' => '100.00',
            'total_score' => '100.00',
            'checklist_json' => ['seiri' => ['no_unused_items' => true]],
            'status' => 'closed',
        ]);

        // EMP009: IE skill L0
        $e9 = $this->makeEmp('EMP009', 9, 'EMP009 IE L0');
        $this->seedPerfectHrd($e9);
        $this->seedPerfectProd($e9);
        $this->seedPerfectQc($e9);
        $ie->recordSkillAssessment($e9, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L0, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L0'], null, true, $this->admin->id);
        $ie->recordEfficiency($e9, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
        $this->seedPerfectHse($e9);
        $this->seedPerfectFiveS($e9);

        // EMP010: IE skill L4
        $e10 = $this->makeEmp('EMP010', 10, 'EMP010 IE L4');
        $this->seedPerfectHrd($e10);
        $this->seedPerfectProd($e10);
        $this->seedPerfectQc($e10);
        $this->seedPerfectIe($e10);
        $this->seedPerfectHse($e10);
        $this->seedPerfectFiveS($e10);

        // EMP011: Skill assessment pending only -> IE PENDING -> Final PENDING
        $e11 = $this->makeEmp('EMP011', 11, 'EMP011 IE Pending');
        $this->seedPerfectHrd($e11);
        $this->seedPerfectProd($e11);
        $this->seedPerfectQc($e11);
        $ie->recordSkillAssessment($e11, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Pending'], null, false, $this->admin->id);
        $ie->recordEfficiency($e11, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);
        $this->seedPerfectHse($e11);
        $this->seedPerfectFiveS($e11);

        // EMP012: Data QC tidak valid (defect_qty > inspection_qty) -> rejected on write -> QC stays PENDING
        $e12 = $this->makeEmp('EMP012', 12, 'EMP012 QC Invalid Input');
        $this->seedPerfectHrd($e12);
        $this->seedPerfectProd($e12);
        $qcRejected = false;
        try {
            $qc->recordInspection($e12, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100, 'defect_qty' => 150], [], $this->admin->id);
        } catch (ValidationException) {
            $qcRejected = true;
        }
        $this->assertTrue($qcRejected);
        $this->seedPerfectIe($e12);
        $this->seedPerfectHse($e12);
        $this->seedPerfectFiveS($e12);

        // EMP013: Data Production tanpa working hours -> Production PENDING
        $e13 = $this->makeEmp('EMP013', 13, 'EMP013 Prod No WH');
        $this->seedPerfectHrd($e13);
        ProductionRecord::query()->create([
            'employee_id' => $e13->id,
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op1->id,
            'record_date' => '2026-11-10',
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
        $this->seedPerfectQc($e13);
        $this->seedPerfectIe($e13);
        $this->seedPerfectHse($e13);
        $this->seedPerfectFiveS($e13);

        // EMP014: Hanya area-only audit -> HSE & 5S stay PENDING (never penalized!)
        $e14 = $this->makeEmp('EMP014', 14, 'EMP014 Area Only');
        $this->seedPerfectHrd($e14);
        $this->seedPerfectProd($e14);
        $this->seedPerfectQc($e14);
        $this->seedPerfectIe($e14);
        $hse->recordInspection(['inspection_date' => '2026-11-10', 'work_location_id' => $this->plant1->id, 'department_id' => $this->prodDept->id, 'section_id' => $this->sewSec->id, 'attribution_scope' => AttributionScope::AREA_ONLY], HseService::defaultChecklist(false, false, false), null, $this->admin->id);
        $fs->recordAudit(['audit_date' => '2026-11-10', 'work_location_id' => $this->plant1->id, 'department_id' => $this->prodDept->id, 'section_id' => $this->sewSec->id, 'attribution_scope' => AttributionScope::AREA_ONLY], FiveSPillar::allPassedChecklist(false), [], null, $this->admin->id);

        // EMP015: Data seluruh modul tidak lengkap (0 records)
        $e15 = $this->makeEmp('EMP015', 15, 'EMP015 Empty All');

        $employees = [$e1, $e2, $e3, $e4, $e5, $e6, $e7, $e8, $e9, $e10, $e11, $e12, $e13, $e14, $e15];
        $results = [];
        foreach ($employees as $emp) {
            $results[$emp->employee_code] = $engine->calculateEmployeeForPeriod($emp, $this->period, null, $this->admin->id);
        }

        // Complete employees (9): EMP001, EMP002, EMP003, EMP004, EMP005, EMP006, EMP007, EMP009, EMP010
        foreach (['EMP001', 'EMP002', 'EMP003', 'EMP004', 'EMP005', 'EMP006', 'EMP007', 'EMP009', 'EMP010'] as $code) {
            $this->assertEquals(CompletenessStatus::COMPLETE, $results[$code]->completeness_status, "{$code} should be COMPLETE");
            $this->assertNotNull($results[$code]->final_score, "{$code} must have numeric final_score");
        }

        // Pending employees (6): EMP008, EMP011, EMP012, EMP013, EMP014, EMP015
        foreach (['EMP008', 'EMP011', 'EMP012', 'EMP013', 'EMP014', 'EMP015'] as $code) {
            $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $results[$code]->completeness_status, "{$code} should be PENDING_ASSESSMENT");
            $this->assertNull($results[$code]->final_score, "{$code} must NEVER get fake 0 or partial final_score");
        }

        // Specific assertions for each simulated scenario
        $this->assertEquals('100.0000', (string) $results['EMP001']->production_score);
        $this->assertEquals('100.0000', (string) $results['EMP001']->qc_score);
        $this->assertEquals('100.0000', (string) $results['EMP001']->ie_score);
        $this->assertEquals('100.0000', (string) $results['EMP001']->hse_score);
        $this->assertEquals('100.0000', (string) $results['EMP001']->five_s_score);

        $this->assertEquals('0.0000', (string) $results['EMP002']->production_score);
        $this->assertEquals('0.0000', (string) $results['EMP002']->qc_score);
        $this->assertEquals('0.0000', (string) $results['EMP002']->ie_score);
        $this->assertEquals('0.0000', (string) $results['EMP002']->hse_score);
        $this->assertEquals('0.0000', (string) $results['EMP002']->five_s_score);

        $this->assertEquals('100.0000', (string) $results['EMP003']->production_score);
        $this->assertLessThan(35.0, (float) $results['EMP003']->qc_score);

        $this->assertLessThan(40.0, (float) $results['EMP004']->production_score);
        $this->assertEquals('100.0000', (string) $results['EMP004']->qc_score);

        $this->assertEquals('98.0000', (string) $results['EMP005']->hse_score);
        $this->assertEquals('90.0000', (string) $results['EMP006']->hse_score);
        $this->assertEquals('100.0000', (string) $results['EMP007']->five_s_score);
        $this->assertNull($results['EMP008']->five_s_score);
        $this->assertLessThan(40.0, (float) $results['EMP009']->ie_score);
        $this->assertEquals('100.0000', (string) $results['EMP010']->ie_score);
        $this->assertNull($results['EMP011']->ie_score);
        $this->assertNull($results['EMP012']->qc_score);
        $this->assertNull($results['EMP013']->production_score);
        $this->assertNull($results['EMP014']->hse_score);
        $this->assertNull($results['EMP014']->five_s_score);
        $this->assertCount(6, $results['EMP015']->missing_sources);

        // Ranking MUST contain ONLY the 9 COMPLETE employees, never any of the 6 PENDING employees
        $rankData = $ranking->rankPeers($this->period, ['basis' => 'period']);
        $this->assertEquals(9, $rankData['peer_count']);
        $this->assertEquals(6, $rankData['pending_count']);
        $rankedCodes = array_map(static fn ($r) => $r['employee']->employee_code, $rankData['ranked']);
        foreach (['EMP008', 'EMP011', 'EMP012', 'EMP013', 'EMP014', 'EMP015'] as $pendingCode) {
            $this->assertNotContains($pendingCode, $rankedCodes);
        }
    }

    public function test_additional_complex_operational_scenarios_overtime_downtime_defects_training_and_multi_skill(): void
    {
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);

        $emp = $this->makeEmp('EMP016', 16, 'EMP016 Complex Edge');
        $empOtherSec = $this->makeEmp('EMP017', 17, 'EMP017 Cut Section', $this->cutSec->id);

        // Multi-op + Overtime (+120m) + Section non-op downtime (60m) + Operator downtime (30m)
        $ps->recordWorkingHour($emp, ['work_date' => '2026-11-10', 'effective_working_minutes' => 480, 'overtime_minutes' => 120], $this->admin->id);
        $ps->recordDowntime(['section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 60, 'category' => DowntimeCategory::POWER_OUTAGE, 'reason' => 'Listrik padam'], $this->admin->id);
        $ps->recordDowntime(['employee_id' => $emp->id, 'section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 30, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Terlambat kembali istirahat'], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 300, 'rework_qty' => 3], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op2->id, 'record_date' => '2026-11-10', 'actual_output' => 105, 'rework_qty' => 2], $this->admin->id);
        // Other section employee unaffected by SEW section downtime
        $ps->recordProductionOutput($empOtherSec, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'record_date' => '2026-11-10', 'actual_output' => 480], $this->admin->id);

        // Multiple defects + multiple rework (mix of operator and external root causes)
        $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op1->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 200, 'self_detected_qty' => 2], [
            ['defect_category_id' => $this->cats['DEF-THR']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 2, 'rework_qty' => 2],
            ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 2, 'rework_qty' => 1],
            ['defect_category_id' => $this->cats['DEF-SKP']->id, 'root_cause_id' => $this->rcas['RCA-MCH']->id, 'defect_qty' => 5, 'rework_qty' => 5],
        ], $this->admin->id);

        // Multiple skill assessments across months + sync from production
        $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L1, 'assessment_date' => '2026-10-10', 'evidence_notes' => 'Oct L1'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L2, 'assessment_date' => '2026-11-05', 'evidence_notes' => 'Nov L2'], null, true, $this->admin->id);
        $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-20', 'evidence_notes' => 'Nov L3'], null, true, $this->admin->id);
        $ie->syncEfficiencyFromProduction('2026-11-01', '2026-11-30', $this->admin->id);

        // Training finished AFTER period end (Dec 5 -> NOT completed in Nov, COMPLETED in Dec)
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-12-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        TrainingRecord::query()->create([
            'employee_id' => $emp->id,
            'training_code' => 'TRN-POST-01',
            'training_name' => 'K3 Post Period',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-11-15',
            'completed_date' => '2026-12-05',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::COMPLETED,
        ]);

        // Verify Production math: actual working = 480 + 120 = 600m (downtime stored as operational log only); earned = 300*1 + 105*2 = 510m => 85.00%
        $prodEval = app(ProductionScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals(600, $prodEval['metrics']['available_working_minutes']);
        $this->assertEquals('510.00', $prodEval['metrics']['earned_standard_minutes']);
        $this->assertEquals('85.00', $prodEval['indicators']['PROD-TGT']['score']);
        $this->assertEquals('85.00', $prodEval['indicators']['PROD-PRD']['score']);
        $this->assertArrayNotHasKey('PROD-UTL', $prodEval['indicators']);

        // Other section employee unaffected: 480/480 = 100.00%
        $otherEval = app(ProductionScoringService::class)->evaluate($empOtherSec, '2026-11-01', '2026-11-30');
        $this->assertEquals(480, $otherEval['metrics']['available_working_minutes']);

        // Verify QC uses pure actual defects (2+2+5 = 9 actual defects) & actual rework (2+1+5 = 8 actual rework) out of 200 inspected
        // QC-DEF = 100 - (9/200*100*12) = 100 - 54 = 46.00; QC-FPY = 191/200 = 95.50; QC-RWK = 100 - (8/200*100*10) = 60.00
        $qcEval = app(QcScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals(9, $qcEval['metrics']['actual_defect_qty']);
        $this->assertEquals(8, $qcEval['metrics']['actual_rework_qty']);
        $this->assertEquals('46.00', $qcEval['indicators']['QC-DEF']['score']);
        $this->assertEquals('95.50', $qcEval['indicators']['QC-FPY']['score']);
        $this->assertEquals('60.00', $qcEval['indicators']['QC-RWK']['score']);

        // Verify IE uses current verified competency L3 (75.00) without baseline delta or efficiency duplication
        $ieEval = app(IeScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('75.00', $ieEval['indicators']['IE-SKL']['score']);
        $this->assertEquals('75.00', $ieEval['total_score']);
        $this->assertArrayNotHasKey('IE-IMP', $ieEval['indicators']);
        $this->assertArrayNotHasKey('IE-EFF', $ieEval['indicators']);

        // Verify HSE does NOT penalize uncompleted HRD training (4 verified K3 indicators = 100.00 in both Nov and Dec)
        $hseNov = app(HseScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $hseDec = app(HseScoringService::class)->evaluate($emp, '2026-12-01', '2026-12-31');
        $this->assertEquals('100.00', $hseNov['total_score']);
        $this->assertEquals('100.00', $hseDec['total_score']);
        $this->assertArrayNotHasKey('HSE-TRN', $hseNov['indicators']);
        $this->assertArrayNotHasKey('HSE-HZD', $hseNov['indicators']);
    }
}
