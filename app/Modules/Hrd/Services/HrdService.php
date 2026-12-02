<?php

namespace App\Modules\Hrd\Services;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\LeaveType;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hrd\Models\TrainingRecord;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HrdService
{
    public const DEFAULT_GRACE_MINUTES = 5;

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Generate working day schedules for all active employees (or selected department) for a given YYYY-MM month.
     */
    public function generateMonthlySchedules(
        int $year,
        int $month,
        string $shiftCode = 'SHIFT-1',
        string $scheduledStart = '07:30:00',
        string $scheduledEnd = '16:30:00',
        int $breakMinutes = 60,
        bool $includeSaturday = false,
        ?int $departmentId = null,
        ?int $actorId = null,
    ): int {
        $actorId ??= Auth::id();

        $startDate = Carbon::createFromDate($year, $month, 1)->startOfDay();
        $endDate = $startDate->copy()->endOfMonth()->startOfDay();

        $startTime = Carbon::parse($scheduledStart);
        $endTime = Carbon::parse($scheduledEnd);
        $grossMinutes = (int) $startTime->diffInMinutes($endTime);
        $netMinutes = max(60, $grossMinutes - $breakMinutes);

        $employees = Employee::query()
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->when($departmentId !== null, fn ($q) => $q->where('department_id', $departmentId))
            ->get(['id', 'join_date']);

        return DB::transaction(function () use ($employees, $startDate, $endDate, $shiftCode, $scheduledStart, $scheduledEnd, $netMinutes, $breakMinutes, $includeSaturday, $actorId): int {
            $created = 0;

            foreach ($employees as $employee) {
                $period = CarbonPeriod::create($startDate, $endDate);
                foreach ($period as $day) {
                    if ($employee->join_date && $day->lt($employee->join_date->startOfDay())) {
                        continue;
                    }

                    $isWorkingDay = $includeSaturday
                        ? ! $day->isSunday()
                        : ! $day->isWeekend();

                    // PT YoungHyun Star: Friday has 90-minute break (07:30-17:00) so effective time remains 480 minutes (8h)
                    $isFridayStandard = $day->isFriday() && $breakMinutes === 60 && $scheduledEnd === '16:30:00';
                    $dayEnd = $isFridayStandard ? '17:00:00' : $scheduledEnd;
                    $dayBreak = $isFridayStandard ? 90 : $breakMinutes;
                    $dayShiftCode = $isFridayStandard ? 'SHIFT-JUMAT' : $shiftCode;

                    AttendanceSchedule::query()->updateOrCreate(
                        [
                            'employee_id' => $employee->id,
                            'work_date' => $day->toDateString(),
                        ],
                        [
                            'shift_code' => $dayShiftCode,
                            'scheduled_start' => $scheduledStart,
                            'scheduled_end' => $dayEnd,
                            'scheduled_minutes' => $isWorkingDay ? $netMinutes : 0,
                            'break_minutes' => $isWorkingDay ? $dayBreak : 0,
                            'is_working_day' => $isWorkingDay,
                            'source' => 'shift_generator',
                            'created_by' => $actorId,
                        ]
                    );
                    $created++;
                }
            }

            $this->auditLogService->record(
                action: 'hrd_schedules_generated',
                auditable: AttendanceSchedule::class,
                newValues: [
                    'period' => $startDate->format('Y-m'),
                    'shift_code' => $shiftCode,
                    'employees_count' => $employees->count(),
                    'rows_written' => $created,
                ],
                reason: "Generate jadwal kerja bulanan periode {$startDate->format('Y-m')}",
                userId: $actorId,
            );

            return $created;
        });
    }

    /**
     * Record or reconcile a single attendance log automatically against the employee's schedule.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordAttendance(Employee $employee, array $data, ?int $actorId = null): AttendanceRecord
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $actorId): AttendanceRecord {
            $date = Carbon::parse($data['attendance_date'])->toDateString();

            /** @var AttendanceRecord|null $existing */
            $existing = AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $date)
                ->first();

            if ($existing && $existing->is_locked) {
                throw ValidationException::withMessages([
                    'attendance_date' => "Absensi tanggal {$date} sudah terkunci. Ajukan melalui Correction Request.",
                ]);
            }

            $schedule = AttendanceSchedule::query()
                ->where('employee_id', $employee->id)
                ->whereDate('work_date', $date)
                ->first();

            $clockIn = ! empty($data['clock_in']) ? $this->normalizeTime((string) $data['clock_in']) : null;
            $clockOut = ! empty($data['clock_out']) ? $this->normalizeTime((string) $data['clock_out']) : null;

            $explicitStatus = ! empty($data['status'])
                ? ($data['status'] instanceof AttendanceStatus ? $data['status'] : AttendanceStatus::from((string) $data['status']))
                : null;

            $lateMinutes = 0;
            $earlyLeaveMinutes = 0;
            $actualWorkMinutes = 0;

            if ($explicitStatus && in_array($explicitStatus, [AttendanceStatus::EXCUSED_LEAVE, AttendanceStatus::SICK_VERIFIED, AttendanceStatus::UNEXCUSED_ABSENT, AttendanceStatus::HOLIDAY], true)) {
                $status = $explicitStatus;
                $clockIn = null;
                $clockOut = null;
            } else {
                // Reconcile clock_in / clock_out automatically against schedule
                $schedStart = $schedule ? Carbon::parse("{$date} {$schedule->scheduled_start}") : Carbon::parse("{$date} 07:30:00");
                $schedEnd = $schedule ? Carbon::parse("{$date} {$schedule->scheduled_end}") : Carbon::parse("{$date} 16:30:00");
                $breakMin = $schedule ? $schedule->break_minutes : 60;

                if ($clockIn) {
                    $inTime = Carbon::parse("{$date} {$clockIn}");
                    $diffLate = (int) $schedStart->diffInMinutes($inTime, false);
                    $lateMinutes = $diffLate > self::DEFAULT_GRACE_MINUTES ? $diffLate : 0;
                }

                if ($clockOut) {
                    $outTime = Carbon::parse("{$date} {$clockOut}");
                    $diffEarly = (int) $outTime->diffInMinutes($schedEnd, false);
                    $earlyLeaveMinutes = $diffEarly > 0 ? $diffEarly : 0;
                }

                if ($clockIn && $clockOut) {
                    $inTime = Carbon::parse("{$date} {$clockIn}");
                    $outTime = Carbon::parse("{$date} {$clockOut}");
                    $gross = max(0, (int) $inTime->diffInMinutes($outTime, false));
                    $actualWorkMinutes = $gross > 240 ? max(0, $gross - $breakMin) : $gross;
                }

                $status = $lateMinutes > 0 ? AttendanceStatus::LATE : AttendanceStatus::PRESENT;
            }

            $old = $existing?->only(['clock_in', 'clock_out', 'late_minutes', 'early_leave_minutes', 'actual_work_minutes', 'status']);

            $record = $existing ?? new AttendanceRecord(['employee_id' => $employee->id, 'attendance_date' => $date]);
            $record->fill([
                'clock_in' => $clockIn,
                'clock_out' => $clockOut,
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => $earlyLeaveMinutes,
                'actual_work_minutes' => $actualWorkMinutes,
                'status' => $status,
                'fingerprint_device_id' => $data['fingerprint_device_id'] ?? $record->fingerprint_device_id,
                'source' => $data['source'] ?? 'manual_verified',
                'raw_payload' => $data['raw_payload'] ?? $record->raw_payload,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $actorId,
            ]);
            $record->save();

            $this->auditLogService->record(
                action: $existing ? 'hrd_attendance_updated' : 'hrd_attendance_recorded',
                auditable: $record,
                oldValues: $old,
                newValues: $record->only(['employee_id', 'attendance_date', 'clock_in', 'clock_out', 'late_minutes', 'early_leave_minutes', 'actual_work_minutes', 'status', 'source']),
                reason: $data['notes'] ?? 'Pencatatan data absensi operasional',
                userId: $actorId,
            );

            return $record;
        });
    }

    /**
     * Parse and import fingerprint attendance logs from CSV.
     * Auto-detects BOTH formats:
     * 1. Raw PT YoungHyun Star fingerprint machine export: Timestamp,MASUK|PULANG,PIN (3 columns, no header)
     * 2. Structured EPMS template: employee_code,date,clock_in,clock_out,device_id
     *
     * @return array<string, mixed>
     */
    public function importFingerprintCsv(UploadedFile $file, ?int $actorId = null): array
    {
        $actorId ??= Auth::id();

        $rawImporter = app(RawFingerprintCsvImportService::class);
        if ($rawImporter->isRawMachineCsv($file->getRealPath())) {
            return $rawImporter->importFromPath(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                $actorId
            );
        }

        $handle = fopen($file->getRealPath(), 'rb');
        if (! $handle) {
            throw ValidationException::withMessages(['csv_file' => 'Berkas CSV tidak dapat dibaca.']);
        }

        $header = fgetcsv($handle);
        if (! is_array($header)) {
            fclose($handle);
            throw ValidationException::withMessages(['csv_file' => 'Berkas CSV kosong atau format tidak valid.']);
        }

        $normalizedHeader = array_map(static fn ($col): string => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $col))), $header);
        $requiredCols = ['employee_code', 'date'];
        foreach ($requiredCols as $req) {
            if (! in_array($req, $normalizedHeader, true)) {
                fclose($handle);
                throw ValidationException::withMessages([
                    'csv_file' => "Kolom wajib '{$req}' tidak ditemukan pada header CSV. Gunakan format: employee_code,date,clock_in,clock_out,device_id",
                ]);
            }
        }

        $employeesByCode = Employee::query()->get()->keyBy(static fn (Employee $e): string => strtoupper($e->employee_code));

        $imported = 0;
        $skipped = 0;
        $errors = [];
        $lineNumber = 1;

        DB::transaction(function () use ($handle, $normalizedHeader, $employeesByCode, &$imported, &$skipped, &$errors, &$lineNumber, $actorId): void {
            while (($row = fgetcsv($handle)) !== false) {
                $lineNumber++;
                if ($row === [null] || count(array_filter($row, static fn ($v) => trim((string) $v) !== '')) === 0) {
                    continue;
                }

                $mapped = [];
                foreach ($normalizedHeader as $idx => $colName) {
                    $mapped[$colName] = isset($row[$idx]) ? trim((string) $row[$idx]) : '';
                }

                $code = strtoupper($mapped['employee_code'] ?? '');
                /** @var Employee|null $employee */
                $employee = $employeesByCode->get($code);

                if (! $employee) {
                    $skipped++;
                    $errors[] = "Baris {$lineNumber}: ID Karyawan '{$code}' tidak ditemukan.";

                    continue;
                }

                $dateStr = $mapped['date'] ?? '';
                if (! strtotime($dateStr)) {
                    $skipped++;
                    $errors[] = "Baris {$lineNumber}: Format tanggal '{$dateStr}' tidak valid.";

                    continue;
                }

                $clockIn = $mapped['clock_in'] ?? '';
                $clockOut = $mapped['clock_out'] ?? '';
                $statusOverride = $mapped['status'] ?? '';

                try {
                    $this->recordAttendance($employee, [
                        'attendance_date' => Carbon::parse($dateStr)->toDateString(),
                        'clock_in' => $clockIn !== '' ? $clockIn : null,
                        'clock_out' => $clockOut !== '' ? $clockOut : null,
                        'status' => $statusOverride !== '' ? $statusOverride : ($clockIn === '' && $clockOut === '' ? AttendanceStatus::UNEXCUSED_ABSENT->value : null),
                        'fingerprint_device_id' => ($mapped['device_id'] ?? '') !== '' ? $mapped['device_id'] : 'FP-IMPORT',
                        'source' => 'fingerprint_import',
                        'raw_payload' => $mapped,
                        'notes' => 'Impor otomatis log mesin fingerprint CSV',
                    ], $actorId);
                    $imported++;
                } catch (\Throwable $e) {
                    $skipped++;
                    $errors[] = "Baris {$lineNumber} ({$code}): {$e->getMessage()}";
                }
            }
        });

        fclose($handle);

        $this->auditLogService->record(
            action: 'hrd_fingerprint_csv_imported',
            auditable: AttendanceRecord::class,
            newValues: [
                'filename' => $file->getClientOriginalName(),
                'imported' => $imported,
                'skipped' => $skipped,
                'error_count' => count($errors),
            ],
            reason: 'Impor batch log fingerprint CSV',
            userId: $actorId,
        );

        return [
            'imported' => $imported,
            'skipped' => $skipped,
            'errors' => $errors,
        ];
    }

    /**
     * Record a leave or verified sick request. If auto-approved, immediately reconciles attendance_records.
     *
     * @param  array<string, mixed>  $data
     */
    public function createLeaveRecord(
        Employee $employee,
        array $data,
        ?UploadedFile $document = null,
        bool $approveImmediately = false,
        ?int $actorId = null,
    ): LeaveRecord {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $document, $approveImmediately, $actorId): LeaveRecord {
            $start = Carbon::parse($data['start_date'])->startOfDay();
            $end = Carbon::parse($data['end_date'])->startOfDay();

            if ($end->lt($start)) {
                throw ValidationException::withMessages([
                    'end_date' => 'Tanggal selesai cuti harus sama atau setelah tanggal mulai.',
                ]);
            }

            $leaveType = $data['leave_type'] instanceof LeaveType
                ? $data['leave_type']
                : LeaveType::from((string) $data['leave_type']);

            $documentPath = null;
            if ($document) {
                $ext = $document->getClientOriginalExtension();
                $documentPath = $document->storeAs(
                    "hrd/leaves/{$employee->id}",
                    Str::uuid()->toString().($ext ? ".{$ext}" : ''),
                    'local'
                );
            }

            $totalDays = 0;
            foreach (CarbonPeriod::create($start, $end) as $day) {
                if (! $day->isWeekend()) {
                    $totalDays++;
                }
            }

            $leave = LeaveRecord::query()->create([
                'employee_id' => $employee->id,
                'leave_type' => $leaveType,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'total_days' => $totalDays,
                'approval_status' => $approveImmediately ? LeaveApprovalStatus::APPROVED : LeaveApprovalStatus::PENDING,
                'is_excused' => true, // Official leave / doctor's sick note NEVER punishes employee
                'document_path' => $documentPath,
                'reason' => trim((string) $data['reason']),
                'approved_by' => $approveImmediately ? $actorId : null,
                'approved_at' => $approveImmediately ? now() : null,
                'approval_notes' => $approveImmediately ? ($data['approval_notes'] ?? 'Disetujui langsung oleh HRD') : null,
                'created_by' => $actorId,
            ]);

            $this->auditLogService->record(
                action: 'hrd_leave_created',
                auditable: $leave,
                newValues: $leave->only(['employee_id', 'leave_type', 'start_date', 'end_date', 'total_days', 'approval_status', 'is_excused']),
                reason: $leave->reason,
                userId: $actorId,
            );

            if ($approveImmediately) {
                $this->syncApprovedLeaveToAttendance($leave, $actorId);
            }

            return $leave;
        });
    }

    public function decideLeave(LeaveRecord $leave, LeaveApprovalStatus $decision, string $notes, ?int $actorId = null): LeaveRecord
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($leave, $decision, $notes, $actorId): LeaveRecord {
            $old = ['approval_status' => $leave->approval_status->value];

            $leave->update([
                'approval_status' => $decision,
                'approved_by' => $actorId,
                'approved_at' => now(),
                'approval_notes' => trim($notes),
            ]);

            $this->auditLogService->record(
                action: 'hrd_leave_decided',
                auditable: $leave,
                oldValues: $old,
                newValues: ['approval_status' => $decision->value, 'approval_notes' => $notes],
                reason: $notes,
                userId: $actorId,
            );

            if ($decision === LeaveApprovalStatus::APPROVED) {
                $this->syncApprovedLeaveToAttendance($leave, $actorId);
            }

            return $leave->fresh();
        });
    }

    /**
     * Issue an official disciplinary letter (SP1/SP2/SP3/Regulation Violation) with mandatory official letter number.
     *
     * @param  array<string, mixed>  $data
     */
    public function issueDisciplinaryRecord(
        Employee $employee,
        array $data,
        ?UploadedFile $document = null,
        ?int $actorId = null,
    ): DisciplinaryRecord {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $document, $actorId): DisciplinaryRecord {
            $letterType = $data['letter_type'] instanceof DisciplinaryLetterType
                ? $data['letter_type']
                : DisciplinaryLetterType::from((string) $data['letter_type']);

            $issuedDate = Carbon::parse($data['issued_date'])->startOfDay();
            $validUntil = ! empty($data['valid_until']) ? Carbon::parse($data['valid_until'])->startOfDay() : null;

            if ($validUntil && $validUntil->lt($issuedDate)) {
                throw ValidationException::withMessages([
                    'valid_until' => 'Tanggal berakhir masa berlaku SP harus sama atau setelah tanggal terbit.',
                ]);
            }

            $documentPath = null;
            if ($document) {
                $ext = $document->getClientOriginalExtension();
                $documentPath = $document->storeAs(
                    "hrd/disciplinary/{$employee->id}",
                    Str::uuid()->toString().($ext ? ".{$ext}" : ''),
                    'local'
                );
            }

            $status = isset($data['status'])
                ? ($data['status'] instanceof DisciplinaryStatus ? $data['status'] : DisciplinaryStatus::from((string) $data['status']))
                : DisciplinaryStatus::ACTIVE;

            $record = DisciplinaryRecord::query()->create([
                'employee_id' => $employee->id,
                'letter_type' => $letterType,
                'letter_number' => strtoupper(trim((string) $data['letter_number'])),
                'issued_date' => $issuedDate->toDateString(),
                'valid_until' => $validUntil?->toDateString(),
                'violation_category' => trim((string) $data['violation_category']),
                'description' => trim((string) $data['description']),
                'document_path' => $documentPath,
                'status' => $status,
                'issued_by' => $actorId,
                'created_by' => $actorId,
            ]);

            $this->auditLogService->record(
                action: 'hrd_disciplinary_issued',
                auditable: $record,
                newValues: $record->only(['employee_id', 'letter_type', 'letter_number', 'issued_date', 'valid_until', 'violation_category', 'status']),
                reason: $record->description,
                approvalReference: $record->letter_number,
                userId: $actorId,
            );

            return $record;
        });
    }

    public function revokeDisciplinaryRecord(DisciplinaryRecord $record, string $reason, ?int $actorId = null): DisciplinaryRecord
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($record, $reason, $actorId): DisciplinaryRecord {
            $old = ['status' => $record->status->value];

            $record->update([
                'status' => DisciplinaryStatus::REVOKED,
                'revocation_reason' => trim($reason),
            ]);

            $this->auditLogService->record(
                action: 'hrd_disciplinary_revoked',
                auditable: $record,
                oldValues: $old,
                newValues: ['status' => DisciplinaryStatus::REVOKED->value, 'revocation_reason' => $reason],
                reason: $reason,
                approvalReference: $record->letter_number,
                userId: $actorId,
            );

            return $record->fresh();
        });
    }

    /**
     * Create or update a training record for an employee.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveTrainingRecord(
        Employee $employee,
        array $data,
        ?TrainingRecord $existing = null,
        ?int $actorId = null,
    ): TrainingRecord {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $existing, $actorId): TrainingRecord {
            $old = $existing?->only(['training_code', 'training_name', 'category', 'scheduled_date', 'completed_date', 'is_mandatory', 'completion_status', 'score']);

            $category = $data['category'] instanceof TrainingCategory
                ? $data['category']
                : TrainingCategory::from((string) ($data['category'] ?? TrainingCategory::HRD->value));

            $completionStatus = $data['completion_status'] instanceof TrainingCompletionStatus
                ? $data['completion_status']
                : TrainingCompletionStatus::from((string) ($data['completion_status'] ?? TrainingCompletionStatus::ASSIGNED->value));

            $model = $existing ?? new TrainingRecord(['employee_id' => $employee->id]);
            $model->fill([
                'training_code' => strtoupper(trim((string) $data['training_code'])),
                'training_name' => trim((string) $data['training_name']),
                'category' => $category,
                'scheduled_date' => $data['scheduled_date'],
                'completed_date' => ! empty($data['completed_date'])
                    ? $data['completed_date']
                    : ($completionStatus === TrainingCompletionStatus::COMPLETED ? now()->toDateString() : null),
                'is_mandatory' => (bool) ($data['is_mandatory'] ?? true),
                'completion_status' => $completionStatus,
                'score' => isset($data['score']) && $data['score'] !== '' ? number_format((float) $data['score'], 2, '.', '') : null,
                'notes' => $data['notes'] ?? null,
                'recorded_by' => $actorId,
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $existing ? 'hrd_training_updated' : 'hrd_training_recorded',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['employee_id', 'training_code', 'training_name', 'category', 'scheduled_date', 'completed_date', 'is_mandatory', 'completion_status', 'score']),
                reason: $data['notes'] ?? 'Pencatatan pelatihan karyawan',
                userId: $actorId,
            );

            return $model;
        });
    }

    private function syncApprovedLeaveToAttendance(LeaveRecord $leave, ?int $actorId): void
    {
        $period = CarbonPeriod::create($leave->start_date, $leave->end_date);
        $targetStatus = $leave->leave_type->attendanceStatus();

        foreach ($period as $day) {
            $schedule = AttendanceSchedule::query()
                ->where('employee_id', $leave->employee_id)
                ->whereDate('work_date', $day->toDateString())
                ->first();

            // Skip Saturday/Sunday and any scheduled non-working day
            if (($schedule && ! $schedule->is_working_day) || (! $schedule && $day->isWeekend())) {
                continue;
            }

            $existing = AttendanceRecord::query()
                ->where('employee_id', $leave->employee_id)
                ->whereDate('attendance_date', $day->toDateString())
                ->first();

            if ($existing && $existing->is_locked) {
                continue;
            }

            $this->recordAttendance($leave->employee, [
                'attendance_date' => $day->toDateString(),
                'status' => $targetStatus,
                'source' => 'leave_sync',
                'notes' => "Sinkronisasi otomatis dari {$leave->leave_type->label()} (#{$leave->id})",
            ], $actorId);
        }
    }

    private function normalizeTime(string $time): string
    {
        $trimmed = trim($time);
        if (preg_match('/^\d{1,2}:\d{2}$/', $trimmed)) {
            return sprintf('%02d:%02d:00', ...(array_map('intval', explode(':', $trimmed))));
        }

        return Carbon::parse($trimmed)->format('H:i:s');
    }
}
