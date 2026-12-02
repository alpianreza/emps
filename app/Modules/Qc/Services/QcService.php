<?php

namespace App\Modules\Qc\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Models\ReworkRecord;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QcService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Record a QC inspection together with optional defect records (each classified by root cause)
     * and optional rework records inside one atomic transaction.
     *
     * @param  array<string, mixed>  $inspectionData
     * @param  list<array<string, mixed>>  $defects
     */
    public function recordInspection(
        Employee $employee,
        array $inspectionData,
        array $defects = [],
        ?int $actorId = null,
    ): QcInspection {
        $actorId ??= Auth::id();

        $inspectionQty = (int) $inspectionData['inspection_qty'];
        if ($inspectionQty <= 0) {
            throw ValidationException::withMessages([
                'inspection_qty' => 'Kuantitas inspeksi harus lebih besar dari nol.',
            ]);
        }

        $totalDefectQty = 0;
        foreach ($defects as $d) {
            $qty = (int) ($d['defect_qty'] ?? 0);
            $rwk = (int) ($d['rework_qty'] ?? 0);
            if ($qty < 0 || $rwk < 0) {
                throw ValidationException::withMessages([
                    'defect_qty' => 'Kuantitas defect dan rework tidak boleh bernilai negatif.',
                ]);
            }
            $totalDefectQty += $qty;
        }
        if ($totalDefectQty === 0 && isset($inspectionData['defect_qty']) && (int) $inspectionData['defect_qty'] > 0) {
            throw ValidationException::withMessages([
                'defect_qty' => 'Setiap temuan defect wajib dilengkapi klasifikasi kategori dan root cause agar atribusi skor akurat.',
            ]);
        }

        if ($totalDefectQty > $inspectionQty) {
            throw ValidationException::withMessages([
                'defect_qty' => 'Jumlah defect tidak boleh melebihi kuantitas inspeksi.',
            ]);
        }

        $passedFirstPass = isset($inspectionData['passed_first_pass_qty'])
            ? max(0, (int) $inspectionData['passed_first_pass_qty'])
            : max(0, $inspectionQty - $totalDefectQty);

        return DB::transaction(function () use ($employee, $inspectionData, $defects, $inspectionQty, $totalDefectQty, $passedFirstPass, $actorId): QcInspection {
            $date = Carbon::parse($inspectionData['inspection_date'])->toDateString();

            $inspection = QcInspection::query()->create([
                'employee_id' => $employee->id,
                'production_order_id' => (int) $inspectionData['production_order_id'],
                'operation_id' => (int) $inspectionData['operation_id'],
                'inspection_date' => $date,
                'inspection_qty' => $inspectionQty,
                'passed_first_pass_qty' => $passedFirstPass,
                'defect_qty' => $totalDefectQty,
                'self_detected_qty' => max(0, (int) ($inspectionData['self_detected_qty'] ?? 0)),
                'quality_compliance_flag' => (bool) ($inspectionData['quality_compliance_flag'] ?? true),
                'inspector_id' => $actorId,
                'is_locked' => false,
                'notes' => $inspectionData['notes'] ?? null,
            ]);

            foreach ($defects as $def) {
                $qty = (int) ($def['defect_qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                $category = DefectCategory::query()->findOrFail((int) $def['defect_category_id']);
                $rootCause = DefectRootCause::query()->findOrFail((int) $def['root_cause_id']);
                $invStatus = isset($def['investigation_status'])
                    ? ($def['investigation_status'] instanceof InvestigationStatus
                        ? $def['investigation_status']
                        : InvestigationStatus::from((string) $def['investigation_status']))
                    : InvestigationStatus::VERIFIED;

                // STRICT SECTION 9 RULE: ONLY operator root cause (and non-dismissed) affects operator score!
                $affectsOperator = $rootCause->affects_operator_score && $invStatus !== InvestigationStatus::DISMISSED;

                $defectRecord = DefectRecord::query()->create([
                    'qc_inspection_id' => $inspection->id,
                    'employee_id' => $employee->id,
                    'defect_category_id' => $category->id,
                    'root_cause_id' => $rootCause->id,
                    'defect_qty' => $qty,
                    'is_repeated_defect' => (bool) ($def['is_repeated_defect'] ?? false),
                    'investigation_status' => $invStatus,
                    'investigation_notes' => $def['investigation_notes'] ?? null,
                    'affects_operator_score' => $affectsOperator,
                ]);

                $reworkQty = (int) ($def['rework_qty'] ?? 0);
                if ($reworkQty > 0) {
                    ReworkRecord::query()->create([
                        'qc_inspection_id' => $inspection->id,
                        'defect_record_id' => $defectRecord->id,
                        'employee_id' => $employee->id,
                        'root_cause_id' => $rootCause->id,
                        'rework_qty' => $reworkQty,
                        'completed_qty' => (int) ($def['rework_completed_qty'] ?? $reworkQty),
                        'rework_date' => $date,
                        'affects_operator_score' => $affectsOperator,
                        'notes' => "Rework dari inspeksi QC #{$inspection->id} ({$category->name})",
                        'verified_by' => $actorId,
                    ]);
                }
            }

            $this->auditLogService->record(
                action: 'qc_inspection_recorded',
                auditable: $inspection,
                newValues: [
                    'employee_id' => $employee->id,
                    'inspection_date' => $date,
                    'inspection_qty' => $inspectionQty,
                    'defect_qty' => $totalDefectQty,
                    'self_detected_qty' => $inspection->self_detected_qty,
                    'defects_logged' => count($defects),
                ],
                reason: $inspectionData['notes'] ?? 'Pencatatan hasil inspeksi QC lini produksi',
                userId: $actorId,
            );

            return $inspection->load(['defectRecords.category', 'defectRecords.rootCause', 'reworkRecords']);
        });
    }

    /**
     * Investigate and re-attribute (or dismiss) a defect record's root cause with full audit trail.
     * Automatically updates affects_operator_score and synchronizes any linked rework records
     * so operator scores recalculate transparently without manual score tampering.
     */
    public function investigateDefect(
        DefectRecord $defect,
        int $newRootCauseId,
        InvestigationStatus $newStatus,
        string $investigationNotes,
        ?int $actorId = null,
    ): DefectRecord {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($defect, $newRootCauseId, $newStatus, $investigationNotes, $actorId): DefectRecord {
            $inspection = $defect->inspection;
            if ($inspection && $inspection->is_locked) {
                throw ValidationException::withMessages([
                    'investigation_notes' => 'Inspeksi QC pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.',
                ]);
            }

            $newRootCause = DefectRootCause::query()->findOrFail($newRootCauseId);
            $newAffectsOperator = $newRootCause->affects_operator_score && $newStatus !== InvestigationStatus::DISMISSED;

            $oldSnapshot = $defect->only([
                'root_cause_id',
                'investigation_status',
                'affects_operator_score',
                'investigation_notes',
            ]);

            $defect->update([
                'root_cause_id' => $newRootCause->id,
                'investigation_status' => $newStatus,
                'investigation_notes' => trim($investigationNotes),
                'investigated_by' => $actorId,
                'investigated_at' => now(),
                'affects_operator_score' => $newAffectsOperator,
            ]);

            // Sync linked rework records specifically tied to this defect record
            ReworkRecord::query()
                ->where('defect_record_id', $defect->id)
                ->update([
                    'root_cause_id' => $newRootCause->id,
                    'affects_operator_score' => $newAffectsOperator,
                ]);

            $this->auditLogService->record(
                action: 'qc_defect_investigated',
                auditable: $defect,
                oldValues: $oldSnapshot,
                newValues: $defect->only([
                    'root_cause_id',
                    'investigation_status',
                    'affects_operator_score',
                    'investigation_notes',
                ]),
                reason: $investigationNotes,
                userId: $actorId,
            );

            return $defect->fresh(['rootCause', 'category', 'investigatedByUser']);
        });
    }
}
