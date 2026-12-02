<?php

namespace App\Livewire\Production;

use App\Livewire\Concerns\HasEmployeePicker;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Enums\DowntimeCategory;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Enums\ProductionOrderStatus;
use App\Modules\Production\Models\DowntimeRecord;
use App\Modules\Production\Models\LineProductionRecord;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Production\Services\ProductionService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class ProductionAssessmentCenter extends Component
{
    use HasEmployeePicker;
    use WithPagination;

    public string $activeTab = 'scores';

    public string $selectedMonth = '2026-11';

    public string $search = '';

    public string $filterSectionId = '';

    public string $filterDepartmentId = '';

    // Breakdown Drawer
    public ?int $detailEmployeeId = null;

    // Record Daily Line Output Modal (Non-SMV Mode)
    public bool $showLineOutputModal = false;

    public string $line_department_id = '';

    public string $line_date = '';

    public string $line_order_id = '';

    public string $line_style_code = '';

    public string $line_target_output = '';

    public string $line_actual_output = '';

    public string $line_standard_manpower = '';

    public string $line_actual_manpower = '';

    public string $line_standard_working_minutes = '480';

    public string $line_actual_working_minutes = '480';

    public string $line_notes = '';

    // Record Production Output Modal
    public bool $showOutputModal = false;

    public string $out_employee_id = '';

    public string $out_order_id = '';

    public string $out_operation_id = '';

    public string $out_date = '';

    public string $out_actual_output = '';

    public string $out_rework_qty = '0';

    public string $out_working_minutes = '480';

    public bool $out_sop_compliant = true;

    public bool $out_on_time = true;

    public string $out_notes = '';

    // Order Modal
    public bool $showOrderModal = false;

    public string $ord_number = '';

    public string $ord_buyer = '';

    public string $ord_style_code = '';

    public string $ord_style_name = '';

    public string $ord_qty = '5000';

    public string $ord_difficulty_factor = '1.0000';

    public string $ord_start_date = '';

    public string $ord_due_date = '';

    // Operation & SMV Modal
    public bool $showOperationModal = false;

    public string $op_section_id = '';

    public string $op_code = '';

    public string $op_name = '';

    public string $op_machine = '';

    public string $op_smv = '1.5000';

    public string $op_difficulty = 'medium';

    // Downtime Modal
    public bool $showDowntimeModal = false;

    public string $dwn_employee_id = '';

    public string $dwn_section_id = '';

    public string $dwn_order_id = '';

    public string $dwn_date = '';

    public string $dwn_minutes = '30';

    public string $dwn_category = 'machine_breakdown';

    public string $dwn_reason = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('production.view'), 403);
        $this->activeTab = SystemSetting::isSmvEnabled() ? 'scores' : 'lines';
    }

    public function setTab(string $tab): void
    {
        $allowed = SystemSetting::isSmvEnabled()
            ? ['scores', 'outputs', 'orders', 'downtime']
            : ['lines', 'scores', 'outputs', 'orders', 'downtime'];

        if (in_array($tab, $allowed, true)) {
            $this->activeTab = $tab;
            $this->resetPage();
        }
    }

    public function updatingFilterDepartmentId(): void
    {
        $this->resetPage();
    }

    public function updatedLineDepartmentId(string $value): void
    {
        if ($value === '' || ! is_numeric($value)) {
            return;
        }

        $activeCount = Employee::query()
            ->where('department_id', (int) $value)
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->count();

        if ($activeCount > 0) {
            $this->line_standard_manpower = (string) $activeCount;
            $this->line_actual_manpower = (string) $activeCount;
        }
    }

    // --- Record Daily Line Output (Non-SMV Mode) ---
    public function openLineOutputModal(?int $departmentId = null): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resetValidation();
        $this->reset([
            'line_department_id', 'line_order_id', 'line_style_code',
            'line_target_output', 'line_actual_output',
            'line_standard_manpower', 'line_actual_manpower', 'line_notes',
        ]);
        $this->line_date = Carbon::parse($this->selectedMonth.'-01')->isSameMonth(now())
            ? now()->toDateString()
            : Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->line_standard_working_minutes = '480';
        $this->line_actual_working_minutes = '480';

        if ($departmentId) {
            $this->line_department_id = (string) $departmentId;
            $this->updatedLineDepartmentId((string) $departmentId);
        }

        $this->showLineOutputModal = true;
    }

    public function saveLineOutput(ProductionService $prodService): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);

        $validated = $this->validate([
            'line_department_id' => ['required', 'exists:departments,id'],
            'line_date' => ['required', 'date'],
            'line_order_id' => ['nullable', 'exists:production_orders,id'],
            'line_style_code' => ['nullable', 'string', 'max:60'],
            'line_target_output' => ['required', 'integer', 'min:1'],
            'line_actual_output' => ['required', 'integer', 'min:0'],
            'line_standard_manpower' => ['required', 'integer', 'min:1', 'max:500'],
            'line_actual_manpower' => ['required', 'integer', 'min:1', 'max:500'],
            'line_standard_working_minutes' => ['required', 'integer', 'min:60', 'max:960'],
            'line_actual_working_minutes' => ['required', 'integer', 'min:60', 'max:960'],
            'line_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'line_department_id.required' => 'Line / departemen produksi wajib dipilih.',
            'line_target_output.required' => 'Target produksi line (pcs) wajib diisi.',
            'line_actual_output.required' => 'Output aktual line (pcs) wajib diisi.',
            'line_standard_manpower.required' => 'Jumlah manpower standar wajib diisi.',
            'line_actual_manpower.required' => 'Jumlah manpower hadir aktual wajib diisi.',
        ]);

        $record = $prodService->recordLineProduction([
            'department_id' => $validated['line_department_id'],
            'production_order_id' => $validated['line_order_id'] ?: null,
            'style_code' => $validated['line_style_code'] ?: null,
            'record_date' => $validated['line_date'],
            'target_output' => $validated['line_target_output'],
            'actual_output' => $validated['line_actual_output'],
            'standard_manpower' => $validated['line_standard_manpower'],
            'actual_manpower' => $validated['line_actual_manpower'],
            'standard_working_minutes' => $validated['line_standard_working_minutes'],
            'actual_working_minutes' => $validated['line_actual_working_minutes'],
            'notes' => $validated['line_notes'] ?: null,
        ]);

        $this->showLineOutputModal = false;
        $ach = $record->achievementPercentage();
        $this->dispatch('toast', type: 'success', message: "Output {$record->department->name} ({$record->record_date->format('d M Y')}) tercatat: {$record->actual_output}/{$record->target_output} pcs ({$ach}%).");
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterSectionId(): void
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

    // --- Record Output ---
    public function openOutputModal(): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resetValidation();
        $this->reset(['out_employee_id', 'out_order_id', 'out_operation_id', 'out_actual_output', 'out_notes']);
        $this->resetEmployeePicker();
        $this->out_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->out_rework_qty = '0';
        $this->out_working_minutes = '480';
        $this->out_sop_compliant = true;
        $this->out_on_time = true;
        $this->showOutputModal = true;
    }

    public function saveOutput(ProductionService $prodService): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('out_employee_id');

        $validated = $this->validate([
            'out_employee_id' => ['required', 'exists:employees,id'],
            'out_order_id' => ['required', 'exists:production_orders,id'],
            'out_operation_id' => ['required', 'exists:production_operations,id'],
            'out_date' => ['required', 'date'],
            'out_actual_output' => ['required', 'integer', 'min:0'],
            'out_rework_qty' => ['required', 'integer', 'min:0'],
            'out_working_minutes' => ['required', 'integer', 'min:30', 'max:960'],
            'out_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'out_employee_id.required' => 'Operator / karyawan wajib dipilih.',
            'out_order_id.required' => 'Production Order wajib dipilih.',
            'out_operation_id.required' => 'Operasi & standar SMV wajib dipilih.',
            'out_actual_output.required' => 'Jumlah output aktual wajib diisi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['out_employee_id']);

        $record = $prodService->recordProductionOutput($employee, [
            'production_order_id' => $validated['out_order_id'],
            'operation_id' => $validated['out_operation_id'],
            'record_date' => $validated['out_date'],
            'actual_output' => $validated['out_actual_output'],
            'rework_qty' => $validated['out_rework_qty'],
            'effective_working_minutes' => $validated['out_working_minutes'],
            'sop_compliance_flag' => $this->out_sop_compliant,
            'order_completed_on_time' => $this->out_on_time,
            'notes' => $validated['out_notes'] ?: null,
        ]);

        $this->showOutputModal = false;
        $this->dispatch('toast', type: 'success', message: "Output {$employee->full_name} tercatat (Earned SMV: {$record->earned_standard_minutes} mnt).");
    }

    // --- Production Order ---
    public function openOrderModal(): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resetValidation();
        $this->reset(['ord_number', 'ord_buyer', 'ord_style_code', 'ord_style_name']);
        $this->ord_qty = '5000';
        $this->ord_difficulty_factor = '1.0000';
        $this->ord_start_date = now()->toDateString();
        $this->ord_due_date = now()->addDays(30)->toDateString();
        $this->showOrderModal = true;
    }

    public function saveOrder(ProductionService $prodService): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);

        $validated = $this->validate([
            'ord_number' => ['required', 'string', 'max:60', 'unique:production_orders,order_number'],
            'ord_buyer' => ['required', 'string', 'max:120'],
            'ord_style_code' => ['required', 'string', 'max:60'],
            'ord_style_name' => ['required', 'string', 'max:160'],
            'ord_qty' => ['required', 'integer', 'min:1'],
            'ord_difficulty_factor' => ['required', 'numeric', 'min:0.5', 'max:3'],
            'ord_start_date' => ['required', 'date'],
            'ord_due_date' => ['required', 'date', 'after_or_equal:ord_start_date'],
        ]);

        $prodService->saveOrder(null, [
            'order_number' => $validated['ord_number'],
            'buyer_name' => $validated['ord_buyer'],
            'style_code' => $validated['ord_style_code'],
            'style_name' => $validated['ord_style_name'],
            'order_qty' => $validated['ord_qty'],
            'difficulty_factor' => $validated['ord_difficulty_factor'],
            'start_date' => $validated['ord_start_date'],
            'due_date' => $validated['ord_due_date'],
            'status' => ProductionOrderStatus::IN_PROGRESS,
        ]);

        $this->showOrderModal = false;
        $this->dispatch('toast', type: 'success', message: "Production Order {$validated['ord_number']} berhasil dibuat.");
    }

    // --- Operation & SMV ---
    public function openOperationModal(): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resetValidation();
        $this->reset(['op_section_id', 'op_code', 'op_name', 'op_machine']);
        $this->op_smv = '1.5000';
        $this->op_difficulty = OperationDifficulty::MEDIUM->value;
        $this->showOperationModal = true;
    }

    public function saveOperation(ProductionService $prodService): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);

        $validated = $this->validate([
            'op_section_id' => ['required', 'exists:sections,id'],
            'op_code' => ['required', 'string', 'max:50', 'unique:production_operations,operation_code'],
            'op_name' => ['required', 'string', 'max:160'],
            'op_machine' => ['nullable', 'string', 'max:100'],
            'op_smv' => ['required', 'numeric', 'gt:0', 'lte:120'],
            'op_difficulty' => ['required', Rule::enum(OperationDifficulty::class)],
        ]);

        $section = Section::query()->findOrFail((int) $validated['op_section_id']);

        $prodService->saveOperation(null, [
            'department_id' => $section->department_id,
            'section_id' => $section->id,
            'operation_code' => $validated['op_code'],
            'operation_name' => $validated['op_name'],
            'machine_type' => $validated['op_machine'] ?: null,
            'standard_smv' => $validated['op_smv'],
            'difficulty_level' => $validated['op_difficulty'],
        ]);

        $this->showOperationModal = false;
        $this->dispatch('toast', type: 'success', message: "Standar operasi {$validated['op_code']} ({$validated['op_smv']} SMV) berhasil disimpan.");
    }

    // --- Downtime ---
    public function openDowntimeModal(): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resetValidation();
        $this->reset(['dwn_employee_id', 'dwn_section_id', 'dwn_order_id', 'dwn_reason']);
        $this->resetEmployeePicker();
        $this->dwn_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->dwn_minutes = '30';
        $this->dwn_category = DowntimeCategory::MACHINE_BREAKDOWN->value;
        $this->showDowntimeModal = true;
    }

    public function saveDowntime(ProductionService $prodService): void
    {
        abort_unless(Auth::user()?->can('production.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('dwn_employee_id');

        $validated = $this->validate([
            'dwn_employee_id' => ['nullable', 'exists:employees,id'],
            'dwn_section_id' => ['nullable', 'exists:sections,id'],
            'dwn_order_id' => ['nullable', 'exists:production_orders,id'],
            'dwn_date' => ['required', 'date'],
            'dwn_minutes' => ['required', 'integer', 'min:1', 'max:480'],
            'dwn_category' => ['required', Rule::enum(DowntimeCategory::class)],
            'dwn_reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'dwn_reason.required' => 'Alasan downtime wajib diisi.',
        ]);

        $prodService->recordDowntime([
            'employee_id' => $validated['dwn_employee_id'] ?: null,
            'section_id' => $validated['dwn_section_id'] ?: null,
            'production_order_id' => $validated['dwn_order_id'] ?: null,
            'record_date' => $validated['dwn_date'],
            'downtime_minutes' => $validated['dwn_minutes'],
            'category' => $validated['dwn_category'],
            'reason' => $validated['dwn_reason'],
        ]);

        $this->showDowntimeModal = false;
        $this->dispatch('toast', type: 'success', message: 'Catatan downtime berhasil disimpan dengan klasifikasi atribusi otomatis.');
    }

    public function render(ProductionScoringService $scoringService): View
    {
        $smvEnabled = SystemSetting::isSmvEnabled();
        $dt = Carbon::createFromFormat('Y-m', $this->selectedMonth) ?: now();
        $periodStart = Carbon::createFromDate($dt->year, $dt->month, 1)->startOfDay();
        $periodEnd = $periodStart->copy()->endOfMonth()->startOfDay();
        $term = '%'.trim($this->search).'%';
        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];
        $startStr = $periodStart->toDateString();
        $endStr = $periodEnd->toDateString();

        $prodDepartments = Department::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->whereIn('code', ['PROD', 'CUT', 'PCK', 'IRN', 'FIN', 'WSH', 'AWSH', 'SMP'])
                    ->orWhere('code', 'like', 'SEW-%');
            })
            ->withCount(['employees as active_employees_count' => fn ($q) => $q->whereIn('employment_status', $activeStatuses)])
            ->orderBy('code')
            ->get();

        $prodDeptIds = $prodDepartments->pluck('id')->all();
        // Production lines that have active employees (or recorded line production in the period)
        $deptIdsWithLineData = LineProductionRecord::query()
            ->whereDate('record_date', '>=', $startStr)
            ->whereDate('record_date', '<=', $endStr)
            ->distinct()
            ->pluck('department_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $prodLines = $prodDepartments
            ->filter(static fn (Department $d): bool => ((int) $d->getAttribute('active_employees_count')) > 0 || in_array($d->id, $deptIdsWithLineData, true))
            ->values();

        $prodDept = $prodDepartments->firstWhere('code', 'PROD');
        $prodSections = $prodDept
            ? Section::query()->where('department_id', $prodDept->id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $baseEmpQuery = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($prodDeptIds !== [], fn ($q) => $q->whereIn('department_id', $prodDeptIds))
            ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
            ->when($this->filterSectionId !== '', fn ($q) => $q->where('section_id', (int) $this->filterSectionId))
            ->when($this->search !== '', function ($q) use ($term): void {
                $q->where(function ($sub) use ($term): void {
                    $sub->where('full_name', 'ilike', $term)
                        ->orWhere('employee_code', 'ilike', $term)
                        ->orWhereHas('department', fn ($dq) => $dq->where('name', 'ilike', $term));
                });
            });

        $totalProdCount = (clone $baseEmpQuery)->count();
        $completeCount = 0;
        $scoreSum = '0.00';
        $totalEarnedSmv = '0.00';
        $evalCache = [];
        $lineSummaries = [];
        $totalLineActualOutput = 0;
        $totalLineTargetOutput = 0;
        $activeLinesWithData = 0;

        if ($smvEnabled) {
            $idsWithOutput = ProductionRecord::query()
                ->whereDate('record_date', '>=', $startStr)
                ->whereDate('record_date', '<=', $endStr)
                ->distinct()
                ->pluck('employee_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if (! empty($idsWithOutput)) {
                $withDataEmployees = (clone $baseEmpQuery)
                    ->whereIn('id', $idsWithOutput)
                    ->orderBy('employee_code')
                    ->limit(250)
                    ->get();

                foreach ($withDataEmployees as $emp) {
                    $ev = $scoringService->evaluate($emp, $periodStart, $periodEnd);
                    $evalCache[$emp->id] = $ev;
                    if ($ev['is_complete'] && $ev['total_score'] !== null) {
                        $completeCount++;
                        $scoreSum = bcadd($scoreSum, $ev['total_score'], 4);
                        $totalEarnedSmv = bcadd($totalEarnedSmv, (string) ($ev['metrics']['earned_standard_minutes'] ?? '0'), 2);
                    }
                }
            }
        } else {
            // Non-SMV Line Mode: compute per-line summaries directly
            $filteredLines = $prodLines
                ->when($this->filterDepartmentId !== '', fn ($c) => $c->where('id', (int) $this->filterDepartmentId))
                ->when($this->search !== '', function ($c): void {})
                ->filter(function (Department $d): bool {
                    if ($this->search === '') {
                        return true;
                    }
                    $q = mb_strtolower(trim($this->search));

                    return str_contains(mb_strtolower($d->name), $q) || str_contains(mb_strtolower($d->code), $q);
                })
                ->values();

            foreach ($filteredLines as $line) {
                $summary = $scoringService->evaluateLineSummary($line, $periodStart, $periodEnd);
                $lineSummaries[] = [
                    'department' => $line,
                    'active_employees' => (int) $line->getAttribute('active_employees_count'),
                    'summary' => $summary,
                ];
                if ($summary['has_data'] && $summary['total_score'] !== null) {
                    $activeLinesWithData++;
                    $scoreSum = bcadd($scoreSum, $summary['total_score'], 4);
                    $totalLineActualOutput += $summary['total_actual_output'];
                    $totalLineTargetOutput += $summary['total_target_output'];
                }
            }

            // Count operators whose line has recorded output and who have attended days
            if (! empty($deptIdsWithLineData)) {
                $completeCandidates = (clone $baseEmpQuery)
                    ->whereIn('department_id', $deptIdsWithLineData)
                    ->orderBy('employee_code')
                    ->limit(150)
                    ->get();

                foreach ($completeCandidates as $emp) {
                    $ev = $scoringService->evaluate($emp, $periodStart, $periodEnd);
                    $evalCache[$emp->id] = $ev;
                    if ($ev['is_complete'] && $ev['total_score'] !== null) {
                        $completeCount++;
                    }
                }
            }
        }

        $pendingCount = max(0, $totalProdCount - $completeCount);
        $avgProdScore = $smvEnabled
            ? ($completeCount > 0 ? bcdiv($scoreSum, (string) $completeCount, 2) : null)
            : ($activeLinesWithData > 0 ? bcdiv($scoreSum, (string) $activeLinesWithData, 2) : null);

        $evaluatedRows = [];
        $employeesPaginator = null;
        if ($this->activeTab === 'scores') {
            $orderedQuery = clone $baseEmpQuery;
            if ($smvEnabled && ! empty($idsWithOutput ?? [])) {
                $idList = implode(',', $idsWithOutput);
                $orderedQuery->orderByRaw("CASE WHEN id IN ({$idList}) THEN 0 ELSE 1 END");
            } elseif (! $smvEnabled && ! empty($deptIdsWithLineData)) {
                $deptList = implode(',', $deptIdsWithLineData);
                $orderedQuery->orderByRaw("CASE WHEN department_id IN ({$deptList}) THEN 0 ELSE 1 END");
            }
            $employeesPaginator = $orderedQuery->orderBy('employee_code')->paginate(15, ['*'], 'scoresPage');

            foreach ($employeesPaginator->items() as $emp) {
                $evaluatedRows[] = [
                    'employee' => $emp,
                    'evaluation' => $evalCache[$emp->id] ?? $scoringService->evaluate($emp, $periodStart, $periodEnd),
                ];
            }
        }

        $anyModalOpen = $this->showOutputModal || $this->showDowntimeModal;
        $pickerSelectedId = $this->showOutputModal
            ? $this->out_employee_id
            : ($this->showDowntimeModal ? $this->dwn_employee_id : '');
        $pickerSuggestions = $this->searchEmployeesForPicker($anyModalOpen, $pickerSelectedId, $prodDeptIds);
        $pickerSelectedLabel = $this->resolvePickerDisplayLabel($pickerSelectedId);

        $nonOpDowntimeTotal = (int) DowntimeRecord::query()
            ->whereDate('record_date', '>=', $startStr)
            ->whereDate('record_date', '<=', $endStr)
            ->where('attributable_to_operator', false)
            ->sum('downtime_minutes');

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

        $outputLogs = null;
        $lineOutputLogs = null;
        if ($this->activeTab === 'outputs') {
            if ($smvEnabled) {
                $outputLogs = ProductionRecord::query()
                    ->with(['employee.section', 'order', 'operation'])
                    ->whereDate('record_date', '>=', $startStr)
                    ->whereDate('record_date', '<=', $endStr)
                    ->when($this->filterSectionId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('section_id', (int) $this->filterSectionId)))
                    ->when($this->search !== '', function ($q) use ($term): void {
                        $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term))
                            ->orWhereHas('order', fn ($o) => $o->where('order_number', 'ilike', $term)->orWhere('style_code', 'ilike', $term));
                    })
                    ->orderByDesc('record_date')
                    ->orderByDesc('id')
                    ->paginate(15);
            } else {
                $lineOutputLogs = LineProductionRecord::query()
                    ->with(['department', 'order', 'recordedByUser'])
                    ->whereDate('record_date', '>=', $startStr)
                    ->whereDate('record_date', '<=', $endStr)
                    ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
                    ->when($this->search !== '', function ($q) use ($term): void {
                        $q->where(function ($sub) use ($term): void {
                            $sub->where('style_code', 'ilike', $term)
                                ->orWhereHas('department', fn ($d) => $d->where('name', 'ilike', $term)->orWhere('code', 'ilike', $term))
                                ->orWhereHas('order', fn ($o) => $o->where('order_number', 'ilike', $term)->orWhere('style_code', 'ilike', $term));
                        });
                    })
                    ->orderByDesc('record_date')
                    ->orderByDesc('id')
                    ->paginate(15);
            }
        }

        $orders = ProductionOrder::query()->orderByDesc('start_date')->get();
        $operations = $smvEnabled ? ProductionOperation::query()->with('section')->orderBy('operation_code')->get() : collect();

        $downtimeLogs = $this->activeTab === 'downtime'
            ? DowntimeRecord::query()
                ->with(['employee', 'section', 'order', 'verifiedByUser'])
                ->whereDate('record_date', '>=', $startStr)
                ->whereDate('record_date', '<=', $endStr)
                ->orderByDesc('record_date')
                ->paginate(15)
            : null;

        // Live preview inside Line Output Modal
        $lineModalPreview = null;
        if ($this->showLineOutputModal && is_numeric($this->line_target_output) && (int) $this->line_target_output > 0 && is_numeric($this->line_actual_output)) {
            $tOut = (int) $this->line_target_output;
            $aOut = max(0, (int) $this->line_actual_output);
            $achPct = round(($aOut / $tOut) * 100, 1);
            $sMp = max(1, (int) ($this->line_standard_manpower ?: 1));
            $aMp = max(1, (int) ($this->line_actual_manpower ?: 1));
            $sMin = max(1, (int) ($this->line_standard_working_minutes ?: 480));
            $aMin = max(1, (int) ($this->line_actual_working_minutes ?: 480));
            $prodPct = round((($aOut * $sMp * $sMin) / ($tOut * $aMp * $aMin)) * 100, 1);
            $lineModalPreview = [
                'ach_pct' => $achPct,
                'prod_pct' => $prodPct,
                'consistent' => $achPct >= 95.0,
            ];
        }

        return view('livewire.production.production-assessment-center', [
            'smvEnabled' => $smvEnabled,
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'lineSummaries' => $lineSummaries,
            'activeLinesWithData' => $activeLinesWithData,
            'totalLineActualOutput' => $totalLineActualOutput,
            'totalLineTargetOutput' => $totalLineTargetOutput,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgProdScore' => $avgProdScore,
            'totalEarnedSmv' => $totalEarnedSmv,
            'nonOpDowntimeTotal' => $nonOpDowntimeTotal,
            'detailRow' => $detailRow,
            'outputLogs' => $outputLogs,
            'lineOutputLogs' => $lineOutputLogs,
            'lineModalPreview' => $lineModalPreview,
            'orders' => $orders,
            'operations' => $operations,
            'downtimeLogs' => $downtimeLogs,
            'prodSections' => $prodSections,
            'prodLines' => $prodLines,
            'pickerSuggestions' => $pickerSuggestions,
            'pickerSelectedLabel' => $pickerSelectedLabel,
            'difficultyLevels' => OperationDifficulty::cases(),
            'downtimeCategories' => DowntimeCategory::cases(),
        ])->layout('layouts.app', [
            'title' => $smvEnabled ? 'Penilaian Produksi (SMV Data-Driven)' : 'Penilaian Produksi per Line (Non-SMV)',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'Penilaian Produksi'],
            ],
        ]);
    }
}
