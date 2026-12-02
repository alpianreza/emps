<?php

namespace App\Modules\Production\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkingHour extends Model
{
    protected $fillable = [
        'employee_id',
        'work_date',
        'scheduled_minutes',
        'effective_working_minutes',
        'overtime_minutes',
        'idle_non_operator_minutes',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'scheduled_minutes' => 'integer',
            'effective_working_minutes' => 'integer',
            'overtime_minutes' => 'integer',
            'idle_non_operator_minutes' => 'integer',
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
