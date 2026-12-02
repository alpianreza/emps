<?php

namespace App\Livewire\Concerns;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use Illuminate\Support\Collection;

/**
 * Reusable Livewire trait providing live employee search by Name or Employee NIK (employee_code)
 * across all assessment & governance modals, while preserving backward compatibility
 * with direct property binding (e.g., ->set('out_employee_id', $id)).
 */
trait HasEmployeePicker
{
    public string $employeePickerQuery = '';

    public string $employeePickerLabel = '';

    protected function resetEmployeePicker(): void
    {
        $this->employeePickerQuery = '';
        $this->employeePickerLabel = '';
    }

    public function pickEmployee(string $field, int $employeeId): void
    {
        if (! $this->isValidEmployeeField($field)) {
            return;
        }

        $emp = Employee::query()
            ->with('department:id,name')
            ->find($employeeId);

        if (! $emp) {
            return;
        }

        $this->{$field} = (string) $emp->id;
        $deptName = $emp->department?->name ?? '—';
        $this->employeePickerLabel = "{$emp->full_name} ({$emp->employee_code} · {$deptName})";
        $this->employeePickerQuery = '';
        $this->resetErrorBag($field);

        if (method_exists($this, 'onEmployeePicked')) {
            $this->onEmployeePicked($field, $emp->id);
        }
    }

    public function clearPickedEmployee(string $field): void
    {
        if (! $this->isValidEmployeeField($field)) {
            return;
        }

        $this->{$field} = '';
        $this->employeePickerLabel = '';
        $this->employeePickerQuery = '';

        if (method_exists($this, 'onEmployeePicked')) {
            $this->onEmployeePicked($field, 0);
        }
    }

    /**
     * Auto-resolve an employee when a user types an exact employee NIK (e.g. "14106", "YHS14106")
     * or an unambiguous name directly into the search input and submits without clicking a suggestion.
     */
    protected function resolveEmployeeFromPickerQuery(string $field): void
    {
        if (! $this->isValidEmployeeField($field)) {
            return;
        }

        if ($this->{$field} !== '' || trim($this->employeePickerQuery) === '') {
            return;
        }

        $raw = trim($this->employeePickerQuery);
        $upper = strtoupper($raw);
        $digits = ltrim((string) preg_replace('/\D+/', '', $upper), '0');
        $paddedDigits = $digits !== '' ? str_pad($digits, 5, '0', STR_PAD_LEFT) : '';

        $matched = Employee::query()
            ->where(function ($sub) use ($upper, $digits, $paddedDigits): void {
                $sub->whereRaw('UPPER(employee_code) = ?', [$upper]);
                if ($digits !== '') {
                    $sub->orWhereRaw('UPPER(employee_code) = ?', ['YHS'.$digits]);
                }
                if ($paddedDigits !== '' && $paddedDigits !== $digits) {
                    $sub->orWhereRaw('UPPER(employee_code) = ?', ['YHS'.$paddedDigits]);
                }
            })
            ->first();

        if (! $matched) {
            $nameMatches = Employee::query()
                ->where('full_name', 'ilike', '%'.$raw.'%')
                ->limit(2)
                ->get();

            if ($nameMatches->count() === 1) {
                $matched = $nameMatches->first();
            }
        }

        if ($matched) {
            $this->pickEmployee($field, $matched->id);
        }
    }

    /**
     * Query up to 12 matching active employees ONLY when a modal picker is open and no employee is picked yet.
     * Searches strictly by full_name, employee_code (NIK Karyawan), and department name — NEVER KTP NIK.
     *
     * @param  list<int>  $preferredDepartmentIds
     * @return Collection<int, Employee>
     */
    protected function searchEmployeesForPicker(
        bool $isModalOpen,
        string $selectedEmployeeId,
        array $preferredDepartmentIds = [],
    ): Collection {
        if (! $isModalOpen || $selectedEmployeeId !== '') {
            return collect();
        }

        $activeStatuses = [
            EmploymentStatus::ACTIVE->value,
            EmploymentStatus::PROBATION->value,
        ];

        $query = trim($this->employeePickerQuery);

        return Employee::query()
            ->with(['department:id,name', 'position:id,name'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($query !== '', function ($q) use ($query): void {
                $like = '%'.$query.'%';
                $digits = ltrim((string) preg_replace('/\D+/', '', $query), '0');
                $q->where(function ($sub) use ($like, $digits): void {
                    $sub->where('employee_code', 'ilike', $like)
                        ->orWhere('full_name', 'ilike', $like)
                        ->orWhereHas('department', fn ($dq) => $dq->where('name', 'ilike', $like));

                    if ($digits !== '') {
                        $sub->orWhere('employee_code', 'ilike', '%'.$digits.'%');
                    }
                });
            }, fn ($q) => $q->when($preferredDepartmentIds !== [], fn ($sub) => $sub->whereIn('department_id', $preferredDepartmentIds)))
            ->orderBy('employee_code')
            ->limit(12)
            ->get(['id', 'employee_code', 'full_name', 'department_id', 'position_id']);
    }

    /**
     * Resolve display label if an employee_id was populated programmatically without going through pickEmployee().
     */
    protected function resolvePickerDisplayLabel(string $selectedEmployeeId): string
    {
        if ($selectedEmployeeId === '') {
            return '';
        }

        if ($this->employeePickerLabel !== '') {
            return $this->employeePickerLabel;
        }

        $emp = Employee::query()
            ->with('department:id,name')
            ->find((int) $selectedEmployeeId);

        if (! $emp) {
            return '';
        }

        $deptName = $emp->department?->name ?? '—';

        return "{$emp->full_name} ({$emp->employee_code} · {$deptName})";
    }

    private function isValidEmployeeField(string $field): bool
    {
        return ($field === 'employee_id' || str_ends_with($field, '_employee_id'))
            && property_exists($this, $field);
    }
}
