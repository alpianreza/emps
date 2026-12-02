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
        static::updating(static function (self $inspection): void {
            if ($inspection->getOriginal('is_locked') === true) {
                throw new LogicException('Catatan inspeksi HSE pada periode terkunci tidak dapat diubah langsung; gunakan Correction Request.');
            }

            if ($inspection->getOriginal('evidence_path') !== null && ($inspection->isDirty('evidence_path') || $inspection->isDirty('evidence_original_name'))) {
                throw new LogicException('Bukti inspeksi HSE (evidence) bersifat immutable dan tidak dapat dihapus atau diganti.');
            }

            $immutableCols = [
                'employee_id',
                'attribution_scope',
                'inspection_date',
                'ppe_compliant',
                'safety_sop_compliant',
                'checklist_results',
                'compliance_score',
            ];

            foreach ($immutableCols as $col) {
                if ($inspection->isDirty($col)) {
                    throw new LogicException("Kolom histori '{$col}' pada safety_inspections bersifat immutable dan tidak dapat diubah.");
                }
            }
        });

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
