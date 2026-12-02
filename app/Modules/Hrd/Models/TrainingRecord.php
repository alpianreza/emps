<?php

namespace App\Modules\Hrd\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrainingRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'training_code',
        'training_name',
        'category',
        'scheduled_date',
        'completed_date',
        'is_mandatory',
        'completion_status',
        'score',
        'certificate_path',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'category' => TrainingCategory::class,
            'scheduled_date' => 'date',
            'completed_date' => 'date',
            'is_mandatory' => 'boolean',
            'completion_status' => TrainingCompletionStatus::class,
            'score' => 'decimal:2',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function recordedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
