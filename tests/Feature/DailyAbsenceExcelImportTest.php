<?php

namespace Tests\Feature;

use App\Livewire\Hrd\HrdAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\LeaveType;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hrd\Services\DailyAbsenceExcelImportService;
use App\Modules\Hrd\Services\HrdScoringService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class DailyAbsenceExcelImportTest extends TestCase
{
    use RefreshDatabase;

    private User $hrdAdmin;

    private Employee $empSick;

    private Employee $empMaternity;

    private Employee $empIjin;

    private Employee $empConflict;

    private Employee $empAlpa;

    private Employee $empLocked;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
        ]);

        $this->hrdAdmin = User::factory()->create(['is_active' => true]);
        $this->hrdAdmin->assignRole('HRD Admin');

        $dept = Department::query()->firstOrFail();
        $section = Section::query()->where('department_id', $dept->id)->first();
        $position = Position::query()->firstOrFail();
        $location = WorkLocation::query()->firstOrFail();

        $this->empSick = $this->makeEmployee('YHS14897', 'Sari Irmayanti', $dept->id, $section?->id, $position->id, $location->id);
        $this->empMaternity = $this->makeEmployee('YHS14060', 'Anggi Handayani', $dept->id, $section?->id, $position->id, $location->id);
        $this->empIjin = $this->makeEmployee('YHS16330', 'Revan', $dept->id, $section?->id, $position->id, $location->id);
        $this->empConflict = $this->makeEmployee('YHS14991', 'Wina Nurhayati', $dept->id, $section?->id, $position->id, $location->id);
        $this->empAlpa = $this->makeEmployee('YHS16431', 'Leni Haryani', $dept->id, $section?->id, $position->id, $location->id);
        $this->empLocked = $this->makeEmployee('YHS15001', 'Budi Terkunci', $dept->id, $section?->id, $position->id, $location->id);
    }

    public function test_parses_daily_sheets_reconciles_fingerprint_preserves_conflicts_and_merges_leaves_idempotently(): void
    {
        $this->actingAs($this->hrdAdmin);

        // Seed fingerprint-imported records BEFORE Excel reconciliation:
        // 1. empSick & empIjin have UNEXCUSED_ABSENT from fingerprint (must be reconciled to SICK_VERIFIED / EXCUSED_LEAVE)
        foreach (['2026-11-06', '2026-11-09'] as $d) {
            AttendanceSchedule::query()->create([
                'employee_id' => $this->empSick->id,
                'work_date' => $d,
                'shift_code' => 'SHIFT-REG',
                'scheduled_start' => '07:30:00',
                'scheduled_end' => '16:30:00',
                'scheduled_minutes' => 480,
                'break_minutes' => 60,
                'is_working_day' => true,
                'source' => 'fingerprint_import',
                'created_by' => $this->hrdAdmin->id,
            ]);
            AttendanceRecord::query()->create([
                'employee_id' => $this->empSick->id,
                'attendance_date' => $d,
                'status' => AttendanceStatus::UNEXCUSED_ABSENT,
                'source' => 'fingerprint_import',
                'is_locked' => false,
                'recorded_by' => $this->hrdAdmin->id,
            ]);
        }

        AttendanceSchedule::query()->create([
            'employee_id' => $this->empIjin->id,
            'work_date' => '2026-11-06',
            'shift_code' => 'SHIFT-JUMAT',
            'scheduled_start' => '07:30:00',
            'scheduled_end' => '17:00:00',
            'scheduled_minutes' => 480,
            'break_minutes' => 90,
            'is_working_day' => true,
            'source' => 'fingerprint_import',
            'created_by' => $this->hrdAdmin->id,
        ]);
        AttendanceRecord::query()->create([
            'employee_id' => $this->empIjin->id,
            'attendance_date' => '2026-11-06',
            'status' => AttendanceStatus::UNEXCUSED_ABSENT,
            'source' => 'fingerprint_import',
            'is_locked' => false,
            'recorded_by' => $this->hrdAdmin->id,
        ]);

        // 2. empConflict has a REAL LATE fingerprint scan on 2026-11-06 -> MUST BE PRESERVED (Rule A1)!
        AttendanceRecord::query()->create([
            'employee_id' => $this->empConflict->id,
            'attendance_date' => '2026-11-06',
            'clock_in' => '08:21:58',
            'clock_out' => '15:33:26',
            'late_minutes' => 51,
            'actual_work_minutes' => 371,
            'status' => AttendanceStatus::LATE,
            'fingerprint_device_id' => 'FP-YHS-CSV',
            'source' => 'fingerprint_import',
            'is_locked' => false,
            'recorded_by' => $this->hrdAdmin->id,
        ]);

        // 3. empLocked has a LOCKED record on 2026-11-06 -> MUST BE SKIPPED!
        AttendanceRecord::query()->create([
            'employee_id' => $this->empLocked->id,
            'attendance_date' => '2026-11-06',
            'status' => AttendanceStatus::UNEXCUSED_ABSENT,
            'source' => 'fingerprint_import',
            'is_locked' => true,
            'recorded_by' => $this->hrdAdmin->id,
        ]);

        // 4. empMaternity has NO schedules and NO attendance records at all (long maternity leave, 0 scans)

        $xlsxPath = $this->buildTestWorkbook(storage_path('framework/testing/test-detail-absen.xlsx'));
        $service = app(DailyAbsenceExcelImportService::class);

        // STEP A: Dry-Run preview with filterMonth = 2026-11 writes NOTHING to DB
        $preview = $service->previewFromPath($xlsxPath, 'detail_absen.xlsx', '2026-11');

        $this->assertTrue($preview['dry_run']);
        $this->assertSame(5, $preview['total_sheets_in_workbook']); // Sheet2, 09-11, 06-11, 30-10, Sheet3
        $this->assertSame(3, $preview['total_date_sheets_found']);
        $this->assertCount(2, $preview['processed_sheets']); // 06-11 and 09-11 only
        $this->assertCount(1, $preview['out_of_period_sheets']); // 30-10-2026 excluded
        $this->assertSame('30-10-2026', $preview['out_of_period_sheets'][0]['sheet']);
        $this->assertSame(['Sheet2', 'Sheet3'], $preview['ignored_sheets']);
        $this->assertSame(1, $preview['merged_multiline_diagnoses']);
        $this->assertSame(1, $preview['conflicts_count']);
        $this->assertSame('YHS14991', $preview['conflicts'][0]['employee_code']);
        $this->assertSame('08:21', $preview['conflicts'][0]['clock_in']);
        $this->assertSame(1, $preview['skipped_locked']);
        $this->assertSame(0, LeaveRecord::query()->count());
        $this->assertSame(0, AuditLog::query()->where('action', 'hrd_daily_absence_excel_imported')->count());

        // STEP B: Commit import for 2026-11
        $result = $service->importFromPath($xlsxPath, 'detail_absen.xlsx', '2026-11', $this->hrdAdmin->id);

        $this->assertFalse($result['dry_run']);
        $this->assertSame(3, $result['reconciled_from_absent']); // empSick x2 + empIjin x1
        $this->assertSame(3, $result['created_new']); // empMaternity x2 + empAlpa x1
        $this->assertSame(1, $result['conflicts_count']);
        $this->assertSame(1, $result['skipped_locked']);

        // Verify scratchpad below merge (row 23) & Column R were completely ignored!
        $this->assertSame(0, AttendanceRecord::query()->where('notes', 'like', '%Yeni A%')->count());

        // Verify empSick reconciled to SICK_VERIFIED with merged multi-line diagnosis!
        $sickNov6 = AttendanceRecord::query()
            ->where('employee_id', $this->empSick->id)
            ->whereDate('attendance_date', '2026-11-06')
            ->firstOrFail();
        $this->assertSame(AttendanceStatus::SICK_VERIFIED, $sickNov6->status);
        $this->assertSame(DailyAbsenceExcelImportService::SOURCE_NAME, $sickNov6->source);
        $this->assertStringContainsString('ABSES (Benjolan akibat infeksi bakteri)', (string) $sickNov6->notes);

        // Verify empIjin ('Ijin') mapped to EXCUSED_LEAVE (Rule A2: zero attendance penalty!)
        $ijinRec = AttendanceRecord::query()
            ->where('employee_id', $this->empIjin->id)
            ->whereDate('attendance_date', '2026-11-06')
            ->firstOrFail();
        $this->assertSame(AttendanceStatus::EXCUSED_LEAVE, $ijinRec->status);

        // Verify empConflict fingerprint LATE scan was NOT overwritten (Rule A1!)
        $conflictRec = AttendanceRecord::query()
            ->where('employee_id', $this->empConflict->id)
            ->whereDate('attendance_date', '2026-11-06')
            ->firstOrFail();
        $this->assertSame(AttendanceStatus::LATE, $conflictRec->status);
        $this->assertSame('08:21:58', $conflictRec->clock_in);
        $this->assertSame('fingerprint_import', $conflictRec->source);

        // Verify empLocked was NOT modified
        $lockedRec = AttendanceRecord::query()
            ->where('employee_id', $this->empLocked->id)
            ->whereDate('attendance_date', '2026-11-06')
            ->firstOrFail();
        $this->assertSame(AttendanceStatus::UNEXCUSED_ABSENT, $lockedRec->status);

        // Verify empMaternity got missing schedules + EXCUSED_LEAVE + 1 continuous Fri->Mon LeaveRecord!
        $this->assertSame(2, AttendanceSchedule::query()->where('employee_id', $this->empMaternity->id)->count());
        $matLeave = LeaveRecord::query()->where('employee_id', $this->empMaternity->id)->get();
        $this->assertCount(1, $matLeave);
        $this->assertSame(LeaveType::MATERNITY, $matLeave[0]->leave_type);
        $this->assertSame('2026-11-06', $matLeave[0]->start_date->toDateString());
        $this->assertSame('2026-11-09', $matLeave[0]->end_date->toDateString());
        $this->assertSame(2, $matLeave[0]->total_days); // Fri + Mon only (Sat & Sun excluded)
        $this->assertSame(LeaveApprovalStatus::APPROVED, $matLeave[0]->approval_status);
        $this->assertTrue($matLeave[0]->is_excused);

        // Verify HrdScoringService gives 100.00 Attendance & Punctuality for reconciled empIjin and empMaternity!
        $scoring = app(HrdScoringService::class);
        $ijinEval = $scoring->evaluate($this->empIjin, '2026-11-01', '2026-11-30');
        $this->assertTrue($ijinEval['is_complete']);
        $this->assertSame('100.00', $ijinEval['indicators']['HRD-ATT']['score']);
        $this->assertSame(0, $ijinEval['metrics']['unexcused_absent_days']);

        $matEval = $scoring->evaluate($this->empMaternity, '2026-11-01', '2026-11-30');
        $this->assertTrue($matEval['is_complete']);
        $this->assertSame('100.00', $matEval['indicators']['HRD-ATT']['score']);

        // Verify AuditLog recorded
        $this->assertSame(1, AuditLog::query()->where('action', 'hrd_daily_absence_excel_imported')->count());

        // STEP C: Idempotent Re-import of exact same workbook produces ZERO duplicate LeaveRecords!
        $leaveCountBefore = LeaveRecord::query()->count();
        $second = $service->importFromPath($xlsxPath, 'detail_absen.xlsx', '2026-11', $this->hrdAdmin->id);

        $this->assertSame($leaveCountBefore, LeaveRecord::query()->count());
        $this->assertSame(0, $second['leave_sync']['created']);
        $this->assertSame(0, $second['leave_sync']['updated']);
        $this->assertSame($leaveCountBefore, $second['leave_sync']['unchanged']);
    }

    public function test_correction_reupload_updates_status_and_cleans_stale_auto_leave_without_touching_manual_leave(): void
    {
        $this->actingAs($this->hrdAdmin);

        // Create a manual HRD LeaveRecord for empMaternity that must NEVER be deleted
        $manualLeave = LeaveRecord::query()->create([
            'employee_id' => $this->empMaternity->id,
            'leave_type' => LeaveType::ANNUAL,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-03',
            'total_days' => 2,
            'approval_status' => LeaveApprovalStatus::APPROVED,
            'is_excused' => true,
            'reason' => 'Cuti manual HRD',
            'approved_by' => $this->hrdAdmin->id,
            'approved_at' => now(),
            'approval_notes' => 'Disetujui langsung oleh HRD',
            'created_by' => $this->hrdAdmin->id,
        ]);

        $pathV1 = storage_path('framework/testing/test-reupload-v1.xlsx');
        $pathV2 = storage_path('framework/testing/test-reupload-v2.xlsx');

        // V1: empAlpa marked SAKIT on 2026-11-10
        $this->writeSingleDayWorkbook($pathV1, '10-11-2026', alpa: [], sakit: [['YHS16431', 'Leni H', 'Sewing L01', 'ISPA']], cuti: []);
        $service = app(DailyAbsenceExcelImportService::class);
        $service->importFromPath($pathV1, 'v1.xlsx', '2026-11', $this->hrdAdmin->id);

        $this->assertSame(1, LeaveRecord::query()->where('employee_id', $this->empAlpa->id)->count());

        // V2: HRD corrects empAlpa on 2026-11-10 from SAKIT -> ALPA
        $this->writeSingleDayWorkbook($pathV2, '10-11-2026', alpa: [['YHS16431', 'Leni H', 'Sewing L01']], sakit: [], cuti: []);
        $resV2 = $service->importFromPath($pathV2, 'v2.xlsx', '2026-11', $this->hrdAdmin->id);

        $rec = AttendanceRecord::query()
            ->where('employee_id', $this->empAlpa->id)
            ->whereDate('attendance_date', '2026-11-10')
            ->firstOrFail();
        $this->assertSame(AttendanceStatus::UNEXCUSED_ABSENT, $rec->status);
        $this->assertSame(0, LeaveRecord::query()->where('employee_id', $this->empAlpa->id)->count());
        $this->assertSame(1, $resV2['leave_sync']['cleaned_stale']);

        // Manual HRD leave remains completely untouched!
        $this->assertDatabaseHas('leave_records', ['id' => $manualLeave->id]);
    }

    public function test_retroactive_sakit_nx_reclassifies_preceding_alpa_days_across_weekend_and_multiday_streaks(): void
    {
        $this->actingAs($this->hrdAdmin);

        $dept = Department::query()->firstOrFail();
        $section = Section::query()->where('department_id', $dept->id)->first();
        $position = Position::query()->firstOrFail();
        $location = WorkLocation::query()->firstOrFail();

        // Exact user case: YHS15348 Dimas A (Fri 27-11 ALPA -> Mon 30-11 SAKIT 2x DYSPEPSIA)
        $dimas = $this->makeEmployee('YHS15348', 'Dimas Arya Putra', $dept->id, $section?->id, $position->id, $location->id);
        // Multi-day streak + unrelated earlier ALPA (12-11 must stay ALPA, 24-11 & 25-11 become SAKIT from 26-11 3x)
        $jihan = $this->makeEmployee('YHS15803', 'Jihan', $dept->id, $section?->id, $position->id, $location->id);

        foreach (['2026-11-27', '2026-11-30'] as $d) {
            AttendanceSchedule::query()->create([
                'employee_id' => $dimas->id,
                'work_date' => $d,
                'shift_code' => 'SHIFT-REG',
                'scheduled_start' => '07:30:00',
                'scheduled_end' => '16:30:00',
                'scheduled_minutes' => 480,
                'break_minutes' => 60,
                'is_working_day' => true,
                'source' => 'fingerprint_import',
                'created_by' => $this->hrdAdmin->id,
            ]);
            AttendanceRecord::query()->create([
                'employee_id' => $dimas->id,
                'attendance_date' => $d,
                'status' => AttendanceStatus::UNEXCUSED_ABSENT,
                'source' => 'fingerprint_import',
                'is_locked' => false,
                'recorded_by' => $this->hrdAdmin->id,
            ]);
        }

        $tmpPath = storage_path('framework/testing/test-retroactive-nx.xlsx');
        @mkdir(dirname($tmpPath), 0777, true);
        $spreadsheet = new Spreadsheet;

        $s12 = $spreadsheet->getActiveSheet();
        $s12->setTitle('12-11-2026');
        $this->setupStandardHeaders($s12, 21);
        $s12->fromArray(['YHS15803', 'Jihan', 'Finishing'], null, 'C2'); // Unrelated ALPA

        $s24 = $spreadsheet->createSheet();
        $s24->setTitle('24-11-2026');
        $this->setupStandardHeaders($s24, 21);
        $s24->fromArray(['YHS15803', 'Jihan', 'Finishing'], null, 'C2');

        $s25 = $spreadsheet->createSheet();
        $s25->setTitle('25-11-2026');
        $this->setupStandardHeaders($s25, 21);
        $s25->fromArray(['YHS15803', 'Jihan 2x', 'Finishing'], null, 'C2');

        $s26 = $spreadsheet->createSheet();
        $s26->setTitle('26-11-2026');
        $this->setupStandardHeaders($s26, 21);
        $s26->fromArray(['YHS15803', 'Jihan 3x', 'Finishing', 'SINUSITIS'], null, 'G2');

        $s27 = $spreadsheet->createSheet();
        $s27->setTitle('27-11-2026');
        $this->setupStandardHeaders($s27, 21);
        $s27->fromArray(['YHS15348', 'Dimas A', 'QC'], null, 'C2'); // Friday ALPA

        $s30 = $spreadsheet->createSheet();
        $s30->setTitle('30-11-2026 ');
        $this->setupStandardHeaders($s30, 21);
        $s30->fromArray(['YHS15348', 'Dimas A 2x', 'QC', 'DYSPEPSIA (Maag)'], null, 'G2'); // Monday SAKIT 2x

        (new Xlsx($spreadsheet))->save($tmpPath);

        $service = app(DailyAbsenceExcelImportService::class);
        $res = $service->importFromPath($tmpPath, 'retro.xlsx', '2026-11', $this->hrdAdmin->id);

        // 3 days retroactively converted: Dimas 27-11 + Jihan 24-11 & 25-11
        $this->assertSame(3, $res['retroactive_reclassifications_count']);
        $this->assertSame(1, $res['counts_by_block']['ALPA']); // Only Jihan 12-11 remains ALPA
        $this->assertSame(5, $res['counts_by_block']['SAKIT']); // Dimas x2 + Jihan x3

        // Verify YHS15348 on Fri 2026-11-27 AND Mon 2026-11-30 are BOTH SICK_VERIFIED!
        $dimas27 = AttendanceRecord::query()->where('employee_id', $dimas->id)->whereDate('attendance_date', '2026-11-27')->firstOrFail();
        $dimas30 = AttendanceRecord::query()->where('employee_id', $dimas->id)->whereDate('attendance_date', '2026-11-30')->firstOrFail();
        $this->assertSame(AttendanceStatus::SICK_VERIFIED, $dimas27->status);
        $this->assertSame(AttendanceStatus::SICK_VERIFIED, $dimas30->status);
        $this->assertStringContainsString('DYSPEPSIA (Maag)', (string) $dimas27->notes);
        $this->assertStringContainsString('Diubah otomatis dari Alpa', (string) $dimas27->notes);

        // Merged into 1 continuous LeaveRecord spanning Fri 27-11 -> Mon 30-11 (2 working days, Sat/Sun excluded)
        $dimasLeaves = LeaveRecord::query()->where('employee_id', $dimas->id)->get();
        $this->assertCount(1, $dimasLeaves);
        $this->assertSame('2026-11-27', $dimasLeaves[0]->start_date->toDateString());
        $this->assertSame('2026-11-30', $dimasLeaves[0]->end_date->toDateString());
        $this->assertSame(2, $dimasLeaves[0]->total_days);
        $this->assertSame(LeaveType::SICK_DOCTOR, $dimasLeaves[0]->leave_type);

        // Dimas gets 100.00 HRD Attendance score (0 Alpha!)
        $dimasEval = app(HrdScoringService::class)->evaluate($dimas, '2026-11-01', '2026-11-30');
        $this->assertTrue($dimasEval['is_complete']);
        $this->assertSame(0, $dimasEval['metrics']['unexcused_absent_days']);
        $this->assertSame('100.00', $dimasEval['indicators']['HRD-ATT']['score']);

        // Jihan's unrelated 12-11 MUST remain UNEXCUSED_ABSENT while 24-11 & 25-11 became SICK_VERIFIED
        $jihan12 = AttendanceRecord::query()->where('employee_id', $jihan->id)->whereDate('attendance_date', '2026-11-12')->firstOrFail();
        $jihan24 = AttendanceRecord::query()->where('employee_id', $jihan->id)->whereDate('attendance_date', '2026-11-24')->firstOrFail();
        $this->assertSame(AttendanceStatus::UNEXCUSED_ABSENT, $jihan12->status);
        $this->assertSame(AttendanceStatus::SICK_VERIFIED, $jihan24->status);

        @unlink($tmpPath);
    }

    public function test_incremental_single_sheet_sakit_2x_promotes_previous_excel_alpa_in_db(): void
    {
        $this->actingAs($this->hrdAdmin);

        $pathDay1 = storage_path('framework/testing/test-inc-day1.xlsx');
        $pathDay2 = storage_path('framework/testing/test-inc-day2.xlsx');

        // Upload 1: Only Friday 27-11 sheet where empAlpa is ALPA
        $this->writeSingleDayWorkbook($pathDay1, '27-11-2026', alpa: [['YHS16431', 'Leni H', 'Sewing L01']], sakit: [], cuti: []);
        $service = app(DailyAbsenceExcelImportService::class);
        $service->importFromPath($pathDay1, 'day1.xlsx', '2026-11', $this->hrdAdmin->id);

        $rec27 = AttendanceRecord::query()->where('employee_id', $this->empAlpa->id)->whereDate('attendance_date', '2026-11-27')->firstOrFail();
        $this->assertSame(AttendanceStatus::UNEXCUSED_ABSENT, $rec27->status);

        // Upload 2: Only Monday 30-11 sheet where empAlpa is SAKIT 'Leni H 2x' (27-11 NOT in workbook!)
        $this->writeSingleDayWorkbook($pathDay2, '30-11-2026', alpa: [], sakit: [['YHS16431', 'Leni H 2x', 'Sewing L01', 'GASTRITIS']], cuti: []);
        $res2 = $service->importFromPath($pathDay2, 'day2.xlsx', '2026-11', $this->hrdAdmin->id);

        $this->assertSame(1, $res2['retroactive_reclassifications_count']);
        $this->assertTrue($res2['retroactive_reclassifications'][0]['via_db_fallback']);

        $rec27->refresh();
        $this->assertSame(AttendanceStatus::SICK_VERIFIED, $rec27->status);
        $this->assertStringContainsString('GASTRITIS', (string) $rec27->notes);

        $leaves = LeaveRecord::query()->where('employee_id', $this->empAlpa->id)->get();
        $this->assertCount(1, $leaves);
        $this->assertSame('2026-11-27', $leaves[0]->start_date->toDateString());
        $this->assertSame('2026-11-30', $leaves[0]->end_date->toDateString());

        @unlink($pathDay1);
        @unlink($pathDay2);
    }

    public function test_livewire_hrd_assessment_center_preview_and_import_flow_with_rbac(): void
    {
        $xlsxPath = $this->buildTestWorkbook(storage_path('framework/testing/test-livewire-absen.xlsx'));
        $uploaded = UploadedFile::fake()->createWithContent(
            'detail_absen.xlsx',
            (string) file_get_contents($xlsxPath)
        );

        // 1. HRD Admin can open modal, preview (dry-run), and commit import
        $this->actingAs($this->hrdAdmin);

        Livewire::test(HrdAssessmentCenter::class)
            ->set('selectedMonth', '2026-11')
            ->call('openAbsenceExcelModal')
            ->assertSet('showAbsenceExcelModal', true)
            ->set('absence_excel_file', $uploaded)
            ->call('previewAbsenceExcel')
            ->assertHasNoErrors()
            ->assertSet('absencePreview.dry_run', true)
            ->assertSet('absencePreview.total_date_sheets_found', 3)
            ->assertSee('Pratinjau (Dry-Run')
            ->call('runAbsenceExcelImport')
            ->assertHasNoErrors()
            ->assertSet('absencePreview', null)
            ->assertSet('absenceImportResult.dry_run', false)
            ->assertSee('Rekonsiliasi &amp; Impor Berhasil Disimpan', false)
            ->call('setTab', 'leaves')
            ->assertDontSee('Tidak mengurangi skor absensi');

        $this->assertGreaterThan(0, AttendanceRecord::query()->where('source', DailyAbsenceExcelImportService::SOURCE_NAME)->count());
        @unlink($xlsxPath);

        // 2. Non-HRD user without hrd.view gets 403 on mount
        $qcUser = User::factory()->create(['is_active' => true]);
        $qcUser->assignRole(RoleName::QC_ADMIN->value);
        $this->actingAs($qcUser);

        Livewire::test(HrdAssessmentCenter::class)
            ->assertForbidden();

        // 3. Management user (can view HRD, cannot manage) gets 403 when attempting to open absence import modal
        $mgmt = User::factory()->create(['is_active' => true]);
        $mgmt->assignRole(RoleName::MANAGEMENT->value);
        $this->actingAs($mgmt);

        Livewire::test(HrdAssessmentCenter::class)
            ->assertOk()
            ->call('openAbsenceExcelModal')
            ->assertForbidden();
    }

    /**
     * Build a realistic multi-sheet workbook mirroring PT YoungHyun Star's exact detail_absen.xlsx layout:
     * - Sheet2 (empty -> ignored)
     * - '09-11-2026 ' (trailing space, Monday)
     * - '06-11-2026  ' (trailing spaces, Friday, multi-line diagnosis, conflict, locked, scratchpad below merge & Col R)
     * - '30-10-2026 ' (out-of-period October sheet)
     * - Sheet3 (email template -> ignored)
     */
    private function buildTestWorkbook(string $path): string
    {
        @mkdir(dirname($path), 0777, true);
        $spreadsheet = new Spreadsheet;

        // Sheet 0: empty Sheet2
        $s0 = $spreadsheet->getActiveSheet();
        $s0->setTitle('Sheet2');

        // Sheet 1: '09-11-2026 ' (Monday)
        $s1 = $spreadsheet->createSheet();
        $s1->setTitle('09-11-2026 ');
        $this->setupStandardHeaders($s1, 21);
        $s1->fromArray(['YHS16431', 'Leni H 2x', 'Sewing L01'], null, 'C2');
        $s1->fromArray(['YHS14897', 'Sari I 2x', 'Sewing L07', 'ABSES'], null, 'G2');
        $s1->fromArray(['YHS14060', 'Anggi H', 'Cuti Melahirkan', 'Sewing L03'], null, 'L2');
        $this->writeScratchpadNoise($s1, 23);

        // Sheet 2: '06-11-2026  ' (Friday)
        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('06-11-2026  ');
        $this->setupStandardHeaders($s2, 21);
        // ALPA: conflict employee (has LATE scan) + locked employee
        $s2->fromArray(['YHS14991', 'Wina N', 'Packing'], null, 'C2');
        $s2->fromArray(['YHS15001', 'Budi T', 'Packing'], null, 'C3');
        // SAKIT: empSick with multi-line wrapped diagnosis spanning Row 2 -> Row 3 (empty G3, text in J3)
        $s2->fromArray(['YHS14897', 'Sari I', 'Sewing L07', 'ABSES (Benjolan'], null, 'G2');
        $s2->setCellValue('J3', 'akibat infeksi bakteri)');
        // CUTI & IZIN: empMaternity (Cuti Melahirkan) + empIjin (Ijin)
        $s2->fromArray(['YHS14060', 'Anggi H', 'Cuti Melahirkan', 'Sewing L03'], null, 'L2');
        $s2->fromArray(['YHS16330', 'Revan', 'Ijin', 'Sewing L14'], null, 'L3');
        $this->writeScratchpadNoise($s2, 23);

        // Sheet 3: '30-10-2026 ' (October - out of period for 2026-11)
        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('30-10-2026 ');
        $this->setupStandardHeaders($s3, 21);
        $s3->fromArray(['YHS16431', 'Leni H', 'Sewing L01'], null, 'C2');

        // Sheet 4: Sheet3 (old email template)
        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('Sheet3');
        $s4->setCellValue('B2', 'Dear All, Please find on the attachment Absent Report 2023');

        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $alpa
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $sakit
     * @param  list<array{0: string, 1: string, 2: string, 3: string}>  $cuti
     */
    private function writeSingleDayWorkbook(string $path, string $sheetTitle, array $alpa, array $sakit, array $cuti): void
    {
        @mkdir(dirname($path), 0777, true);
        $spreadsheet = new Spreadsheet;
        $s = $spreadsheet->getActiveSheet();
        $s->setTitle($sheetTitle);
        $this->setupStandardHeaders($s, 21);

        foreach ($alpa as $idx => $row) {
            $s->fromArray($row, null, 'C'.(2 + $idx));
        }
        foreach ($sakit as $idx => $row) {
            $s->fromArray($row, null, 'G'.(2 + $idx));
        }
        foreach ($cuti as $idx => $row) {
            $s->fromArray($row, null, 'L'.(2 + $idx));
        }

        (new Xlsx($spreadsheet))->save($path);
    }

    private function setupStandardHeaders(Worksheet $sheet, int $endRow): void
    {
        $sheet->setCellValue('B2', 'ALPA');
        $sheet->mergeCells("B2:B{$endRow}");
        $sheet->setCellValue('F2', 'SAKIT');
        $sheet->mergeCells("F2:F{$endRow}");
        $sheet->setCellValue('K2', 'CUTI & IZIN');
        $sheet->mergeCells("K2:K{$endRow}");
    }

    private function writeScratchpadNoise(Worksheet $sheet, int $startRow): void
    {
        // Identical scratchpad copy-paste below merge + Column R notes that MUST be ignored!
        $sheet->setCellValue("C{$startRow}", 'Yeni A (14892)');
        $sheet->setCellValue('C'.($startRow + 1), 'YHS16431'); // Even a valid NIK below the merge boundary must be ignored!
        $sheet->setCellValue('R3', 'Imas M (14956)');
        $sheet->setCellValue('R4', 'YHS14991');
    }

    private function makeEmployee(string $code, string $name, int $deptId, ?int $sectionId, int $positionId, int $locationId): Employee
    {
        $digits = str_pad((string) preg_replace('/\D+/', '', $code), 10, '0', STR_PAD_LEFT);

        return Employee::query()->create([
            'employee_code' => $code,
            'nik' => '320211'.$digits,
            'full_name' => $name,
            'gender' => 'P',
            'department_id' => $deptId,
            'section_id' => $sectionId,
            'position_id' => $positionId,
            'work_location_id' => $locationId,
            'employment_type' => EmploymentType::PKWT,
            'employment_status' => EmploymentStatus::ACTIVE,
            'join_date' => '2025-01-01',
        ]);
    }
}
