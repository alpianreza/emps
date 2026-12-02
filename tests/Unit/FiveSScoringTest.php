<?php

namespace Tests\Unit;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FiveSScoringTest extends TestCase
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
        ]);

        $this->admin = User::factory()->create(['email' => 'fives.unit@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    private function makeEmp(string $code, string $nik): Employee
    {
        return app(EmployeeService::class)->createEmployee([
            'employee_code' => $code,
            'nik' => $nik,
            'full_name' => '5S Unit '.$code,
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

    public function test_five_s_strict_20_item_checklist_rejects_empty_partial_null_and_distinguishes_false(): void
    {
        $fs = app(FiveSService::class);
        $emp = $this->makeEmp('U5S001', '3215048500000001');

        // 1. Empty checklist rejected
        $this->assertNotEmpty(FiveSPillar::validateChecklistCompleteness([]));

        // 2. Missing pillar rejected
        $missingPillar = FiveSPillar::allPassedChecklist();
        unset($missingPillar['shitsuke']);
        $this->assertNotEmpty(FiveSPillar::validateChecklistCompleteness($missingPillar));

        // 3. Missing single item rejected
        $missingItem = FiveSPillar::allPassedChecklist();
        unset($missingItem['seiri']['aisle_clear']);
        $this->assertNotEmpty(FiveSPillar::validateChecklistCompleteness($missingItem));

        // 4. Null value (unanswered) distinguished from explicit false and rejected
        $nullItem = FiveSPillar::allPassedChecklist();
        $nullItem['seiso']['floor_clean'] = null;
        $this->assertNotEmpty(FiveSPillar::validateChecklistCompleteness($nullItem));

        foreach ([[], $missingPillar, $missingItem, $nullItem] as $idx => $badChecklist) {
            $caught = false;
            try {
                $fs->recordAudit([
                    'employee_id' => $emp->id,
                    'audit_date' => '2026-11-10',
                    'attribution_scope' => AttributionScope::INDIVIDUAL,
                ], $badChecklist, [], null, $this->admin->id);
            } catch (ValidationException $e) {
                $caught = array_key_exists('checklist', $e->errors());
            }
            $this->assertTrue($caught, "Expected ValidationException for invalid 5S checklist #{$idx}");
        }

        // 5. Explicit all-false checklist IS valid and scores exact 0.00 (NOT rejected, NOT 100!)
        $allFalse = FiveSPillar::allPassedChecklist(false);
        $this->assertEmpty(FiveSPillar::validateChecklistCompleteness($allFalse));
        $audit = $fs->recordAudit([
            'employee_id' => $emp->id,
            'audit_date' => '2026-11-10',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], $allFalse, [], null, $this->admin->id);

        $this->assertEquals('0.00', (string) $audit->total_score);
        $eval = app(FiveSScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('0.00', $eval['total_score']);
    }

    public function test_incomplete_db_five_s_audit_is_excluded_and_area_only_audit_is_isolated(): void
    {
        $emp = $this->makeEmp('U5S002', '3215048500000002');

        // Legacy/corrupted DB row with missing checklist_json MUST NOT enter scoring as 100%
        FiveSAudit::query()->create([
            'auditor_id' => $this->admin->id,
            'audit_date' => '2026-11-05',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'employee_id' => $emp->id,
            'attribution_scope' => AttributionScope::INDIVIDUAL,
            'seiri_score' => '100.00',
            'seiton_score' => '100.00',
            'seiso_score' => '100.00',
            'seiketsu_score' => '100.00',
            'shitsuke_score' => '100.00',
            'total_score' => '100.00',
            'checklist_json' => ['seiri' => ['no_unused_items' => true]],
            'status' => 'closed',
        ]);

        // Area-only audit with 0% score MUST NOT affect individual
        app(FiveSService::class)->recordAudit([
            'audit_date' => '2026-11-06',
            'work_location_id' => $this->plant1->id,
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewSec->id,
            'attribution_scope' => AttributionScope::AREA_ONLY,
        ], FiveSPillar::allPassedChecklist(false), [], null, $this->admin->id);

        $eval = app(FiveSScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertFalse($eval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $eval['status']);
        $this->assertNull($eval['total_score']);
        $this->assertEquals(1, $eval['metrics']['incomplete_audits_excluded']);
    }

    public function test_open_findings_are_tracked_transparently_without_unapproved_penalty_deduction(): void
    {
        $fs = app(FiveSService::class);
        $emp = $this->makeEmp('U5S003', '3215048500000003');

        $checklist = FiveSPillar::allPassedChecklist(true);
        $checklist['seiton']['wip_aligned'] = false; // 3/4 = 75.00 -> total = (100+75+100+100+100)/5 = 95.00

        $fs->recordAudit([
            'employee_id' => $emp->id,
            'audit_date' => '2026-11-12',
            'attribution_scope' => AttributionScope::INDIVIDUAL,
        ], $checklist, [[
            'pillar' => FiveSPillar::SEITON,
            'finding_description' => 'WIP belum tertata pada garis batas',
            'corrective_action' => 'Rapikan box WIP',
        ]], null, $this->admin->id);

        $eval = app(FiveSScoringService::class)->evaluate($emp, '2026-11-01', '2026-11-30');
        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('75.00', $eval['indicators']['5R-RAPI']['score']);
        $this->assertEquals('95.00', $eval['total_score']);
        $this->assertEquals(1, $eval['metrics']['open_findings_count']);
        $this->assertTrue($eval['metrics']['findings_penalty_excluded_from_score']);
    }
}
