<?php

namespace App\Modules\PermanentEmployment\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\PermanentEmployment\Enums\ManagementDecision;
use App\Modules\PermanentEmployment\Enums\ScoreCategory;
use App\Modules\PermanentEmployment\Enums\SystemRecommendation;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class PermanentRecommendation extends Model
{
    protected $table = 'kartap_recommendations';

    protected $fillable = [
        'employee_id',
        'assessment_period_id',
        'latest_period_score',
        'cumulative_score',
        'years_evaluated',
        'tenure_months',
        'score_category',
        'is_data_complete',
        'eligibility_passed',
        'eligibility_checks_json',
        'system_recommendation',
        'management_decision',
        'decided_by',
        'decided_at',
        'decision_notes',
        'decree_number',
        'generated_by',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'latest_period_score' => 'decimal:4',
            'cumulative_score' => 'decimal:4',
            'years_evaluated' => 'integer',
            'tenure_months' => 'integer',
            'score_category' => ScoreCategory::class,
            'is_data_complete' => 'boolean',
            'eligibility_passed' => 'boolean',
            'eligibility_checks_json' => 'array',
            'system_recommendation' => SystemRecommendation::class,
            'management_decision' => ManagementDecision::class,
            'decided_at' => 'datetime',
            'generated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Catatan rekomendasi pengangkatan karyawan tetap (PKWTT) bersifat historis dan tidak boleh dihapus.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(AssessmentPeriod::class, 'assessment_period_id');
    }

    public function decidedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function generatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function formattedCumulativeScore(): ?string
    {
        return $this->cumulative_score !== null ? number_format((float) $this->cumulative_score, 2, '.', '') : null;
    }
}
