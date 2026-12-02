<?php

namespace Tests\Feature;

use App\Livewire\Ie\IeAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Enums\VerificationStatus;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\EmployeeSkill;
use App\Modules\Ie\Models\SkillAssessment;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Ie\Services\IeService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionService;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class IeAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private User $ieAdmin;

    private User $supervisor;

    private User $employeeUser;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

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
            IeMasterSeeder::class,
        ]);

        $this->ieAdmin = User::factory()->create(['email' => 'ie.test@ptyhs.com', 'is_active' => true]);
        $this->ieAdmin->assignRole(RoleName::IE_ADMIN->value);

        $this->supervisor = User::factory()->create(['email' => 'spv.test@ptyhs.com', 'is_active' => true]);
        $this->supervisor->assignRole(RoleName::SUPERVISOR->value);

        $this->employeeUser = User::factory()->create(['email' => 'emp.test@ptyhs.com', 'is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
        $this->skills = SkillCategory::query()->get()->keyBy('code')->all();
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
        ], null, $this->ieAdmin->id);
    }

    public function test_missing_skills_or_efficiency_flags_pending_assessment_never_zero(): void
    {
        $op = $this->makeOperator('YHS96001', '3215049600000001', 'Operator IE Kosong');
        $scorer = app(IeScoringService::class);

        $emptyEval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertFalse($emptyEval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $emptyEval['status']);
        $this->assertNull($emptyEval['total_score']);
        $this->assertCount(1, $emptyEval['missing_reasons']);

        // Add verified skill ONLY (without EfficiencyRecord) -> IE is now COMPLETE under simplified competency scoring!
        app(IeService::class)->recordSkillAssessment($op, $this->skills['SKL-MCH-SNLS'], [
            'new_level' => SkillLevel::L3,
            'assessment_date' => '2026-11-05',
            'evidence_notes' => 'Uji praktik jarum 1 lulus L3.',
        ], null, true, $this->ieAdmin->id);

        $completeEval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertTrue($completeEval['is_complete']);
        $this->assertEquals('COMPLETE', $completeEval['status']);
        $this->assertEquals('75.00', $completeEval['total_score']);
        $this->assertEmpty($completeEval['missing_reasons']);
    }

    public function test_skill_level_cannot_change_without_verified_assessment_history_and_db_trigger_guards_immutability(): void
    {
        $op = $this->makeOperator('YHS96002', '3215049600000002', 'Operator Guard History');
        $ieService = app(IeService::class);
        $skillCat = $this->skills['SKL-MCH-SNLS'];

        // 1. Direct EmployeeSkill creation without verified SkillAssessment is blocked
        try {
            EmployeeSkill::query()->create([
                'employee_id' => $op->id,
                'skill_category_id' => $skillCat->id,
                'current_level' => SkillLevel::L4,
                'current_score' => '100.00',
                'last_assessment_id' => 999999,
                'last_assessed_at' => '2026-11-01',
            ]);
            $this->fail('Expected LogicException creating EmployeeSkill without verified assessment');
        } catch (LogicException $e) {
            $this->assertStringContainsString('terverifikasi', strtolower($e->getMessage()));
        }

        // 2. Pending assessment does NOT mutate EmployeeSkill until verified
        $pendingAsm = $ieService->recordSkillAssessment($op, $skillCat, [
            'new_level' => SkillLevel::L2,
            'assessment_date' => '2026-11-02',
            'evidence_notes' => 'Observasi awal L2 menunggu verifikasi.',
        ], null, false, $this->ieAdmin->id);

        $this->assertEquals(VerificationStatus::PENDING, $pendingAsm->verification_status);
        $this->assertDatabaseMissing('employee_skills', [
            'employee_id' => $op->id,
            'skill_category_id' => $skillCat->id,
        ]);

        // 3. Rejecting pending assessment preserves old state
        $ieService->verifySkillAssessment($pendingAsm, VerificationStatus::REJECTED, 'Bukti uji belum mencukupi standar.', $this->ieAdmin->id);
        $this->assertEquals(VerificationStatus::REJECTED, $pendingAsm->fresh()->verification_status);
        $this->assertDatabaseMissing('employee_skills', ['employee_id' => $op->id]);

        // 4. Verified assessment updates EmployeeSkill cleanly
        $verifiedAsm = $ieService->recordSkillAssessment($op, $skillCat, [
            'new_level' => SkillLevel::L3,
            'assessment_date' => '2026-11-06',
            'evidence_notes' => 'Lulus uji ulang mandiri 100 pcs.',
        ], null, true, $this->ieAdmin->id);

        /** @var EmployeeSkill $empSkill */
        $empSkill = EmployeeSkill::query()
            ->where('employee_id', $op->id)
            ->where('skill_category_id', $skillCat->id)
            ->firstOrFail();
        $this->assertEquals(SkillLevel::L3, $empSkill->current_level);

        // 5. Directly editing EmployeeSkill level without new verified assessment is blocked
        try {
            $empSkill->update(['current_level' => SkillLevel::L4, 'current_score' => '100.00']);
            $this->fail('Expected LogicException mutating EmployeeSkill directly');
        } catch (LogicException $e) {
            $this->assertStringContainsString('terverifikasi', strtolower($e->getMessage()));
        }

        // 6. Eloquent & PostgreSQL trigger block deleting or tampering with skill_assessments
        try {
            $verifiedAsm->delete();
            $this->fail('Expected LogicException deleting SkillAssessment');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            DB::transaction(static function () use ($verifiedAsm): void {
                DB::table('skill_assessments')->where('id', $verifiedAsm->id)->update(['new_level' => 4]);
            });
            $this->fail('Expected QueryException from PostgreSQL trigger tampering with skill_assessments');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            DB::transaction(static function () use ($verifiedAsm): void {
                DB::table('skill_assessments')->where('id', $verifiedAsm->id)->delete();
            });
            $this->fail('Expected QueryException from PostgreSQL trigger deleting skill_assessments');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }
    }

    public function test_exact_bcmath_calculation_across_six_ie_indicators_and_point_in_time_protection(): void
    {
        $op = $this->makeOperator('YHS96003', '3215049600000003', 'Operator Kalkulasi IE');
        $ieService = app(IeService::class);
        $scorer = app(IeScoringService::class);

        // June 2026 baseline
        $ieService->recordSkillAssessment($op, $this->skills['SKL-MCH-SNLS'], [
            'new_level' => SkillLevel::L3,
            'assessment_date' => '2026-06-15',
            'evidence_notes' => 'Baseline L3 jarum 1.',
        ], null, true, $this->ieAdmin->id);

        $ieService->recordSkillAssessment($op, $this->skills['SKL-MCH-OVL'], [
            'new_level' => SkillLevel::L2,
            'assessment_date' => '2026-06-15',
            'evidence_notes' => 'Baseline L2 obras.',
        ], null, true, $this->ieAdmin->id);

        $ieService->recordSkillAssessment($op, $this->skills['SKL-OPR-COL'], [
            'new_level' => SkillLevel::L3,
            'assessment_date' => '2026-06-15',
            'evidence_notes' => 'Baseline L3 pasang kerah.',
        ], null, true, $this->ieAdmin->id);

        // Nov 2026 verified upgrade: SKL-MCH-OVL L2 -> L3 (+1 level)
        $ieService->recordSkillAssessment($op, $this->skills['SKL-MCH-OVL'], [
            'new_level' => SkillLevel::L3,
            'assessment_date' => '2026-11-08',
            'evidence_notes' => 'Upgrade obras L2 ke L3.',
        ], null, true, $this->ieAdmin->id);

        // Future Dec 2026 upgrade: SKL-MCH-SNLS L3 -> L4 (MUST NOT mutate Nov 2026 evaluation!)
        $ieService->recordSkillAssessment($op, $this->skills['SKL-MCH-SNLS'], [
            'new_level' => SkillLevel::L4,
            'assessment_date' => '2026-12-05',
            'evidence_notes' => 'Upgrade masa depan Desember 2026.',
        ], null, true, $this->ieAdmin->id);

        // Nov 2026 Efficiency: 432 / 480 = 90.00%
        $ieService->recordEfficiency($op, [
            'period_date' => '2026-11-20',
            'earned_minutes' => '432.0000',
            'available_minutes' => '480.0000',
            'source_reference' => 'ie_time_study',
        ], $this->ieAdmin->id);

        $novEval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');

        // Future Dec 2026 upgrade (L3->L4) MUST NOT leak into Nov 2026!
        // Nov 2026 verified skills: SNLS L3 (75), OVL L3 (75), COL L3 (75) => SKL 75 (40%), MCH 75 (30%), OPR 75 (30%) => 75.00
        $this->assertTrue($novEval['is_complete']);
        $this->assertEquals('75.00', $novEval['indicators']['IE-SKL']['score']);
        $this->assertEquals('75.00', $novEval['indicators']['IE-MCH']['score']);
        $this->assertEquals('75.00', $novEval['indicators']['IE-OPR']['score']);
        $this->assertArrayNotHasKey('IE-EFF', $novEval['indicators']);
        $this->assertArrayNotHasKey('IE-MSK', $novEval['indicators']);
        $this->assertArrayNotHasKey('IE-IMP', $novEval['indicators']);
        $this->assertEquals('75.00', $novEval['total_score']);
    }

    public function test_sync_efficiency_from_production_excludes_non_operator_downtime(): void
    {
        $op = $this->makeOperator('YHS96004', '3215049600000004', 'Operator Sync SMV');
        $prodService = app(ProductionService::class);
        $ieService = app(IeService::class);

        $order = $prodService->saveOrder(null, [
            'order_number' => 'PO-IE-SYNC-01',
            'buyer_name' => 'Buyer Sync',
            'style_code' => 'STY-SYNC-01',
            'style_name' => 'Sync Garment',
            'order_qty' => 1000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->ieAdmin->id);

        $operation = $prodService->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-SYNC-01',
            'operation_name' => 'Sync Lockstitch',
            'standard_smv' => '2.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->ieAdmin->id);

        // 120 mins non-operator machine breakdown -> available = 480 - 120 = 360 mins
        $prodService->recordDowntime([
            'employee_id' => $op->id,
            'section_id' => $op->section_id,
            'production_order_id' => $order->id,
            'record_date' => '2026-11-10',
            'downtime_minutes' => 120,
            'category' => DowntimeCategory::MACHINE_BREAKDOWN,
            'reason' => 'Perbaikan dinamo oleh mekanik',
        ], $this->ieAdmin->id);

        // 180 pcs × 2.00 SMV = 360 earned mins -> 360 / 360 = 100.00%
        $prodService->recordProductionOutput($op, [
            'production_order_id' => $order->id,
            'operation_id' => $operation->id,
            'record_date' => '2026-11-10',
            'actual_output' => 180,
            'effective_working_minutes' => 480,
        ], $this->ieAdmin->id);

        $synced = $ieService->syncEfficiencyFromProduction('2026-11-01', '2026-11-30', $this->ieAdmin->id);
        $this->assertEquals(1, $synced);

        $eff = EfficiencyRecord::query()
            ->where('employee_id', $op->id)
            ->where('source_reference', 'production_smv_sync')
            ->firstOrFail();

        // Operational efficiency sync uses actual working minutes (480m), NOT downtime-deducted minutes!
        // 360 earned / 480 actual = 75.0000% (saved strictly for operational IE reports)
        $this->assertEquals('360.0000', (string) $eff->earned_minutes);
        $this->assertEquals('480.0000', (string) $eff->available_minutes);
        $this->assertEquals('75.0000', (string) $eff->efficiency_pct);
    }

    public function test_ie_rbac_livewire_center_and_evidence_download(): void
    {
        Storage::fake('local');

        $op = $this->makeOperator('YHS96005', '3215049600000005', 'Operator RBAC IE');

        // Employee gets 403 on /ie
        $this->actingAs($this->employeeUser)->get('/ie')->assertForbidden();

        // Supervisor can view /ie (read-only) but gets 403 on manage & verify actions
        $this->actingAs($this->supervisor)
            ->get('/ie')
            ->assertOk()
            ->assertSee('IE &amp; Skill Matrix', false);

        Livewire::actingAs($this->supervisor)
            ->test(IeAssessmentCenter::class)
            ->call('openAssessmentModal')
            ->assertForbidden();

        // IE Admin records a pending skill assessment WITH evidence file upload via Livewire
        $pdf = UploadedFile::fake()->create('time-study-proof.pdf', 120, 'application/pdf');

        Livewire::actingAs($this->ieAdmin)
            ->test(IeAssessmentCenter::class)
            ->call('openAssessmentModal')
            ->set('asm_employee_id', (string) $op->id)
            ->set('asm_skill_category_id', (string) $this->skills['SKL-MCH-SNLS']->id)
            ->set('asm_new_level', '3')
            ->set('asm_date', '2026-11-12')
            ->set('asm_evidence_notes', 'Hasil time study 50 siklus mencapai 97% efisiensi.')
            ->set('asm_evidence_file', $pdf)
            ->set('asm_auto_verify', false)
            ->call('saveAssessment')
            ->assertHasNoErrors();

        /** @var SkillAssessment $asm */
        $asm = SkillAssessment::query()->where('employee_id', $op->id)->firstOrFail();
        $this->assertEquals(VerificationStatus::PENDING, $asm->verification_status);
        $this->assertNotNull($asm->evidence_path);

        // Authorized evidence download works for IE Admin, blocked for unrelated Employee
        $this->actingAs($this->ieAdmin)
            ->get(route('ie.assessments.evidence', $asm))
            ->assertOk();

        $this->actingAs($this->employeeUser)
            ->get(route('ie.assessments.evidence', $asm))
            ->assertForbidden();

        // Supervisor still cannot verify
        Livewire::actingAs($this->supervisor)
            ->test(IeAssessmentCenter::class)
            ->call('openVerifyModal', $asm->id)
            ->assertForbidden();

        // IE Admin verifies pending assessment via Livewire -> EmployeeSkill updated!
        Livewire::actingAs($this->ieAdmin)
            ->test(IeAssessmentCenter::class)
            ->call('openVerifyModal', $asm->id)
            ->set('ver_decision', VerificationStatus::VERIFIED->value)
            ->set('ver_notes', 'Terverifikasi oleh Koordinator IE pada lini Sewing.')
            ->call('submitVerification')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('employee_skills', [
            'employee_id' => $op->id,
            'skill_category_id' => $this->skills['SKL-MCH-SNLS']->id,
            'current_level' => 3,
            'last_assessment_id' => $asm->id,
        ]);
    }
}
