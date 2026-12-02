<?php

namespace Tests\Feature;

use App\Livewire\PermanentEmployment\PermanentRecommendationCenter;
use App\Models\User;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\PermanentEmployment\Enums\ManagementDecision;
use App\Modules\PermanentEmployment\Enums\ScoreCategory;
use App\Modules\PermanentEmployment\Enums\SystemRecommendation;
use App\Modules\PermanentEmployment\Services\EmployeeRankingService;
use App\Modules\PermanentEmployment\Services\PermanentRecommendationService;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class PermanentRecommendationAndRankingTest extends TestCase
{
    use RefreshDatabase;

    private User $management;

    private User $hrdManager;

    private User $employeeUser;

    private Department $prodDept;

    private Section $sewSec;

    private Section $cutSec;

    private Position $sewPos;

    private Position $cutPos;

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
        ]);

        $this->management = User::factory()->create(['email' => 'mgmt.p10@ptyhs.com', 'is_active' => true]);
        $this->management->assignRole(RoleName::MANAGEMENT->value);

        $this->hrdManager = User::factory()->create(['email' => 'hrd.p10@ptyhs.com', 'is_active' => true]);
        $this->hrdManager->assignRole(RoleName::HRD_MANAGER->value);

        $this->employeeUser = User::factory()->create(['email' => 'emp.p10@ptyhs.com', 'is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->cutSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->cutPos = Position::query()->where('code', 'POS-CUT-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $this->period = app(AutomatedScoringEngine::class)->createPeriod([
            'code' => 'PER-P10-2026',
            'name' => 'Periode Uji Phase 10',
            'period_type' => PeriodType::MONTHLY,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->hrdManager->id);
    }

    private function makePkwt(string $code, string $nik, string $name, string $joinDate = '2024-01-01', bool $cutting = false): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => $name,
            'gender' => 'P',
            'join_date' => $joinDate,
            'department_id' => $this->prodDept->id,
            'section_id' => $cutting ? $this->cutSec->id : $this->sewSec->id,
            'position_id' => $cutting ? $this->cutPos->id : $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'contract_start' => $joinDate,
            'contract_end' => '2026-12-31',
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => strtolower($code).'@ptyhs.com',
        ], null, $this->hrdManager->id);
    }

    private function giveCompleteScore(Employee $emp, string $score): void
    {
        app(AutomatedScoringEngine::class)->archiveVerifiedHistoricalResult($emp, $this->period, [
            'hrd' => $score,
            'production' => $score,
            'qc' => $score,
            'ie' => $score,
            'hse' => $score,
            'five_s' => $score,
        ], 'Skor uji Phase 10', $this->hrdManager->id);

        app(HistoricalPerformanceService::class)->syncEmployeeHistory($emp, $this->hrdManager->id, false);
    }

    public function test_all_six_score_bands_and_separate_eligibility_gate_rules(): void
    {
        // Verify exact 6 score category boundaries
        $this->assertEquals(ScoreCategory::OUTSTANDING, ScoreCategory::fromScore('95.00'));
        $this->assertEquals(ScoreCategory::PRIORITY_RECOMMENDED, ScoreCategory::fromScore('94.99'));
        $this->assertEquals(ScoreCategory::PRIORITY_RECOMMENDED, ScoreCategory::fromScore('90.00'));
        $this->assertEquals(ScoreCategory::RECOMMENDED, ScoreCategory::fromScore('85.00'));
        $this->assertEquals(ScoreCategory::CONSIDERATION, ScoreCategory::fromScore('80.00'));
        $this->assertEquals(ScoreCategory::FURTHER_EVALUATION, ScoreCategory::fromScore('70.00'));
        $this->assertEquals(ScoreCategory::NOT_RECOMMENDED, ScoreCategory::fromScore('69.99'));
        $this->assertEquals(ScoreCategory::PENDING_DATA, ScoreCategory::fromScore(null));

        $recService = app(PermanentRecommendationService::class);

        // 1. Incomplete data -> BLOCKED
        $empPending = $this->makePkwt('YHS91001', '3215049100000001', 'Kandidat Incomplete');
        $recPending = $recService->evaluateEmployeeForPeriod($empPending, $this->period, $this->hrdManager->id);
        $this->assertFalse($recPending->is_data_complete);
        $this->assertFalse($recPending->eligibility_passed);
        $this->assertEquals(SystemRecommendation::BLOCKED_INCOMPLETE_DATA, $recPending->system_recommendation);

        // 2. High score (96.00 Outstanding) but short tenure (11m < 24m) -> Score Category = OUTSTANDING, Eligibility Gate = FAILED!
        $empShort = $this->makePkwt('YHS91002', '3215049100000002', 'Kandidat Masa Kerja Pendek', '2025-12-15');
        $this->giveCompleteScore($empShort, '96.00');
        $recShort = $recService->evaluateEmployeeForPeriod($empShort, $this->period, $this->hrdManager->id);
        $this->assertEquals(ScoreCategory::OUTSTANDING, $recShort->score_category);
        $this->assertFalse($recShort->eligibility_passed);
        $this->assertEquals(SystemRecommendation::RECOMMEND_WITH_REVIEW, $recShort->system_recommendation);

        // 3. High score (96.00) + 34m tenure + active SP2 -> Score Category = OUTSTANDING, Eligibility Gate = FAILED!
        $empSp2 = $this->makePkwt('YHS91003', '3215049100000003', 'Kandidat SP2 Aktif', '2024-01-01');
        $this->giveCompleteScore($empSp2, '96.00');
        DisciplinaryRecord::query()->create([
            'employee_id' => $empSp2->id,
            'letter_type' => DisciplinaryLetterType::SP2,
            'letter_number' => 'SP2-TEST-001',
            'issued_date' => '2026-09-01',
            'valid_until' => '2027-03-01',
            'violation_category' => 'Disiplin Kerja',
            'description' => 'SP2 aktif untuk uji Eligibility Gate.',
            'status' => DisciplinaryStatus::ACTIVE,
            'issued_by' => $this->hrdManager->id,
        ]);
        $recSp2 = $recService->evaluateEmployeeForPeriod($empSp2, $this->period, $this->hrdManager->id);
        $this->assertEquals(ScoreCategory::OUTSTANDING, $recSp2->score_category);
        $this->assertFalse($recSp2->eligibility_passed);
        $this->assertNotEquals(SystemRecommendation::RECOMMEND_PERMANENT, $recSp2->system_recommendation);

        // 4. Clean eligible candidate (96.00, 34m tenure, no SP2/critical HSE) -> ELIGIBLE!
        $empOk = $this->makePkwt('YHS91004', '3215049100000004', 'Kandidat Layak Penuh', '2024-01-01');
        $this->giveCompleteScore($empOk, '96.00');
        $recOk = $recService->evaluateEmployeeForPeriod($empOk, $this->period, $this->hrdManager->id);
        $this->assertTrue($recOk->is_data_complete);
        $this->assertTrue($recOk->eligibility_passed);
        $this->assertEquals(ScoreCategory::OUTSTANDING, $recOk->score_category);
        $this->assertEquals(SystemRecommendation::RECOMMEND_PERMANENT, $recOk->system_recommendation);
    }

    public function test_management_decision_blocks_incomplete_approval_and_executes_atomic_pkwtt_conversion(): void
    {
        $recService = app(PermanentRecommendationService::class);

        // Blocked candidate cannot be approved for permanent employment
        $empInc = $this->makePkwt('YHS91005', '3215049100000005', 'Kandidat Diblokir');
        $recInc = $recService->evaluateEmployeeForPeriod($empInc, $this->period, $this->hrdManager->id);

        try {
            $recService->recordManagementDecision($recInc, ManagementDecision::APPROVED_PERMANENT, 'Coba setujui meski data kurang.', null, true, $this->management->id);
            $this->fail('Expected ValidationException approving incomplete candidate');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('management_decision', $e->errors());
        }

        // Eligible candidate approved with atomic PKWTT conversion
        $empOk = $this->makePkwt('YHS91006', '3215049100000006', 'Kandidat Konversi PKWTT');
        $this->giveCompleteScore($empOk, '93.50');
        $recOk = $recService->evaluateEmployeeForPeriod($empOk, $this->period, $this->hrdManager->id);

        $decided = $recService->recordManagementDecision(
            $recOk,
            ManagementDecision::APPROVED_PERMANENT,
            'Disetujui penuh berdasarkan performa konsisten Priority Recommended.',
            'SK-PKWTT-2026-099',
            true,
            $this->management->id
        );

        $this->assertEquals(ManagementDecision::APPROVED_PERMANENT, $decided->management_decision);
        $this->assertEquals('SK-PKWTT-2026-099', $decided->decree_number);
        $this->assertEquals(EmploymentType::PKWTT, $empOk->fresh()->employment_type);
        $this->assertDatabaseHas('employee_movements', [
            'employee_id' => $empOk->id,
            'movement_type' => MovementType::KARTAP_CONVERSION->value,
            'decree_number' => 'SK-PKWTT-2026-099',
        ]);
        $this->assertDatabaseHas('employee_contracts', [
            'employee_id' => $empOk->id,
            'contract_type' => ContractType::PKWTT->value,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'permanent_recommendation_decided']);

        // Deleting recommendation throws LogicException
        try {
            $decided->delete();
            $this->fail('Expected LogicException deleting PermanentRecommendation');
        } catch (LogicException $e) {
            $this->assertStringContainsString('tidak boleh dihapus', strtolower($e->getMessage()));
        }
    }

    public function test_peer_group_ranking_separates_pending_employees_and_computes_exact_gap_and_ties(): void
    {
        $sewA = $this->makePkwt('YHS91007', '3215049100000007', 'Sewing A');
        $sewB = $this->makePkwt('YHS91008', '3215049100000008', 'Sewing B');
        $sewPending = $this->makePkwt('YHS91009', '3215049100000009', 'Sewing Pending');
        $cutTop = $this->makePkwt('YHS91010', '3215049100000010', 'Cutting Top', '2024-01-01', true);

        $this->giveCompleteScore($sewA, '95.00');
        $this->giveCompleteScore($sewB, '85.00');
        $this->giveCompleteScore($cutTop, '98.00');
        // Generate PENDING ASSESSMENT result for sewPending via real engine
        app(AutomatedScoringEngine::class)->calculateEmployeeForPeriod($sewPending, $this->period, null, $this->hrdManager->id, false);

        $rankService = app(EmployeeRankingService::class);

        // Company-wide ranking: 3 ranked + 1 unranked pending
        $company = $rankService->rankPeers($this->period);
        $this->assertEquals(3, $company['peer_count']);
        $this->assertEquals(1, $company['pending_count']);
        $this->assertEquals('92.67', $company['peer_average']);
        $this->assertEquals('YHS91010', $company['ranked'][0]['employee']->employee_code);
        $this->assertEquals(1, $company['ranked'][0]['rank']);
        $this->assertEquals('YHS91009', $company['unranked_pending'][0]['employee']->employee_code);

        // Section-scoped fair peer ranking (PROD-SEW only)
        $sewingPeers = $rankService->rankPeers($this->period, ['section_id' => $this->sewSec->id]);
        $this->assertEquals(2, $sewingPeers['peer_count']);
        $this->assertEquals(1, $sewingPeers['pending_count']);
        $this->assertEquals('90.00', $sewingPeers['peer_average']);
        $this->assertEquals('YHS91007', $sewingPeers['ranked'][0]['employee']->employee_code);
        $this->assertEquals('5.00', $sewingPeers['ranked'][0]['gap_to_average']);
        $this->assertEquals('-5.00', $sewingPeers['ranked'][1]['gap_to_average']);
    }

    public function test_permanent_recommendations_and_ranking_rbac_and_zero_forbidden_kartap_text(): void
    {
        $emp = $this->makePkwt('YHS91011', '3215049100000011', 'Kandidat RBAC Phase 10');
        $this->giveCompleteScore($emp, '91.00');
        $rec = app(PermanentRecommendationService::class)->evaluateEmployeeForPeriod($emp, $this->period, $this->hrdManager->id);

        // Employee forbidden on both routes
        $this->actingAs($this->employeeUser)->get('/permanent-recommendations')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/ranking')->assertForbidden();

        // HRD Manager can view & review, but CANNOT make final Management Decision (403)
        $this->actingAs($this->hrdManager)->get('/permanent-recommendations')->assertOk();
        Livewire::actingAs($this->hrdManager)
            ->test(PermanentRecommendationCenter::class)
            ->call('openDecisionModal', $rec->id)
            ->assertForbidden();

        // Management can view both pages (with ZERO forbidden 'kartap' text!) and submit decision via Livewire
        $recResponse = $this->actingAs($this->management)->get('/permanent-recommendations')->assertOk();
        $rankResponse = $this->actingAs($this->management)->get('/ranking')->assertOk();

        $this->assertStringNotContainsString('kartap', strtolower($recResponse->getContent()));
        $this->assertStringNotContainsString('kartap', strtolower($rankResponse->getContent()));

        Livewire::actingAs($this->management)
            ->test(PermanentRecommendationCenter::class)
            ->call('openDecisionModal', $rec->id)
            ->set('dec_decision', ManagementDecision::EXTEND_CONTRACT->value)
            ->set('dec_notes', 'Diperpanjang 6 bulan untuk observasi posisi baru.')
            ->call('submitDecision')
            ->assertHasNoErrors();

        $this->assertEquals(ManagementDecision::EXTEND_CONTRACT, $rec->fresh()->management_decision);
    }
}
