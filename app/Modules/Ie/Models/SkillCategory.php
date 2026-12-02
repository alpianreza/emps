<?php

namespace App\Modules\Ie\Models;

use App\Modules\Ie\Enums\SkillType;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SkillCategory extends Model
{
    protected $fillable = [
        'department_id',
        'section_id',
        'code',
        'name',
        'skill_type',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'skill_type' => SkillType::class,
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

    public function employeeSkills(): HasMany
    {
        return $this->hasMany(EmployeeSkill::class);
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(SkillAssessment::class);
    }
}
