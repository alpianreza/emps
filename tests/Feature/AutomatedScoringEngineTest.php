<?php

namespace Tests\Feature;

use App\Livewire\Scoring\ScoringEngineCenter;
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
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Services\QcService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class AutomatedScoringEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $hrdManager;

    private User $supervisor;

    private User $employeeUser;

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

        $this->superAdmin = User::factory()->create(['email' => 'sa.scoring@ptyhs.com', 'is_active' => true]);
        $this->superAdmin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->hrdManager = User::factory()->create(['email' => 'hrd.scoring@ptyhs.com', 'is_active' => true]);
        $this->hrdManager->assignRole(RoleName::HRD_MANAGER->value);

        $this->supervisor = User::factory()->create(['email' => 'spv.scoring@ptyhs.com', 'is_active' => true]);
        $this->supervisor->assignRole(RoleName::SUPERVISOR->value);

        $this->employeeUser = User::factory()->create(['email' => 'emp.scoring@ptyhs.com', 'is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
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
            'email' => strtolower($code).'@ptyhs.com',
        ], null, $this->hrdManager->id);
    }

    private function seedOperationalDataForOperator(Employee $op, bool $includeFiveS = true): void
    {
        // 1. HRD Attendance
        AttendanceSchedule::query()->create([
            'employee_id' => $op->id,
            'work_date' => '2026-11-10',
            'shift_code' => 'SHIFT-1',
            'scheduled_start' => '07:30:00',
            'scheduled_end' => '16:30:00',
            'scheduled_minutes' => 480,
            'is_working_day' => true,
            'source' => 'manual',
        ]);
        AttendanceRecord::query()->create([
            'employee_id' => $op->id,
            'attendance_date' => '2026-11-10',
            'clock_in' => '07:25:00',
            'clock_out' => '16:35:00',
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'actual_work_minutes' => 480,
            'status' => AttendanceStatus::PRESENT,
        ]);

        // 2. Production
        $prodService = app(ProductionService::class);
        $order = $prodService->saveOrder(null, [
            'order_number' => 'PO-SC-'.$op->employee_code,
            'buyer_name' => 'Buyer Score',
            'style_code' => 'STY-SC-01',
            'style_name' => 'Scoring Garment',
            'order_qty' => 1000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->hrdManager->id);

        $operation = $prodService->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SC-'.$op->employee_code,
            'operation_name' => 'Scoring Lockstitch',
            'standard_smv' => '2.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->hrdManager->id);

        $prodService->recordProductionOutput($op, [
            'production_order_id' => $order->id,
            'operation_id' => $operation->id,
            'record_date' => '2026-11-10',
            'actual_output' => 240,
            'effective_working_minutes' => 480,
            'sop_compliance_flag' => true,
            'order_completed_on_time' => true,
        ], $this->hrdManager->id);

        // 3. QC
        app(QcService::class)->recordInspection($op, [
            'production_order_id' => $order->id,
            'operation_id' => $operation->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 200,
            'self_detected_qty' => 1,
            'quality_compliance_flag' => true,
        ], [], $this->hrdManager->id);

        // 4. IE & Skill Matrix
        $ieService = app(IeService::class);
        $skill = SkillCategory::query()->where('code', 'SKL-MCH-SNLS')->firstOrFail();
        $ieService->recordSkillAssessment($op, $skill, [
            'new_level' => SkillLevel::L4,
            'assessment_date' => '2026-11-10',
            'evidence_notes' => 'Sertifikasi L4 sempurna.',
        ], null, true, $this->hrdManager->id);
        $ieService->recordEfficiency($op, [
            'period_date' => '2026-11-10',
            'earned_minutes' => '480.0000',
            'available_minutes' => '480.0000',
            'source_reference' => 'ie_time_study',
        ], $this->hrdManager->id);

        // 5. HSE
        app(HseService::class)->recordInspection([
            'employee_id' => $op->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'ppe_compliant' => true,
            'safety_sop_compliant' => true,
            'hazard_reported_count' => 2,
        ], HseService::defaultChecklist(true, true), null, $this->hrdManager->id);

        // 6. 5S (optional for missing-source test)
        if ($includeFiveS) {
            app(FiveSService::class)->recordAudit([
                'employee_id' => $op->id,
                'audit_date' => '2026-11-10',
                'attribution_scope' => AttributionScope::INDIVIDUAL,
            ], FiveSPillar::allPassedChecklist(), [], null, $this->hrdManager->id);
        }
    }

    public function test_incomplete_required_source_blocks_final_score_as_pending_assessment_never_zero(): void
    {
        $op = $this->makeOperator('YHS98001', '3215049800000001', 'Operator Missing 5S');
        $this->seedOperationalDataForOperator($op, false);

        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => 'PER-TEST-INC',
            'name' => 'Periode Uji Incomplete',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->hrdManager->id);

        $result = $engine->calculateEmployeeForPeriod($op, $period, null, $this->hrdManager->id);

        $this->assertEquals(CompletenessStatus::PENDING_ASSESSMENT, $result->completeness_status);
        $this->assertNull($result->final_score);
        $this->assertNotNull($result->hrd_score);
        $this->assertNotNull($result->hse_score);
        $this->assertNull($result->five_s_score);
        $this->assertCount(1, $result->missing_sources);
        $this->assertEquals('five_s', $result->missing_sources[0]['source']);
        $this->assertTrue($result->latestSnapshot->verifyIntegrity());
    }

    public function test_complete_six_sources_aggregates_exact_bcmath_weighted_final_score_and_sha256_snapshot(): void
    {
        $op = $this->makeOperator('YHS98002', '3215049800000002', 'Operator Lengkap 6 Sumber');
        $this->seedOperationalDataForOperator($op, true);

        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => 'PER-TEST-CMP',
            'name' => 'Periode Uji Complete',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->hrdManager->id);

        $result = $engine->calculateEmployeeForPeriod($op, $period, null, $this->hrdManager->id);

        $this->assertEquals(CompletenessStatus::COMPLETE, $result->completeness_status);
        $this->assertNotNull($result->final_score);
        $this->assertEmpty($result->missing_sources);

        // Verify exact bcmath weighted aggregation matches sum(source * weight / 100)
        $expectedSum = '0.0000';
        foreach ($result->applied_weights_json as $w) {
            $expectedSum = bcadd($expectedSum, bcdiv(bcmul((string) $w['source_score'], (string) $w['weight_pct'], 6), '100', 4), 4);
        }
        $expectedRounded = bcadd($expectedSum, '0.005', 2);
        $this->assertEquals($expectedRounded, $result->formattedFinalScore());

        $snap = $result->latestSnapshot;
        $this->assertNotNull($snap);
        $this->assertEquals(1, $snap->version_number);
        $this->assertEquals(64, strlen($snap->snapshot_hash));
        $this->assertTrue($snap->verifyIntegrity());
        $this->assertNotEmpty($snap->formula_versions_json);
    }

    public function test_manual_final_score_edit_is_blocked_and_recalculation_via_source_transaction_creates_snapshot_v2(): void
    {
        $op = $this->makeOperator('YHS98003', '3215049800000003', 'Operator Anti Edit Manual');
        $this->seedOperationalDataForOperator($op, true);

        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => 'PER-TEST-ANTI',
            'name' => 'Periode Uji Anti Manipulasi',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->hrdManager->id);

        $result = $engine->calculateEmployeeForPeriod($op, $period, null, $this->hrdManager->id);
        $scoreBefore = $result->formattedFinalScore();
        $snapV1 = $result->latestSnapshot;

        // 1. Direct manual edit of final_score MUST be blocked!
        try {
            $result->update(['final_score' => '99.9900']);
            $this->fail('Expected LogicException on manual edit of final_score');
        } catch (LogicException $e) {
            $this->assertStringContainsString('tidak boleh diedit secara manual', strtolower($e->getMessage()));
        }

        // 2. Eloquent & PostgreSQL trigger block updating/deleting AssessmentSnapshot
        try {
            $snapV1->delete();
            $this->fail('Expected LogicException deleting AssessmentSnapshot');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            DB::transaction(static function () use ($snapV1): void {
                DB::table('assessment_snapshots')->where('id', $snapV1->id)->update(['final_score_snapshot' => 100]);
            });
            $this->fail('Expected QueryException from PostgreSQL trigger updating assessment_snapshots');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // 3. Legitimate correction via source transaction (HSE Major violation -25 -> -5 on HSE -> -0.5 on Final Score) + Recalculation!
        app(HseService::class)->recordViolation($op, [
            'violation_date' => '2026-11-15',
            'violation_type' => ViolationType::PPE,
            'severity' => ViolationSeverity::MAJOR,
            'description' => 'Koreksi temuan K3 resmi.',
        ], null, true, $this->hrdManager->id);

        $recalculated = $engine->calculateEmployeeForPeriod($op, $period, null, $this->hrdManager->id, true, 'Rekalkulasi setelah pencatatan pelanggaran K3.');

        $this->assertTrue(bccomp($recalculated->formattedFinalScore(), $scoreBefore, 2) < 0);
        $this->assertEquals(2, AssessmentSnapshot::query()->where('assessment_result_id', $result->id)->count());
        $this->assertEquals(2, $recalculated->latestSnapshot->version_number);
        $this->assertTrue($recalculated->latestSnapshot->verifyIntegrity());
        $this->assertDatabaseHas('audit_logs', ['action' => 'scoring_employee_recalculated']);
    }

    public function test_period_lock_freezes_calculation_and_source_records_until_super_admin_unlock(): void
    {
        $op = $this->makeOperator('YHS98004', '3215049800000004', 'Operator Kunci Periode');
        $this->seedOperationalDataForOperator($op, true);

        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => 'PER-TEST-LOCK',
            'name' => 'Periode Uji Lock',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->hrdManager->id);

        $engine->calculatePeriod($period, $this->hrdManager->id);

        // Lock period
        $locked = $engine->lockPeriod($period, 'Finalisasi penilaian bulanan resmi oleh HRD Manager.', $this->hrdManager->id);
        $this->assertEquals(PeriodStatus::LOCKED, $locked->status);
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $op->id, 'is_locked' => true]);
        $this->assertDatabaseHas('production_records', ['employee_id' => $op->id, 'is_locked' => true]);
        $this->assertDatabaseHas('qc_inspections', ['employee_id' => $op->id, 'is_locked' => true]);

        // Recalculation while locked MUST fail
        try {
            $engine->calculatePeriod($locked, $this->hrdManager->id);
            $this->fail('Expected ValidationException recalculating a locked period');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('period', $e->errors());
        }

        // Super Admin unlocks period with mandatory audit reason
        $reopened = $engine->unlockPeriod($locked, 'Pembukaan kunci khusus sesuai memo koreksi manajemen.', $this->superAdmin->id);
        $this->assertEquals(PeriodStatus::REOPENED, $reopened->status);
        $this->assertDatabaseHas('attendance_records', ['employee_id' => $op->id, 'is_locked' => false]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'scoring_period_locked']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'scoring_period_reopened']);

        // Recalculation works again after reopen
        $summary = $engine->calculatePeriod($reopened, $this->superAdmin->id, 'Rekalkulasi pasca pembukaan kunci.');
        $this->assertEquals(1, $summary['complete_count']);
    }

    public function test_scoring_engine_rbac_and_livewire_center(): void
    {
        $op = $this->makeOperator('YHS98005', '3215049800000005', 'Operator RBAC Scoring');
        $this->seedOperationalDataForOperator($op, true);

        // Employee forbidden on /scoring
        $this->actingAs($this->employeeUser)->get('/scoring')->assertForbidden();

        // Supervisor can view /scoring read-only, forbidden from creating/running/locking
        $this->actingAs($this->supervisor)->get('/scoring')->assertOk()->assertSee('Mesin Skor Otomatis');
        Livewire::actingAs($this->supervisor)
            ->test(ScoringEngineCenter::class)
            ->call('openCreatePeriodModal')
            ->assertForbidden();
        Livewire::actingAs($this->supervisor)
            ->test(ScoringEngineCenter::class)
            ->call('openCalculateModal')
            ->assertForbidden();

        // HRD Manager creates period, runs calculation, and locks period via Livewire
        Livewire::actingAs($this->hrdManager)
            ->test(ScoringEngineCenter::class)
            ->call('openCreatePeriodModal')
            ->set('per_code', 'PER-LW-11')
            ->set('per_name', 'Periode Livewire Nov 2026')
            ->set('per_type', PeriodType::MONTHLY->value)
            ->set('per_start_date', '2026-11-01')
            ->set('per_end_date', '2026-11-30')
            ->call('savePeriod')
            ->assertHasNoErrors()
            ->call('openCalculateModal')
            ->set('calc_reason', 'Eksekusi perdana melalui antarmuka Livewire.')
            ->call('runPeriodCalculation')
            ->assertHasNoErrors()
            ->call('openLockModal', 'lock')
            ->set('lock_reason', 'Penguncian resmi selesai verifikasi bulanan.')
            ->call('submitPeriodLockAction')
            ->assertHasNoErrors();

        $period = AssessmentPeriod::query()->where('code', 'PER-LW-11')->firstOrFail();
        $this->assertEquals(PeriodStatus::LOCKED, $period->status);

        // HRD Manager CANNOT unlock (Super Admin exclusive permission: periods.unlock)
        Livewire::actingAs($this->hrdManager)
            ->test(ScoringEngineCenter::class)
            ->set('selectedPeriodId', $period->id)
            ->call('openLockModal', 'unlock')
            ->assertForbidden();

        // Super Admin CAN unlock via Livewire
        Livewire::actingAs($this->superAdmin)
            ->test(ScoringEngineCenter::class)
            ->set('selectedPeriodId', $period->id)
            ->call('openLockModal', 'unlock')
            ->set('lock_reason', 'Otorisasi khusus Super Admin untuk koreksi transaksi.')
            ->call('submitPeriodLockAction')
            ->assertHasNoErrors();

        $this->assertEquals(PeriodStatus::REOPENED, $period->fresh()->status);
    }
}
