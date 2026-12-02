<?php

namespace App\Modules\Production\Models;

use App\Models\User;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LineProductionRecord extends Model
{
    protected $table = 'line_production_records';

    protected $fillable = [
        'department_id',
        'section_id',
        'production_order_id',
        'style_code',
        'record_date',
        'target_output',
        'actual_output',
        'standard_manpower',
        'actual_manpower',
        'standard_working_minutes',
        'actual_working_minutes',
        'rework_qty',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'record_date' => 'date',
            'target_output' => 'integer',
            'actual_output' => 'integer',
            'standard_manpower' => 'integer',
            'actual_manpower' => 'integer',
            'standard_working_minutes' => 'integer',
            'actual_working_minutes' => 'integer',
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

    public function recordedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * Daily target achievement percentage (actual_output / target_output * 100).
     */
    public function achievementPercentage(): string
    {
        if ($this->target_output <= 0) {
            return '0.00';
        }

        return bcadd(
            bcdiv(bcmul((string) $this->actual_output, '100', 6), (string) $this->target_output, 6),
            '0.005',
            2
        );
    }

    /**
     * Normalized manpower productivity ratio:
     * (actual_output / (actual_manpower * actual_working_minutes))
     * divided by
     * (target_output / (standard_manpower * standard_working_minutes)) * 100
     */
    public function manpowerProductivityPercentage(): string
    {
        if (
            $this->target_output <= 0
            || $this->actual_manpower <= 0
            || $this->actual_working_minutes <= 0
            || $this->standard_manpower <= 0
            || $this->standard_working_minutes <= 0
        ) {
            return '0.00';
        }

        $num = bcmul(
            bcmul((string) $this->actual_output, (string) ($this->standard_manpower * $this->standard_working_minutes), 4),
            '100',
            6
        );
        $den = bcmul(
            (string) $this->target_output,
            (string) ($this->actual_manpower * $this->actual_working_minutes),
            4
        );

        if (bccomp($den, '0', 4) <= 0) {
            return '0.00';
        }

        return bcadd(bcdiv($num, $den, 6), '0.005', 2);
    }
}
