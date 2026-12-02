<?php

namespace App\Livewire\Employees;

use App\Modules\Employee\Enums\ContractStatus;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeDocument;
use App\Modules\Employee\Services\EmployeeAccountService;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Reporting\Services\EmployeeDossierService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;

class EmployeeProfile extends Component
{
    use WithFileUploads;

    public ?Employee $employee = null;

    public string $activeTab = 'info';

    public string $lookupDate = '';

    public string $selectedPeriodId = '';

    // Movement modal
    public bool $showMovementModal = false;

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

    // Contract modal
    public bool $showContractModal = false;

    public string $contract_number = '';

    public string $contract_type = 'pkwt_2';

    public string $contract_start_date = '';

    public string $contract_end_date = '';

    public string $contract_status = 'active';

    public string $contract_notes = '';

    public $contract_file = null;

    // Document modal
    public bool $showDocumentModal = false;

    public string $doc_type = 'ktp';

    public string $doc_title = '';

    public string $doc_number = '';

    public string $doc_issued_date = '';

    public string $doc_expiry_date = '';

    public string $doc_notes = '';

    public $doc_file = null;

    // Delete document modal
    public bool $showDeleteDocModal = false;

    public ?int $deletingDocumentId = null;

    public string $delete_doc_reason = '';

    // Credentials / Auto-Password Dispatch Modal
    public bool $showCredentialsModal = false;

    public bool $send_credentials_email = true;

    /** @var array{nik_login: string, plain_password: string, email_sent: bool, recipient_email: ?string}|null */
    public ?array $generatedCredentials = null;

    public function mount(?Employee $employee = null): void
    {
        if ($employee && $employee->exists) {
            Gate::authorize('view', $employee);
            $this->employee = $employee;
        } else {
            $user = Auth::user();
            if ($user && $user->employee_id) {
                $ownEmployee = Employee::query()->findOrFail($user->employee_id);
                Gate::authorize('view', $ownEmployee);
                $this->employee = $ownEmployee;
            }
        }

        $this->lookupDate = now()->toDateString();
        $latestPeriod = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        if ($latestPeriod) {
            $this->selectedPeriodId = (string) $latestPeriod->id;
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['info', 'movements', 'contracts', 'documents', 'performance'], true)) {
            $this->activeTab = $tab;
        }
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

    public function openMovementModal(): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('recordMovement', $this->employee);

        $this->resetValidation();
        $this->movement_type = MovementType::MUTATION->value;
        $this->effective_date = now()->toDateString();
        $this->to_department_id = (string) $this->employee->department_id;
        $this->to_section_id = (string) ($this->employee->section_id ?? '');
        $this->to_position_id = (string) $this->employee->position_id;
        $this->to_work_location_id = (string) $this->employee->work_location_id;
        $this->to_employment_status = $this->employee->employment_status->value;
        $this->to_employment_type = $this->employee->employment_type->value;
        $this->to_supervisor_id = (string) ($this->employee->supervisor_id ?? '');
        $this->decree_number = '';
        $this->movement_reason = '';
        $this->showMovementModal = true;
    }

    public function saveMovement(EmployeeService $employeeService): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('recordMovement', $this->employee);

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
            'movement_reason.required' => 'Alasan mutasi wajib diisi.',
        ]);

        $employeeService->recordMovement($this->employee, [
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

        $this->employee = $this->employee->fresh();
        $this->showMovementModal = false;
        $this->activeTab = 'movements';
        $this->dispatch('toast', type: 'success', message: 'Mutasi jabatan berhasil dicatat ke Employment History.');
    }

    public function openContractModal(): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('manageContracts', $this->employee);

        $this->resetValidation();
        $nextNumber = $this->employee->contracts()->count() + 1;
        $this->contract_number = sprintf('CTR-%s-%02d', $this->employee->employee_code, $nextNumber);
        $this->contract_type = ContractType::PKWT_2->value;
        $this->contract_start_date = now()->toDateString();
        $this->contract_end_date = now()->addYear()->subDay()->toDateString();
        $this->contract_status = ContractStatus::ACTIVE->value;
        $this->contract_notes = '';
        $this->contract_file = null;
        $this->showContractModal = true;
    }

    public function saveContract(EmployeeService $employeeService): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('manageContracts', $this->employee);

        $validated = $this->validate([
            'contract_number' => ['required', 'string', 'max:60', 'unique:employee_contracts,contract_number'],
            'contract_type' => ['required', Rule::enum(ContractType::class)],
            'contract_start_date' => ['required', 'date'],
            'contract_end_date' => ['nullable', 'date', 'after_or_equal:contract_start_date'],
            'contract_status' => ['required', Rule::enum(ContractStatus::class)],
            'contract_notes' => ['nullable', 'string', 'max:1000'],
            'contract_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'contract_number.required' => 'Nomor kontrak wajib diisi.',
            'contract_number.unique' => 'Nomor kontrak sudah terdaftar.',
            'contract_start_date.required' => 'Tanggal mulai kontrak wajib diisi.',
            'contract_end_date.after_or_equal' => 'Tanggal akhir kontrak tidak valid.',
        ]);

        $employeeService->addContract($this->employee, [
            'contract_number' => $validated['contract_number'],
            'contract_type' => $validated['contract_type'],
            'start_date' => $validated['contract_start_date'],
            'end_date' => $validated['contract_end_date'] ?: null,
            'status' => $validated['contract_status'],
            'notes' => $validated['contract_notes'] ?: null,
        ], $this->contract_file);

        $this->employee = $this->employee->fresh();
        $this->showContractModal = false;
        $this->activeTab = 'contracts';
        $this->dispatch('toast', type: 'success', message: 'Kontrak kerja berhasil ditambahkan dan disinkronkan.');
    }

    public function openDocumentModal(): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('manageDocuments', $this->employee);

        $this->resetValidation();
        $this->reset(['doc_title', 'doc_number', 'doc_issued_date', 'doc_expiry_date', 'doc_notes', 'doc_file']);
        $this->doc_type = DocumentType::KTP->value;
        $this->showDocumentModal = true;
    }

    public function saveDocument(EmployeeService $employeeService): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('manageDocuments', $this->employee);

        $validated = $this->validate([
            'doc_type' => ['required', Rule::enum(DocumentType::class)],
            'doc_title' => ['required', 'string', 'max:150'],
            'doc_number' => ['nullable', 'string', 'max:80'],
            'doc_issued_date' => ['nullable', 'date'],
            'doc_expiry_date' => ['nullable', 'date', 'after_or_equal:doc_issued_date'],
            'doc_notes' => ['nullable', 'string', 'max:500'],
            'doc_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'doc_title.required' => 'Judul dokumen wajib diisi.',
            'doc_file.required' => 'Berkas dokumen wajib dipilih.',
            'doc_file.mimes' => 'Format berkas harus PDF, JPG, PNG, atau WEBP.',
            'doc_file.max' => 'Ukuran maksimal berkas adalah 5 MB.',
        ]);

        $employeeService->uploadDocument($this->employee, [
            'document_type' => $validated['doc_type'],
            'title' => $validated['doc_title'],
            'document_number' => $validated['doc_number'] ?: null,
            'issued_date' => $validated['doc_issued_date'] ?: null,
            'expiry_date' => $validated['doc_expiry_date'] ?: null,
            'notes' => $validated['doc_notes'] ?: null,
        ], $this->doc_file);

        $this->showDocumentModal = false;
        $this->activeTab = 'documents';
        $this->dispatch('toast', type: 'success', message: 'Dokumen karyawan berhasil diunggah.');
    }

    public function confirmDeleteDocument(int $documentId): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('manageDocuments', $this->employee);

        $this->resetValidation();
        $this->deletingDocumentId = $documentId;
        $this->delete_doc_reason = '';
        $this->showDeleteDocModal = true;
    }

    public function deleteDocument(EmployeeService $employeeService): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('manageDocuments', $this->employee);

        $this->validate([
            'delete_doc_reason' => ['required', 'string', 'min:5', 'max:300'],
        ], [
            'delete_doc_reason.required' => 'Alasan penghapusan dokumen wajib diisi untuk audit trail.',
        ]);

        $document = EmployeeDocument::query()
            ->where('employee_id', $this->employee->id)
            ->findOrFail($this->deletingDocumentId);

        $employeeService->deleteDocument($document, $this->delete_doc_reason);

        $this->showDeleteDocModal = false;
        $this->deletingDocumentId = null;
        $this->dispatch('toast', type: 'success', message: 'Dokumen berhasil dihapus dan dicatat di Audit Trail.');
    }

    public function openCredentialsModal(): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('update', $this->employee);

        $this->resetValidation();
        $this->generatedCredentials = null;
        $this->send_credentials_email = ! empty($this->employee->email);
        $this->showCredentialsModal = true;
    }

    public function sendAutoGeneratedPassword(EmployeeAccountService $accountService): void
    {
        abort_unless($this->employee, 404);
        Gate::authorize('update', $this->employee);

        $result = $accountService->provisionAndSendCredentials(
            $this->employee,
            $this->send_credentials_email
        );

        $this->generatedCredentials = [
            'nik_login' => $result['nik_login'],
            'plain_password' => $result['plain_password'],
            'email_sent' => $result['email_sent'],
            'recipient_email' => $result['recipient_email'],
        ];

        $this->employee = $this->employee->fresh('user');

        $this->dispatch(
            'toast',
            type: 'success',
            message: $result['email_sent']
                ? "Kata sandi otomatis berhasil dibuat dan dikirim ke {$result['recipient_email']}."
                : "Akun login NIK {$result['nik_login']} berhasil dibuat dengan kata sandi otomatis."
        );
    }

    public function render(EmployeeDossierService $dossierService): View
    {
        if (! $this->employee) {
            return view('livewire.employees.employee-profile', [
                'employee' => null,
                'periods' => collect(),
                'dossier' => null,
                'historicalAssignment' => null,
                'departments' => collect(),
                'workLocations' => collect(),
                'movementSections' => collect(),
                'movementPositions' => collect(),
                'supervisors' => collect(),
                'employmentTypes' => EmploymentType::cases(),
                'employmentStatuses' => EmploymentStatus::cases(),
                'movementTypes' => [],
                'contractTypes' => ContractType::cases(),
                'contractStatuses' => ContractStatus::cases(),
                'documentTypes' => DocumentType::cases(),
            ])->layout('layouts.app', [
                'title' => 'Profil Karyawan',
                'breadcrumbs' => [['label' => 'Profil Saya']],
            ]);
        }

        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->get();
        $selectedPeriod = $this->selectedPeriodId !== ''
            ? $periods->firstWhere('id', (int) $this->selectedPeriodId)
            : $periods->first();

        $dossier = $dossierService->build($this->employee, $selectedPeriod);
        $employee = $dossier['employee'];

        $historicalAssignment = $this->lookupDate !== ''
            ? $employee->assignmentAt($this->lookupDate)
            : null;

        $departments = Department::query()->where('is_active', true)->orderBy('name')->get();
        $workLocations = WorkLocation::query()->where('is_active', true)->orderBy('name')->get();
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
        $supervisors = $this->showMovementModal
            ? Employee::query()
                ->where('id', '!=', $employee->id)
                ->where('employment_status', EmploymentStatus::ACTIVE->value)
                ->orderBy('full_name')
                ->limit(300)
                ->get(['id', 'employee_code', 'full_name'])
            : collect();

        $isSelfRoute = request()->routeIs('my-profile');

        return view('livewire.employees.employee-profile', [
            'employee' => $employee,
            'periods' => $periods,
            'dossier' => $dossier,
            'historicalAssignment' => $historicalAssignment,
            'departments' => $departments,
            'workLocations' => $workLocations,
            'movementSections' => $movementSections,
            'movementPositions' => $movementPositions,
            'supervisors' => $supervisors,
            'employmentTypes' => EmploymentType::cases(),
            'employmentStatuses' => EmploymentStatus::cases(),
            'movementTypes' => array_values(array_filter(MovementType::cases(), static fn (MovementType $m): bool => $m !== MovementType::HIRING)),
            'contractTypes' => ContractType::cases(),
            'contractStatuses' => ContractStatus::cases(),
            'documentTypes' => DocumentType::cases(),
        ])->layout('layouts.app', [
            'title' => $employee->full_name,
            'breadcrumbs' => $isSelfRoute
                ? [['label' => 'Profil & Histori Saya']]
                : [
                    ['label' => 'Master Karyawan', 'url' => route('employees.index')],
                    ['label' => $employee->full_name],
                ],
        ]);
    }
}
