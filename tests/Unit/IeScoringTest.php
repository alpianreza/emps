<?php

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Enums\VerificationStatus;
use App\Modules\Ie\Models\EfficiencyRecord;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class IeScoringTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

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

        $this->admin = User::factory()->create(['email' => 'ie.unit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
        $this->skills = SkillCategory::query()->get()->keyBy('code')->all();
    }

    private function makeEmp(string $code, string $nik): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => 'IE Unit '.$code,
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

    public function test_pending_assessments_excluded_and_l0_to_l4_scale_preserved(): void
    {
        $ie = app(IeService::class);
        $scorer = app(IeScoringService::class);

        $empPending = $this->makeEmp('UIE001', '3215048300000001');
        $ie->recordSkillAssessment($empPending, $this->skills['SKL-MCH-SNLS'], [
            'new_level' => SkillLevel::L4,
            'assessment_date' => '2026-11-10',
            'evidence_notes' => 'Pending only',
        ], null, false, $this->admin->id);
        $ie->recordEfficiency($empPending, ['period_date' => '2026-11-10', 'earned_minutes' => '480', 'available_minutes' => '480'], $this->admin->id);

        $evalPending = $scorer->evaluate($empPending, '2026-11-01', '2026-11-30');
        $this->assertFalse($evalPending['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $evalPending['status']);
        $this->assertNull($evalPending['total_score']);

        // Verified L0 skill vs Verified L4 skill
        $empL0 = $this->makeEmp('UIE002', '3215048300000002');
        $ie->recordSkillAssessment($empL0, $this->skills['SKL-MCH-SNLS'], [
            'new_level' => SkillLevel::L0,
            'assessment_date' => '2026-11-10',
            'evidence_notes' => 'Verified L0',
        ], null, true, $this->admin->id);
        $ie->recordEfficiency($empL0, ['period_date' => '2026-11-10', 'earned_minutes' => '432', 'available_minutes' => '480'], $this->admin->id);

        $evalL0 = $scorer->evaluate($empL0, '2026-11-01', '2026-11-30');
        $this->assertTrue($evalL0['is_complete']);
        $this->assertEquals('0.00', $evalL0['indicators']['IE-SKL']['score']);
        $this->assertEquals('0.00', $evalL0['indicators']['IE-MCH']['score']);
        $this->assertEquals('0.00', $evalL0['indicators']['IE-OPR']['score']);
        $this->assertArrayNotHasKey('IE-EFF', $evalL0['indicators']);
        $this->assertArrayNotHasKey('IE-MSK', $evalL0['indicators']);
        $this->assertArrayNotHasKey('IE-IMP', $evalL0['indicators']);
        $this->assertEquals('0.00', $evalL0['total_score']);
    }

    public function test_duplicate_assessment_blocked_and_oscillation_net_delta_cannot_inflate_improvement(): void
    {
        $ie = app(IeService::class);
        $scorer = app(IeScoringService::class);

        $emp = $this->makeEmp('UIE003', '3215048300000003');
        $skill = $this->skills['SKL-MCH-SNLS'];

        // Baseline L2 in October
        $ie->recordSkillAssessment($emp, $skill, [
            'new_level' => SkillLevel::L2,
            'assessment_date' => '2026-10-15',
            'evidence_notes' => 'Baseline L2',
        ], null, true, $this->admin->id);

        // Duplicate same date & same level MUST be rejected
        try {
            $ie->recordSkillAssessment($emp, $skill, [
                'new_level' => SkillLevel::L2,
                'assessment_date' => '2026-10-15',
                'evidence_notes' => 'Duplicate attempt',
            ], null, true, $this->admin->id);
            $this->fail('Expected ValidationException on duplicate skill assessment');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('assessment_date', $e->errors());
        }

        // Manipulation attempt in November: downgrade L2->L1 then upgrade L1->L2 -> periodic competency remains L2 (50.00), no delta bonus!
        $ie->recordSkillAssessment($emp, $skill, [
            'new_level' => SkillLevel::L1,
            'assessment_date' => '2026-11-05',
            'evidence_notes' => 'Temporary drop',
        ], null, true, $this->admin->id);
        $ie->recordSkillAssessment($emp, $skill, [
            'new_level' => SkillLevel::L2,
            'assessment_date' => '2026-11-20',
            'evidence_notes' => 'Back to L2',
        ], null, true, $this->admin->id);

        $eval = $scorer->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('50.00', $eval['indicators']['IE-SKL']['score']);
        $this->assertEquals('50.00', $eval['total_score']);
        $this->assertArrayNotHasKey('IE-IMP', $eval['indicators']);

        // Pending upgrades to L3 and L4 MUST NOT affect score until verified
        $p1 = $ie->recordSkillAssessment($emp, $skill, [
            'new_level' => SkillLevel::L3,
            'assessment_date' => '2026-11-22',
            'evidence_notes' => 'Step to L3',
        ], null, false, $this->admin->id);
        $p2 = $ie->recordSkillAssessment($emp, $skill, [
            'new_level' => SkillLevel::L4,
            'assessment_date' => '2026-11-25',
            'evidence_notes' => 'Step to L4',
        ], null, false, $this->admin->id);
        $this->assertEquals('50.00', $scorer->evaluate($emp, '2026-11-01', '2026-11-30')['total_score']);

        $ie->verifySkillAssessment($p1, VerificationStatus::VERIFIED, 'OK L3', $this->admin->id);
        $ie->verifySkillAssessment($p2, VerificationStatus::VERIFIED, 'OK L4', $this->admin->id);

        $evalUp = $scorer->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertEquals('100.00', $evalUp['indicators']['IE-SKL']['score']);
        $this->assertEquals('100.00', $evalUp['total_score']);
    }

    public function test_ie_efficiency_sync_matches_production_overtime_and_section_downtime(): void
    {
        $ps = app(ProductionService::class);
        $ie = app(IeService::class);
        $emp = $this->makeEmp('UIE004', '3215048300000004');

        $order = $ps->saveOrder(null, [
            'order_number' => 'PO-IE-UNIT-01',
            'buyer_name' => 'Buyer IE',
            'style_code' => 'ST-UIE-01',
            'style_name' => 'Style IE',
            'order_qty' => 500,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);
        $op = $ps->saveOperation(null, [
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'operation_code' => 'OP-UIE-1',
            'operation_name' => 'Op IE',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->admin->id);

        // 480m + 60m OT = 540m actual working minutes (downtime is operational log only, NOT subtracted from available minutes)
        $ps->recordWorkingHour($emp, ['work_date' => '2026-11-10', 'effective_working_minutes' => 480, 'overtime_minutes' => 60], $this->admin->id);
        $ps->recordDowntime(['section_id' => $this->sewSec->id, 'record_date' => '2026-11-10', 'downtime_minutes' => 40, 'category' => DowntimeCategory::MATERIAL_WAIT, 'reason' => 'Tunggu kain'], $this->admin->id);
        $ps->recordProductionOutput($emp, ['production_order_id' => $order->id, 'operation_id' => $op->id, 'record_date' => '2026-11-10', 'actual_output' => 450], $this->admin->id);

        $synced = $ie->syncEfficiencyFromProduction('2026-11-01', '2026-11-30', $this->admin->id);
        $this->assertEquals(1, $synced);

        // EfficiencyRecord is preserved for operational IE reports (450 / 540 = 83.3333%), NOT used in IE scoring
        $effRecord = EfficiencyRecord::query()->where('employee_id', $emp->id)->firstOrFail();
        $this->assertEquals('450.0000', (string) $effRecord->earned_minutes);
        $this->assertEquals('540.0000', (string) $effRecord->available_minutes);
        $this->assertEquals('83.3333', (string) $effRecord->efficiency_pct);

        $ie->recordSkillAssessment($emp, $this->skills['SKL-MCH-SNLS'], ['new_level' => SkillLevel::L4, 'assessment_date' => '2026-11-10', 'evidence_notes' => 'L4'], null, true, $this->admin->id);

        $eval = app(IeScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('100.00', $eval['total_score']);
        $this->assertTrue($eval['metrics']['improvement_delta_excluded_from_score']);
        $this->assertArrayNotHasKey('IE-EFF', $eval['indicators']);
    }
}
