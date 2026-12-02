<?php

namespace App\Livewire\Ie;

use App\Livewire\Concerns\HasEmployeePicker;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Ie\Enums\SkillLevel;
use App\Modules\Ie\Enums\SkillType;
use App\Modules\Ie\Enums\VerificationStatus;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\EmployeeSkill;
use App\Modules\Ie\Models\SkillAssessment;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Ie\Models\SmvStandard;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Ie\Services\IeService;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Models\ProductionOperation;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class IeAssessmentCenter extends Component
{
    use HasEmployeePicker;
    use WithFileUploads;
    use WithPagination;

    public string $activeTab = 'scores';

    public string $selectedMonth = '2026-11';

    public string $search = '';

    public string $filterSectionId = '';

    public string $filterVerificationStatus = '';

    // Breakdown Drawer
    public ?int $detailEmployeeId = null;

    // Record Skill Assessment Modal
    public bool $showAssessmentModal = false;

    public string $asm_employee_id = '';

    public string $asm_skill_category_id = '';

    public string $asm_new_level = '3';

    public string $asm_date = '';

    public string $asm_evidence_notes = '';

    public $asm_evidence_file = null;

    public bool $asm_auto_verify = true;

    public string $asm_notes = '';

    // Verify Pending Assessment Modal
    public bool $showVerifyModal = false;

    public ?int $verifyingAssessmentId = null;

    public string $verifyingSummary = '';

    public string $ver_decision = 'verified';

    public string $ver_notes = '';

    // Record Efficiency Modal
    public bool $showEfficiencyModal = false;

    public string $eff_employee_id = '';

    public string $eff_period_date = '';

    public string $eff_earned_minutes = '';

    public string $eff_available_minutes = '480';

    public string $eff_source_reference = 'ie_time_study';

    public string $eff_notes = '';

    // Publish SMV Standard Modal
    public bool $showSmvModal = false;

    public string $smv_operation_id = '';

    public string $smv_style_code = '';

    public string $smv_minutes = '';

    public string $smv_effective_date = '';

    public bool $smv_sync_operation = true;

    public string $smv_notes = '';

    // Create Skill Category Modal
    public bool $showSkillCatModal = false;

    public string $cat_code = '';

    public string $cat_name = '';

    public string $cat_skill_type = 'operation';

    public string $cat_section_id = '';

    public string $cat_description = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('ie.view'), 403);
    }

    public function setTab(string $tab): void
    {
        $allowed = SystemSetting::isSmvEnabled()
            ? ['scores', 'matrix', 'assessments', 'efficiency', 'standards']
            : ['scores', 'matrix', 'assessments', 'standards'];

        if (in_array($tab, $allowed, true)) {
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

    public function updatingFilterVerificationStatus(): void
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

    // --- Skill Assessment Recording ---
    public function openAssessmentModal(?int $preselectEmployeeId = null): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);
        $this->resetValidation();
        $this->reset(['asm_skill_category_id', 'asm_evidence_notes', 'asm_evidence_file', 'asm_notes']);
        $this->resetEmployeePicker();
        $this->asm_employee_id = '';
        if ($preselectEmployeeId) {
            $this->pickEmployee('asm_employee_id', $preselectEmployeeId);
        }
        $this->asm_new_level = '3';
        $this->asm_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->asm_auto_verify = (bool) Auth::user()?->can('ie.verify');
        $this->showAssessmentModal = true;
    }

    public function saveAssessment(IeService $ieService): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('asm_employee_id');

        $validated = $this->validate([
            'asm_employee_id' => ['required', 'exists:employees,id'],
            'asm_skill_category_id' => ['required', 'exists:skill_categories,id'],
            'asm_new_level' => ['required', 'integer', 'min:0', 'max:4'],
            'asm_date' => ['required', 'date'],
            'asm_evidence_notes' => ['required', 'string', 'min:5', 'max:1000'],
            'asm_evidence_file' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
            'asm_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'asm_employee_id.required' => 'Karyawan wajib dipilih.',
            'asm_skill_category_id.required' => 'Skill wajib dipilih.',
            'asm_evidence_notes.required' => 'Catatan bukti hasil uji skill wajib diisi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['asm_employee_id']);
        $skillCategory = SkillCategory::query()->findOrFail((int) $validated['asm_skill_category_id']);
        $canAutoVerify = $this->asm_auto_verify && (bool) Auth::user()?->can('ie.verify');

        $assessment = $ieService->recordSkillAssessment(
            $employee,
            $skillCategory,
            [
                'new_level' => (int) $validated['asm_new_level'],
                'assessment_date' => $validated['asm_date'],
                'evidence_notes' => $validated['asm_evidence_notes'],
                'notes' => $validated['asm_notes'] ?: null,
            ],
            $this->asm_evidence_file,
            $canAutoVerify
        );

        $this->showAssessmentModal = false;
        $statusText = $assessment->verification_status === VerificationStatus::VERIFIED
            ? 'dan langsung terverifikasi ke Skill Matrix'
            : '(menunggu verifikasi IE)';
        $this->dispatch('toast', type: 'success', message: "Asesmen {$skillCategory->name} ({$assessment->previous_level->code()} → {$assessment->new_level->code()}) dicatat {$statusText}.");
    }

    // --- Verify / Reject Pending Skill Assessment ---
    public function openVerifyModal(int $assessmentId): void
    {
        abort_unless(Auth::user()?->can('ie.verify'), 403);
        $assessment = SkillAssessment::query()->with(['employee', 'skillCategory'])->findOrFail($assessmentId);

        $this->resetValidation();
        $this->verifyingAssessmentId = $assessment->id;
        $this->verifyingSummary = "{$assessment->employee->full_name} ({$assessment->employee->employee_code}) · {$assessment->skillCategory->name} · {$assessment->previous_level->code()} → {$assessment->new_level->code()}";
        $this->ver_decision = VerificationStatus::VERIFIED->value;
        $this->ver_notes = '';
        $this->showVerifyModal = true;
    }

    public function submitVerification(IeService $ieService): void
    {
        abort_unless(Auth::user()?->can('ie.verify'), 403);

        $validated = $this->validate([
            'ver_decision' => ['required', Rule::in([VerificationStatus::VERIFIED->value, VerificationStatus::REJECTED->value])],
            'ver_notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'ver_notes.required' => 'Catatan keputusan verifikasi wajib diisi untuk jejak audit.',
        ]);

        $assessment = SkillAssessment::query()->findOrFail($this->verifyingAssessmentId);
        $decision = VerificationStatus::from($validated['ver_decision']);

        $ieService->verifySkillAssessment($assessment, $decision, $validated['ver_notes']);

        $this->showVerifyModal = false;
        $this->dispatch(
            'toast',
            type: 'success',
            message: $decision === VerificationStatus::VERIFIED
                ? 'Asesmen skill berhasil diverifikasi dan Skill Matrix diperbarui otomatis.'
                : 'Asesmen skill ditolak; level kompetensi karyawan tidak berubah.'
        );
    }

    // --- Efficiency Sync & Manual Time-Study Entry ---
    public function syncProductionEfficiency(IeService $ieService): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);

        $dt = Carbon::createFromFormat('Y-m', $this->selectedMonth) ?: now();
        $start = Carbon::createFromDate($dt->year, $dt->month, 1)->toDateString();
        $end = Carbon::createFromDate($dt->year, $dt->month, 1)->endOfMonth()->toDateString();

        $count = $ieService->syncEfficiencyFromProduction($start, $end);
        $this->dispatch('toast', type: 'success', message: "Sinkronisasi efisiensi SMV dari Produksi selesai ({$count} karyawan diperbarui).");
    }

    public function openEfficiencyModal(): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);
        $this->resetValidation();
        $this->reset(['eff_employee_id', 'eff_earned_minutes', 'eff_notes']);
        $this->resetEmployeePicker();
        $this->eff_period_date = Carbon::parse($this->selectedMonth.'-20')->toDateString();
        $this->eff_available_minutes = '480';
        $this->eff_source_reference = 'ie_time_study';
        $this->showEfficiencyModal = true;
    }

    public function saveEfficiency(IeService $ieService): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('eff_employee_id');

        $validated = $this->validate([
            'eff_employee_id' => ['required', 'exists:employees,id'],
            'eff_period_date' => ['required', 'date'],
            'eff_earned_minutes' => ['required', 'numeric', 'min:0'],
            'eff_available_minutes' => ['required', 'numeric', 'gt:0'],
            'eff_source_reference' => ['required', 'string', 'max:120'],
            'eff_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['eff_employee_id']);
        $rec = $ieService->recordEfficiency($employee, [
            'period_date' => $validated['eff_period_date'],
            'earned_minutes' => $validated['eff_earned_minutes'],
            'available_minutes' => $validated['eff_available_minutes'],
            'source_reference' => $validated['eff_source_reference'],
            'notes' => $validated['eff_notes'] ?: null,
        ]);

        $this->showEfficiencyModal = false;
        $this->dispatch('toast', type: 'success', message: "Efisiensi SMV {$employee->full_name} tercatat ({$rec->efficiency_pct}%).");
    }

    // --- SMV Standard Publication ---
    public function openSmvModal(): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);
        $this->resetValidation();
        $this->reset(['smv_operation_id', 'smv_style_code', 'smv_minutes', 'smv_notes']);
        $this->smv_effective_date = now()->toDateString();
        $this->smv_sync_operation = true;
        $this->showSmvModal = true;
    }

    public function saveSmvStandard(IeService $ieService): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);

        $validated = $this->validate([
            'smv_operation_id' => ['required', 'exists:production_operations,id'],
            'smv_style_code' => ['required', 'string', 'max:60'],
            'smv_minutes' => ['required', 'numeric', 'gt:0'],
            'smv_effective_date' => ['required', 'date'],
            'smv_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $operation = ProductionOperation::query()->findOrFail((int) $validated['smv_operation_id']);
        $std = $ieService->publishSmvStandard($operation, [
            'style_code' => $validated['smv_style_code'],
            'smv_minutes' => $validated['smv_minutes'],
            'effective_date' => $validated['smv_effective_date'],
            'sync_to_operation' => $this->smv_sync_operation,
            'notes' => $validated['smv_notes'] ?: null,
        ]);

        $this->showSmvModal = false;
        $this->dispatch('toast', type: 'success', message: "Standar SMV {$std->style_code} v{$std->version} ({$std->smv_minutes} mnt) berhasil dipublikasikan.");
    }

    // --- Skill Category Creation ---
    public function openSkillCatModal(): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);
        $this->resetValidation();
        $this->reset(['cat_code', 'cat_name', 'cat_section_id', 'cat_description']);
        $this->cat_skill_type = SkillType::OPERATION->value;
        $this->showSkillCatModal = true;
    }

    public function saveSkillCategory(IeService $ieService): void
    {
        abort_unless(Auth::user()?->can('ie.manage'), 403);

        $validated = $this->validate([
            'cat_code' => ['required', 'string', 'max:40', 'unique:skill_categories,code'],
            'cat_name' => ['required', 'string', 'max:150'],
            'cat_skill_type' => ['required', Rule::enum(SkillType::class)],
            'cat_section_id' => ['nullable', 'exists:sections,id'],
            'cat_description' => ['nullable', 'string', 'max:500'],
        ]);

        $prodDept = Department::query()->where('code', 'PROD')->first();
        $ieService->saveSkillCategory(null, [
            'department_id' => $prodDept?->id,
            'section_id' => $validated['cat_section_id'] ?: null,
            'code' => $validated['cat_code'],
            'name' => $validated['cat_name'],
            'skill_type' => $validated['cat_skill_type'],
            'description' => $validated['cat_description'] ?: null,
        ]);

        $this->showSkillCatModal = false;
        $this->dispatch('toast', type: 'success', message: 'Kategori skill baru berhasil ditambahkan.');
    }

    public function render(IeScoringService $scoringService): View
    {
        $dt = Carbon::createFromFormat('Y-m', $this->selectedMonth) ?: now();
        $periodStart = Carbon::createFromDate($dt->year, $dt->month, 1)->startOfDay();
        $periodEnd = $periodStart->copy()->endOfMonth()->startOfDay();
        $term = '%'.trim($this->search).'%';

        $prodDeptIds = Department::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->whereIn('code', ['PROD', 'CUT', 'PCK', 'IRN', 'FIN', 'WSH', 'AWSH', 'SMP', 'MTC', 'MEK'])
                    ->orWhere('code', 'like', 'SEW-%');
            })
            ->pluck('id')
            ->all();
        $prodDept = Department::query()->where('code', 'PROD')->first();
        $prodSections = $prodDept
            ? Section::query()->where('department_id', $prodDept->id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];
        $startStr = $periodStart->toDateString();
        $endStr = $periodEnd->toDateString();

        $idsWithEff = EfficiencyRecord::query()
            ->whereDate('period_date', '>=', $startStr)
            ->whereDate('period_date', '<=', $endStr)
            ->distinct()
            ->pluck('employee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $idsWithSkill = EmployeeSkill::query()
            ->distinct()
            ->pluck('employee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $idsWithIeData = array_values(array_unique(array_merge($idsWithEff, $idsWithSkill)));

        $baseEmpQuery = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($prodDeptIds !== [], fn ($q) => $q->whereIn('department_id', $prodDeptIds))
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
        $multiSkillCount = 0;
        $evalCache = [];

        if (! empty($idsWithIeData)) {
            $withDataEmployees = (clone $baseEmpQuery)
                ->whereIn('id', $idsWithIeData)
                ->orderBy('employee_code')
                ->limit(250)
                ->get();

            foreach ($withDataEmployees as $emp) {
                $ev = $scoringService->evaluate($emp, $periodStart, $periodEnd);
                $evalCache[$emp->id] = $ev;
                if ($ev['is_complete'] && $ev['total_score'] !== null) {
                    $completeCount++;
                    $scoreSum = bcadd($scoreSum, $ev['total_score'], 4);
                    if (($ev['metrics']['independent_skills_count'] ?? 0) >= 3) {
                        $multiSkillCount++;
                    }
                }
            }
        }

        $pendingCount = max(0, $totalProdCount - $completeCount);
        $avgIeScore = $completeCount > 0 ? bcdiv($scoreSum, (string) $completeCount, 2) : null;

        $evaluatedRows = [];
        $employeesPaginator = null;
        if (in_array($this->activeTab, ['scores', 'matrix'], true)) {
            $orderedQuery = clone $baseEmpQuery;
            if (! empty($idsWithIeData)) {
                $idList = implode(',', $idsWithIeData);
                $orderedQuery->orderByRaw("CASE WHEN id IN ({$idList}) THEN 0 ELSE 1 END");
            }
            $employeesPaginator = $orderedQuery->orderBy('employee_code')->paginate(15, ['*'], 'scoresPage');

            if ($this->activeTab === 'scores') {
                foreach ($employeesPaginator->items() as $emp) {
                    $evaluatedRows[] = [
                        'employee' => $emp,
                        'evaluation' => $evalCache[$emp->id] ?? $scoringService->evaluate($emp, $periodStart, $periodEnd),
                    ];
                }
            }
        }

        $anyModalOpen = $this->showAssessmentModal || $this->showEfficiencyModal;
        $pickerSelectedId = $this->showAssessmentModal
            ? $this->asm_employee_id
            : ($this->showEfficiencyModal ? $this->eff_employee_id : '');
        $pickerSuggestions = $this->searchEmployeesForPicker($anyModalOpen, $pickerSelectedId, $prodDeptIds);
        $pickerSelectedLabel = $this->resolvePickerDisplayLabel($pickerSelectedId);
        $prodEmployees = $employeesPaginator ? collect($employeesPaginator->items()) : collect();
        $pendingVerifications = SkillAssessment::query()
            ->where('verification_status', VerificationStatus::PENDING->value)
            ->count();

        $detailRow = null;
        if ($this->detailEmployeeId) {
            $detailEmp = Employee::query()->with(['department', 'section', 'position'])->find($this->detailEmployeeId);
            if ($detailEmp) {
                $detailRow = [
                    'employee' => $detailEmp,
                    'evaluation' => $scoringService->evaluate($detailEmp, $periodStart, $periodEnd),
                    'skills' => EmployeeSkill::query()
                        ->with(['skillCategory', 'verifiedByUser'])
                        ->where('employee_id', $detailEmp->id)
                        ->orderByDesc('current_level')
                        ->get(),
                ];
            }
        }

        $matrixByEmployee = $this->activeTab === 'matrix'
            ? EmployeeSkill::query()
                ->with('skillCategory')
                ->whereIn('employee_id', $prodEmployees->pluck('id'))
                ->orderByDesc('current_level')
                ->get()
                ->groupBy('employee_id')
            : collect();

        $assessments = $this->activeTab === 'assessments'
            ? SkillAssessment::query()
                ->with(['employee.section', 'skillCategory', 'assessor', 'verifiedByUser'])
                ->when($this->filterVerificationStatus !== '', fn ($q) => $q->where('verification_status', $this->filterVerificationStatus))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('assessment_date')
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        $smvEnabled = SystemSetting::isSmvEnabled();
        if (! $smvEnabled && $this->activeTab === 'efficiency') {
            $this->activeTab = 'scores';
        }

        $efficiencyRecords = ($smvEnabled && $this->activeTab === 'efficiency')
            ? EfficiencyRecord::query()
                ->with(['employee.section', 'recordedByUser'])
                ->whereDate('period_date', '>=', $periodStart->toDateString())
                ->whereDate('period_date', '<=', $periodEnd->toDateString())
                ->when($this->filterSectionId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('section_id', (int) $this->filterSectionId)))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('period_date')
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        $smvStandards = ($smvEnabled && $this->activeTab === 'standards')
            ? SmvStandard::query()
                ->with(['operation.section', 'approvedByUser'])
                ->orderByDesc('is_current')
                ->orderBy('style_code')
                ->orderByDesc('version')
                ->get()
            : collect();

        return view('livewire.ie.ie-assessment-center', [
            'smvEnabled' => $smvEnabled,
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgIeScore' => $avgIeScore,
            'multiSkillCount' => $multiSkillCount,
            'pendingVerifications' => $pendingVerifications,
            'detailRow' => $detailRow,
            'matrixByEmployee' => $matrixByEmployee,
            'assessments' => $assessments,
            'efficiencyRecords' => $efficiencyRecords,
            'smvStandards' => $smvStandards,
            'prodSections' => $prodSections,
            'prodEmployees' => $prodEmployees,
            'pickerSuggestions' => $pickerSuggestions,
            'pickerSelectedLabel' => $pickerSelectedLabel,
            'skillCategories' => SkillCategory::query()->with('section')->where('is_active', true)->orderBy('skill_type')->orderBy('code')->get(),
            'operations' => ProductionOperation::query()->with('section')->where('is_active', true)->orderBy('operation_code')->get(),
            'skillLevels' => SkillLevel::cases(),
            'skillTypes' => SkillType::cases(),
            'verificationStatuses' => VerificationStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'IE & Skill Matrix',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'IE & Skill Matrix'],
            ],
        ]);
    }
}
