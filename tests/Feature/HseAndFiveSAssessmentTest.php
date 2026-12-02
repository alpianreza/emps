<?php

namespace Tests\Feature;

use App\Livewire\FiveS\FiveSAssessmentCenter;
use App\Livewire\Hse\HseAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FindingStatus;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationStatus;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class HseAndFiveSAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private User $hseOfficer;

    private User $fiveSAuditor;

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
        ]);

        $this->hseOfficer = User::factory()->create(['email' => 'hse.test@ptyhs.com', 'is_active' => true]);
        $this->hseOfficer->assignRole(RoleName::HSE_OFFICER->value);

        $this->fiveSAuditor = User::factory()->create(['email' => 'fives.test@ptyhs.com', 'is_active' => true]);
        $this->fiveSAuditor->assignRole(RoleName::FIVE_S_AUDITOR->value);

        $this->supervisor = User::factory()->create(['email' => 'spv.hse@ptyhs.com', 'is_active' => true]);
        $this->supervisor->assignRole(RoleName::SUPERVISOR->value);

        $this->employeeUser = User::factory()->create(['email' => 'emp.hse@ptyhs.com', 'is_active' => true]);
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
        ], null, $this->hseOfficer->id);
    }

    public function test_area_only_hse_and_5s_audits_never_satisfy_or_penalize_individual_employees(): void
    {
        $op = $this->makeOperator('YHS97001', '3215049700000001', 'Operator Bebas Penalti Area');
        $hseService = app(HseService::class);
        $fiveSService = app(FiveSService::class);

        // Failing AREA-ONLY HSE inspection in operator's exact section
        $hseService->recordInspection([
            'inspection_date' => '2026-11-05',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'attribution_scope' => AttributionScope::AREA_ONLY,
            'ppe_compliant' => false,
            'safety_sop_compliant' => false,
            'findings' => 'Temuan area umum lorong sewing.',
        ], [
            'ppe_worn' => false,
            'machine_guard' => false,
            'safety_sop' => false,
            'cable_electrical' => false,
            'ergonomic_posture' => false,
            'emergency_access' => false,
        ], null, $this->hseOfficer->id);

        // Failing AREA-ONLY 5S audit (0% across all pillars) in operator's exact section
        $allFalse = [];
        foreach (FiveSPillar::cases() as $p) {
            foreach (array_keys($p->checklistItems()) as $k) {
                $allFalse[$p->value][$k] = false;
            }
        }
        $fiveSService->recordAudit([
            'audit_date' => '2026-11-05',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'attribution_scope' => AttributionScope::AREA_ONLY,
            'findings_summary' => 'Audit area umum buruk — bukan kesalahan individu.',
        ], $allFalse, [], null, $this->fiveSAuditor->id);

        // Operator with only area audits MUST stay PENDING ASSESSMENT (never penalized, never 0)
        $hsePending = app(HseScoringService::class)->evaluate($op, '2026-11-01', '2026-11-30');
        $fiveSPending = app(FiveSScoringService::class)->evaluate($op, '2026-11-01', '2026-11-30');

        $this->assertFalse($hsePending['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $hsePending['status']);
        $this->assertNull($hsePending['total_score']);

        $this->assertFalse($fiveSPending['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $fiveSPending['status']);
        $this->assertNull($fiveSPending['total_score']);

        // Now record clean INDIVIDUAL inspections -> must score 100.00 completely unaffected by failing area audits
        $hseService->recordInspection([
            'employee_id' => $op->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'ppe_compliant' => true,
            'safety_sop_compliant' => true,
            'hazard_reported_count' => 2,
        ], HseService::defaultChecklist(true, true), null, $this->hseOfficer->id);

        $fiveSService->recordAudit([
            'employee_id' => $op->id,
            'audit_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], FiveSPillar::allPassedChecklist(), [], null, $this->fiveSAuditor->id);

        $hseComplete = app(HseScoringService::class)->evaluate($op, '2026-11-01', '2026-11-30');
        $fiveSComplete = app(FiveSScoringService::class)->evaluate($op, '2026-11-01', '2026-11-30');

        $this->assertTrue($hseComplete['is_complete']);
        $this->assertEquals('100.00', $hseComplete['total_score']);

        $this->assertTrue($fiveSComplete['is_complete']);
        $this->assertEquals('100.00', $fiveSComplete['total_score']);
    }

    public function test_hse_exact_bcmath_calculation_across_five_indicators_and_violation_review_recovery(): void
    {
        $op = $this->makeOperator('YHS97002', '3215049700000002', 'Operator Kalkulasi HSE');
        $hseService = app(HseService::class);
        $scorer = app(HseScoringService::class);

        // 2 Individual inspections: 1 PPE ok + 1 PPE fail = 50%, 2/2 SOP ok = 100%, 1 hazard reported -> HZD = 90.00
        $hseService->recordInspection([
            'employee_id' => $op->id,
            'inspection_date' => '2026-11-05',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'ppe_compliant' => true,
            'safety_sop_compliant' => true,
            'hazard_reported_count' => 1,
        ], HseService::defaultChecklist(true, true), null, $this->hseOfficer->id);

        $hseService->recordInspection([
            'employee_id' => $op->id,
            'inspection_date' => '2026-11-12',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'ppe_compliant' => false,
            'safety_sop_compliant' => true,
            'hazard_reported_count' => 0,
        ], HseService::defaultChecklist(false, true), null, $this->hseOfficer->id);

        // 1 completed + 1 assigned mandatory HSE training = 50.00%
        TrainingRecord::query()->create([
            'employee_id' => $op->id,
            'training_code' => 'TRN-HSE-01',
            'training_name' => 'K3 Dasar Garment',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-10-10',
            'completed_date' => '2026-10-10',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::COMPLETED,
            'score' => 95.00,
        ]);

        TrainingRecord::query()->create([
            'employee_id' => $op->id,
            'training_code' => 'TRN-HSE-02',
            'training_name' => 'Simulasi APAR',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-11-15',
            'completed_date' => null,
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::ASSIGNED,
        ]);

        // 1 Verified Major violation (-25) + 1 Unverified Reported Critical (-50, must NOT apply yet!)
        $verifiedVio = $hseService->recordViolation($op, [
            'violation_date' => '2026-11-12',
            'violation_type' => ViolationType::SAFETY_SOP,
            'severity' => ViolationSeverity::MAJOR,
            'description' => 'Melepas pelindung jarum mesin saat operasi.',
        ], null, true, $this->hseOfficer->id);

        $hseService->recordViolation($op, [
            'violation_date' => '2026-11-14',
            'violation_type' => ViolationType::UNSAFE_ACT,
            'severity' => ViolationSeverity::CRITICAL,
            'description' => 'Laporan belum terverifikasi.',
        ], null, false, $this->hseOfficer->id);

        $before = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertEquals('50.00', $before['indicators']['HSE-PPE']['score']);
        $this->assertEquals('100.00', $before['indicators']['HSE-SOP']['score']);
        // 2 inspections: Insp1 = 6/6 (100.00%), Insp2 = 5/6 (83.33%) -> avg HSE-CHK = 91.67
        $this->assertEquals('91.67', $before['indicators']['HSE-CHK']['score']);
        $this->assertEquals('75.00', $before['indicators']['HSE-VIO']['score']);
        $this->assertArrayNotHasKey('HSE-TRN', $before['indicators']);
        $this->assertArrayNotHasKey('HSE-HZD', $before['indicators']);
        // 15.00 + 25.00 + 22.9175 + 15.00 = 77.92
        $this->assertEquals('77.92', $before['total_score']);

        // Dismiss verified violation -> score automatically recovers by +5.00 to 82.92
        $hseService->reviewViolation($verifiedVio, ViolationStatus::DISMISSED, 'Ternyata pelindung jarum sedang dilepas mekanik saat perbaikan.', $this->hseOfficer->id);

        $after = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertEquals('100.00', $after['indicators']['HSE-VIO']['score']);
        $this->assertEquals('82.92', $after['total_score']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hse_violation_dismissed']);
    }

    public function test_five_s_objective_20_item_checklist_bcmath_calculation_and_finding_lifecycle(): void
    {
        $op = $this->makeOperator('YHS97003', '3215049700000003', 'Operator Kalkulasi 5S');
        $fiveSService = app(FiveSService::class);
        $scorer = app(FiveSScoringService::class);

        $checklist = [];
        foreach (FiveSPillar::cases() as $p) {
            foreach (array_keys($p->checklistItems()) as $k) {
                $checklist[$p->value][$k] = true;
            }
        }
        // Seiri: 4/4 (100), Seiton: 3/4 (75), Seiso: 2/4 (50), Seiketsu: 4/4 (100), Shitsuke: 3/4 (75) -> Avg = 80.00
        $checklist['seiton']['wip_aligned'] = false;
        $checklist['seiso']['machine_clean'] = false;
        $checklist['seiso']['floor_clean'] = false;
        $checklist['shitsuke']['daily_habit'] = false;

        $audit = $fiveSService->recordAudit([
            'employee_id' => $op->id,
            'audit_date' => '2026-11-11',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'findings_summary' => 'Perlu perbaikan kerapihan WIP & kebersihan lantai.',
        ], $checklist, [
            [
                'pillar' => FiveSPillar::SEISO,
                'finding_description' => 'Sisa potongan benang di bawah meja mesin.',
                'corrective_action' => 'Bersihkan area mesin setiap pergantian shift.',
                'due_date' => '2026-11-20',
            ],
        ], null, $this->fiveSAuditor->id);

        $eval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('100.00', $eval['indicators']['5R-RINGKAS']['score']);
        $this->assertEquals('75.00', $eval['indicators']['5R-RAPI']['score']);
        $this->assertEquals('50.00', $eval['indicators']['5R-RESIK']['score']);
        $this->assertEquals('100.00', $eval['indicators']['5R-RAWAT']['score']);
        $this->assertEquals('75.00', $eval['indicators']['5R-RAJIN']['score']);
        $this->assertEquals('80.00', $eval['total_score']);
        $this->assertEquals(1, $eval['metrics']['open_findings_count']);
        $this->assertTrue($eval['metrics']['findings_penalty_excluded_from_score']);

        $finding = $audit->findings->firstOrFail();
        $fiveSService->updateFindingStatus($finding, FindingStatus::CLOSED, 'Sudah dibersihkan dan diverifikasi auditor.', $this->fiveSAuditor->id);

        $evalAfter = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertEquals(0, $evalAfter['metrics']['open_findings_count']);
        $this->assertEquals(1, $evalAfter['metrics']['closed_findings_count']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'five_s_finding_updated']);
    }

    public function test_hse_and_five_s_immutability_guards_block_deletes(): void
    {
        $op = $this->makeOperator('YHS97004', '3215049700000004', 'Operator Immutability K3 5S');

        $insp = app(HseService::class)->recordInspection([
            'employee_id' => $op->id,
            'inspection_date' => '2026-11-08',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], HseService::defaultChecklist(), null, $this->hseOfficer->id);

        $vio = app(HseService::class)->recordViolation($op, [
            'violation_date' => '2026-11-08',
            'violation_type' => ViolationType::PPE,
            'severity' => ViolationSeverity::MINOR,
            'description' => 'Tes immutability pelanggaran.',
        ], null, true, $this->hseOfficer->id);

        $audit = app(FiveSService::class)->recordAudit([
            'employee_id' => $op->id,
            'audit_date' => '2026-11-08',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], FiveSPillar::allPassedChecklist(), [[
            'pillar' => FiveSPillar::SEIRI,
            'finding_description' => 'Tes immutability temuan.',
            'corrective_action' => 'Rapikan segera.',
        ]], null, $this->fiveSAuditor->id);

        $finding = $audit->findings->firstOrFail();

        foreach ([$insp, $vio, $audit, $finding] as $model) {
            try {
                $model->delete();
                $this->fail('Expected LogicException deleting '.get_class($model));
            } catch (LogicException $e) {
                $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
            }
        }
    }

    public function test_hse_and_five_s_rbac_livewire_flows_and_evidence_downloads(): void
    {
        Storage::fake('local');

        $op = $this->makeOperator('YHS97005', '3215049700000005', 'Operator RBAC HSE 5S');

        // Employee forbidden on both /hse and /five-s
        $this->actingAs($this->employeeUser)->get('/hse')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/five-s')->assertForbidden();

        // Cross-role isolation: HSE Officer cannot access /five-s; 5S Auditor cannot access /hse
        $this->actingAs($this->hseOfficer)->get('/five-s')->assertForbidden();
        $this->actingAs($this->fiveSAuditor)->get('/hse')->assertForbidden();

        // Supervisor read-only on both
        $this->actingAs($this->supervisor)->get('/hse')->assertOk();
        $this->actingAs($this->supervisor)->get('/five-s')->assertOk();

        Livewire::actingAs($this->supervisor)
            ->test(HseAssessmentCenter::class)
            ->call('openInspectionModal')
            ->assertForbidden();

        Livewire::actingAs($this->supervisor)
            ->test(FiveSAssessmentCenter::class)
            ->call('openAuditModal')
            ->assertForbidden();

        // HSE Officer records inspection with evidence via Livewire
        $hseEvidence = UploadedFile::fake()->create('hse-photo.jpg', 80, 'image/jpeg');
        Livewire::actingAs($this->hseOfficer)
            ->test(HseAssessmentCenter::class)
            ->call('openInspectionModal')
            ->set('insp_scope', AttributionScope::INDIVIDUAL->value)
            ->set('insp_employee_id', (string) $op->id)
            ->set('insp_date', '2026-11-15')
            ->set('insp_ppe_compliant', true)
            ->set('insp_sop_compliant', true)
            ->set('insp_evidence_file', $hseEvidence)
            ->call('saveInspection')
            ->assertHasNoErrors();

        $insp = SafetyInspection::query()->where('employee_id', $op->id)->firstOrFail();
        $this->actingAs($this->hseOfficer)->get(route('hse.inspections.evidence', $insp))->assertOk();
        $this->actingAs($this->employeeUser)->get(route('hse.inspections.evidence', $insp))->assertForbidden();

        // 5S Auditor records 5S audit with evidence via Livewire
        $fiveSEvidence = UploadedFile::fake()->create('5s-audit.jpg', 80, 'image/jpeg');
        Livewire::actingAs($this->fiveSAuditor)
            ->test(FiveSAssessmentCenter::class)
            ->call('openAuditModal')
            ->set('aud_scope', AttributionScope::INDIVIDUAL->value)
            ->set('aud_employee_id', (string) $op->id)
            ->set('aud_date', '2026-11-15')
            ->set('aud_evidence_file', $fiveSEvidence)
            ->call('saveAudit')
            ->assertHasNoErrors();

        $audit = FiveSAudit::query()->where('employee_id', $op->id)->firstOrFail();
        $this->actingAs($this->fiveSAuditor)->get(route('five-s.audits.evidence', $audit))->assertOk();
        $this->actingAs($this->employeeUser)->get(route('five-s.audits.evidence', $audit))->assertForbidden();
    }
}
