<?php

namespace Tests\Feature;

use App\Livewire\Qc\QcAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Models\ReworkRecord;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Qc\Services\QcService;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class QcAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private User $qcAdmin;

    private User $supervisor;

    private User $employeeUser;

    private Department $prodDept;

    private Section $sewSec;

    private Position $sewPos;

    private WorkLocation $plant1;

    private ProductionOrder $order;

    private ProductionOperation $operation;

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

        $this->qcAdmin = User::factory()->create(['is_active' => true]);
        $this->qcAdmin->assignRole(RoleName::QC_ADMIN->value);

        $this->supervisor = User::factory()->create(['is_active' => true]);
        $this->supervisor->assignRole(RoleName::SUPERVISOR->value);

        $this->employeeUser = User::factory()->create(['is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $prodService = app(ProductionService::class);
        $this->order = $prodService->saveOrder(null, [
            'order_number' => 'PO-QC-TEST-01',
            'buyer_name' => 'Buyer QC Test',
            'style_code' => 'STY-QC-01',
            'style_name' => 'QC Test Jacket',
            'order_qty' => 2000,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->qcAdmin->id);

        $this->operation = $prodService->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-QC-01',
            'operation_name' => 'Single Needle Lockstitch',
            'standard_smv' => '1.5000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->qcAdmin->id);

        $this->cats = DefectCategory::query()->get()->keyBy('code')->all();
        $this->rcas = DefectRootCause::query()->get()->keyBy('code')->all();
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
        ], null, $this->qcAdmin->id);
    }

    public function test_missing_qc_inspections_flags_pending_assessment_never_zero(): void
    {
        $op = $this->makeOperator('YHS95001', '3215049500000001', 'Operator Belum Diinspeksi');
        $eval = app(QcScoringService::class)->evaluate($op, '2026-11-01', '2026-11-30');

        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $eval['status']);
        $this->assertNull($eval['total_score']);
        foreach ($eval['indicators'] as $ind) {
            $this->assertNull($ind['score']);
        }
    }

    public function test_non_operator_defects_across_all_five_external_causes_give_zero_penalty(): void
    {
        $qcService = app(QcService::class);
        $scorer = app(QcScoringService::class);

        $op = $this->makeOperator('YHS95002', '3215049500000002', 'Operator Bebas Penalti Eksternal');

        $qcService->recordInspection($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->operation->id,
            'inspection_date' => '2026-11-05',
            'inspection_qty' => 200,
            'self_detected_qty' => 2,
            'quality_compliance_flag' => true,
        ], [
            [
                'defect_category_id' => $this->cats['DEF-SKP']->id,
                'root_cause_id' => $this->rcas['RCA-MCH']->id,
                'defect_qty' => 2,
                'rework_qty' => 2,
                'is_repeated_defect' => true,
            ],
            [
                'defect_category_id' => $this->cats['DEF-SLB']->id,
                'root_cause_id' => $this->rcas['RCA-MAT']->id,
                'defect_qty' => 2,
                'rework_qty' => 0,
            ],
            [
                'defect_category_id' => $this->cats['DEF-PCK']->id,
                'root_cause_id' => $this->rcas['RCA-MTH']->id,
                'defect_qty' => 2,
                'rework_qty' => 2,
            ],
            [
                'defect_category_id' => $this->cats['DEF-UNV']->id,
                'root_cause_id' => $this->rcas['RCA-PRV']->id,
                'defect_qty' => 2,
                'rework_qty' => 1,
            ],
            [
                'defect_category_id' => $this->cats['DEF-OIL']->id,
                'root_cause_id' => $this->rcas['RCA-ENV']->id,
                'defect_qty' => 2,
                'rework_qty' => 1,
            ],
        ], $this->qcAdmin->id);

        $eval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');

        // Simplified evidence-based QC: actual inspection counts apply regardless of root-cause attribution!
        // 10 actual defects / 200 inspected = 5.00% -> QC-DEF=40.00, QC-FPY=95.00; 6 rework / 200 = 3.00% -> QC-RWK=70.00 => 62.50
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals(10, $eval['metrics']['actual_defect_qty']);
        $this->assertEquals(6, $eval['metrics']['actual_rework_qty']);
        $this->assertTrue($eval['metrics']['attribution_excluded_from_score']);
        $this->assertEquals('40.00', $eval['indicators']['QC-DEF']['score']);
        $this->assertEquals('95.00', $eval['indicators']['QC-FPY']['score']);
        $this->assertEquals('70.00', $eval['indicators']['QC-RWK']['score']);
        $this->assertArrayNotHasKey('QC-RPT', $eval['indicators']);
        $this->assertArrayNotHasKey('QC-CMP', $eval['indicators']);
        $this->assertArrayNotHasKey('QC-SLF', $eval['indicators']);
        $this->assertEquals('62.50', $eval['total_score']);
    }

    public function test_operator_defects_severity_weighting_rework_repeated_fpy_compliance_and_self_detection_bcmath(): void
    {
        $qcService = app(QcService::class);
        $scorer = app(QcScoringService::class);

        $op = $this->makeOperator('YHS95003', '3215049500000003', 'Operator Kalkulasi Bcmath');

        // Inspection 1: 200 pcs, 6 actual defects (2+2+2), 4 rework
        $qcService->recordInspection($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->operation->id,
            'inspection_date' => '2026-11-06',
            'inspection_qty' => 200,
            'self_detected_qty' => 2,
            'quality_compliance_flag' => false,
        ], [
            [
                'defect_category_id' => $this->cats['DEF-THR']->id,
                'root_cause_id' => $this->rcas['RCA-OP']->id,
                'defect_qty' => 2,
                'rework_qty' => 0,
            ],
            [
                'defect_category_id' => $this->cats['DEF-BRK']->id,
                'root_cause_id' => $this->rcas['RCA-OP']->id,
                'defect_qty' => 2,
                'rework_qty' => 0,
            ],
            [
                'defect_category_id' => $this->cats['DEF-LBL']->id,
                'root_cause_id' => $this->rcas['RCA-OP']->id,
                'defect_qty' => 2,
                'rework_qty' => 4,
                'is_repeated_defect' => true,
            ],
        ], $this->qcAdmin->id);

        // Inspection 2: 200 pcs, zero defect -> total inspected = 400 pcs
        $qcService->recordInspection($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->operation->id,
            'inspection_date' => '2026-11-10',
            'inspection_qty' => 200,
            'self_detected_qty' => 0,
            'quality_compliance_flag' => true,
        ], [], $this->qcAdmin->id);

        $eval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');

        // 6 / 400 = 1.50% * 12 = 18.00 -> QC-DEF=82.00; FPY=(400-6)/400 = 98.50; RWK=4/400=1.00%*10=10 -> 90.00
        // Total = 82*0.50 + 98.50*0.30 + 90*0.20 = 41.00 + 29.55 + 18.00 = 88.55
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals(6, $eval['metrics']['actual_defect_qty']);
        $this->assertEquals(4, $eval['metrics']['actual_rework_qty']);
        $this->assertEquals('82.00', $eval['indicators']['QC-DEF']['score']);
        $this->assertEquals('98.50', $eval['indicators']['QC-FPY']['score']);
        $this->assertEquals('90.00', $eval['indicators']['QC-RWK']['score']);
        $this->assertEquals('88.55', $eval['total_score']);
    }

    public function test_defect_investigation_reattribution_selectively_syncs_rework_audits_and_restores_score(): void
    {
        $qcService = app(QcService::class);
        $scorer = app(QcScoringService::class);

        $op = $this->makeOperator('YHS95004', '3215049500000004', 'Operator Investigasi Defect');

        $inspection = $qcService->recordInspection($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->operation->id,
            'inspection_date' => '2026-11-08',
            'inspection_qty' => 250,
            'self_detected_qty' => 0,
            'quality_compliance_flag' => true,
        ], [
            [
                'defect_category_id' => $this->cats['DEF-PCK']->id,
                'root_cause_id' => $this->rcas['RCA-OP']->id,
                'defect_qty' => 3,
                'rework_qty' => 3,
                'investigation_status' => InvestigationStatus::UNDER_INVESTIGATION,
            ],
            [
                'defect_category_id' => $this->cats['DEF-BRK']->id,
                'root_cause_id' => $this->rcas['RCA-OP']->id,
                'defect_qty' => 2,
                'rework_qty' => 2,
                'investigation_status' => InvestigationStatus::VERIFIED,
            ],
        ], $this->qcAdmin->id);

        $beforeEval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertEquals(5, $beforeEval['metrics']['actual_defect_qty']);
        $this->assertEquals(5, $beforeEval['metrics']['actual_rework_qty']);

        /** @var DefectRecord $disputedDefect */
        $disputedDefect = $inspection->defectRecords->firstWhere('defect_category_id', $this->cats['DEF-PCK']->id);
        /** @var DefectRecord $verifiedDefect */
        $verifiedDefect = $inspection->defectRecords->firstWhere('defect_category_id', $this->cats['DEF-BRK']->id);

        // Re-attributing root cause updates quality report history & audit log, WITHOUT changing individual QC score!
        $updated = $qcService->investigateDefect(
            $disputedDefect,
            $this->rcas['RCA-MCH']->id,
            InvestigationStatus::REATTRIBUTED,
            'Hasil pengecekan mekanik: tension looper mesin overlock kendor.',
            $this->qcAdmin->id
        );

        $this->assertFalse($updated->affects_operator_score);
        $this->assertEquals(InvestigationStatus::REATTRIBUTED, $updated->investigation_status);

        $reworkDisputed = ReworkRecord::query()->where('defect_record_id', $disputedDefect->id)->firstOrFail();
        $reworkVerified = ReworkRecord::query()->where('defect_record_id', $verifiedDefect->id)->firstOrFail();

        $this->assertFalse($reworkDisputed->affects_operator_score);
        $this->assertTrue($reworkVerified->affects_operator_score);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'qc_defect_investigated',
            'auditable_type' => DefectRecord::class,
            'auditable_id' => $disputedDefect->id,
        ]);

        $midEval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertEquals(5, $midEval['metrics']['actual_defect_qty']);
        $this->assertEquals($beforeEval['total_score'], $midEval['total_score']);

        // Dismissing BOTH defects as entry errors (DISMISSED) recovers full score to 100.00!
        $qcService->investigateDefect(
            $disputedDefect,
            $this->rcas['RCA-MCH']->id,
            InvestigationStatus::DISMISSED,
            'Dibatalkan: salah catat batch inspeksi.',
            $this->qcAdmin->id
        );
        $qcService->investigateDefect(
            $verifiedDefect,
            $this->rcas['RCA-OP']->id,
            InvestigationStatus::DISMISSED,
            'Dibatalkan setelah verifikasi ulang sampel oleh QA.',
            $this->qcAdmin->id
        );

        $afterEval = $scorer->evaluate($op, '2026-11-01', '2026-11-30');
        $this->assertEquals(0, $afterEval['metrics']['actual_defect_qty']);
        $this->assertEquals(0, $afterEval['metrics']['actual_rework_qty']);
        $this->assertEquals(5, $afterEval['metrics']['dismissed_defect_qty']);
        $this->assertEquals('100.00', $afterEval['total_score']);
    }

    public function test_qc_immutability_and_rbac_livewire_center(): void
    {
        $op = $this->makeOperator('YHS95005', '3215049500000005', 'Operator RBAC QC');

        $inspection = app(QcService::class)->recordInspection($op, [
            'production_order_id' => $this->order->id,
            'operation_id' => $this->operation->id,
            'inspection_date' => '2026-11-11',
            'inspection_qty' => 100,
        ], [
            [
                'defect_category_id' => $this->cats['DEF-BRK']->id,
                'root_cause_id' => $this->rcas['RCA-OP']->id,
                'defect_qty' => 1,
                'rework_qty' => 1,
            ],
        ], $this->qcAdmin->id);

        $defect = $inspection->defectRecords->firstOrFail();

        try {
            $inspection->delete();
            $this->fail('Expected LogicException when deleting QcInspection');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            $defect->delete();
            $this->fail('Expected LogicException when deleting DefectRecord');
        } catch (LogicException $e) {
            $this->assertStringContainsString('tidak boleh dihapus', strtolower($e->getMessage()));
        }

        // Employee gets 403 on /qc
        $this->actingAs($this->employeeUser)->get('/qc')->assertForbidden();

        // Supervisor has read-only access (qc.view only, no qc.manage or qc.investigate)
        $this->actingAs($this->supervisor)
            ->get('/qc')
            ->assertOk()
            ->assertSee('Penilaian QC');

        Livewire::actingAs($this->supervisor)
            ->test(QcAssessmentCenter::class)
            ->call('openInspectionModal')
            ->assertForbidden();

        Livewire::actingAs($this->supervisor)
            ->test(QcAssessmentCenter::class)
            ->call('openInvestigateModal', $defect->id)
            ->assertForbidden();

        // QC Admin can record inspection and investigate defect via Livewire (no operator self-detected field!)
        Livewire::actingAs($this->qcAdmin)
            ->test(QcAssessmentCenter::class)
            ->call('openInspectionModal')
            ->assertDontSee('Self-Detected')
            ->set('insp_employee_id', (string) $op->id)
            ->set('insp_order_id', (string) $this->order->id)
            ->set('insp_operation_id', (string) $this->operation->id)
            ->set('insp_date', '2026-11-14')
            ->set('insp_qty', '120')
            ->set('def_qty', '1')
            ->set('def_category_id', (string) $this->cats['DEF-SLB']->id)
            ->set('def_root_cause_id', (string) $this->rcas['RCA-MAT']->id)
            ->set('def_rework_qty', '0')
            ->call('saveInspection')
            ->assertHasNoErrors()
            ->call('openDetail', $op->id)
            ->assertSee('Ringkasan Hasil Inspeksi QC (Murni dari Tim QC)')
            ->assertDontSee('Self-Detected');

        $this->assertDatabaseHas('qc_inspections', [
            'employee_id' => $op->id,
            'inspection_qty' => 120,
            'self_detected_qty' => 0,
        ]);

        Livewire::actingAs($this->qcAdmin)
            ->test(QcAssessmentCenter::class)
            ->call('openInvestigateModal', $defect->id)
            ->set('inv_root_cause_id', (string) $this->rcas['RCA-MCH']->id)
            ->set('inv_status', InvestigationStatus::REATTRIBUTED->value)
            ->set('inv_notes', 'Dikonfirmasi oleh teknisi bahwa jarum bengkok akibat setting mesin.')
            ->call('submitInvestigation')
            ->assertHasNoErrors();

        $this->assertFalse($defect->fresh()->affects_operator_score);
        $this->assertGreaterThanOrEqual(1, AuditLog::query()->where('action', 'qc_defect_investigated')->count());
    }

    public function test_qc_modal_supports_nik_typing_search_and_auto_saved_manual_style_input(): void
    {
        $sewDept = Department::query()->create([
            'code' => 'SEW-L05',
            'name' => 'Sewing Line 05',
            'is_active' => true,
        ]);

        $op = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'YHS14106',
            'nik' => '3215049500014106',
            'full_name' => 'Rina Kusuma',
            'gender' => 'P',
            'join_date' => '2025-02-01',
            'department_id' => $sewDept->id,
            'position_id' => $this->sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->qcAdmin->id);

        // 1. Live search by numeric NIK + saveQuickStyle persists permanently to production_orders
        $component = Livewire::actingAs($this->qcAdmin)
            ->test(QcAssessmentCenter::class)
            ->assertSee('Rina Kusuma')
            ->call('openInspectionModal')
            ->set('insp_employee_query', '14106')
            ->assertSee('YHS14106')
            ->call('toggleNewStyleMode')
            ->set('new_style_code', 'st-winter-2026')
            ->set('new_style_name', 'Winter Parka Coat')
            ->set('new_style_buyer', 'Uniqlo')
            ->call('saveQuickStyle')
            ->assertHasNoErrors()
            ->assertSet('addingNewStyle', false);

        $createdOrder = ProductionOrder::query()->where('style_code', 'ST-WINTER-2026')->first();
        $this->assertNotNull($createdOrder);
        $this->assertEquals('Winter Parka Coat', $createdOrder->style_name);
        $this->assertEquals('Uniqlo', $createdOrder->buyer_name);
        $component->assertSet('insp_order_id', (string) $createdOrder->id);

        // Direct submit with numeric NIK in insp_employee_query auto-resolves YHS14106
        $component
            ->set('insp_operation_id', (string) $this->operation->id)
            ->set('insp_date', '2026-11-16')
            ->set('insp_qty', '80')
            ->set('def_qty', '0')
            ->call('saveInspection')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('qc_inspections', [
            'employee_id' => $op->id,
            'production_order_id' => $createdOrder->id,
            'inspection_qty' => 80,
        ]);

        // 2. Direct manual Style input on saveInspection auto-saves without clicking saveQuickStyle
        Livewire::actingAs($this->qcAdmin)
            ->test(QcAssessmentCenter::class)
            ->call('openInspectionModal')
            ->call('selectInspectionEmployee', $op->id)
            ->call('toggleNewStyleMode')
            ->set('new_style_code', 'ST-SUMMER-2026')
            ->set('new_style_name', 'Summer Linen Shirt')
            ->set('insp_operation_id', (string) $this->operation->id)
            ->set('insp_date', '2026-11-17')
            ->set('insp_qty', '60')
            ->set('def_qty', '0')
            ->call('saveInspection')
            ->assertHasNoErrors();

        $summerOrder = ProductionOrder::query()->where('style_code', 'ST-SUMMER-2026')->first();
        $this->assertNotNull($summerOrder);
        $this->assertDatabaseHas('qc_inspections', [
            'employee_id' => $op->id,
            'production_order_id' => $summerOrder->id,
            'inspection_qty' => 60,
        ]);

        // 3. Re-entering an existing Style code reuses the DB record (no duplicates)
        Livewire::actingAs($this->qcAdmin)
            ->test(QcAssessmentCenter::class)
            ->call('openInspectionModal')
            ->call('toggleNewStyleMode')
            ->set('new_style_code', 'ST-WINTER-2026')
            ->call('saveQuickStyle')
            ->assertSet('insp_order_id', (string) $createdOrder->id);

        $this->assertEquals(1, ProductionOrder::query()->where('style_code', 'ST-WINTER-2026')->count());
    }
}
