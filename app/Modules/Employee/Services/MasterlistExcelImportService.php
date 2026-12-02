<?php

namespace App\Modules\Employee\Services;

use App\Modules\Employee\Enums\ContractStatus;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

class MasterlistExcelImportService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Import PT YoungHyun Star Masterlist Excel (.xls / .xlsx) idempotently in high-speed chunks.
     *
     * @return array{
     *   total_read: int,
     *   created: int,
     *   updated: int,
     *   skipped: int,
     *   active_imported: int,
     *   exited_imported: int,
     *   sections_created: int,
     *   positions_created: int,
     *   errors: list<string>
     * }
     */
    public function importFromUploadedFile(
        UploadedFile $file,
        bool $includeExited = true,
        ?int $actorId = null,
    ): array {
        return $this->importFromPath(
            $file->getRealPath(),
            $file->getClientOriginalName(),
            $includeExited,
            $actorId
        );
    }

    /**
     * @return array{
     *   total_read: int,
     *   created: int,
     *   updated: int,
     *   skipped: int,
     *   active_imported: int,
     *   exited_imported: int,
     *   sections_created: int,
     *   positions_created: int,
     *   errors: list<string>
     * }
     */
    public function importFromPath(
        string $filePath,
        ?string $originalFilename = null,
        bool $includeExited = true,
        ?int $actorId = null,
    ): array {
        if (! is_file($filePath)) {
            throw ValidationException::withMessages(['masterlist_file' => 'Berkas Masterlist Excel tidak ditemukan.']);
        }

        // Allow ample memory & execution time for 8,700+ row .xls workbooks
        @ini_set('memory_limit', '512M');
        @set_time_limit(300);

        $actorId ??= Auth::id();
        $filename = $originalFilename ?: basename($filePath);

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);

        $sheetInfos = $reader->listWorksheetInfo($filePath);
        $targetSheetName = null;
        foreach ($sheetInfos as $ws) {
            if (strcasecmp((string) $ws['worksheetName'], 'ALL') === 0) {
                $targetSheetName = (string) $ws['worksheetName'];
                break;
            }
        }
        $targetSheetName ??= (string) ($sheetInfos[0]['worksheetName'] ?? '');
        if ($targetSheetName === '') {
            throw ValidationException::withMessages(['masterlist_file' => 'File Excel tidak memiliki lembar kerja (worksheet) yang valid.']);
        }

        $reader->setLoadSheetsOnly([$targetSheetName]);
        $reader->setReadFilter(new class implements IReadFilter {
            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                return strlen($columnAddress) === 1 || in_array($columnAddress, ['AA', 'AB', 'AC', 'AD', 'AE', 'AF', 'AG', 'AH'], true);
            }
        });

        $spreadsheet = $reader->load($filePath);
        $sheet = $spreadsheet->getSheetByName($targetSheetName) ?? $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        // Detect header row (scan rows 1..10 for NIK + Nama)
        $headerRowNum = null;
        $colMap = [];
        for ($r = 1; $r <= min(10, $highestRow); $r++) {
            $rowVals = [];
            for ($cIdx = 1; $cIdx <= 35; $cIdx++) {
                $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($cIdx);
                $val = strtolower(trim((string) $sheet->getCell("{$colLetter}{$r}")->getValue()));
                if ($val !== '') {
                    $rowVals[$colLetter] = $val;
                }
            }
            if (in_array('nik', $rowVals, true) && in_array('nama', $rowVals, true)) {
                $headerRowNum = $r;
                $colMap = $this->buildColumnMap($rowVals);
                break;
            }
        }

        if ($headerRowNum === null || ! isset($colMap['nik'], $colMap['nama'])) {
            $spreadsheet->disconnectWorksheets();
            throw ValidationException::withMessages([
                'masterlist_file' => 'Header kolom wajib ("NIK" dan "Nama") tidak ditemukan pada sheet '.$targetSheetName.'. Pastikan memakai format Masterlist PT YoungHyun Star.',
            ]);
        }

        // Preload organization lookups & single company factory
        $defaultLocation = WorkLocation::query()->orderBy('id')->firstOrFail();

        $departmentsByCode = Department::query()->get()->keyBy(static fn (Department $d): string => strtoupper($d->code));
        $positionsCache = Position::query()
            ->whereNull('section_id')
            ->get()
            ->keyBy(static fn (Position $p): string => $p->department_id.'|'.strtolower(trim($p->name)));

        $departmentsCreated = 0;
        $positionsCreated = 0;

        // Parse & deduplicate rows in memory (latest row wins if duplicate employee_code inside Excel)
        $parsedByCode = [];
        $totalRead = 0;
        $skipped = 0;
        $errors = [];

        for ($r = $headerRowNum + 1; $r <= $highestRow; $r++) {
            $rawCode = strtoupper(trim((string) $sheet->getCell($colMap['nik'].$r)->getValue()));
            $rawName = trim((string) $sheet->getCell($colMap['nama'].$r)->getValue());

            if ($rawCode === '' && $rawName === '') {
                continue;
            }
            $totalRead++;

            if ($rawCode === '' || $rawName === '') {
                $skipped++;
                if (count($errors) < 25) {
                    $errors[] = "Baris {$r}: NIK atau Nama kosong.";
                }

                continue;
            }

            $rawStatus = isset($colMap['status']) ? trim((string) $sheet->getCell($colMap['status'].$r)->getValue()) : 'Kerja';
            $isActiveRow = strcasecmp($rawStatus, 'Kerja') === 0 || strcasecmp($rawStatus, 'Aktif') === 0 || $rawStatus === '';

            if (! $includeExited && ! $isActiveRow) {
                $skipped++;

                continue;
            }

            $rawDept = isset($colMap['dept']) ? trim((string) $sheet->getCell($colMap['dept'].$r)->getValue()) : '';
            $rawJabatan = isset($colMap['jabatan']) ? trim((string) $sheet->getCell($colMap['jabatan'].$r)->getValue()) : 'Operator';
            $rawDuty = isset($colMap['duty_kind']) ? trim((string) $sheet->getCell($colMap['duty_kind'].$r)->getValue()) : 'Kontrak';
            $rawJoin = isset($colMap['tgl_masuk']) ? $sheet->getCell($colMap['tgl_masuk'].$r)->getValue() : null;
            $rawGender = isset($colMap['jk']) ? strtoupper(trim((string) $sheet->getCell($colMap['jk'].$r)->getValue())) : 'L';
            $rawExitDate = isset($colMap['tgl_keluar']) ? $sheet->getCell($colMap['tgl_keluar'].$r)->getValue() : null;
            $rawExitReason = isset($colMap['alasan_keluar']) ? trim((string) $sheet->getCell($colMap['alasan_keluar'].$r)->getValue()) : '';
            $rawContractEnd = isset($colMap['habis_kontrak']) ? $sheet->getCell($colMap['habis_kontrak'].$r)->getValue() : null;
            $rawKtp = isset($colMap['no_ktp']) ? $sheet->getCell($colMap['no_ktp'].$r)->getValue() : '';
            $rawPhone = isset($colMap['no_kontak']) ? $sheet->getCell($colMap['no_kontak'].$r)->getValue() : '';
            $rawEmail = isset($colMap['email']) ? trim((string) $sheet->getCell($colMap['email'].$r)->getValue()) : '';
            $rawEducation = isset($colMap['pendidikan']) ? trim((string) $sheet->getCell($colMap['pendidikan'].$r)->getValue()) : '';
            $rawAddress = isset($colMap['alamat']) ? trim((string) $sheet->getCell($colMap['alamat'].$r)->getValue()) : '';
            $rawRemark = isset($colMap['remark']) ? trim((string) $sheet->getCell($colMap['remark'].$r)->getValue()) : '';

            $employeeCode = mb_substr($rawCode, 0, 30);
            $fullName = mb_substr(preg_replace('/\s+/', ' ', $rawName) ?: $rawName, 0, 150);
            $gender = in_array($rawGender, ['L', 'P'], true) ? $rawGender : 'L';

            $joinDate = $this->parseExcelDate($rawJoin) ?? '2020-01-01';
            $exitDate = $this->parseExcelDate($rawExitDate);
            $contractEnd = $this->parseExcelDate($rawContractEnd);

            $employmentType = $this->mapEmploymentType($rawDuty);
            $employmentStatus = $this->mapEmploymentStatus($rawStatus, $rawExitReason);

            if ($employmentType === EmploymentType::PKWTT) {
                $contractEnd = null;
            }

            $ktpClean = $this->cleanNumericString($rawKtp);
            $ktp = $ktpClean !== '' ? mb_substr($ktpClean, 0, 32) : mb_substr('NO-KTP-'.$employeeCode, 0, 32);

            $phoneClean = $this->cleanPhoneString($rawPhone);
            $emailClean = ($rawEmail !== '' && filter_var(strtolower($rawEmail), FILTER_VALIDATE_EMAIL))
                ? mb_substr(strtolower($rawEmail), 0, 150)
                : null;

            // Resolve Department & Position directly (2-level hierarchy: Departemen -> Jabatan, no Divisi/Section)
            [$deptCode, $deptName, $jobFamily] = $this->normalizeDepartment($rawDept, $rawJabatan);
            /** @var Department|null $department */
            $department = $departmentsByCode->get($deptCode);
            if (! $department) {
                $department = Department::query()->create([
                    'code' => $deptCode,
                    'name' => $deptName,
                    'description' => "Departemen {$deptName} — PT YoungHyun Star",
                    'is_active' => true,
                ]);
                $departmentsByCode->put($deptCode, $department);
                $departmentsCreated++;
            }

            $sectionId = null;

            $positionName = $rawJabatan !== '' ? mb_substr($rawJabatan, 0, 120) : 'Operator';
            $posKey = $department->id.'|'.strtolower($positionName);
            $position = $positionsCache->get($posKey);
            if (! $position) {
                $posCode = strtoupper(mb_substr('POS-'.$deptCode.'-'.Str::slug($positionName), 0, 32));
                if (Position::query()->where('code', $posCode)->exists()) {
                    $posCode = mb_substr($posCode, 0, 27).'-'.strtoupper(Str::random(4));
                }
                $position = Position::query()->create([
                    'department_id' => $department->id,
                    'section_id' => null,
                    'code' => $posCode,
                    'name' => $positionName,
                    'level' => $this->inferPositionLevel($positionName),
                    'job_family' => $jobFamily,
                    'is_active' => true,
                ]);
                $positionsCache->put($posKey, $position);
                $positionsCreated++;
            }

            $noteParts = [];
            if ($rawDept !== '') {
                $noteParts[] = "Unit Excel: {$rawDept}";
            }
            if ($rawDuty !== '') {
                $noteParts[] = "Duty: {$rawDuty}";
            }
            if ($rawEducation !== '') {
                $noteParts[] = "Pendidikan: {$rawEducation}";
            }
            if (! $isActiveRow) {
                $noteParts[] = 'Keluar: '.($exitDate ?? '-').($rawExitReason !== '' ? " ({$rawExitReason})" : '');
            }
            if ($rawAddress !== '') {
                $noteParts[] = 'Alamat: '.mb_substr($rawAddress, 0, 200);
            }
            if ($rawRemark !== '') {
                $noteParts[] = "Catatan: {$rawRemark}";
            }

            $parsedByCode[$employeeCode] = [
                'employee_code' => $employeeCode,
                'nik' => $ktp,
                'full_name' => $fullName,
                'gender' => $gender,
                'join_date' => $joinDate,
                'department_id' => $department->id,
                'section_id' => $sectionId,
                'position_id' => $position->id,
                'employment_type' => $employmentType->value,
                'contract_start' => $joinDate,
                'contract_end' => $contractEnd,
                'work_location_id' => $defaultLocation->id,
                'employment_status' => $employmentStatus->value,
                'email' => $emailClean,
                'phone' => $phoneClean,
                'notes' => implode(' | ', $noteParts),
                '_is_active' => $isActiveRow,
                '_exit_date' => $exitDate,
                '_exit_reason' => $rawExitReason,
            ];
        }

        // Release spreadsheet memory immediately before bulk DB operations
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet, $sheet);

        $existingByCode = Employee::query()
            ->get(['id', 'employee_code', 'employment_status', 'department_id', 'section_id', 'position_id', 'work_location_id'])
            ->keyBy(static fn (Employee $e): string => strtoupper($e->employee_code));

        $toInsert = [];
        $toUpdate = [];
        $activeImported = 0;
        $exitedImported = 0;

        foreach ($parsedByCode as $code => $row) {
            if ($row['_is_active']) {
                $activeImported++;
            } else {
                $exitedImported++;
            }

            if ($existingByCode->has($code)) {
                $toUpdate[$code] = $row;
            } else {
                $toInsert[$code] = $row;
            }
        }

        $now = now()->toDateTimeString();
        $created = 0;
        $updated = 0;

        // 1. High-speed chunked inserts for new employees + initial movements + contracts
        foreach (array_chunk($toInsert, 400, true) as $chunk) {
            DB::transaction(function () use ($chunk, $actorId, $now, &$created): void {
                $empRows = [];
                foreach ($chunk as $row) {
                    $empRows[] = [
                        'employee_code' => $row['employee_code'],
                        'nik' => $row['nik'],
                        'full_name' => $row['full_name'],
                        'gender' => $row['gender'],
                        'join_date' => $row['join_date'],
                        'department_id' => $row['department_id'],
                        'section_id' => $row['section_id'],
                        'position_id' => $row['position_id'],
                        'employment_type' => $row['employment_type'],
                        'contract_start' => $row['contract_start'],
                        'contract_end' => $row['contract_end'],
                        'supervisor_id' => null,
                        'work_location_id' => $row['work_location_id'],
                        'employment_status' => $row['employment_status'],
                        'email' => $row['email'],
                        'phone' => $row['phone'],
                        'notes' => $row['notes'],
                        'created_by' => $actorId,
                        'updated_by' => $actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('employees')->insert($empRows);
                $created += count($empRows);

                $codes = array_keys($chunk);
                $insertedIds = DB::table('employees')
                    ->whereIn('employee_code', $codes)
                    ->pluck('id', 'employee_code');

                $movementRows = [];
                $contractRows = [];

                foreach ($chunk as $code => $row) {
                    $empId = (int) ($insertedIds[$code] ?? 0);
                    if ($empId === 0) {
                        continue;
                    }

                    $exitDate = $row['_exit_date'];
                    $hasExited = ! $row['_is_active'];

                    // Initial hiring movement
                    $movementRows[] = [
                        'employee_id' => $empId,
                        'movement_type' => MovementType::HIRING->value,
                        'effective_date' => $row['join_date'],
                        'end_date' => $hasExited ? ($exitDate ?? $row['contract_end'] ?? $row['join_date']) : null,
                        'from_department_id' => null,
                        'from_section_id' => null,
                        'from_position_id' => null,
                        'from_work_location_id' => null,
                        'from_employment_status' => null,
                        'from_employment_type' => null,
                        'from_supervisor_id' => null,
                        'to_department_id' => $row['department_id'],
                        'to_section_id' => $row['section_id'],
                        'to_position_id' => $row['position_id'],
                        'to_work_location_id' => $row['work_location_id'],
                        'to_employment_status' => EmploymentStatus::ACTIVE->value,
                        'to_employment_type' => $row['employment_type'],
                        'to_supervisor_id' => null,
                        'decree_number' => 'ML-HIRE-'.$code,
                        'reason' => 'Impor Masterlist HRD PT YoungHyun Star',
                        'approved_by' => $actorId,
                        'created_by' => $actorId,
                        'created_at' => $now,
                    ];

                    // Exit movement for historical exited employees
                    if ($hasExited) {
                        $movementRows[] = [
                            'employee_id' => $empId,
                            'movement_type' => MovementType::STATUS_CHANGE->value,
                            'effective_date' => $exitDate ?? $row['contract_end'] ?? $row['join_date'],
                            'end_date' => $exitDate ?? $row['contract_end'] ?? $row['join_date'],
                            'from_department_id' => $row['department_id'],
                            'from_section_id' => $row['section_id'],
                            'from_position_id' => $row['position_id'],
                            'from_work_location_id' => $row['work_location_id'],
                            'from_employment_status' => EmploymentStatus::ACTIVE->value,
                            'from_employment_type' => $row['employment_type'],
                            'from_supervisor_id' => null,
                            'to_department_id' => $row['department_id'],
                            'to_section_id' => $row['section_id'],
                            'to_position_id' => $row['position_id'],
                            'to_work_location_id' => $row['work_location_id'],
                            'to_employment_status' => $row['employment_status'],
                            'to_employment_type' => $row['employment_type'],
                            'to_supervisor_id' => null,
                            'decree_number' => 'ML-EXIT-'.$code,
                            'reason' => $row['_exit_reason'] !== '' ? $row['_exit_reason'] : 'Status Keluar pada Masterlist HRD',
                            'approved_by' => $actorId,
                            'created_by' => $actorId,
                            'created_at' => $now,
                        ];
                    }

                    // Contract record
                    $isPkwtt = $row['employment_type'] === EmploymentType::PKWTT->value;
                    $contractRows[] = [
                        'employee_id' => $empId,
                        'contract_number' => 'CTR-ML-'.$code,
                        'contract_type' => $isPkwtt ? ContractType::PKWTT->value : ContractType::PKWT_1->value,
                        'start_date' => $row['contract_start'],
                        'end_date' => $isPkwtt ? null : $row['contract_end'],
                        'status' => $hasExited
                            ? ($row['employment_status'] === EmploymentStatus::TERMINATED->value ? ContractStatus::TERMINATED->value : ContractStatus::COMPLETED->value)
                            : ContractStatus::ACTIVE->value,
                        'document_path' => null,
                        'notes' => 'Disinkronkan dari Masterlist HRD',
                        'created_by' => $actorId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if (! empty($movementRows)) {
                    DB::table('employee_movements')->insert($movementRows);
                }
                if (! empty($contractRows)) {
                    DB::table('employee_contracts')->insert($contractRows);
                }
            });
        }

        // 2. Idempotent chunked updates for existing employees
        foreach (array_chunk($toUpdate, 300, true) as $chunk) {
            DB::transaction(function () use ($chunk, $existingByCode, $actorId, $now, &$updated): void {
                foreach ($chunk as $code => $row) {
                    /** @var Employee $existing */
                    $existing = $existingByCode->get($code);

                    DB::table('employees')
                        ->where('id', $existing->id)
                        ->update([
                            'nik' => $row['nik'],
                            'full_name' => $row['full_name'],
                            'gender' => $row['gender'],
                            'join_date' => $row['join_date'],
                            'department_id' => $row['department_id'],
                            'section_id' => $row['section_id'],
                            'position_id' => $row['position_id'],
                            'employment_type' => $row['employment_type'],
                            'contract_end' => $row['contract_end'],
                            'employment_status' => $row['employment_status'],
                            'email' => $row['email'],
                            'phone' => $row['phone'],
                            'notes' => $row['notes'],
                            'updated_by' => $actorId,
                            'updated_at' => $now,
                        ]);

                    $updated++;
                }
            });
        }

        $result = [
            'total_read' => $totalRead,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'active_imported' => $activeImported,
            'exited_imported' => $exitedImported,
            'sections_created' => $departmentsCreated,
            'positions_created' => $positionsCreated,
            'errors' => $errors,
        ];

        $this->auditLogService->record(
            action: 'masterlist_excel_imported',
            auditable: Employee::class,
            newValues: array_merge($result, ['filename' => $filename, 'include_exited' => $includeExited]),
            reason: "Impor Masterlist Excel HRD ({$filename}): {$created} baru, {$updated} diperbarui ({$activeImported} aktif, {$exitedImported} historis keluar)",
            userId: $actorId,
        );

        return $result;
    }

    /**
     * @param  array<string, string>  $rowVals
     * @return array<string, string>
     */
    private function buildColumnMap(array $rowVals): array
    {
        $map = [];
        foreach ($rowVals as $col => $label) {
            if ($label === 'nik' && ! isset($map['nik'])) {
                $map['nik'] = $col;
            } elseif ($label === 'nama' && ! isset($map['nama'])) {
                $map['nama'] = $col;
            } elseif ($label === 'dept' && ! isset($map['dept'])) {
                $map['dept'] = $col;
            } elseif ($label === 'jabatan' && ! isset($map['jabatan'])) {
                $map['jabatan'] = $col;
            } elseif ($label === 'status' && ! isset($map['status'])) {
                // First "Status" column (F) is Kerja/Keluar; second (K) is marital K/TK
                $map['status'] = $col;
            } elseif (str_contains($label, 'duty') && ! isset($map['duty_kind'])) {
                $map['duty_kind'] = $col;
            } elseif (str_contains($label, 'tgl masuk') && ! isset($map['tgl_masuk'])) {
                $map['tgl_masuk'] = $col;
            } elseif ($label === 'jk' && ! isset($map['jk'])) {
                $map['jk'] = $col;
            } elseif (str_contains($label, 'tgl keluar') && ! isset($map['tgl_keluar'])) {
                $map['tgl_keluar'] = $col;
            } elseif (str_contains($label, 'alasan keluar') && ! isset($map['alasan_keluar'])) {
                $map['alasan_keluar'] = $col;
            } elseif (str_contains($label, 'habis kontrak') && ! isset($map['habis_kontrak'])) {
                $map['habis_kontrak'] = $col;
            } elseif (str_contains($label, 'pendidikan') && ! isset($map['pendidikan'])) {
                $map['pendidikan'] = $col;
            } elseif (str_contains($label, 'ktp') && ! isset($map['no_ktp'])) {
                $map['no_ktp'] = $col;
            } elseif (str_contains($label, 'kontak') && ! isset($map['no_kontak'])) {
                $map['no_kontak'] = $col;
            } elseif (str_contains($label, 'email') && ! isset($map['email'])) {
                $map['email'] = $col;
            } elseif ($label === 'alamat' && ! isset($map['alamat'])) {
                $map['alamat'] = $col;
            } elseif (str_contains($label, 'remark') && ! isset($map['remark'])) {
                $map['remark'] = $col;
            }
        }

        return $map;
    }

    private function parseExcelDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_numeric($value) && (float) $value > 20000 && (float) $value < 75000) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        $str = trim((string) $value);
        if ($str === '' || $str === '-' || str_starts_with($str, '#')) {
            return null;
        }

        try {
            $parsed = Carbon::parse($str);
            if ($parsed->year < 1970 || $parsed->year > 2050) {
                return null;
            }

            return $parsed->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function cleanNumericString(mixed $val): string
    {
        if ($val === null || $val === '') {
            return '';
        }
        if (is_float($val)) {
            return sprintf('%.0f', $val);
        }
        $str = ltrim(trim((string) $val), "'");
        if (preg_match('/^[0-9]+(\.[0-9]+)?E\+[0-9]+$/i', $str)) {
            return sprintf('%.0f', (float) $str);
        }

        return preg_replace('/[^0-9A-Za-z-]/', '', $str) ?: '';
    }

    private function cleanPhoneString(mixed $val): ?string
    {
        $clean = $this->cleanNumericString($val);
        if ($clean === '') {
            return null;
        }
        if (str_starts_with($clean, '8') && strlen($clean) >= 9 && strlen($clean) <= 13) {
            $clean = '0'.$clean;
        }

        return mb_substr($clean, 0, 30);
    }

    private function mapEmploymentType(string $dutyKind): EmploymentType
    {
        $lower = strtolower(trim($dutyKind));
        if (str_contains($lower, 'all-in') || str_contains($lower, 'all in') || str_contains($lower, 'tetap') || str_contains($lower, 'pkwtt')) {
            return EmploymentType::PKWTT;
        }
        if (str_contains($lower, 'percobaan') || str_contains($lower, 'probation')) {
            return EmploymentType::PROBATION;
        }
        if (str_contains($lower, 'harian') || str_contains($lower, 'daily')) {
            return EmploymentType::DAILY;
        }

        return EmploymentType::PKWT;
    }

    private function mapEmploymentStatus(string $status, string $exitReason): EmploymentStatus
    {
        $st = strtolower(trim($status));
        if ($st === '' || $st === 'kerja' || $st === 'aktif' || $st === 'active') {
            return EmploymentStatus::ACTIVE;
        }

        $reason = strtolower(trim($exitReason));
        if (str_contains($reason, 'pensiun')) {
            return EmploymentStatus::RETIRED;
        }
        if (str_contains($reason, 'putus') || str_contains($reason, 'tanpa keterangan') || str_contains($reason, 'phk')) {
            return EmploymentStatus::TERMINATED;
        }

        return EmploymentStatus::RESIGNED;
    }

    /**
     * Normalize raw Excel Dept & Jabatan directly into [department_code, department_name, job_family].
     * Every distinct factory unit (Security, Driver, Cleaning Service, Cutting, Packing, Sewing L01..L24, etc.)
     * is its own real Department — no Divisi/Section middle layer!
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function normalizeDepartment(string $rawDept, string $rawJabatan): array
    {
        $dept = trim($rawDept);
        $lower = strtolower($dept);
        $jobLower = strtolower(trim($rawJabatan));

        // Dedicated non-admin factory departments
        if (str_contains($lower, 'security') || str_contains($jobLower, 'security')) {
            return ['SEC', 'Security', 'security'];
        }
        if (str_contains($lower, 'driver') || $jobLower === 'driver') {
            return ['DRV', 'Driver', 'general_affairs'];
        }
        if ($lower === 'c service' || str_contains($lower, 'clean') || str_contains($lower, 'kebersihan')) {
            return ['CS', 'Cleaning Service', 'general_affairs'];
        }
        if (str_contains($lower, 'hrd') || str_contains($jobLower, 'personalia') || str_contains($jobLower, 'hrd')) {
            return ['HRD', 'HRD & Personalia', 'hrd_staff'];
        }

        // Sewing lines directly as Departments (Sewing L01..L24, Sewing A03, Support Sewing)
        if (preg_match('/sewing[.\s]*([la])?0?(\d+)/i', $dept, $m)) {
            $prefix = strtoupper($m[1] ?: 'L');
            $num = str_pad($m[2], 2, '0', STR_PAD_LEFT);

            return ["SEW-{$prefix}{$num}", "Sewing {$prefix}{$num}", 'production_sewing'];
        }
        if (str_contains($lower, 'sewing')) {
            return ['SEW-SUP', 'Support Sewing', 'production_sewing'];
        }
        if (str_contains($lower, 'cutting')) {
            return ['CUT', 'Cutting', 'production_cutting'];
        }
        if (str_contains($lower, 'packing')) {
            return ['PCK', 'Packing', 'production_packing'];
        }
        if (str_contains($lower, 'ironing')) {
            return ['IRN', 'Ironing', 'production_finishing'];
        }
        if (str_contains($lower, 'after washing')) {
            return ['AWSH', 'After Washing', 'production_finishing'];
        }
        if (str_contains($lower, 'washing')) {
            return ['WSH', 'Washing', 'production_finishing'];
        }
        if (str_contains($lower, 'finishing')) {
            return ['FIN', 'Finishing', 'production_finishing'];
        }
        if (str_contains($lower, 'embroid')) {
            return ['EMB', 'Embroidery', 'production_embroidery'];
        }
        if (str_contains($lower, 'print')) {
            return ['PRT', 'Printing', 'production_printing'];
        }
        if ($lower === 'qco') {
            return ['QCO', 'QCO', 'qc_inspector'];
        }
        if ($lower === 'qc' || str_contains($lower, 'quality')) {
            return ['QC', 'Quality Control', 'qc_inspector'];
        }
        if (str_contains($lower, 'mekanik') || str_contains($lower, 'mechanic')) {
            return ['MEK', 'Mekanik', 'maintenance_tech'];
        }
        if (str_contains($lower, 'maint')) {
            return ['MTC', 'Maintenance', 'maintenance_tech'];
        }
        if (str_contains($lower, 'industrial') || $lower === 'ie' || $lower === 'te') {
            return ['IE', 'Industrial Engineering', 'ie_staff'];
        }
        if (str_contains($lower, 'gudang') || str_contains($lower, 'warehouse')) {
            return ['WH', 'Gudang / Warehouse', 'warehouse_staff'];
        }
        if (str_contains($lower, 'sample')) {
            return ['SMP', 'Sample Room', 'sample_maker'];
        }
        if (str_contains($lower, 'ppic')) {
            return ['PPIC', 'PPIC', 'ppic_staff'];
        }
        if (str_contains($lower, 'hse') || str_contains($lower, 'k3')) {
            return ['HSE', 'HSE / K3', 'hse_officer'];
        }
        if (str_contains($lower, 'prod office')) {
            return ['POFF', 'Production Office', 'admin_staff'];
        }
        if (str_contains($lower, 'adm output')) {
            return ['AOI', 'Adm Output / Input', 'admin_staff'];
        }
        if ($lower === 'office' || $lower === '') {
            return ['OFF', 'Office', 'admin_staff'];
        }

        // Any other custom Excel department becomes its own Department directly!
        $cleanName = Str::title(preg_replace('/\s+/', ' ', $dept) ?: $dept);
        $cleanCode = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', $cleanName) ?: 'DEPT', 0, 12));

        return [$cleanCode, mb_substr($cleanName, 0, 100), 'general'];
    }

    private function inferPositionLevel(string $positionName): int
    {
        $lower = strtolower($positionName);
        if (str_contains($lower, 'dir') || str_contains($lower, 'gm') || str_contains($lower, 'mgr') || str_contains($lower, 'manager')) {
            return 4;
        }
        if (str_contains($lower, 'spv') || str_contains($lower, 'chief') || str_contains($lower, 'koord')) {
            return 3;
        }
        if (str_contains($lower, 'adm') || str_contains($lower, 'staff') || str_contains($lower, 'account') || str_contains($lower, 'hrd') || str_contains($lower, 'leader') || str_contains($lower, 'qc') || str_contains($lower, 'maint') || str_contains($lower, 'mekanik')) {
            return 2;
        }

        return 1;
    }
}
