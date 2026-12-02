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
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Services\HseService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\SkillCategory;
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
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Services\QcService;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class NonHrdAssessmentSecurityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $employeeUser;

    private User $qcAdmin;

    private Department $prodDept;

    private Section $sewSec;

    private Section $cutSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $op;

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

        $this->admin = User::factory()->create(['email' => 'sec.admin@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->employeeUser = User::factory()->create(['email' => 'sec.emp@ptyhs.com', 'is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->qcAdmin = User::factory()->create(['email' => 'sec.qc@ptyhs.com', 'is_active' => true]);
        $this->qcAdmin->assignRole(RoleName::QC_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->cutSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $ps = app(ProductionService::class);
        $this->order = $ps->saveOrder(null, [
            'order_number' => 'PO-SEC-01',
            'buyer_name' => 'Buyer Sec',
            'style_code' => 'ST-SEC',
            'style_name' => 'Style Sec',
            'order_qty' => 1000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $this->op = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SEC-1',
            'operation_name' => 'Op Sec',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::EASY,
        ], $this->admin->id);
    }

    private function makeEmp(string $code, string $nik): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'Sec Operator '.$code,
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

    private function assertValidationRejected(callable $fn, string $label): void
    {
        $caught = false;
        try {
            $fn();
        } catch (ValidationException) {
            $caught = true;
        }
        $this->assertTrue($caught, "Expected ValidationException for: {$label}");
    }

    public function test_input_manipulation_and_duplication_attacks_are_blocked_across_all_five_modules(): void
    {
        $emp = $this->makeEmp('SEC001', '3215047400000001');
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);
        $fs = app(FiveSService::class);

        $cat = DefectCategory::query()->where('code', 'DEF-BRK')->firstOrFail();
        $rca = DefectRootCause::query()->where('code', 'RCA-OP')->firstOrFail();
        $skill = SkillCategory::query()->where('code', 'SKL-MCH-SNLS')->firstOrFail();

        // 1. Manipulasi employee_id (non-existent ID & binding employee_id to area_only)
        $this->assertValidationRejected(fn () => $hse->recordInspection(['employee_id' => 999999, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id), 'HSE non-existent employee_id');
        $this->assertValidationRejected(fn () => $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'work_location_id' => $this->plant1->id, 'department_id' => $this->prodDept->id, 'attribution_scope' => AttributionScope::AREA_ONLY], HseService::defaultChecklist(), null, $this->admin->id), 'HSE area_only with employee_id');
        $this->assertValidationRejected(fn () => $fs->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'work_location_id' => $this->plant1->id, 'department_id' => $this->prodDept->id, 'attribution_scope' => AttributionScope::AREA_ONLY], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id), '5S area_only with employee_id');

        // 2. Manipulasi section_id (cross-section spoofing on Downtime, HSE, 5S)
        $this->assertValidationRejected(fn () => $ps->recordDowntime(['employee_id' => $emp->id, 'section_id' => $this->cutSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 30, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Cross-section spoof'], $this->admin->id), 'Production downtime section_id spoof');
        $this->assertValidationRejected(fn () => $hse->recordInspection(['employee_id' => $emp->id, 'section_id' => $this->cutSec->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id), 'HSE section_id spoof');
        $this->assertValidationRejected(fn () => $fs->recordAudit(['employee_id' => $emp->id, 'section_id' => $this->cutSec->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id), '5S section_id spoof');

        // 3. Manipulasi attribution_scope (individual without employee_id)
        $this->assertValidationRejected(fn () => $hse->recordInspection(['inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id), 'HSE individual missing employee_id');
        $this->assertValidationRejected(fn () => $fs->recordAudit(['audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id), '5S individual missing employee_id');

        // 4. Duplikasi inspection (HSE same employee + date; QC duplicate defect row)
        $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id);
        $this->assertValidationRejected(fn () => $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id), 'Duplicate HSE individual inspection on same day');
        $this->assertValidationRejected(fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100], [
            ['defect_category_id' => $cat->id, 'root_cause_id' => $rca->id, 'defect_qty' => 2],
            ['defect_category_id' => $cat->id, 'root_cause_id' => $rca->id, 'defect_qty' => 2],
        ], $this->admin->id), 'Duplicate QC defect row');

        // 5. Duplikasi audit (5S same employee + date)
        $fs->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id);
        $this->assertValidationRejected(fn () => $fs->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-10', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id), 'Duplicate 5S individual audit on same day');

        // 6. Manipulasi defect quantity
        $this->assertValidationRejected(fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 50], [['defect_category_id' => $cat->id, 'root_cause_id' => $rca->id, 'defect_qty' => 60]], $this->admin->id), 'Defect > inspection_qty');
        $this->assertValidationRejected(fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 50], [['defect_category_id' => $cat->id, 'root_cause_id' => $rca->id, 'defect_qty' => -5]], $this->admin->id), 'Negative defect_qty');

        // 7. Manipulasi output
        $this->assertValidationRejected(fn () => $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'record_date' => '2026-11-10', 'actual_output' => -1], $this->admin->id), 'Negative actual_output');
        $this->assertValidationRejected(fn () => $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'record_date' => '2026-11-10', 'actual_output' => 100, 'rework_qty' => 120], $this->admin->id), 'Rework > actual_output');

        // 8. Manipulasi overtime
        $this->assertValidationRejected(fn () => $ps->recordWorkingHour($emp, ['work_date' => '2026-11-10', 'effective_working_minutes' => 480, 'overtime_minutes' => -30], $this->admin->id), 'Negative overtime');
        $this->assertValidationRejected(fn () => $ps->recordWorkingHour($emp, ['work_date' => '2026-11-10', 'effective_working_minutes' => 480, 'overtime_minutes' => 800], $this->admin->id), 'Excessive overtime > 720m');

        // 9. Manipulasi skill assessment (duplicate blocked + immutable history column edit blocked)
        $sa = $ie->recordSkillAssessment($emp, $skill, ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Legit L3'], null, true, $this->admin->id);
        $this->assertValidationRejected(fn () => $ie->recordSkillAssessment($emp, $skill, ['new_level' => SkillLevel::L3, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'Dup L3'], null, true, $this->admin->id), 'Duplicate skill assessment');

        $threwImmutable = false;
        try {
            $sa->update(['new_level' => SkillLevel::L4]);
        } catch (LogicException) {
            $threwImmutable = true;
        }
        $this->assertTrue($threwImmutable, 'Direct skill level mutation must throw LogicException');

        // Audit logs recorded for legitimate actions
        $this->assertDatabaseHas('audit_logs', ['action' => 'hse_inspection_recorded']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'five_s_audit_recorded']);
    }

    public function test_locked_period_evidence_deletion_and_rbac_protection(): void
    {
        Storage::fake('local');

        $emp = $this->makeEmp('SEC002', '3215047400000002');
        $ps = app(ProductionService::class);
        $qc = app(QcService::class);
        $ie = app(IeService::class);
        $hse = app(HseService::class);
        $fs = app(FiveSService::class);
        $engine = app(AutomatedScoringEngine::class);

        // 11. Evidence deletion / tampering MUST be blocked across HSE, 5S, and IE
        $hseInsp = $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-05', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), UploadedFile::fake()->create('hse.jpg', 50, 'image/jpeg'), $this->admin->id);
        $hseVio = $hse->recordViolation($emp, ['violation_date' => '2026-11-05', 'violation_type' => ViolationType::PPE, 'severity' => ViolationSeverity::MINOR, 'description' => 'Minor'], UploadedFile::fake()->create('vio.jpg', 50, 'image/jpeg'), true, $this->admin->id);
        $fiveSAudit = $fs->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-05', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], UploadedFile::fake()->create('5s.jpg', 50, 'image/jpeg'), $this->admin->id);
        $skill = SkillCategory::query()->where('code', 'SKL-MCH-SNLS')->firstOrFail();
        $skillAssess = $ie->recordSkillAssessment($emp, $skill, ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-05', 'evidence_notes' => 'With evidence'], UploadedFile::fake()->create('ie.pdf', 50, 'application/pdf'), true, $this->admin->id);

        foreach ([$hseInsp, $hseVio, $fiveSAudit, $skillAssess] as $model) {
            $threwWipe = false;
            try {
                $model->update(['evidence_path' => null]);
            } catch (LogicException) {
                $threwWipe = true;
            }
            $this->assertTrue($threwWipe, 'Wiping evidence_path must throw LogicException on '.get_class($model));

            $threwDelete = false;
            try {
                $model->delete();
            } catch (LogicException) {
                $threwDelete = true;
            }
            $this->assertTrue($threwDelete, 'Deleting model with evidence must throw LogicException on '.get_class($model));
        }

        // 10. Locked period blocks new writes across ALL 5 non-HRD modules!
        AttendanceSchedule::query()->create(['employee_id' => $emp->id, 'work_date' => '2026-11-05', 'shift_code' => 'SHIFT-1', 'scheduled_start' => '07:30:00', 'scheduled_end' => '16:30:00', 'scheduled_minutes' => 480, 'is_working_day' => true, 'source' => 'manual']);
        AttendanceRecord::query()->create(['employee_id' => $emp->id, 'attendance_date' => '2026-11-05', 'clock_in' => '07:25:00', 'clock_out' => '16:35:00', 'late_minutes' => 0, 'early_leave_minutes' => 0, 'actual_work_minutes' => 480, 'status' => AttendanceStatus::PRESENT]);
        $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'record_date' => '2026-11-05', 'actual_output' => 480], $this->admin->id);
        $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-05', 'inspection_qty' => 200], [], $this->admin->id);
        $ie->recordEfficiency($emp, ['period_date' => '2026-11-05', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);

        $period = $engine->createPeriod([
            'code' => 'PER-SEC-LOCK',
            'name' => 'Locked Period Test',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->admin->id);

        $engine->calculateEmployeeForPeriod($emp, $period, null, $this->admin->id);
        $engine->lockPeriod($period, 'Periode ditutup untuk penggajian', $this->admin->id);

        $this->assertValidationRejected(fn () => $ps->recordProductionOutput($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'record_date' => '2026-11-15', 'actual_output' => 100], $this->admin->id), 'Locked period Production output');
        $this->assertValidationRejected(fn () => $ps->recordWorkingHour($emp, ['work_date' => '2026-11-15', 'effective_working_minutes' => 480], $this->admin->id), 'Locked period WorkingHour');
        $this->assertValidationRejected(fn () => $ps->recordDowntime(['employee_id' => $emp->id, 'record_date' => '2026-11-15', 'downtime_minutes' => 30, 'category' => DowntimeCategory::OPERATOR_CAUSED, 'reason' => 'Locked'], $this->admin->id), 'Locked period Downtime');
        $this->assertValidationRejected(fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-15', 'inspection_qty' => 100], [], $this->admin->id), 'Locked period QC inspection');
        $this->assertValidationRejected(fn () => $ie->recordSkillAssessment($emp, $skill, ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-15', 'evidence_notes' => 'Locked'], null, true, $this->admin->id), 'Locked period IE skill');
        $this->assertValidationRejected(fn () => $hse->recordInspection(['employee_id' => $emp->id, 'inspection_date' => '2026-11-15', 'attribution_scope' => AttributionScope::INDIVIDUAL], HseService::defaultChecklist(), null, $this->admin->id), 'Locked period HSE inspection');
        $this->assertValidationRejected(fn () => $fs->recordAudit(['employee_id' => $emp->id, 'audit_date' => '2026-11-15', 'attribution_scope' => AttributionScope::INDIVIDUAL], FiveSPillar::allPassedChecklist(), [], null, $this->admin->id), 'Locked period 5S audit');

        // 12. RBAC authorization & Pending excluded from ranking
        $this->actingAs($this->employeeUser)->get('/production')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/qc')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/ie')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/hse')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/five-s')->assertForbidden();
        $this->actingAs($this->qcAdmin)->get('/hse')->assertForbidden();
        $this->actingAs($this->qcAdmin)->get('/five-s')->assertForbidden();

        // Unassessed employee stays excluded from ranking
        $pendingEmp = $this->makeEmp('SEC003', '3215047400000003');
        $rankData = app(EmployeeRankingService::class)->rankPeers($period->fresh(), ['basis' => 'period']);
        $rankedCodes = array_map(static fn ($r) => $r['employee']->employee_code, $rankData['ranked']);
        $this->assertContains('SEC002', $rankedCodes);
        $this->assertNotContains($pendingEmp->employee_code, $rankedCodes);
    }
}
