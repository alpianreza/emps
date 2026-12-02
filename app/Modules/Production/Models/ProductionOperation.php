<?php

namespace App\Modules\Production\Models;

use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Enums\OperationDifficulty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionOperation extends Model
{
    protected $fillable = [
        'department_id',
        'section_id',
        'operation_code',
        'operation_name',
        'machine_type',
        'standard_smv',
        'difficulty_level',
        'difficulty_multiplier',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'standard_smv' => 'decimal:4',
            'difficulty_level' => OperationDifficulty::class,
            'difficulty_multiplier' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function records(): HasMany
    {
        return $this->hasMany(ProductionRecord::class, 'operation_id');
    }
}
