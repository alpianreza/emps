<?php

namespace App\Livewire\Dashboard;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeMovement;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Historical\Models\EmployeePerformanceHistory;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\EmployeeSkill;
use App\Modules\Organization\Models\Department;
use App\Modules\PermanentEmployment\Enums\ScoreCategory;
use App\Modules\PermanentEmployment\Models\PermanentRecommendation;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class Overview extends Component
{
    public string $selectedPeriodId = '';

    public function mount(): mixed
    {
        $user = Auth::user();
        if ($user && $user->isSelfServiceOnly()) {
            return $this->redirectRoute('my-profile');
        }

        $latest = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        if ($latest) {
            $this->selectedPeriodId = (string) $latest->id;
        }

        return null;
    }

    public function render(): View
    {
        $warningDays = (int) SystemSetting::getValue('contract_expiry_warning_days', 60);
        $minTenureMonths = (int) SystemSetting::getValue('min_tenure_months_for_kartap', 24);
        $tenureCutoff = now()->subMonths($minTenureMonths)->toDateString();

        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];

        $periods = AssessmentPeriod::query()
            ->orderByDesc('end_date')
            ->orderByDesc('id')
            ->get();

        $selectedPeriod = $this->selectedPeriodId !== ''
            ? $periods->firstWhere('id', (int) $this->selectedPeriodId)
            : $periods->first();

        $periodStart = $selectedPeriod?->start_date?->toDateString() ?? '2026-11-01';
        $periodEnd = $selectedPeriod?->end_date?->toDateString() ?? '2026-11-30';

        $totalEmployees = Employee::query()
            ->whereIn('employment_status', $activeStatuses)
            ->count();

        $contractEmployees = Employee::query()
            ->whereIn('employment_status', $activeStatuses)
            ->where('employment_type', EmploymentType::PKWT->value)
            ->count();

        $permanentEmployees = Employee::query()
            ->whereIn('employment_status', $activeStatuses)
            ->where('employment_type', EmploymentType::PKWTT->value)
            ->count();

        $potentialPermanentCount = Employee::query()
            ->where('employment_status', EmploymentStatus::ACTIVE->value)
            ->where('employment_type', EmploymentType::PKWT->value)
            ->whereDate('join_date', '<=', $tenureCutoff)
            ->count();

        $expiringContracts = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->where('employment_type', EmploymentType::PKWT->value)
            ->whereNotNull('contract_end')
            ->whereDate('contract_end', '>=', now()->toDateString())
            ->whereDate('contract_end', '<=', now()->addDays($warningDays)->toDateString())
            ->orderBy('contract_end')
            ->limit(6)
            ->get();

        $expiringCount = Employee::query()
            ->whereIn('employment_status', $activeStatuses)
            ->where('employment_type', EmploymentType::PKWT->value)
            ->whereNotNull('contract_end')
            ->whereDate('contract_end', '>=', now()->toDateString())
            ->whereDate('contract_end', '<=', now()->addDays($warningDays)->toDateString())
            ->count();

        $departmentBreakdown = Department::query()
            ->withCount(['employees' => function ($query) use ($activeStatuses): void {
                $query->whereIn('employment_status', $activeStatuses);
            }])
            ->orderByDesc('employees_count')
            ->get()
            ->filter(static fn (Department $dept): bool => $dept->employees_count > 0)
            ->values();

        $typeCounts = [
            'PKWT' => $contractEmployees,
            'Tetap (PKWTT)' => $permanentEmployees,
            'Percobaan' => Employee::query()->whereIn('employment_status', $activeStatuses)->where('employment_type', EmploymentType::PROBATION->value)->count(),
            'Harian Lepas' => Employee::query()->whereIn('employment_status', $activeStatuses)->where('employment_type', EmploymentType::DAILY->value)->count(),
        ];

        $recentMovements = EmployeeMovement::query()
            ->with(['employee', 'fromDepartment', 'toDepartment', 'fromPosition', 'toPosition', 'toSection'])
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->limit(6)
            ->get();

        // 6-source operational completeness indicators for selected period
        $hrdEmployeesWithAttendance = AttendanceRecord::query()
            ->whereDate('attendance_date', '>=', $periodStart)
            ->whereDate('attendance_date', '<=', $periodEnd)
            ->distinct('employee_id')
            ->count('employee_id');

        $prodDeptIds = Department::query()
            ->where(function ($q): void {
                $q->whereIn('code', ['PROD', 'CUT', 'PCK', 'IRN', 'FIN', 'WSH', 'AWSH'])
                    ->orWhere('code', 'like', 'SEW-%');
            })
            ->pluck('id');
        $prodEmployeesTotal = $prodDeptIds->isNotEmpty()
            ? Employee::query()->whereIn('employment_status', $activeStatuses)->whereIn('department_id', $prodDeptIds)->count()
            : 0;
        $prodEmployeesWithOutput = ProductionRecord::query()
            ->whereDate('record_date', '>=', $periodStart)
            ->whereDate('record_date', '<=', $periodEnd)
            ->distinct('employee_id')
            ->count('employee_id');

        $qcEmployeesInspected = QcInspection::query()
            ->whereDate('inspection_date', '>=', $periodStart)
            ->whereDate('inspection_date', '<=', $periodEnd)
            ->distinct('employee_id')
            ->count('employee_id');

        $ieSkilledIds = EmployeeSkill::query()->distinct()->pluck('employee_id');
        $ieEmployeesComplete = EfficiencyRecord::query()
            ->whereIn('employee_id', $ieSkilledIds)
            ->whereDate('period_date', '>=', $periodStart)
            ->whereDate('period_date', '<=', $periodEnd)
            ->distinct('employee_id')
            ->count('employee_id');

        $hseEmployeesInspected = SafetyInspection::query()
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereNotNull('employee_id')
            ->whereDate('inspection_date', '>=', $periodStart)
            ->whereDate('inspection_date', '<=', $periodEnd)
            ->distinct('employee_id')
            ->count('employee_id');

        $fiveSEmployeesAudited = FiveSAudit::query()
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereNotNull('employee_id')
            ->whereDate('audit_date', '>=', $periodStart)
            ->whereDate('audit_date', '<=', $periodEnd)
            ->distinct('employee_id')
            ->count('employee_id');

        // Executive scoring analytics for selected period
        $periodResults = $selectedPeriod
            ? AssessmentResult::query()
                ->with(['employee', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod'])
                ->where('assessment_period_id', $selectedPeriod->id)
                ->get()
            : collect();

        $completeResults = $periodResults->filter(
            static fn (AssessmentResult $r): bool => $r->completeness_status === CompletenessStatus::COMPLETE && $r->final_score !== null
        );
        $pendingResults = $periodResults->filter(
            static fn (AssessmentResult $r): bool => $r->completeness_status !== CompletenessStatus::COMPLETE || $r->final_score === null
        )->values();

        $scoringCompleteCount = $completeResults->count();
        $scoringPendingCount = $periodResults->isNotEmpty() ? $pendingResults->count() : $totalEmployees;

        // Company average score via bcmath
        $companyAverageScore = null;
        if ($scoringCompleteCount > 0) {
            $sum = '0.0000';
            foreach ($completeResults as $res) {
                $sum = bcadd($sum, number_format((float) $res->final_score, 4, '.', ''), 4);
            }
            $companyAverageScore = bcadd(bcdiv($sum, (string) $scoringCompleteCount, 4), '0.005', 2);
        }
        $companyScoreCategory = ScoreCategory::fromScore($companyAverageScore);

        // Chart 1: Score Distribution across all 6 bands + Pending Data
        $bandOrder = [
            ScoreCategory::OUTSTANDING,
            ScoreCategory::PRIORITY_RECOMMENDED,
            ScoreCategory::RECOMMENDED,
            ScoreCategory::CONSIDERATION,
            ScoreCategory::FURTHER_EVALUATION,
            ScoreCategory::NOT_RECOMMENDED,
            ScoreCategory::PENDING_DATA,
        ];
        $bandCountsMap = [];
        foreach ($bandOrder as $band) {
            $bandCountsMap[$band->value] = 0;
        }
        foreach ($periodResults as $res) {
            $scoreStr = $res->completeness_status === CompletenessStatus::COMPLETE && $res->final_score !== null
                ? number_format((float) $res->final_score, 2, '.', '')
                : null;
            $cat = ScoreCategory::fromScore($scoreStr);
            $bandCountsMap[$cat->value]++;
        }

        $scoreDistLabels = [
            'Outstanding (95–100)',
            'Priority (90–94.99)',
            'Recommended (85–89.99)',
            'Consideration (80–84.99)',
            'Further Eval (70–79.99)',
            'Not Rec (<70)',
            'Pending Data',
        ];
        $scoreDistCounts = array_values($bandCountsMap);
        $scoreDistColors = ['#047857', '#10b981', '#2563eb', '#0284c7', '#d97706', '#dc2626', '#94a3b8'];

        // Chart 2: Department Performance Comparison (bcmath average per department)
        $unitGrouped = [];
        foreach ($completeResults as $res) {
            $label = $res->departmentAtPeriod?->name ?? 'Lainnya';
            if (! isset($unitGrouped[$label])) {
                $unitGrouped[$label] = ['sum' => '0.0000', 'count' => 0];
            }
            $unitGrouped[$label]['sum'] = bcadd($unitGrouped[$label]['sum'], number_format((float) $res->final_score, 4, '.', ''), 4);
            $unitGrouped[$label]['count']++;
        }

        $unitPerfRows = [];
        foreach ($unitGrouped as $label => $bucket) {
            $avg = bcadd(bcdiv($bucket['sum'], (string) $bucket['count'], 4), '0.005', 2);
            $unitPerfRows[] = ['label' => $label, 'avg' => (float) $avg, 'count' => $bucket['count']];
        }
        usort($unitPerfRows, static fn (array $a, array $b): int => $b['avg'] <=> $a['avg']);

        $unitPerfLabels = array_column($unitPerfRows, 'label');
        $unitPerfScores = array_column($unitPerfRows, 'avg');

        // Chart 3: Multi-Year Company Performance Trend (employee_performance_history grouped by year)
        $historyRows = EmployeePerformanceHistory::query()
            ->orderBy('assessment_year')
            ->get(['assessment_year', 'average_score']);

        $yearBuckets = [];
        foreach ($historyRows as $h) {
            $yr = (string) $h->assessment_year;
            if (! isset($yearBuckets[$yr])) {
                $yearBuckets[$yr] = ['sum' => '0.0000', 'count' => 0];
            }
            $yearBuckets[$yr]['sum'] = bcadd($yearBuckets[$yr]['sum'], number_format((float) $h->average_score, 4, '.', ''), 4);
            $yearBuckets[$yr]['count']++;
        }
        ksort($yearBuckets);

        $multiYearLabels = [];
        $multiYearAverages = [];
        $multiYearCounts = [];
        foreach ($yearBuckets as $yr => $bucket) {
            $multiYearLabels[] = $yr;
            $multiYearAverages[] = (float) bcadd(bcdiv($bucket['sum'], (string) $bucket['count'], 4), '0.005', 2);
            $multiYearCounts[] = $bucket['count'];
        }

        // Top Candidates for Permanent Employment (PKWTT) for selected period (or latest available)
        $recPeriodId = $selectedPeriod?->id;
        $topPermanentCandidates = PermanentRecommendation::query()
            ->with(['employee.department', 'employee.section', 'employee.position', 'period'])
            ->when($recPeriodId, fn ($q) => $q->where('assessment_period_id', $recPeriodId))
            ->where('eligibility_passed', true)
            ->orderByDesc('cumulative_score')
            ->limit(6)
            ->get();

        if ($topPermanentCandidates->isEmpty()) {
            $topPermanentCandidates = PermanentRecommendation::query()
                ->with(['employee.department', 'employee.section', 'employee.position', 'period'])
                ->where('eligibility_passed', true)
                ->orderByDesc('assessment_period_id')
                ->orderByDesc('cumulative_score')
                ->limit(6)
                ->get();
        }

        $eligiblePermanentCount = PermanentRecommendation::query()
            ->when($recPeriodId, fn ($q) => $q->where('assessment_period_id', $recPeriodId))
            ->where('eligibility_passed', true)
            ->count();

        $pendingSample = $pendingResults->take(6);

        return view('livewire.dashboard.overview', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'totalEmployees' => $totalEmployees,
            'hrdEmployeesWithAttendance' => $hrdEmployeesWithAttendance,
            'prodEmployeesWithOutput' => $prodEmployeesWithOutput,
            'prodEmployeesTotal' => $prodEmployeesTotal,
            'qcEmployeesInspected' => $qcEmployeesInspected,
            'ieEmployeesComplete' => $ieEmployeesComplete,
            'hseEmployeesInspected' => $hseEmployeesInspected,
            'fiveSEmployeesAudited' => $fiveSEmployeesAudited,
            'scoringCompleteCount' => $scoringCompleteCount,
            'scoringPendingCount' => $scoringPendingCount,
            'companyAverageScore' => $companyAverageScore,
            'companyScoreCategory' => $companyScoreCategory,
            'contractEmployees' => $contractEmployees,
            'permanentEmployees' => $permanentEmployees,
            'potentialPermanentCount' => $potentialPermanentCount,
            'eligiblePermanentCount' => $eligiblePermanentCount,
            'expiringCount' => $expiringCount,
            'warningDays' => $warningDays,
            'minTenureMonths' => $minTenureMonths,
            'expiringContracts' => $expiringContracts,
            'topPermanentCandidates' => $topPermanentCandidates,
            'pendingSample' => $pendingSample,
            'recentMovements' => $recentMovements,
            'scoreDistLabels' => $scoreDistLabels,
            'scoreDistCounts' => $scoreDistCounts,
            'scoreDistColors' => $scoreDistColors,
            'unitPerfLabels' => $unitPerfLabels,
            'unitPerfScores' => $unitPerfScores,
            'multiYearLabels' => $multiYearLabels,
            'multiYearAverages' => $multiYearAverages,
            'multiYearCounts' => $multiYearCounts,
            'departmentLabels' => $departmentBreakdown->pluck('name')->all(),
            'departmentCounts' => $departmentBreakdown->pluck('employees_count')->all(),
            'typeLabels' => array_keys($typeCounts),
            'typeCounts' => array_values($typeCounts),
        ])->layout('layouts.app', [
            'title' => 'Dashboard Eksekutif',
            'breadcrumbs' => [['label' => 'Dashboard Eksekutif']],
        ]);
    }
}
