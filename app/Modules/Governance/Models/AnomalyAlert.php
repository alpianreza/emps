<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\AnomalySeverity;
use App\Modules\Governance\Enums\AnomalyStatus;
use App\Modules\Governance\Enums\AnomalyType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AnomalyAlert extends Model
{
    protected $fillable = [
        'assessment_period_id',
        'employee_id',
        'anomaly_type',
        'severity',
        'fingerprint_key',
        'summary',
        'details_json',
        'status',
        'resolved_by',
        'resolved_at',
        'resolution_notes',
    ];

    protected function casts(): array
    {
        return [
            'anomaly_type' => AnomalyType::class,
            'severity' => AnomalySeverity::class,
            'details_json' => 'array',
            'status' => AnomalyStatus::class,
            'resolved_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Catatan anomali integritas data tidak boleh dihapus; gunakan status Terselesaikan atau Dinyatakan Wajar dengan alasan audit.');
        });
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
