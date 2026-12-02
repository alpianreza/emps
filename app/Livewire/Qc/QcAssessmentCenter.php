<?php

namespace App\Livewire\Qc;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Section;
use App\Modules\Production\Enums\ProductionOrderStatus;
use App\Modules\Production\Models\ProductionOperation;
use App\Modules\Production\Models\ProductionOrder;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Enums\RootCauseGroup;
use App\Modules\Qc\Models\DefectCategory;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\DefectRootCause;
use App\Modules\Qc\Models\LineQcInspection;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Qc\Services\QcService;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class QcAssessmentCenter extends Component
{
    use WithPagination;

    public string $activeTab = 'scores';

    public string $selectedMonth = '2026-11';

    public string $search = '';

    public string $filterDepartmentId = '';

    public string $filterSectionId = '';

    public string $filterCauseGroup = '';

    public string $filterInvestigationStatus = '';

    // Breakdown Drawer
    public ?int $detailEmployeeId = null;

    // Record Daily Line QC Inspection Modal (Non-SMV Mode)
    public bool $showLineInspectionModal = false;

    public string $lqc_department_id = '';

    public string $lqc_date = '';

    public string $lqc_stage = 'endline';

    public string $lqc_order_id = '';

    public string $lqc_style_code = '';

    public string $lqc_inspection_qty = '';

    public string $lqc_defect_qty = '0';

    public string $lqc_rework_qty = '0';

    public string $lqc_defect_category_id = '';

    public string $lqc_notes = '';

    // Record Inspection Modal
    public bool $showInspectionModal = false;

    public string $insp_employee_id = '';

    public string $insp_employee_query = '';

    public string $insp_employee_label = '';

    public string $insp_order_id = '';

    public bool $addingNewStyle = false;

    public string $new_style_code = '';

    public string $new_style_name = '';

    public string $new_style_buyer = '';

    public string $insp_operation_id = '';

    public string $insp_date = '';

    public string $insp_qty = '100';

    public bool $insp_quality_compliant = true;

    public string $insp_notes = '';

    // Optional Defect attached to inspection
    public string $def_category_id = '';

    public string $def_root_cause_id = '';

    public string $def_qty = '0';

    public string $def_rework_qty = '0';

    public bool $def_is_repeated = false;

    public string $def_investigation_status = 'verified';

    public string $def_notes = '';

    // Investigation & Re-Attribution Modal
    public bool $showInvestigateModal = false;

    public ?int $investigatingDefectId = null;

    public string $investigatingDefectSummary = '';

    public string $inv_root_cause_id = '';

    public string $inv_status = 'reattributed';

    public string $inv_notes = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('qc.view'), 403);
        $this->activeTab = SystemSetting::isSmvEnabled() ? 'scores' : 'lines';
    }

    public function setTab(string $tab): void
    {
        $allowed = SystemSetting::isSmvEnabled()
            ? ['scores', 'inspections', 'defects', 'reference']
            : ['lines', 'scores', 'inspections', 'reference'];

        if (in_array($tab, $allowed, true)) {
            $this->activeTab = $tab;
            $this->resetPage();
        }
    }

    // --- Record Daily Line QC Inspection (Non-SMV Mode) ---
    public function openLineInspectionModal(?int $departmentId = null): void
    {
        abort_unless(Auth::user()?->can('qc.manage'), 403);
        $this->resetValidation();
        $this->reset([
            'lqc_department_id', 'lqc_order_id', 'lqc_style_code',
            'lqc_inspection_qty', 'lqc_defect_category_id', 'lqc_notes',
        ]);
        $this->lqc_date = Carbon::parse($this->selectedMonth.'-01')->isSameMonth(now())
            ? now()->toDateString()
            : Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->lqc_stage = 'endline';
        $this->lqc_defect_qty = '0';
        $this->lqc_rework_qty = '0';

        if ($departmentId) {
            $this->lqc_department_id = (string) $departmentId;
        }

        $this->showLineInspectionModal = true;
    }

    public function saveLineInspection(QcService $qcService): void
    {
        abort_unless(Auth::user()?->can('qc.manage'), 403);

        $validated = $this->validate([
            'lqc_department_id' => ['required', 'exists:departments,id'],
            'lqc_date' => ['required', 'date'],
            'lqc_stage' => ['required', Rule::in(['inline', 'endline', 'final_aql'])],
            'lqc_order_id' => ['nullable', 'exists:production_orders,id'],
            'lqc_style_code' => ['nullable', 'string', 'max:60'],
            'lqc_inspection_qty' => ['required', 'integer', 'min:1'],
            'lqc_defect_qty' => ['required', 'integer', 'min:0', 'lte:lqc_inspection_qty'],
            'lqc_rework_qty' => ['required', 'integer', 'min:0', 'lte:lqc_inspection_qty'],
            'lqc_defect_category_id' => ['nullable', 'exists:defect_categories,id'],
            'lqc_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'lqc_department_id.required' => 'Line / departemen yang diperiksa QC wajib dipilih.',
            'lqc_inspection_qty.required' => 'Jumlah pcs diperiksa QC wajib diisi.',
            'lqc_defect_qty.lte' => 'Jumlah defect tidak boleh melebihi jumlah pcs diperiksa.',
            'lqc_rework_qty.lte' => 'Jumlah rework tidak boleh melebihi jumlah pcs diperiksa.',
        ]);

        $record = $qcService->recordLineQcInspection([
            'department_id' => $validated['lqc_department_id'],
            'inspection_date' => $validated['lqc_date'],
            'stage' => $validated['lqc_stage'],
            'production_order_id' => $validated['lqc_order_id'] ?: null,
            'style_code' => $validated['lqc_style_code'] ?: null,
            'inspection_qty' => $validated['lqc_inspection_qty'],
            'defect_qty' => $validated['lqc_defect_qty'],
            'rework_qty' => $validated['lqc_rework_qty'],
            'defect_category_id' => $validated['lqc_defect_category_id'] ?: null,
            'notes' => $validated['lqc_notes'] ?: null,
        ]);

        $this->showLineInspectionModal = false;
        $defPct = $record->defectRatePercentage();
        $this->dispatch('toast', type: 'success', message: "Inspeksi QC {$record->department->name} ({$record->inspection_date->format('d M Y')}) tercatat: {$record->defect_qty}/{$record->inspection_qty} defect ({$defPct}%).");
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterDepartmentId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterSectionId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterCauseGroup(): void
    {
        $this->resetPage();
    }

    public function updatingFilterInvestigationStatus(): void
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

    // --- Record QC Inspection ---
    public function openInspectionModal(): void
    {
        abort_unless(Auth::user()?->can('qc.manage'), 403);
        $this->resetValidation();
        $this->reset([
            'insp_employee_id', 'insp_employee_query', 'insp_employee_label',
            'insp_order_id', 'addingNewStyle', 'new_style_code', 'new_style_name', 'new_style_buyer',
            'insp_operation_id', 'insp_notes',
            'def_category_id', 'def_root_cause_id', 'def_notes',
        ]);
        $this->insp_date = Carbon::parse($this->selectedMonth.'-15')->toDateString();
        $this->insp_qty = '100';
        $this->insp_quality_compliant = true;
        $this->def_qty = '0';
        $this->def_rework_qty = '0';
        $this->def_is_repeated = false;
        $this->def_investigation_status = InvestigationStatus::VERIFIED->value;
        $this->showInspectionModal = true;
    }

    public function selectInspectionEmployee(int $employeeId): void
    {
        $emp = Employee::query()->with('department:id,name')->find($employeeId);
        if (! $emp) {
            return;
        }
        $this->insp_employee_id = (string) $emp->id;
        $deptName = $emp->department?->name ?? '—';
        $this->insp_employee_label = "{$emp->full_name} ({$emp->employee_code} · {$deptName})";
        $this->insp_employee_query = '';
        $this->resetErrorBag('insp_employee_id');
    }

    public function clearInspectionEmployee(): void
    {
        $this->insp_employee_id = '';
        $this->insp_employee_label = '';
        $this->insp_employee_query = '';
    }

    public function toggleNewStyleMode(): void
    {
        $this->addingNewStyle = ! $this->addingNewStyle;
        if ($this->addingNewStyle) {
            $this->insp_order_id = '';
        } else {
            $this->reset(['new_style_code', 'new_style_name', 'new_style_buyer']);
        }
        $this->resetErrorBag(['insp_order_id', 'new_style_code']);
    }

    public function saveQuickStyle(): void
    {
        abort_unless(Auth::user()?->can('qc.manage'), 403);

        $validated = $this->validate([
            'new_style_code' => ['required', 'string', 'min:2', 'max:60'],
            'new_style_name' => ['nullable', 'string', 'max:160'],
            'new_style_buyer' => ['nullable', 'string', 'max:120'],
        ], [
            'new_style_code.required' => 'Kode Style wajib diisi.',
        ]);

        $order = $this->findOrCreateStyleOrder(
            $validated['new_style_code'],
            $validated['new_style_name'] ?? '',
            $validated['new_style_buyer'] ?? ''
        );

        $this->insp_order_id = (string) $order->id;
        $this->addingNewStyle = false;
        $this->reset(['new_style_code', 'new_style_name', 'new_style_buyer']);
        $this->dispatch('toast', type: 'success', message: "Style {$order->style_code} ({$order->order_number}) tersimpan ke database dan siap dipilih.");
    }

    private function findOrCreateStyleOrder(string $styleCode, string $styleName = '', string $buyerName = ''): ProductionOrder
    {
        $cleanCode = strtoupper(trim($styleCode));
        $existing = ProductionOrder::query()
            ->whereRaw('UPPER(style_code) = ?', [$cleanCode])
            ->first();

        if ($existing) {
            return $existing;
        }

        $cleanName = trim($styleName) !== '' ? trim($styleName) : "Style {$cleanCode}";
        $cleanBuyer = trim($buyerName) !== '' ? trim($buyerName) : 'PT YoungHyun Star';

        $baseOrderNo = 'ORD-'.preg_replace('/[^A-Z0-9-]/', '', $cleanCode);
        $orderNo = mb_substr($baseOrderNo, 0, 50);
        if (ProductionOrder::query()->where('order_number', $orderNo)->exists()) {
            $orderNo = mb_substr($baseOrderNo, 0, 42).'-'.now()->format('His');
        }

        $startDate = $this->insp_date !== '' ? Carbon::parse($this->insp_date) : now();

        return ProductionOrder::query()->create([
            'order_number' => $orderNo,
            'buyer_name' => $cleanBuyer,
            'style_code' => $cleanCode,
            'style_name' => $cleanName,
            'order_qty' => 1000,
            'completed_qty' => 0,
            'difficulty_factor' => '1.0000',
            'start_date' => $startDate->toDateString(),
            'due_date' => $startDate->copy()->addDays(30)->toDateString(),
            'status' => ProductionOrderStatus::IN_PROGRESS,
            'created_by' => Auth::id(),
        ]);
    }

    public function saveInspection(QcService $qcService): void
    {
        abort_unless(Auth::user()?->can('qc.manage'), 403);

        // Allow direct NIK entry without clicking suggestion item (e.g., "14106", "00123", or "YHS14106")
        if ($this->insp_employee_id === '' && trim($this->insp_employee_query) !== '') {
            $q = strtoupper(trim($this->insp_employee_query));
            $digits = ltrim((string) preg_replace('/\D+/', '', $q), '0');
            $paddedDigits = $digits !== '' ? str_pad($digits, 5, '0', STR_PAD_LEFT) : '';
            $matched = Employee::query()
                ->whereRaw('UPPER(employee_code) = ?', [$q])
                ->when($digits !== '', fn ($sub) => $sub->orWhereRaw('UPPER(employee_code) = ?', ['YHS'.$digits]))
                ->when($paddedDigits !== '' && $paddedDigits !== $digits, fn ($sub) => $sub->orWhereRaw('UPPER(employee_code) = ?', ['YHS'.$paddedDigits]))
                ->first();
            if ($matched) {
                $this->selectInspectionEmployee($matched->id);
            }
        }

        // If user entered a manual new style code directly, auto-save it to production_orders first!
        if ($this->addingNewStyle && trim($this->new_style_code) !== '' && $this->insp_order_id === '') {
            $order = $this->findOrCreateStyleOrder($this->new_style_code, $this->new_style_name, $this->new_style_buyer);
            $this->insp_order_id = (string) $order->id;
            $this->addingNewStyle = false;
            $this->reset(['new_style_code', 'new_style_name', 'new_style_buyer']);
        }

        $rules = [
            'insp_employee_id' => ['required', 'exists:employees,id'],
            'insp_order_id' => ['required', 'exists:production_orders,id'],
            'insp_operation_id' => ['required', 'exists:production_operations,id'],
            'insp_date' => ['required', 'date'],
            'insp_qty' => ['required', 'integer', 'min:1'],
            'insp_notes' => ['nullable', 'string', 'max:500'],
            'def_qty' => ['required', 'integer', 'min:0', 'lte:insp_qty'],
            'def_rework_qty' => ['required', 'integer', 'min:0'],
        ];

        if ((int) $this->def_qty > 0) {
            $rules['def_category_id'] = ['nullable', 'exists:defect_categories,id'];
            $rules['def_root_cause_id'] = ['nullable', 'exists:defect_root_causes,id'];
            $rules['def_investigation_status'] = ['required', Rule::enum(InvestigationStatus::class)];
        }

        $validated = $this->validate($rules, [
            'insp_employee_id.required' => 'Operator / karyawan wajib dipilih (ketik NIK atau nama lalu klik pilih).',
            'insp_order_id.required' => 'Style / Production Order wajib dipilih atau ditambahkan.',
            'insp_operation_id.required' => 'Operasi wajib dipilih.',
            'def_qty.lte' => 'Jumlah defect tidak boleh melebihi kuantitas inspeksi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['insp_employee_id']);

        $defects = [];
        if ((int) $validated['def_qty'] > 0 && ! empty($validated['def_category_id'])) {
            $defects[] = [
                'defect_category_id' => (int) $validated['def_category_id'],
                'root_cause_id' => ! empty($validated['def_root_cause_id']) ? (int) $validated['def_root_cause_id'] : null,
                'defect_qty' => (int) $validated['def_qty'],
                'rework_qty' => (int) $validated['def_rework_qty'],
                'is_repeated_defect' => $this->def_is_repeated,
                'investigation_status' => $validated['def_investigation_status'],
                'investigation_notes' => $this->def_notes ?: null,
            ];
        }

        $qcService->recordInspection($employee, [
            'production_order_id' => (int) $validated['insp_order_id'],
            'operation_id' => (int) $validated['insp_operation_id'],
            'inspection_date' => $validated['insp_date'],
            'inspection_qty' => (int) $validated['insp_qty'],
            'defect_qty' => (int) $validated['def_qty'],
            'self_detected_qty' => 0,
            'quality_compliance_flag' => $this->insp_quality_compliant,
            'notes' => $validated['insp_notes'] ?: null,
        ], $defects);

        $this->showInspectionModal = false;
        $this->dispatch('toast', type: 'success', message: "Hasil inspeksi QC untuk {$employee->full_name} berhasil dicatat.");
    }

    // --- Investigate / Re-Attribute Defect Root Cause ---
    public function openInvestigateModal(int $defectId): void
    {
        abort_unless(Auth::user()?->can('qc.investigate'), 403);
        $defect = DefectRecord::query()->with(['employee', 'category', 'rootCause'])->findOrFail($defectId);

        $this->resetValidation();
        $this->investigatingDefectId = $defect->id;
        $this->investigatingDefectSummary = "{$defect->employee->full_name} ({$defect->employee->employee_code}) · {$defect->category->name} ({$defect->defect_qty} pcs) · Awal: {$defect->rootCause->name}";
        $this->inv_root_cause_id = (string) $defect->root_cause_id;
        $this->inv_status = InvestigationStatus::REATTRIBUTED->value;
        $this->inv_notes = (string) ($defect->investigation_notes ?? '');
        $this->showInvestigateModal = true;
    }

    public function submitInvestigation(QcService $qcService): void
    {
        abort_unless(Auth::user()?->can('qc.investigate'), 403);

        $validated = $this->validate([
            'inv_root_cause_id' => ['required', 'exists:defect_root_causes,id'],
            'inv_status' => ['required', Rule::enum(InvestigationStatus::class)],
            'inv_notes' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'inv_notes.required' => 'Catatan hasil investigasi wajib diisi untuk jejak audit.',
        ]);

        $defect = DefectRecord::query()->findOrFail($this->investigatingDefectId);

        $updated = $qcService->investigateDefect(
            $defect,
            (int) $validated['inv_root_cause_id'],
            InvestigationStatus::from($validated['inv_status']),
            $validated['inv_notes']
        );

        $this->showInvestigateModal = false;
        $impact = $updated->affects_operator_score ? 'Memengaruhi skor operator' : 'Dikecualikan dari penalti operator';
        $this->dispatch('toast', type: 'success', message: "Hasil investigasi disimpan ({$updated->rootCause->name} — {$impact}).");
    }

    public function render(QcScoringService $scoringService): View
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

        $deptIdsWithLineQc = LineQcInspection::query()
            ->whereDate('inspection_date', '>=', $startStr)
            ->whereDate('inspection_date', '<=', $endStr)
            ->distinct()
            ->pluck('department_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $prodLines = $prodDepartments
            ->filter(static fn (Department $d): bool => ((int) $d->getAttribute('active_employees_count')) > 0 || in_array($d->id, $deptIdsWithLineQc, true))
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
        $totalActualDefects = 0;
        $totalLineInspectedQty = 0;
        $activeLinesWithQc = 0;
        $evalCache = [];
        $lineQcSummaries = [];

        if ($smvEnabled) {
            $idsWithQc = QcInspection::query()
                ->whereDate('inspection_date', '>=', $startStr)
                ->whereDate('inspection_date', '<=', $endStr)
                ->distinct()
                ->pluck('employee_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            if (! empty($idsWithQc)) {
                $withDataEmployees = (clone $baseEmpQuery)
                    ->whereIn('id', $idsWithQc)
                    ->orderBy('employee_code')
                    ->limit(250)
                    ->get();

                foreach ($withDataEmployees as $emp) {
                    $ev = $scoringService->evaluate($emp, $periodStart, $periodEnd);
                    $evalCache[$emp->id] = $ev;
                    if ($ev['is_complete'] && $ev['total_score'] !== null) {
                        $completeCount++;
                        $scoreSum = bcadd($scoreSum, $ev['total_score'], 4);
                        $totalActualDefects += (int) ($ev['metrics']['actual_defect_qty'] ?? 0);
                    }
                }
            }
        } else {
            $filteredLines = $prodLines
                ->when($this->filterDepartmentId !== '', fn ($c) => $c->where('id', (int) $this->filterDepartmentId))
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
                $lineQcSummaries[] = [
                    'department' => $line,
                    'active_employees' => (int) $line->getAttribute('active_employees_count'),
                    'summary' => $summary,
                ];
                if ($summary['has_data'] && $summary['total_score'] !== null) {
                    $activeLinesWithQc++;
                    $scoreSum = bcadd($scoreSum, $summary['total_score'], 4);
                    $totalActualDefects += $summary['actual_defect_qty'];
                    $totalLineInspectedQty += $summary['total_inspected_qty'];
                }
            }

            if (! empty($deptIdsWithLineQc)) {
                $completeCandidates = (clone $baseEmpQuery)
                    ->whereIn('department_id', $deptIdsWithLineQc)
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
        $avgQcScore = $smvEnabled
            ? ($completeCount > 0 ? bcdiv($scoreSum, (string) $completeCount, 2) : null)
            : ($activeLinesWithQc > 0 ? bcdiv($scoreSum, (string) $activeLinesWithQc, 2) : null);

        $evaluatedRows = [];
        $employeesPaginator = null;
        if ($this->activeTab === 'scores') {
            $orderedQuery = clone $baseEmpQuery;
            if ($smvEnabled && ! empty($idsWithQc ?? [])) {
                $idList = implode(',', $idsWithQc);
                $orderedQuery->orderByRaw("CASE WHEN id IN ({$idList}) THEN 0 ELSE 1 END");
            } elseif (! $smvEnabled && ! empty($deptIdsWithLineQc)) {
                $deptList = implode(',', $deptIdsWithLineQc);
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

        $empSearchQuery = trim($this->insp_employee_query);
        $modalEmployeeSuggestions = collect();
        if ($this->showInspectionModal && $this->insp_employee_id === '') {
            $modalEmployeeSuggestions = Employee::query()
                ->with(['department:id,name', 'position:id,name'])
                ->whereIn('employment_status', $activeStatuses)
                ->when($empSearchQuery !== '', function ($q) use ($empSearchQuery): void {
                    $like = '%'.$empSearchQuery.'%';
                    $digits = ltrim((string) preg_replace('/\D+/', '', $empSearchQuery), '0');
                    $q->where(function ($sub) use ($like, $digits): void {
                        $sub->where('employee_code', 'ilike', $like)
                            ->orWhere('full_name', 'ilike', $like)
                            ->orWhereHas('department', fn ($dq) => $dq->where('name', 'ilike', $like));
                        if ($digits !== '') {
                            $sub->orWhere('employee_code', 'ilike', '%'.$digits.'%');
                        }
                    });
                }, fn ($q) => $q->when($prodDeptIds !== [], fn ($sub) => $sub->whereIn('department_id', $prodDeptIds)))
                ->orderBy('employee_code')
                ->limit(10)
                ->get(['id', 'employee_code', 'full_name', 'department_id', 'position_id']);
        }
        $openInvestigations = DefectRecord::query()
            ->where('investigation_status', InvestigationStatus::UNDER_INVESTIGATION->value)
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

        $inspections = null;
        $lineInspections = null;
        if ($this->activeTab === 'inspections') {
            if ($smvEnabled) {
                $inspections = QcInspection::query()
                    ->with(['employee.department', 'employee.section', 'order', 'operation', 'inspector', 'defectRecords.rootCause'])
                    ->whereDate('inspection_date', '>=', $startStr)
                    ->whereDate('inspection_date', '<=', $endStr)
                    ->when($this->filterDepartmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->filterDepartmentId)))
                    ->when($this->filterSectionId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('section_id', (int) $this->filterSectionId)))
                    ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                    ->orderByDesc('inspection_date')
                    ->orderByDesc('id')
                    ->paginate(15);
            } else {
                $lineInspections = LineQcInspection::query()
                    ->with(['department', 'order', 'defectCategory', 'inspector'])
                    ->whereDate('inspection_date', '>=', $startStr)
                    ->whereDate('inspection_date', '<=', $endStr)
                    ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
                    ->when($this->search !== '', function ($q) use ($term): void {
                        $q->where(function ($sub) use ($term): void {
                            $sub->where('style_code', 'ilike', $term)
                                ->orWhereHas('department', fn ($d) => $d->where('name', 'ilike', $term)->orWhere('code', 'ilike', $term))
                                ->orWhereHas('order', fn ($o) => $o->where('order_number', 'ilike', $term)->orWhere('style_code', 'ilike', $term));
                        });
                    })
                    ->orderByDesc('inspection_date')
                    ->orderByDesc('id')
                    ->paginate(15);
            }
        }

        $defects = ($smvEnabled && $this->activeTab === 'defects')
            ? DefectRecord::query()
                ->with(['employee.department', 'employee.section', 'inspection.order', 'category', 'rootCause', 'investigatedByUser'])
                ->whereHas('inspection', fn ($q) => $q->whereDate('inspection_date', '>=', $startStr)->whereDate('inspection_date', '<=', $endStr))
                ->when($this->filterCauseGroup !== '', fn ($q) => $q->whereHas('rootCause', fn ($r) => $r->where('cause_group', $this->filterCauseGroup)))
                ->when($this->filterInvestigationStatus !== '', fn ($q) => $q->where('investigation_status', $this->filterInvestigationStatus))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        $lineQcModalPreview = null;
        if ($this->showLineInspectionModal && is_numeric($this->lqc_inspection_qty) && (int) $this->lqc_inspection_qty > 0) {
            $iq = (int) $this->lqc_inspection_qty;
            $dq = max(0, min($iq, (int) ($this->lqc_defect_qty ?: 0)));
            $rq = max(0, min($iq, (int) ($this->lqc_rework_qty ?: 0)));
            $lineQcModalPreview = [
                'defect_pct' => round(($dq / $iq) * 100, 2),
                'fpy_pct' => round((($iq - $dq) / $iq) * 100, 2),
                'rework_pct' => round(($rq / $iq) * 100, 2),
            ];
        }

        return view('livewire.qc.qc-assessment-center', [
            'smvEnabled' => $smvEnabled,
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'lineQcSummaries' => $lineQcSummaries,
            'activeLinesWithQc' => $activeLinesWithQc,
            'totalLineInspectedQty' => $totalLineInspectedQty,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgQcScore' => $avgQcScore,
            'totalActualDefects' => $totalActualDefects,
            'openInvestigations' => $openInvestigations,
            'detailRow' => $detailRow,
            'inspections' => $inspections,
            'lineInspections' => $lineInspections,
            'lineQcModalPreview' => $lineQcModalPreview,
            'defects' => $defects,
            'prodDepartments' => $prodDepartments,
            'prodLines' => $prodLines,
            'prodSections' => $prodSections,
            'modalEmployeeSuggestions' => $modalEmployeeSuggestions,
            'orders' => ProductionOrder::query()->orderByDesc('id')->get(),
            'operations' => $smvEnabled ? ProductionOperation::query()->with('section')->orderBy('operation_code')->get() : collect(),
            'defectCategories' => DefectCategory::query()->where('is_active', true)->orderBy('code')->get(),
            'rootCauses' => DefectRootCause::query()->where('is_active', true)->orderBy('id')->get(),
            'causeGroups' => RootCauseGroup::cases(),
            'investigationStatuses' => InvestigationStatus::cases(),
        ])->layout('layouts.app', [
            'title' => $smvEnabled ? 'Penilaian QC Berbasis Inspeksi Aktual' : 'Penilaian QC per Line (Inspeksi Aktual)',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'Penilaian QC'],
            ],
        ]);
    }
}
