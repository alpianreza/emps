<?php

namespace App\Modules\Scoring\Models;

use App\Models\User;
use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Enums\PeriodType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class AssessmentPeriod extends Model
{
    protected $fillable = [
        'code',
        'name',
        'period_type',
        'start_date',
        'end_date',
        'status',
        'locked_at',
        'locked_by',
        'lock_reason',
        'reopened_at',
        'reopened_by',
        'reopen_reason',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_type' => PeriodType::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'status' => PeriodStatus::class,
            'locked_at' => 'datetime',
            'reopened_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Periode penilaian (assessment_periods) bersifat historis dan tidak boleh dihapus.');
        });
    }

    public function results(): HasMany
    {
        return $this->hasMany(AssessmentResult::class);
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(AssessmentSnapshot::class);
    }

    public function lockedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function reopenedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
