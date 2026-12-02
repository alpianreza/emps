<?php

namespace App\Modules\Production\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class ProductionRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'production_order_id',
        'operation_id',
        'production_target_id',
        'record_date',
        'actual_output',
        'rework_qty',
        'smv_applied',
        'earned_standard_minutes',
        'adjusted_target_snapshot',
        'sop_compliance_flag',
        'order_completed_on_time',
        'is_locked',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'record_date' => 'date',
            'actual_output' => 'integer',
            'rework_qty' => 'integer',
            'smv_applied' => 'decimal:4',
            'earned_standard_minutes' => 'decimal:4',
            'adjusted_target_snapshot' => 'decimal:2',
            'sop_compliance_flag' => 'boolean',
            'order_completed_on_time' => 'boolean',
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $record): void {
            if ($record->getOriginal('is_locked') === true) {
                throw new LogicException('Catatan output produksi pada periode terkunci bersifat immutable; ajukan melalui Correction Request.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Catatan output produksi (production_records) bersifat immutable dan tidak boleh dihapus langsung.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOperation::class, 'operation_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(ProductionTarget::class, 'production_target_id');
    }

    public function recordedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
