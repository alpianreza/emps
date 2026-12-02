<?php

namespace App\Modules\Employee\Models;

use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class EmployeeMovement extends Model
{
    protected $fillable = [
        'employee_id',
        'movement_type',
        'effective_date',
        'end_date',
        'from_department_id',
        'to_department_id',
        'from_section_id',
        'to_section_id',
        'from_position_id',
        'to_position_id',
        'from_work_location_id',
        'to_work_location_id',
        'from_employment_status',
        'to_employment_status',
        'from_employment_type',
        'to_employment_type',
        'from_supervisor_id',
        'to_supervisor_id',
        'decree_number',
        'reason',
        'approved_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_date' => 'date',
            'end_date' => 'date',
            'movement_type' => MovementType::class,
            'from_employment_status' => EmploymentStatus::class,
            'to_employment_status' => EmploymentStatus::class,
            'from_employment_type' => EmploymentType::class,
            'to_employment_type' => EmploymentType::class,
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (): never {
            throw new LogicException('Histori jabatan (employee_movements) bersifat immutable dan tidak boleh dihapus.');
        });

        static::updating(static function (self $movement): void {
            $dirtyKeys = array_keys($movement->getDirty());
            $allowed = ['end_date', 'updated_at'];
            $disallowed = array_diff($dirtyKeys, $allowed);

            if ($disallowed !== [] || $movement->getOriginal('end_date') !== null) {
                throw new LogicException('Histori jabatan bersifat immutable; hanya penutupan end_date aktif saat mutasi baru yang diperbolehkan.');
            }
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function fromDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'from_department_id');
    }

    public function toDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'to_department_id');
    }

    public function fromSection(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'from_section_id');
    }

    public function toSection(): BelongsTo
    {
        return $this->belongsTo(Section::class, 'to_section_id');
    }

    public function fromPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'from_position_id');
    }

    public function toPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'to_position_id');
    }

    public function fromWorkLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class, 'from_work_location_id');
    }

    public function toWorkLocation(): BelongsTo
    {
        return $this->belongsTo(WorkLocation::class, 'to_work_location_id');
    }

    public function fromSupervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_supervisor_id');
    }

    public function toSupervisor(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_supervisor_id');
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
