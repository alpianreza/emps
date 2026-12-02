<?php

namespace App\Modules\Kpi\Models;

use App\Models\User;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Organization\Models\Position;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AssessmentIndicator extends Model
{
    protected $fillable = [
        'assessment_profile_id',
        'source_module',
        'code',
        'name',
        'description',
        'data_source',
        'weight_pct',
        'min_score',
        'max_score',
        'applicable_position_id',
        'effective_date',
        'version',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'source_module' => AssessmentSource::class,
            'weight_pct' => 'decimal:2',
            'min_score' => 'decimal:2',
            'max_score' => 'decimal:2',
            'effective_date' => 'date',
            'version' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AssessmentProfile::class, 'assessment_profile_id');
    }

    public function applicablePosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'applicable_position_id');
    }

    public function formulas(): HasMany
    {
        return $this->hasMany(AssessmentFormula::class)->orderByDesc('version');
    }

    public function currentFormula(): HasOne
    {
        return $this->hasOne(AssessmentFormula::class)
            ->where('is_current', true)
            ->orderByDesc('version');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Resolve the exact formula version effective on a historical date.
     * Guarantees new formulas never silently mutate historical scores.
     */
    public function resolveFormulaAt(CarbonInterface|string $date): ?AssessmentFormula
    {
        $targetDate = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        return $this->formulas()
            ->whereDate('effective_date', '<=', $targetDate)
            ->orderByDesc('effective_date')
            ->orderByDesc('version')
            ->first();
    }
}
