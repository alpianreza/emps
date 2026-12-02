<?php

namespace App\Modules\Qc\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Qc\Enums\InvestigationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DefectRecord extends Model
{
    protected $fillable = [
        'qc_inspection_id',
        'employee_id',
        'defect_category_id',
        'root_cause_id',
        'defect_qty',
        'is_repeated_defect',
        'investigation_status',
        'investigation_notes',
        'investigated_by',
        'investigated_at',
        'evidence_path',
        'affects_operator_score',
    ];

    protected function casts(): array
    {
        return [
            'defect_qty' => 'integer',
            'is_repeated_defect' => 'boolean',
            'investigation_status' => InvestigationStatus::class,
            'investigated_at' => 'datetime',
            'affects_operator_score' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Catatan defect QC tidak boleh dihapus; gunakan mekanisme investigasi atau pembatalan (dismissed) beralasan audit.');
        });
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(QcInspection::class, 'qc_inspection_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(DefectCategory::class, 'defect_category_id');
    }

    public function rootCause(): BelongsTo
    {
        return $this->belongsTo(DefectRootCause::class, 'root_cause_id');
    }

    public function investigatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'investigated_by');
    }
}
