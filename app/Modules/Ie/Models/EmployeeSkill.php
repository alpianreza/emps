<?php

namespace App\Modules\Ie\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmployeeSkill extends Model
{
    protected $fillable = [
        'employee_id',
        'skill_category_id',
        'current_level',
        'current_score',
        'last_assessment_id',
        'last_assessed_at',
        'verified_by',
    ];

    protected function casts(): array
    {
        return [
            'current_level' => SkillLevel::class,
            'current_score' => 'decimal:2',
            'last_assessed_at' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // Strict Section 10 rule: Never allow changing skill level without a verified SkillAssessment history record.
        static::saving(static function (self $skill): void {
            if (! $skill->last_assessment_id) {
                throw new LogicException('Perubahan level skill tidak diizinkan tanpa catatan histori skill_assessments.');
            }

            $assessment = SkillAssessment::query()->find($skill->last_assessment_id);
            if (
                ! $assessment
                || $assessment->employee_id !== $skill->employee_id
                || $assessment->skill_category_id !== $skill->skill_category_id
                || $assessment->verification_status !== VerificationStatus::VERIFIED
                || $assessment->new_level->value !== $skill->current_level->value
            ) {
                throw new LogicException('Level skill hanya dapat diubah melalui histori asesmen skill yang telah terverifikasi.');
            }
        });

        static::deleting(static function (): void {
            throw new LogicException('Data kompetensi skill karyawan tidak boleh dihapus; gunakan asesmen evaluasi ulang.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function skillCategory(): BelongsTo
    {
        return $this->belongsTo(SkillCategory::class);
    }

    public function lastAssessment(): BelongsTo
    {
        return $this->belongsTo(SkillAssessment::class, 'last_assessment_id');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
