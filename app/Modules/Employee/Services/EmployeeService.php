<?php

namespace App\Modules\Employee\Services;

use App\Modules\Employee\Enums\ContractStatus;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeContract;
use App\Modules\Employee\Models\EmployeeDocument;
use App\Modules\Employee\Models\EmployeeMovement;
use App\Modules\Governance\Services\AuditLogService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createEmployee(array $data, ?UploadedFile $photo = null, ?int $actorId = null): Employee
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($data, $photo, $actorId): Employee {
            $photoPath = null;
            if ($photo) {
                $photoPath = $photo->store('employees/photos', 'public');
            }

            $employmentType = $data['employment_type'] instanceof EmploymentType
                ? $data['employment_type']
                : EmploymentType::from((string) $data['employment_type']);

            $employmentStatus = $data['employment_status'] instanceof EmploymentStatus
                ? $data['employment_status']
                : EmploymentStatus::from((string) ($data['employment_status'] ?? EmploymentStatus::ACTIVE->value));

            $employee = Employee::query()->create([
                'employee_code' => strtoupper(trim((string) $data['employee_code'])),
                'nik' => trim((string) $data['nik']),
                'full_name' => trim((string) $data['full_name']),
                'gender' => strtoupper((string) $data['gender']),
                'join_date' => $data['join_date'],
                'department_id' => $data['department_id'],
                'section_id' => ! empty($data['section_id']) ? $data['section_id'] : null,
                'position_id' => $data['position_id'],
                'employment_type' => $employmentType,
                'contract_start' => ! empty($data['contract_start']) ? $data['contract_start'] : null,
                'contract_end' => $employmentType === EmploymentType::PKWTT ? null : (! empty($data['contract_end']) ? $data['contract_end'] : null),
                'supervisor_id' => ! empty($data['supervisor_id']) ? $data['supervisor_id'] : null,
                'work_location_id' => $data['work_location_id'],
                'employment_status' => $employmentStatus,
                'photo_path' => $photoPath,
                'email' => ! empty($data['email']) ? strtolower(trim((string) $data['email'])) : null,
                'phone' => ! empty($data['phone']) ? trim((string) $data['phone']) : null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            // Record initial immutable employment movement (Hiring)
            EmployeeMovement::query()->create([
                'employee_id' => $employee->id,
                'movement_type' => MovementType::HIRING,
                'effective_date' => $employee->join_date,
                'end_date' => null,
                'from_department_id' => null,
                'to_department_id' => $employee->department_id,
                'from_section_id' => null,
                'to_section_id' => $employee->section_id,
                'from_position_id' => null,
                'to_position_id' => $employee->position_id,
                'from_work_location_id' => null,
                'to_work_location_id' => $employee->work_location_id,
                'from_employment_status' => null,
                'to_employment_status' => $employee->employment_status,
                'from_employment_type' => null,
                'to_employment_type' => $employee->employment_type,
                'from_supervisor_id' => null,
                'to_supervisor_id' => $employee->supervisor_id,
                'decree_number' => $data['decree_number'] ?? sprintf('SK-HIRE-%s', $employee->employee_code),
                'reason' => $data['initial_reason'] ?? 'Penerimaan karyawan baru ke perusahaan.',
                'approved_by' => $actorId,
                'created_by' => $actorId,
            ]);

            // Create initial contract record when contract dates or PKWT/PKWTT apply
            if ($employee->contract_start || in_array($employmentType, [EmploymentType::PKWT, EmploymentType::PKWTT, EmploymentType::PROBATION], true)) {
                $contractType = match ($employmentType) {
                    EmploymentType::PKWTT => ContractType::PKWTT,
                    EmploymentType::PROBATION => ContractType::PROBATION,
                    default => ContractType::PKWT_1,
                };

                EmployeeContract::query()->create([
                    'employee_id' => $employee->id,
                    'contract_number' => $data['contract_number'] ?? sprintf('CTR-%s-01', $employee->employee_code),
                    'contract_type' => $contractType,
                    'start_date' => $employee->contract_start ?? $employee->join_date,
                    'end_date' => $employmentType === EmploymentType::PKWTT ? null : $employee->contract_end,
                    'status' => ContractStatus::ACTIVE,
                    'notes' => 'Kontrak kerja awal saat penerimaan karyawan.',
                    'created_by' => $actorId,
                ]);
            }

            $this->auditLogService->record(
                action: 'employee_created',
                auditable: $employee,
                oldValues: null,
                newValues: $employee->only([
                    'employee_code', 'nik', 'full_name', 'gender', 'join_date',
                    'department_id', 'section_id', 'position_id', 'employment_type',
                    'contract_start', 'contract_end', 'supervisor_id', 'work_location_id',
                    'employment_status',
                ]),
                reason: 'Registrasi data master karyawan baru',
                userId: $actorId,
            );

            return $employee;
        });
    }

    /**
     * Update non-structural profile data only.
     * Any change to department, section, position, location, status, or supervisor
     * MUST go through recordMovement() to protect historical KPI accuracy.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateEmployeeProfile(
        Employee $employee,
        array $data,
        ?UploadedFile $photo = null,
        string $reason = 'Pembaruan profil biodata karyawan',
        ?int $actorId = null,
    ): Employee {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $photo, $reason, $actorId): Employee {
            $oldValues = $employee->only([
                'employee_code', 'nik', 'full_name', 'gender', 'join_date',
                'email', 'phone', 'notes', 'photo_path',
            ]);

            $photoPath = $employee->photo_path;
            if ($photo) {
                $newPath = $photo->store('employees/photos', 'public');
                if ($photoPath && Storage::disk('public')->exists($photoPath)) {
                    Storage::disk('public')->delete($photoPath);
                }
                $photoPath = $newPath;
            }

            $employee->fill([
                'employee_code' => strtoupper(trim((string) ($data['employee_code'] ?? $employee->employee_code))),
                'nik' => trim((string) ($data['nik'] ?? $employee->nik)),
                'full_name' => trim((string) ($data['full_name'] ?? $employee->full_name)),
                'gender' => strtoupper((string) ($data['gender'] ?? $employee->gender)),
                'join_date' => $data['join_date'] ?? $employee->join_date,
                'email' => array_key_exists('email', $data) ? ($data['email'] ? strtolower(trim((string) $data['email'])) : null) : $employee->email,
                'phone' => array_key_exists('phone', $data) ? ($data['phone'] ? trim((string) $data['phone']) : null) : $employee->phone,
                'notes' => array_key_exists('notes', $data) ? $data['notes'] : $employee->notes,
                'photo_path' => $photoPath,
                'updated_by' => $actorId,
            ]);

            $employee->save();

            $newValues = $employee->only([
                'employee_code', 'nik', 'full_name', 'gender', 'join_date',
                'email', 'phone', 'notes', 'photo_path',
            ]);

            $this->auditLogService->record(
                action: 'employee_profile_updated',
                auditable: $employee,
                oldValues: $oldValues,
                newValues: $newValues,
                reason: $reason,
                userId: $actorId,
            );

            return $employee->fresh(['department', 'section', 'position', 'workLocation', 'supervisor']);
        });
    }

    /**
     * Record an immutable employment movement (transfer, promotion, mutation, status change, etc.),
     * closing the prior movement's end_date so historical period-to-KPI lookups stay exact.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordMovement(Employee $employee, array $data, ?int $actorId = null): EmployeeMovement
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $actorId): EmployeeMovement {
            $effectiveDate = Carbon::parse($data['effective_date'])->startOfDay();

            if (! empty($data['to_supervisor_id']) && (int) $data['to_supervisor_id'] === $employee->id) {
                throw ValidationException::withMessages([
                    'to_supervisor_id' => 'Karyawan tidak dapat menjadi atasan bagi dirinya sendiri.',
                ]);
            }

            /** @var EmployeeMovement|null $currentMovement */
            $currentMovement = EmployeeMovement::query()
                ->where('employee_id', $employee->id)
                ->whereNull('end_date')
                ->orderByDesc('effective_date')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if ($currentMovement && $effectiveDate->lt($currentMovement->effective_date->startOfDay())) {
                throw ValidationException::withMessages([
                    'effective_date' => sprintf(
                        'Tanggal efektif mutasi (%s) tidak boleh lebih awal dari histori aktif terakhir (%s).',
                        $effectiveDate->format('d/m/Y'),
                        $currentMovement->effective_date->format('d/m/Y')
                    ),
                ]);
            }

            if ($currentMovement) {
                $closingDate = $effectiveDate->copy()->subDay();
                if ($closingDate->lt($currentMovement->effective_date)) {
                    $closingDate = $currentMovement->effective_date->copy();
                }

                $currentMovement->end_date = $closingDate;
                $currentMovement->save();
            }

            $movementType = $data['movement_type'] instanceof MovementType
                ? $data['movement_type']
                : MovementType::from((string) $data['movement_type']);

            $toStatus = isset($data['to_employment_status'])
                ? ($data['to_employment_status'] instanceof EmploymentStatus
                    ? $data['to_employment_status']
                    : EmploymentStatus::from((string) $data['to_employment_status']))
                : $employee->employment_status;

            $toType = isset($data['to_employment_type'])
                ? ($data['to_employment_type'] instanceof EmploymentType
                    ? $data['to_employment_type']
                    : EmploymentType::from((string) $data['to_employment_type']))
                : $employee->employment_type;

            $oldSnapshot = $employee->only([
                'department_id', 'section_id', 'position_id', 'work_location_id',
                'employment_status', 'employment_type', 'supervisor_id',
            ]);

            $movement = EmployeeMovement::query()->create([
                'employee_id' => $employee->id,
                'movement_type' => $movementType,
                'effective_date' => $effectiveDate->toDateString(),
                'end_date' => null,
                'from_department_id' => $employee->department_id,
                'to_department_id' => $data['to_department_id'] ?? $employee->department_id,
                'from_section_id' => $employee->section_id,
                'to_section_id' => array_key_exists('to_section_id', $data) ? ($data['to_section_id'] ?: null) : $employee->section_id,
                'from_position_id' => $employee->position_id,
                'to_position_id' => $data['to_position_id'] ?? $employee->position_id,
                'from_work_location_id' => $employee->work_location_id,
                'to_work_location_id' => $data['to_work_location_id'] ?? $employee->work_location_id,
                'from_employment_status' => $employee->employment_status,
                'to_employment_status' => $toStatus,
                'from_employment_type' => $employee->employment_type,
                'to_employment_type' => $toType,
                'from_supervisor_id' => $employee->supervisor_id,
                'to_supervisor_id' => array_key_exists('to_supervisor_id', $data) ? ($data['to_supervisor_id'] ?: null) : $employee->supervisor_id,
                'decree_number' => $data['decree_number'] ?? null,
                'reason' => trim((string) $data['reason']),
                'approved_by' => $data['approved_by'] ?? $actorId,
                'created_by' => $actorId,
            ]);

            $employee->fill([
                'department_id' => $movement->to_department_id,
                'section_id' => $movement->to_section_id,
                'position_id' => $movement->to_position_id,
                'work_location_id' => $movement->to_work_location_id,
                'employment_status' => $movement->to_employment_status,
                'employment_type' => $movement->to_employment_type,
                'supervisor_id' => $movement->to_supervisor_id,
                'updated_by' => $actorId,
            ]);
            $employee->save();

            $newSnapshot = $employee->only([
                'department_id', 'section_id', 'position_id', 'work_location_id',
                'employment_status', 'employment_type', 'supervisor_id',
            ]);

            $this->auditLogService->record(
                action: 'employee_movement_recorded',
                auditable: $movement,
                oldValues: $oldSnapshot,
                newValues: array_merge($newSnapshot, [
                    'movement_type' => $movementType->value,
                    'effective_date' => $effectiveDate->toDateString(),
                    'decree_number' => $movement->decree_number,
                ]),
                reason: $movement->reason,
                approvalReference: $movement->decree_number,
                userId: $actorId,
            );

            return $movement;
        });
    }

    /**
     * Add a contract record (PKWT / PKWTT) and synchronize the employee's active contract fields.
     *
     * @param  array<string, mixed>  $data
     */
    public function addContract(
        Employee $employee,
        array $data,
        ?UploadedFile $document = null,
        ?int $actorId = null,
    ): EmployeeContract {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $document, $actorId): EmployeeContract {
            $contractType = $data['contract_type'] instanceof ContractType
                ? $data['contract_type']
                : ContractType::from((string) $data['contract_type']);

            $status = isset($data['status'])
                ? ($data['status'] instanceof ContractStatus ? $data['status'] : ContractStatus::from((string) $data['status']))
                : ContractStatus::ACTIVE;

            $documentPath = null;
            if ($document) {
                $ext = $document->getClientOriginalExtension();
                $documentPath = $document->storeAs(
                    "employees/contracts/{$employee->id}",
                    Str::uuid()->toString().($ext ? ".{$ext}" : ''),
                    'local'
                );
            }

            if ($status === ContractStatus::ACTIVE) {
                $priorStatus = $contractType === ContractType::PKWTT
                    ? ContractStatus::CONVERTED_KARTAP
                    : ContractStatus::RENEWED;

                EmployeeContract::query()
                    ->where('employee_id', $employee->id)
                    ->where('status', ContractStatus::ACTIVE->value)
                    ->update(['status' => $priorStatus->value]);
            }

            $endDate = $contractType === ContractType::PKWTT ? null : (! empty($data['end_date']) ? $data['end_date'] : null);

            $contract = EmployeeContract::query()->create([
                'employee_id' => $employee->id,
                'contract_number' => strtoupper(trim((string) $data['contract_number'])),
                'contract_type' => $contractType,
                'start_date' => $data['start_date'],
                'end_date' => $endDate,
                'status' => $status,
                'document_path' => $documentPath,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actorId,
            ]);

            if ($status === ContractStatus::ACTIVE) {
                $newEmploymentType = $contractType->employmentType();
                $oldContractFields = $employee->only(['employment_type', 'contract_start', 'contract_end']);

                $employee->fill([
                    'contract_start' => $contract->start_date,
                    'contract_end' => $contract->end_date,
                    'updated_by' => $actorId,
                ]);
                $employee->save();

                if ($employee->employment_type !== $newEmploymentType) {
                    $movementType = $newEmploymentType === EmploymentType::PKWTT
                        ? MovementType::KARTAP_CONVERSION
                        : MovementType::CONTRACT_RENEWAL;

                    $this->recordMovement($employee, [
                        'movement_type' => $movementType,
                        'effective_date' => $contract->start_date->toDateString(),
                        'to_employment_type' => $newEmploymentType,
                        'to_employment_status' => EmploymentStatus::ACTIVE,
                        'decree_number' => $contract->contract_number,
                        'reason' => sprintf('Pembaruan jenis kontrak ke %s (%s).', $contractType->label(), $contract->contract_number),
                    ], $actorId);
                }

                $this->auditLogService->record(
                    action: 'employee_contract_added',
                    auditable: $contract,
                    oldValues: $oldContractFields,
                    newValues: [
                        'contract_number' => $contract->contract_number,
                        'contract_type' => $contractType->value,
                        'start_date' => $contract->start_date->toDateString(),
                        'end_date' => $contract->end_date?->toDateString(),
                        'status' => $status->value,
                    ],
                    reason: $data['notes'] ?? 'Penambahan kontrak kerja karyawan',
                    approvalReference: $contract->contract_number,
                    userId: $actorId,
                );
            } else {
                $this->auditLogService->record(
                    action: 'employee_contract_archived',
                    auditable: $contract,
                    newValues: $contract->only(['contract_number', 'contract_type', 'start_date', 'end_date', 'status']),
                    reason: $data['notes'] ?? 'Pencatatan histori kontrak karyawan',
                    userId: $actorId,
                );
            }

            return $contract;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function uploadDocument(
        Employee $employee,
        array $data,
        UploadedFile $file,
        ?int $actorId = null,
    ): EmployeeDocument {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($employee, $data, $file, $actorId): EmployeeDocument {
            $ext = $file->getClientOriginalExtension();
            $storedPath = $file->storeAs(
                "employees/documents/{$employee->id}",
                Str::uuid()->toString().($ext ? ".{$ext}" : ''),
                'local'
            );

            $document = EmployeeDocument::query()->create([
                'employee_id' => $employee->id,
                'document_type' => $data['document_type'],
                'title' => trim((string) $data['title']),
                'document_number' => ! empty($data['document_number']) ? trim((string) $data['document_number']) : null,
                'file_path' => $storedPath,
                'original_filename' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
                'file_size' => $file->getSize() ?: 0,
                'issued_date' => ! empty($data['issued_date']) ? $data['issued_date'] : null,
                'expiry_date' => ! empty($data['expiry_date']) ? $data['expiry_date'] : null,
                'uploaded_by' => $actorId,
                'notes' => $data['notes'] ?? null,
            ]);

            $this->auditLogService->record(
                action: 'employee_document_uploaded',
                auditable: $document,
                newValues: $document->only(['employee_id', 'document_type', 'title', 'document_number', 'original_filename']),
                reason: 'Unggah dokumen administrasi karyawan',
                userId: $actorId,
            );

            return $document;
        });
    }

    public function deleteDocument(EmployeeDocument $document, string $reason, ?int $actorId = null): void
    {
        $actorId ??= Auth::id();

        DB::transaction(function () use ($document, $reason, $actorId): void {
            $oldValues = $document->only(['employee_id', 'document_type', 'title', 'document_number', 'original_filename']);
            $path = $document->file_path;

            $document->delete();

            if ($path && Storage::disk('local')->exists($path)) {
                Storage::disk('local')->delete($path);
            }

            $this->auditLogService->record(
                action: 'employee_document_deleted',
                auditable: EmployeeDocument::class,
                oldValues: $oldValues,
                newValues: null,
                reason: $reason,
                userId: $actorId,
            );
        });
    }
}
