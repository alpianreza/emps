<?php

namespace Tests\Feature;

use App\Livewire\Historical\HistoricalPerformanceCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Historical\Enums\TrendDirection;
use App\Modules\Historical\Models\EmployeePerformanceHistory;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class HistoricalPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $hrdManager;

    private User $supervisor;

    private User $employeeUser;

    private Department $prodDept;

    private Section $cutSec;

    private Section $sewSec;

    private Position $cutPos;

    private Position $sewPos;

    private Position $sewSrPos;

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

        $this->hrdManager = User::factory()->create(['email' => 'hrd.hist@ptyhs.com', 'is_active' => true]);
        $this->hrdManager->assignRole(RoleName::HRD_MANAGER->value);

        $this->supervisor = User::factory()->create(['email' => 'spv.hist@ptyhs.com', 'is_active' => true]);
        $this->supervisor->assignRole(RoleName::SUPERVISOR->value);

        $this->employeeUser = User::factory()->create(['email' => 'emp.hist@ptyhs.com', 'is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->cutSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->cutPos = Position::query()->where('code', 'POS-CUT-OP')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->sewSrPos = Position::query()->where('code', 'POS-SEW-SR')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    private function makeOperator(string $code, string $nik, string $name, string $joinDate = '2023-01-01'): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => $name,
            'gender' => 'P',
            'join_date' => $joinDate,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => strtolower($code).'@ptyhs.com',
        ], null, $this->hrdManager->id);
    }

    private function archiveUniformYear(Employee $emp, int $year, string $score): void
    {
        $engine = app(AutomatedScoringEngine::class);
        $code = "PER-HIST-{$year}";
        $period = AssessmentPeriod::query()->where('code', $code)->first() ?? $engine->createPeriod([
            'code' => $code,
            'name' => "Periode Tahunan {$year}",
            'period_type' => PeriodType::ANNUAL,
            'start_date' => "{$year}-01-01",
            'end_date' => "{$year}-12-31",
        ], $this->hrdManager->id);

        $engine->archiveVerifiedHistoricalResult($emp, $period, [
            'hrd' => $score,
            'production' => $score,
            'qc' => $score,
            'ie' => $score,
            'hse' => $score,
            'five_s' => $score,
        ], "Arsip tahun {$year}", $this->hrdManager->id);
    }

    public function test_three_year_and_four_year_weighting_applies_exact_50_30_20_bcmath(): void
    {
        $service = app(HistoricalPerformanceService::class);

        // 1. 3-Year Employee: 2024=80 (20%), 2025=85 (30%), 2026=95 (50%) -> 16 + 25.5 + 47.5 = 89.00
        $op3 = $this->makeOperator('YHS99001', '3215049900000001', 'Operator 3 Tahun');
        $this->archiveUniformYear($op3, 2024, '80.00');
        $this->archiveUniformYear($op3, 2025, '85.00');
        $this->archiveUniformYear($op3, 2026, '95.00');

        $sum3 = $service->syncEmployeeHistory($op3, $this->hrdManager->id);
        $this->assertTrue($sum3['has_history']);
        $this->assertEquals(3, $sum3['years_count']);
        $this->assertEquals('89.00', $sum3['cumulative_score']);
        $this->assertEquals(TrendDirection::IMPROVING, $sum3['trend_direction']);
        $this->assertEquals('15.00', $sum3['trend_delta']);
        $this->assertEquals('20.00', $sum3['timeline'][0]['applied_weight_pct']);
        $this->assertEquals('30.00', $sum3['timeline'][1]['applied_weight_pct']);
        $this->assertEquals('50.00', $sum3['timeline'][2]['applied_weight_pct']);

        // 2. 4-Year Employee: 2023=70 (10%), 2024=80 (10%), 2025=90 (30%), 2026=96 (50%) -> 7 + 8 + 27 + 48 = 90.00
        $op4 = $this->makeOperator('YHS99002', '3215049900000002', 'Operator 4 Tahun');
        $this->archiveUniformYear($op4, 2023, '70.00');
        $this->archiveUniformYear($op4, 2024, '80.00');
        $this->archiveUniformYear($op4, 2025, '90.00');
        $this->archiveUniformYear($op4, 2026, '96.00');

        $sum4 = $service->syncEmployeeHistory($op4, $this->hrdManager->id);
        $this->assertEquals(4, $sum4['years_count']);
        $this->assertEquals('90.00', $sum4['cumulative_score']);
        $this->assertEquals('10.00', $sum4['timeline'][0]['applied_weight_pct']);
        $this->assertEquals('10.00', $sum4['timeline'][1]['applied_weight_pct']);
        $this->assertEquals('30.00', $sum4['timeline'][2]['applied_weight_pct']);
        $this->assertEquals('50.00', $sum4['timeline'][3]['applied_weight_pct']);
    }

    public function test_short_tenure_auto_normalizes_two_year_62_5_37_5_and_one_year_100_percent(): void
    {
        $service = app(HistoricalPerformanceService::class);

        // 2-Year Employee: 2025=80 (37.50%), 2026=88 (62.50%) -> 30 + 55 = 85.00
        $op2 = $this->makeOperator('YHS99003', '3215049900000003', 'Operator 2 Tahun', '2025-01-01');
        $this->archiveUniformYear($op2, 2025, '80.00');
        $this->archiveUniformYear($op2, 2026, '88.00');

        $sum2 = $service->syncEmployeeHistory($op2, $this->hrdManager->id);
        $this->assertEquals(2, $sum2['years_count']);
        $this->assertEquals('37.50', $sum2['timeline'][0]['applied_weight_pct']);
        $this->assertEquals('62.50', $sum2['timeline'][1]['applied_weight_pct']);
        $this->assertEquals('85.00', $sum2['cumulative_score']);
        $this->assertEquals(TrendDirection::IMPROVING, $sum2['trend_direction']);

        // Declining 2-Year Employee: 2025=90, 2026=82 -> delta -8.00 (DECLINING)
        $opDec = $this->makeOperator('YHS99004', '3215049900000004', 'Operator Menurun', '2025-01-01');
        $this->archiveUniformYear($opDec, 2025, '90.00');
        $this->archiveUniformYear($opDec, 2026, '82.00');

        $sumDec = $service->syncEmployeeHistory($opDec, $this->hrdManager->id);
        $this->assertEquals(TrendDirection::DECLINING, $sumDec['trend_direction']);
        $this->assertEquals('-8.00', $sumDec['trend_delta']);

        // 1-Year Employee: 2026=91.50 (100.00%)
        $op1 = $this->makeOperator('YHS99005', '3215049900000005', 'Operator 1 Tahun', '2026-01-01');
        $this->archiveUniformYear($op1, 2026, '91.50');

        $sum1 = $service->syncEmployeeHistory($op1, $this->hrdManager->id);
        $this->assertEquals('100.00', $sum1['timeline'][0]['applied_weight_pct']);
        $this->assertEquals('91.50', $sum1['cumulative_score']);
        $this->assertEquals(TrendDirection::INSUFFICIENT_DATA, $sum1['trend_direction']);
    }

    public function test_historical_performance_preserves_cross_department_movements_and_kpi_profiles_per_year(): void
    {
        $empService = app(EmployeeService::class);
        $histService = app(HistoricalPerformanceService::class);

        $emp = $empService->createEmployee([
            'employee_code' => 'YHS99006',
            'nik' => '3215049900000006',
            'full_name' => 'Mutasi Lintas Tahun',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->cutSec->id,
            'position_id' => $this->cutPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'mutasi.hist@ptyhs.com',
        ], null, $this->hrdManager->id);

        $empService->recordMovement($emp, [
            'movement_type' => MovementType::TRANSFER,
            'effective_date' => '2025-01-01',
            'to_department_id' => $this->prodDept->id,
            'to_section_id' => $this->sewSec->id,
            'to_position_id' => $this->sewPos->id,
            'reason' => 'Transfer Cutting ke Sewing tahun 2025',
        ], $this->hrdManager->id);

        $empService->recordMovement($emp, [
            'movement_type' => MovementType::PROMOTION,
            'effective_date' => '2026-01-01',
            'to_department_id' => $this->prodDept->id,
            'to_section_id' => $this->sewSec->id,
            'to_position_id' => $this->sewSrPos->id,
            'reason' => 'Promosi Senior Operator Sewing tahun 2026',
        ], $this->hrdManager->id);

        $this->archiveUniformYear($emp->fresh(), 2024, '82.00');
        $this->archiveUniformYear($emp->fresh(), 2025, '88.00');
        $this->archiveUniformYear($emp->fresh(), 2026, '94.00');

        $summary = $histService->syncEmployeeHistory($emp->fresh(), $this->hrdManager->id);

        $this->assertEquals('KPI-CUTTING', $summary['timeline'][0]['positions_held'][0]['kpi_profile']);
        $this->assertEquals('KPI-SEWING', $summary['timeline'][1]['positions_held'][0]['kpi_profile']);
        $this->assertEquals('KPI-SEWING', $summary['timeline'][2]['positions_held'][0]['kpi_profile']);

        // Immutability guard blocks deleting historical rows
        $row = EmployeePerformanceHistory::query()->where('employee_id', $emp->id)->firstOrFail();
        try {
            $row->delete();
            $this->fail('Expected LogicException deleting EmployeePerformanceHistory');
        } catch (LogicException $e) {
            $this->assertStringContainsString('tidak boleh dihapus', strtolower($e->getMessage()));
        }
    }

    public function test_historical_performance_rbac_and_livewire_center(): void
    {
        $op = $this->makeOperator('YHS99007', '3215049900000007', 'Operator RBAC Histori');
        $this->archiveUniformYear($op, 2025, '84.00');
        $this->archiveUniformYear($op, 2026, '92.00');

        $this->actingAs($this->employeeUser)->get('/historical-performance')->assertForbidden();

        $this->actingAs($this->supervisor)
            ->get('/historical-performance')
            ->assertOk()
            ->assertSee('Histori Performa Multi-Tahun');

        Livewire::actingAs($this->supervisor)
            ->test(HistoricalPerformanceCenter::class)
            ->call('syncAllHistory')
            ->assertForbidden();

        Livewire::actingAs($this->hrdManager)
            ->test(HistoricalPerformanceCenter::class)
            ->call('syncAllHistory')
            ->assertHasNoErrors()
            ->call('openTimeline', $op->id)
            ->assertSee('89.00');
    }
}
