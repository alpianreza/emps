<?php

namespace App\Modules\Historical\Models;

use App\Modules\Employee\Models\Employee;
use App\Modules\Historical\Enums\TrendDirection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmployeePerformanceHistory extends Model
{
    protected $table = 'employee_performance_history';

    protected $fillable = [
        'employee_id',
        'year_index',
        'assessment_year',
        'period_start',
        'period_end',
        'periods_count',
        'average_score',
        'applied_weight_pct',
        'weighted_contribution',
        'cumulative_score',
        'trend_direction',
        'positions_held_json',
        'source_breakdown_json',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'year_index' => 'integer',
            'assessment_year' => 'integer',
            'period_start' => 'date',
            'period_end' => 'date',
            'periods_count' => 'integer',
            'average_score' => 'decimal:4',
            'applied_weight_pct' => 'decimal:2',
            'weighted_contribution' => 'decimal:4',
            'cumulative_score' => 'decimal:4',
            'trend_direction' => TrendDirection::class,
            'positions_held_json' => 'array',
            'source_breakdown_json' => 'array',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Histori performa tahunan (employee_performance_history) bersifat historis dan tidak boleh dihapus.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
