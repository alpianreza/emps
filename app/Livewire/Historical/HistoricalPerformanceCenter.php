<?php

namespace App\Livewire\Historical;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Historical\Enums\TrendDirection;
use App\Modules\Historical\Models\EmployeePerformanceHistory;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Organization\Models\Department;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithPagination;

class HistoricalPerformanceCenter extends Component
{
    use WithPagination;

    public string $search = '';

    public string $filterDepartmentId = '';

    public string $filterTrend = '';

    public ?int $detailEmployeeId = null;

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('scoring.view'), 403);
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterDepartmentId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterTrend(): void
    {
        $this->resetPage();
    }

    public function syncAllHistory(HistoricalPerformanceService $service): void
    {
        abort_unless(Auth::user()?->can('scoring.run'), 403);
        $summary = $service->syncAllEmployees();
        $this->dispatch(
            'toast',
            type: 'success',
            message: "Histori multi-tahun disinkronkan ({$summary['with_history_count']} karyawan memiliki data historis, {$summary['multi_year_count']} multi-tahun)."
        );
    }

    public function openTimeline(int $employeeId): void
    {
        $this->detailEmployeeId = $employeeId;
    }

    public function closeTimeline(): void
    {
        $this->detailEmployeeId = null;
    }

    public function render(HistoricalPerformanceService $service): View
    {
        $term = '%'.trim($this->search).'%';
        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];

        // Fast KPI stats computed directly from employee_performance_history (1 query instead of 1,196 loops)
        $historyStatsRows = EmployeePerformanceHistory::query()
            ->selectRaw('employee_id, COUNT(*) as years_count, MAX(cumulative_score) as cumulative_score, MAX(trend_direction) as trend_direction')
            ->whereHas('employee', function ($q) use ($activeStatuses, $term): void {
                $q->whereIn('employment_status', $activeStatuses)
                    ->when($this->filterDepartmentId !== '', fn ($sub) => $sub->where('department_id', (int) $this->filterDepartmentId))
                    ->when($this->search !== '', fn ($sub) => $sub->where(fn ($s) => $s->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)));
            })
            ->groupBy('employee_id')
            ->orderByDesc('cumulative_score')
            ->get();

        $withHistoryCount = 0;
        $multiYear3PlusCount = 0;
        $improvingCount = 0;
        $cumulativeSum = '0.0000';
        $idsWithHistory = [];
        $idsMatchingTrend = [];

        foreach ($historyStatsRows as $hr) {
            $empId = (int) $hr->employee_id;
            $idsWithHistory[] = $empId;
            $trendVal = $hr->trend_direction instanceof TrendDirection
                ? $hr->trend_direction->value
                : (string) $hr->trend_direction;

            if ($hr->cumulative_score !== null) {
                $withHistoryCount++;
                $cumulativeSum = bcadd($cumulativeSum, number_format((float) $hr->cumulative_score, 4, '.', ''), 4);
                if ((int) $hr->years_count >= 3) {
                    $multiYear3PlusCount++;
                }
                if ($trendVal === TrendDirection::IMPROVING->value) {
                    $improvingCount++;
                }
            }

            if ($this->filterTrend !== '' && $trendVal === $this->filterTrend) {
                $idsMatchingTrend[] = $empId;
            }
        }

        $avgCumulativeScore = $withHistoryCount > 0 ? bcdiv($cumulativeSum, (string) $withHistoryCount, 2) : null;

        // Paginate active employees (20/page), sorting employees WITH history first
        $empQuery = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
            ->when($this->search !== '', function ($q) use ($term): void {
                $q->where(function ($sub) use ($term): void {
                    $sub->where('full_name', 'ilike', $term)
                        ->orWhere('employee_code', 'ilike', $term);
                });
            });

        if ($this->filterTrend !== '') {
            if ($this->filterTrend === TrendDirection::INSUFFICIENT_DATA->value) {
                if (! empty($idsWithHistory)) {
                    $empQuery->whereNotIn('id', $idsWithHistory);
                }
            } else {
                $empQuery->whereIn('id', ! empty($idsMatchingTrend) ? $idsMatchingTrend : [0]);
            }
        } elseif (! empty($idsWithHistory)) {
            $orderCases = [];
            foreach (array_slice($idsWithHistory, 0, 200) as $idx => $id) {
                $orderCases[] = "WHEN {$id} THEN {$idx}";
            }
            $empQuery->orderByRaw('CASE id '.implode(' ', $orderCases).' ELSE 999999 END');
        }

        $employeesPaginator = $empQuery->orderBy('employee_code')->paginate(20);

        $rows = [];
        foreach ($employeesPaginator->items() as $emp) {
            $rows[] = [
                'employee' => $emp,
                'summary' => $service->getEmployeeHistoricalSummary($emp),
            ];
        }

        $detailRow = null;
        if ($this->detailEmployeeId) {
            $dEmp = Employee::query()->with(['department', 'section', 'position'])->find($this->detailEmployeeId);
            if ($dEmp) {
                $detailRow = [
                    'employee' => $dEmp,
                    'summary' => $service->getEmployeeHistoricalSummary($dEmp),
                ];
            }
        }

        return view('livewire.historical.historical-performance-center', [
            'rows' => $rows,
            'employeesPaginator' => $employeesPaginator,
            'withHistoryCount' => $withHistoryCount,
            'multiYear3PlusCount' => $multiYear3PlusCount,
            'improvingCount' => $improvingCount,
            'avgCumulativeScore' => $avgCumulativeScore,
            'detailRow' => $detailRow,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'trends' => TrendDirection::cases(),
        ])->layout('layouts.app', [
            'title' => 'Histori Performa Multi-Tahun',
            'breadcrumbs' => [
                ['label' => 'Evaluasi & Keputusan'],
                ['label' => 'Histori Performa'],
            ],
        ]);
    }
}
