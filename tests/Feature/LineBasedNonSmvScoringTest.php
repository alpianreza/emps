<?php

namespace Tests\Feature;

use App\Livewire\Governance\SystemSettingsCenter;
use App\Livewire\Ie\IeAssessmentCenter;
use App\Livewire\Production\ProductionAssessmentCenter;
use App\Livewire\Qc\QcAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeDocument;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Services\HseService;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Services\IeService;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Qc\Services\QcService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\QcMasterSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LineBasedNonSmvScoringTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private Department $lineL02;

    private Department $lineL06;

    private Position $sewingPos;

    private WorkLocation $plant1;

    private Employee $operator;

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

        $this->superAdmin = User::factory()->create(['is_active' => true]);
        $this->superAdmin->assignRole(RoleName::SUPER_ADMIN->value);

        $this->lineL02 = Department::query()->create([
            'code' => 'SEW-L02',
            'name' => 'Sewing L02',
            'is_active' => true,
        ]);
        $this->lineL06 = Department::query()->create([
            'code' => 'SEW-L06',
            'name' => 'Sewing L06',
            'is_active' => true,
        ]);

        $prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->sewingPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        // Map KPI-SEWING profile to sewing job_family (applies to SEW-L02 and SEW-L06 via position job_family)
        $this->operator = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'YHS-LINE-001',
            'nik' => '3215019999001122',
            'full_name' => 'Siti Operator Line',
            'gender' => 'P',
            'join_date' => '2024-01-10',
            'department_id' => $this->lineL02->id,
            'section_id' => $sewSec->id,
            'position_id' => $this->sewingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->superAdmin->id);

        // Keep unused variable quiet
        $this->assertNotNull($prodDept);
    }

    public function test_default_mode_is_line_non_smv_and_hides_smv_ui_in_production_qc_and_ie(): void
    {
        $this->assertFalse(SystemSetting::isSmvEnabled());

        $this->actingAs($this->superAdmin);

        // IE hides Efisiensi SMV & Publikasi SMV when SMV is disabled
        Livewire::test(IeAssessmentCenter::class)
            ->assertSee('Master Kategori Skill')
            ->assertDontSee('Efisiensi SMV')
            ->assertDontSee('Publikasi SMV')
            ->call('setTab', 'efficiency')
            ->assertSet('activeTab', 'scores');

        // Production defaults to Line Mode and hides SMV operation button
        Livewire::test(ProductionAssessmentCenter::class)
            ->assertSet('activeTab', 'lines')
            ->assertSee('Mode Per-Line Non-SMV')
            ->assertSee('Catat Output Harian Line')
            ->assertDontSee('Tambah SMV Operasi')
            ->assertDontSee('Order & Standar SMV');

        // QC defaults to Line Mode
        Livewire::test(QcAssessmentCenter::class)
            ->assertSet('activeTab', 'lines')
            ->assertSee('Mode Per-Line Non-SMV')
            ->assertSee('Catat Inspeksi QC Line');
    }

    public function test_line_production_and_qc_scoring_respects_attendance_days_and_mid_month_line_transfer(): void
    {
        $this->actingAs($this->superAdmin);

        $prodService = app(ProductionService::class);
        $qcService = app(QcService::class);
        $empService = app(EmployeeService::class);
        $prodScoring = app(ProductionScoringService::class);
        $qcScoring = app(QcScoringService::class);

        // 1. Without attendance records -> STRICT PENDING (never invents scores!)
        $prodService->recordLineProduction([
            'department_id' => $this->lineL02->id,
            'record_date' => '2026-11-03',
            'target_output' => 1000,
            'actual_output' => 1000,
            'standard_manpower' => 50,
            'actual_manpower' => 50,
            'standard_working_minutes' => 480,
            'actual_working_minutes' => 480,
        ], $this->superAdmin->id);

        $pendingEval = $prodScoring->evaluate($this->operator, '2026-11-01', '2026-11-30');
        $this->assertFalse($pendingEval['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $pendingEval['status']);

        // 2. Record Line L02 outputs on 3 days:
        //    - Nov 03 (Operator PRESENT): 1000/1000 pcs (100% target), 45/50 manpower -> productivity = 111.11% (capped 100%), consistent = YES
        //    - Nov 04 (Operator SICK_VERIFIED -> MUST BE EXCLUDED!): terrible day 400/1000 pcs (40%), 50/50 mp, 10% defect!
        //    - Nov 05 (Operator LATE -> counts as attended): Style B 250/250 pcs (100% target), 50/50 mp -> productivity = 100%, consistent = YES
        $prodService->recordLineProduction([
            'department_id' => $this->lineL02->id,
            'record_date' => '2026-11-04',
            'target_output' => 1000,
            'actual_output' => 400,
            'standard_manpower' => 50,
            'actual_manpower' => 50,
            'standard_working_minutes' => 480,
            'actual_working_minutes' => 480,
        ], $this->superAdmin->id);

        $prodService->recordLineProduction([
            'department_id' => $this->lineL02->id,
            'record_date' => '2026-11-05',
            'style_code' => 'STY-JACKET',
            'target_output' => 250,
            'actual_output' => 250,
            'standard_manpower' => 50,
            'actual_manpower' => 50,
            'standard_working_minutes' => 480,
            'actual_working_minutes' => 480,
        ], $this->superAdmin->id);

        // Mid-month transfer: Operator moves from SEW-L02 to SEW-L06 effective 2026-11-10
        $empService->recordMovement($this->operator, [
            'movement_type' => MovementType::TRANSFER,
            'effective_date' => '2026-11-10',
            'to_department_id' => $this->lineL06->id,
            'to_section_id' => $this->operator->section_id,
            'to_position_id' => $this->sewingPos->id,
            'to_work_location_id' => $this->plant1->id,
            'reason' => 'Mutasi perbantuan ke Sewing L06',
        ], $this->superAdmin->id);

        // Line L06 output on Nov 10 (Operator PRESENT): 750/1000 pcs (75% target), 50/50 mp -> productivity = 75%, consistent = NO (<95%)
        $prodService->recordLineProduction([
            'department_id' => $this->lineL06->id,
            'record_date' => '2026-11-10',
            'target_output' => 1000,
            'actual_output' => 750,
            'standard_manpower' => 50,
            'actual_manpower' => 50,
            'standard_working_minutes' => 480,
            'actual_working_minutes' => 480,
        ], $this->superAdmin->id);

        // Line QC records:
        // Nov 03 L02 (attended): 500 inspected, 0 defect, 0 rework
        // Nov 04 L02 (SICK -> excluded!): 500 inspected, 50 defect, 50 rework
        // Nov 05 L02 (attended): 250 inspected, 0 defect, 0 rework
        // Nov 10 L06 (attended): 250 inspected, 10 defect, 10 rework
        // Attended total QC: 1000 inspected, 10 defect (1.00%), 10 rework (1.00%)!
        $qcService->recordLineQcInspection([
            'department_id' => $this->lineL02->id,
            'inspection_date' => '2026-11-03',
            'stage' => 'endline',
            'inspection_qty' => 500,
            'defect_qty' => 0,
            'rework_qty' => 0,
        ], $this->superAdmin->id);

        $qcService->recordLineQcInspection([
            'department_id' => $this->lineL02->id,
            'inspection_date' => '2026-11-04',
            'stage' => 'endline',
            'inspection_qty' => 500,
            'defect_qty' => 50,
            'rework_qty' => 50,
        ], $this->superAdmin->id);

        $qcService->recordLineQcInspection([
            'department_id' => $this->lineL02->id,
            'inspection_date' => '2026-11-05',
            'stage' => 'endline',
            'inspection_qty' => 250,
            'defect_qty' => 0,
            'rework_qty' => 0,
        ], $this->superAdmin->id);

        $qcService->recordLineQcInspection([
            'department_id' => $this->lineL06->id,
            'inspection_date' => '2026-11-10',
            'stage' => 'endline',
            'inspection_qty' => 250,
            'defect_qty' => 10,
            'rework_qty' => 10,
        ], $this->superAdmin->id);

        // Attendance: PRESENT Nov 03, SICK Nov 04, LATE Nov 05, PRESENT Nov 10
        foreach ([
            ['2026-11-03', AttendanceStatus::PRESENT],
            ['2026-11-04', AttendanceStatus::SICK_VERIFIED],
            ['2026-11-05', AttendanceStatus::LATE],
            ['2026-11-10', AttendanceStatus::PRESENT],
        ] as [$date, $status]) {
            AttendanceSchedule::query()->create([
                'employee_id' => $this->operator->id,
                'work_date' => $date,
                'shift_code' => 'SHIFT-1',
                'scheduled_start' => '07:30:00',
                'scheduled_end' => '16:30:00',
                'scheduled_minutes' => 480,
                'break_minutes' => 60,
                'is_working_day' => true,
                'source' => 'standard_shift',
                'created_by' => $this->superAdmin->id,
            ]);
            AttendanceRecord::query()->create([
                'employee_id' => $this->operator->id,
                'attendance_date' => $date,
                'status' => $status,
                'actual_work_minutes' => $status->countsAsAttended() ? 480 : 0,
                'late_minutes' => $status === AttendanceStatus::LATE ? 10 : 0,
                'source' => 'fingerprint_import',
                'recorded_by' => $this->superAdmin->id,
            ]);
        }

        // Verify Production Score:
        // Matched attended days = 3 (Nov 03 L02, Nov 05 L02, Nov 10 L06) — Nov 04 SICK strictly excluded!
        // Actual = 1000 + 250 + 750 = 2000; Target = 1000 + 250 + 1000 = 2250 -> PROD-TGT = 2000/2250*100 = 88.89
        // Daily Productivity = avg(100%, 100%, 75%) = 91.67 -> PROD-PRD = 91.67
        // Consistent days (>=95%) = 2/3 -> PROD-CST = 66.67
        // Total Production = 88.89*0.45 + 91.67*0.35 + 66.67*0.20 = 40.00 + 32.08 + 13.33 = 85.42
        $prodResult = $prodScoring->evaluate($this->operator->fresh(), '2026-11-01', '2026-11-30');
        $this->assertTrue($prodResult['is_complete']);
        $this->assertEquals('line_non_smv', $prodResult['metrics']['scoring_mode']);
        $this->assertEquals(3, $prodResult['metrics']['working_days_count']);
        $this->assertEquals(2000, $prodResult['metrics']['total_actual_output']);
        $this->assertEquals(2250, $prodResult['metrics']['total_target_output']);
        $this->assertCount(2, $prodResult['metrics']['line_breakdown']); // Proportional L02 (2 hr) + L06 (1 hr)
        $this->assertEquals('88.89', $prodResult['indicators']['PROD-TGT']['score']);
        $this->assertEquals('91.67', $prodResult['indicators']['PROD-PRD']['score']);
        $this->assertEquals('66.67', $prodResult['indicators']['PROD-CST']['score']);
        $this->assertEquals('85.42', $prodResult['total_score']);

        // Verify QC Score:
        // Attended QC total = 1000 inspected, 10 defect (1.00%), 10 rework (1.00%) — Nov 04 sick day (50 defects) excluded!
        // QC-DEF = 100 - (1 * 12) = 88.00
        // QC-FPY = 990 / 1000 * 100 = 99.00
        // QC-RWK = 100 - (1 * 10) = 90.00
        // Total QC = 88*0.5 + 99*0.3 + 90*0.2 = 44 + 29.7 + 18 = 91.70
        $qcResult = $qcScoring->evaluate($this->operator->fresh(), '2026-11-01', '2026-11-30');
        $this->assertTrue($qcResult['is_complete']);
        $this->assertEquals('line_non_smv', $qcResult['metrics']['scoring_mode']);
        $this->assertEquals(1000, $qcResult['metrics']['total_inspected_qty']);
        $this->assertEquals(10, $qcResult['metrics']['actual_defect_qty']);
        $this->assertEquals('88.00', $qcResult['indicators']['QC-DEF']['score']);
        $this->assertEquals('99.00', $qcResult['indicators']['QC-FPY']['score']);
        $this->assertEquals('90.00', $qcResult['indicators']['QC-RWK']['score']);
        $this->assertEquals('91.70', $qcResult['total_score']);

        // Complete IE, HSE, 5R, and HRD docs so full AutomatedScoringEngine completes 45% Line + 55% Individual = 100%
        $skillCat = SkillCategory::query()->create([
            'code' => 'SKL-SEW-01',
            'name' => 'Single Needle Lockstitch',
            'skill_type' => 'machine',
            'is_active' => true,
        ]);
        app(IeService::class)->recordSkillAssessment($this->operator->fresh(), $skillCat, [
            'new_level' => SkillLevel::L4->value,
            'assessment_date' => '2026-11-12',
            'evidence_notes' => 'Uji praktik mesin lulus L4',
            'auto_verify' => true,
        ], null, $this->superAdmin->id);

        app(HseService::class)->recordInspection([
            'employee_id' => $this->operator->id,
            'attribution_scope' => AttributionScope::INDIVIDUAL->value,
            'inspection_date' => '2026-11-12',
            'ppe_compliant' => true,
            'sop_compliant' => true,
        ], HseService::defaultChecklist(), null, $this->superAdmin->id);

        $fiveSChecklist = [];
        foreach (FiveSPillar::cases() as $pillar) {
            $fiveSChecklist[$pillar->value] = array_fill_keys(array_keys($pillar->checklistItems()), true);
        }
        app(FiveSService::class)->recordAudit([
            'employee_id' => $this->operator->id,
            'attribution_scope' => AttributionScope::INDIVIDUAL->value,
            'audit_date' => '2026-11-12',
        ], $fiveSChecklist, [], null, $this->superAdmin->id);

        foreach ([DocumentType::KTP, DocumentType::KK, DocumentType::IJAZAH, DocumentType::PKWT] as $docType) {
            EmployeeDocument::query()->create([
                'employee_id' => $this->operator->id,
                'document_type' => $docType,
                'title' => $docType->label(),
                'document_number' => "{$docType->value}-001",
                'file_path' => "docs/{$docType->value}.pdf",
                'original_filename' => "{$docType->value}.pdf",
                'mime_type' => 'application/pdf',
                'file_size' => 1024,
                'uploaded_by' => $this->superAdmin->id,
            ]);
        }

        $engine = app(AutomatedScoringEngine::class);
        $period = $engine->createPeriod([
            'code' => '2026-11',
            'name' => 'November 2026',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ], $this->superAdmin->id);

        $result = $engine->calculateEmployeeForPeriod($this->operator->fresh(), $period, null, $this->superAdmin->id);
        $this->assertSame([], $result->missing_sources ?? [], json_encode($result->missing_sources));
        $this->assertEquals(CompletenessStatus::COMPLETE, $result->completeness_status);
        $this->assertEquals('85.4200', (string) $result->production_score);
        $this->assertEquals('91.7000', (string) $result->qc_score);

        $snapshot = AssessmentSnapshot::query()->where('assessment_result_id', $result->id)->firstOrFail();
        $this->assertEquals('line_non_smv', $snapshot->formula_versions_json['_meta']['scoring_mode']);
        $this->assertTrue($snapshot->verifyIntegrity());
    }

    public function test_livewire_line_production_and_line_qc_modals_record_data_and_display_line_summaries(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(ProductionAssessmentCenter::class)
            ->call('openLineOutputModal', $this->lineL02->id)
            ->set('line_date', '2026-11-08')
            ->set('line_target_output', '1000')
            ->set('line_actual_output', '980')
            ->set('line_standard_manpower', '50')
            ->set('line_actual_manpower', '49')
            ->set('line_standard_working_minutes', '480')
            ->set('line_actual_working_minutes', '480')
            ->set('line_style_code', 'STY-LINE-01')
            ->call('saveLineOutput')
            ->assertHasNoErrors()
            ->assertSee('Sewing L02')
            ->assertSee('980');

        Livewire::test(QcAssessmentCenter::class)
            ->call('openLineInspectionModal', $this->lineL02->id)
            ->set('lqc_date', '2026-11-08')
            ->set('lqc_stage', 'endline')
            ->set('lqc_inspection_qty', '500')
            ->set('lqc_defect_qty', '5')
            ->set('lqc_rework_qty', '5')
            ->set('lqc_style_code', 'STY-LINE-01')
            ->call('saveLineInspection')
            ->assertHasNoErrors()
            ->assertSee('Sewing L02')
            ->assertSee('500');
    }

    public function test_smv_toggle_in_system_settings_is_fully_reversible_and_syncs_kpi_indicators(): void
    {
        $this->actingAs($this->superAdmin);

        // First align profiles in default Non-SMV mode
        $this->artisan('kpi:sync-simplified-5r')->assertSuccessful();
        $sewingProfile = AssessmentProfile::query()->where('code', 'KPI-SEWING')->firstOrFail();

        $this->assertTrue(
            AssessmentIndicator::query()
                ->where('assessment_profile_id', $sewingProfile->id)
                ->where('code', 'PROD-CST')
                ->where('is_active', true)
                ->exists()
        );

        // Re-enable SMV via SystemSettingsCenter UI -> must auto-sync KPI profiles back to PROD-RWK & archive PROD-CST non-destructively!
        Livewire::test(SystemSettingsCenter::class)
            ->assertSet('enable_smv_module', false)
            ->set('enable_smv_module', true)
            ->set('settings_reason', 'Mengaktifkan kembali modul SMV untuk uji reversibilitas')
            ->call('saveSettings')
            ->assertHasNoErrors();

        $this->assertTrue(SystemSetting::isSmvEnabled());
        $this->assertTrue(AuditLog::query()->where('action', 'settings.updated')->exists());

        // PROD-RWK is now active and PROD-CST is preserved non-destructively as inactive
        $this->assertTrue(
            AssessmentIndicator::query()
                ->where('assessment_profile_id', $sewingProfile->id)
                ->where('code', 'PROD-RWK')
                ->where('is_active', true)
                ->exists()
        );
        $this->assertTrue(
            AssessmentIndicator::query()
                ->where('assessment_profile_id', $sewingProfile->id)
                ->where('code', 'PROD-CST')
                ->where('is_active', false)
                ->exists()
        );

        // IE & Production UI immediately show SMV tabs again
        Livewire::test(IeAssessmentCenter::class)->assertSee('Efisiensi SMV');
        Livewire::test(ProductionAssessmentCenter::class)->assertSee('Order & Standar SMV');
    }
}
