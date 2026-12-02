<?php

namespace App\Modules\Production\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Enums\DowntimeCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DowntimeRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'section_id',
        'production_order_id',
        'record_date',
        'downtime_minutes',
        'category',
        'attributable_to_operator',
        'reason',
        'verified_by',
    ];

    protected function casts(): array
    {
        return [
            'record_date' => 'date',
            'downtime_minutes' => 'integer',
            'category' => DowntimeCategory::class,
            'attributable_to_operator' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function verifiedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}
