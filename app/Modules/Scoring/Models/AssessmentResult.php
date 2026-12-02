<?php

namespace App\Modules\Scoring\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

class AssessmentResult extends Model
{
    protected $fillable = [
        'employee_id',
        'assessment_period_id',
        'assessment_profile_id',
        'department_id_at_period',
        'section_id_at_period',
        'position_id_at_period',
        'hrd_score',
        'production_score',
        'qc_score',
        'ie_score',
        'hse_score',
        'five_s_score',
        'final_score',
        'completeness_status',
        'missing_sources',
        'applied_weights_json',
        'calculated_at',
        'calculation_run_id',
        'calculated_by',
    ];

    protected function casts(): array
    {
        return [
            'hrd_score' => 'decimal:4',
            'production_score' => 'decimal:4',
            'qc_score' => 'decimal:4',
            'ie_score' => 'decimal:4',
            'hse_score' => 'decimal:4',
            'five_s_score' => 'decimal:4',
            'final_score' => 'decimal:4',
            'completeness_status' => CompletenessStatus::class,
            'missing_sources' => 'array',
            'applied_weights_json' => 'array',
            'calculated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // STRICT SECTION 13 ANTI-MANIPULATION RULE:
        // Final Score & source scores may NEVER be edited manually outside AutomatedScoringEngine!
        static::saving(static function (): void {
            if (! AutomatedScoringEngine::isEngineExecuting()) {
                throw new LogicException(
                    'Final Score tidak boleh diedit secara manual. Lakukan koreksi pada transaksi sumber lalu jalankan rekalkulasi otomatis.'
                );
            }
        });

        static::deleting(static function (): void {
            throw new LogicException('Hasil penilaian otomatis (assessment_results) tidak boleh dihapus.');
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

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AssessmentProfile::class, 'assessment_profile_id');
    }

    public function departmentAtPeriod(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id_at_period');
    }

    public function sectionAtPeriod(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'section_id_at_period');
    }

    public function positionAtPeriod(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id_at_period');
    }

    public function calculatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(AssessmentSnapshot::class)->orderByDesc('version_number');
    }

    public function latestSnapshot(): HasOne
    {
        return $this->hasOne(AssessmentSnapshot::class)->orderByDesc('version_number');
    }

    public function formattedFinalScore(): ?string
    {
        return $this->final_score !== null ? number_format((float) $this->final_score, 2, '.', '') : null;
    }
}
