<?php

namespace App\Modules\Kpi\Models;

use App\Models\User;
use App\Modules\Kpi\Enums\FormulaType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class AssessmentFormula extends Model
{
    protected $fillable = [
        'assessment_indicator_id',
        'formula_type',
        'formula_expression',
        'parameters_json',
        'version',
        'effective_date',
        'is_current',
        'change_notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'formula_type' => FormulaType::class,
            'parameters_json' => 'array',
            'version' => 'integer',
            'effective_date' => 'date',
            'is_current' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Version history formula KPI (assessment_formulas) bersifat immutable dan tidak dapat dihapus.');
        });

        static::updating(static function (self $formula): void {
            $dirtyKeys = array_keys($formula->getDirty());
            $allowed = ['is_current', 'updated_at'];
            $disallowed = array_diff($dirtyKeys, $allowed);

            if ($disallowed !== [] || $formula->getOriginal('is_current') === false || $formula->is_current === true) {
                throw new LogicException('Formula KPI bersifat immutable; terbitkan versi baru agar histori penilaian masa lalu tidak berubah.');
            }
        });
    }

    public function indicator(): BelongsTo
    {
        return $this->belongsTo(AssessmentIndicator::class, 'assessment_indicator_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
