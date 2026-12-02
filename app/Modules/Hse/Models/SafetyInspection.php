<?php

namespace App\Modules\Hse\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\InspectionStatus;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SafetyInspection extends Model
{
    protected $fillable = [
        'inspector_id',
        'inspection_date',
        'work_location_id',
        'department_id',
        'section_id',
        'employee_id',
        'attribution_scope',
        'ppe_compliant',
        'safety_sop_compliant',
        'hazard_reported_count',
        'checklist_results',
        'compliance_score',
        'evidence_path',
        'evidence_original_name',
        'findings',
        'corrective_action',
        'status',
        'is_locked',
    ];

    protected function casts(): array
    {
        return [
            'inspection_date' => 'date',
            'attribution_scope' => AttributionScope::class,
            'ppe_compliant' => 'boolean',
            'safety_sop_compliant' => 'boolean',
            'hazard_reported_count' => 'integer',
            'checklist_results' => 'array',
            'compliance_score' => 'decimal:2',
            'status' => InspectionStatus::class,
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Catatan inspeksi HSE (safety_inspections) bersifat immutable dan tidak dapat dihapus.');
        });
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
