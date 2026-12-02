<?php

namespace App\Modules\Qc\Models;

use App\Models\User;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Models\ProductionOrder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineQcInspection extends Model
{
    protected $table = 'line_qc_inspections';

    protected $fillable = [
        'department_id',
        'section_id',
        'production_order_id',
        'style_code',
        'inspection_date',
        'stage',
        'inspection_qty',
        'defect_qty',
        'rework_qty',
        'defect_category_id',
        'inspector_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'inspection_date' => 'date',
            'inspection_qty' => 'integer',
            'defect_qty' => 'integer',
            'rework_qty' => 'integer',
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

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function defectCategory(): BelongsTo
    {
        return $this->belongsTo(DefectCategory::class, 'defect_category_id');
    }

    public function inspector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'inspector_id');
    }

    public function defectRatePercentage(): string
    {
        if ($this->inspection_qty <= 0) {
            return '0.00';
        }

        return bcadd(
            bcdiv(bcmul((string) $this->defect_qty, '100', 6), (string) $this->inspection_qty, 6),
            '0.005',
            2
        );
    }

    public function firstPassYieldPercentage(): string
    {
        if ($this->inspection_qty <= 0) {
            return '0.00';
        }

        $passed = max(0, $this->inspection_qty - $this->defect_qty);

        return bcadd(
            bcdiv(bcmul((string) $passed, '100', 6), (string) $this->inspection_qty, 6),
            '0.005',
            2
        );
    }

    public function stageLabel(): string
    {
        return match ($this->stage) {
            'inline' => 'QC Inline',
            'final_aql' => 'Final AQL',
            default => 'QC Endline',
        };
    }
}
