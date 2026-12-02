<?php

namespace App\Modules\Hrd\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceSchedule extends Model
{
    protected $fillable = [
        'employee_id',
        'work_date',
        'shift_code',
        'scheduled_start',
        'scheduled_end',
        'scheduled_minutes',
        'break_minutes',
        'is_working_day',
        'source',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'scheduled_minutes' => 'integer',
            'break_minutes' => 'integer',
            'is_working_day' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
