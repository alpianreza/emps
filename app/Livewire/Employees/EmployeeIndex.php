<?php

namespace App\Livewire\Employees;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeAccountService;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Employee\Services\MasterlistExcelImportService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class EmployeeIndex extends Component
{
    use WithFileUploads;
    use WithPagination;

    // Filters & sorting
    public string $search = '';

    public string $filterDepartmentId = '';

    public string $filterSectionId = '';

    public string $filterPositionId = '';

    public string $filterEmploymentType = '';

    public string $filterEmploymentStatus = '';

    public bool $showInactive = false;

    public string $filterWorkLocationId = '';

    public string $sortBy = 'employee_code';

    public string $sortDir = 'asc';

    // Create / Edit Profile Modal
    public bool $showFormModal = false;

    public ?int $editingEmployeeId = null;

    public string $employee_code = '';

    public string $nik = '';

    public string $full_name = '';

    public string $gender = 'P';

    public string $join_date = '';

    public string $department_id = '';

    public string $section_id = '';

    public string $position_id = '';

    public string $employment_type = 'pkwt';

    public string $contract_start = '';

    public string $contract_end = '';

    public string $supervisor_id = '';

    public string $work_location_id = '';

    public string $employment_status = 'active';

    public string $email = '';

    public string $phone = '';

    public string $notes = '';

    public string $update_reason = '';

    public $photo = null;

    public bool $auto_provision_account = true;

    // Movement Modal
    public bool $showMovementModal = false;

    public ?int $movementEmployeeId = null;

    public string $movementEmployeeLabel = '';

    public string $movement_type = 'mutation';

    public string $effective_date = '';

    public string $to_department_id = '';

    public string $to_section_id = '';

    public string $to_position_id = '';

    public string $to_work_location_id = '';

    public string $to_employment_status = 'active';

    public string $to_employment_type = 'pkwt';

    public string $to_supervisor_id = '';

    public string $decree_number = '';

    public string $movement_reason = '';

    // Masterlist Excel Import Modal
    public bool $showMasterlistImportModal = false;

    public $masterlist_file = null;

    public bool $import_include_exited = true;

    /** @var array<string, mixed>|null */
    public ?array $masterlistImportResult = null;

    public function mount(): void
    {
        Gate::authorize('viewAny', Employee::class);

        $deptParam = request()->query('department');
        if (is_scalar($deptParam) && ctype_digit((string) $deptParam)) {
            $this->filterDepartmentId = (string) $deptParam;
        }

        $posParam = request()->query('position');
        if (is_scalar($posParam) && ctype_digit((string) $posParam)) {
            $this->filterPositionId = (string) $posParam;
        }

        $statusParam = request()->query('status');
        if (is_string($statusParam) && EmploymentStatus::tryFrom($statusParam) !== null) {
            $this->filterEmploymentStatus = $statusParam;
            if (! in_array($statusParam, [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value], true)) {
                $this->showInactive = true;
            }
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterDepartmentId(): void
    {
        $this->filterSectionId = '';
        $this->filterPositionId = '';
        $this->resetPage();
    }

    public function updatingFilterSectionId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterEmploymentType(): void
    {
        $this->resetPage();
    }

    public function updatingFilterEmploymentStatus(string $value): void
    {
        if ($value !== '' && ! in_array($value, [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value], true)) {
            $this->showInactive = true;
        }
        $this->resetPage();
    }

    public function updatedShowInactive(bool $value): void
    {
        if (! $value && $this->filterEmploymentStatus !== '' && ! in_array($this->filterEmploymentStatus, [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value], true)) {
            $this->filterEmploymentStatus = '';
        }
        $this->resetPage();
    }

    public function updatingFilterWorkLocationId(): void
    {
        $this->resetPage();
    }

    public function updatedDepartmentId(): void
    {
        $this->section_id = '';
        $this->position_id = '';
    }

    public function updatedSectionId(): void
    {
        $this->position_id = '';
    }

    public function updatedToDepartmentId(): void
    {
        $this->to_section_id = '';
        $this->to_position_id = '';
    }

    public function updatedToSectionId(): void
    {
        $this->to_position_id = '';
    }

    public function sort(string $column): void
    {
        $allowed = ['employee_code', 'full_name', 'join_date', 'contract_end', 'employment_status'];
        if (! in_array($column, $allowed, true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDir = $this->sortDir === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDir = 'asc';
        }
    }

    public function resetFilters(): void
    {
        $this->reset([
            'search',
            'filterDepartmentId',
            'filterSectionId',
            'filterPositionId',
            'filterEmploymentType',
            'filterEmploymentStatus',
            'filterWorkLocationId',
        ]);
        $this->showInactive = false;
        $this->resetPage();
    }

    public function openCreateModal(): void
    {
        Gate::authorize('create', Employee::class);

        $this->resetFormState();
        $this->join_date = now()->toDateString();
        $this->contract_start = now()->toDateString();
        $this->contract_end = now()->addYear()->subDay()->toDateString();
        $this->work_location_id = (string) (WorkLocation::query()->where('is_active', true)->orderBy('id')->value('id') ?? '');
        $this->showFormModal = true;
    }

    public function openEditModal(int $employeeId): void
    {
        $employee = Employee::query()->findOrFail($employeeId);
        Gate::authorize('update', $employee);

        $this->resetFormState();
        $this->editingEmployeeId = $employee->id;
        $this->employee_code = $employee->employee_code;
        $this->nik = $employee->nik;
        $this->full_name = $employee->full_name;
        $this->gender = $employee->gender;
        $this->join_date = $employee->join_date->toDateString();
        $this->email = (string) ($employee->email ?? '');
        $this->phone = (string) ($employee->phone ?? '');
        $this->notes = (string) ($employee->notes ?? '');
        $this->update_reason = '';
        $this->showFormModal = true;
    }

    public function saveEmployee(EmployeeService $employeeService, EmployeeAccountService $accountService): void
    {
        if ($this->editingEmployeeId) {
            $employee = Employee::query()->findOrFail($this->editingEmployeeId);
            Gate::authorize('update', $employee);

            $validated = $this->validate([
                'employee_code' => ['required', 'string', 'max:30', Rule::unique('employees', 'employee_code')->ignore($employee->id)],
                'nik' => ['required', 'string', 'min:8', 'max:32'],
                'full_name' => ['required', 'string', 'max:150'],
                'gender' => ['required', Rule::in(['L', 'P'])],
                'join_date' => ['required', 'date'],
                'email' => ['nullable', 'email', 'max:150'],
                'phone' => ['nullable', 'string', 'max:30'],
                'notes' => ['nullable', 'string', 'max:1000'],
                'update_reason' => ['required', 'string', 'min:5', 'max:300'],
                'photo' => ['nullable', 'image', 'max:2048'],
            ], [
                'employee_code.required' => 'ID Karyawan wajib diisi.',
                'employee_code.unique' => 'ID Karyawan sudah terdaftar.',
                'nik.required' => 'NIK wajib diisi.',
                'nik.unique' => 'NIK sudah terdaftar.',
                'full_name.required' => 'Nama lengkap wajib diisi.',
                'update_reason.required' => 'Alasan pembaruan wajib diisi untuk jejak audit.',
            ]);

            $employeeService->updateEmployeeProfile($employee, $validated, $this->photo, $validated['update_reason']);

            $this->showFormModal = false;
            $this->resetFormState();
            $this->dispatch('toast', type: 'success', message: "Profil biodata {$employee->full_name} berhasil diperbarui.");

            return;
        }

        Gate::authorize('create', Employee::class);

        if ($this->work_location_id === '') {
            $this->work_location_id = (string) (WorkLocation::query()->where('is_active', true)->orderBy('id')->value('id') ?? '');
        }

        $validated = $this->validate([
            'employee_code' => ['required', 'string', 'max:30', 'unique:employees,employee_code'],
            'nik' => ['required', 'string', 'min:8', 'max:32'],
            'full_name' => ['required', 'string', 'max:150'],
            'gender' => ['required', Rule::in(['L', 'P'])],
            'join_date' => ['required', 'date'],
            'department_id' => ['required', 'exists:departments,id'],
            'section_id' => ['nullable', 'exists:sections,id'],
            'position_id' => ['required', 'exists:positions,id'],
            'employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'contract_start' => ['nullable', 'date'],
            'contract_end' => ['nullable', 'date', 'after_or_equal:contract_start'],
            'supervisor_id' => ['nullable', 'exists:employees,id'],
            'work_location_id' => ['required', 'exists:work_locations,id'],
            'employment_status' => ['required', Rule::enum(EmploymentStatus::class)],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'photo' => ['nullable', 'image', 'max:2048'],
        ], [
            'employee_code.required' => 'ID Karyawan wajib diisi.',
            'employee_code.unique' => 'ID Karyawan sudah digunakan.',
            'nik.required' => 'NIK wajib diisi.',
            'nik.unique' => 'NIK sudah terdaftar.',
            'full_name.required' => 'Nama lengkap wajib diisi.',
            'department_id.required' => 'Departemen wajib dipilih.',
            'position_id.required' => 'Jabatan wajib dipilih.',
            'work_location_id.required' => 'Lokasi kerja wajib dipilih.',
            'contract_end.after_or_equal' => 'Tanggal akhir kontrak harus sama atau setelah tanggal mulai kontrak.',
        ]);

        $employee = $employeeService->createEmployee($validated, $this->photo);

        $toastMsg = "Karyawan {$employee->full_name} ({$employee->employee_code}) berhasil didaftarkan.";
        if ($this->auto_provision_account) {
            $sendMail = ! empty($employee->email);
            $cred = $accountService->provisionAndSendCredentials($employee, $sendMail);
            $toastMsg = $cred['email_sent']
                ? "Karyawan {$employee->full_name} ({$cred['nik_login']}) terdaftar & kata sandi otomatis dikirim ke {$cred['recipient_email']}."
                : "Karyawan {$employee->full_name} ({$cred['nik_login']}) terdaftar dengan sandi sementara: {$cred['plain_password']}";
        }

        $this->showFormModal = false;
        $this->resetFormState();
        $this->dispatch('toast', type: 'success', message: $toastMsg);
    }

    public function openMasterlistImportModal(): void
    {
        Gate::authorize('create', Employee::class);
        $this->resetValidation();
        $this->masterlist_file = null;
        $this->import_include_exited = true;
        $this->masterlistImportResult = null;
        $this->showMasterlistImportModal = true;
    }

    public function runMasterlistImport(MasterlistExcelImportService $importService): void
    {
        Gate::authorize('create', Employee::class);

        $this->validate([
            'masterlist_file' => ['required', 'file', 'mimes:xls,xlsx', 'max:20480'],
        ], [
            'masterlist_file.required' => 'Pilih file Masterlist Excel (.xls atau .xlsx) terlebih dahulu.',
            'masterlist_file.mimes' => 'Format file harus Excel (.xls atau .xlsx).',
            'masterlist_file.max' => 'Ukuran maksimal file Masterlist adalah 20 MB.',
        ]);

        $this->masterlistImportResult = $importService->importFromUploadedFile(
            $this->masterlist_file,
            $this->import_include_exited
        );
        $this->masterlist_file = null;
        $this->resetPage();

        $this->dispatch(
            'toast',
            type: 'success',
            message: "Impor Masterlist selesai: {$this->masterlistImportResult['created']} karyawan baru, {$this->masterlistImportResult['updated']} diperbarui."
        );
    }

    public function openMovementModal(int $employeeId): void
    {
        $employee = Employee::query()->findOrFail($employeeId);
        Gate::authorize('recordMovement', $employee);

        $this->resetValidation();
        $this->movementEmployeeId = $employee->id;
        $this->movementEmployeeLabel = "{$employee->full_name} ({$employee->employee_code})";
        $this->movement_type = MovementType::MUTATION->value;
        $this->effective_date = now()->toDateString();
        $this->to_department_id = (string) $employee->department_id;
        $this->to_section_id = (string) ($employee->section_id ?? '');
        $this->to_position_id = (string) $employee->position_id;
        $this->to_work_location_id = (string) $employee->work_location_id;
        $this->to_employment_status = $employee->employment_status->value;
        $this->to_employment_type = $employee->employment_type->value;
        $this->to_supervisor_id = (string) ($employee->supervisor_id ?? '');
        $this->decree_number = '';
        $this->movement_reason = '';
        $this->showMovementModal = true;
    }

    public function saveMovement(EmployeeService $employeeService): void
    {
        $employee = Employee::query()->findOrFail($this->movementEmployeeId);
        Gate::authorize('recordMovement', $employee);

        $validated = $this->validate([
            'movement_type' => ['required', Rule::enum(MovementType::class)],
            'effective_date' => ['required', 'date'],
            'to_department_id' => ['required', 'exists:departments,id'],
            'to_section_id' => ['nullable', 'exists:sections,id'],
            'to_position_id' => ['required', 'exists:positions,id'],
            'to_work_location_id' => ['required', 'exists:work_locations,id'],
            'to_employment_status' => ['required', Rule::enum(EmploymentStatus::class)],
            'to_employment_type' => ['required', Rule::enum(EmploymentType::class)],
            'to_supervisor_id' => ['nullable', 'exists:employees,id'],
            'decree_number' => ['nullable', 'string', 'max:80'],
            'movement_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'effective_date.required' => 'Tanggal efektif mutasi wajib diisi.',
            'to_department_id.required' => 'Departemen tujuan wajib dipilih.',
            'to_position_id.required' => 'Jabatan tujuan wajib dipilih.',
            'movement_reason.required' => 'Alasan mutasi / perubahan jabatan wajib diisi.',
        ]);

        $employeeService->recordMovement($employee, [
            'movement_type' => $validated['movement_type'],
            'effective_date' => $validated['effective_date'],
            'to_department_id' => $validated['to_department_id'],
            'to_section_id' => $validated['to_section_id'] ?: null,
            'to_position_id' => $validated['to_position_id'],
            'to_work_location_id' => $validated['to_work_location_id'],
            'to_employment_status' => $validated['to_employment_status'],
            'to_employment_type' => $validated['to_employment_type'],
            'to_supervisor_id' => $validated['to_supervisor_id'] ?: null,
            'decree_number' => $validated['decree_number'] ?: null,
            'reason' => $validated['movement_reason'],
        ]);

        $this->showMovementModal = false;
        $this->dispatch('toast', type: 'success', message: "Mutasi jabatan untuk {$employee->full_name} tercatat permanen pada Employment History.");
    }

    private function resetFormState(): void
    {
        $this->resetValidation();
        $this->reset([
            'editingEmployeeId',
            'employee_code',
            'nik',
            'full_name',
            'join_date',
            'department_id',
            'section_id',
            'position_id',
            'contract_start',
            'contract_end',
            'supervisor_id',
            'work_location_id',
            'email',
            'phone',
            'notes',
            'update_reason',
            'photo',
        ]);
        $this->gender = 'P';
        $this->employment_type = EmploymentType::PKWT->value;
        $this->employment_status = EmploymentStatus::ACTIVE->value;
    }

    public function render(): View
    {
        $employees = Employee::query()
            ->with(['department', 'section', 'position', 'workLocation', 'supervisor'])
            ->when($this->search !== '', function ($q): void {
                $term = '%'.trim($this->search).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->where('employee_code', 'ilike', $term)
                        ->orWhere('nik', 'ilike', $term)
                        ->orWhere('full_name', 'ilike', $term)
                        ->orWhere('email', 'ilike', $term);
                });
            })
            ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
            ->when($this->filterSectionId !== '', fn ($q) => $q->where('section_id', (int) $this->filterSectionId))
            ->when($this->filterPositionId !== '', fn ($q) => $q->where('position_id', (int) $this->filterPositionId))
            ->when($this->filterEmploymentType !== '', fn ($q) => $q->where('employment_type', $this->filterEmploymentType))
            ->when(
                $this->filterEmploymentStatus !== '',
                fn ($q) => $q->where('employment_status', $this->filterEmploymentStatus),
                fn ($q) => $q->when(
                    ! $this->showInactive,
                    fn ($sub) => $sub->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
                )
            )
            ->when($this->filterWorkLocationId !== '', fn ($q) => $q->where('work_location_id', (int) $this->filterWorkLocationId))
            ->orderBy($this->sortBy, $this->sortDir)
            ->paginate(12);

        $departments = Department::query()->where('is_active', true)->orderBy('name')->get();
        $workLocations = WorkLocation::query()->where('is_active', true)->orderBy('name')->get();

        $filterSections = $this->filterDepartmentId !== ''
            ? Section::query()->where('department_id', (int) $this->filterDepartmentId)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $formSections = $this->department_id !== ''
            ? Section::query()->where('department_id', (int) $this->department_id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $formPositions = $this->department_id !== ''
            ? Position::query()
                ->where('department_id', (int) $this->department_id)
                ->when($this->section_id !== '', fn ($q) => $q->where(function ($sub): void {
                    $sub->where('section_id', (int) $this->section_id)->orWhereNull('section_id');
                }))
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
            : collect();

        $movementSections = $this->to_department_id !== ''
            ? Section::query()->where('department_id', (int) $this->to_department_id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $movementPositions = $this->to_department_id !== ''
            ? Position::query()
                ->where('department_id', (int) $this->to_department_id)
                ->when($this->to_section_id !== '', fn ($q) => $q->where(function ($sub): void {
                    $sub->where('section_id', (int) $this->to_section_id)->orWhereNull('section_id');
                }))
                ->where('is_active', true)
                ->orderBy('name')
                ->get()
            : collect();

        $supervisors = ($this->showFormModal || $this->showMovementModal)
            ? Employee::query()
                ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value])
                ->orderBy('full_name')
                ->limit(300)
                ->get(['id', 'employee_code', 'full_name'])
            : collect();

        $activePositionFilter = $this->filterPositionId !== ''
            ? Position::query()->find((int) $this->filterPositionId, ['id', 'name'])
            : null;

        return view('livewire.employees.employee-index', [
            'employees' => $employees,
            'departments' => $departments,
            'activePositionFilter' => $activePositionFilter,
            'workLocations' => $workLocations,
            'filterSections' => $filterSections,
            'formSections' => $formSections,
            'formPositions' => $formPositions,
            'movementSections' => $movementSections,
            'movementPositions' => $movementPositions,
            'supervisors' => $supervisors,
            'employmentTypes' => EmploymentType::cases(),
            'employmentStatuses' => EmploymentStatus::cases(),
            'movementTypes' => array_values(array_filter(MovementType::cases(), static fn (MovementType $m): bool => $m !== MovementType::HIRING)),
        ])->layout('layouts.app', [
            'title' => 'Master Karyawan',
            'breadcrumbs' => [
                ['label' => 'Manajemen SDM'],
                ['label' => 'Master Karyawan'],
            ],
        ]);
    }
}
