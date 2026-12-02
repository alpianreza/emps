<?php

namespace App\Modules\Qc\Models;

use App\Modules\Qc\Enums\DefectSeverity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DefectCategory extends Model
{
    protected $fillable = [
        'code',
        'name',
        'severity',
        'weight_multiplier',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'severity' => DefectSeverity::class,
            'weight_multiplier' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    public function defectRecords(): HasMany
    {
        return $this->hasMany(DefectRecord::class);
    }
}
