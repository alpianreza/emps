<?php

namespace App\Livewire\Reports;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Organization\Models\Department;
use App\Modules\PermanentEmployment\Models\PermanentRecommendation;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class ReportsCenter extends Component
{
    public string $periodId = '';

    public string $departmentId = '';

    public string $rankingBasis = 'cumulative';

    public string $selectedEmployeeId = '';

    public function mount(): void
    {
        $latest = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        if ($latest) {
            $this->periodId = (string) $latest->id;
        }

        $firstEmployee = Employee::query()
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->orderBy('employee_code')
            ->first();
        if ($firstEmployee) {
            $this->selectedEmployeeId = (string) $firstEmployee->id;
        }
    }

    public function render(): View
    {
        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->get();
        $selectedPeriod = $this->periodId !== ''
            ? $periods->firstWhere('id', (int) $this->periodId)
            : $periods->first();

        $departments = Department::query()->where('is_active', true)->orderBy('name')->get();
        $scoredIds = $selectedPeriod
            ? AssessmentResult::query()->where('assessment_period_id', $selectedPeriod->id)->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all()
            : [];

        $empQuery = Employee::query()
            ->with('department')
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->when($this->departmentId !== '', fn ($q) => $q->where('department_id', (int) $this->departmentId));

        if (! empty($scoredIds)) {
            $idList = implode(',', array_slice($scoredIds, 0, 200));
            $empQuery->orderByRaw("CASE WHEN id IN ({$idList}) THEN 0 ELSE 1 END");
        }

        $employees = $empQuery->orderBy('full_name')->limit(150)->get(['id', 'employee_code', 'full_name', 'department_id']);

        if ($employees->isNotEmpty() && ! $employees->contains('id', (int) $this->selectedEmployeeId)) {
            $this->selectedEmployeeId = (string) $employees->first()->id;
        }

        $completeCount = 0;
        $pendingCount = 0;
        $eligibleCount = 0;
        $snapshotCount = 0;

        if ($selectedPeriod) {
            $baseResults = AssessmentResult::query()
                ->where('assessment_period_id', $selectedPeriod->id)
                ->when($this->departmentId !== '', fn ($q) => $q->where('department_id_at_period', (int) $this->departmentId));

            $completeCount = (clone $baseResults)->where('completeness_status', CompletenessStatus::COMPLETE->value)->count();
            $pendingCount = (clone $baseResults)->where('completeness_status', CompletenessStatus::PENDING_ASSESSMENT->value)->count();

            $eligibleCount = PermanentRecommendation::query()
                ->where('assessment_period_id', $selectedPeriod->id)
                ->where('eligibility_passed', true)
                ->when($this->departmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->departmentId)))
                ->count();

            $snapshotCount = AssessmentSnapshot::query()
                ->where('assessment_period_id', $selectedPeriod->id)
                ->count();
        }

        return view('livewire.reports.reports-center', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'departments' => $departments,
            'employees' => $employees,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'eligibleCount' => $eligibleCount,
            'snapshotCount' => $snapshotCount,
        ])->layout('layouts.app', [
            'title' => 'Pusat Laporan & Ekspor',
            'breadcrumbs' => [
                ['label' => 'Evaluasi & Keputusan'],
                ['label' => 'Pusat Laporan PDF/Excel'],
            ],
        ]);
    }
}
