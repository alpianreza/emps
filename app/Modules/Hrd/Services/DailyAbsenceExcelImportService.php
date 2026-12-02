<?php

declare(strict_types=1);

namespace App\Modules\Hrd\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\LeaveType;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\LeaveRecord;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DailyAbsenceExcelImportService
{
    public const SOURCE_NAME = 'hrd_absence_excel';

    public const AUTO_LEAVE_TAG = '[IMPOR-REKAP-ABSEN]';

    private const VALID_NIK_PATTERN = '/^[A-Z]{2,6}\d+$/';

    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Dry-run preview of HRD daily absence workbook (.xlsx/.xls) without writing to database.
     *
     * @return array<string, mixed>
     */
    public function previewUploadedFile(UploadedFile $file, ?string $filterMonth = null): array
    {
        return $this->processFromPath(
            filePath: $file->getRealPath(),
            originalFilename: $file->getClientOriginalName(),
            filterMonth: $filterMonth,
            dryRun: true,
            actorId: Auth::id(),
        );
    }

    /**
     * Parse and reconcile HRD daily absence workbook (.xlsx/.xls) into attendance_records,
     * attendance_schedules (only missing), and grouped approved leave_records.
     *
     * @return array<string, mixed>
     */
    public function importUploadedFile(UploadedFile $file, ?string $filterMonth = null, ?int $actorId = null): array
    {
        return $this->processFromPath(
            filePath: $file->getRealPath(),
            originalFilename: $file->getClientOriginalName(),
            filterMonth: $filterMonth,
            dryRun: false,
            actorId: $actorId ?? Auth::id(),
        );
    }

    /**
     * Dry-run preview directly from a local file path.
     *
     * @return array<string, mixed>
     */
    public function previewFromPath(
        string $filePath,
        string $originalFilename = 'detail_absen.xlsx',
        ?string $filterMonth = null,
    ): array {
        return $this->processFromPath(
            filePath: $filePath,
            originalFilename: $originalFilename,
            filterMonth: $filterMonth,
            dryRun: true,
            actorId: Auth::id(),
        );
    }

    /**
     * Execute full reconciliation import directly from a local file path.
     *
     * @return array<string, mixed>
     */
    public function importFromPath(
        string $filePath,
        string $originalFilename = 'detail_absen.xlsx',
        ?string $filterMonth = null,
        ?int $actorId = null,
    ): array {
        return $this->processFromPath(
            filePath: $filePath,
            originalFilename: $originalFilename,
            filterMonth: $filterMonth,
            dryRun: false,
            actorId: $actorId ?? Auth::id(),
        );
    }

    /**
     * Core deterministic parse -> cross-check -> (optional) atomic DB write pipeline.
     *
     * @return array<string, mixed>
     */
    private function processFromPath(
        string $filePath,
        string $originalFilename,
        ?string $filterMonth,
        bool $dryRun,
        ?int $actorId,
    ): array {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw ValidationException::withMessages([
                'absence_excel_file' => 'Berkas Excel rekap absensi tidak ditemukan atau tidak dapat dibaca.',
            ]);
        }

        $filterMonthNormalized = ($filterMonth !== null && trim($filterMonth) !== '')
            ? trim($filterMonth)
            : null;

        if ($filterMonthNormalized !== null && ! preg_match('/^\d{4}-\d{2}$/', $filterMonthNormalized)) {
            throw ValidationException::withMessages([
                'filterMonth' => 'Format filter bulan harus YYYY-MM.',
            ]);
        }

        try {
            $spreadsheet = IOFactory::load($filePath);
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'absence_excel_file' => 'Gagal membaca berkas Excel. Pastikan file berformat .xlsx/.xls valid dan tidak rusak.',
            ]);
        }

        $parsed = $this->parseWorkbook($spreadsheet, $filterMonthNormalized);

        if ($parsed['total_date_sheets_found'] === 0) {
            throw ValidationException::withMessages([
                'absence_excel_file' => 'Tidak ditemukan sheet tanggal berformat dd-mm-yyyy (mis. 30-11-2026) pada berkas Excel ini.',
            ]);
        }

        $entries = $parsed['entries'];
        $warnings = $parsed['warnings'];

        // Load all employees indexed by uppercase employee_code (NIK Karyawan, NEVER KTP)
        $employeesByCode = Employee::query()
            ->with('department:id,code,name')
            ->get(['id', 'employee_code', 'full_name', 'department_id', 'employment_status'])
            ->keyBy(static fn (Employee $e): string => strtoupper(trim($e->employee_code)));

        $matchedEntries = [];
        $unmatchedNiks = [];
        $matchedEmployeeIds = [];
        $activeDates = [];

        foreach ($entries as $entry) {
            /** @var Employee|null $emp */
            $emp = $employeesByCode->get($entry['employee_code']);
            if (! $emp) {
                $unmatchedNiks[$entry['employee_code']] = ($unmatchedNiks[$entry['employee_code']] ?? 0) + 1;

                continue;
            }

            $entry['employee'] = $emp;
            $matchedEntries[] = $entry;
            $matchedEmployeeIds[$emp->id] = true;
            $activeDates[$entry['date']] = true;
        }

        $employeeIds = array_keys($matchedEmployeeIds);

        // Apply retroactive SAKIT Nx reclassification:
        // e.g. YHS15348 marked ALPA on Fri 27-11, then SAKIT 'Dimas A 2x' on Mon 30-11 -> Fri 27-11 becomes SAKIT!
        $retroactiveResult = $this->applyRetroactiveSickStreakReclassification(
            matchedEntries: $matchedEntries,
            filterMonth: $filterMonthNormalized,
        );
        $matchedEntries = $retroactiveResult['entries'];
        $retroactiveReclassifications = $retroactiveResult['reclassifications'];

        foreach ($matchedEntries as $entry) {
            $activeDates[$entry['date']] = true;
        }
        $datesList = array_keys($activeDates);
        sort($datesList);

        // Pre-load existing attendance records & schedules for matched employees on matched dates
        /** @var array<string, AttendanceRecord> $existingRecords */
        $existingRecords = [];
        /** @var array<string, bool> $existingSchedules */
        $existingSchedules = [];

        if ($employeeIds !== [] && $datesList !== []) {
            AttendanceRecord::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereIn('attendance_date', $datesList)
                ->get()
                ->each(static function (AttendanceRecord $rec) use (&$existingRecords): void {
                    $existingRecords[$rec->employee_id.'|'.$rec->attendance_date->toDateString()] = $rec;
                });

            AttendanceSchedule::query()
                ->whereIn('employee_id', $employeeIds)
                ->whereIn('work_date', $datesList)
                ->get(['employee_id', 'work_date'])
                ->each(static function (AttendanceSchedule $sched) use (&$existingSchedules): void {
                    $existingSchedules[$sched->employee_id.'|'.$sched->work_date->toDateString()] = true;
                });
        }

        $now = now();
        $nowStr = $now->toDateTimeString();

        $countsByBlock = [
            'ALPA' => 0,
            'SAKIT' => 0,
            'CUTI_IZIN' => 0,
        ];
        $countsByLeaveLabel = [];

        $reconciledFromAbsent = 0;
        $confirmedAbsent = 0;
        $updatedExisting = 0;
        $createdNew = 0;
        $schedulesToCreateCount = 0;
        $skippedLocked = 0;
        $conflicts = [];
        $lockedWarnings = [];

        $scheduleRowsToInsert = [];
        $attendanceRowsToUpsert = [];
        $leaveEntriesToSync = [];

        foreach ($matchedEntries as $entry) {
            /** @var Employee $emp */
            $emp = $entry['employee'];
            $dateStr = $entry['date'];
            $key = $emp->id.'|'.$dateStr;
            $existing = $existingRecords[$key] ?? null;

            $countsByBlock[$entry['block']]++;
            if ($entry['block'] === 'CUTI_IZIN') {
                $labelKey = $entry['leave_label'] !== '' ? $entry['leave_label'] : 'Cuti / Izin';
                $countsByLeaveLabel[$labelKey] = ($countsByLeaveLabel[$labelKey] ?? 0) + 1;
            }

            // Guard 1: Locked periods are immutable
            if ($existing && $existing->is_locked) {
                $skippedLocked++;
                $lockedWarnings[] = "{$dateStr} · {$emp->employee_code} ({$emp->full_name}) dilewati karena periode sudah terkunci.";

                continue;
            }

            // Guard 2 (Approved Rule A1): Preserve real fingerprint/manual PRESENT or LATE scan & surface conflict!
            if ($existing && in_array($existing->status, [AttendanceStatus::PRESENT, AttendanceStatus::LATE], true)) {
                $conflicts[] = [
                    'date' => $dateStr,
                    'sheet' => $entry['sheet'],
                    'employee_id' => $emp->id,
                    'employee_code' => $emp->employee_code,
                    'employee_name' => $emp->full_name,
                    'department' => $emp->department?->name ?? $entry['excel_department'],
                    'excel_block' => $entry['block'],
                    'excel_detail' => $this->formatExcelDetail($entry),
                    'db_status' => $existing->status->value,
                    'db_status_label' => $existing->status->label(),
                    'clock_in' => $existing->clock_in ? substr((string) $existing->clock_in, 0, 5) : null,
                    'clock_out' => $existing->clock_out ? substr((string) $existing->clock_out, 0, 5) : null,
                    'db_source' => $existing->source,
                ];

                continue;
            }

            // Create missing schedule so HrdScoringService can evaluate full-month sick/maternity employees cleanly
            if (! isset($existingSchedules[$key])) {
                $schedulesToCreateCount++;
                $scheduleRowsToInsert[] = $this->buildScheduleRow($emp, $dateStr, $actorId, $nowStr);
                $existingSchedules[$key] = true;
            }

            /** @var AttendanceStatus $targetStatus */
            $targetStatus = $entry['target_status'];

            if ($existing === null) {
                $createdNew++;
            } elseif ($existing->status === AttendanceStatus::UNEXCUSED_ABSENT && $targetStatus !== AttendanceStatus::UNEXCUSED_ABSENT) {
                $reconciledFromAbsent++;
            } elseif ($existing->status === AttendanceStatus::UNEXCUSED_ABSENT && $targetStatus === AttendanceStatus::UNEXCUSED_ABSENT) {
                $confirmedAbsent++;
            } else {
                $updatedExisting++;
            }

            $attendanceRowsToUpsert[] = [
                'employee_id' => $emp->id,
                'attendance_date' => $dateStr,
                'clock_in' => null,
                'clock_out' => null,
                'late_minutes' => 0,
                'early_leave_minutes' => 0,
                'actual_work_minutes' => 0,
                'status' => $targetStatus->value,
                'fingerprint_device_id' => null,
                'source' => self::SOURCE_NAME,
                'raw_payload' => json_encode([
                    'format' => 'hrd_daily_absence_xlsx',
                    'filename' => $originalFilename,
                    'sheet' => $entry['sheet'],
                    'block' => $entry['block'],
                    'original_excel_block' => $entry['original_excel_block'] ?? $entry['block'],
                    'retroactive_reclassified' => ! empty($entry['retroactive_from_date']),
                    'retroactive_from_date' => $entry['retroactive_from_date'] ?? null,
                    'retroactive_streak' => isset($entry['retroactive_streak_count']) ? $entry['retroactive_streak_count'].'x' : null,
                    'leave_label' => $entry['leave_label'],
                    'diagnosis' => $entry['diagnosis'],
                    'excel_department' => $entry['excel_department'],
                    'previous_status' => $existing?->status?->value,
                    'previous_source' => $existing?->source,
                ], JSON_UNESCAPED_UNICODE),
                'is_locked' => false,
                'notes' => $this->buildAttendanceNote($entry),
                'recorded_by' => $actorId,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];

            if ($entry['leave_type'] !== null) {
                $leaveEntriesToSync[] = $entry;
            }
        }

        // Build grouped consecutive leave spans for both preview reporting & idempotent DB sync
        $groupedLeaveSpans = $this->groupConsecutiveLeaveSpans($leaveEntriesToSync);

        $leaveSyncStats = [
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped_manual' => 0,
            'cleaned_stale' => 0,
        ];

        $processedDatesList = array_values(array_unique(array_merge(
            array_map(
                static fn (array $s): string => $s['date'],
                $parsed['processed_sheets']
            ),
            $datesList
        )));
        sort($processedDatesList);

        if (! $dryRun) {
            DB::transaction(function () use (
                $scheduleRowsToInsert,
                $attendanceRowsToUpsert,
                $groupedLeaveSpans,
                $employeeIds,
                $processedDatesList,
                $originalFilename,
                $actorId,
                &$leaveSyncStats
            ): void {
                // 1. Insert ONLY missing schedules (never overwrite existing schedules)
                foreach (array_chunk($scheduleRowsToInsert, 500) as $chunk) {
                    AttendanceSchedule::query()->insertOrIgnore($chunk);
                }

                // 2. Upsert non-conflicting, unlocked attendance records
                foreach (array_chunk($attendanceRowsToUpsert, 500) as $chunk) {
                    AttendanceRecord::query()->upsert(
                        $chunk,
                        ['employee_id', 'attendance_date'],
                        [
                            'clock_in',
                            'clock_out',
                            'late_minutes',
                            'early_leave_minutes',
                            'actual_work_minutes',
                            'status',
                            'fingerprint_device_id',
                            'source',
                            'raw_payload',
                            'notes',
                            'recorded_by',
                            'updated_at',
                        ]
                    );
                }

                // 3. Synchronize grouped approved LeaveRecords idempotently
                if ($processedDatesList !== []) {
                    $leaveSyncStats = $this->syncGroupedLeaveRecords(
                        spans: $groupedLeaveSpans,
                        importedEmployeeIds: $employeeIds,
                        processedDates: $processedDatesList,
                        originalFilename: $originalFilename,
                        actorId: $actorId,
                    );
                }
            });

            $this->auditLogService->record(
                action: 'hrd_daily_absence_excel_imported',
                auditable: AttendanceRecord::class,
                newValues: [
                    'filename' => $originalFilename,
                    'filter_month' => $filterMonthNormalized,
                    'sheets_processed' => count($parsed['processed_sheets']),
                    'date_from' => $datesList[0] ?? null,
                    'date_to' => $datesList !== [] ? $datesList[count($datesList) - 1] : null,
                    'total_rows_parsed' => count($entries),
                    'matched_rows' => count($matchedEntries),
                    'records_written' => count($attendanceRowsToUpsert),
                    'reconciled_from_absent' => $reconciledFromAbsent,
                    'confirmed_absent' => $confirmedAbsent,
                    'updated_existing' => $updatedExisting,
                    'created_new' => $createdNew,
                    'schedules_created' => $schedulesToCreateCount,
                    'leave_spans_grouped' => count($groupedLeaveSpans),
                    'leave_sync' => $leaveSyncStats,
                    'retroactive_sick_reclassifications' => count($retroactiveReclassifications),
                    'conflicts_preserved' => count($conflicts),
                    'skipped_locked' => $skippedLocked,
                    'unmatched_niks' => array_keys($unmatchedNiks),
                ],
                reason: "Impor rekonsiliasi rekap absensi harian Excel ({$originalFilename})",
                userId: $actorId,
            );
        }

        foreach ($unmatchedNiks as $nik => $cnt) {
            $warnings[] = "NIK Karyawan '{$nik}' ({$cnt} baris) tidak ditemukan di Master Karyawan (dilewati).";
        }
        foreach (array_slice($lockedWarnings, 0, 10) as $lw) {
            $warnings[] = $lw;
        }

        arsort($countsByLeaveLabel);

        return [
            'dry_run' => $dryRun,
            'filename' => $originalFilename,
            'filter_month' => $filterMonthNormalized,
            'total_sheets_in_workbook' => $spreadsheet->getSheetCount(),
            'total_date_sheets_found' => $parsed['total_date_sheets_found'],
            'processed_sheets' => $parsed['processed_sheets'],
            'out_of_period_sheets' => $parsed['out_of_period_sheets'],
            'ignored_sheets' => $parsed['ignored_sheets'],
            'date_from' => $datesList[0] ?? null,
            'date_to' => $datesList !== [] ? $datesList[count($datesList) - 1] : null,
            'total_rows_parsed' => count($entries),
            'matched_rows' => count($matchedEntries),
            'matched_employees' => count($employeeIds),
            'merged_multiline_diagnoses' => $parsed['merged_multiline_diagnoses'],
            'counts_by_block' => $countsByBlock,
            'counts_by_leave_label' => $countsByLeaveLabel,
            'records_to_write' => count($attendanceRowsToUpsert),
            'reconciled_from_absent' => $reconciledFromAbsent,
            'confirmed_absent' => $confirmedAbsent,
            'updated_existing' => $updatedExisting,
            'created_new' => $createdNew,
            'schedules_to_create' => $schedulesToCreateCount,
            'leave_spans_count' => count($groupedLeaveSpans),
            'leave_sync' => $leaveSyncStats,
            'retroactive_reclassifications_count' => count($retroactiveReclassifications),
            'retroactive_reclassifications' => $retroactiveReclassifications,
            'conflicts_count' => count($conflicts),
            'conflicts' => $conflicts,
            'skipped_locked' => $skippedLocked,
            'unmatched_niks' => array_keys($unmatchedNiks),
            'warnings' => $warnings,
        ];
    }

    /**
     * Parse all dd-mm-yyyy date sheets strictly within each block's merged boundary,
     * ignoring non-date sheets, identical scratchpad rows below the merge, and Column R notes.
     *
     * @return array{
     *   total_date_sheets_found: int,
     *   processed_sheets: list<array{sheet: string, date: string, alpa: int, sakit: int, cuti_izin: int, total: int}>,
     *   out_of_period_sheets: list<array{sheet: string, date: string, rows: int}>,
     *   ignored_sheets: list<string>,
     *   merged_multiline_diagnoses: int,
     *   entries: list<array<string, mixed>>,
     *   warnings: list<string>
     * }
     */
    private function parseWorkbook(Spreadsheet $spreadsheet, ?string $filterMonth): array
    {
        $dateSheets = [];
        $ignoredSheets = [];

        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $rawTitle = $sheet->getTitle();
            $parsedDate = $this->parseSheetDate($rawTitle);

            if ($parsedDate === null) {
                $ignoredSheets[] = trim($rawTitle) !== '' ? trim($rawTitle) : $rawTitle;

                continue;
            }

            $dateSheets[] = [
                'date' => $parsedDate,
                'raw_title' => $rawTitle,
                'trimmed_title' => trim($rawTitle),
                'sheet' => $sheet,
            ];
        }

        // Process chronologically ascending for deterministic leave span merging & reporting
        usort($dateSheets, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        $processedSheets = [];
        $outOfPeriodSheets = [];
        $entries = [];
        $warnings = [];
        $mergedMultilineDiagnoses = 0;

        foreach ($dateSheets as $meta) {
            /** @var Worksheet $sheet */
            $sheet = $meta['sheet'];
            $dateStr = $meta['date'];
            $sheetLabel = $meta['trimmed_title'];

            $sheetParsed = $this->parseSingleDateSheet($sheet, $dateStr, $sheetLabel);

            if ($filterMonth !== null && substr($dateStr, 0, 7) !== $filterMonth) {
                $outOfPeriodSheets[] = [
                    'sheet' => $sheetLabel,
                    'date' => $dateStr,
                    'rows' => count($sheetParsed['entries']),
                ];

                continue;
            }

            $mergedMultilineDiagnoses += $sheetParsed['merged_multiline_diagnoses'];
            foreach ($sheetParsed['warnings'] as $w) {
                $warnings[] = $w;
            }

            $alpaCnt = 0;
            $sakitCnt = 0;
            $cutiCnt = 0;
            foreach ($sheetParsed['entries'] as $entry) {
                $entries[] = $entry;
                if ($entry['block'] === 'ALPA') {
                    $alpaCnt++;
                } elseif ($entry['block'] === 'SAKIT') {
                    $sakitCnt++;
                } else {
                    $cutiCnt++;
                }
            }

            $processedSheets[] = [
                'sheet' => $sheetLabel,
                'date' => $dateStr,
                'alpa' => $alpaCnt,
                'sakit' => $sakitCnt,
                'cuti_izin' => $cutiCnt,
                'total' => $alpaCnt + $sakitCnt + $cutiCnt,
            ];
        }

        return [
            'total_date_sheets_found' => count($dateSheets),
            'processed_sheets' => $processedSheets,
            'out_of_period_sheets' => $outOfPeriodSheets,
            'ignored_sheets' => $ignoredSheets,
            'merged_multiline_diagnoses' => $mergedMultilineDiagnoses,
            'entries' => $entries,
            'warnings' => $warnings,
        ];
    }

    /**
     * Parse one dd-mm-yyyy sheet's 3 side-by-side blocks (ALPA C..E, SAKIT G..J, CUTI & IZIN L..O).
     *
     * @return array{entries: list<array<string, mixed>>, merged_multiline_diagnoses: int, warnings: list<string>}
     */
    private function parseSingleDateSheet(Worksheet $sheet, string $dateStr, string $sheetLabel): array
    {
        $bounds = $this->detectBlockRowBounds($sheet);

        $rawEntries = [];
        $mergedMultilineDiagnoses = 0;
        $warnings = [];

        // Block 1: ALPA (Col C = NIK, Col D = Nama, Col E = Dept/Line)
        for ($row = 2; $row <= $bounds['ALPA']; $row++) {
            $nik = $this->normalizeNik($this->cellText($sheet, "C{$row}"));
            if ($nik === null) {
                continue;
            }

            $rawEntries[] = [
                'date' => $dateStr,
                'sheet' => $sheetLabel,
                'row' => $row,
                'block' => 'ALPA',
                'employee_code' => $nik,
                'excel_name' => $this->cellText($sheet, "D{$row}"),
                'excel_department' => $this->cellText($sheet, "E{$row}"),
                'diagnosis' => '',
                'leave_label' => '',
                'normalized_sub_label' => 'alpa',
                'target_status' => AttendanceStatus::UNEXCUSED_ABSENT,
                'leave_type' => null,
            ];
        }

        // Block 2: SAKIT (Col G = NIK, Col H = Nama, Col I = Dept/Line, Col J = Diagnosa + multi-line continuations)
        $lastSickIndex = null;
        for ($row = 2; $row <= $bounds['SAKIT']; $row++) {
            $rawNikCell = $this->cellText($sheet, "G{$row}");
            $nik = $this->normalizeNik($rawNikCell);
            $diagText = $this->cellText($sheet, "J{$row}");

            if ($nik !== null) {
                $rawEntries[] = [
                    'date' => $dateStr,
                    'sheet' => $sheetLabel,
                    'row' => $row,
                    'block' => 'SAKIT',
                    'employee_code' => $nik,
                    'excel_name' => $this->cellText($sheet, "H{$row}"),
                    'excel_department' => $this->cellText($sheet, "I{$row}"),
                    'diagnosis' => $diagText,
                    'leave_label' => 'Sakit',
                    'normalized_sub_label' => 'sakit',
                    'target_status' => AttendanceStatus::SICK_VERIFIED,
                    'leave_type' => LeaveType::SICK_DOCTOR,
                ];
                $lastSickIndex = count($rawEntries) - 1;
            } elseif ($rawNikCell === '' && $diagText !== '' && $lastSickIndex !== null) {
                // Multi-line wrapped diagnosis continuation (e.g. 'akibat infeksi bakteri)')
                $prevDiag = $rawEntries[$lastSickIndex]['diagnosis'];
                $rawEntries[$lastSickIndex]['diagnosis'] = trim($prevDiag.' '.$diagText);
                $mergedMultilineDiagnoses++;
            }
        }

        // Block 3: CUTI & IZIN (Col L = NIK, Col M = Nama, Col N = Jenis Cuti/Izin, Col O = Dept/Line)
        for ($row = 2; $row <= $bounds['CUTI_IZIN']; $row++) {
            $nik = $this->normalizeNik($this->cellText($sheet, "L{$row}"));
            if ($nik === null) {
                continue;
            }

            $rawLeaveLabel = $this->cellText($sheet, "N{$row}");
            $leaveMapping = $this->mapLeaveLabel($rawLeaveLabel);

            $rawEntries[] = [
                'date' => $dateStr,
                'sheet' => $sheetLabel,
                'row' => $row,
                'block' => 'CUTI_IZIN',
                'employee_code' => $nik,
                'excel_name' => $this->cellText($sheet, "M{$row}"),
                'excel_department' => $this->cellText($sheet, "O{$row}"),
                'diagnosis' => '',
                'leave_label' => $leaveMapping['label'],
                'normalized_sub_label' => $leaveMapping['sub_key'],
                'target_status' => $leaveMapping['status'],
                'leave_type' => $leaveMapping['leave_type'],
            ];
        }

        // Deduplicate same-day employee entries if ever duplicated across blocks in a sheet
        $deduped = [];
        foreach ($rawEntries as $entry) {
            $empCode = $entry['employee_code'];
            if (! isset($deduped[$empCode])) {
                $deduped[$empCode] = $entry;

                continue;
            }

            $prev = $deduped[$empCode];
            // Prefer documented SAKIT / CUTI_IZIN over ALPA if both appear on the same sheet
            if ($prev['block'] === 'ALPA' && $entry['block'] !== 'ALPA') {
                $deduped[$empCode] = $entry;
                $warnings[] = "Sheet {$sheetLabel}: {$empCode} muncul ganda (ALPA & {$entry['block']}); memakai {$entry['block']}.";
            } else {
                $warnings[] = "Sheet {$sheetLabel}: {$empCode} muncul ganda ({$prev['block']} & {$entry['block']}); entri kedua dilewati.";
            }
        }

        return [
            'entries' => array_values($deduped),
            'merged_multiline_diagnoses' => $mergedMultilineDiagnoses,
            'warnings' => $warnings,
        ];
    }

    /**
     * Detect exact last row for each of the 3 blocks from Excel's vertical merges (B2:Bxx, F2:Fxx, K2:Kxx).
     * Falls back safely to scanning until scratchpad separator if a sheet has unmerged headers.
     *
     * @return array{ALPA: int, SAKIT: int, CUTI_IZIN: int}
     */
    private function detectBlockRowBounds(Worksheet $sheet): array
    {
        $mergeEnd = [
            'ALPA' => null,
            'SAKIT' => null,
            'CUTI_IZIN' => null,
        ];

        foreach ($sheet->getMergeCells() as $range) {
            if (preg_match('/^B2:B(\d+)$/i', $range, $m)) {
                $mergeEnd['ALPA'] = (int) $m[1];
            } elseif (preg_match('/^F2:F(\d+)$/i', $range, $m)) {
                $mergeEnd['SAKIT'] = (int) $m[1];
            } elseif (preg_match('/^K2:K(\d+)$/i', $range, $m)) {
                $mergeEnd['CUTI_IZIN'] = (int) $m[1];
            }
        }

        $knownMergeEnds = array_filter($mergeEnd, static fn (?int $v): bool => $v !== null);
        if ($knownMergeEnds !== []) {
            $sharedFallback = max($knownMergeEnds);

            return [
                'ALPA' => $mergeEnd['ALPA'] ?? $sharedFallback,
                'SAKIT' => $mergeEnd['SAKIT'] ?? $sharedFallback,
                'CUTI_IZIN' => $mergeEnd['CUTI_IZIN'] ?? $sharedFallback,
            ];
        }

        // Fallback when a sheet has no B2:Bxx/F2:Fxx/K2:Kxx vertical merges:
        // scan down from row 2 while rows look like valid table rows, stopping before scratchpad text.
        $highestRow = min((int) $sheet->getHighestDataRow(), 500);
        $lastValidRow = 2;
        $consecutiveBlankRows = 0;

        for ($r = 2; $r <= $highestRow; $r++) {
            $cVal = $this->cellText($sheet, "C{$r}");
            $gVal = $this->cellText($sheet, "G{$r}");
            $lVal = $this->cellText($sheet, "L{$r}");
            $jVal = $this->cellText($sheet, "J{$r}");

            $hasNik = $this->normalizeNik($cVal) !== null
                || $this->normalizeNik($gVal) !== null
                || $this->normalizeNik($lVal) !== null;

            $hasDiagContinuation = ($gVal === '' && $jVal !== '');

            if ($hasNik || $hasDiagContinuation) {
                $lastValidRow = $r;
                $consecutiveBlankRows = 0;
            } elseif ($cVal === '' && $gVal === '' && $lVal === '' && $jVal === '') {
                $consecutiveBlankRows++;
                if ($consecutiveBlankRows >= 3) {
                    break;
                }
            } else {
                // Non-NIK text (like scratchpad 'Yeni A (14892)') indicates end of official table
                break;
            }
        }

        return [
            'ALPA' => $lastValidRow,
            'SAKIT' => $lastValidRow,
            'CUTI_IZIN' => $lastValidRow,
        ];
    }

    /**
     * Parse dd-mm-yyyy (with optional trailing/leading whitespace) into Y-m-d.
     */
    private function parseSheetDate(string $sheetTitle): ?string
    {
        $trimmed = trim($sheetTitle);
        if (! preg_match('/^(\d{1,2})[-.\/](\d{1,2})[-.\/](\d{4})$/', $trimmed, $m)) {
            return null;
        }

        $day = (int) $m[1];
        $month = (int) $m[2];
        $year = (int) $m[3];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Normalize & validate NIK Karyawan (rejects scratchpad prose, names with parentheses, etc.).
     */
    private function normalizeNik(string $raw): ?string
    {
        $cleaned = strtoupper(trim($raw));
        if ($cleaned === '' || ! preg_match(self::VALID_NIK_PATTERN, $cleaned)) {
            return null;
        }

        return $cleaned;
    }

    private function cellText(Worksheet $sheet, string $coordinate): string
    {
        $val = $sheet->getCell($coordinate)->getCalculatedValue();
        if ($val === null) {
            return '';
        }

        $text = trim((string) $val);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Map Excel CUTI & IZIN column N text into LeaveType + AttendanceStatus (Rule A2: Ijin = excused_leave).
     *
     * @return array{label: string, sub_key: string, leave_type: LeaveType, status: AttendanceStatus}
     */
    private function mapLeaveLabel(string $rawLabel): array
    {
        $label = $rawLabel !== '' ? $rawLabel : 'Cuti / Izin';
        $lower = mb_strtolower($label);

        return match (true) {
            str_contains($lower, 'tahunan') => [
                'label' => $label,
                'sub_key' => 'cuti_tahunan',
                'leave_type' => LeaveType::ANNUAL,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'keguguran') => [
                'label' => $label,
                'sub_key' => 'cuti_keguguran',
                'leave_type' => LeaveType::MATERNITY,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'melahirkan') && str_contains($lower, 'istri') => [
                'label' => $label,
                'sub_key' => 'izin_istri_melahirkan',
                'leave_type' => LeaveType::PATERNITY,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'melahirkan') => [
                'label' => $label,
                'sub_key' => 'cuti_melahirkan',
                'leave_type' => LeaveType::MATERNITY,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'sakit') => [
                'label' => $label,
                'sub_key' => 'sakit',
                'leave_type' => LeaveType::SICK_DOCTOR,
                'status' => AttendanceStatus::SICK_VERIFIED,
            ],
            str_contains($lower, 'duka') || str_contains($lower, 'meninggal') => [
                'label' => $label,
                'sub_key' => 'izin_duka',
                'leave_type' => LeaveType::BEREAVEMENT,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'dinas') || str_contains($lower, 'tugas') => [
                'label' => $label,
                'sub_key' => 'dinas_resmi',
                'leave_type' => LeaveType::OFFICIAL_DUTY,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'unpaid') || str_contains($lower, 'tanpa upah') => [
                'label' => $label,
                'sub_key' => 'izin_unpaid',
                'leave_type' => LeaveType::UNPAID,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            str_contains($lower, 'khusus') => [
                'label' => $label,
                'sub_key' => 'cuti_khusus',
                'leave_type' => LeaveType::OTHER,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            $lower === 'ijin' || $lower === 'izin' => [
                'label' => $label,
                'sub_key' => 'ijin',
                'leave_type' => LeaveType::OTHER,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
            default => [
                'label' => $label,
                'sub_key' => 'lainnya_'.substr(md5($lower), 0, 8),
                'leave_type' => LeaveType::OTHER,
                'status' => AttendanceStatus::EXCUSED_LEAVE,
            ],
        };
    }

    /**
     * Build standard PT YoungHyun Star schedule row for missing dates (e.g. full-month maternity/sick leave).
     *
     * @return array<string, mixed>
     */
    private function buildScheduleRow(Employee $employee, string $dateStr, ?int $actorId, string $nowStr): array
    {
        $day = Carbon::parse($dateStr);
        $isSecurity = strtoupper((string) ($employee->department?->code ?? '')) === 'SEC';

        if ($isSecurity) {
            return [
                'employee_id' => $employee->id,
                'work_date' => $dateStr,
                'shift_code' => 'SEC-SHIFT-1',
                'scheduled_start' => '07:00:00',
                'scheduled_end' => '15:00:00',
                'scheduled_minutes' => RawFingerprintCsvImportService::REGULAR_NET_MINUTES,
                'break_minutes' => 0,
                'is_working_day' => true,
                'source' => self::SOURCE_NAME,
                'created_by' => $actorId,
                'created_at' => $nowStr,
                'updated_at' => $nowStr,
            ];
        }

        $isWeekend = $day->isWeekend();
        $isFriday = $day->isFriday();

        return [
            'employee_id' => $employee->id,
            'work_date' => $dateStr,
            'shift_code' => $isWeekend ? 'OFF-WEEKEND' : ($isFriday ? 'SHIFT-JUMAT' : 'SHIFT-REG'),
            'scheduled_start' => RawFingerprintCsvImportService::REGULAR_START,
            'scheduled_end' => $isFriday ? RawFingerprintCsvImportService::FRIDAY_END : RawFingerprintCsvImportService::REGULAR_END,
            'scheduled_minutes' => $isWeekend ? 0 : RawFingerprintCsvImportService::REGULAR_NET_MINUTES,
            'break_minutes' => $isWeekend ? 0 : ($isFriday ? RawFingerprintCsvImportService::FRIDAY_BREAK_MINUTES : RawFingerprintCsvImportService::REGULAR_BREAK_MINUTES),
            'is_working_day' => ! $isWeekend,
            'source' => self::SOURCE_NAME,
            'created_by' => $actorId,
            'created_at' => $nowStr,
            'updated_at' => $nowStr,
        ];
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function buildAttendanceNote(array $entry): string
    {
        if ($entry['block'] === 'ALPA') {
            return "Alpa — Rekap Absen Harian HRD ({$entry['sheet']})";
        }

        if ($entry['block'] === 'SAKIT') {
            $diag = trim((string) $entry['diagnosis']);
            if (! empty($entry['retroactive_from_date'])) {
                $srcSheet = $entry['retroactive_from_sheet'] ?? $entry['retroactive_from_date'];
                $streak = isset($entry['retroactive_streak_count']) ? $entry['retroactive_streak_count'].'x' : '';
                $prefix = $diag !== '' ? "Sakit: {$diag}" : 'Sakit';

                return trim("{$prefix} — Diubah otomatis dari Alpa (rujukan Sakit {$streak} pada {$srcSheet})");
            }

            return $diag !== ''
                ? "Sakit: {$diag} — Rekap Absen Harian HRD"
                : "Sakit — Rekap Absen Harian HRD ({$entry['sheet']})";
        }

        $label = $entry['leave_label'] !== '' ? $entry['leave_label'] : 'Cuti / Izin';

        return "{$label} — Rekap Absen Harian HRD ({$entry['sheet']})";
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function formatExcelDetail(array $entry): string
    {
        if ($entry['block'] === 'ALPA') {
            return 'Alpa';
        }

        if ($entry['block'] === 'SAKIT') {
            $diag = trim((string) $entry['diagnosis']);

            return $diag !== '' ? "Sakit ({$diag})" : 'Sakit';
        }

        return $entry['leave_label'] !== '' ? (string) $entry['leave_label'] : 'Cuti / Izin';
    }

    /**
     * Group consecutive working dates per (employee, leave_type, sub_label) into continuous LeaveRecord spans,
     * bridging Sat–Sun weekends when Friday & Monday share the exact same leave category.
     *
     * @param  list<array<string, mixed>>  $leaveEntries
     * @return list<array{
     *   employee_id: int,
     *   leave_type: LeaveType,
     *   sub_key: string,
     *   label: string,
     *   start_date: string,
     *   end_date: string,
     *   working_days_count: int,
     *   total_days: int,
     *   reason: string
     * }>
     */
    private function groupConsecutiveLeaveSpans(array $leaveEntries): array
    {
        /** @var array<string, list<array<string, mixed>>> $buckets */
        $buckets = [];
        foreach ($leaveEntries as $entry) {
            /** @var Employee $emp */
            $emp = $entry['employee'];
            /** @var LeaveType $lt */
            $lt = $entry['leave_type'];
            $bucketKey = $emp->id.'|'.$lt->value.'|'.$entry['normalized_sub_label'];
            $buckets[$bucketKey][] = $entry;
        }

        $spans = [];

        foreach ($buckets as $bucket) {
            usort($bucket, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

            $current = null;
            foreach ($bucket as $entry) {
                $d = Carbon::parse($entry['date'])->startOfDay();
                $diag = trim((string) $entry['diagnosis']);

                if ($current === null) {
                    $current = [
                        'employee_id' => $entry['employee']->id,
                        'leave_type' => $entry['leave_type'],
                        'sub_key' => $entry['normalized_sub_label'],
                        'label' => $entry['leave_label'] !== '' ? $entry['leave_label'] : $entry['leave_type']->label(),
                        'start' => $d,
                        'end' => $d,
                        'working_days_count' => 1,
                        'diagnoses' => $diag !== '' ? [$diag] : [],
                    ];

                    continue;
                }

                $diffDays = (int) $current['end']->diffInDays($d);
                $isConsecutive = $diffDays === 1
                    || ($current['end']->isFriday() && $d->isMonday() && $diffDays === 3);

                if ($isConsecutive) {
                    $current['end'] = $d;
                    $current['working_days_count']++;
                    if ($diag !== '' && ! in_array($diag, $current['diagnoses'], true)) {
                        $current['diagnoses'][] = $diag;
                    }
                } else {
                    $spans[] = $this->finalizeLeaveSpan($current);
                    $current = [
                        'employee_id' => $entry['employee']->id,
                        'leave_type' => $entry['leave_type'],
                        'sub_key' => $entry['normalized_sub_label'],
                        'label' => $entry['leave_label'] !== '' ? $entry['leave_label'] : $entry['leave_type']->label(),
                        'start' => $d,
                        'end' => $d,
                        'working_days_count' => 1,
                        'diagnoses' => $diag !== '' ? [$diag] : [],
                    ];
                }
            }

            if ($current !== null) {
                $spans[] = $this->finalizeLeaveSpan($current);
            }
        }

        usort($spans, static function (array $a, array $b): int {
            return [$a['start_date'], $a['employee_id']] <=> [$b['start_date'], $b['employee_id']];
        });

        return $spans;
    }

    /**
     * @param  array<string, mixed>  $span
     * @return array{
     *   employee_id: int,
     *   leave_type: LeaveType,
     *   sub_key: string,
     *   label: string,
     *   start_date: string,
     *   end_date: string,
     *   working_days_count: int,
     *   total_days: int,
     *   reason: string
     * }
     */
    private function finalizeLeaveSpan(array $span): array
    {
        /** @var Carbon $start */
        $start = $span['start'];
        /** @var Carbon $end */
        $end = $span['end'];
        /** @var LeaveType $leaveType */
        $leaveType = $span['leave_type'];
        /** @var list<string> $diagnoses */
        $diagnoses = $span['diagnoses'];

        if ($leaveType === LeaveType::SICK_DOCTOR) {
            $reason = $diagnoses !== []
                ? 'Sakit: '.implode('; ', $diagnoses)
                : 'Sakit (Rekap Absen Harian HRD)';
        } else {
            $reason = "{$span['label']} (Rekap Absen Harian HRD)";
        }

        return [
            'employee_id' => (int) $span['employee_id'],
            'leave_type' => $leaveType,
            'sub_key' => (string) $span['sub_key'],
            'label' => (string) $span['label'],
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'working_days_count' => (int) $span['working_days_count'],
            'total_days' => (int) $start->diffInDays($end) + 1,
            'reason' => mb_substr($reason, 0, 500),
        ];
    }

    /**
     * Idempotently synchronize grouped LeaveRecord rows tagged with AUTO_LEAVE_TAG.
     * Never deletes or overwrites manual HRD LeaveRecords.
     *
     * @param  list<array{
     *   employee_id: int,
     *   leave_type: LeaveType,
     *   sub_key: string,
     *   label: string,
     *   start_date: string,
     *   end_date: string,
     *   working_days_count: int,
     *   total_days: int,
     *   reason: string
     * }>  $spans
     * @param  list<int>  $importedEmployeeIds
     * @param  list<string>  $processedDates
     * @return array{created: int, updated: int, unchanged: int, skipped_manual: int, cleaned_stale: int}
     */
    private function syncGroupedLeaveRecords(
        array $spans,
        array $importedEmployeeIds,
        array $processedDates,
        string $originalFilename,
        ?int $actorId,
    ): array {
        $stats = [
            'created' => 0,
            'updated' => 0,
            'unchanged' => 0,
            'skipped_manual' => 0,
            'cleaned_stale' => 0,
        ];

        if ($importedEmployeeIds === [] || $processedDates === []) {
            return $stats;
        }

        $minDate = $processedDates[0];
        $maxDate = $processedDates[count($processedDates) - 1];
        $processedDateSet = array_fill_keys($processedDates, true);

        // Load existing overlapping LeaveRecords for imported employees in [minDate, maxDate]
        $existingLeaves = LeaveRecord::query()
            ->whereIn('employee_id', $importedEmployeeIds)
            ->whereDate('start_date', '<=', $maxDate)
            ->whereDate('end_date', '>=', $minDate)
            ->get();

        $manualByEmployee = [];
        $autoByEmployee = [];

        foreach ($existingLeaves as $leave) {
            $isAuto = str_starts_with((string) ($leave->approval_notes ?? ''), self::AUTO_LEAVE_TAG);
            if ($isAuto) {
                $autoByEmployee[$leave->employee_id][] = $leave;
            } elseif ($leave->approval_status === LeaveApprovalStatus::APPROVED) {
                $manualByEmployee[$leave->employee_id][] = $leave;
            }
        }

        $consumedAutoIds = [];
        $now = now();

        foreach ($spans as $span) {
            $empId = $span['employee_id'];
            $startStr = $span['start_date'];
            $endStr = $span['end_date'];

            // 1. Check if a manual approved LeaveRecord already covers this exact span & type
            $coveredByManual = false;
            foreach ($manualByEmployee[$empId] ?? [] as $manual) {
                if (
                    $manual->leave_type === $span['leave_type']
                    && $manual->start_date->toDateString() <= $startStr
                    && $manual->end_date->toDateString() >= $endStr
                ) {
                    $coveredByManual = true;
                    break;
                }
            }
            if ($coveredByManual) {
                $stats['skipped_manual']++;

                continue;
            }

            $approvalNote = sprintf(
                '%s %s (%d hari kerja)',
                self::AUTO_LEAVE_TAG,
                $originalFilename,
                $span['working_days_count']
            );

            // 2. Find any overlapping auto-imported LeaveRecord(s) of the same leave_type
            $matchingAuto = [];
            foreach ($autoByEmployee[$empId] ?? [] as $auto) {
                if (isset($consumedAutoIds[$auto->id])) {
                    continue;
                }
                if ($auto->leave_type !== $span['leave_type']) {
                    continue;
                }
                $aStart = $auto->start_date->toDateString();
                $aEnd = $auto->end_date->toDateString();
                if ($aStart <= $endStr && $aEnd >= $startStr) {
                    $matchingAuto[] = $auto;
                }
            }

            if ($matchingAuto !== []) {
                /** @var LeaveRecord $primary */
                $primary = array_shift($matchingAuto);
                $consumedAutoIds[$primary->id] = true;

                // Remove redundant split fragments now merged into $primary
                foreach ($matchingAuto as $extra) {
                    $consumedAutoIds[$extra->id] = true;
                    $extra->delete();
                    $stats['cleaned_stale']++;
                }

                $isUnchanged = $primary->start_date->toDateString() === $startStr
                    && $primary->end_date->toDateString() === $endStr
                    && $primary->total_days === $span['total_days']
                    && $primary->reason === $span['reason']
                    && $primary->approval_status === LeaveApprovalStatus::APPROVED
                    && $primary->is_excused === true;

                if ($isUnchanged) {
                    $stats['unchanged']++;
                } else {
                    $primary->update([
                        'start_date' => $startStr,
                        'end_date' => $endStr,
                        'total_days' => $span['total_days'],
                        'approval_status' => LeaveApprovalStatus::APPROVED,
                        'is_excused' => true,
                        'reason' => $span['reason'],
                        'approved_by' => $actorId,
                        'approved_at' => $now,
                        'approval_notes' => $approvalNote,
                    ]);
                    $stats['updated']++;
                }

                continue;
            }

            // 3. Create brand-new approved LeaveRecord
            LeaveRecord::query()->create([
                'employee_id' => $empId,
                'leave_type' => $span['leave_type'],
                'start_date' => $startStr,
                'end_date' => $endStr,
                'total_days' => $span['total_days'],
                'approval_status' => LeaveApprovalStatus::APPROVED,
                'is_excused' => true,
                'reason' => $span['reason'],
                'approved_by' => $actorId,
                'approved_at' => $now,
                'approval_notes' => $approvalNote,
                'created_by' => $actorId,
            ]);
            $stats['created']++;
        }

        // 4. Clean up stale auto-imported LeaveRecords whose working days are all within the uploaded sheets
        // (e.g. when a previously imported SAKIT/CUTI day was corrected to ALPA in a re-upload)
        foreach ($autoByEmployee as $autoList) {
            foreach ($autoList as $auto) {
                if (isset($consumedAutoIds[$auto->id])) {
                    continue;
                }
                if ($this->isSpanCoveredByProcessedDates($auto->start_date, $auto->end_date, $processedDateSet)) {
                    $auto->delete();
                    $stats['cleaned_stale']++;
                }
            }
        }

        return $stats;
    }

    /**
     * @param  array<string, true>  $processedDateSet
     */
    private function isSpanCoveredByProcessedDates(Carbon $start, Carbon $end, array $processedDateSet): bool
    {
        $cursor = $start->copy()->startOfDay();
        $limit = $end->copy()->startOfDay();
        $hasWeekday = false;

        while ($cursor->lte($limit)) {
            if (! $cursor->isWeekend()) {
                $hasWeekday = true;
                if (! isset($processedDateSet[$cursor->toDateString()])) {
                    return false;
                }
            }
            $cursor->addDay();
        }

        return $hasWeekday || isset($processedDateSet[$start->toDateString()]);
    }

    /**
     * Retroactively reclassify earlier ALPA days into SAKIT when HRD later marks an employee
     * as SAKIT with a consecutive streak count suffix (e.g. 'Dimas A 2x', 'Nanjar P 3x', 'Lilih N 5x').
     *
     * Example: YHS15348 marked ALPA on Fri 27-11, then SAKIT 'Dimas A 2x' on Mon 30-11 ->
     * Mon 30-11 steps back 1 working day (skipping Sat/Sun) to Fri 27-11 and promotes it to SAKIT.
     *
     * Also supports incremental single-day uploads: if a preceding working day is not in the uploaded
     * workbook, checks if DB already has an unlocked 'hrd_absence_excel' UNEXCUSED_ABSENT record for
     * that employee on that working day (within filterMonth) and promotes it too.
     *
     * @param  list<array<string, mixed>>  $matchedEntries
     * @return array{
     *   entries: list<array<string, mixed>>,
     *   reclassifications: list<array{
     *     employee_id: int,
     *     employee_code: string,
     *     employee_name: string,
     *     department: string,
     *     date: string,
     *     source_date: string,
     *     source_sheet: string,
     *     streak_label: string,
     *     diagnosis: string,
     *     via_db_fallback: bool
     *   }>
     * }
     */
    private function applyRetroactiveSickStreakReclassification(array $matchedEntries, ?string $filterMonth): array
    {
        if ($matchedEntries === []) {
            return ['entries' => $matchedEntries, 'reclassifications' => []];
        }

        // Index entries by employee_code => [date => index]
        /** @var array<string, array<string, int>> $indexByEmpDate */
        $indexByEmpDate = [];
        foreach ($matchedEntries as $idx => $entry) {
            $indexByEmpDate[$entry['employee_code']][$entry['date']] = $idx;
        }

        // Identify candidate (employee_id, date) lookups for incremental DB fallback
        $dbFallbackCandidatesByEmp = [];
        foreach ($matchedEntries as $entry) {
            if ($entry['block'] !== 'SAKIT') {
                continue;
            }
            $streakCount = $this->extractStreakCount((string) ($entry['excel_name'] ?? ''));
            if ($streakCount === null || $streakCount < 2) {
                continue;
            }

            /** @var Employee $emp */
            $emp = $entry['employee'];
            $maxSteps = min($streakCount - 1, 31);
            $cursor = Carbon::parse($entry['date'])->startOfDay();

            for ($step = 1; $step <= $maxSteps; $step++) {
                $cursor = $this->previousWorkingDate($cursor);
                $prevDateStr = $cursor->toDateString();

                if ($filterMonth !== null && substr($prevDateStr, 0, 7) !== $filterMonth) {
                    break;
                }

                if (! isset($indexByEmpDate[$entry['employee_code']][$prevDateStr])) {
                    $dbFallbackCandidatesByEmp[$emp->id][$prevDateStr] = true;
                }
            }
        }

        // Batch-load any previously Excel-imported unlocked UNEXCUSED_ABSENT records for fallback dates
        /** @var array<string, AttendanceRecord> $priorExcelAlpaInDb */
        $priorExcelAlpaInDb = [];
        if ($dbFallbackCandidatesByEmp !== []) {
            $empIdsToCheck = array_keys($dbFallbackCandidatesByEmp);
            $datesToCheck = [];
            foreach ($dbFallbackCandidatesByEmp as $dateMap) {
                foreach (array_keys($dateMap) as $d) {
                    $datesToCheck[$d] = true;
                }
            }

            AttendanceRecord::query()
                ->whereIn('employee_id', $empIdsToCheck)
                ->whereIn('attendance_date', array_keys($datesToCheck))
                ->where('source', self::SOURCE_NAME)
                ->where('status', AttendanceStatus::UNEXCUSED_ABSENT->value)
                ->where('is_locked', false)
                ->get()
                ->each(static function (AttendanceRecord $rec) use (&$priorExcelAlpaInDb): void {
                    $priorExcelAlpaInDb[$rec->employee_id.'|'.$rec->attendance_date->toDateString()] = $rec;
                });
        }

        $reclassifications = [];
        $synthesizedEntries = [];

        // Iterate chronologically (already sorted ASC by sheet date) so earliest SAKIT Nx diagnosis wins cleanly
        foreach ($matchedEntries as $entry) {
            if ($entry['block'] !== 'SAKIT') {
                continue;
            }

            $streakCount = $this->extractStreakCount((string) ($entry['excel_name'] ?? ''));
            if ($streakCount === null || $streakCount < 2) {
                continue;
            }

            /** @var Employee $emp */
            $emp = $entry['employee'];
            $empCode = $entry['employee_code'];
            $maxSteps = min($streakCount - 1, 31);
            $cursor = Carbon::parse($entry['date'])->startOfDay();

            for ($step = 1; $step <= $maxSteps; $step++) {
                $cursor = $this->previousWorkingDate($cursor);
                $prevDateStr = $cursor->toDateString();

                if ($filterMonth !== null && substr($prevDateStr, 0, 7) !== $filterMonth) {
                    break;
                }

                // Case A: Preceding working day exists in the uploaded workbook
                if (isset($indexByEmpDate[$empCode][$prevDateStr])) {
                    $prevIdx = $indexByEmpDate[$empCode][$prevDateStr];
                    $prevBlock = $matchedEntries[$prevIdx]['block'];

                    if ($prevBlock === 'ALPA') {
                        $matchedEntries[$prevIdx]['original_excel_block'] = 'ALPA';
                        $matchedEntries[$prevIdx]['block'] = 'SAKIT';
                        $matchedEntries[$prevIdx]['target_status'] = AttendanceStatus::SICK_VERIFIED;
                        $matchedEntries[$prevIdx]['leave_type'] = LeaveType::SICK_DOCTOR;
                        $matchedEntries[$prevIdx]['leave_label'] = 'Sakit';
                        $matchedEntries[$prevIdx]['normalized_sub_label'] = 'sakit';
                        $matchedEntries[$prevIdx]['diagnosis'] = $entry['diagnosis'];
                        $matchedEntries[$prevIdx]['retroactive_from_date'] = $entry['date'];
                        $matchedEntries[$prevIdx]['retroactive_from_sheet'] = $entry['sheet'];
                        $matchedEntries[$prevIdx]['retroactive_streak_count'] = $streakCount;

                        $reclassifications[] = [
                            'employee_id' => $emp->id,
                            'employee_code' => $emp->employee_code,
                            'employee_name' => $emp->full_name,
                            'department' => $emp->department?->name ?? $entry['excel_department'],
                            'date' => $prevDateStr,
                            'source_date' => $entry['date'],
                            'source_sheet' => $entry['sheet'],
                            'streak_label' => "{$streakCount}x",
                            'diagnosis' => (string) $entry['diagnosis'],
                            'via_db_fallback' => false,
                        ];

                        continue;
                    }

                    if ($prevBlock === 'SAKIT') {
                        // Already SAKIT as part of the same streak -> keep stepping back
                        continue;
                    }

                    // Hit an unrelated CUTI_IZIN entry -> stop walking back
                    break;
                }

                // Case B (Incremental Upload): Not in uploaded workbook, check prior DB 'hrd_absence_excel' ALPA
                $dbKey = $emp->id.'|'.$prevDateStr;
                if (isset($priorExcelAlpaInDb[$dbKey])) {
                    $prevSheetLabel = $cursor->format('d-m-Y');
                    $synthEntry = [
                        'date' => $prevDateStr,
                        'sheet' => $prevSheetLabel,
                        'row' => 0,
                        'block' => 'SAKIT',
                        'original_excel_block' => 'ALPA',
                        'employee_code' => $empCode,
                        'employee' => $emp,
                        'excel_name' => $entry['excel_name'],
                        'excel_department' => $entry['excel_department'],
                        'diagnosis' => $entry['diagnosis'],
                        'leave_label' => 'Sakit',
                        'normalized_sub_label' => 'sakit',
                        'target_status' => AttendanceStatus::SICK_VERIFIED,
                        'leave_type' => LeaveType::SICK_DOCTOR,
                        'retroactive_from_date' => $entry['date'],
                        'retroactive_from_sheet' => $entry['sheet'],
                        'retroactive_streak_count' => $streakCount,
                    ];

                    $synthesizedEntries[] = $synthEntry;
                    unset($priorExcelAlpaInDb[$dbKey]);

                    $reclassifications[] = [
                        'employee_id' => $emp->id,
                        'employee_code' => $emp->employee_code,
                        'employee_name' => $emp->full_name,
                        'department' => $emp->department?->name ?? $entry['excel_department'],
                        'date' => $prevDateStr,
                        'source_date' => $entry['date'],
                        'source_sheet' => $entry['sheet'],
                        'streak_label' => "{$streakCount}x",
                        'diagnosis' => (string) $entry['diagnosis'],
                        'via_db_fallback' => true,
                    ];

                    continue;
                }

                // Gap in Excel & no prior Excel ALPA in DB (e.g. employee clocked in half-day) -> stop safely
                break;
            }
        }

        if ($synthesizedEntries !== []) {
            $matchedEntries = array_merge($matchedEntries, $synthesizedEntries);
            usort($matchedEntries, static fn (array $a, array $b): int => [$a['date'], $a['employee_code']] <=> [$b['date'], $b['employee_code']]);
        }

        usort($reclassifications, static fn (array $a, array $b): int => [$a['date'], $a['employee_code']] <=> [$b['date'], $b['employee_code']]);

        return [
            'entries' => $matchedEntries,
            'reclassifications' => $reclassifications,
        ];
    }

    /**
     * Extract consecutive day count from HRD Excel name suffix (e.g. 'Dimas A 2x' -> 2, 'Lilih N 5x' -> 5).
     */
    private function extractStreakCount(string $excelName): ?int
    {
        if (preg_match('/(?:^|\s)(\d+)\s*x\b/i', trim($excelName), $m)) {
            $n = (int) $m[1];

            return $n >= 2 ? $n : null;
        }

        return null;
    }

    /**
     * Step backward by 1 regular working day (skipping Saturday and Sunday).
     */
    private function previousWorkingDate(Carbon $date): Carbon
    {
        $cursor = $date->copy()->subDay();
        while ($cursor->isWeekend()) {
            $cursor->subDay();
        }

        return $cursor;
    }
}
