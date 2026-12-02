<?php

namespace App\Modules\Qc\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class QcInspection extends Model
{
    protected $fillable = [
        'employee_id',
        'production_order_id',
        'operation_id',
        'inspection_date',
        'inspection_qty',
        'passed_first_pass_qty',
        'defect_qty',
        'self_detected_qty',
        'quality_compliance_flag',
        'inspector_id',
        'is_locked',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'inspection_date' => 'date',
            'inspection_qty' => 'integer',
            'passed_first_pass_qty' => 'integer',
            'defect_qty' => 'integer',
            'self_detected_qty' => 'integer',
            'quality_compliance_flag' => 'boolean',
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (self $inspection): void {
            if ($inspection->getOriginal('is_locked') === true) {
                throw new LogicException('Catatan inspeksi QC pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.');
            }
        });

        static::deleting(static function (): never {
            throw new LogicException('Catatan inspeksi QC (qc_inspections) bersifat immutable dan tidak dapat dihapus langsung.');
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

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function defectRecords(): HasMany
    {
        return $this->hasMany(DefectRecord::class);
    }

    public function reworkRecords(): HasMany
    {
        return $this->hasMany(ReworkRecord::class);
    }
}
