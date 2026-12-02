<?php

namespace Tests\Feature;

use App\Livewire\Kpi\KpiManager;
use App\Livewire\Organization\OrganizationManager;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Models\AssessmentWeight;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Organization\Services\OrganizationService;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class OrganizationAndKpiConfigurationTest extends TestCase
{
    use RefreshDatabase;

    private User $hrdManager;

    private User $hrdAdmin;

    private User $employeeUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
        ]);

        $this->hrdManager = User::factory()->create(['is_active' => true]);
        $this->hrdManager->assignRole(RoleName::HRD_MANAGER->value);

        $this->hrdAdmin = User::factory()->create(['is_active' => true]);
        $this->hrdAdmin->assignRole(RoleName::HRD_ADMIN->value);

        $this->employeeUser = User::factory()->create(['is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);
    }

    public function test_organization_crud_and_active_employee_deactivation_guard(): void
    {
        $this->actingAs($this->hrdManager);

        // Create Department, Section, Position, Work Location dynamically via Livewire
        Livewire::test(OrganizationManager::class)
            ->call('openDeptModal')
            ->set('dept_code', 'RND')
            ->set('dept_name', 'Research & Development')
            ->set('dept_description', 'Pengembangan material baru')
            ->call('saveDepartment')
            ->assertHasNoErrors();

        $rndDept = Department::query()->where('code', 'RND')->firstOrFail();

        Livewire::test(OrganizationManager::class)
            ->call('openSectionModal')
            ->set('sec_department_id', (string) $rndDept->id)
            ->set('sec_code', 'RND-FAB')
            ->set('sec_name', 'Fabric Lab')
            ->call('saveSection')
            ->assertHasNoErrors();

        $fabSec = Section::query()->where('code', 'RND-FAB')->firstOrFail();

        Livewire::test(OrganizationManager::class)
            ->call('openPositionModal')
            ->set('pos_department_id', (string) $rndDept->id)
            ->set('pos_section_id', (string) $fabSec->id)
            ->set('pos_code', 'POS-RND-ANL')
            ->set('pos_name', 'Fabric Lab Analyst')
            ->set('pos_level', 3)
            ->set('pos_job_family', 'qa')
            ->call('savePosition')
            ->assertHasNoErrors();

        $pos = Position::query()->where('code', 'POS-RND-ANL')->firstOrFail();
        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        // Assign an active employee to RND -> deactivating RND must fail
        app(EmployeeService::class)->createEmployee([
            'employee_code' => 'EMP-RND-001',
            'nik' => '3215049999880001',
            'full_name' => 'Test Analyst',
            'gender' => 'L',
            'join_date' => '2026-01-01',
            'department_id' => $rndDept->id,
            'section_id' => $fabSec->id,
            'position_id' => $pos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        $orgService = app(OrganizationService::class);
        try {
            $orgService->toggleDepartmentStatus($rndDept, 'Coba nonaktifkan departemen berpenghuni', $this->hrdManager->id);
            $this->fail('Expected ValidationException when deactivating department with active employees');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('department', $e->errors());
        }

        // Prevent self-parent circular hierarchy
        try {
            $orgService->saveDepartment($rndDept, [
                'code' => 'RND',
                'name' => 'Research & Development',
                'parent_id' => $rndDept->id,
            ], 'Tes circular', $this->hrdManager->id);
            $this->fail('Expected ValidationException for circular parent department');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_id', $e->errors());
        }

        $this->assertTrue(AuditLog::query()->where('action', 'department_created')->where('auditable_id', $rndDept->id)->exists());
    }

    public function test_all_sixteen_garment_department_kpi_templates_are_seeded_with_exact_100_percent_weights(): void
    {
        $requiredFamilies = [
            'cutting', 'sewing', 'finishing', 'packing', 'embroidery', 'printing',
            'warehouse', 'maintenance', 'ppic', 'sample_room', 'qa', 'laundry',
            'purchasing', 'engineering', 'utility', 'administration',
        ];

        foreach ($requiredFamilies as $family) {
            $profile = AssessmentProfile::query()
                ->with(['activeWeights', 'activeIndicators.currentFormula'])
                ->where('job_family', $family)
                ->first();

            $this->assertNotNull($profile, "Missing KPI template for job_family: {$family}");
            $this->assertEquals('100.00', $profile->activeWeightSum(), "Weights for {$family} must total 100.00%");
            $this->assertGreaterThanOrEqual(19, $profile->activeIndicators->count(), "Expected complete indicators for {$family}");

            foreach ($profile->activeIndicators as $indicator) {
                $this->assertNotNull($indicator->currentFormula, "Indicator {$indicator->code} missing current formula");
                $this->assertEquals(1, $indicator->currentFormula->version);
            }
        }
    }

    public function test_source_weight_updates_enforce_exact_100_percent_and_preserve_historical_versions(): void
    {
        $kpiService = app(KpiConfigurationService::class);
        $sewingProfile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        // Invalid sum (95%) must be rejected
        try {
            $kpiService->updateSourceWeights($sewingProfile, [
                'hrd' => ['weight_pct' => '20.00', 'is_required' => true],
                'production' => ['weight_pct' => '25.00', 'is_required' => true],
                'qc' => ['weight_pct' => '20.00', 'is_required' => true],
                'ie' => ['weight_pct' => '15.00', 'is_required' => true],
                'hse' => ['weight_pct' => '10.00', 'is_required' => true],
                'five_s' => ['weight_pct' => '5.00', 'is_required' => true],
            ], '2026-06-01', 'Bobot tidak valid', $this->hrdManager->id);
            $this->fail('Expected ValidationException when weight sum != 100.00%');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('weights', $e->errors());
        }

        // Valid sum (100.00%) publishes version 2 without losing version 1
        $newVersion = $kpiService->updateSourceWeights($sewingProfile, [
            'hrd' => ['weight_pct' => '15.00', 'is_required' => true],
            'production' => ['weight_pct' => '30.00', 'is_required' => true],
            'qc' => ['weight_pct' => '25.00', 'is_required' => true],
            'ie' => ['weight_pct' => '15.00', 'is_required' => true],
            'hse' => ['weight_pct' => '7.50', 'is_required' => true],
            'five_s' => ['weight_pct' => '7.50', 'is_required' => true],
        ], '2026-06-01', 'Peningkatan fokus kualitas & output semester 2 2026', $this->hrdManager->id);

        $this->assertEquals(2, $newVersion);
        $this->assertEquals('100.00', $sewingProfile->fresh('activeWeights')->activeWeightSum());

        // Historical resolution: 2025 uses v1 (Production 25%), late 2026 uses v2 (Production 30%)
        $weights2025 = $sewingProfile->resolveWeightsAt('2025-11-15');
        $weights2026 = $sewingProfile->resolveWeightsAt('2026-08-15');

        $this->assertEquals('25.00', (string) $weights2025->firstWhere('source_module.value', 'production')->weight_pct);
        $this->assertEquals('30.00', (string) $weights2026->firstWhere('source_module.value', 'production')->weight_pct);
    }

    public function test_formula_version_history_is_immutable_and_protects_historical_periods(): void
    {
        $kpiService = app(KpiConfigurationService::class);
        $sewingProfile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        /** @var AssessmentIndicator $defectInd */
        $defectInd = AssessmentIndicator::query()
            ->where('assessment_profile_id', $sewingProfile->id)
            ->where('code', 'SEW-DEF')
            ->firstOrFail();

        /** @var AssessmentFormula $v1 */
        $v1 = $defectInd->currentFormula()->firstOrFail();

        // Publish v2 effective 2026-01-01
        $v2 = $kpiService->publishFormulaVersion($defectInd, [
            'formula_type' => FormulaType::DEFECT_RATE,
            'formula_expression' => 'max(0, 100 - (operator_defect_qty / inspection_qty * 100 * 15))',
            'parameters_json' => ['penalty_multiplier' => 15, 'operator_only' => true],
            'effective_date' => '2026-01-01',
            'change_notes' => 'Pengetatan standar buyer ekspor mulai Januari 2026',
        ], $this->hrdManager->id);

        $this->assertEquals(2, $v2->version);
        $this->assertEquals(2, $defectInd->fresh()->version);

        // Historical lookup returns v1 in 2025 and v2 in 2026
        $resolved2025 = $defectInd->resolveFormulaAt('2025-12-31');
        $resolved2026 = $defectInd->resolveFormulaAt('2026-02-01');

        $this->assertEquals(1, $resolved2025?->version);
        $this->assertEquals(12, $resolved2025?->parameters_json['penalty_multiplier']);
        $this->assertEquals(2, $resolved2026?->version);
        $this->assertEquals(15, $resolved2026?->parameters_json['penalty_multiplier']);

        // Backdating v3 earlier than v2 effective date (2026-01-01) must fail
        try {
            $kpiService->publishFormulaVersion($defectInd, [
                'formula_type' => FormulaType::DEFECT_RATE,
                'formula_expression' => 'max(0, 100 - (operator_defect_qty / inspection_qty * 100 * 5))',
                'effective_date' => '2025-06-01',
                'change_notes' => 'Backdate ilegal',
            ], $this->hrdManager->id);
            $this->fail('Expected ValidationException on backdated formula version');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('effective_date', $e->errors());
        }

        // Eloquent & PostgreSQL DB triggers block deleting or modifying historical formula & weight rows
        try {
            $v1->fresh()->delete();
            $this->fail('Expected LogicException deleting AssessmentFormula');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            DB::transaction(static function () use ($v1): void {
                DB::table('assessment_formulas')
                    ->where('id', $v1->id)
                    ->update(['formula_expression' => '100']);
            });
            $this->fail('Expected QueryException from PostgreSQL trigger updating assessment_formulas');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        /** @var AssessmentWeight $weightRow */
        $weightRow = $sewingProfile->activeWeights()->firstOrFail();
        try {
            DB::transaction(static function () use ($weightRow): void {
                DB::table('assessment_weights')
                    ->where('id', $weightRow->id)
                    ->update(['weight_pct' => 99.00]);
            });
            $this->fail('Expected QueryException from PostgreSQL trigger updating assessment_weights');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }
    }

    public function test_employee_movement_resolves_historical_kpi_profile_across_departments(): void
    {
        $empService = app(EmployeeService::class);
        $kpiService = app(KpiConfigurationService::class);

        $prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $cutSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $cutPos = Position::query()->where('code', 'POS-CUT-OP')->firstOrFail();
        $sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $employee = $empService->createEmployee([
            'employee_code' => 'EMP-KPI-RES',
            'nik' => '3215048888770001',
            'full_name' => 'Rina Mutasi',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $prodDept->id,
            'section_id' => $cutSec->id,
            'position_id' => $cutPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        $empService->recordMovement($employee, [
            'movement_type' => MovementType::TRANSFER,
            'effective_date' => '2025-01-01',
            'to_department_id' => $prodDept->id,
            'to_section_id' => $sewSec->id,
            'to_position_id' => $sewPos->id,
            'reason' => 'Transfer ke lini jahit',
        ], $this->hrdManager->id);

        $profileIn2024 = $kpiService->resolveProfileForEmployeeAt($employee->fresh(), '2024-08-15');
        $profileIn2025 = $kpiService->resolveProfileForEmployeeAt($employee->fresh(), '2025-08-15');

        $this->assertEquals('KPI-CUTTING', $profileIn2024?->code);
        $this->assertEquals('KPI-SEWING', $profileIn2025?->code);
    }

    public function test_rbac_guards_and_livewire_kpi_manager_flows(): void
    {
        // Employee role cannot access organization or KPI configuration
        $this->actingAs($this->employeeUser)->get('/organization')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/kpi')->assertForbidden();

        // HRD Admin can view KPI (read-only) but cannot manage formulas
        $this->actingAs($this->hrdAdmin)->get('/kpi')->assertOk();
        $sewingProfile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        $indicator = $sewingProfile->indicators()->firstOrFail();

        Livewire::actingAs($this->hrdAdmin)
            ->test(KpiManager::class)
            ->call('openFormulaModal', $indicator->id)
            ->assertForbidden();

        // HRD Manager can view & publish a new formula version via Livewire
        $this->actingAs($this->hrdManager)->get('/organization')->assertOk()
            ->assertSee('Struktur Organisasi')
            ->assertDontSee('Bagian / Section')
            ->assertDontSee('Lokasi Kerja');
        $this->actingAs($this->hrdManager)->get('/kpi')->assertOk()->assertSee('Konfigurasi KPI');

        Livewire::actingAs($this->hrdManager)
            ->test(KpiManager::class)
            ->call('selectProfile', $sewingProfile->id)
            ->call('openFormulaModal', $indicator->id)
            ->set('new_formula_expression', '(actual_output / adjusted_target) * 100')
            ->set('new_parameters_json', '{"cap_max": 105}')
            ->set('new_formula_effective_date', '2026-07-01')
            ->set('new_formula_change_notes', 'Kalibrasi cap maksimum produksi')
            ->call('publishNewFormula')
            ->assertHasNoErrors();

        $this->assertEquals(2, $indicator->fresh()->version);
    }

    public function test_kpi_manager_hides_archived_legacy_indicators_by_default_and_uses_evidence_based_rule_builder(): void
    {
        $kpi = app(KpiConfigurationService::class);
        $sewingProfile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        // Simulate retired legacy v1 indicators archived via kpi:sync-simplified-5r
        $legacyFiveS = $kpi->createIndicator($sewingProfile, [
            'source_module' => AssessmentSource::FIVE_S,
            'code' => '5S-SEIRI',
            'name' => 'Seiri Legacy',
            'data_source' => 'five_s_audits + audit_findings',
            'weight_pct' => '20.00',
            'effective_date' => '2023-01-01',
            'is_active' => false,
        ], [
            'formula_type' => FormulaType::PERCENTAGE,
            'formula_expression' => 'avg(seiri_score)',
            'parameters_json' => [],
            'effective_date' => '2023-01-01',
            'change_notes' => 'Legacy v1',
        ], $this->hrdManager->id);

        $legacyHse = $kpi->createIndicator($sewingProfile, [
            'source_module' => AssessmentSource::HSE,
            'code' => 'HSE-HZR',
            'name' => 'Hazard Reporting Legacy',
            'data_source' => 'safety_inspections',
            'weight_pct' => '10.00',
            'effective_date' => '2023-01-01',
            'is_active' => false,
        ], [
            'formula_type' => FormulaType::THRESHOLD,
            'formula_expression' => 'clamp(80 + (10 * r), 0, 100)',
            'parameters_json' => [],
            'effective_date' => '2023-01-01',
            'change_notes' => 'Legacy v1',
        ], $this->hrdManager->id);

        $sewDef = AssessmentIndicator::query()
            ->where('assessment_profile_id', $sewingProfile->id)
            ->where('code', 'SEW-DEF')
            ->firstOrFail();

        $sewEff = AssessmentIndicator::query()
            ->where('assessment_profile_id', $sewingProfile->id)
            ->where('code', 'SEW-EFF')
            ->firstOrFail();

        // 1. By default, retired/inactive indicators MUST NOT clutter the active list,
        //    and counts reflect active indicators only (25 active on KPI-SEWING, 2 archived).
        $component = Livewire::actingAs($this->hrdManager)
            ->test(KpiManager::class)
            ->call('selectProfile', $sewingProfile->id)
            ->assertSee('25 Indikator Aktif')
            ->assertSee('Arsip Lama (2)')
            ->assertSee('5R-RINGKAS')
            ->assertSee('Checklist Keselamatan Kerja (6 Item Terverifikasi)')
            ->assertSee('Log Pelanggaran K3 Terverifikasi')
            ->assertSee('Catatan Rework & Hasil Inspeksi QC')
            ->assertDontSee('5S-SEIRI')
            ->assertDontSee('HSE-HZR')
            ->assertViewHas('unbalancedModules', []);

        // 2. Toggling showArchivedIndicators reveals retired indicators clearly labeled as Arsip Nonaktif
        $component
            ->set('showArchivedIndicators', true)
            ->assertSee('Arsip Indikator Nonaktif (2)')
            ->assertSee('5S-SEIRI')
            ->assertSee('HSE-HZR');

        // 3. Visual Rule Builder for defect_rate & productivity MUST NOT contain obsolete operator-blame or downtime checkboxes
        $component
            ->call('openFormulaModal', $sewDef->id)
            ->assertDontSee('Hanya cacat akibat kelalaian operator')
            ->set('rule_penalty_multiplier', '15')
            ->assertSet('new_parameters_json', json_encode(['penalty_multiplier' => 15], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        $component
            ->call('openFormulaModal', $sewEff->id)
            ->assertDontSee('Downtime mesin/listrik/bahan tidak memotong skor')
            ->set('rule_cap_max', '105')
            ->assertSet('new_parameters_json', json_encode(['cap_max' => 105], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // 4. Support weight preset keeps every positive-weight source required (no P1 optional>0% trap)
        $component
            ->call('openWeightModal')
            ->call('applyWeightPreset', 'support')
            ->assertSet('weightInputs.ie.weight_pct', '5.00')
            ->assertSet('weightInputs.ie.is_required', true);

        // 5. Legacy records remain preserved non-destructively in DB
        $this->assertNotNull($legacyFiveS->fresh());
        $this->assertNotNull($legacyHse->fresh());
    }
}
