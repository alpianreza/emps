<?php

namespace App\Modules\Qc\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Organization\Models\Department;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Models\LineQcInspection;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Models\ReworkRecord;
use App\Modules\Scoring\Services\PeriodLockGuard;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QcService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ?PeriodLockGuard $periodLockGuard = null,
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
        $date = Carbon::parse($inspectionData['inspection_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'inspection_date');

        $inspectionQty = (int) $inspectionData['inspection_qty'];
        if ($inspectionQty <= 0) {
            throw ValidationException::withMessages([
                'inspection_qty' => 'Kuantitas inspeksi harus lebih besar dari nol.',
            ]);
        }

        // Operator self-detection is disabled: QC inspection data must come strictly from QC inspectors.
        if (isset($inspectionData['self_detected_qty']) && (int) $inspectionData['self_detected_qty'] < 0) {
            throw ValidationException::withMessages([
                'self_detected_qty' => 'Kuantitas self-detected tidak boleh bernilai negatif.',
            ]);
        }
        $selfDetectedQty = 0;

        $totalDefectQty = 0;
        $seenDefectKeys = [];
        foreach ($defects as $d) {
            $qty = (int) ($d['defect_qty'] ?? 0);
            $rwk = (int) ($d['rework_qty'] ?? 0);
            if ($qty < 0 || $rwk < 0) {
                throw ValidationException::withMessages([
                    'defect_qty' => 'Kuantitas defect dan rework tidak boleh bernilai negatif.',
                ]);
            }
            if ($rwk > $inspectionQty) {
                throw ValidationException::withMessages([
                    'rework_qty' => 'Kuantitas rework tidak boleh melebihi kuantitas inspeksi.',
                ]);
            }
            if ($qty > 0) {
                if (empty($d['defect_category_id'])) {
                    throw ValidationException::withMessages([
                        'defect_category_id' => 'Setiap rincian temuan defect wajib memilih kategori defect yang valid.',
                    ]);
                }
                $rcaKey = ! empty($d['root_cause_id']) ? (int) $d['root_cause_id'] : 0;
                $dupKey = ((int) $d['defect_category_id']).':'.$rcaKey.':'.((bool) ($d['is_repeated_defect'] ?? false) ? '1' : '0');
                if (isset($seenDefectKeys[$dupKey])) {
                    throw ValidationException::withMessages([
                        'defect_qty' => 'Duplikasi baris defect dengan kategori yang sama dalam satu inspeksi tidak diizinkan.',
                    ]);
                }
                $seenDefectKeys[$dupKey] = true;
            }
            $totalDefectQty += $qty;
        }

        // Evidence-based simplified QC: direct actual defect_qty is allowed without forcing speculative root-cause blame
        if ($totalDefectQty === 0 && isset($inspectionData['defect_qty'])) {
            $directDefect = (int) $inspectionData['defect_qty'];
            if ($directDefect < 0) {
                throw ValidationException::withMessages([
                    'defect_qty' => 'Jumlah defect tidak boleh bernilai negatif.',
                ]);
            }
            $totalDefectQty = $directDefect;
        }

        if ($totalDefectQty > $inspectionQty) {
            throw ValidationException::withMessages([
                'defect_qty' => 'Jumlah defect tidak boleh melebihi kuantitas inspeksi.',
            ]);
        }

        $passedFirstPass = isset($inspectionData['passed_first_pass_qty'])
            ? max(0, (int) $inspectionData['passed_first_pass_qty'])
            : max(0, $inspectionQty - $totalDefectQty);

        return DB::transaction(function () use ($employee, $date, $inspectionData, $defects, $inspectionQty, $selfDetectedQty, $totalDefectQty, $passedFirstPass, $actorId): QcInspection {
            $inspection = QcInspection::query()->create([
                'employee_id' => $employee->id,
                'production_order_id' => (int) $inspectionData['production_order_id'],
                'operation_id' => (int) $inspectionData['operation_id'],
                'inspection_date' => $date,
                'inspection_qty' => $inspectionQty,
                'passed_first_pass_qty' => $passedFirstPass,
                'defect_qty' => $totalDefectQty,
                'self_detected_qty' => $selfDetectedQty,
                'quality_compliance_flag' => (bool) ($inspectionData['quality_compliance_flag'] ?? true),
                'inspector_id' => $actorId,
                'is_locked' => false,
                'notes' => $inspectionData['notes'] ?? null,
            ]);

            $defaultInformationalRootCause = null;

            foreach ($defects as $def) {
                $qty = (int) ($def['defect_qty'] ?? 0);
                if ($qty <= 0) {
                    continue;
                }

                $category = DefectCategory::query()->where('is_active', true)->find((int) $def['defect_category_id']);
                if (! $category) {
                    throw ValidationException::withMessages([
                        'defect_category_id' => 'Kategori defect tidak ditemukan atau sudah tidak aktif.',
                    ]);
                }

                if (! empty($def['root_cause_id'])) {
                    $rootCause = DefectRootCause::query()->where('is_active', true)->find((int) $def['root_cause_id']);
                    if (! $rootCause) {
                        throw ValidationException::withMessages([
                            'root_cause_id' => 'Root cause defect tidak ditemukan atau sudah tidak aktif.',
                        ]);
                    }
                } else {
                    $defaultInformationalRootCause ??= DefectRootCause::query()->where('is_active', true)->orderBy('id')->first();
                    if (! $defaultInformationalRootCause) {
                        throw ValidationException::withMessages([
                            'root_cause_id' => 'Master root cause kualitas belum tersedia di database.',
                        ]);
                    }
                    $rootCause = $defaultInformationalRootCause;
                }

                $invStatus = isset($def['investigation_status'])
                    ? ($def['investigation_status'] instanceof InvestigationStatus
                        ? $def['investigation_status']
                        : InvestigationStatus::from((string) $def['investigation_status']))
                    : InvestigationStatus::VERIFIED;

                // Root cause metadata is preserved strictly for quality analysis reports (no longer filters individual score)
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
            if ($inspection) {
                if ($inspection->is_locked) {
                    throw ValidationException::withMessages([
                        'investigation_notes' => 'Inspeksi QC pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.',
                    ]);
                }
                ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($inspection->inspection_date, 'investigation_notes');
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

    /**
     * Record a daily QC Line Inspection (Mode Per-Line Non-SMV).
     * Strictly recorded by QC Inspectors — zero operator self-detection and zero individual blame attribution.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordLineQcInspection(array $data, ?int $actorId = null): LineQcInspection
    {
        $actorId ??= Auth::id();
        $date = Carbon::parse((string) $data['inspection_date'])->toDateString();
        ($this->periodLockGuard ?? new PeriodLockGuard)->assertDateNotLocked($date, 'inspection_date');

        $department = Department::query()->findOrFail((int) $data['department_id']);
        $inspectionQty = (int) $data['inspection_qty'];
        $defectQty = (int) ($data['defect_qty'] ?? 0);
        $reworkQty = (int) ($data['rework_qty'] ?? 0);
        $stage = (string) ($data['stage'] ?? 'endline');

        if ($inspectionQty <= 0) {
            throw ValidationException::withMessages([
                'inspection_qty' => 'Jumlah unit diperiksa QC harus lebih besar dari 0.',
            ]);
        }
        if ($defectQty < 0 || $reworkQty < 0) {
            throw ValidationException::withMessages([
                'defect_qty' => 'Jumlah defect dan rework tidak boleh negatif.',
            ]);
        }
        if ($defectQty > $inspectionQty) {
            throw ValidationException::withMessages([
                'defect_qty' => "Jumlah defect ({$defectQty}) tidak boleh melebihi jumlah diperiksa ({$inspectionQty}).",
            ]);
        }
        if ($reworkQty > $inspectionQty) {
            throw ValidationException::withMessages([
                'rework_qty' => "Jumlah rework ({$reworkQty}) tidak boleh melebihi jumlah diperiksa ({$inspectionQty}).",
            ]);
        }
        if (! in_array($stage, ['inline', 'endline', 'final_aql'], true)) {
            $stage = 'endline';
        }

        return DB::transaction(function () use ($department, $data, $date, $stage, $inspectionQty, $defectQty, $reworkQty, $actorId): LineQcInspection {
            $inspection = LineQcInspection::query()->create([
                'department_id' => $department->id,
                'section_id' => ! empty($data['section_id']) ? (int) $data['section_id'] : null,
                'production_order_id' => ! empty($data['production_order_id']) ? (int) $data['production_order_id'] : null,
                'style_code' => ! empty($data['style_code']) ? strtoupper(trim((string) $data['style_code'])) : null,
                'inspection_date' => $date,
                'stage' => $stage,
                'inspection_qty' => $inspectionQty,
                'defect_qty' => $defectQty,
                'rework_qty' => $reworkQty,
                'defect_category_id' => ! empty($data['defect_category_id']) ? (int) $data['defect_category_id'] : null,
                'inspector_id' => $actorId,
                'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
            ]);

            $this->auditLogService->record(
                action: 'line_qc_inspection_recorded',
                auditable: $inspection,
                newValues: $inspection->only([
                    'department_id', 'inspection_date', 'stage', 'inspection_qty',
                    'defect_qty', 'rework_qty', 'defect_category_id', 'style_code',
                ]),
                reason: ! empty($data['notes']) ? (string) $data['notes'] : "Pencatatan inspeksi QC harian line {$department->name}",
                userId: $actorId,
            );

            return $inspection->load(['department', 'order', 'defectCategory', 'inspector']);
        });
    }
}
