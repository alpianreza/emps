<?php

namespace App\Modules\Hse\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\InspectionStatus;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Scoring\Services\PeriodLockGuard;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HseService
{
    public const STANDARD_CHECKLIST = [
        'ppe_worn' => 'Penggunaan APD wajib sesuai stasiun kerja (masker, alas kaki, pelindung)',
        'machine_guard' => 'Pelindung jarum / sabuk / mesin terpasang dan berfungsi',
        'safety_sop' => 'Prosedur keselamatan kerja (Safety SOP) dipatuhi',
        'cable_electrical' => 'Kabel listrik, pedal, & saklar aman tanpa kerusakan',
        'ergonomic_posture' => 'Posisi kerja & pencahayaan ergonomis aman',
        'emergency_access' => 'Akses jalur evakuasi & APAR tidak terhalang',
    ];

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ?PeriodLockGuard $periodLockGuard = null,
    ) {}

    /**
     * Build a complete, explicit 6-item boolean HSE checklist.
     *
     * @return array<string, bool>
     */
    public static function defaultChecklist(bool $ppe = true, bool $sop = true, bool $other = true): array
    {
        return [
            'ppe_worn' => $ppe,
            'machine_guard' => $other,
            'safety_sop' => $sop,
            'cable_electrical' => $other,
            'ergonomic_posture' => $other,
            'emergency_access' => $other,
        ];
    }

    /**
     * Validate that an HSE checklist payload contains all 6 standard keys as strict booleans.
     *
     * @return list<string>
     */
    public static function validateChecklistCompleteness(mixed $checklist): array
    {
        if (! is_array($checklist) || $checklist === []) {
            return ['Seluruh 6 item checklist HSE wajib diisi secara eksplisit (tidak boleh kosong).'];
        }

        $errors = [];
        $expectedKeys = array_keys(self::STANDARD_CHECKLIST);

        foreach (array_keys($checklist) as $givenKey) {
            if (! in_array((string) $givenKey, $expectedKeys, true)) {
                $errors[] = "Item checklist HSE tidak dikenal: '{$givenKey}'.";
            }
        }

        foreach ($expectedKeys as $key) {
            if (! array_key_exists($key, $checklist)) {
                $errors[] = "Item checklist HSE '{$key}' belum dinilai.";
            } elseif (! is_bool($checklist[$key])) {
                $errors[] = "Item checklist HSE '{$key}' harus bernilai boolean (true/false), bukan null/kosong.";
            }
        }

        return $errors;
    }

    /**
     * Record an HSE Safety Inspection with strict 6-item checklist validation
     * and Individual vs Area-Only attribution guard.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, bool>  $checklist
     */
    public function recordInspection(
        array $data,
        array $checklist = [],
        ?UploadedFile $evidenceFile = null,
        ?int $actorId = null,
    ): SafetyInspection {
        $actorId ??= Auth::id();
        $date = Carbon::parse($data['inspection_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'inspection_date');

        $scope = $data['attribution_scope'] instanceof AttributionScope
            ? $data['attribution_scope']
            : AttributionScope::from((string) ($data['attribution_scope'] ?? AttributionScope::AREA_ONLY->value));

        $employee = null;
        if ($scope === AttributionScope::INDIVIDUAL) {
            if (empty($data['employee_id'])) {
                throw ValidationException::withMessages([
                    'employee_id' => 'Karyawan wajib dipilih untuk inspeksi dengan atribusi individu.',
                ]);
            }
            $employee = Employee::query()->find((int) $data['employee_id']);
            if (! $employee) {
                throw ValidationException::withMessages([
                    'employee_id' => 'Karyawan tidak ditemukan.',
                ]);
            }
            if (! empty($data['department_id']) && (int) $data['department_id'] !== (int) $employee->department_id) {
                throw ValidationException::withMessages([
                    'department_id' => 'Departemen inspeksi tidak sesuai dengan departemen karyawan.',
                ]);
            }
            if (! empty($data['section_id']) && $employee->section_id !== null && (int) $data['section_id'] !== (int) $employee->section_id) {
                throw ValidationException::withMessages([
                    'section_id' => 'Section inspeksi tidak sesuai dengan section karyawan.',
                ]);
            }
            if (SafetyInspection::query()
                ->where('employee_id', $employee->id)
                ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
                ->whereDate('inspection_date', $date)
                ->exists()) {
                throw ValidationException::withMessages([
                    'inspection_date' => 'Inspeksi HSE individu untuk karyawan ini pada tanggal yang sama sudah tercatat (duplikasi ditolak).',
                ]);
            }
        } elseif (! empty($data['employee_id'])) {
            throw ValidationException::withMessages([
                'employee_id' => 'Audit HSE dengan atribusi area_only tidak boleh mengikat employee_id individu.',
            ]);
        }

        $hazardCount = (int) ($data['hazard_reported_count'] ?? 0);
        if ($hazardCount < 0) {
            throw ValidationException::withMessages([
                'hazard_reported_count' => 'Jumlah laporan bahaya tidak boleh bernilai negatif.',
            ]);
        }

        // Strict P3 validation: all 6 checklist items MUST be explicitly provided as booleans (never default to true!)
        $checklistErrors = self::validateChecklistCompleteness($checklist);
        if ($checklistErrors !== []) {
            throw ValidationException::withMessages([
                'checklist' => $checklistErrors,
            ]);
        }

        // Enforce consistency between explicit boolean fields and checklist_results
        if (array_key_exists('ppe_compliant', $data) && (bool) $data['ppe_compliant'] !== $checklist['ppe_worn']) {
            throw ValidationException::withMessages([
                'ppe_compliant' => 'Nilai kepatuhan APD (ppe_compliant) tidak konsisten dengan checklist ppe_worn.',
            ]);
        }
        if (array_key_exists('safety_sop_compliant', $data) && (bool) $data['safety_sop_compliant'] !== $checklist['safety_sop']) {
            throw ValidationException::withMessages([
                'safety_sop_compliant' => 'Nilai kepatuhan Safety SOP (safety_sop_compliant) tidak konsisten dengan checklist safety_sop.',
            ]);
        }

        $ppeCompliant = $checklist['ppe_worn'] === true;
        $sopCompliant = $checklist['safety_sop'] === true;

        $normalizedChecklist = [];
        $passed = 0;
        foreach (array_keys(self::STANDARD_CHECKLIST) as $key) {
            $val = $checklist[$key] === true;
            $normalizedChecklist[$key] = $val;
            if ($val) {
                $passed++;
            }
        }

        $totalItems = count(self::STANDARD_CHECKLIST);
        $complianceScore = bcadd(bcdiv(bcmul((string) $passed, '100', 6), (string) $totalItems, 6), '0.005', 2);

        $status = isset($data['status'])
            ? ($data['status'] instanceof InspectionStatus ? $data['status'] : InspectionStatus::from((string) $data['status']))
            : (! empty($data['findings']) ? InspectionStatus::OPEN : InspectionStatus::CLOSED);

        return DB::transaction(function () use ($data, $date, $scope, $employee, $ppeCompliant, $sopCompliant, $hazardCount, $normalizedChecklist, $complianceScore, $status, $evidenceFile, $actorId): SafetyInspection {

            $evidencePath = null;
            $evidenceOriginal = null;
            if ($evidenceFile) {
                $folder = $employee ? "hse-evidence/{$employee->employee_code}" : 'hse-evidence/area';
                $evidencePath = $evidenceFile->store($folder, 'local');
                $evidenceOriginal = $evidenceFile->getClientOriginalName();
            }

            $inspection = SafetyInspection::query()->create([
                'inspector_id' => $actorId,
                'inspection_date' => $date,
                'work_location_id' => (int) ($data['work_location_id'] ?? $employee?->work_location_id),
                'department_id' => (int) ($data['department_id'] ?? $employee?->department_id),
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : $employee?->section_id,
                'employee_id' => $scope === AttributionScope::INDIVIDUAL ? $employee?->id : null,
                'attribution_scope' => $scope,
                'ppe_compliant' => $ppeCompliant,
                'safety_sop_compliant' => $sopCompliant,
                'hazard_reported_count' => $hazardCount,
                'checklist_results' => $normalizedChecklist,
                'compliance_score' => $complianceScore,
                'evidence_path' => $evidencePath,
                'evidence_original_name' => $evidenceOriginal,
                'findings' => $data['findings'] ?? null,
                'corrective_action' => $data['corrective_action'] ?? null,
                'status' => $status,
                'is_locked' => false,
            ]);

            $this->auditLogService->record(
                action: 'hse_inspection_recorded',
                auditable: $inspection,
                newValues: [
                    'attribution_scope' => $scope->value,
                    'employee_id' => $inspection->employee_id,
                    'inspection_date' => $date,
                    'ppe_compliant' => $ppeCompliant,
                    'safety_sop_compliant' => $sopCompliant,
                    'compliance_score' => $complianceScore,
                ],
                reason: $data['findings'] ?? 'Pencatatan inspeksi keselamatan kerja (HSE)',
                userId: $actorId,
            );

            return $inspection->load(['employee', 'department', 'section', 'workLocation', 'inspector']);
        });
    }

    /**
     * Record a safety violation attributable to an individual employee.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordViolation(
        Employee $employee,
        array $data,
        ?UploadedFile $evidenceFile = null,
        bool $autoVerify = true,
        ?int $actorId = null,
    ): SafetyViolation {
        $actorId ??= Auth::id();
        $date = Carbon::parse($data['violation_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'violation_date');

        $type = $data['violation_type'] instanceof ViolationType
            ? $data['violation_type']
            : ViolationType::from((string) $data['violation_type']);

        $severity = $data['severity'] instanceof ViolationSeverity
            ? $data['severity']
            : ViolationSeverity::from((string) $data['severity']);

        $penalty = isset($data['penalty_points'])
            ? number_format((float) $data['penalty_points'], 2, '.', '')
            : $severity->defaultPenalty();

        if (bccomp($penalty, '0.00', 2) < 0 || bccomp($penalty, '100.00', 2) > 0) {
            throw ValidationException::withMessages([
                'penalty_points' => 'Poin penalti pelanggaran K3 harus berada di antara 0 hingga 100.',
            ]);
        }

        return DB::transaction(function () use ($employee, $date, $data, $type, $severity, $penalty, $evidenceFile, $autoVerify, $actorId): SafetyViolation {

            $evidencePath = null;
            $evidenceOriginal = null;
            if ($evidenceFile) {
                $evidencePath = $evidenceFile->store("hse-violations/{$employee->employee_code}", 'local');
                $evidenceOriginal = $evidenceFile->getClientOriginalName();
            }

            $status = $autoVerify ? ViolationStatus::VERIFIED : ViolationStatus::REPORTED;

            $violation = SafetyViolation::query()->create([
                'employee_id' => $employee->id,
                'violation_date' => $date,
                'violation_type' => $type,
                'severity' => $severity,
                'penalty_points' => $penalty,
                'description' => trim((string) $data['description']),
                'corrective_action' => $data['corrective_action'] ?? null,
                'evidence_path' => $evidencePath,
                'evidence_original_name' => $evidenceOriginal,
                'reported_by' => $actorId,
                'verified_by' => $autoVerify ? $actorId : null,
                'verified_at' => $autoVerify ? now() : null,
                'status' => $status,
                'verification_notes' => $autoVerify ? ($data['verification_notes'] ?? 'Diverifikasi langsung oleh Petugas HSE.') : null,
                'is_locked' => false,
            ]);

            $this->auditLogService->record(
                action: 'hse_violation_recorded',
                auditable: $violation,
                newValues: [
                    'employee_id' => $employee->id,
                    'violation_date' => $date,
                    'violation_type' => $type->value,
                    'severity' => $severity->value,
                    'penalty_points' => $penalty,
                    'status' => $status->value,
                ],
                reason: $violation->description,
                userId: $actorId,
            );

            return $violation->load(['employee', 'reportedByUser', 'verifiedByUser']);
        });
    }

    /**
     * Verify or dismiss a safety violation with full audit trail.
     */
    public function reviewViolation(
        SafetyViolation $violation,
        ViolationStatus $newStatus,
        string $notes,
        ?int $actorId = null,
    ): SafetyViolation {
        $actorId ??= Auth::id();

        if ($violation->is_locked) {
            throw ValidationException::withMessages([
                'status' => 'Pelanggaran K3 pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.',
            ]);
        }
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($violation->violation_date, 'status');

        if ($newStatus === ViolationStatus::REPORTED) {
            throw ValidationException::withMessages([
                'status' => 'Status keputusan harus Terverifikasi atau Dibatalkan.',
            ]);
        }

        return DB::transaction(function () use ($violation, $newStatus, $notes, $actorId): SafetyViolation {
            $oldStatus = $violation->status->value;

            $violation->update([
                'status' => $newStatus,
                'verified_by' => $actorId,
                'verified_at' => now(),
                'verification_notes' => trim($notes),
            ]);

            $this->auditLogService->record(
                action: $newStatus === ViolationStatus::VERIFIED ? 'hse_violation_verified' : 'hse_violation_dismissed',
                auditable: $violation,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => $newStatus->value, 'verification_notes' => trim($notes)],
                reason: $notes,
                userId: $actorId,
            );

            return $violation->fresh(['employee', 'verifiedByUser']);
        });
    }
}
