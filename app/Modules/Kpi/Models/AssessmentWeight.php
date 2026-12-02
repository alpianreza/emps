<?php

namespace App\Modules\Kpi\Models;

use App\Models\User;
use App\Modules\Kpi\Enums\AssessmentSource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AssessmentWeight extends Model
{
    protected $fillable = [
        'assessment_profile_id',
        'source_module',
        'weight_pct',
        'is_required',
        'version',
        'effective_date',
        'is_active',
        'change_notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'source_module' => AssessmentSource::class,
            'weight_pct' => 'decimal:2',
            'is_required' => 'boolean',
            'version' => 'integer',
            'effective_date' => 'date',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Histori bobot KPI (assessment_weights) bersifat immutable dan tidak dapat dihapus.');
        });

        static::updating(static function (self $weight): void {
            $dirtyKeys = array_keys($weight->getDirty());
            $allowed = ['is_active', 'updated_at'];
            $disallowed = array_diff($dirtyKeys, $allowed);

            if ($disallowed !== [] || $weight->getOriginal('is_active') === false || $weight->is_active === true) {
                throw new LogicException('Bobot KPI bersifat immutable; buat versi bobot baru agar histori periode sebelumnya terjaga.');
            }
        });
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AssessmentProfile::class, 'assessment_profile_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
