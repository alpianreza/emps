<?php

namespace App\Livewire\FiveS;

use App\Livewire\Concerns\HasEmployeePicker;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Enums\FindingStatus;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\AuditFinding;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\FiveS\Services\FiveSService;
use App\Modules\Hse\Enums\AttributionScope;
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

class FiveSAssessmentCenter extends Component
{
    use HasEmployeePicker;
    use WithFileUploads;
    use WithPagination;

    public string $activeTab = 'scores';

    public string $selectedMonth = '2026-11';

    public string $search = '';

    public string $filterSectionId = '';

    public string $filterScope = '';

    public string $filterFindingStatus = '';

    // Breakdown Drawer
    public ?int $detailEmployeeId = null;

    // Record 5S Audit Modal
    public bool $showAuditModal = false;

    public string $aud_scope = 'individual';

    public string $aud_employee_id = '';

    public string $aud_location_id = '';

    public string $aud_department_id = '';

    public string $aud_section_id = '';

    public string $aud_date = '';

    /** @var array<string, array<string, bool>> */
    public array $aud_checklist = [];

    public string $aud_findings_summary = '';

    public string $aud_finding_pillar = 'seiton';

    public string $aud_finding_desc = '';

    public string $aud_finding_action = '';

    public string $aud_finding_due = '';

    public $aud_evidence_file = null;

    // Update Finding Modal
    public bool $showFindingModal = false;

    public ?int $updatingFindingId = null;

    public string $updatingFindingSummary = '';

    public string $find_status = 'closed';

    public string $find_notes = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('five-s.view'), 403);
        $this->resetChecklist();
    }

    private function resetChecklist(): void
    {
        $this->aud_checklist = [];
        foreach (FiveSPillar::cases() as $pillar) {
            foreach (array_keys($pillar->checklistItems()) as $k) {
                $this->aud_checklist[$pillar->value][$k] = true;
            }
        }
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['scores', 'audits', 'findings'], true)) {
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

    public function updatingFilterFindingStatus(): void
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

    // --- Record 5S Audit ---
    public function openAuditModal(): void
    {
        abort_unless(Auth::user()?->can('five-s.manage'), 403);
        $this->resetValidation();
        $this->reset([
            'aud_employee_id', 'aud_findings_summary', 'aud_finding_desc',
            'aud_finding_action', 'aud_finding_due', 'aud_evidence_file',
        ]);
        $this->resetEmployeePicker();
        $this->aud_scope = AttributionScope::INDIVIDUAL->value;
        $this->aud_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->aud_location_id = (string) (WorkLocation::query()->where('code', 'PLANT-01')->value('id') ?? WorkLocation::query()->where('is_active', true)->value('id') ?? '');
        $this->aud_department_id = (string) (Department::query()->where('is_active', true)->orderBy('name')->value('id') ?? '');
        $this->aud_section_id = '';
        $this->aud_finding_pillar = FiveSPillar::SEITON->value;
        $this->resetChecklist();
        $this->showAuditModal = true;
    }

    public function saveAudit(FiveSService $fiveSService): void
    {
        abort_unless(Auth::user()?->can('five-s.manage'), 403);

        $rules = [
            'aud_scope' => ['required', Rule::enum(AttributionScope::class)],
            'aud_date' => ['required', 'date'],
            'aud_findings_summary' => ['nullable', 'string', 'max:1000'],
            'aud_finding_desc' => ['nullable', 'string', 'max:1000'],
            'aud_finding_action' => ['nullable', 'string', 'max:1000'],
            'aud_finding_due' => ['nullable', 'date'],
            'aud_evidence_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ];

        if ($this->aud_scope === AttributionScope::INDIVIDUAL->value) {
            $this->resolveEmployeeFromPickerQuery('aud_employee_id');
            $rules['aud_employee_id'] = ['required', 'exists:employees,id'];
        } else {
            $rules['aud_location_id'] = ['required', 'exists:work_locations,id'];
            $rules['aud_department_id'] = ['required', 'exists:departments,id'];
        }

        $validated = $this->validate($rules, [
            'aud_employee_id.required' => 'Karyawan wajib dipilih untuk audit 5R atribusi individu.',
        ]);

        $findings = [];
        if (trim((string) $this->aud_finding_desc) !== '') {
            $findings[] = [
                'pillar' => $this->aud_finding_pillar,
                'finding_description' => $this->aud_finding_desc,
                'corrective_action' => $this->aud_finding_action ?: 'Tindak lanjut perbaikan 5R sesuai standar.',
                'due_date' => $this->aud_finding_due ?: null,
            ];
        }

        $checklist = [];
        foreach (FiveSPillar::cases() as $pillar) {
            foreach (array_keys($pillar->checklistItems()) as $itemKey) {
                $checklist[$pillar->value][$itemKey] = (bool) ($this->aud_checklist[$pillar->value][$itemKey] ?? false);
            }
        }

        $isIndividual = $this->aud_scope === AttributionScope::INDIVIDUAL->value;

        $audit = $fiveSService->recordAudit([
            'attribution_scope' => $validated['aud_scope'],
            'employee_id' => $isIndividual ? (int) $validated['aud_employee_id'] : null,
            'work_location_id' => $isIndividual ? null : ($this->aud_location_id !== '' ? (int) $this->aud_location_id : null),
            'department_id' => $isIndividual ? null : ($this->aud_department_id !== '' ? (int) $this->aud_department_id : null),
            'section_id' => $isIndividual ? null : ($this->aud_section_id !== '' ? (int) $this->aud_section_id : null),
            'audit_date' => $validated['aud_date'],
            'findings_summary' => $validated['aud_findings_summary'] ?: null,
        ], $checklist, $findings, $this->aud_evidence_file);

        $this->showAuditModal = false;
        $this->dispatch('toast', type: 'success', message: "Audit 5R berhasil dicatat otomatis (Skor checklist: {$audit->total_score}).");
    }

    // --- Update Audit Finding Status ---
    public function openFindingModal(int $findingId): void
    {
        abort_unless(Auth::user()?->can('five-s.manage'), 403);
        $finding = AuditFinding::query()->with(['employee', 'audit.department'])->findOrFail($findingId);
        $this->resetValidation();
        $this->updatingFindingId = $finding->id;
        $target = $finding->employee ? "{$finding->employee->full_name} ({$finding->employee->employee_code})" : "Area {$finding->audit->department->name}";
        $this->updatingFindingSummary = "{$target} · {$finding->pillar->label()}";
        $this->find_status = FindingStatus::CLOSED->value;
        $this->find_notes = (string) $finding->corrective_action;
        $this->showFindingModal = true;
    }

    public function saveFindingStatus(FiveSService $fiveSService): void
    {
        abort_unless(Auth::user()?->can('five-s.manage'), 403);

        $validated = $this->validate([
            'find_status' => ['required', Rule::enum(FindingStatus::class)],
            'find_notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'find_notes.required' => 'Catatan tindak lanjut perbaikan wajib diisi.',
        ]);

        $finding = AuditFinding::query()->findOrFail($this->updatingFindingId);
        $fiveSService->updateFindingStatus($finding, FindingStatus::from($validated['find_status']), $validated['find_notes']);

        $this->showFindingModal = false;
        $this->dispatch('toast', type: 'success', message: 'Status temuan audit 5R berhasil diperbarui.');
    }

    public function render(FiveSScoringService $scoringService): View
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

        $idsWithFiveS = FiveSAudit::query()
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereNotNull('employee_id')
            ->whereDate('audit_date', '>=', $startStr)
            ->whereDate('audit_date', '<=', $endStr)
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

        if (! empty($idsWithFiveS)) {
            $withDataEmployees = (clone $baseEmpQuery)
                ->whereIn('id', $idsWithFiveS)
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
        $avgFiveSScore = $completeCount > 0 ? bcdiv($scoreSum, (string) $completeCount, 2) : null;

        $evaluatedRows = [];
        $employeesPaginator = null;
        if ($this->activeTab === 'scores') {
            $orderedQuery = clone $baseEmpQuery;
            if (! empty($idsWithFiveS)) {
                $idList = implode(',', $idsWithFiveS);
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

        $pickerOpen = $this->showAuditModal && $this->aud_scope === AttributionScope::INDIVIDUAL->value;
        $pickerSuggestions = $this->searchEmployeesForPicker($pickerOpen, $this->aud_employee_id);
        $pickerSelectedLabel = $this->resolvePickerDisplayLabel($this->aud_employee_id);

        $openFindingsCount = AuditFinding::query()
            ->whereIn('status', [FindingStatus::OPEN->value, FindingStatus::IN_PROGRESS->value])
            ->count();

        $areaAuditsCount = FiveSAudit::query()
            ->where('attribution_scope', AttributionScope::AREA_ONLY->value)
            ->whereDate('audit_date', '>=', $periodStart->toDateString())
            ->whereDate('audit_date', '<=', $periodEnd->toDateString())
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

        $audits = $this->activeTab === 'audits'
            ? FiveSAudit::query()
                ->with(['employee.section', 'department', 'section', 'workLocation', 'auditor'])
                ->whereDate('audit_date', '>=', $periodStart->toDateString())
                ->whereDate('audit_date', '<=', $periodEnd->toDateString())
                ->when($this->filterScope !== '', fn ($q) => $q->where('attribution_scope', $this->filterScope))
                ->when($this->search !== '', function ($q) use ($term): void {
                    $q->where(function ($sub) use ($term): void {
                        $sub->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term))
                            ->orWhere('findings_summary', 'ilike', $term);
                    });
                })
                ->orderByDesc('audit_date')
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        $findingsList = $this->activeTab === 'findings'
            ? AuditFinding::query()
                ->with(['employee.section', 'audit.department', 'audit.section', 'closedByUser'])
                ->when($this->filterFindingStatus !== '', fn ($q) => $q->where('status', $this->filterFindingStatus))
                ->when($this->search !== '', function ($q) use ($term): void {
                    $q->where(function ($sub) use ($term): void {
                        $sub->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term))
                            ->orWhere('finding_description', 'ilike', $term);
                    });
                })
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        return view('livewire.five-s.five-s-assessment-center', [
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgFiveSScore' => $avgFiveSScore,
            'openFindingsCount' => $openFindingsCount,
            'areaAuditsCount' => $areaAuditsCount,
            'detailRow' => $detailRow,
            'audits' => $audits,
            'findingsList' => $findingsList,
            'prodSections' => $prodSections,
            'pickerSuggestions' => $pickerSuggestions,
            'pickerSelectedLabel' => $pickerSelectedLabel,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'workLocations' => WorkLocation::query()->where('is_active', true)->orderBy('name')->get(),
            'pillars' => FiveSPillar::cases(),
            'scopes' => AttributionScope::cases(),
            'findingStatuses' => FindingStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'Audit 5R (Ringkas–Rajin)',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'Audit 5R'],
            ],
        ]);
    }
}
