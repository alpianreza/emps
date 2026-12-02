<?php

namespace App\Modules\Qc\Models;

use App\Modules\Qc\Enums\RootCauseGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DefectRootCause extends Model
{
    protected $fillable = [
        'code',
        'name',
        'cause_group',
        'affects_operator_score',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'cause_group' => RootCauseGroup::class,
            'affects_operator_score' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function defectRecords(): HasMany
    {
        return $this->hasMany(DefectRecord::class, 'root_cause_id');
    }
}
