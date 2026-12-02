<?php

namespace App\Modules\Ie\Models;

use App\Models\User;
use App\Modules\Production\Models\ProductionOperation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmvStandard extends Model
{
    protected $fillable = [
        'operation_id',
        'style_code',
        'smv_minutes',
        'effective_date',
        'version',
        'is_current',
        'approved_by',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'smv_minutes' => 'decimal:4',
            'effective_date' => 'date',
            'version' => 'integer',
            'is_current' => 'boolean',
        ];
    }

    public function operation(): BelongsTo
    {
        return $this->belongsTo(ProductionOperation::class, 'operation_id');
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
