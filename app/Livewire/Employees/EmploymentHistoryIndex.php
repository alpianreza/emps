<?php

namespace App\Livewire\Employees;

use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\EmployeeMovement;
use App\Modules\Organization\Models\Department;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class EmploymentHistoryIndex extends Component
{
    use WithPagination;

    public string $search = '';

    public string $movementType = '';

    public string $departmentId = '';

    public string $dateFrom = '';

    public string $dateTo = '';

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingMovementType(): void
    {
        $this->resetPage();
    }

    public function updatingDepartmentId(): void
    {
        $this->resetPage();
    }

    public function updatingDateFrom(): void
    {
        $this->resetPage();
    }

    public function updatingDateTo(): void
    {
        $this->resetPage();
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'movementType', 'departmentId', 'dateFrom', 'dateTo']);
        $this->resetPage();
    }

    public function render(): View
    {
        $query = EmployeeMovement::query()
            ->with([
                'employee',
                'fromDepartment',
                'toDepartment',
                'fromSection',
                'toSection',
                'fromPosition',
                'toPosition',
                'approvedByUser',
            ])
            ->when($this->search !== '', function ($q): void {
                $term = '%'.trim($this->search).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->where('decree_number', 'ilike', $term)
                        ->orWhere('reason', 'ilike', $term)
                        ->orWhereHas('employee', function ($emp) use ($term): void {
                            $emp->where('full_name', 'ilike', $term)
                                ->orWhere('employee_code', 'ilike', $term)
                                ->orWhere('nik', 'ilike', $term);
                        });
                });
            })
            ->when($this->movementType !== '', fn ($q) => $q->where('movement_type', $this->movementType))
            ->when($this->departmentId !== '', function ($q): void {
                $q->where(function ($sub): void {
                    $sub->where('to_department_id', (int) $this->departmentId)
                        ->orWhere('from_department_id', (int) $this->departmentId);
                });
            })
            ->when($this->dateFrom !== '', fn ($q) => $q->whereDate('effective_date', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn ($q) => $q->whereDate('effective_date', '<=', $this->dateTo))
            ->orderByDesc('effective_date')
            ->orderByDesc('id');

        return view('livewire.employees.employment-history-index', [
            'movements' => $query->paginate(15),
            'departments' => Department::query()->orderBy('name')->get(),
            'movementTypes' => MovementType::cases(),
        ])->layout('layouts.app', [
            'title' => 'Riwayat Mutasi & Jabatan',
            'breadcrumbs' => [
                ['label' => 'Manajemen SDM'],
                ['label' => 'Riwayat Mutasi'],
            ],
        ]);
    }
}
