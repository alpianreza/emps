<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Livewire\Hrd\HrdAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Services\HrdScoringService;
use App\Modules\Hrd\Services\HrdService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\WorkLocation;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class RawFingerprintCsvImportTest extends TestCase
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

    public function test_raw_fingerprint_machine_csv_handles_regular_morning_overtime_holiday_overtime_and_security_3_shifts(): void
    {
        $hrd = User::factory()->create(['is_active' => true]);
        $hrd->assignRole(RoleName::HRD_MANAGER->value);
        $this->actingAs($hrd);

        $empService = app(EmployeeService::class);
        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $sewDept = Department::query()->firstOrCreate(
            ['code' => 'SEW-L04'],
            ['name' => 'Sewing L04', 'is_active' => true]
        );
        $sewPos = Position::query()->firstOrCreate(
            ['code' => 'POS-SEW04-OP'],
            ['department_id' => $sewDept->id, 'name' => 'Operator', 'level' => 1, 'is_active' => true]
        );

        $secDept = Department::query()->firstOrCreate(
            ['code' => 'SEC'],
            ['name' => 'Security', 'is_active' => true]
        );
        $secPos = Position::query()->firstOrCreate(
            ['code' => 'POS-SEC-OF'],
            ['department_id' => $secDept->id, 'name' => 'Security', 'level' => 1, 'is_active' => true]
        );

        $regular = $empService->createEmployee([
            'employee_code' => 'YHS14106',
            'nik' => '3202111101900001',
            'full_name' => 'Ani Jahit',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $sewDept->id,
            'position_id' => $sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $hrd->id);

        $security = $empService->createEmployee([
            'employee_code' => 'YHS13960',
            'nik' => '3202111101900002',
            'full_name' => 'Solih Security',
            'gender' => 'L',
            'join_date' => '2022-01-01',
            'department_id' => $secDept->id,
            'position_id' => $secPos->id,
            'employment_type' => EmploymentType::PKWTT,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $hrd->id);

        // Raw 3-column CSV matching PT YoungHyun Star's real fingerprint export format (no header!)
        $csvLines = [
            // Noise / failed scans
            '2026-11-01 02:16:50,,0',
            '2026-11-01 06:47:01,MASUK,',
            '2026-11-02 07:00:00,MASUK,11111', // unknown PIN

            // Security Nov 1 (Sunday): tail checkout from Oct 31 ignored, then Shift 2 (15:00-23:00)
            '2026-11-01 07:05:14,PULANG,13960',
            '2026-11-01 15:04:10,MASUK,13960',
            '2026-11-01 15:04:15,MASUK,13960',
            '2026-11-01 23:00:58,PULANG,13960',
            '2026-11-01 23:01:06,PULANG,13960',

            // Security Nov 2 (Mon): Overnight Shift 3 (early start 18:52 -> next morning 07:50) + accidental MASUK 5s later!
            '2026-11-02 18:52:15,MASUK,13960',
            '2026-11-03 07:50:36,PULANG,13960',
            '2026-11-03 07:50:41,MASUK,13960',

            // Security Nov 4 (Wed): Shift 1 (07:00-15:00)
            '2026-11-04 06:45:21,MASUK,13960',
            '2026-11-04 15:13:06,PULANG,13960',

            // Regular Nov 2 (Mon): Lembur Pagi (< 06:30) + normal checkout 16:35
            '2026-11-02 06:15:10,MASUK,14106',
            '2026-11-02 06:15:18,MASUK,14106',
            '2026-11-02 16:35:00,PULANG,14106',

            // Regular Nov 3 (Tue): Late (07:45 -> 15m late) + normal checkout 16:30
            '2026-11-03 07:45:00,MASUK,14106',
            '2026-11-03 16:30:00,PULANG,14106',

            // Regular Nov 4 (Wed): Missing scan on completed weekday -> UNEXCUSED_ABSENT

            // Regular Nov 5 (Thu): On time (07:20 -> 16:32, break 60m)
            '2026-11-05 07:20:00,MASUK,14106',
            '2026-11-05 16:32:00,PULANG,14106',

            // Regular Nov 6 (Fri): Friday 90m break (07:30-17:00), checkout 17:00 = 0 early leave, 490m worked!
            '2026-11-06 07:20:00,MASUK,14106',
            '2026-11-06 17:00:00,PULANG,14106',

            // Regular Nov 7 (Sat): Weekend Overtime (Lembur Hari Libur)
            '2026-11-07 07:10:00,MASUK,14106',
            '2026-11-07 12:00:00,PULANG,14106',
        ];

        $file = UploadedFile::fake()->createWithContent('finger_nov_2026.csv', implode("\n", $csvLines));

        $result = app(HrdService::class)->importFingerprintCsv($file, $hrd->id);

        $this->assertSame('raw_machine_csv', $result['format']);
        $this->assertSame(2, $result['matched_employees']);
        $this->assertSame(1, $result['security_employees']);
        $this->assertSame(1, $result['morning_overtime_days']);
        $this->assertSame(1, $result['holiday_overtime_days']);
        $this->assertSame(['11111'], $result['unmatched_pins']);

        // Regular Nov 2: Lembur Pagi
        $regNov2 = AttendanceRecord::query()->where('employee_id', $regular->id)->whereDate('attendance_date', '2026-11-02')->firstOrFail();
        $this->assertSame(AttendanceStatus::PRESENT, $regNov2->status);
        $this->assertSame(0, $regNov2->late_minutes);
        $this->assertTrue((bool) ($regNov2->raw_payload['is_morning_overtime'] ?? false));

        // Regular Nov 3: Late 15 minutes against 07:30
        $regNov3 = AttendanceRecord::query()->where('employee_id', $regular->id)->whereDate('attendance_date', '2026-11-03')->firstOrFail();
        $this->assertSame(AttendanceStatus::LATE, $regNov3->status);
        $this->assertSame(15, $regNov3->late_minutes);

        // Regular Nov 4: Unscanned weekday -> UNEXCUSED_ABSENT
        $regNov4 = AttendanceRecord::query()->where('employee_id', $regular->id)->whereDate('attendance_date', '2026-11-04')->firstOrFail();
        $this->assertSame(AttendanceStatus::UNEXCUSED_ABSENT, $regNov4->status);

        // Regular Nov 6 (Friday): 90m break, scheduled end 17:00, 07:20->17:00 = 580 - 90 = 490m worked, 0 early leave
        $regNov6Sched = AttendanceSchedule::query()->where('employee_id', $regular->id)->whereDate('work_date', '2026-11-06')->firstOrFail();
        $this->assertSame('SHIFT-JUMAT', $regNov6Sched->shift_code);
        $this->assertSame(90, $regNov6Sched->break_minutes);
        $this->assertSame('17:00:00', $regNov6Sched->scheduled_end);
        $this->assertSame(480, $regNov6Sched->scheduled_minutes);
        $regNov6 = AttendanceRecord::query()->where('employee_id', $regular->id)->whereDate('attendance_date', '2026-11-06')->firstOrFail();
        $this->assertSame(AttendanceStatus::PRESENT, $regNov6->status);
        $this->assertSame(0, $regNov6->early_leave_minutes);
        $this->assertSame(490, $regNov6->actual_work_minutes);

        // Regular Nov 7 (Saturday): Holiday overtime, schedule is_working_day = false
        $regNov7Sched = AttendanceSchedule::query()->where('employee_id', $regular->id)->whereDate('work_date', '2026-11-07')->firstOrFail();
        $this->assertFalse($regNov7Sched->is_working_day);
        $regNov7 = AttendanceRecord::query()->where('employee_id', $regular->id)->whereDate('attendance_date', '2026-11-07')->firstOrFail();
        $this->assertSame(AttendanceStatus::PRESENT, $regNov7->status);
        $this->assertSame(0, $regNov7->late_minutes);
        $this->assertTrue((bool) ($regNov7->raw_payload['is_holiday_overtime'] ?? false));

        // Security Nov 1 (Sunday): Shift 2 (15:00-23:00), 15:04 within 5m grace -> PRESENT
        $secNov1 = AttendanceRecord::query()->where('employee_id', $security->id)->whereDate('attendance_date', '2026-11-01')->firstOrFail();
        $this->assertSame(AttendanceStatus::PRESENT, $secNov1->status);
        $this->assertSame('SEC-SHIFT-2', $secNov1->raw_payload['shift_code']);

        // Security Nov 2: Overnight Shift 3 (18:52 -> 07:50 next day) -> 0 late minutes, 778 work minutes!
        $secNov2 = AttendanceRecord::query()->where('employee_id', $security->id)->whereDate('attendance_date', '2026-11-02')->firstOrFail();
        $this->assertSame(AttendanceStatus::PRESENT, $secNov2->status);
        $this->assertSame(0, $secNov2->late_minutes);
        $this->assertSame(778, $secNov2->actual_work_minutes);
        $this->assertSame('SEC-SHIFT-3', $secNov2->raw_payload['shift_code']);

        // Security Nov 3: Accidental MASUK 5s after checkout must NOT create a bogus shift!
        $this->assertNull(AttendanceRecord::query()->where('employee_id', $security->id)->whereDate('attendance_date', '2026-11-03')->first());
        $secNov3Sched = AttendanceSchedule::query()->where('employee_id', $security->id)->whereDate('work_date', '2026-11-03')->firstOrFail();
        $this->assertFalse($secNov3Sched->is_working_day);

        // Both employees evaluate as COMPLETE in HrdScoringService
        $scorer = app(HrdScoringService::class);
        $secEval = $scorer->evaluate($security, '2026-11-01', '2026-11-07');
        $this->assertTrue($secEval['is_complete']);
        $this->assertSame('100.00', $secEval['indicators']['HRD-ATT']['score']);
        $this->assertSame('100.00', $secEval['indicators']['HRD-PNC']['score']);

        // Livewire upload modal works smoothly and writes audit log
        $file2 = UploadedFile::fake()->createWithContent('finger_nov_2026.csv', implode("\n", $csvLines));
        Livewire::actingAs($hrd)
            ->test(HrdAssessmentCenter::class)
            ->call('openImportModal')
            ->set('csv_file', $file2)
            ->call('runCsvImport')
            ->assertHasNoErrors()
            ->assertSee('Impor Mesin Fingerprint Berhasil');

        $this->assertTrue(AuditLog::query()->where('action', 'hrd_fingerprint_raw_csv_imported')->exists());
    }
}
