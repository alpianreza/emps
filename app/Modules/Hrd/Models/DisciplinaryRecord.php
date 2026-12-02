<?php

namespace App\Modules\Hrd\Models;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class DisciplinaryRecord extends Model
{
    protected $fillable = [
        'employee_id',
        'letter_type',
        'letter_number',
        'issued_date',
        'valid_until',
        'violation_category',
        'description',
        'document_path',
        'status',
        'revocation_reason',
        'issued_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'letter_type' => DisciplinaryLetterType::class,
            'issued_date' => 'date',
            'valid_until' => 'date',
            'status' => DisciplinaryStatus::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Catatan disiplin resmi tidak boleh dihapus; gunakan pencabutan resmi (revoked) dengan alasan audit.');
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function issuedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Check whether this official disciplinary letter is legally in effect during [periodStart, periodEnd].
     */
    public function isEffectiveDuring(CarbonInterface|string $periodStart, CarbonInterface|string $periodEnd): bool
    {
        if ($this->status !== DisciplinaryStatus::ACTIVE) {
            return false;
        }

        $start = $periodStart instanceof CarbonInterface ? $periodStart->copy()->startOfDay() : Carbon::parse($periodStart)->startOfDay();
        $end = $periodEnd instanceof CarbonInterface ? $periodEnd->copy()->startOfDay() : Carbon::parse($periodEnd)->startOfDay();

        if ($this->issued_date->startOfDay()->gt($end)) {
            return false;
        }

        if ($this->valid_until !== null && $this->valid_until->startOfDay()->lt($start)) {
            return false;
        }

        return true;
    }
}
