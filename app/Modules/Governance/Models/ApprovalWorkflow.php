<?php

namespace App\Modules\Governance\Models;

use App\Models\User;
use App\Modules\Governance\Enums\ApprovalStepStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ApprovalWorkflow extends Model
{
    protected $fillable = [
        'approvable_type',
        'approvable_id',
        'step_order',
        'required_role',
        'approver_id',
        'status',
        'notes',
        'acted_at',
    ];

    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'status' => ApprovalStepStatus::class,
            'acted_at' => 'datetime',
        ];
    }

    public function approvable(): MorphTo
    {
        return $this->morphTo();
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }
}
