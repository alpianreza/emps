<?php

namespace App\Modules\Qc\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReworkRecord extends Model
{
    protected $fillable = [
        'qc_inspection_id',
        'defect_record_id',
        'employee_id',
        'root_cause_id',
        'rework_qty',
        'completed_qty',
        'rework_date',
        'affects_operator_score',
        'notes',
        'verified_by',
    ];

    protected function casts(): array
    {
        return [
            'rework_qty' => 'integer',
            'completed_qty' => 'integer',
            'rework_date' => 'date',
            'affects_operator_score' => 'boolean',
        ];
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(QcInspection::class, 'qc_inspection_id');
    }

    public function defectRecord(): BelongsTo
    {
        return $this->belongsTo(DefectRecord::class, 'defect_record_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function rootCause(): BelongsTo
    {
        return $this->belongsTo(DefectRootCause::class, 'root_cause_id');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
