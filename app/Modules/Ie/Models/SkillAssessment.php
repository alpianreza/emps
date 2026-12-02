<?php

namespace App\Modules\Ie\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class SkillAssessment extends Model
{
    protected $fillable = [
        'employee_id',
        'skill_category_id',
        'assessor_id',
        'assessment_date',
        'previous_level',
        'new_level',
        'previous_score',
        'new_score',
        'evidence_path',
        'evidence_original_name',
        'evidence_notes',
        'verification_status',
        'verified_by',
        'verified_at',
        'verification_notes',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'assessment_date' => 'date',
            'previous_level' => SkillLevel::class,
            'new_level' => SkillLevel::class,
            'previous_score' => 'decimal:2',
            'new_score' => 'decimal:2',
            'verification_status' => VerificationStatus::class,
            'verified_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Histori asesmen skill (skill_assessments) bersifat immutable dan tidak boleh dihapus.');
        });

        static::updating(static function (self $assessment): void {
            if ($assessment->getOriginal('evidence_path') !== null && ($assessment->isDirty('evidence_path') || $assessment->isDirty('evidence_original_name'))) {
                throw new LogicException('Bukti asesmen skill (evidence) bersifat immutable dan tidak dapat dihapus atau diganti.');
            }

            $immutableCols = [
                'employee_id',
                'skill_category_id',
                'assessor_id',
                'assessment_date',
                'previous_level',
                'new_level',
                'previous_score',
                'new_score',
            ];

            foreach ($immutableCols as $col) {
                if ($assessment->isDirty($col)) {
                    throw new LogicException("Kolom histori '{$col}' pada skill_assessments bersifat immutable dan tidak dapat diubah.");
                }
            }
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

    public function assessor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assessor_id');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
