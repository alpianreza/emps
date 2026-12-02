<?php

namespace App\Modules\Historical\Services;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeMovement;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Historical\Enums\TrendDirection;
use App\Modules\Historical\Models\EmployeePerformanceHistory;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentResult;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class HistoricalPerformanceService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Synchronize multi-year historical performance for all active & probation employees.
     *
     * @return array{employees_synced: int, with_history_count: int, multi_year_count: int}
     */
    public function syncAllEmployees(?int $actorId = null): array
    {
        $actorId ??= Auth::id();

        $employees = Employee::query()
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->orderBy('employee_code')
            ->get();

        $withHistory = 0;
        $multiYear = 0;

        foreach ($employees as $emp) {
            $summary = $this->syncEmployeeHistory($emp, $actorId, false);
            if ($summary['has_history']) {
                $withHistory++;
            }
            if ($summary['years_count'] >= 2) {
                $multiYear++;
            }
        }

        $this->auditLogService->record(
            action: 'historical_performance_batch_synced',
            auditable: EmployeePerformanceHistory::class,
            newValues: [
                'employees_synced' => $employees->count(),
                'with_history_count' => $withHistory,
                'multi_year_count' => $multiYear,
            ],
            reason: 'Sinkronisasi histori performa multi-tahun seluruh karyawan aktif (pembobotan 50%/30%/20%)',
            userId: $actorId,
        );

        return [
            'employees_synced' => $employees->count(),
            'with_history_count' => $withHistory,
            'multi_year_count' => $multiYear,
        ];
    }

    /**
     * Compute and persist multi-year historical performance for one employee from COMPLETE assessment_results.
     * Applies exact bcmath 50% / 30% / 20% weighting with automatic normalization when tenure < 3 years.
     *
     * @return array{
     *   has_history: bool,
     *   years_count: int,
     *   cumulative_score: ?string,
     *   trend_direction: TrendDirection,
     *   trend_delta: ?string,
     *   weighting_scheme_label: string,
     *   timeline: list<array<string, mixed>>
     * }
     */
    public function syncEmployeeHistory(Employee $employee, ?int $actorId = null, bool $writeAudit = true): array
    {
        $actorId ??= Auth::id();

        $completeResults = AssessmentResult::query()
            ->with(['period', 'profile', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod'])
            ->where('employee_id', $employee->id)
            ->where('completeness_status', CompletenessStatus::COMPLETE->value)
            ->whereNotNull('final_score')
            ->get()
            ->sortBy(static fn (AssessmentResult $r): string => $r->period->end_date->toDateString())
            ->values();

        if ($completeResults->isEmpty()) {
            return [
                'has_history' => false,
                'years_count' => 0,
                'cumulative_score' => null,
                'trend_direction' => TrendDirection::INSUFFICIENT_DATA,
                'trend_delta' => null,
                'weighting_scheme_label' => 'Belum Ada Data Lengkap',
                'timeline' => [],
            ];
        }

        // Group complete assessment results by calendar year
        $byYear = $completeResults->groupBy(static fn (AssessmentResult $r): int => (int) $r->period->end_date->year)->sortKeys();
        $years = $byYear->keys()->values()->all();
        $yearCount = count($years);

        // Read configurable historical weights (default 50 / 30 / 20)
        $wLatest = number_format((float) SystemSetting::getValue('historical_weight_latest_12m', 50), 2, '.', '');
        $wPrev = number_format((float) SystemSetting::getValue('historical_weight_prev_12m', 30), 2, '.', '');
        $wEarlier = number_format((float) SystemSetting::getValue('historical_weight_earlier', 20), 2, '.', '');

        $normalizedWeights = $this->computeNormalizedYearWeights($yearCount, $wLatest, $wPrev, $wEarlier);

        // Compute yearly averages, positions held, and weighted contributions
        $yearRecords = [];
        $cumulativeSum = '0.0000';

        foreach ($years as $idx => $year) {
            $group = $byYear->get($year);
            $count = $group->count();

            $sumFinal = '0.0000';
            $sourceSums = [
                'hrd' => '0.0000',
                'production' => '0.0000',
                'qc' => '0.0000',
                'ie' => '0.0000',
                'hse' => '0.0000',
                'five_s' => '0.0000',
            ];
            $sourceCounts = array_fill_keys(array_keys($sourceSums), 0);

            foreach ($group as $res) {
                $sumFinal = bcadd($sumFinal, (string) $res->final_score, 4);
                foreach (['hrd' => 'hrd_score', 'production' => 'production_score', 'qc' => 'qc_score', 'ie' => 'ie_score', 'hse' => 'hse_score', 'five_s' => 'five_s_score'] as $sKey => $col) {
                    if ($res->{$col} !== null) {
                        $sourceSums[$sKey] = bcadd($sourceSums[$sKey], (string) $res->{$col}, 4);
                        $sourceCounts[$sKey]++;
                    }
                }
            }

            $avgScore = $this->round2(bcdiv($sumFinal, (string) $count, 4));
            $appliedWeight = $normalizedWeights[$idx];
            $weightedContrib = bcdiv(bcmul($avgScore, $appliedWeight, 6), '100', 4);
            $cumulativeSum = bcadd($cumulativeSum, $weightedContrib, 4);

            $sourceAvgs = [];
            foreach ($sourceSums as $sKey => $sSum) {
                $sourceAvgs[$sKey] = $sourceCounts[$sKey] > 0
                    ? $this->round2(bcdiv($sSum, (string) $sourceCounts[$sKey], 4))
                    : null;
            }

            $periodStart = $group->min(static fn (AssessmentResult $r): string => $r->period->start_date->toDateString());
            $periodEnd = $group->max(static fn (AssessmentResult $r): string => $r->period->end_date->toDateString());

            $positionsHeld = $this->resolvePositionsHeldDuringYear($employee, $year, $periodStart, $periodEnd);

            $yearRecords[] = [
                'year_index' => $idx + 1,
                'assessment_year' => $year,
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'periods_count' => $count,
                'average_score' => $avgScore,
                'applied_weight_pct' => $appliedWeight,
                'weighted_contribution' => $weightedContrib,
                'positions_held_json' => $positionsHeld,
                'source_breakdown_json' => $sourceAvgs,
            ];
        }

        $cumulativeScore = $this->round2($cumulativeSum);

        // Determine trend direction (latest year vs first year)
        $trendDirection = TrendDirection::INSUFFICIENT_DATA;
        $trendDelta = null;
        if ($yearCount >= 2) {
            $firstScore = $yearRecords[0]['average_score'];
            $latestScore = $yearRecords[$yearCount - 1]['average_score'];
            $trendDelta = $this->round2(bcsub($latestScore, $firstScore, 4));

            if (bccomp($trendDelta, '2.00', 2) >= 0) {
                $trendDirection = TrendDirection::IMPROVING;
            } elseif (bccomp($trendDelta, '-2.00', 2) <= 0) {
                $trendDirection = TrendDirection::DECLINING;
            } else {
                $trendDirection = TrendDirection::STABLE;
            }
        }

        DB::transaction(function () use ($employee, $yearRecords, $cumulativeScore, $trendDirection, $writeAudit, $actorId): void {
            foreach ($yearRecords as $yr) {
                EmployeePerformanceHistory::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'assessment_year' => $yr['assessment_year'],
                    ],
                    [
                        'year_index' => $yr['year_index'],
                        'period_start' => $yr['period_start'],
                        'period_end' => $yr['period_end'],
                        'periods_count' => $yr['periods_count'],
                        'average_score' => number_format((float) $yr['average_score'], 4, '.', ''),
                        'applied_weight_pct' => $yr['applied_weight_pct'],
                        'weighted_contribution' => $yr['weighted_contribution'],
                        'cumulative_score' => number_format((float) $cumulativeScore, 4, '.', ''),
                        'trend_direction' => $trendDirection,
                        'positions_held_json' => $yr['positions_held_json'],
                        'source_breakdown_json' => $yr['source_breakdown_json'],
                        'synced_at' => now(),
                    ]
                );
            }

            if ($writeAudit) {
                $this->auditLogService->record(
                    action: 'historical_performance_synced',
                    auditable: $employee,
                    newValues: [
                        'years_count' => count($yearRecords),
                        'cumulative_score' => $cumulativeScore,
                        'trend_direction' => $trendDirection->value,
                    ],
                    reason: 'Sinkronisasi histori performa multi-tahun karyawan',
                    userId: $actorId,
                );
            }
        });

        return $this->getEmployeeHistoricalSummary($employee);
    }

    /**
     * Read persisted historical performance summary for UI rendering, charts, and Phase 10 PKWTT decisions.
     *
     * @return array{
     *   has_history: bool,
     *   years_count: int,
     *   cumulative_score: ?string,
     *   trend_direction: TrendDirection,
     *   trend_delta: ?string,
     *   weighting_scheme_label: string,
     *   timeline: list<array<string, mixed>>
     * }
     */
    public function getEmployeeHistoricalSummary(Employee $employee): array
    {
        $rows = EmployeePerformanceHistory::query()
            ->where('employee_id', $employee->id)
            ->orderBy('assessment_year')
            ->get();

        if ($rows->isEmpty()) {
            return [
                'has_history' => false,
                'years_count' => 0,
                'cumulative_score' => null,
                'trend_direction' => TrendDirection::INSUFFICIENT_DATA,
                'trend_delta' => null,
                'weighting_scheme_label' => 'Belum Ada Histori',
                'timeline' => [],
            ];
        }

        $latest = $rows->last();
        $first = $rows->first();
        $yearsCount = $rows->count();

        $trendDelta = $yearsCount >= 2
            ? $this->round2(bcsub((string) $latest->average_score, (string) $first->average_score, 4))
            : null;

        $schemeLabel = match (true) {
            $yearsCount >= 3 => 'Standar 3+ Thn (50% / 30% / 20%)',
            $yearsCount === 2 => 'Normalisasi 2 Thn (62.5% / 37.5%)',
            default => 'Normalisasi 1 Thn (100%)',
        };

        $timeline = $rows->map(static fn (EmployeePerformanceHistory $row): array => [
            'year_index' => $row->year_index,
            'assessment_year' => $row->assessment_year,
            'period_start' => $row->period_start->toDateString(),
            'period_end' => $row->period_end->toDateString(),
            'periods_count' => $row->periods_count,
            'average_score' => number_format((float) $row->average_score, 2, '.', ''),
            'applied_weight_pct' => number_format((float) $row->applied_weight_pct, 2, '.', ''),
            'weighted_contribution' => number_format((float) $row->weighted_contribution, 2, '.', ''),
            'positions_held' => $row->positions_held_json ?? [],
            'source_breakdown' => $row->source_breakdown_json ?? [],
        ])->values()->all();

        return [
            'has_history' => true,
            'years_count' => $yearsCount,
            'cumulative_score' => number_format((float) $latest->cumulative_score, 2, '.', ''),
            'trend_direction' => $latest->trend_direction,
            'trend_delta' => $trendDelta,
            'weighting_scheme_label' => $schemeLabel,
            'timeline' => $timeline,
        ];
    }

    /**
     * Compute exact normalized weights summing to 100.00% across chronological yearly buckets (0 = oldest, n-1 = latest).
     *
     * @return list<string>
     */
    public function computeNormalizedYearWeights(int $yearCount, string $wLatest = '50.00', string $wPrev = '30.00', string $wEarlier = '20.00'): array
    {
        if ($yearCount <= 1) {
            return ['100.00'];
        }

        if ($yearCount === 2) {
            $sum = bcadd($wLatest, $wPrev, 4);
            $normLatest = $this->round2(bcdiv(bcmul($wLatest, '100', 6), $sum, 6));
            $normPrev = bcsub('100.00', $normLatest, 2);

            return [$normPrev, $normLatest];
        }

        // 3, 4, or >4 years: latest = wLatest (50%), prev = wPrev (30%), earlier years split wEarlier (20%) evenly
        $earlierCount = $yearCount - 2;
        $weights = [];
        $allocatedEarlier = '0.00';

        for ($i = 0; $i < $earlierCount; $i++) {
            if ($i === $earlierCount - 1) {
                $w = bcsub($wEarlier, $allocatedEarlier, 2);
            } else {
                $w = $this->round2(bcdiv($wEarlier, (string) $earlierCount, 4));
                $allocatedEarlier = bcadd($allocatedEarlier, $w, 2);
            }
            $weights[] = $w;
        }

        $weights[] = $wPrev;
        $weights[] = $wLatest;

        return $weights;
    }

    /**
     * Resolve all historical department/section/position assignments & KPI profiles held during a calendar year.
     *
     * @return list<array{department: string, section: ?string, position: string, kpi_profile: ?string, from: string, to: ?string}>
     */
    private function resolvePositionsHeldDuringYear(Employee $employee, int $year, string $periodStart, string $periodEnd): array
    {
        $yearStart = "{$year}-01-01";
        $yearEnd = "{$year}-12-31";

        $movements = EmployeeMovement::query()
            ->with(['toDepartment', 'toSection', 'toPosition'])
            ->where('employee_id', $employee->id)
            ->whereDate('effective_date', '<=', $yearEnd)
            ->where(function ($q) use ($yearStart): void {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $yearStart);
            })
            ->orderBy('effective_date')
            ->orderBy('id')
            ->get();

        if ($movements->isEmpty()) {
            $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $periodEnd);

            return [[
                'department' => $employee->department?->name ?? '—',
                'section' => $employee->section?->name,
                'position' => $employee->position?->name ?? '—',
                'kpi_profile' => $profile?->code,
                'from' => $periodStart,
                'to' => $periodEnd,
            ]];
        }

        $list = [];
        foreach ($movements as $mov) {
            $probeDate = $mov->effective_date->toDateString();
            $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $probeDate);

            $list[] = [
                'department' => $mov->toDepartment?->name ?? '—',
                'section' => $mov->toSection?->name,
                'position' => $mov->toPosition?->name ?? '—',
                'kpi_profile' => $profile?->code,
                'from' => $mov->effective_date->toDateString(),
                'to' => $mov->end_date?->toDateString(),
            ];
        }

        return $list;
    }

    private function round2(string $value): string
    {
        $sign = str_starts_with($value, '-') ? -1 : 1;
        $abs = ltrim($value, '-');
        $rounded = bcadd($abs, '0.005', 2);

        return ($sign < 0 && bccomp($rounded, '0.00', 2) !== 0) ? '-'.$rounded : $rounded;
    }
}
