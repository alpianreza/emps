<?php

namespace App\Livewire\Qc;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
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

    public string $insp_self_detected = '0';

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
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['scores', 'inspections', 'defects', 'reference'], true)) {
            $this->activeTab = $tab;
            $this->resetPage();
        }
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
        $this->insp_self_detected = '0';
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
            'insp_self_detected' => ['required', 'integer', 'min:0'],
            'insp_notes' => ['nullable', 'string', 'max:500'],
            'def_qty' => ['required', 'integer', 'min:0', 'lte:insp_qty'],
            'def_rework_qty' => ['required', 'integer', 'min:0'],
        ];

        if ((int) $this->def_qty > 0) {
            $rules['def_category_id'] = ['required', 'exists:defect_categories,id'];
            $rules['def_root_cause_id'] = ['required', 'exists:defect_root_causes,id'];
            $rules['def_investigation_status'] = ['required', Rule::enum(InvestigationStatus::class)];
        }

        $validated = $this->validate($rules, [
            'insp_employee_id.required' => 'Operator / karyawan wajib dipilih (ketik NIK atau nama lalu klik pilih).',
            'insp_order_id.required' => 'Style / Production Order wajib dipilih atau ditambahkan.',
            'insp_operation_id.required' => 'Operasi wajib dipilih.',
            'def_category_id.required' => 'Kategori defect wajib dipilih apabila jumlah defect > 0.',
            'def_root_cause_id.required' => 'Root cause defect wajib dipilih agar atribusi akurat.',
            'def_qty.lte' => 'Jumlah defect tidak boleh melebihi kuantitas inspeksi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['insp_employee_id']);

        $defects = [];
        if ((int) $validated['def_qty'] > 0) {
            $defects[] = [
                'defect_category_id' => (int) $validated['def_category_id'],
                'root_cause_id' => (int) $validated['def_root_cause_id'],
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
            'self_detected_qty' => (int) $validated['insp_self_detected'],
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
        $dt = Carbon::createFromFormat('Y-m', $this->selectedMonth) ?: now();
        $periodStart = Carbon::createFromDate($dt->year, $dt->month, 1)->startOfDay();
        $periodEnd = $periodStart->copy()->endOfMonth()->startOfDay();
        $term = '%'.trim($this->search).'%';

        $prodDepartments = Department::query()
            ->where('is_active', true)
            ->where(function ($q): void {
                $q->whereIn('code', ['PROD', 'CUT', 'PCK', 'IRN', 'FIN', 'WSH', 'AWSH', 'SMP'])
                    ->orWhere('code', 'like', 'SEW-%');
            })
            ->orderBy('name')
            ->get();
        $prodDeptIds = $prodDepartments->pluck('id')->all();

        $prodDept = Department::query()->where('code', 'PROD')->first();
        $prodSections = $prodDept
            ? Section::query()->where('department_id', $prodDept->id)->where('is_active', true)->orderBy('name')->get()
            : collect();

        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];
        $startStr = $periodStart->toDateString();
        $endStr = $periodEnd->toDateString();

        $idsWithQc = QcInspection::query()
            ->whereDate('inspection_date', '>=', $startStr)
            ->whereDate('inspection_date', '<=', $endStr)
            ->distinct()
            ->pluck('employee_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $baseEmpQuery = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($prodDeptIds !== [], fn ($q) => $q->whereIn('department_id', $prodDeptIds))
            ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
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
        $totalOpDefects = 0;
        $totalNonOpDefects = 0;
        $evalCache = [];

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
                    $totalOpDefects += (int) $ev['metrics']['operator_defect_qty'];
                    $totalNonOpDefects += (int) $ev['metrics']['non_operator_defect_qty'];
                }
            }
        }

        $pendingCount = max(0, $totalProdCount - $completeCount);
        $avgQcScore = $completeCount > 0 ? bcdiv($scoreSum, (string) $completeCount, 2) : null;

        $evaluatedRows = [];
        $employeesPaginator = null;
        if ($this->activeTab === 'scores') {
            $orderedQuery = clone $baseEmpQuery;
            if (! empty($idsWithQc)) {
                $idList = implode(',', $idsWithQc);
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

        $inspections = $this->activeTab === 'inspections'
            ? QcInspection::query()
                ->with(['employee.department', 'employee.section', 'order', 'operation', 'inspector', 'defectRecords.rootCause'])
                ->whereDate('inspection_date', '>=', $periodStart->toDateString())
                ->whereDate('inspection_date', '<=', $periodEnd->toDateString())
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->filterDepartmentId)))
                ->when($this->filterSectionId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('section_id', (int) $this->filterSectionId)))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('inspection_date')
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        $defects = $this->activeTab === 'defects'
            ? DefectRecord::query()
                ->with(['employee.department', 'employee.section', 'inspection.order', 'category', 'rootCause', 'investigatedByUser'])
                ->whereHas('inspection', fn ($q) => $q->whereDate('inspection_date', '>=', $periodStart->toDateString())->whereDate('inspection_date', '<=', $periodEnd->toDateString()))
                ->when($this->filterCauseGroup !== '', fn ($q) => $q->whereHas('rootCause', fn ($r) => $r->where('cause_group', $this->filterCauseGroup)))
                ->when($this->filterInvestigationStatus !== '', fn ($q) => $q->where('investigation_status', $this->filterInvestigationStatus))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('id')
                ->paginate(15)
            : null;

        return view('livewire.qc.qc-assessment-center', [
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgQcScore' => $avgQcScore,
            'totalOpDefects' => $totalOpDefects,
            'totalNonOpDefects' => $totalNonOpDefects,
            'openInvestigations' => $openInvestigations,
            'detailRow' => $detailRow,
            'inspections' => $inspections,
            'defects' => $defects,
            'prodDepartments' => $prodDepartments,
            'prodSections' => $prodSections,
            'modalEmployeeSuggestions' => $modalEmployeeSuggestions,
            'orders' => ProductionOrder::query()->orderByDesc('id')->get(),
            'operations' => ProductionOperation::query()->with('section')->orderBy('operation_code')->get(),
            'defectCategories' => DefectCategory::query()->where('is_active', true)->orderBy('code')->get(),
            'rootCauses' => DefectRootCause::query()->where('is_active', true)->orderBy('id')->get(),
            'causeGroups' => RootCauseGroup::cases(),
            'investigationStatuses' => InvestigationStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'Penilaian QC & Atribusi Defect',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'Penilaian QC'],
            ],
        ]);
    }
}
