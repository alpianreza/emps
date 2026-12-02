<?php

declare(strict_types=1);

namespace App\Modules\Hrd\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\LeaveRecord;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RawFingerprintCsvImportService
{
    public const REGULAR_START = '07:30:00';

    public const REGULAR_END = '16:30:00';

    public const FRIDAY_END = '17:00:00';

    public const REGULAR_BREAK_MINUTES = 60;

    public const FRIDAY_BREAK_MINUTES = 90;

    public const REGULAR_NET_MINUTES = 480;

    public const MORNING_OVERTIME_CUTOFF = '06:30:00';

    public const GRACE_MINUTES = 5;

    public const DEDUP_WINDOW_SECONDS = 600; // 10 minutes debounce for rapid duplicate scans

    /** @var array<string, array{code: string, start: string, end: string, overnight: bool}> */
    private const SECURITY_SHIFTS = [
        'S1' => ['code' => 'SEC-SHIFT-1', 'start' => '07:00:00', 'end' => '15:00:00', 'overnight' => false],
        'S2' => ['code' => 'SEC-SHIFT-2', 'start' => '15:00:00', 'end' => '23:00:00', 'overnight' => false],
        'S3' => ['code' => 'SEC-SHIFT-3', 'start' => '23:00:00', 'end' => '07:00:00', 'overnight' => true],
    ];

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Detect whether a CSV file is PT YoungHyun Star's raw fingerprint machine export format:
     * 3 columns with no header, Col 1 = YYYY-MM-DD HH:MM:SS, Col 2 = MASUK|PULANG|??|empty, Col 3 = numeric PIN.
     */
    public function isRawMachineCsv(string $filePath): bool
    {
        $fh = @fopen($filePath, 'rb');
        if (! $fh) {
            return false;
        }

        $checked = 0;
        $matched = 0;
        while (($row = fgetcsv($fh)) !== false && $checked < 10) {
            if ($row === [null] || count(array_filter($row, static fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $checked++;
            $col0 = trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) ($row[0] ?? '')));
            if (count($row) >= 3 && preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $col0)) {
                $matched++;
            }
        }
        fclose($fh);

        return $checked > 0 && $matched === $checked;
    }

    /**
     * Parse and batch-import raw fingerprint machine CSV with PT YoungHyun Star attendance rules:
     * - Regular (Non-Security): Mon-Fri 07:30-16:30 (grace 5m), <06:30 = Lembur Pagi, Sat/Sun = Lembur Hari Libur.
     * - Security (Dept SEC): 3 rotating shifts (07:00-15:00, 15:00-23:00, 23:00-07:00 overnight), 7 days/week.
     *
     * @return array{
     *   format: string,
     *   total_raw_lines: int,
     *   valid_scans: int,
     *   ignored_noise_lines: int,
     *   matched_employees: int,
     *   security_employees: int,
     *   imported: int,
     *   schedules_written: int,
     *   present_days: int,
     *   late_days: int,
     *   absent_days: int,
     *   morning_overtime_days: int,
     *   holiday_overtime_days: int,
     *   security_shifts_imported: int,
     *   skipped: int,
     *   unmatched_pins: list<string>,
     *   date_from: ?string,
     *   date_to: ?string,
     *   errors: list<string>
     * }
     */
    public function importFromPath(
        string $filePath,
        string $originalFilename = 'fingerprint.csv',
        ?int $actorId = null,
    ): array {
        $actorId ??= Auth::id();

        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw ValidationException::withMessages(['csv_file' => 'Berkas CSV fingerprint tidak ditemukan atau tidak dapat dibaca.']);
        }

        // Load all employees indexed by numeric PIN suffix & full code
        $employees = Employee::query()
            ->with('department:id,code,name')
            ->get(['id', 'employee_code', 'full_name', 'department_id', 'join_date', 'employment_status']);

        /** @var array<string, Employee> $byNumericPin */
        $byNumericPin = [];
        /** @var array<string, Employee> $byExactCode */
        $byExactCode = [];
        foreach ($employees as $emp) {
            $code = strtoupper(trim($emp->employee_code));
            $byExactCode[$code] = $emp;
            if (preg_match('/^[A-Z]+0*(\d+)$/', $code, $m)) {
                $byNumericPin[$m[1]] = $emp;
            }
        }

        $fh = fopen($filePath, 'rb');
        if (! $fh) {
            throw ValidationException::withMessages(['csv_file' => 'Gagal membuka berkas CSV fingerprint.']);
        }

        $totalRawLines = 0;
        $validScans = 0;
        $ignoredNoiseLines = 0;
        /** @var array<int, list<array{ts: Carbon, status: string, raw_status: string}>> $eventsByEmployee */
        $eventsByEmployee = [];
        /** @var array<int, Employee> $matchedEmployeeMap */
        $matchedEmployeeMap = [];
        /** @var array<string, int> $unmatchedPinCounts */
        $unmatchedPinCounts = [];
        /** @var array<string, int> $pulangCountPerDate */
        $pulangCountPerDate = [];
        /** @var array<string, int> $allCountPerDate */
        $allCountPerDate = [];

        while (($row = fgetcsv($fh)) !== false) {
            if ($row === [null] || count(array_filter($row, static fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }
            $totalRawLines++;

            $tsStr = trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) ($row[0] ?? '')));
            $rawStatus = strtoupper(trim((string) ($row[1] ?? '')));
            $pinRaw = trim((string) ($row[2] ?? ''));

            if ($pinRaw === '' || $pinRaw === '0') {
                $ignoredNoiseLines++;

                continue;
            }

            if (! preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $tsStr)) {
                $ignoredNoiseLines++;

                continue;
            }

            $employee = $this->resolveEmployeeByPin($pinRaw, $byExactCode, $byNumericPin);
            if (! $employee) {
                $unmatchedPinCounts[$pinRaw] = ($unmatchedPinCounts[$pinRaw] ?? 0) + 1;

                continue;
            }

            $validScans++;
            $ts = Carbon::createFromFormat('Y-m-d H:i:s', $tsStr);
            $dateKey = $ts->toDateString();
            $allCountPerDate[$dateKey] = ($allCountPerDate[$dateKey] ?? 0) + 1;
            if ($rawStatus === 'PULANG') {
                $pulangCountPerDate[$dateKey] = ($pulangCountPerDate[$dateKey] ?? 0) + 1;
            }

            $matchedEmployeeMap[$employee->id] = $employee;
            $eventsByEmployee[$employee->id][] = [
                'ts' => $ts,
                'status' => in_array($rawStatus, ['MASUK', 'PULANG'], true) ? $rawStatus : 'UNKNOWN',
                'raw_status' => $rawStatus,
            ];
        }
        fclose($fh);

        if ($matchedEmployeeMap === []) {
            $errors = [];
            foreach (array_slice(array_keys($unmatchedPinCounts), 0, 10) as $up) {
                $errors[] = "PIN '{$up}' tidak cocok dengan karyawan mana pun di Master Karyawan.";
            }

            return [
                'format' => 'raw_machine_csv',
                'total_raw_lines' => $totalRawLines,
                'valid_scans' => 0,
                'ignored_noise_lines' => $ignoredNoiseLines,
                'matched_employees' => 0,
                'security_employees' => 0,
                'imported' => 0,
                'schedules_written' => 0,
                'present_days' => 0,
                'late_days' => 0,
                'absent_days' => 0,
                'morning_overtime_days' => 0,
                'holiday_overtime_days' => 0,
                'security_shifts_imported' => 0,
                'skipped' => count($unmatchedPinCounts),
                'unmatched_pins' => array_map('strval', array_keys($unmatchedPinCounts)),
                'date_from' => null,
                'date_to' => null,
                'errors' => $errors,
            ];
        }

        ksort($allCountPerDate);
        $minDate = array_key_first($allCountPerDate);
        $maxDate = array_key_last($allCountPerDate);

        // Determine the last COMPLETED workday date (so partial export day like 1 Dec morning doesn't falsely mark absences!)
        $lastCompletedDate = $maxDate;
        if (($pulangCountPerDate[$maxDate] ?? 0) < 20 && count($allCountPerDate) > 1) {
            $allDatesList = array_keys($allCountPerDate);
            $lastCompletedDate = $allDatesList[count($allDatesList) - 2];
        }

        $matchedEmpIds = array_keys($matchedEmployeeMap);

        // Pre-load existing locked / manual_verified / leave_sync attendance records so we NEVER overwrite them
        $protectedRecords = [];
        AttendanceRecord::query()
            ->whereIn('employee_id', $matchedEmpIds)
            ->whereDate('attendance_date', '>=', $minDate)
            ->whereDate('attendance_date', '<=', $maxDate)
            ->where(function ($q): void {
                $q->where('is_locked', true)
                    ->orWhereIn('source', ['manual_verified', 'leave_sync']);
            })
            ->get(['employee_id', 'attendance_date'])
            ->each(static function (AttendanceRecord $r) use (&$protectedRecords): void {
                $protectedRecords[$r->employee_id.'|'.$r->attendance_date->toDateString()] = true;
            });

        // Pre-load approved excused leaves in date range so absent days don't overwrite approved leaves
        $excusedLeaveDates = [];
        LeaveRecord::query()
            ->whereIn('employee_id', $matchedEmpIds)
            ->where('approval_status', LeaveApprovalStatus::APPROVED->value)
            ->where('is_excused', true)
            ->whereDate('start_date', '<=', $maxDate)
            ->whereDate('end_date', '>=', $minDate)
            ->get(['employee_id', 'start_date', 'end_date'])
            ->each(static function (LeaveRecord $leave) use (&$excusedLeaveDates, $minDate, $maxDate): void {
                $s = $leave->start_date->copy()->max(Carbon::parse($minDate));
                $e = $leave->end_date->copy()->min(Carbon::parse($maxDate));
                while ($s->lte($e)) {
                    $excusedLeaveDates[$leave->employee_id.'|'.$s->toDateString()] = true;
                    $s->addDay();
                }
            });

        $now = now()->toDateTimeString();
        $scheduleRows = [];
        $attendanceRows = [];

        $securityEmployeesCount = 0;
        $presentDays = 0;
        $lateDays = 0;
        $absentDays = 0;
        $morningOvertimeDays = 0;
        $holidayOvertimeDays = 0;
        $securityShiftsImported = 0;
        $skippedProtected = 0;

        foreach ($eventsByEmployee as $empId => $rawEvents) {
            $employee = $matchedEmployeeMap[$empId];
            $isSecurity = strtoupper((string) ($employee->department?->code ?? '')) === 'SEC';

            // Sort chronologically & deduplicate rapid scans within 10 minutes of same status
            usort($rawEvents, static fn (array $a, array $b): int => $a['ts']->getTimestamp() <=> $b['ts']->getTimestamp());
            $events = $this->deduplicateEvents($rawEvents);

            if ($isSecurity) {
                $securityEmployeesCount++;
                $secResult = $this->processSecurityEmployee(
                    $employee,
                    $events,
                    $minDate,
                    $maxDate,
                    $protectedRecords,
                    $actorId,
                    $now
                );
                foreach ($secResult['schedules'] as $sr) {
                    $scheduleRows[] = $sr;
                }
                foreach ($secResult['records'] as $ar) {
                    $attendanceRows[] = $ar;
                    $securityShiftsImported++;
                    if ($ar['status'] === AttendanceStatus::LATE->value) {
                        $lateDays++;
                    } else {
                        $presentDays++;
                    }
                }
                $skippedProtected += $secResult['skipped_protected'];
            } else {
                $regResult = $this->processRegularEmployee(
                    $employee,
                    $events,
                    $minDate,
                    $maxDate,
                    $lastCompletedDate,
                    $protectedRecords,
                    $excusedLeaveDates,
                    $actorId,
                    $now
                );
                foreach ($regResult['schedules'] as $sr) {
                    $scheduleRows[] = $sr;
                }
                foreach ($regResult['records'] as $ar) {
                    $attendanceRows[] = $ar;
                    if ($ar['status'] === AttendanceStatus::LATE->value) {
                        $lateDays++;
                    } elseif ($ar['status'] === AttendanceStatus::UNEXCUSED_ABSENT->value) {
                        $absentDays++;
                    } else {
                        $presentDays++;
                    }
                }
                $morningOvertimeDays += $regResult['morning_overtime_days'];
                $holidayOvertimeDays += $regResult['holiday_overtime_days'];
                $skippedProtected += $regResult['skipped_protected'];
            }
        }

        // Batch upsert schedules & attendance records in PostgreSQL (fast & atomic!)
        DB::transaction(function () use ($scheduleRows, $attendanceRows): void {
            foreach (array_chunk($scheduleRows, 500) as $chunk) {
                AttendanceSchedule::query()->upsert(
                    $chunk,
                    ['employee_id', 'work_date'],
                    ['shift_code', 'scheduled_start', 'scheduled_end', 'scheduled_minutes', 'break_minutes', 'is_working_day', 'source', 'created_by', 'updated_at']
                );
            }

            foreach (array_chunk($attendanceRows, 500) as $chunk) {
                AttendanceRecord::query()->upsert(
                    $chunk,
                    ['employee_id', 'attendance_date'],
                    ['clock_in', 'clock_out', 'late_minutes', 'early_leave_minutes', 'actual_work_minutes', 'status', 'fingerprint_device_id', 'source', 'raw_payload', 'notes', 'recorded_by', 'updated_at']
                );
            }
        });

        $unmatchedPins = array_map('strval', array_keys($unmatchedPinCounts));
        $errors = [];
        foreach (array_slice($unmatchedPinCounts, 0, 10, true) as $pin => $cnt) {
            $errors[] = "PIN '{$pin}' ({$cnt} scan) tidak terdaftar di Master Karyawan (dilewati).";
        }

        $importedCount = count($attendanceRows);
        $schedulesWritten = count($scheduleRows);

        $this->auditLogService->record(
            action: 'hrd_fingerprint_raw_csv_imported',
            auditable: AttendanceRecord::class,
            newValues: [
                'filename' => $originalFilename,
                'date_from' => $minDate,
                'date_to' => $maxDate,
                'total_raw_lines' => $totalRawLines,
                'valid_scans' => $validScans,
                'matched_employees' => count($matchedEmployeeMap),
                'security_employees' => $securityEmployeesCount,
                'records_upserted' => $importedCount,
                'schedules_upserted' => $schedulesWritten,
                'present_days' => $presentDays,
                'late_days' => $lateDays,
                'absent_days' => $absentDays,
                'morning_overtime_days' => $morningOvertimeDays,
                'holiday_overtime_days' => $holidayOvertimeDays,
                'unmatched_pins' => $unmatchedPins,
            ],
            reason: "Impor log mesin fingerprint mentah ({$originalFilename}) periode {$minDate} s/d {$maxDate}",
            userId: $actorId,
        );

        return [
            'format' => 'raw_machine_csv',
            'total_raw_lines' => $totalRawLines,
            'valid_scans' => $validScans,
            'ignored_noise_lines' => $ignoredNoiseLines,
            'matched_employees' => count($matchedEmployeeMap),
            'security_employees' => $securityEmployeesCount,
            'imported' => $importedCount,
            'schedules_written' => $schedulesWritten,
            'present_days' => $presentDays,
            'late_days' => $lateDays,
            'absent_days' => $absentDays,
            'morning_overtime_days' => $morningOvertimeDays,
            'holiday_overtime_days' => $holidayOvertimeDays,
            'security_shifts_imported' => $securityShiftsImported,
            'skipped' => count($unmatchedPins) + $skippedProtected,
            'unmatched_pins' => $unmatchedPins,
            'date_from' => $minDate,
            'date_to' => $maxDate,
            'errors' => $errors,
        ];
    }

    /**
     * @param  array<string, Employee>  $byExactCode
     * @param  array<string, Employee>  $byNumericPin
     */
    private function resolveEmployeeByPin(string $pinRaw, array $byExactCode, array $byNumericPin): ?Employee
    {
        $upper = strtoupper(trim($pinRaw));
        if (isset($byExactCode[$upper])) {
            return $byExactCode[$upper];
        }

        $digits = ltrim((string) preg_replace('/\D+/', '', $upper), '0');
        if ($digits === '') {
            return null;
        }

        return $byNumericPin[$digits] ?? $byExactCode['YHS'.$digits] ?? null;
    }

    /**
     * Deduplicate rapid repeated finger/face punches of the same type within DEDUP_WINDOW_SECONDS.
     * Keeps earliest MASUK and latest PULANG inside each burst.
     *
     * @param  list<array{ts: Carbon, status: string, raw_status: string}>  $sortedEvents
     * @return list<array{ts: Carbon, status: string, raw_status: string}>
     */
    private function deduplicateEvents(array $sortedEvents): array
    {
        $result = [];
        foreach ($sortedEvents as $ev) {
            if ($result === []) {
                $result[] = $ev;

                continue;
            }

            $lastIdx = count($result) - 1;
            $last = $result[$lastIdx];
            $diffSec = $ev['ts']->getTimestamp() - $last['ts']->getTimestamp();

            if ($ev['status'] === $last['status'] && $diffSec <= self::DEDUP_WINDOW_SECONDS) {
                // For PULANG keep the latest punch in the burst; for MASUK keep the earliest
                if ($ev['status'] === 'PULANG') {
                    $result[$lastIdx] = $ev;
                }

                continue;
            }

            $result[] = $ev;
        }

        return $result;
    }

    /**
     * Regular (Non-Security) employee rules:
     * - Mon-Fri 07:30 - 16:30 (break 60m, net 480m), grace 5m
     * - Check-in < 06:30 = Lembur Pagi (0 late minutes)
     * - Sat/Sun = Lembur Hari Libur (is_working_day = false on schedule; scan recorded as overtime present)
     * - Missing completed Mon-Fri (without approved leave) = UNEXCUSED_ABSENT
     *
     * @param  list<array{ts: Carbon, status: string, raw_status: string}>  $events
     * @param  array<string, bool>  $protectedRecords
     * @param  array<string, bool>  $excusedLeaveDates
     * @return array{schedules: list<array<string, mixed>>, records: list<array<string, mixed>>, morning_overtime_days: int, holiday_overtime_days: int, skipped_protected: int}
     */
    private function processRegularEmployee(
        Employee $employee,
        array $events,
        string $minDate,
        string $maxDate,
        string $lastCompletedDate,
        array $protectedRecords,
        array $excusedLeaveDates,
        ?int $actorId,
        string $now,
    ): array {
        // Group punches by calendar date
        /** @var array<string, array{in: ?Carbon, out: ?Carbon, punches: list<string>}> $byDate */
        $byDate = [];
        foreach ($events as $ev) {
            $d = $ev['ts']->toDateString();
            if (! isset($byDate[$d])) {
                $byDate[$d] = ['in' => null, 'out' => null, 'punches' => []];
            }
            $byDate[$d]['punches'][] = $ev['ts']->format('H:i:s').' '.$ev['raw_status'];

            $effectiveType = $ev['status'];
            if ($effectiveType === 'UNKNOWN') {
                $effectiveType = $ev['ts']->hour < 12 ? 'MASUK' : 'PULANG';
            }

            if ($effectiveType === 'MASUK') {
                if ($byDate[$d]['in'] === null || $ev['ts']->lt($byDate[$d]['in'])) {
                    $byDate[$d]['in'] = $ev['ts'];
                }
            } else {
                if ($byDate[$d]['out'] === null || $ev['ts']->gt($byDate[$d]['out'])) {
                    $byDate[$d]['out'] = $ev['ts'];
                }
            }
        }

        $schedules = [];
        $records = [];
        $morningOvertimeDays = 0;
        $holidayOvertimeDays = 0;
        $skippedProtected = 0;

        $joinDate = $employee->join_date?->copy()->startOfDay();
        $period = CarbonPeriod::create($minDate, $maxDate);

        foreach ($period as $day) {
            $dateStr = $day->toDateString();
            if ($joinDate && $day->lt($joinDate)) {
                continue;
            }

            $isWeekend = $day->isWeekend();
            $isFriday = $day->isFriday();
            $isCompletedDay = $dateStr <= $lastCompletedDate;
            $punch = $byDate[$dateStr] ?? null;

            $dayEndStr = $isFriday ? self::FRIDAY_END : self::REGULAR_END;
            $dayBreakMin = $isFriday ? self::FRIDAY_BREAK_MINUTES : self::REGULAR_BREAK_MINUTES;
            $dayShiftCode = $isWeekend ? 'OFF-WEEKEND' : ($isFriday ? 'SHIFT-JUMAT' : 'SHIFT-REG');

            // Only create schedule for completed dates OR dates where the employee has a scan
            if ($isCompletedDay || $punch !== null) {
                $schedules[] = [
                    'employee_id' => $employee->id,
                    'work_date' => $dateStr,
                    'shift_code' => $dayShiftCode,
                    'scheduled_start' => self::REGULAR_START,
                    'scheduled_end' => $dayEndStr,
                    'scheduled_minutes' => $isWeekend ? 0 : self::REGULAR_NET_MINUTES,
                    'break_minutes' => $isWeekend ? 0 : $dayBreakMin,
                    'is_working_day' => ! $isWeekend,
                    'source' => 'fingerprint_import',
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $key = $employee->id.'|'.$dateStr;
            if (isset($protectedRecords[$key])) {
                if ($punch !== null) {
                    $skippedProtected++;
                }

                continue;
            }

            if ($punch !== null) {
                $inTs = $punch['in'];
                $outTs = $punch['out'];
                $clockIn = $inTs?->format('H:i:s');
                $clockOut = $outTs?->format('H:i:s');

                if ($isWeekend) {
                    // Weekend / Holiday Overtime (Lembur Hari Libur)
                    $holidayOvertimeDays++;
                    $actualWork = $this->computeRegularWorkedMinutes($inTs, $outTs, self::REGULAR_BREAK_MINUTES);

                    $records[] = [
                        'employee_id' => $employee->id,
                        'attendance_date' => $dateStr,
                        'clock_in' => $clockIn,
                        'clock_out' => $clockOut,
                        'late_minutes' => 0,
                        'early_leave_minutes' => 0,
                        'actual_work_minutes' => $actualWork,
                        'status' => AttendanceStatus::PRESENT->value,
                        'fingerprint_device_id' => 'FP-YHS-CSV',
                        'source' => 'fingerprint_import',
                        'raw_payload' => json_encode([
                            'format' => 'raw_machine_csv',
                            'shift_code' => 'OFF-WEEKEND',
                            'is_holiday_overtime' => true,
                            'punches' => $punch['punches'],
                        ]),
                        'is_locked' => false,
                        'notes' => 'Lembur Hari Libur ('.$day->translatedFormat('l').')',
                        'recorded_by' => $actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    continue;
                }

                // Regular Weekday (Mon-Thu 07:30-16:30 break 60m | Fri 07:30-17:00 break 90m -> 480m effective)
                $schedStart = Carbon::parse("{$dateStr} ".self::REGULAR_START);
                $schedEnd = Carbon::parse("{$dateStr} {$dayEndStr}");
                $morningCutoff = Carbon::parse("{$dateStr} ".self::MORNING_OVERTIME_CUTOFF);

                $lateMinutes = 0;
                $earlyLeaveMinutes = 0;
                $isMorningOvertime = false;
                $morningOvertimeMinutes = 0;
                $notesParts = [];

                if ($inTs) {
                    if ($inTs->lt($morningCutoff)) {
                        $isMorningOvertime = true;
                        $morningOvertimeDays++;
                        $morningOvertimeMinutes = (int) $inTs->diffInMinutes($schedStart);
                        $notesParts[] = 'Lembur Pagi (masuk '.$inTs->format('H:i').')';
                    } else {
                        $diffLate = (int) $schedStart->diffInMinutes($inTs, false);
                        $lateMinutes = $diffLate > self::GRACE_MINUTES ? $diffLate : 0;
                    }
                }

                if ($outTs) {
                    $diffEarly = (int) $outTs->diffInMinutes($schedEnd, false);
                    $earlyLeaveMinutes = $diffEarly > 0 ? $diffEarly : 0;
                    $afterOt = (int) $schedEnd->diffInMinutes($outTs, false);
                    if ($afterOt >= 30) {
                        $notesParts[] = "Lembur Sore (+{$afterOt} mnt)";
                    }
                } elseif (! $isCompletedDay) {
                    $notesParts[] = 'Scan masuk hari berjalan (belum pulang)';
                } else {
                    $notesParts[] = 'Hanya scan masuk (tanpa scan pulang)';
                }

                $actualWork = $this->computeRegularWorkedMinutes($inTs, $outTs, $dayBreakMin);
                $status = $lateMinutes > 0 ? AttendanceStatus::LATE->value : AttendanceStatus::PRESENT->value;
                $defaultNote = $isFriday
                    ? 'Impor fingerprint mesin (Jumat 07:30–17:00, istirahat 90m)'
                    : 'Impor fingerprint mesin (07:30–16:30, istirahat 60m)';

                $records[] = [
                    'employee_id' => $employee->id,
                    'attendance_date' => $dateStr,
                    'clock_in' => $clockIn,
                    'clock_out' => $clockOut,
                    'late_minutes' => $lateMinutes,
                    'early_leave_minutes' => $earlyLeaveMinutes,
                    'actual_work_minutes' => $actualWork,
                    'status' => $status,
                    'fingerprint_device_id' => 'FP-YHS-CSV',
                    'source' => 'fingerprint_import',
                    'raw_payload' => json_encode([
                        'format' => 'raw_machine_csv',
                        'shift_code' => $dayShiftCode,
                        'break_minutes' => $dayBreakMin,
                        'is_morning_overtime' => $isMorningOvertime,
                        'morning_overtime_minutes' => $morningOvertimeMinutes,
                        'is_holiday_overtime' => false,
                        'punches' => $punch['punches'],
                    ]),
                    'is_locked' => false,
                    'notes' => $notesParts !== [] ? implode(' · ', $notesParts) : $defaultNote,
                    'recorded_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            } elseif (! $isWeekend && $isCompletedDay && ! isset($excusedLeaveDates[$key])) {
                // Completed Mon-Fri without scan and without approved leave -> UNEXCUSED_ABSENT
                $records[] = [
                    'employee_id' => $employee->id,
                    'attendance_date' => $dateStr,
                    'clock_in' => null,
                    'clock_out' => null,
                    'late_minutes' => 0,
                    'early_leave_minutes' => 0,
                    'actual_work_minutes' => 0,
                    'status' => AttendanceStatus::UNEXCUSED_ABSENT->value,
                    'fingerprint_device_id' => 'FP-YHS-CSV',
                    'source' => 'fingerprint_import',
                    'raw_payload' => json_encode([
                        'format' => 'raw_machine_csv',
                        'shift_code' => $dayShiftCode,
                        'auto_absent_no_punch' => true,
                    ]),
                    'is_locked' => false,
                    'notes' => 'Tidak ada log fingerprint pada hari kerja (dapat diganti cuti/sakit HRD)',
                    'recorded_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        return [
            'schedules' => $schedules,
            'records' => $records,
            'morning_overtime_days' => $morningOvertimeDays,
            'holiday_overtime_days' => $holidayOvertimeDays,
            'skipped_protected' => $skippedProtected,
        ];
    }

    /**
     * Security (Dept SEC) 3-shift rotating rules (24/7 including weekends/holidays):
     * - Shift 1 (Pagi):  07:00 - 15:00 (in ~05:00-10:59)
     * - Shift 2 (Sore):  15:00 - 23:00 (in ~11:00-18:59)
     * - Shift 3 (Malam): 23:00 - 07:00 (in ~19:00-02:59, paired with next-morning PULANG up to 14 hours later!)
     * - Rotating off-days (days with zero shifts) are marked is_working_day = false (NOT absent).
     *
     * @param  list<array{ts: Carbon, status: string, raw_status: string}>  $events
     * @param  array<string, bool>  $protectedRecords
     * @return array{schedules: list<array<string, mixed>>, records: list<array<string, mixed>>, skipped_protected: int}
     */
    private function processSecurityEmployee(
        Employee $employee,
        array $events,
        string $minDate,
        string $maxDate,
        array $protectedRecords,
        ?int $actorId,
        string $now,
    ): array {
        /** @var array<string, array{shift: array{code: string, start: string, end: string, overnight: bool}, in: ?Carbon, out: ?Carbon, punches: list<string>}> $sessionsByDate */
        $sessionsByDate = [];
        $count = count($events);
        $consumed = [];

        for ($i = 0; $i < $count; $i++) {
            if (isset($consumed[$i])) {
                continue;
            }
            $ev = $events[$i];
            $type = $ev['status'];

            if ($type === 'MASUK' || ($type === 'UNKNOWN' && ! $this->looksLikeTailCheckout($ev['ts']))) {
                // Guard against accidental opposite-button double-tap within 10 min after a PULANG checkout
                if ($i > 0 && isset($consumed[$i - 1]) && ($ev['ts']->getTimestamp() - $events[$i - 1]['ts']->getTimestamp()) <= self::DEDUP_WINDOW_SECONDS) {
                    continue;
                }

                $inTs = $ev['ts'];
                $outTs = null;
                $punches = [$inTs->format('Y-m-d H:i:s').' '.$ev['raw_status']];

                // Search forward for matching PULANG within 1.5..16 hours after check-in
                for ($j = $i + 1; $j < $count; $j++) {
                    if (isset($consumed[$j])) {
                        continue;
                    }
                    $next = $events[$j];
                    $hoursDiff = ($next['ts']->getTimestamp() - $inTs->getTimestamp()) / 3600;
                    if ($hoursDiff > 16) {
                        break;
                    }
                    if ($next['status'] === 'MASUK' && $hoursDiff >= 4) {
                        // Next shift started before we saw a checkout
                        break;
                    }
                    if ($next['status'] === 'PULANG' && $hoursDiff >= 1.5) {
                        $outTs = $next['ts'];
                        $consumed[$j] = true;
                        $punches[] = $outTs->format('Y-m-d H:i:s').' '.$next['raw_status'];

                        break;
                    }
                }

                $shift = $this->detectSecurityShiftFromCheckIn($inTs, $outTs);
                $dateStr = ($shift['overnight'] && $inTs->hour < 4)
                    ? $inTs->copy()->subDay()->toDateString()
                    : $inTs->toDateString();

                $sessionsByDate[$dateStr] = [
                    'shift' => $shift,
                    'in' => $inTs,
                    'out' => $outTs,
                    'punches' => $punches,
                ];
            } elseif ($type === 'PULANG') {
                // Unpaired PULANG (e.g., Nov 1 07:05 checkout from Oct 31 Shift 3, or forgot to scan MASUK)
                $outTs = $ev['ts'];
                if ($outTs->toDateString() === $minDate && $outTs->hour <= 10) {
                    // Tail-end checkout from previous month's overnight Shift 3 — ignore cleanly
                    continue;
                }

                $dateStr = $outTs->toDateString();
                if (! isset($sessionsByDate[$dateStr])) {
                    $shift = $this->detectSecurityShiftFromCheckOut($outTs);
                    $sessionsByDate[$dateStr] = [
                        'shift' => $shift,
                        'in' => null,
                        'out' => $outTs,
                        'punches' => [$outTs->format('Y-m-d H:i:s').' '.$ev['raw_status']],
                    ];
                }
            }
        }

        $schedules = [];
        $records = [];
        $skippedProtected = 0;
        $joinDate = $employee->join_date?->copy()->startOfDay();
        $period = CarbonPeriod::create($minDate, $maxDate);

        foreach ($period as $day) {
            $dateStr = $day->toDateString();
            if ($joinDate && $day->lt($joinDate)) {
                continue;
            }

            $session = $sessionsByDate[$dateStr] ?? null;
            if (! $session) {
                // Security rotating rest day (off-shift)
                $schedules[] = [
                    'employee_id' => $employee->id,
                    'work_date' => $dateStr,
                    'shift_code' => 'SEC-OFF',
                    'scheduled_start' => '07:00:00',
                    'scheduled_end' => '15:00:00',
                    'scheduled_minutes' => 0,
                    'break_minutes' => 0,
                    'is_working_day' => false,
                    'source' => 'fingerprint_import',
                    'created_by' => $actorId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            $shift = $session['shift'];
            $schedules[] = [
                'employee_id' => $employee->id,
                'work_date' => $dateStr,
                'shift_code' => $shift['code'],
                'scheduled_start' => $shift['start'],
                'scheduled_end' => $shift['end'],
                'scheduled_minutes' => 480,
                'break_minutes' => 0,
                'is_working_day' => true,
                'source' => 'fingerprint_import',
                'created_by' => $actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $key = $employee->id.'|'.$dateStr;
            if (isset($protectedRecords[$key])) {
                $skippedProtected++;

                continue;
            }

            $inTs = $session['in'];
            $outTs = $session['out'];

            $schedStart = Carbon::parse("{$dateStr} {$shift['start']}");
            $schedEnd = $shift['overnight']
                ? Carbon::parse("{$dateStr} {$shift['end']}")->addDay()
                : Carbon::parse("{$dateStr} {$shift['end']}");

            $lateMinutes = 0;
            $earlyLeaveMinutes = 0;
            $actualWork = 0;
            $notesParts = [$shift['code'].' ('.substr($shift['start'], 0, 5).'–'.substr($shift['end'], 0, 5).')'];

            if ($inTs) {
                $diffLate = (int) $schedStart->diffInMinutes($inTs, false);
                $lateMinutes = $diffLate > self::GRACE_MINUTES ? $diffLate : 0;
            } else {
                $notesParts[] = 'hanya scan pulang';
            }

            if ($outTs) {
                $diffEarly = (int) $outTs->diffInMinutes($schedEnd, false);
                $earlyLeaveMinutes = $diffEarly > 0 ? $diffEarly : 0;
            } else {
                $notesParts[] = 'belum/tanpa scan pulang';
            }

            if ($inTs && $outTs) {
                $actualWork = max(0, (int) $inTs->diffInMinutes($outTs, false));
            }

            $status = $lateMinutes > 0 ? AttendanceStatus::LATE->value : AttendanceStatus::PRESENT->value;

            $records[] = [
                'employee_id' => $employee->id,
                'attendance_date' => $dateStr,
                'clock_in' => $inTs?->format('H:i:s'),
                'clock_out' => $outTs?->format('H:i:s'),
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'actual_work_minutes' => $actualWork,
                'status' => $status,
                'fingerprint_device_id' => 'FP-YHS-CSV',
                'source' => 'fingerprint_import',
                'raw_payload' => json_encode([
                    'format' => 'raw_machine_csv',
                    'shift_code' => $shift['code'],
                    'overnight' => $shift['overnight'],
                    'punches' => $session['punches'],
                ]),
                'is_locked' => false,
                'notes' => implode(' · ', $notesParts),
                'recorded_by' => $actorId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return [
            'schedules' => $schedules,
            'records' => $records,
            'skipped_protected' => $skippedProtected,
        ];
    }

    /**
     * @return array{code: string, start: string, end: string, overnight: bool}
     */
    private function detectSecurityShiftFromCheckIn(Carbon $inTs, ?Carbon $outTs = null): array
    {
        // If paired checkout crosses midnight into next morning (04:00-11:00), it's unambiguously Shift 3 (overnight)
        if ($outTs && $outTs->toDateString() > $inTs->toDateString() && $outTs->hour >= 4 && $outTs->hour <= 11) {
            return self::SECURITY_SHIFTS['S3'];
        }

        $h = $inTs->hour;
        if ($h >= 4 && $h < 11) {
            return self::SECURITY_SHIFTS['S1'];
        }
        if ($h >= 11 && ($h < 18 || ($h === 18 && $inTs->minute < 30))) {
            return self::SECURITY_SHIFTS['S2'];
        }

        return self::SECURITY_SHIFTS['S3'];
    }

    /**
     * @return array{code: string, start: string, end: string, overnight: bool}
     */
    private function detectSecurityShiftFromCheckOut(Carbon $outTs): array
    {
        $h = $outTs->hour;
        if ($h >= 12 && $h < 20) {
            return self::SECURITY_SHIFTS['S1'];
        }
        if ($h >= 20 || $h < 3) {
            return self::SECURITY_SHIFTS['S2'];
        }

        return self::SECURITY_SHIFTS['S3'];
    }

    private function looksLikeTailCheckout(Carbon $ts): bool
    {
        return $ts->hour >= 6 && $ts->hour <= 9;
    }

    private function computeRegularWorkedMinutes(?Carbon $inTs, ?Carbon $outTs, int $breakMinutes = self::REGULAR_BREAK_MINUTES): int
    {
        if (! $inTs || ! $outTs) {
            return 0;
        }
        $gross = max(0, (int) $inTs->diffInMinutes($outTs, false));

        return $gross > 240 ? max(0, $gross - $breakMinutes) : $gross;
    }
}
