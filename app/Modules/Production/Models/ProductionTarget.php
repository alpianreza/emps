<?php

namespace App\Modules\Production\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Organization\Models\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionTarget extends Model
{
    protected $fillable = [
        'production_order_id',
        'operation_id',
        'employee_id',
        'section_id',
        'target_date',
        'base_target_qty',
        'adjusted_target_qty',
        'smv_used',
        'working_minutes_planned',
        'version',
        'change_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'target_date' => 'date',
            'base_target_qty' => 'integer',
            'adjusted_target_qty' => 'decimal:2',
            'smv_used' => 'decimal:4',
            'working_minutes_planned' => 'integer',
            'version' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOperation::class, 'operation_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
