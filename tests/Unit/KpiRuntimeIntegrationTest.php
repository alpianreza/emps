<?php

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Hse\Services\HseService;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Enums\FormulaType;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use App\Modules\Kpi\Services\KpiSafeFormulaEvaluator;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Qc\Services\QcService;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class KpiRuntimeIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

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
        ]);

        SystemSetting::setBoolean('enable_smv_module', true);

        $this->admin = User::factory()->create(['email' => 'kpi.unit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    private function makeEmployee(string $code, string $nik): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'Unit KPI '.$code,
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

    public function test_safe_formula_evaluator_evaluates_whitelisted_bcmath_and_blocks_injection(): void
    {
        $evaluator = new KpiSafeFormulaEvaluator;

        // Standard whitelisted arithmetic & functions
        $qcScore = $evaluator->evaluate(
            'max(0, 100 - ((weighted_defect / inspected_qty) * 100 * penalty_multiplier))',
            ['weighted_defect' => 10, 'inspected_qty' => 300, 'penalty_multiplier' => 12]
        );
        $this->assertEquals('60.00', number_format((float) $qcScore, 2, '.', ''));

        $clamped = $evaluator->evaluate('clamp(80 + (10 * r) - (25 * u), 0, 100)', ['r' => 5, 'u' => 0]);
        $this->assertEquals('100.00', number_format((float) $clamped, 2, '.', ''));

        $rounded = $evaluator->evaluate('round(abs(-12.345), 2)');
        $this->assertEquals('12.35', $rounded);

        // Division by zero safely yields 0.00000000 (never throws PHP DivisionByZeroError)
        $this->assertEquals('0.00000000', $evaluator->evaluate('10 / 0'));

        // Dangerous/non-whitelisted expressions MUST be rejected (zero eval!)
        $forbiddenExpressions = [
            'system("id")',
            'eval("1+1")',
            'shell_exec("whoami")',
            'phpinfo()',
            '1 + ; exit()',
            'foo(10)',
            '$GLOBALS["x"]',
        ];

        foreach ($forbiddenExpressions as $bad) {
            $threw = false;
            try {
                $evaluator->evaluate($bad, []);
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Forbidden expression should be rejected: {$bad}");
        }
    }

    public function test_kpi_configuration_service_blocks_unsafe_formula_publication(): void
    {
        $kpi = app(KpiConfigurationService::class);
        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        $indicator = $profile->indicators()->firstOrFail();

        try {
            $kpi->publishFormulaVersion($indicator, [
                'formula_type' => FormulaType::DEFECT_RATE,
                'formula_expression' => 'exec("rm -rf /")',
                'effective_date' => '2026-12-01',
                'change_notes' => 'Injection attempt',
            ], $this->admin->id);
            $this->fail('Expected ValidationException for unsafe formula expression.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('formula_expression', $e->errors());
        }
    }

    public function test_profile_indicator_weight_changes_dynamically_change_runtime_scoring(): void
    {
        $emp = $this->makeEmployee('UKPI001', '3215048800000001');
        $fiveSService = app(FiveSService::class);
        $scorer = app(FiveSScoringService::class);
        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        // Seiri=0%, Seiton=100%, Seiso=100%, Seiketsu=100%, Shitsuke=100%
        $checklist = FiveSPillar::allPassedChecklist();
        $checklist['seiri'] = [
            'no_unused_items' => false,
            'reject_bin_clear' => false,
            'tools_essential_only' => false,
            'aisle_clear' => false,
        ];
        $fiveSService->recordAudit([
            'employee_id' => $emp->id,
            'audit_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], $checklist, [], null, $this->admin->id);

        // Default weights (20/20/20/20/20) -> 80.00
        $defaultEval = $scorer->evaluate($emp, '2026-11-01', '2026-11-30', $profile);
        $this->assertEquals('80.00', $defaultEval['total_score']);

        // Update KPI profile weights: Ringkas=50%, others=12.50% (sum=100.00%) -> expected score = 50.00!
        $kpi = app(KpiConfigurationService::class);
        $ringkas = AssessmentIndicator::query()->where('assessment_profile_id', $profile->id)->where('code', '5R-RINGKAS')->firstOrFail();
        $kpi->updateIndicatorMetadata($ringkas, ['weight_pct' => '50.00'], 'Bobot Ringkas dinaikkan 50%', $this->admin->id);
        foreach (['5R-RAPI', '5R-RESIK', '5R-RAWAT', '5R-RAJIN'] as $code) {
            $ind = AssessmentIndicator::query()->where('assessment_profile_id', $profile->id)->where('code', $code)->firstOrFail();
            $kpi->updateIndicatorMetadata($ind, ['weight_pct' => '12.50'], 'Penyesuaian bobot 5R', $this->admin->id);
        }

        $updatedEval = $scorer->evaluate($emp, '2026-11-01', '2026-11-30', $profile->fresh());
        $this->assertTrue($updatedEval['is_complete']);
        $this->assertEquals('50.00', $updatedEval['indicators']['5R-RINGKAS']['weight_pct']);
        $this->assertEquals('50.00', $updatedEval['total_score']);
        $this->assertEquals('profile', $updatedEval['executed_formulas']['5R-RINGKAS']['config_source']);
        $this->assertEquals('50.00', $updatedEval['executed_formulas']['5R-RINGKAS']['weight_pct']);
    }

    public function test_formula_version_effective_date_controls_qc_penalty_multiplier_at_period_end(): void
    {
        $emp = $this->makeEmployee('UKPI002', '3215048800000002');
        $prodService = app(ProductionService::class);
        $qcService = app(QcService::class);
        $qcScorer = app(QcScoringService::class);
        $kpi = app(KpiConfigurationService::class);

        $order = $prodService->saveOrder(null, [
            'order_number' => 'PO-KPI-UNIT-01',
            'buyer_name' => 'Buyer KPI',
            'style_code' => 'ST-KPI-01',
            'style_name' => 'Polo KPI',
            'order_qty' => 500,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-10-01',
            'due_date' => '2026-12-31',
        ], $this->admin->id);

        $op = $prodService->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-KPI-U1',
            'operation_name' => 'Op KPI Unit',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->admin->id);

        $catMajor = DefectCategory::query()->where('code', 'DEF-BRK')->firstOrFail(); // 1.0x
        $rcaOp = DefectRootCause::query()->where('code', 'RCA-OP')->firstOrFail();

        // 2 defects out of 100 inspected -> 2.00% weighted defect rate
        // v1 (multiplier=12): 100 - 24 = 76.00; v2 effective 2026-12-01 (multiplier=15): 100 - 30 = 70.00
        $qcService->recordInspection($emp, [
            'production_order_id' => $order->id,
            'operation_id' => $op->id,
            'inspection_date' => '2026-11-15',
            'inspection_qty' => 100,
        ], [[
            'defect_category_id' => $catMajor->id,
            'root_cause_id' => $rcaOp->id,
            'defect_qty' => 2,
            'rework_qty' => 0,
        ]], $this->admin->id);

        $qcService->recordInspection($emp, [
            'production_order_id' => $order->id,
            'operation_id' => $op->id,
            'inspection_date' => '2026-12-15',
            'inspection_qty' => 100,
        ], [[
            'defect_category_id' => $catMajor->id,
            'root_cause_id' => $rcaOp->id,
            'defect_qty' => 2,
            'rework_qty' => 0,
        ]], $this->admin->id);

        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();
        $sewDefInd = AssessmentIndicator::query()
            ->where('assessment_profile_id', $profile->id)
            ->where('code', 'SEW-DEF')
            ->firstOrFail();

        $kpi->publishFormulaVersion($sewDefInd, [
            'formula_type' => FormulaType::DEFECT_RATE,
            'formula_expression' => 'max(0, 100 - ((weighted_operator_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))',
            'parameters_json' => ['penalty_multiplier' => 15, 'operator_only' => true],
            'effective_date' => '2026-12-01',
            'change_notes' => 'Kebijakan QC ketat efektif Desember 2026',
        ], $this->admin->id);

        // Nov 2026 MUST still execute v1 (multiplier=12 -> 76.00)
        $novEval = $qcScorer->evaluate($emp, '2026-11-01', '2026-11-30', $profile->fresh());
        $this->assertEquals('76.00', $novEval['indicators']['QC-DEF']['score']);
        $this->assertEquals(12, $novEval['executed_formulas']['QC-DEF']['parameters']['penalty_multiplier']);

        // Dec 2026 MUST execute v2 (multiplier=15 -> 70.00)
        $decEval = $qcScorer->evaluate($emp, '2026-12-01', '2026-12-31', $profile->fresh());
        $this->assertEquals('70.00', $decEval['indicators']['QC-DEF']['score']);
        $this->assertEquals(15, $decEval['executed_formulas']['QC-DEF']['parameters']['penalty_multiplier']);
        $this->assertEquals(2, $decEval['executed_formulas']['QC-DEF']['version']);
    }

    public function test_invalid_module_indicator_weight_sum_blocks_scoring_explicitly(): void
    {
        $emp = $this->makeEmployee('UKPI003', '3215048800000003');
        $profile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        app(HseService::class)->recordInspection([
            'employee_id' => $emp->id,
            'inspection_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], HseService::defaultChecklist(), null, $this->admin->id);

        // Corrupt HSE-PPE weight from 30.00 to 50.00 -> sum becomes 120.00% != 100.00%
        AssessmentIndicator::query()
            ->where('assessment_profile_id', $profile->id)
            ->where('code', 'HSE-PPE')
            ->update(['weight_pct' => '50.00']);

        $resolver = app(KpiRuntimeConfigResolver::class);
        $cfg = $resolver->resolveForModule($profile->fresh(), AssessmentSource::HSE, '2026-11-30');
        $this->assertFalse($cfg['is_valid']);
        $this->assertEquals('120.00', $cfg['weight_sum']);

        $eval = app(HseScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30', $profile->fresh());
        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('INVALID KPI CONFIGURATION', $eval['status']);
        $this->assertNull($eval['total_score']);
    }
}
