<?php

namespace App\Livewire\Hse;

use App\Livewire\Concerns\HasEmployeePicker;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\InspectionStatus;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Enums\ViolationType;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Hse\Services\HseService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class HseAssessmentCenter extends Component
{
    use HasEmployeePicker;
    use WithFileUploads;
    use WithPagination;

    public string $activeTab = 'scores';

    public string $selectedMonth = '2026-11';

    public string $search = '';

    public string $filterSectionId = '';

    public string $filterScope = '';

    public string $filterViolationStatus = '';

    // Breakdown Drawer
    public ?int $detailEmployeeId = null;

    // Inspection Modal
    public bool $showInspectionModal = false;

    public string $insp_scope = 'individual';

    public string $insp_employee_id = '';

    public string $insp_location_id = '';

    public string $insp_department_id = '';

    public string $insp_section_id = '';

    public string $insp_date = '';

    public bool $insp_ppe_compliant = true;

    public bool $insp_sop_compliant = true;

    public string $insp_hazard_reported = '0';

    /** @var array<string, bool> */
    public array $insp_checklist = [];

    public string $insp_findings = '';

    public string $insp_corrective_action = '';

    public $insp_evidence_file = null;

    // Violation Modal
    public bool $showViolationModal = false;

    public string $vio_employee_id = '';

    public string $vio_date = '';

    public string $vio_type = 'ppe';

    public string $vio_severity = 'minor';

    public string $vio_description = '';

    public string $vio_corrective_action = '';

    public bool $vio_auto_verify = true;

    public $vio_evidence_file = null;

    // Review Violation Modal
    public bool $showReviewModal = false;

    public ?int $reviewingViolationId = null;

    public string $reviewingSummary = '';

    public string $rev_status = 'verified';

    public string $rev_notes = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('hse.view'), 403);
        $this->resetChecklist();
    }

    private function resetChecklist(): void
    {
        $this->insp_checklist = [];
        foreach (array_keys(HseService::STANDARD_CHECKLIST) as $key) {
            $this->insp_checklist[$key] = true;
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['scores', 'inspections', 'violations'], true)) {
            $this->activeTab = $tab;
            $this->resetPage();
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterSectionId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterScope(): void
    {
        $this->resetPage();
    }

    public function updatingFilterViolationStatus(): void
    {
        $this->resetPage();
    }

    public function updatingSelectedMonth(): void
    {
        $this->resetPage();
    }

    public function openDetail(int $employeeId): void
    {
        $this->detailEmployeeId = $employeeId;
    }

    public function closeDetail(): void
    {
        $this->detailEmployeeId = null;
    }

    // --- Record HSE Inspection ---
    public function openInspectionModal(): void
    {
        abort_unless(Auth::user()?->can('hse.manage'), 403);
        $this->resetValidation();
        $this->reset([
            'insp_employee_id', 'insp_findings', 'insp_corrective_action', 'insp_evidence_file',
        ]);
        $this->resetEmployeePicker();
        $this->insp_scope = AttributionScope::INDIVIDUAL->value;
        $this->insp_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->insp_location_id = (string) (WorkLocation::query()->where('code', 'PLANT-01')->value('id') ?? WorkLocation::query()->where('is_active', true)->value('id') ?? '');
        $this->insp_department_id = (string) (Department::query()->where('is_active', true)->orderBy('name')->value('id') ?? '');
        $this->insp_section_id = '';
        $this->insp_ppe_compliant = true;
        $this->insp_sop_compliant = true;
        $this->insp_hazard_reported = '0';
        $this->resetChecklist();
        $this->showInspectionModal = true;
    }

    public function saveInspection(HseService $hseService): void
    {
        abort_unless(Auth::user()?->can('hse.manage'), 403);

        $rules = [
            'insp_scope' => ['required', Rule::enum(AttributionScope::class)],
            'insp_date' => ['required', 'date'],
            'insp_hazard_reported' => ['required', 'integer', 'min:0', 'max:20'],
            'insp_findings' => ['nullable', 'string', 'max:1000'],
            'insp_corrective_action' => ['nullable', 'string', 'max:1000'],
            'insp_evidence_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ];

        if ($this->insp_scope === AttributionScope::INDIVIDUAL->value) {
            $this->resolveEmployeeFromPickerQuery('insp_employee_id');
            $rules['insp_employee_id'] = ['required', 'exists:employees,id'];
        } else {
            $rules['insp_location_id'] = ['required', 'exists:work_locations,id'];
            $rules['insp_department_id'] = ['required', 'exists:departments,id'];
            $rules['insp_section_id'] = ['nullable', 'exists:sections,id'];
        }

        $validated = $this->validate($rules, [
            'insp_employee_id.required' => 'Karyawan wajib dipilih untuk inspeksi atribusi individu.',
            'insp_location_id.required' => 'Lokasi kerja wajib dipilih untuk audit area.',
            'insp_department_id.required' => 'Departemen wajib dipilih untuk audit area.',
        ]);

        $checklist = [];
        foreach (array_keys(HseService::STANDARD_CHECKLIST) as $key) {
            $checklist[$key] = (bool) ($this->insp_checklist[$key] ?? false);
        }
        $checklist['ppe_worn'] = (bool) $this->insp_ppe_compliant;
        $checklist['safety_sop'] = (bool) $this->insp_sop_compliant;

        $isIndividual = $this->insp_scope === AttributionScope::INDIVIDUAL->value;

        $hseService->recordInspection([
            'attribution_scope' => $validated['insp_scope'],
            'employee_id' => $isIndividual ? (int) $validated['insp_employee_id'] : null,
            'work_location_id' => $isIndividual ? null : ($this->insp_location_id !== '' ? (int) $this->insp_location_id : null),
            'department_id' => $isIndividual ? null : ($this->insp_department_id !== '' ? (int) $this->insp_department_id : null),
            'section_id' => $isIndividual ? null : ($this->insp_section_id !== '' ? (int) $this->insp_section_id : null),
            'inspection_date' => $validated['insp_date'],
            'ppe_compliant' => $checklist['ppe_worn'],
            'safety_sop_compliant' => $checklist['safety_sop'],
            'hazard_reported_count' => (int) $validated['insp_hazard_reported'],
            'findings' => $validated['insp_findings'] ?: null,
            'corrective_action' => $validated['insp_corrective_action'] ?: null,
            'status' => ! empty($validated['insp_findings']) ? InspectionStatus::OPEN : InspectionStatus::CLOSED,
        ], $checklist, $this->insp_evidence_file);

        $this->showInspectionModal = false;
        $label = $this->insp_scope === AttributionScope::INDIVIDUAL->value ? 'inspeksi individu' : 'audit area (0 penalti individu)';
        $this->dispatch('toast', type: 'success', message: "Catatan HSE ({$label}) berhasil disimpan.");
    }

    // --- Record Safety Violation ---
    public function openViolationModal(): void
    {
        abort_unless(Auth::user()?->can('hse.manage'), 403);
        $this->resetValidation();
        $this->reset(['vio_employee_id', 'vio_description', 'vio_corrective_action', 'vio_evidence_file']);
        $this->resetEmployeePicker();
        $this->vio_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->vio_type = ViolationType::PPE->value;
        $this->vio_severity = ViolationSeverity::MINOR->value;
        $this->vio_auto_verify = true;
        $this->showViolationModal = true;
    }

    public function saveViolation(HseService $hseService): void
    {
        abort_unless(Auth::user()?->can('hse.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('vio_employee_id');

        $validated = $this->validate([
            'vio_employee_id' => ['required', 'exists:employees,id'],
            'vio_date' => ['required', 'date'],
            'vio_type' => ['required', Rule::enum(ViolationType::class)],
            'vio_severity' => ['required', Rule::enum(ViolationSeverity::class)],
            'vio_description' => ['required', 'string', 'min:5', 'max:1000'],
            'vio_corrective_action' => ['nullable', 'string', 'max:1000'],
            'vio_evidence_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'vio_employee_id.required' => 'Karyawan wajib dipilih.',
            'vio_description.required' => 'Uraian pelanggaran K3 wajib diisi.',
        ]);

        $emp = Employee::query()->findOrFail((int) $validated['vio_employee_id']);
        $hseService->recordViolation($emp, [
            'violation_date' => $validated['vio_date'],
            'violation_type' => $validated['vio_type'],
            'severity' => $validated['vio_severity'],
            'description' => $validated['vio_description'],
            'corrective_action' => $validated['vio_corrective_action'] ?: null,
        ], $this->vio_evidence_file, $this->vio_auto_verify);

        $this->showViolationModal = false;
        $this->dispatch('toast', type: 'success', message: "Pelanggaran K3 untuk {$emp->full_name} berhasil dicatat.");
    }

    // --- Review / Verify / Dismiss Violation ---
    public function openReviewModal(int $violationId): void
    {
        abort_unless(Auth::user()?->can('hse.manage'), 403);
        $vio = SafetyViolation::query()->with('employee')->findOrFail($violationId);
        $this->resetValidation();
        $this->reviewingViolationId = $vio->id;
        $this->reviewingSummary = "{$vio->employee->full_name} ({$vio->employee->employee_code}) · {$vio->violation_type->label()} · {$vio->severity->label()}";
        $this->rev_status = $vio->status === ViolationStatus::VERIFIED ? ViolationStatus::DISMISSED->value : ViolationStatus::VERIFIED->value;
        $this->rev_notes = '';
        $this->showReviewModal = true;
    }

    public function submitReview(HseService $hseService): void
    {
        abort_unless(Auth::user()?->can('hse.manage'), 403);

        $validated = $this->validate([
            'rev_status' => ['required', Rule::in([ViolationStatus::VERIFIED->value, ViolationStatus::DISMISSED->value])],
            'rev_notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'rev_notes.required' => 'Catatan alasan verifikasi/pembatalan wajib diisi untuk jejak audit.',
        ]);

        $vio = SafetyViolation::query()->findOrFail($this->reviewingViolationId);
        $decision = ViolationStatus::from($validated['rev_status']);
        $hseService->reviewViolation($vio, $decision, $validated['rev_notes']);

        $this->showReviewModal = false;
        $this->dispatch('toast', type: 'success', message: "Status pelanggaran K3 diperbarui menjadi {$decision->label()}.");
    }

    public function render(HseScoringService $scoringService): View
    {
        $dt = Carbon::createFromFormat('Y-m', $this->selectedMonth) ?: now();
        $periodStart = Carbon::createFromDate($dt->year, $dt->month, 1)->startOfDay();
        $periodEnd = $periodStart->copy()->endOfMonth()->startOfDay();
        $term = '%'.trim($this->search).'%';

        $prodDept = Department::query()->where('code', 'PROD')->first();
        $prodSections = $prodDept
            ? Section::query()->where('department_id', $prodDept->id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];
        $startStr = $periodStart->toDateString();
        $endStr = $periodEnd->toDateString();

        $idsWithHse = SafetyInspection::query()
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereNotNull('employee_id')
            ->whereDate('inspection_date', '>=', $startStr)
            ->whereDate('inspection_date', '<=', $endStr)
            ->distinct()
            ->pluck('employee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $baseEmpQuery = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($this->filterSectionId !== '', fn ($q) => $q->where('section_id', (int) $this->filterSectionId))
            ->when($this->search !== '', function ($q) use ($term): void {
                $q->where(function ($sub) use ($term): void {
                    $sub->where('full_name', 'ilike', $term)
                        ->orWhere('employee_code', 'ilike', $term);
                });
            });

        $totalProdCount = (clone $baseEmpQuery)->count();

        $completeCount = 0;
        $scoreSum = '0.00';
        $evalCache = [];

        if (! empty($idsWithHse)) {
            $withDataEmployees = (clone $baseEmpQuery)
                ->whereIn('id', $idsWithHse)
                ->orderBy('employee_code')
                ->limit(250)
                ->get();

            foreach ($withDataEmployees as $emp) {
                $ev = $scoringService->evaluate($emp, $periodStart, $periodEnd);
                $evalCache[$emp->id] = $ev;
                if ($ev['is_complete'] && $ev['total_score'] !== null) {
                    $completeCount++;
                    $scoreSum = bcadd($scoreSum, $ev['total_score'], 4);
                }
            }
        }

        $pendingCount = max(0, $totalProdCount - $completeCount);
        $avgHseScore = $completeCount > 0 ? bcdiv($scoreSum, (string) $completeCount, 2) : null;

        $evaluatedRows = [];
        $employeesPaginator = null;
        if ($this->activeTab === 'scores') {
            $orderedQuery = clone $baseEmpQuery;
            if (! empty($idsWithHse)) {
                $idList = implode(',', $idsWithHse);
                $orderedQuery->orderByRaw("CASE WHEN id IN ({$idList}) THEN 0 ELSE 1 END");
            }
            $employeesPaginator = $orderedQuery->orderBy('employee_code')->paginate(15, ['*'], 'scoresPage');

            foreach ($employeesPaginator->items() as $emp) {
                $evaluatedRows[] = [
                    'employee' => $emp,
                    'evaluation' => $evalCache[$emp->id] ?? $scoringService->evaluate($emp, $periodStart, $periodEnd),
                ];
            }
        }

        $pickerOpen = ($this->showInspectionModal && $this->insp_scope === AttributionScope::INDIVIDUAL->value)
            || $this->showViolationModal;
        $pickerSelectedId = $this->showInspectionModal
            ? $this->insp_employee_id
            : ($this->showViolationModal ? $this->vio_employee_id : '');
        $pickerSuggestions = $this->searchEmployeesForPicker($pickerOpen, $pickerSelectedId);
        $pickerSelectedLabel = $this->resolvePickerDisplayLabel($pickerSelectedId);

        $verifiedViolationsCount = SafetyViolation::query()
            ->where('status', ViolationStatus::VERIFIED->value)
            ->whereDate('violation_date', '>=', $periodStart->toDateString())
            ->whereDate('violation_date', '<=', $periodEnd->toDateString())
            ->count();

        $areaInspectionsCount = SafetyInspection::query()
            ->where('attribution_scope', AttributionScope::AREA_ONLY->value)
            ->whereDate('inspection_date', '>=', $periodStart->toDateString())
            ->whereDate('inspection_date', '<=', $periodEnd->toDateString())
            ->count();

        $detailRow = null;
        if ($this->detailEmployeeId) {
            $detailEmp = Employee::query()->with(['department', 'section', 'position'])->find($this->detailEmployeeId);
            if ($detailEmp) {
                $detailRow = [
                    'employee' => $detailEmp,
                    'evaluation' => $scoringService->evaluate($detailEmp, $periodStart, $periodEnd),
                ];
            }
        }

        $inspections = $this->activeTab === 'inspections'
            ? SafetyInspection::query()
                ->with(['employee.section', 'department', 'section', 'workLocation', 'inspector'])
                ->whereDate('inspection_date', '>=', $periodStart->toDateString())
                ->whereDate('inspection_date', '<=', $periodEnd->toDateString())
                ->when($this->filterScope !== '', fn ($q) => $q->where('attribution_scope', $this->filterScope))
                ->when($this->search !== '', function ($q) use ($term): void {
                    $q->where(function ($sub) use ($term): void {
                        $sub->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term))
                            ->orWhere('findings', 'ilike', $term);
                    });
                })
                ->orderByDesc('inspection_date')
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        $violations = $this->activeTab === 'violations'
            ? SafetyViolation::query()
                ->with(['employee.section', 'reportedByUser', 'verifiedByUser'])
                ->whereDate('violation_date', '>=', $periodStart->toDateString())
                ->whereDate('violation_date', '<=', $periodEnd->toDateString())
                ->when($this->filterViolationStatus !== '', fn ($q) => $q->where('status', $this->filterViolationStatus))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('violation_date')
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        return view('livewire.hse.hse-assessment-center', [
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgHseScore' => $avgHseScore,
            'verifiedViolationsCount' => $verifiedViolationsCount,
            'areaInspectionsCount' => $areaInspectionsCount,
            'detailRow' => $detailRow,
            'inspections' => $inspections,
            'violations' => $violations,
            'prodSections' => $prodSections,
            'pickerSuggestions' => $pickerSuggestions,
            'pickerSelectedLabel' => $pickerSelectedLabel,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'workLocations' => WorkLocation::query()->where('is_active', true)->orderBy('name')->get(),
            'checklistDefs' => HseService::STANDARD_CHECKLIST,
            'scopes' => AttributionScope::cases(),
            'violationTypes' => ViolationType::cases(),
            'violationSeverities' => ViolationSeverity::cases(),
            'violationStatuses' => ViolationStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'Penilaian K3 / HSE',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'Penilaian K3 / HSE'],
            ],
        ]);
    }
}
