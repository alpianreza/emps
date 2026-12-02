<?php

namespace App\Modules\Employee\Models;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class Employee extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'employee_code',
        'nik',
        'full_name',
        'gender',
        'join_date',
        'department_id',
        'section_id',
        'position_id',
        'employment_type',
        'contract_start',
        'contract_end',
        'supervisor_id',
        'work_location_id',
        'employment_status',
        'photo_path',
        'email',
        'phone',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'join_date' => 'date',
            'contract_start' => 'date',
            'contract_end' => 'date',
            'employment_type' => EmploymentType::class,
            'employment_status' => EmploymentStatus::class,
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supervisor_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(self::class, 'supervisor_id');
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class);
    }

    public function user(): HasOne
    {
        return $this->hasOne(User::class, 'employee_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(EmployeeContract::class)->orderByDesc('start_date');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(EmployeeMovement::class)
            ->orderByDesc('effective_date')
            ->orderByDesc('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class)->orderByDesc('created_at');
    }

    public function attendanceSchedules(): HasMany
    {
        return $this->hasMany(AttendanceSchedule::class)->orderByDesc('work_date');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class)->orderByDesc('attendance_date');
    }

    public function leaveRecords(): HasMany
    {
        return $this->hasMany(LeaveRecord::class)->orderByDesc('start_date');
    }

    public function disciplinaryRecords(): HasMany
    {
        return $this->hasMany(DisciplinaryRecord::class)->orderByDesc('issued_date');
    }

    public function trainingRecords(): HasMany
    {
        return $this->hasMany(TrainingRecord::class)->orderByDesc('scheduled_date');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Resolve the exact historical position/department/section valid on a given date.
     * Used by the Scoring Engine to determine the applicable KPI profile for historical periods.
     */
    public function assignmentAt(CarbonInterface|string $date): ?EmployeeMovement
    {
        $targetDate = $date instanceof CarbonInterface ? $date->toDateString() : Carbon::parse($date)->toDateString();

        return $this->movements()
            ->with(['toDepartment', 'toSection', 'toPosition', 'toWorkLocation'])
            ->whereDate('effective_date', '<=', $targetDate)
            ->where(function ($query) use ($targetDate): void {
                $query->whereNull('end_date')
                    ->orWhereDate('end_date', '>=', $targetDate);
            })
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();
    }

    public function tenureDescription(?CarbonInterface $referenceDate = null): string
    {
        if (! $this->join_date) {
            return '-';
        }

        $ref = $referenceDate ?? now();
        if ($this->join_date->isFuture()) {
            return 'Belum mulai';
        }

        $diff = $this->join_date->diff($ref);
        $parts = [];
        if ($diff->y > 0) {
            $parts[] = "{$diff->y} tahun";
        }
        if ($diff->m > 0) {
            $parts[] = "{$diff->m} bulan";
        }
        if ($parts === []) {
            $parts[] = "{$diff->d} hari";
        }

        return implode(' ', $parts);
    }

    public function tenureLabel(?CarbonInterface $referenceDate = null): string
    {
        return $this->tenureDescription($referenceDate);
    }

    public function tenureMonths(?CarbonInterface $referenceDate = null): int
    {
        if (! $this->join_date) {
            return 0;
        }

        $ref = $referenceDate ?? now();
        if ($this->join_date->isFuture()) {
            return 0;
        }

        return (int) $this->join_date->diffInMonths($ref);
    }

    public function daysUntilContractEnd(): ?int
    {
        if ($this->employment_type !== EmploymentType::PKWT || ! $this->contract_end) {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($this->contract_end->startOfDay(), false);
    }

    public function photoUrl(): ?string
    {
        if (! $this->photo_path) {
            return null;
        }

        return Storage::disk('public')->url($this->photo_path);
    }

    public function initials(): string
    {
        $words = preg_split('/\s+/', trim($this->full_name)) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $word) {
            $initials .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $initials ?: 'KR';
    }
}
