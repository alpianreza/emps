<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\CorrectionStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use LogicException;

class CorrectionRequest extends Model
{
    protected $fillable = [
        'request_number',
        'requested_by',
        'employee_id',
        'assessment_period_id',
        'target_table',
        'target_record_id',
        'proposed_changes',
        'reason',
        'status',
        'applied_at',
        'recalculated_snapshot_hash',
        'decision_notes',
    ];

    protected function casts(): array
    {
        return [
            'proposed_changes' => 'array',
            'status' => CorrectionStatus::class,
            'applied_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Permintaan koreksi (correction_requests) bersifat permanen untuk jejak audit dan tidak boleh dihapus.');
        });
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function approvalSteps(): MorphMany
    {
        return $this->morphMany(ApprovalWorkflow::class, 'approvable')->orderBy('step_order');
    }

    public function evidenceAttachments(): MorphMany
    {
        return $this->morphMany(EvidenceAttachment::class, 'attachable')->orderByDesc('created_at');
    }

    public function targetTableLabel(): string
    {
        return match ($this->target_table) {
            'attendance_records' => 'Absensi HRD (attendance_records)',
            'production_records' => 'Output Produksi SMV (production_records)',
            'qc_inspections' => 'Inspeksi QC (qc_inspections)',
            'safety_violations' => 'Pelanggaran K3 (safety_violations)',
            default => $this->target_table,
        };
    }
}
