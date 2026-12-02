<?php

namespace App\Livewire\Organization;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Organization\Services\OrganizationService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

class OrganizationManager extends Component
{
    public string $activeTab = 'departments';

    public string $search = '';

    public string $filterDepartmentId = '';

    // Department Modal
    public bool $showDeptModal = false;

    public ?int $editingDeptId = null;

    public string $dept_code = '';

    public string $dept_name = '';

    public string $dept_parent_id = '';

    public string $dept_description = '';

    // Section Modal
    public bool $showSectionModal = false;

    public ?int $editingSectionId = null;

    public string $sec_department_id = '';

    public string $sec_code = '';

    public string $sec_name = '';

    public string $sec_description = '';

    // Position Modal
    public bool $showPositionModal = false;

    public ?int $editingPositionId = null;

    public string $pos_department_id = '';

    public string $pos_section_id = '';

    public string $pos_code = '';

    public string $pos_name = '';

    public int $pos_level = 1;

    public string $pos_job_family = 'sewing';

    public string $pos_description = '';

    // Work Location Modal
    public bool $showLocationModal = false;

    public ?int $editingLocationId = null;

    public string $loc_code = '';

    public string $loc_name = '';

    public string $loc_city = '';

    public string $loc_address = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('organization.view'), 403);
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['tree', 'departments', 'sections', 'positions', 'locations'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function updatedPosDepartmentId(): void
    {
        $this->pos_section_id = '';
    }

    // --- Department Actions ---
    public function openDeptModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $this->resetValidation();
        $this->editingDeptId = $id;

        if ($id) {
            $dept = Department::query()->findOrFail($id);
            $this->dept_code = $dept->code;
            $this->dept_name = $dept->name;
            $this->dept_parent_id = (string) ($dept->parent_id ?? '');
            $this->dept_description = (string) ($dept->description ?? '');
        } else {
            $this->reset(['dept_code', 'dept_name', 'dept_parent_id', 'dept_description']);
        }

        $this->showDeptModal = true;
    }

    public function saveDepartment(OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);

        $validated = $this->validate([
            'dept_code' => ['required', 'string', 'max:30', Rule::unique('departments', 'code')->ignore($this->editingDeptId)],
            'dept_name' => ['required', 'string', 'max:120'],
            'dept_parent_id' => ['nullable', 'exists:departments,id'],
            'dept_description' => ['nullable', 'string', 'max:500'],
        ], [
            'dept_code.required' => 'Kode departemen wajib diisi.',
            'dept_code.unique' => 'Kode departemen sudah digunakan.',
            'dept_name.required' => 'Nama departemen wajib diisi.',
        ]);

        $dept = $this->editingDeptId ? Department::query()->findOrFail($this->editingDeptId) : null;

        $service->saveDepartment($dept, [
            'code' => $validated['dept_code'],
            'name' => $validated['dept_name'],
            'parent_id' => $validated['dept_parent_id'] ?: null,
            'description' => $validated['dept_description'] ?: null,
            'is_active' => $dept ? $dept->is_active : true,
        ]);

        $this->showDeptModal = false;
        $this->dispatch('toast', type: 'success', message: 'Data departemen berhasil disimpan.');
    }

    public function toggleDepartment(int $id, OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $dept = Department::query()->findOrFail($id);

        try {
            $service->toggleDepartmentStatus($dept, 'Perubahan status aktif departemen oleh admin');
            $this->dispatch('toast', type: 'success', message: "Status departemen {$dept->name} diperbarui.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first());
        }
    }

    // --- Section Actions ---
    public function openSectionModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $this->resetValidation();
        $this->editingSectionId = $id;

        if ($id) {
            $sec = Section::query()->findOrFail($id);
            $this->sec_department_id = (string) $sec->department_id;
            $this->sec_code = $sec->code;
            $this->sec_name = $sec->name;
            $this->sec_description = (string) ($sec->description ?? '');
        } else {
            $this->reset(['sec_department_id', 'sec_code', 'sec_name', 'sec_description']);
        }

        $this->showSectionModal = true;
    }

    public function saveSection(OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);

        $validated = $this->validate([
            'sec_department_id' => ['required', 'exists:departments,id'],
            'sec_code' => ['required', 'string', 'max:30', Rule::unique('sections', 'code')->ignore($this->editingSectionId)],
            'sec_name' => ['required', 'string', 'max:120'],
            'sec_description' => ['nullable', 'string', 'max:500'],
        ], [
            'sec_department_id.required' => 'Departemen induk wajib dipilih.',
            'sec_code.required' => 'Kode bagian wajib diisi.',
            'sec_code.unique' => 'Kode bagian sudah digunakan.',
            'sec_name.required' => 'Nama bagian wajib diisi.',
        ]);

        $sec = $this->editingSectionId ? Section::query()->findOrFail($this->editingSectionId) : null;

        $service->saveSection($sec, [
            'department_id' => $validated['sec_department_id'],
            'code' => $validated['sec_code'],
            'name' => $validated['sec_name'],
            'description' => $validated['sec_description'] ?: null,
            'is_active' => $sec ? $sec->is_active : true,
        ]);

        $this->showSectionModal = false;
        $this->dispatch('toast', type: 'success', message: 'Data bagian / section berhasil disimpan.');
    }

    public function toggleSection(int $id, OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $sec = Section::query()->findOrFail($id);

        try {
            $service->toggleSectionStatus($sec, 'Perubahan status aktif bagian oleh admin');
            $this->dispatch('toast', type: 'success', message: "Status bagian {$sec->name} diperbarui.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first());
        }
    }

    // --- Position Actions ---
    public function openPositionModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $this->resetValidation();
        $this->editingPositionId = $id;

        if ($id) {
            $pos = Position::query()->findOrFail($id);
            $this->pos_department_id = (string) $pos->department_id;
            $this->pos_section_id = (string) ($pos->section_id ?? '');
            $this->pos_code = $pos->code;
            $this->pos_name = $pos->name;
            $this->pos_level = $pos->level;
            $this->pos_job_family = $pos->job_family;
            $this->pos_description = (string) ($pos->description ?? '');
        } else {
            $this->reset(['pos_department_id', 'pos_section_id', 'pos_code', 'pos_name', 'pos_description']);
            $this->pos_level = 1;
            $this->pos_job_family = 'sewing';
        }

        $this->showPositionModal = true;
    }

    public function savePosition(OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);

        $validated = $this->validate([
            'pos_department_id' => ['required', 'exists:departments,id'],
            'pos_section_id' => ['nullable', 'exists:sections,id'],
            'pos_code' => ['required', 'string', 'max:40', Rule::unique('positions', 'code')->ignore($this->editingPositionId)],
            'pos_name' => ['required', 'string', 'max:120'],
            'pos_level' => ['required', 'integer', 'min:1', 'max:10'],
            'pos_job_family' => ['required', 'string', 'max:40'],
            'pos_description' => ['nullable', 'string', 'max:500'],
        ], [
            'pos_department_id.required' => 'Departemen wajib dipilih.',
            'pos_code.required' => 'Kode jabatan wajib diisi.',
            'pos_code.unique' => 'Kode jabatan sudah digunakan.',
            'pos_name.required' => 'Nama jabatan wajib diisi.',
            'pos_job_family.required' => 'Keluarga KPI wajib diisi.',
        ]);

        $pos = $this->editingPositionId ? Position::query()->findOrFail($this->editingPositionId) : null;

        $service->savePosition($pos, [
            'department_id' => $validated['pos_department_id'],
            'section_id' => $validated['pos_section_id'] ?: null,
            'code' => $validated['pos_code'],
            'name' => $validated['pos_name'],
            'level' => $validated['pos_level'],
            'job_family' => $validated['pos_job_family'],
            'description' => $validated['pos_description'] ?: null,
            'is_active' => $pos ? $pos->is_active : true,
        ]);

        $this->showPositionModal = false;
        $this->dispatch('toast', type: 'success', message: 'Data jabatan / posisi berhasil disimpan.');
    }

    public function togglePosition(int $id, OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $pos = Position::query()->findOrFail($id);

        try {
            $service->togglePositionStatus($pos, 'Perubahan status aktif jabatan oleh admin');
            $this->dispatch('toast', type: 'success', message: "Status jabatan {$pos->name} diperbarui.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first());
        }
    }

    // --- Work Location Actions ---
    public function openLocationModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $this->resetValidation();
        $this->editingLocationId = $id;

        if ($id) {
            $loc = WorkLocation::query()->findOrFail($id);
            $this->loc_code = $loc->code;
            $this->loc_name = $loc->name;
            $this->loc_city = (string) ($loc->city ?? '');
            $this->loc_address = (string) ($loc->address ?? '');
        } else {
            $this->reset(['loc_code', 'loc_name', 'loc_city', 'loc_address']);
        }

        $this->showLocationModal = true;
    }

    public function saveLocation(OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);

        $validated = $this->validate([
            'loc_code' => ['required', 'string', 'max:30', Rule::unique('work_locations', 'code')->ignore($this->editingLocationId)],
            'loc_name' => ['required', 'string', 'max:120'],
            'loc_city' => ['nullable', 'string', 'max:80'],
            'loc_address' => ['nullable', 'string', 'max:500'],
        ], [
            'loc_code.required' => 'Kode lokasi wajib diisi.',
            'loc_code.unique' => 'Kode lokasi sudah digunakan.',
            'loc_name.required' => 'Nama lokasi wajib diisi.',
        ]);

        $loc = $this->editingLocationId ? WorkLocation::query()->findOrFail($this->editingLocationId) : null;

        $service->saveWorkLocation($loc, [
            'code' => $validated['loc_code'],
            'name' => $validated['loc_name'],
            'city' => $validated['loc_city'] ?: null,
            'address' => $validated['loc_address'] ?: null,
            'is_active' => $loc ? $loc->is_active : true,
        ]);

        $this->showLocationModal = false;
        $this->dispatch('toast', type: 'success', message: 'Data lokasi kerja berhasil disimpan.');
    }

    public function toggleLocation(int $id, OrganizationService $service): void
    {
        abort_unless(Auth::user()?->can('organization.manage'), 403);
        $loc = WorkLocation::query()->findOrFail($id);

        try {
            $service->toggleWorkLocationStatus($loc, 'Perubahan status aktif lokasi kerja oleh admin');
            $this->dispatch('toast', type: 'success', message: "Status lokasi {$loc->name} diperbarui.");
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('toast', type: 'error', message: collect($e->errors())->flatten()->first());
        }
    }

    public function render(): View
    {
        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];
        $term = '%'.trim($this->search).'%';

        $allDepartments = Department::query()->orderBy('name')->get();

        $departments = in_array($this->activeTab, ['tree', 'departments'], true)
            ? Department::query()
                ->with($this->activeTab === 'tree' ? ['parent', 'sections.positions'] : ['parent'])
                ->withCount([
                    'sections',
                    'positions',
                    'employees as active_employees_count' => fn ($q) => $q->whereIn('employment_status', $activeStatuses),
                ])
                ->when($this->search !== '', fn ($q) => $q->where('name', 'ilike', $term)->orWhere('code', 'ilike', $term))
                ->orderByDesc('active_employees_count')
                ->orderBy('name')
                ->get()
            : collect();

        $sections = $this->activeTab === 'sections'
            ? Section::query()
                ->with('department')
                ->withCount([
                    'positions',
                    'employees as active_employees_count' => fn ($q) => $q->whereIn('employment_status', $activeStatuses),
                ])
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
                ->when($this->search !== '', fn ($q) => $q->where('name', 'ilike', $term)->orWhere('code', 'ilike', $term))
                ->orderBy('department_id')
                ->orderBy('name')
                ->get()
            : collect();

        $positions = $this->activeTab === 'positions'
            ? Position::query()
                ->with(['department', 'section'])
                ->withCount([
                    'employees as active_employees_count' => fn ($q) => $q->whereIn('employment_status', $activeStatuses),
                ])
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
                ->when($this->search !== '', fn ($q) => $q->where('name', 'ilike', $term)->orWhere('code', 'ilike', $term)->orWhere('job_family', 'ilike', $term))
                ->orderBy('department_id')
                ->orderBy('level')
                ->orderBy('name')
                ->get()
            : collect();

        $locations = $this->activeTab === 'locations'
            ? WorkLocation::query()
                ->withCount([
                    'employees as active_employees_count' => fn ($q) => $q->whereIn('employment_status', $activeStatuses),
                ])
                ->orderBy('code')
                ->get()
            : collect();

        $posFormSections = $this->pos_department_id !== ''
            ? Section::query()->where('department_id', (int) $this->pos_department_id)->orderBy('name')->get()
            : collect();

        $jobFamilies = [
            'cutting', 'sewing', 'finishing', 'packing', 'embroidery', 'printing',
            'warehouse', 'maintenance', 'ppic', 'sample_room', 'qa', 'qc', 'ie',
            'laundry', 'purchasing', 'engineering', 'utility', 'hrd', 'hse', 'administration',
        ];

        return view('livewire.organization.organization-manager', [
            'allDepartments' => $allDepartments,
            'departments' => $departments,
            'sections' => $sections,
            'positions' => $positions,
            'locations' => $locations,
            'posFormSections' => $posFormSections,
            'jobFamilies' => $jobFamilies,
            'stats' => [
                'departments' => Department::query()->where('is_active', true)->count(),
                'positions' => Position::query()->where('is_active', true)->count(),
                'active_employees' => \App\Modules\Employee\Models\Employee::query()->whereIn('employment_status', $activeStatuses)->count(),
            ],
        ])->layout('layouts.app', [
            'title' => 'Manajemen Organisasi',
            'breadcrumbs' => [
                ['label' => 'Organisasi & KPI'],
                ['label' => 'Struktur Organisasi'],
            ],
        ]);
    }
}
