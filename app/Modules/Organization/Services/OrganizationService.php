<?php

namespace App\Modules\Organization\Services;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrganizationService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveDepartment(?Department $department, array $data, string $reason = 'Pengelolaan master departemen', ?int $actorId = null): Department
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($department, $data, $reason, $actorId): Department {
            $parentId = ! empty($data['parent_id']) ? (int) $data['parent_id'] : null;

            if ($department && $parentId !== null) {
                if ($parentId === $department->id) {
                    throw ValidationException::withMessages([
                        'parent_id' => 'Departemen tidak dapat menjadi induk bagi dirinya sendiri.',
                    ]);
                }

                // Prevent circular ancestry
                $cursor = Department::query()->find($parentId);
                while ($cursor !== null) {
                    if ($cursor->id === $department->id) {
                        throw ValidationException::withMessages([
                            'parent_id' => 'Hirarki melingkar terdeteksi pada struktur induk departemen.',
                        ]);
                    }
                    $cursor = $cursor->parent_id ? Department::query()->find($cursor->parent_id) : null;
                }
            }

            $old = $department?->only(['code', 'name', 'parent_id', 'description', 'is_active']);
            $isNew = $department === null;

            $model = $department ?? new Department();
            $model->fill([
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'parent_id' => $parentId,
                'description' => $data['description'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $isNew ? 'department_created' : 'department_updated',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['code', 'name', 'parent_id', 'description', 'is_active']),
                reason: $reason,
                userId: $actorId,
            );

            return $model;
        });
    }

    public function toggleDepartmentStatus(Department $department, string $reason, ?int $actorId = null): Department
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($department, $reason, $actorId): Department {
            $targetActive = ! $department->is_active;

            if (! $targetActive) {
                $activeEmployees = $department->employees()
                    ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
                    ->count();

                if ($activeEmployees > 0) {
                    throw ValidationException::withMessages([
                        'department' => "Departemen {$department->name} tidak dapat dinonaktifkan karena masih memiliki {$activeEmployees} karyawan aktif.",
                    ]);
                }
            }

            $old = ['is_active' => $department->is_active];
            $department->update(['is_active' => $targetActive]);

            $this->auditLogService->record(
                action: $targetActive ? 'department_activated' : 'department_deactivated',
                auditable: $department,
                oldValues: $old,
                newValues: ['is_active' => $targetActive],
                reason: $reason,
                userId: $actorId,
            );

            return $department;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveSection(?Section $section, array $data, string $reason = 'Pengelolaan master bagian / section', ?int $actorId = null): Section
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($section, $data, $reason, $actorId): Section {
            $old = $section?->only(['department_id', 'code', 'name', 'description', 'is_active']);
            $isNew = $section === null;

            $model = $section ?? new Section();
            $model->fill([
                'department_id' => (int) $data['department_id'],
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'description' => $data['description'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $isNew ? 'section_created' : 'section_updated',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['department_id', 'code', 'name', 'description', 'is_active']),
                reason: $reason,
                userId: $actorId,
            );

            return $model;
        });
    }

    public function toggleSectionStatus(Section $section, string $reason, ?int $actorId = null): Section
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($section, $reason, $actorId): Section {
            $targetActive = ! $section->is_active;

            if (! $targetActive) {
                $activeEmployees = $section->employees()
                    ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
                    ->count();

                if ($activeEmployees > 0) {
                    throw ValidationException::withMessages([
                        'section' => "Bagian {$section->name} tidak dapat dinonaktifkan karena masih memiliki {$activeEmployees} karyawan aktif.",
                    ]);
                }
            }

            $old = ['is_active' => $section->is_active];
            $section->update(['is_active' => $targetActive]);

            $this->auditLogService->record(
                action: $targetActive ? 'section_activated' : 'section_deactivated',
                auditable: $section,
                oldValues: $old,
                newValues: ['is_active' => $targetActive],
                reason: $reason,
                userId: $actorId,
            );

            return $section;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function savePosition(?Position $position, array $data, string $reason = 'Pengelolaan master jabatan', ?int $actorId = null): Position
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($position, $data, $reason, $actorId): Position {
            $sectionId = ! empty($data['section_id']) ? (int) $data['section_id'] : null;

            if ($sectionId !== null) {
                $section = Section::query()->find($sectionId);
                if (! $section || $section->department_id !== (int) $data['department_id']) {
                    throw ValidationException::withMessages([
                        'section_id' => 'Bagian yang dipilih tidak berada di bawah departemen yang dipilih.',
                    ]);
                }
            }

            $old = $position?->only(['department_id', 'section_id', 'code', 'name', 'level', 'job_family', 'description', 'is_active']);
            $isNew = $position === null;

            $model = $position ?? new Position();
            $model->fill([
                'department_id' => (int) $data['department_id'],
                'section_id' => $sectionId,
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'level' => (int) ($data['level'] ?? 1),
                'job_family' => strtolower(trim((string) $data['job_family'])),
                'description' => $data['description'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $isNew ? 'position_created' : 'position_updated',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['department_id', 'section_id', 'code', 'name', 'level', 'job_family', 'description', 'is_active']),
                reason: $reason,
                userId: $actorId,
            );

            return $model;
        });
    }

    public function togglePositionStatus(Position $position, string $reason, ?int $actorId = null): Position
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($position, $reason, $actorId): Position {
            $targetActive = ! $position->is_active;

            if (! $targetActive) {
                $activeEmployees = $position->employees()
                    ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
                    ->count();

                if ($activeEmployees > 0) {
                    throw ValidationException::withMessages([
                        'position' => "Jabatan {$position->name} tidak dapat dinonaktifkan karena masih ditempati oleh {$activeEmployees} karyawan aktif.",
                    ]);
                }
            }

            $old = ['is_active' => $position->is_active];
            $position->update(['is_active' => $targetActive]);

            $this->auditLogService->record(
                action: $targetActive ? 'position_activated' : 'position_deactivated',
                auditable: $position,
                oldValues: $old,
                newValues: ['is_active' => $targetActive],
                reason: $reason,
                userId: $actorId,
            );

            return $position;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveWorkLocation(?WorkLocation $location, array $data, string $reason = 'Pengelolaan lokasi kerja', ?int $actorId = null): WorkLocation
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($location, $data, $reason, $actorId): WorkLocation {
            $old = $location?->only(['code', 'name', 'address', 'city', 'is_active']);
            $isNew = $location === null;

            $model = $location ?? new WorkLocation();
            $model->fill([
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'address' => $data['address'] ?? null,
                'city' => $data['city'] ?? null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            $model->save();

            $this->auditLogService->record(
                action: $isNew ? 'work_location_created' : 'work_location_updated',
                auditable: $model,
                oldValues: $old,
                newValues: $model->only(['code', 'name', 'address', 'city', 'is_active']),
                reason: $reason,
                userId: $actorId,
            );

            return $model;
        });
    }

    public function toggleWorkLocationStatus(WorkLocation $location, string $reason, ?int $actorId = null): WorkLocation
    {
        $actorId ??= Auth::id();

        return DB::transaction(function () use ($location, $reason, $actorId): WorkLocation {
            $targetActive = ! $location->is_active;

            if (! $targetActive) {
                $activeEmployees = $location->employees()
                    ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
                    ->count();

                if ($activeEmployees > 0) {
                    throw ValidationException::withMessages([
                        'work_location' => "Lokasi {$location->name} tidak dapat dinonaktifkan karena masih memiliki {$activeEmployees} karyawan aktif.",
                    ]);
                }
            }

            $old = ['is_active' => $location->is_active];
            $location->update(['is_active' => $targetActive]);

            $this->auditLogService->record(
                action: $targetActive ? 'work_location_activated' : 'work_location_deactivated',
                auditable: $location,
                oldValues: $old,
                newValues: ['is_active' => $targetActive],
                reason: $reason,
                userId: $actorId,
            );

            return $location;
        });
    }
}
