<?php

namespace App\Modules\Governance\Services;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\ApprovalStepStatus;
use App\Modules\Governance\Enums\CorrectionStatus;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\ApprovalWorkflow;
use App\Modules\Governance\Models\CorrectionRequest;
use App\Modules\Governance\Models\EvidenceAttachment;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CorrectionRequestService
{
    /**
     * Strict whitelist of operational tables & editable fields allowed through formal correction workflow.
     * Note: assessment_results / final_score is NEVER in this whitelist!
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_TARGET_FIELDS = [
        'attendance_records' => ['status', 'late_minutes', 'early_leave_minutes', 'actual_work_minutes', 'notes'],
        'production_records' => ['actual_output', 'rework_qty', 'sop_compliance_flag', 'order_completed_on_time', 'notes'],
        'qc_inspections' => ['inspection_qty', 'passed_first_pass_qty', 'self_detected_qty', 'quality_compliance_flag', 'notes'],
        'safety_violations' => ['status', 'verification_notes'],
    ];

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly AutomatedScoringEngine $scoringEngine,
    ) {}

    /**
     * Submit a formal Correction Request with mandatory SHA-256 evidence attachment and 2-level approval workflow.
     *
     * @param  array{
     *   employee_id: int,
     *   assessment_period_id: ?int,
     *   target_table: string,
     *   target_record_id: int,
     *   proposed_changes: array<string, mixed>,
     *   reason: string
     * }  $payload
     */
    public function submit(array $payload, UploadedFile $evidenceFile): CorrectionRequest
    {
        $table = $payload['target_table'];
        if (! array_key_exists($table, self::ALLOWED_TARGET_FIELDS)) {
            throw ValidationException::withMessages([
                'target_table' => 'Tabel target tidak diizinkan untuk permintaan koreksi. Skor akhir tidak pernah boleh dikoreksi secara langsung.',
            ]);
        }

        $allowedFields = self::ALLOWED_TARGET_FIELDS[$table];
        $filteredChanges = array_intersect_key($payload['proposed_changes'], array_flip($allowedFields));
        if (empty($filteredChanges)) {
            throw ValidationException::withMessages([
                'proposed_changes' => 'Minimal satu perubahan kolom sumber yang valid harus diajukan.',
            ]);
        }

        $targetRecord = $this->findTargetModel($table, (int) $payload['target_record_id']);
        if (! $targetRecord || (int) $targetRecord->employee_id !== (int) $payload['employee_id']) {
            throw ValidationException::withMessages([
                'target_record_id' => 'Data transaksi sumber tidak ditemukan atau bukan milik karyawan yang dipilih.',
            ]);
        }

        return DB::transaction(function () use ($payload, $table, $filteredChanges, $evidenceFile): CorrectionRequest {
            $seq = CorrectionRequest::query()->count() + 1;
            $requestNumber = sprintf('COR-%s-%04d', now()->format('Ym'), $seq);

            $correction = CorrectionRequest::query()->create([
                'request_number' => $requestNumber,
                'requested_by' => Auth::id(),
                'employee_id' => (int) $payload['employee_id'],
                'assessment_period_id' => $payload['assessment_period_id'] ? (int) $payload['assessment_period_id'] : null,
                'target_table' => $table,
                'target_record_id' => (int) $payload['target_record_id'],
                'proposed_changes' => $filteredChanges,
                'reason' => trim($payload['reason']),
                'status' => CorrectionStatus::PENDING_L1->value,
            ]);

            // Store private evidence file + compute SHA-256 fingerprint
            $realPath = $evidenceFile->getRealPath();
            $sha256 = $realPath ? hash_file('sha256', $realPath) : hash('sha256', (string) $evidenceFile->get());
            $storedPath = $evidenceFile->store('governance/evidence/'.now()->format('Y-m'), 'local');

            EvidenceAttachment::query()->create([
                'attachable_type' => CorrectionRequest::class,
                'attachable_id' => $correction->id,
                'file_path' => $storedPath,
                'original_filename' => $evidenceFile->getClientOriginalName(),
                'mime_type' => (string) $evidenceFile->getClientMimeType(),
                'file_size' => (int) $evidenceFile->getSize(),
                'sha256_hash' => (string) $sha256,
                'uploaded_by' => Auth::id(),
                'created_at' => now(),
            ]);

            // Create 2-Level Multi-Step Approval Workflow: Step 1 HRD Manager -> Step 2 Management
            ApprovalWorkflow::query()->create([
                'approvable_type' => CorrectionRequest::class,
                'approvable_id' => $correction->id,
                'step_order' => 1,
                'required_role' => RoleName::HRD_MANAGER->value,
                'status' => ApprovalStepStatus::PENDING->value,
            ]);

            ApprovalWorkflow::query()->create([
                'approvable_type' => CorrectionRequest::class,
                'approvable_id' => $correction->id,
                'step_order' => 2,
                'required_role' => RoleName::MANAGEMENT->value,
                'status' => ApprovalStepStatus::WAITING->value,
            ]);

            $this->auditLogService->record(
                'correction.submitted',
                $correction,
                null,
                [
                    'request_number' => $correction->request_number,
                    'target_table' => $table,
                    'target_record_id' => $correction->target_record_id,
                    'proposed_changes' => $filteredChanges,
                    'evidence_sha256' => $sha256,
                ],
                $correction->reason,
                $correction->request_number
            );

            return $correction->fresh(['approvalSteps', 'evidenceAttachments', 'employee', 'period']);
        });
    }

    /**
     * Approve the active workflow step. When Step 2 (final) is approved:
     * 1. Atomically applies approved changes to the operational source record.
     * 2. Triggers AutomatedScoringEngine recalculation (creating a new SHA-256 Snapshot version).
     * 3. Records immutable AuditLog with approval_reference.
     */
    public function approveActiveStep(CorrectionRequest $correction, string $notes): CorrectionRequest
    {
        /** @var User|null $actor */
        $actor = Auth::user();
        if (! $actor || ! $actor->can('corrections.approve')) {
            throw ValidationException::withMessages([
                'approval' => 'Anda tidak memiliki izin persetujuan permintaan koreksi.',
            ]);
        }

        if (! in_array($correction->status, [CorrectionStatus::PENDING_L1, CorrectionStatus::PENDING_L2], true)) {
            throw ValidationException::withMessages([
                'approval' => 'Permintaan koreksi ini tidak berada dalam status menunggu persetujuan.',
            ]);
        }

        $activeStep = $correction->approvalSteps()
            ->where('status', ApprovalStepStatus::PENDING->value)
            ->orderBy('step_order')
            ->first();

        if (! $activeStep) {
            throw ValidationException::withMessages([
                'approval' => 'Tahap persetujuan aktif tidak ditemukan.',
            ]);
        }

        $isSuperAdmin = $actor->hasRole(RoleName::SUPER_ADMIN->value);
        if (! $isSuperAdmin && ! $actor->hasRole($activeStep->required_role)) {
            throw ValidationException::withMessages([
                'approval' => "Tahap {$activeStep->step_order} hanya dapat disetujui oleh peran {$activeStep->required_role}.",
            ]);
        }

        if (! $isSuperAdmin && (int) $correction->requested_by === (int) $actor->id) {
            throw ValidationException::withMessages([
                'approval' => 'Pengaju koreksi tidak diizinkan menyetujui pengajuannya sendiri (pemisahan wewenang).',
            ]);
        }

        return DB::transaction(function () use ($correction, $activeStep, $actor, $notes): CorrectionRequest {
            $activeStep->update([
                'approver_id' => $actor->id,
                'status' => ApprovalStepStatus::APPROVED->value,
                'notes' => trim($notes),
                'acted_at' => now(),
            ]);

            $nextStep = $correction->approvalSteps()
                ->where('step_order', '>', $activeStep->step_order)
                ->orderBy('step_order')
                ->first();

            if ($nextStep) {
                $nextStep->update(['status' => ApprovalStepStatus::PENDING->value]);
                $correction->update(['status' => CorrectionStatus::PENDING_L2->value]);

                $this->auditLogService->record(
                    'correction.step_approved',
                    $correction,
                    ['status' => CorrectionStatus::PENDING_L1->value],
                    ['status' => CorrectionStatus::PENDING_L2->value, 'step_order' => $activeStep->step_order],
                    $notes,
                    $correction->request_number
                );

                return $correction->fresh(['approvalSteps', 'evidenceAttachments']);
            }

            // Final approval (Step 2): verify period is not locked before mutating source & recalculating
            $period = $correction->assessment_period_id
                ? AssessmentPeriod::query()->find($correction->assessment_period_id)
                : null;

            if ($period && $period->status === PeriodStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'approval' => "Periode {$period->code} sedang terkunci (LOCKED). Super Admin harus membuka kunci periode terlebih dahulu sebelum menerapkan koreksi final.",
                ]);
            }

            $targetRecord = $this->findTargetModel($correction->target_table, (int) $correction->target_record_id);
            if (! $targetRecord) {
                throw ValidationException::withMessages([
                    'approval' => 'Data sumber target tidak ditemukan saat penerapan koreksi.',
                ]);
            }

            $oldValues = [];
            foreach (array_keys($correction->proposed_changes) as $col) {
                $oldValues[$col] = $targetRecord->getRawOriginal($col);
            }

            // Apply approved correction to operational source record
            $targetRecord->fill($correction->proposed_changes);
            if ($correction->target_table === 'production_records' && isset($correction->proposed_changes['actual_output'])) {
                $smv = number_format((float) $targetRecord->smv_applied, 4, '.', '');
                $targetRecord->earned_standard_minutes = bcmul((string) $targetRecord->actual_output, $smv, 4);
            }
            $targetRecord->save();

            // Automatically trigger Scoring Engine recalculation (creates new immutable SHA-256 Snapshot version)
            $newSnapshotHash = null;
            if ($period) {
                $employee = Employee::query()->findOrFail($correction->employee_id);
                $recalculatedResult = $this->scoringEngine->calculateEmployeeForPeriod($employee, $period);
                $newSnapshotHash = $recalculatedResult->latestSnapshot?->snapshot_hash;
            }

            $correction->update([
                'status' => CorrectionStatus::APPROVED_APPLIED->value,
                'applied_at' => now(),
                'recalculated_snapshot_hash' => $newSnapshotHash,
                'decision_notes' => trim($notes),
            ]);

            $this->auditLogService->record(
                'correction.approved_and_applied',
                $targetRecord,
                $oldValues,
                array_merge($correction->proposed_changes, ['recalculated_snapshot_hash' => $newSnapshotHash]),
                "Koreksi {$correction->request_number} disetujui berjenjang dan diterapkan otomatis. Catatan: {$notes}",
                $correction->request_number
            );

            return $correction->fresh(['approvalSteps', 'evidenceAttachments']);
        });
    }

    public function rejectActiveStep(CorrectionRequest $correction, string $notes): CorrectionRequest
    {
        /** @var User|null $actor */
        $actor = Auth::user();
        if (! $actor || ! $actor->can('corrections.approve')) {
            throw ValidationException::withMessages([
                'approval' => 'Anda tidak memiliki izin menolak permintaan koreksi.',
            ]);
        }

        if (! in_array($correction->status, [CorrectionStatus::PENDING_L1, CorrectionStatus::PENDING_L2], true)) {
            throw ValidationException::withMessages([
                'approval' => 'Permintaan koreksi sudah selesai diproses.',
            ]);
        }

        return DB::transaction(function () use ($correction, $actor, $notes): CorrectionRequest {
            $activeStep = $correction->approvalSteps()
                ->where('status', ApprovalStepStatus::PENDING->value)
                ->first();

            if ($activeStep) {
                $activeStep->update([
                    'approver_id' => $actor->id,
                    'status' => ApprovalStepStatus::REJECTED->value,
                    'notes' => trim($notes),
                    'acted_at' => now(),
                ]);
            }

            $oldStatus = $correction->status->value;
            $correction->update([
                'status' => CorrectionStatus::REJECTED->value,
                'decision_notes' => trim($notes),
            ]);

            $this->auditLogService->record(
                'correction.rejected',
                $correction,
                ['status' => $oldStatus],
                ['status' => CorrectionStatus::REJECTED->value],
                $notes,
                $correction->request_number
            );

            return $correction->fresh(['approvalSteps']);
        });
    }

    private function findTargetModel(string $table, int $recordId): AttendanceRecord|ProductionRecord|QcInspection|SafetyViolation|null
    {
        return match ($table) {
            'attendance_records' => AttendanceRecord::query()->find($recordId),
            'production_records' => ProductionRecord::query()->find($recordId),
            'qc_inspections' => QcInspection::query()->find($recordId),
            'safety_violations' => SafetyViolation::query()->find($recordId),
            default => null,
        };
    }
}
