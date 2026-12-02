<?php

namespace App\Modules\Hse\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Enums\ViolationType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SafetyViolation extends Model
{
    protected $fillable = [
        'employee_id',
        'violation_date',
        'violation_type',
        'severity',
        'penalty_points',
        'description',
        'corrective_action',
        'evidence_path',
        'evidence_original_name',
        'reported_by',
        'verified_by',
        'verified_at',
        'status',
        'verification_notes',
        'is_locked',
    ];

    protected function casts(): array
    {
        return [
            'violation_date' => 'date',
            'violation_type' => ViolationType::class,
            'severity' => ViolationSeverity::class,
            'penalty_points' => 'decimal:2',
            'verified_at' => 'datetime',
            'status' => ViolationStatus::class,
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $violation): void {
            if ($violation->getOriginal('is_locked') === true) {
                throw new LogicException('Catatan pelanggaran K3 pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.');
            }

            if ($violation->getOriginal('evidence_path') !== null && ($violation->isDirty('evidence_path') || $violation->isDirty('evidence_original_name'))) {
                throw new LogicException('Bukti pelanggaran K3 (evidence) bersifat immutable dan tidak dapat dihapus atau diganti.');
            }

            $immutableCols = [
                'employee_id',
                'violation_date',
                'violation_type',
                'severity',
                'penalty_points',
            ];

            foreach ($immutableCols as $col) {
                if ($violation->isDirty($col)) {
                    throw new LogicException("Kolom histori '{$col}' pada safety_violations bersifat immutable dan tidak dapat diubah.");
                }
            }
        });

        static::deleting(static function (): void {
            throw new LogicException('Catatan pelanggaran K3 (safety_violations) bersifat immutable; gunakan status Dibatalkan (dismissed) dengan jejak audit.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function reportedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
