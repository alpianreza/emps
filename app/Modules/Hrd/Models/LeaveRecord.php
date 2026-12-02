<?php

namespace App\Modules\Hrd\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\LeaveType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'leave_type',
        'start_date',
        'end_date',
        'total_days',
        'approval_status',
        'is_excused',
        'document_path',
        'reason',
        'approved_by',
        'approved_at',
        'approval_notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'leave_type' => LeaveType::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'total_days' => 'integer',
            'approval_status' => LeaveApprovalStatus::class,
            'is_excused' => 'boolean',
            'approved_at' => 'datetime',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function approvedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
