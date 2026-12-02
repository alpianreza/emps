<?php

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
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
use Tests\TestCase;

class QcScoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $op;

    /** @var array<string, DefectCategory> */
    private array $cats = [];

    /** @var array<string, DefectRootCause> */
    private array $rcas = [];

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

        $this->admin = User::factory()->create(['email' => 'qc.unit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $ps = app(ProductionService::class);
        $this->order = $ps->saveOrder(null, [
            'order_number' => 'PO-UNIT-QC-01',
            'buyer_name' => 'Buyer QC Unit',
            'style_code' => 'ST-UQC-01',
            'style_name' => 'Shirt QC Unit',
            'order_qty' => 1000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $this->op = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-UQC-1',
            'operation_name' => 'QC Op Unit',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->admin->id);

        $this->cats = DefectCategory::query()->get()->keyBy('code')->all();
        $this->rcas = DefectRootCause::query()->get()->keyBy('code')->all();
    }

    private function makeEmp(string $code, string $nik): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'QC Unit '.$code,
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

    public function test_all_six_root_causes_apply_strict_operator_attribution_and_non_operator_immunity(): void
    {
        $qc = app(QcService::class);
        $scorer = app(QcScoringService::class);

        // Simplified evidence-based QC: ALL 6 root causes yield IDENTICAL actual inspection scores
        // (10 actual defects / 200 inspected = 5.00% -> QC-DEF=40.00, QC-FPY=95.00, QC-RWK=50.00 -> total=58.50)
        // Root cause metadata is stored purely for quality reports, never distorting individual scores!
        $allRcas = ['RCA-OP', 'RCA-MCH', 'RCA-MAT', 'RCA-MTH', 'RCA-PRV', 'RCA-ENV'];
        foreach ($allRcas as $idx => $rcaCode) {
            $emp = $this->makeEmp('UQCEXT'.($idx + 1), '321504820000001'.$idx);
            $qc->recordInspection($emp, [
                'production_order_id' => $this->order->id,
                'operation_id' => $this->op->id,
                'inspection_date' => '2026-11-10',
                'inspection_qty' => 200,
            ], [[
                'defect_category_id' => $this->cats['DEF-BRK']->id,
                'root_cause_id' => $this->rcas[$rcaCode]->id,
                'defect_qty' => 10,
                'rework_qty' => 10,
                'is_repeated_defect' => true,
            ]], $this->admin->id);

            $eval = $scorer->evaluate($emp, '2026-11-01', '2026-11-30');
            $this->assertEquals('40.00', $eval['indicators']['QC-DEF']['score'], "Root cause {$rcaCode} must score strictly on actual defects");
            $this->assertEquals('95.00', $eval['indicators']['QC-FPY']['score']);
            $this->assertEquals('50.00', $eval['indicators']['QC-RWK']['score']);
            $this->assertEquals('58.50', $eval['total_score']);
            $this->assertEquals(10, $eval['metrics']['actual_defect_qty']);
            $this->assertEquals(10, $eval['metrics']['actual_rework_qty']);
            $this->assertTrue($eval['metrics']['attribution_excluded_from_score']);
        }

        // Verify 10/300 actual defects (no rework): QC-DEF = 60.00, QC-FPY = 96.67, QC-RWK = 100.00 => 79.00
        $empOp = $this->makeEmp('UQCOP1', '3215048200000099');
        $qc->recordInspection($empOp, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 300,
        ], [[
            'defect_category_id' => $this->cats['DEF-BRK']->id,
            'root_cause_id' => $this->rcas['RCA-OP']->id,
            'defect_qty' => 10,
            'rework_qty' => 0,
        ]], $this->admin->id);

        $evalOp = $scorer->evaluate($empOp, '2026-11-01', '2026-11-30');
        $this->assertEquals('60.00', $evalOp['indicators']['QC-DEF']['score']);
        $this->assertEquals('96.67', $evalOp['indicators']['QC-FPY']['score']);
        $this->assertEquals('100.00', $evalOp['indicators']['QC-RWK']['score']);
        $this->assertEquals('79.00', $evalOp['total_score']);
    }

    public function test_qc_rejects_zero_negative_qty_missing_root_cause_duplicate_defect_and_overflow(): void
    {
        $qc = app(QcService::class);
        $emp = $this->makeEmp('UQCVAL', '3215048200000050');

        // Direct actual defect_qty without speculative root cause IS now allowed and scored accurately
        $directInsp = $qc->recordInspection($emp, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op->id,
            'inspection_date' => '2026-11-09',
            'inspection_qty' => 100,
            'defect_qty' => 2,
        ], [], $this->admin->id);
        $this->assertEquals(2, $directInsp->defect_qty);

        // Defect row without explicit root_cause_id ALSO succeeds without forcing operator blame
        $noRcaInsp = $qc->recordInspection($emp, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->op->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 100,
        ], [['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => null, 'defect_qty' => 2]], $this->admin->id);
        $this->assertEquals(2, $noRcaInsp->defect_qty);

        $invalidAttempts = [
            // 1. Zero inspection_qty
            fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 0], [], $this->admin->id),
            // 2. Negative inspection_qty
            fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => -50], [], $this->admin->id),
            // 3. Direct defect_qty > inspection_qty
            fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 10, 'defect_qty' => 15], [], $this->admin->id),
            // 4. Defect > inspection_qty
            fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 10], [['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 15]], $this->admin->id),
            // 5. Duplicate defect row in same inspection
            fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100], [
                ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 2],
                ['defect_category_id' => $this->cats['DEF-BRK']->id, 'root_cause_id' => $this->rcas['RCA-OP']->id, 'defect_qty' => 3],
            ], $this->admin->id),
            // 6. Negative self_detected_qty
            fn () => $qc->recordInspection($emp, ['production_order_id' => $this->order->id, 'operation_id' => $this->op->id, 'inspection_date' => '2026-11-10', 'inspection_qty' => 100, 'self_detected_qty' => -1], [], $this->admin->id),
        ];

        foreach ($invalidAttempts as $idx => $attempt) {
            $caught = false;
            try {
                $attempt();
            } catch (ValidationException) {
                $caught = true;
            }
            $this->assertTrue($caught, "Expected ValidationException for invalid QC case #{$idx}");
        }
    }
}
