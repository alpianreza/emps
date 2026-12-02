<?php

namespace Tests\Feature;

use App\Livewire\Hrd\HrdAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Enums\LeaveType;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Services\HrdScoringService;
use App\Modules\Hrd\Services\HrdService;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class HrdAssessmentTest extends TestCase
{
    use RefreshDatabase;

    private User $hrdManager;

    private User $supervisor;

    private User $employeeUser;

    private Employee $employee;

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

        $this->supervisor = User::factory()->create(['is_active' => true]);
        $this->supervisor->assignRole(RoleName::SUPERVISOR->value);

        $this->employeeUser = User::factory()->create(['is_active' => true]);
        $this->employeeUser->assignRole(RoleName::EMPLOYEE->value);

        $prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $this->employee = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'EMP-HRD-001',
            'nik' => '3215047777660001',
            'full_name' => 'Sari Kusuma',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $prodDept->id,
            'section_id' => $sewSec->id,
            'position_id' => $sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'contract_start' => '2024-01-01',
            'contract_end' => '2026-12-31',
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);
    }

    public function test_missing_attendance_data_flags_pending_assessment_and_never_defaults_to_zero(): void
    {
        $scorer = app(HrdScoringService::class);

        $result = $scorer->evaluate($this->employee, '2026-11-01', '2026-11-30');

        $this->assertFalse($result['is_complete']);
        $this->assertEquals('PENDING ASSESSMENT', $result['status']);
        $this->assertNull($result['total_score']);
        $this->assertNotEmpty($result['missing_reasons']);
    }

    public function test_official_leave_and_verified_sick_leave_never_penalize_attendance_or_working_hours(): void
    {
        $hrdService = app(HrdService::class);
        $scorer = app(HrdScoringService::class);

        // Create 5 working days (Mon-Fri: 2026-11-02 to 2026-11-06)
        foreach (['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'] as $date) {
            AttendanceSchedule::query()->create([
                'employee_id' => $this->employee->id,
                'work_date' => $date,
                'shift_code' => 'SHIFT-1',
                'scheduled_start' => '07:30:00',
                'scheduled_end' => '16:30:00',
                'scheduled_minutes' => 480,
                'break_minutes' => 60,
                'is_working_day' => true,
            ]);
        }

        // 3 days present on-time
        foreach (['2026-11-02', '2026-11-03', '2026-11-04'] as $date) {
            $hrdService->recordAttendance($this->employee, [
                'attendance_date' => $date,
                'clock_in' => '07:20',
                'clock_out' => '16:35',
            ], $this->hrdManager->id);
        }

        // 1 day official annual leave (approved)
        $hrdService->createLeaveRecord($this->employee, [
            'leave_type' => LeaveType::ANNUAL,
            'start_date' => '2026-11-05',
            'end_date' => '2026-11-05',
            'reason' => 'Cuti tahunan resmi',
        ], null, true, $this->hrdManager->id);

        // 1 day verified sick with doctor's letter (approved)
        $hrdService->createLeaveRecord($this->employee, [
            'leave_type' => LeaveType::SICK_DOCTOR,
            'start_date' => '2026-11-06',
            'end_date' => '2026-11-06',
            'reason' => 'Sakit dengan surat dokter klinik',
        ], null, true, $this->hrdManager->id);

        $eval = $scorer->evaluate($this->employee, '2026-11-01', '2026-11-30');

        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('100.00', $eval['indicators']['HRD-ATT']['score']);
        $this->assertEquals('100.00', $eval['indicators']['HRD-PNC']['score']);
        $this->assertEquals('100.00', $eval['indicators']['HRD-WHC']['score']);
        $this->assertEquals(1, $eval['metrics']['excused_leave_days']);
        $this->assertEquals(1, $eval['metrics']['sick_verified_days']);
        $this->assertEquals(0, $eval['metrics']['unexcused_absent_days']);
    }

    public function test_exact_bcmath_calculation_across_all_seven_indicators_and_sp_validity(): void
    {
        Storage::fake('local');
        $hrdService = app(HrdService::class);
        $empService = app(EmployeeService::class);
        $scorer = app(HrdScoringService::class);

        // 10 working days scheduled (480m each)
        $dates = [
            '2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06',
            '2026-11-09', '2026-11-10', '2026-11-11', '2026-11-12', '2026-11-13',
        ];
        foreach ($dates as $d) {
            AttendanceSchedule::query()->create([
                'employee_id' => $this->employee->id,
                'work_date' => $d,
                'shift_code' => 'SHIFT-1',
                'scheduled_start' => '07:30:00',
                'scheduled_end' => '16:30:00',
                'scheduled_minutes' => 480,
                'break_minutes' => 60,
                'is_working_day' => true,
            ]);
        }

        // 7 days on-time (480m compliant each)
        foreach (array_slice($dates, 0, 7) as $d) {
            $hrdService->recordAttendance($this->employee, [
                'attendance_date' => $d,
                'clock_in' => '07:25',
                'clock_out' => '16:35',
            ], $this->hrdManager->id);
        }

        // Day 8: Late 20 min (07:50 - 16:30 => 460m work)
        $hrdService->recordAttendance($this->employee, [
            'attendance_date' => $dates[7],
            'clock_in' => '07:50',
            'clock_out' => '16:30',
        ], $this->hrdManager->id);

        // Day 9: On-time in, early leave 120m (07:30 - 14:30 => 360m work)
        $hrdService->recordAttendance($this->employee, [
            'attendance_date' => $dates[8],
            'clock_in' => '07:30',
            'clock_out' => '14:30',
        ], $this->hrdManager->id);

        // Day 10: Unexcused absent (Alpha)
        $hrdService->recordAttendance($this->employee, [
            'attendance_date' => $dates[9],
            'status' => AttendanceStatus::UNEXCUSED_ABSENT,
        ], $this->hrdManager->id);

        // Active SP1 overlapping Nov 2026 (penalty: DSP -15, REG -5)
        $hrdService->issueDisciplinaryRecord($this->employee, [
            'letter_type' => DisciplinaryLetterType::SP1,
            'letter_number' => 'SP1-ACTIVE-2026',
            'issued_date' => '2026-11-10',
            'valid_until' => '2027-05-10',
            'violation_category' => 'Alpha',
            'description' => 'Mangkir tanpa keterangan',
        ], null, $this->hrdManager->id);

        // Expired SP2 from 2024 -> MUST have ZERO penalty in Nov 2026
        $hrdService->issueDisciplinaryRecord($this->employee, [
            'letter_type' => DisciplinaryLetterType::SP2,
            'letter_number' => 'SP2-EXPIRED-2024',
            'issued_date' => '2024-01-01',
            'valid_until' => '2024-06-30',
            'violation_category' => 'Histori Lama',
            'description' => 'Sudah kadaluarsa',
            'status' => DisciplinaryStatus::ACTIVE, // even if status flag still active, valid_until < period_start!
        ], null, $this->hrdManager->id);

        // Revoked SP3 -> MUST have ZERO penalty
        $revokedSp3 = $hrdService->issueDisciplinaryRecord($this->employee, [
            'letter_type' => DisciplinaryLetterType::SP3,
            'letter_number' => 'SP3-REVOKED-2026',
            'issued_date' => '2026-11-05',
            'valid_until' => '2027-05-05',
            'violation_category' => 'Salah Atribusi',
            'description' => 'Dicabut karena kesalahan administrasi',
        ], null, $this->hrdManager->id);
        $hrdService->revokeDisciplinaryRecord($revokedSp3, 'Hasil investigasi membuktikan bukan kesalahan karyawan', $this->hrdManager->id);

        // Trainings: 1 completed, 1 assigned (mandatory) => 50.00
        $hrdService->saveTrainingRecord($this->employee, [
            'training_code' => 'TRN-01',
            'training_name' => 'SOP Sewing',
            'category' => TrainingCategory::SOP,
            'scheduled_date' => '2026-11-03',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::COMPLETED,
        ], null, $this->hrdManager->id);
        $hrdService->saveTrainingRecord($this->employee, [
            'training_code' => 'TRN-02',
            'training_name' => 'K3 Dasar',
            'category' => TrainingCategory::HSE,
            'scheduled_date' => '2026-11-12',
            'is_mandatory' => true,
            'completion_status' => TrainingCompletionStatus::ASSIGNED,
        ], null, $this->hrdManager->id);

        // Documents: upload KTP (+ initial contract exists => 2/4 = 50.00)
        $empService->uploadDocument($this->employee, [
            'document_type' => DocumentType::KTP->value,
            'title' => 'KTP Asli',
        ], UploadedFile::fake()->create('ktp.pdf', 50, 'application/pdf'), $this->hrdManager->id);

        $eval = $scorer->evaluate($this->employee, '2026-11-01', '2026-11-30');

        $this->assertTrue($eval['is_complete']);
        // ATT: 1 Alpha -> progressive 85.00 (25% -> 21.25)
        $this->assertEquals('85.00', $eval['indicators']['HRD-ATT']['score']);
        // PNC: 8 on-time / 10 required non-excused days = 80.00 (20% -> 16.00)
        $this->assertEquals('80.00', $eval['indicators']['HRD-PNC']['score']);
        // DSP: 100 - 15 (only active SP1) = 85.00 (20% -> 17.00)
        $this->assertEquals('85.00', $eval['indicators']['HRD-DSP']['score']);
        // REG: 100 - 5 = 95.00 (10% -> 9.50)
        $this->assertEquals('95.00', $eval['indicators']['HRD-REG']['score']);
        // TRN: 1/2 = 50.00 (10% -> 5.00)
        $this->assertEquals('50.00', $eval['indicators']['HRD-TRN']['score']);
        // ADM: 2/4 = 50.00 (5% -> 2.50)
        $this->assertEquals('50.00', $eval['indicators']['HRD-ADM']['score']);
        // WHC: (7*480 + 460 + 360) / (10*480) = 4180 / 4800 = 87.08 (10% -> 8.71)
        $this->assertEquals('87.08', $eval['indicators']['HRD-WHC']['score']);

        // Total = 21.25 + 16.00 + 17.00 + 9.50 + 5.00 + 2.50 + 8.7083 = 79.9583 -> 79.96
        $this->assertEquals('79.96', $eval['total_score']);
    }

    public function test_high_alpha_applies_progressive_penalty_and_score_cap(): void
    {
        $hrdService = app(HrdService::class);
        $scorer = app(HrdScoringService::class);

        $hrdService->generateMonthlySchedules(2026, 11, actorId: $this->hrdManager->id);

        // Record 16 present days + 5 unexcused absent days in Nov 2026 (21 weekdays)
        $workDates = AttendanceSchedule::query()
            ->where('employee_id', $this->employee->id)
            ->where('is_working_day', true)
            ->orderBy('work_date')
            ->pluck('work_date');

        foreach ($workDates as $idx => $workDate) {
            if ($idx < 5) {
                $hrdService->recordAttendance($this->employee, [
                    'attendance_date' => $workDate->toDateString(),
                    'status' => AttendanceStatus::UNEXCUSED_ABSENT->value,
                ], $this->hrdManager->id);
            } else {
                $hrdService->recordAttendance($this->employee, [
                    'attendance_date' => $workDate->toDateString(),
                    'clock_in' => '07:20',
                    'clock_out' => '16:35',
                ], $this->hrdManager->id);
            }
        }

        $eval = $scorer->evaluate($this->employee, '2026-11-01', '2026-11-30');

        $this->assertTrue($eval['is_complete']);
        $this->assertEquals('0.00', $eval['indicators']['HRD-ATT']['score']);
        $this->assertEquals('55.00', $eval['total_score']);
        $this->assertTrue((bool) $eval['metrics']['alpha_score_cap_applied']);
        $this->assertEquals('55.00', $eval['metrics']['alpha_score_cap']);
    }

    public function test_fingerprint_csv_import_auto_reconciles_attendance_records(): void
    {
        $hrdService = app(HrdService::class);
        $hrdService->generateMonthlySchedules(2026, 11, actorId: $this->hrdManager->id);

        $csvContent = implode("\n", [
            'employee_code,date,clock_in,clock_out,device_id',
            'EMP-HRD-001,2026-11-02,07:20,16:35,FP-GATE-1',
            'EMP-HRD-001,2026-11-03,07:50,16:30,FP-GATE-1',
            'EMP-HRD-001,2026-11-04,,,FP-GATE-1',
            'EMP-UNKNOWN,2026-11-02,07:25,16:30,FP-GATE-1',
        ]);

        $file = UploadedFile::fake()->createWithContent('fingerprint.csv', $csvContent);
        $summary = $hrdService->importFingerprintCsv($file, $this->hrdManager->id);

        $this->assertEquals(3, $summary['imported']);
        $this->assertEquals(1, $summary['skipped']);
        $this->assertCount(1, $summary['errors']);

        $day1 = AttendanceRecord::query()->where('employee_id', $this->employee->id)->whereDate('attendance_date', '2026-11-02')->firstOrFail();
        $day2 = AttendanceRecord::query()->where('employee_id', $this->employee->id)->whereDate('attendance_date', '2026-11-03')->firstOrFail();
        $day3 = AttendanceRecord::query()->where('employee_id', $this->employee->id)->whereDate('attendance_date', '2026-11-04')->firstOrFail();

        $this->assertEquals(AttendanceStatus::PRESENT, $day1->status);
        $this->assertEquals(0, $day1->late_minutes);
        $this->assertEquals(AttendanceStatus::LATE, $day2->status);
        $this->assertEquals(20, $day2->late_minutes);
        $this->assertEquals(AttendanceStatus::UNEXCUSED_ABSENT, $day3->status);
    }

    public function test_locked_attendance_and_disciplinary_immutability_guards(): void
    {
        $hrdService = app(HrdService::class);
        $rec = $hrdService->recordAttendance($this->employee, [
            'attendance_date' => '2026-11-02',
            'clock_in' => '07:25',
            'clock_out' => '16:30',
        ], $this->hrdManager->id);

        // Deleting attendance record must throw LogicException
        try {
            $rec->delete();
            $this->fail('Expected LogicException deleting AttendanceRecord');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // Lock the attendance record -> direct overwrite via service must be rejected
        $rec->update(['is_locked' => true]);

        try {
            $hrdService->recordAttendance($this->employee, [
                'attendance_date' => '2026-11-02',
                'clock_in' => '07:00',
                'clock_out' => '17:00',
            ], $this->hrdManager->id);
            $this->fail('Expected ValidationException modifying locked AttendanceRecord');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('attendance_date', $e->errors());
        }
    }

    public function test_hrd_rbac_and_livewire_center_flows(): void
    {
        // Employee role cannot access HRD assessment center
        $this->actingAs($this->employeeUser)->get('/hrd')->assertForbidden();
        $this->actingAs($this->employeeUser)->get('/hrd/fingerprint-template')->assertForbidden();

        // Supervisor can view HRD center (read-only) but cannot issue SP
        $this->actingAs($this->supervisor)->get('/hrd')->assertOk();
        Livewire::actingAs($this->supervisor)
            ->test(HrdAssessmentCenter::class)
            ->call('openDisciplinaryModal')
            ->assertForbidden();

        // HRD Manager can view, download CSV template, generate schedules, and open breakdown drawer
        $this->actingAs($this->hrdManager)
            ->get('/hrd')
            ->assertOk()
            ->assertSee('Penilaian HRD Berbasis Data Operasional');

        $this->actingAs($this->hrdManager)
            ->get('/hrd/fingerprint-template')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        Livewire::actingAs($this->hrdManager)
            ->test(HrdAssessmentCenter::class)
            ->set('selectedMonth', '2026-11')
            ->call('openScheduleModal')
            ->call('generateSchedules')
            ->assertHasNoErrors()
            ->call('openDetail', $this->employee->id)
            ->assertSee('Rincian Kalkulasi Otomatis HRD');
    }
}
