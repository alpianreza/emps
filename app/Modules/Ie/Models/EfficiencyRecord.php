<?php

namespace App\Modules\Ie\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EfficiencyRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'period_date',
        'earned_minutes',
        'available_minutes',
        'efficiency_pct',
        'source_reference',
        'recorded_by',
        'is_locked',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'period_date' => 'date',
            'earned_minutes' => 'decimal:4',
            'available_minutes' => 'decimal:4',
            'efficiency_pct' => 'decimal:4',
            'is_locked' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): void {
            throw new LogicException('Catatan efisiensi IE (efficiency_records) bersifat immutable dan tidak dapat dihapus.');
        });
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
