<?php

namespace App\Modules\Kpi\Models;

use App\Models\User;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AssessmentProfile extends Model
{
    protected $fillable = [
        'code',
        'name',
        'department_id',
        'section_id',
        'position_id',
        'job_family',
        'description',
        'effective_date',
        'version',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'version' => 'integer',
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

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function weights(): HasMany
    {
        return $this->hasMany(AssessmentWeight::class)->orderByDesc('version')->orderBy('source_module');
    }

    public function activeWeights(): HasMany
    {
        return $this->hasMany(AssessmentWeight::class)->where('is_active', true)->orderBy('id');
    }

    public function indicators(): HasMany
    {
        return $this->hasMany(AssessmentIndicator::class)->orderBy('source_module')->orderBy('code');
    }

    public function activeIndicators(): HasMany
    {
        return $this->hasMany(AssessmentIndicator::class)
            ->where('is_active', true)
            ->orderBy('source_module')
            ->orderBy('code');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Resolve the exact historical weight set active on a specific date.
     *
     * @return Collection<int, AssessmentWeight>
     */
    public function resolveWeightsAt(CarbonInterface|string $date): Collection
    {
        $targetDate = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        $effectiveVersion = $this->weights()
            ->reorder()
            ->whereDate('effective_date', '<=', $targetDate)
            ->orderByDesc('effective_date')
            ->orderByDesc('version')
            ->value('version');

        if (! $effectiveVersion) {
            return new Collection();
        }

        return $this->weights()
            ->where('version', (int) $effectiveVersion)
            ->orderBy('source_module')
            ->get();
    }

    public function activeWeightSum(): string
    {
        $sum = '0.00';
        foreach ($this->activeWeights as $weight) {
            $sum = bcadd($sum, (string) $weight->weight_pct, 2);
        }

        return $sum;
    }
}
