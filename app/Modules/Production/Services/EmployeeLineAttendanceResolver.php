<?php

namespace App\Modules\Production\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeMovement;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Organization\Models\Department;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Resolves the exact attended working dates for an employee within a period
 * and maps each attended date to the employee's historical Line / Department
 * via immutable employee_movements.
 *
 * Policy (A3):
 * - Only PRESENT and LATE attendance days qualify (leave, sick, alpha, holiday are excluded).
 * - Mid-month transfers between lines automatically attribute pre-transfer attended days
 *   to the previous line and post-transfer attended days to the new line proportionally.
 */
class EmployeeLineAttendanceResolver
{
    /**
     * @return array{
     *   has_attendance: bool,
     *   attended_days_count: int,
     *   date_to_department: array<string, int>,
     *   dates_by_department: array<int, list<string>>,
     *   department_names: array<int, string>,
     *   missing_reason: ?string
     * }
     */
    public function resolve(
        Employee $employee,
        CarbonInterface|string $periodStart,
        CarbonInterface|string $periodEnd,
    ): array {
        $start = $periodStart instanceof CarbonInterface ? $periodStart->copy()->startOfDay() : Carbon::parse($periodStart)->startOfDay();
        $end = $periodEnd instanceof CarbonInterface ? $periodEnd->copy()->startOfDay() : Carbon::parse($periodEnd)->startOfDay();

        $attendedDates = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '>=', $start->toDateString())
            ->whereDate('attendance_date', '<=', $end->toDateString())
            ->whereIn('status', [AttendanceStatus::PRESENT->value, AttendanceStatus::LATE->value])
            ->orderBy('attendance_date')
            ->pluck('attendance_date')
            ->map(static fn ($d): string => $d instanceof CarbonInterface ? $d->toDateString() : Carbon::parse((string) $d)->toDateString())
            ->unique()
            ->values()
            ->all();

        if ($attendedDates === []) {
            return [
                'has_attendance' => false,
                'attended_days_count' => 0,
                'date_to_department' => [],
                'dates_by_department' => [],
                'department_names' => [],
                'missing_reason' => 'Catatan kehadiran aktif (Hadir/Terlambat pada absensi HRD) periode ini belum tersedia sehingga hari kerja di line tidak dapat dipetakan.',
            ];
        }

        // Load employee's movement history once (ordered latest effective_date first)
        $movements = $employee->movements()
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->get(['effective_date', 'end_date', 'to_department_id']);

        $dateToDepartment = [];
        $datesByDepartment = [];

        foreach ($attendedDates as $dateKey) {
            $deptId = $this->resolveDepartmentIdAt($employee, $movements, $dateKey);
            if ($deptId === null) {
                continue;
            }

            $dateToDepartment[$dateKey] = $deptId;
            $datesByDepartment[$deptId][] = $dateKey;
        }

        if ($dateToDepartment === []) {
            return [
                'has_attendance' => false,
                'attended_days_count' => count($attendedDates),
                'date_to_department' => [],
                'dates_by_department' => [],
                'department_names' => [],
                'missing_reason' => 'Departemen / line penempatan karyawan belum ditentukan pada periode penilaian.',
            ];
        }

        $deptNames = Department::query()
            ->whereIn('id', array_keys($datesByDepartment))
            ->pluck('name', 'id')
            ->map(static fn ($name): string => (string) $name)
            ->all();

        return [
            'has_attendance' => true,
            'attended_days_count' => count($dateToDepartment),
            'date_to_department' => $dateToDepartment,
            'dates_by_department' => $datesByDepartment,
            'department_names' => $deptNames,
            'missing_reason' => null,
        ];
    }

    /**
     * @param  Collection<int, EmployeeMovement>  $movements
     */
    private function resolveDepartmentIdAt(Employee $employee, $movements, string $dateKey): ?int
    {
        foreach ($movements as $mov) {
            $eff = $mov->effective_date instanceof CarbonInterface
                ? $mov->effective_date->toDateString()
                : Carbon::parse((string) $mov->effective_date)->toDateString();

            $end = $mov->end_date
                ? ($mov->end_date instanceof CarbonInterface ? $mov->end_date->toDateString() : Carbon::parse((string) $mov->end_date)->toDateString())
                : null;

            if ($eff <= $dateKey && ($end === null || $end >= $dateKey)) {
                return $mov->to_department_id ? (int) $mov->to_department_id : ($employee->department_id ? (int) $employee->department_id : null);
            }
        }

        return $employee->department_id ? (int) $employee->department_id : null;
    }
}
