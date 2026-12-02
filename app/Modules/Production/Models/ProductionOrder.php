<?php

namespace App\Modules\Production\Models;

use App\Models\User;
use App\Modules\Production\Enums\ProductionOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionOrder extends Model
{
    protected $fillable = [
        'order_number',
        'buyer_name',
        'style_code',
        'style_name',
        'order_qty',
        'completed_qty',
        'difficulty_factor',
        'start_date',
        'due_date',
        'completed_date',
        'status',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'order_qty' => 'integer',
            'completed_qty' => 'integer',
            'difficulty_factor' => 'decimal:4',
            'start_date' => 'date',
            'due_date' => 'date',
            'completed_date' => 'date',
            'status' => ProductionOrderStatus::class,
        ];
    }

    public function records(): HasMany
    {
        return $this->hasMany(ProductionRecord::class);
    }

    public function targets(): HasMany
    {
        return $this->hasMany(ProductionTarget::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
