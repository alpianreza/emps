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
