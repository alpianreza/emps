<?php

namespace Tests\Feature;

use App\Modules\Governance\Models\AuditLog;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KpiSimplifiedProfileSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
        ]);
    }

    public function test_hrd_training_category_five_s_label_uses_5r(): void
    {
        $this->assertEquals('Budaya Kerja 5R', TrainingCategory::FIVE_S->label());
    }

    public function test_non_destructive_kpi_sync_aligns_legacy_profiles_preserves_v1_history_and_is_idempotent(): void
    {
        $kpi = app(KpiConfigurationService::class);
        $resolver = app(KpiRuntimeConfigResolver::class);

        $sewing = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        $admin = AssessmentProfile::query()->where('code', 'KPI-ADMINISTRATION')->firstOrFail();

        // Simulate legacy pre-simplification DB rows on KPI-SEWING & KPI-ADMINISTRATION:
        // legacy 5S codes, HSE-TRN/HSE-HZR, HSE-VIO=25%, and legacy SEW-SOP
        foreach ([$sewing, $admin] as $profile) {
            AssessmentIndicator::query()
                ->where('assessment_profile_id', $profile->id)
                ->where('code', '5R-RINGKAS')
                ->update(['code' => '5S-SEIRI', 'name' => 'Seiri (Ringkas)']);
            AssessmentIndicator::query()
                ->where('assessment_profile_id', $profile->id)
                ->where('code', 'HSE-CHK')
                ->update(['is_active' => false]);
            AssessmentIndicator::query()
                ->where('assessment_profile_id', $profile->id)
                ->where('code', 'HSE-VIO')
                ->update(['weight_pct' => '25.00']);

            $kpi->createIndicator($profile, [
                'source_module' => AssessmentSource::HSE,
                'code' => 'HSE-TRN',
                'name' => 'Safety Training (Legacy)',
                'data_source' => 'training_records',
                'weight_pct' => '10.00',
                'effective_date' => '2023-01-01',
                'is_active' => true,
            ], [
                'formula_type' => FormulaType::PERCENTAGE,
                'formula_expression' => '(completed / assigned) * 100',
                'parameters_json' => [],
                'effective_date' => '2023-01-01',
                'change_notes' => 'Legacy v1',
            ], null);

            $kpi->createIndicator($profile, [
                'source_module' => AssessmentSource::HSE,
                'code' => 'HSE-HZR',
                'name' => 'Hazard Reporting (Legacy)',
                'data_source' => 'safety_inspections',
                'weight_pct' => '10.00',
                'effective_date' => '2023-01-01',
                'is_active' => true,
            ], [
                'formula_type' => FormulaType::THRESHOLD,
                'formula_expression' => 'clamp(80 + (10 * r) - (25 * u), 0, 100)',
                'parameters_json' => [],
                'effective_date' => '2023-01-01',
                'change_notes' => 'Legacy v1',
            ], null);
        }

        $kpi->createIndicator($sewing, [
            'source_module' => AssessmentSource::PRODUCTION,
            'code' => 'SEW-SOP',
            'name' => 'SOP Compliance (Legacy)',
            'data_source' => 'production_records.sop_compliance_flag',
            'weight_pct' => '15.00',
            'effective_date' => '2023-01-01',
            'is_active' => true,
        ], [
            'formula_type' => FormulaType::PERCENTAGE,
            'formula_expression' => '(sop_compliant_days / total_observed_days) * 100',
            'parameters_json' => [],
            'effective_date' => '2023-01-01',
            'change_notes' => 'Legacy v1',
        ], null);

        $formulaCountBefore = AssessmentFormula::query()->count();
        $hrdBefore = AssessmentIndicator::query()
            ->where('source_module', 'hrd')
            ->orderBy('id')
            ->get(['id', 'code', 'weight_pct', 'is_active'])
            ->toArray();

        // 1. Dry-run MUST NOT mutate database
        $this->artisan('kpi:sync-simplified-5r', ['--dry-run' => true])
            ->assertSuccessful();

        $this->assertEquals(1, $sewing->fresh()->version);
        $this->assertEquals($formulaCountBefore, AssessmentFormula::query()->count());

        // 2. Real sync run
        $this->artisan('kpi:sync-simplified-5r')
            ->assertSuccessful();

        $sewingFresh = $sewing->fresh();
        $adminFresh = $admin->fresh();
        $this->assertEquals(2, $sewingFresh->version);
        $this->assertEquals(2, $adminFresh->version);

        // Verify ALL 5 non-HRD modules on KPI-SEWING now resolve strictly from DB profile (profile_canonical) with 100.00% weight sum!
        foreach ([
            AssessmentSource::PRODUCTION,
            AssessmentSource::QC,
            AssessmentSource::IE,
            AssessmentSource::HSE,
            AssessmentSource::FIVE_S,
        ] as $src) {
            $resolved = $resolver->resolveForModule($sewingFresh, $src, '2026-11-30');
            $this->assertTrue($resolved['is_valid'], "Expected valid resolved config for KPI-SEWING {$src->value}");
            $this->assertEquals('profile_canonical', $resolved['config_source'], "Expected profile_canonical for KPI-SEWING {$src->value}");
            $this->assertEquals('100.00', $resolved['weight_sum']);
        }

        // Verify KPI-ADMINISTRATION synced HSE + 5R while preserving support-specific ADM-* indicators untouched!
        foreach ([AssessmentSource::HSE, AssessmentSource::FIVE_S] as $src) {
            $resolved = $resolver->resolveForModule($adminFresh, $src, '2026-11-30');
            $this->assertTrue($resolved['is_valid']);
            $this->assertEquals('profile_canonical', $resolved['config_source']);
            $this->assertEquals('100.00', $resolved['weight_sum']);
        }
        $this->assertTrue(AssessmentIndicator::query()
            ->where('assessment_profile_id', $adminFresh->id)
            ->where('code', 'ADM-SLA')
            ->where('is_active', true)
            ->exists());

        // Verify ZERO rows deleted & legacy indicators preserved as inactive with intact v1 formulas
        $this->assertGreaterThanOrEqual($formulaCountBefore, AssessmentFormula::query()->count());
        foreach (['5S-SEIRI', 'HSE-TRN', 'HSE-HZR', 'SEW-SOP'] as $retiredCode) {
            $legacy = AssessmentIndicator::query()
                ->where('assessment_profile_id', $sewingFresh->id)
                ->where('code', $retiredCode)
                ->first();
            $this->assertNotNull($legacy, "Legacy indicator {$retiredCode} must NEVER be deleted");
            $this->assertFalse($legacy->is_active, "Legacy indicator {$retiredCode} must be deactivated");
            $this->assertGreaterThanOrEqual(1, $legacy->formulas()->count());
        }

        // Verify HRD indicators remain 100% untouched
        $hrdAfter = AssessmentIndicator::query()
            ->where('source_module', 'hrd')
            ->orderBy('id')
            ->get(['id', 'code', 'weight_pct', 'is_active'])
            ->toArray();
        $this->assertSame($hrdBefore, $hrdAfter);

        // Verify AuditLog recorded
        $this->assertTrue(AuditLog::query()->where('action', 'kpi_profile_simplified_synced')->exists());

        // 3. Re-running MUST be 100% idempotent (version does NOT bump to 3, 0 formulas added)
        $formulaCountAfterFirstSync = AssessmentFormula::query()->count();
        $this->artisan('kpi:sync-simplified-5r')
            ->assertSuccessful();

        $this->assertEquals(2, $sewing->fresh()->version);
        $this->assertEquals(2, $admin->fresh()->version);
        $this->assertEquals($formulaCountAfterFirstSync, AssessmentFormula::query()->count());
    }
}
