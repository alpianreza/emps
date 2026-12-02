<?php

namespace App\Modules\Production\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use App\Modules\Organization\Models\Department;
use App\Modules\Production\Models\LineProductionRecord;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Models\WorkingHour;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class ProductionScoringService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly ?KpiRuntimeConfigResolver $runtimeConfigResolver = null,
        private readonly ?EmployeeLineAttendanceResolver $lineAttendanceResolver = null,
    ) {}

    /**
     * Evidence-Based Simplified Production Scoring (3 pure quantitative indicators = 100%):
     * - PROD-TGT (45%): Target Achievement (SMV earned vs SMV target)
     * - PROD-PRD (35%): Productivity (SMV earned vs actual recorded working minutes)
     * - PROD-RWK (20%): Production Rework Quality (actual rework vs actual output)
     *
     * REMOVED FROM SCORING: Machine/operator downtime (PROD-UTL), complex multi-op flexibility (PROD-FLX),
     * and manual flags (PROD-CMP, PROD-SOP). Downtime records remain stored for operational reports only.
     *
     * @return array{
     *   is_complete: bool,
     *   status: string,
     *   total_score: ?string,
     *   missing_reasons: list<string>,
     *   indicators: array<string, array{code: string, name: string, weight_pct: string, score: ?string, weighted_score: ?string, detail: string}>,
     *   metrics: array<string, mixed>,
     *   profile_code: ?string,
     *   profile_version: ?int,
     *   executed_formulas: array<string, array<string, mixed>>
     * }
     */
    public function evaluate(
        Employee $employee,
        CarbonInterface|string $periodStart,
        CarbonInterface|string $periodEnd,
    ): array {
        $start = $periodStart instanceof CarbonInterface ? $periodStart->copy()->startOfDay() : Carbon::parse($periodStart)->startOfDay();
        $end = $periodEnd instanceof CarbonInterface ? $periodEnd->copy()->startOfDay() : Carbon::parse($periodEnd)->startOfDay();

        $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $end);
        $resolver = $this->runtimeConfigResolver ?? new KpiRuntimeConfigResolver;
        $runtimeConfig = $resolver->resolveForModule($profile, AssessmentSource::PRODUCTION, $end);

        if (! $runtimeConfig['is_valid']) {
            return [
                'is_complete' => false,
                'status' => 'INVALID KPI CONFIGURATION',
                'total_score' => null,
                'missing_reasons' => [$runtimeConfig['error'] ?? 'Konfigurasi indikator Production tidak valid.'],
                'indicators' => [],
                'metrics' => ['records_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => [],
            ];
        }

        $indicatorDefs = $runtimeConfig['indicators'];
        $executedFormulas = $resolver->toExecutedFormulaSnapshot($indicatorDefs);

        // Reversible mode switch: Line-Based Non-SMV when enable_smv_module = false
        if (! SystemSetting::isSmvEnabled()) {
            return $this->evaluateLineNonSmv($employee, $start, $end, $profile, $resolver, $indicatorDefs, $executedFormulas);
        }

        $records = ProductionRecord::query()
            ->with(['order', 'operation'])
            ->where('employee_id', $employee->id)
            ->whereDate('record_date', '>=', $start->toDateString())
            ->whereDate('record_date', '<=', $end->toDateString())
            ->get();

        // Data completeness check (missing data != 0)
        if ($records->isEmpty()) {
            $emptyIndicators = [];
            foreach ($indicatorDefs as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight_pct'],
                    'score' => null,
                    'weighted_score' => null,
                    'detail' => 'Belum ada catatan output produksi pada periode ini.',
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => ['Catatan produksi (production_records) periode ini belum tersedia.'],
                'indicators' => $emptyIndicators,
                'metrics' => ['records_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        $recordDates = $records->pluck('record_date')->map(static fn ($d) => $d->toDateString())->unique()->values()->all();

        $workingHours = WorkingHour::query()
            ->where('employee_id', $employee->id)
            ->whereIn('work_date', $recordDates)
            ->get()
            ->keyBy(static fn (WorkingHour $wh): string => $wh->work_date->toDateString());

        // Coverage Check: every production date MUST have a valid recorded WorkingHour (never invent 480m!)
        $missingWorkingHourDates = [];
        foreach ($recordDates as $dateKey) {
            /** @var WorkingHour|null $wh */
            $wh = $workingHours->get($dateKey);
            if (! $wh || ($wh->effective_working_minutes + $wh->overtime_minutes) <= 0) {
                $missingWorkingHourDates[] = $dateKey;
            }
        }

        if ($missingWorkingHourDates !== []) {
            $reason = 'Jam kerja efektif (working_hours) belum tersedia untuk tanggal produksi: '.implode(', ', $missingWorkingHourDates).'.';
            $emptyIndicators = [];
            foreach ($indicatorDefs as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight_pct'],
                    'score' => null,
                    'weighted_score' => null,
                    'detail' => $reason,
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => [$reason],
                'indicators' => $emptyIndicators,
                'metrics' => [
                    'records_count' => $records->count(),
                    'missing_working_hour_dates' => $missingWorkingHourDates,
                ],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        // Pure recorded working minutes (effective + overtime) — ZERO downtime subtraction!
        $actualWorkingMinutes = 0;
        $workingMinutesByDate = [];
        foreach ($recordDates as $dateKey) {
            /** @var WorkingHour $wh */
            $wh = $workingHours->get($dateKey);
            $dayEffective = $wh->effective_working_minutes + $wh->overtime_minutes;
            $actualWorkingMinutes += $dayEffective;
            $workingMinutesByDate[$dateKey] = max(1, $dayEffective);
        }
        $actualWorkingMinutes = max(1, $actualWorkingMinutes);

        // Aggregate SMV-calibrated output, target SMV, and rework strictly from actual production records
        $totalActualOutput = 0;
        $totalReworkQty = 0;
        $earnedStandardMinutes = '0.0000';
        $targetStandardMinutes = '0.0000';

        $recordsByDate = $records->groupBy(static fn (ProductionRecord $r): string => $r->record_date->toDateString());
        foreach ($recordsByDate as $dateKey => $dayRecords) {
            $dayRawTargetSmv = '0.0000';

            foreach ($dayRecords as $rec) {
                $totalActualOutput += $rec->actual_output;
                $totalReworkQty += $rec->rework_qty;
                $earnedStandardMinutes = bcadd($earnedStandardMinutes, (string) $rec->earned_standard_minutes, 4);

                // SMV-calibrated target minutes ensure multi-style / multi-operation fairness
                $recTargetSmv = bcmul((string) $rec->adjusted_target_snapshot, (string) $rec->smv_applied, 4);
                $dayRawTargetSmv = bcadd($dayRawTargetSmv, $recTargetSmv, 4);
            }

            // Prevent same-day multi-operation double-counting of full-day shift targets
            $dayWorkStr = number_format((float) $workingMinutesByDate[$dateKey], 4, '.', '');
            if ($dayRecords->count() > 1 && bccomp($dayRawTargetSmv, $dayWorkStr, 4) > 0) {
                $dayRawTargetSmv = $dayWorkStr;
            }

            $targetStandardMinutes = bcadd($targetStandardMinutes, $dayRawTargetSmv, 4);
        }

        // Runtime parameters from active KPI profile
        $tgtCapMax = $resolver->numericParam($indicatorDefs['PROD-TGT']['parameters'], 'cap_max', $indicatorDefs['PROD-TGT']['max_score'], '1', '200');
        $prdCapMax = $resolver->numericParam($indicatorDefs['PROD-PRD']['parameters'], 'cap_max', $indicatorDefs['PROD-PRD']['max_score'], '1', '200');
        $reworkPenaltyFactor = $resolver->numericParam($indicatorDefs['PROD-RWK']['parameters'], 'penalty_multiplier', '8', '0', '100');

        // 1. Target Achievement (45%): SMV Earned / Target SMV × 100
        $targetAchievementRaw = bccomp($targetStandardMinutes, '0.0000', 4) > 0
            ? $this->percentage($earnedStandardMinutes, $targetStandardMinutes)
            : '0.00';
        $targetAchievementScore = $this->clampScore($targetAchievementRaw, $indicatorDefs['PROD-TGT']['min_score'], $tgtCapMax);

        // 2. Productivity (35%): Earned Standard Minutes / Actual Working Minutes × 100
        $productivityRaw = $this->percentage($earnedStandardMinutes, (string) $actualWorkingMinutes);
        $productivityScore = $this->clampScore($productivityRaw, $indicatorDefs['PROD-PRD']['min_score'], $prdCapMax);

        // 3. Rework Quality (20%): max(0, 100 - (rework_qty / actual_output * 100 * penalty_multiplier))
        if ($totalActualOutput > 0) {
            $rawReworkRatePct = bcdiv(bcmul((string) $totalReworkQty, '100', 8), (string) $totalActualOutput, 6);
            $reworkRatePct = $this->round2($rawReworkRatePct);
            $reworkPenalty = bcmul($rawReworkRatePct, $reworkPenaltyFactor, 6);
            $reworkScore = $this->clampScore(
                bcsub('100.000000', $reworkPenalty, 6),
                $indicatorDefs['PROD-RWK']['min_score'],
                $indicatorDefs['PROD-RWK']['max_score']
            );
        } else {
            $reworkRatePct = $totalReworkQty > 0 ? '100.00' : '0.00';
            $reworkScore = $indicatorDefs['PROD-RWK']['min_score'];
        }

        $scoresMap = [
            'PROD-TGT' => [
                'score' => $targetAchievementScore,
                'detail' => "SMV Aktual {$this->round2($earnedStandardMinutes)} / Target SMV {$this->round2($targetStandardMinutes)} mnt (Cap ".rtrim(rtrim($tgtCapMax, '0'), '.')."%; Aktual {$targetAchievementRaw}%)",
            ],
            'PROD-PRD' => [
                'score' => $productivityScore,
                'detail' => "Earned SMV {$this->round2($earnedStandardMinutes)} mnt / Jam Kerja Aktual {$actualWorkingMinutes} mnt (Efisiensi {$productivityRaw}%; Downtime tidak memengaruhi skor)",
            ],
            'PROD-RWK' => [
                'score' => $reworkScore,
                'detail' => "Rework {$totalReworkQty} / {$totalActualOutput} pcs ({$reworkRatePct}% · Faktor penalti ".rtrim(rtrim($reworkPenaltyFactor, '0'), '.').'×)',
            ],
        ];

        $indicatorResults = [];
        $weightedSum = '0.0000';

        foreach ($indicatorDefs as $code => $meta) {
            $rawScore = $scoresMap[$code]['score'];
            $wPct = $meta['weight_pct'];
            $contribution = bcdiv(bcmul($rawScore, $wPct, 4), '100', 4);
            $weightedSum = bcadd($weightedSum, $contribution, 4);

            $indicatorResults[$code] = [
                'code' => $code,
                'name' => $meta['name'],
                'weight_pct' => $wPct,
                'score' => $this->round2($rawScore),
                'weighted_score' => $this->round2($contribution),
                'detail' => $scoresMap[$code]['detail'],
            ];
        }

        return [
            'is_complete' => true,
            'status' => 'COMPLETE',
            'total_score' => $this->round2($this->clampScore($weightedSum)),
            'missing_reasons' => [],
            'indicators' => $indicatorResults,
            'metrics' => [
                'records_count' => $records->count(),
                'working_days_count' => count($recordDates),
                'total_actual_output' => $totalActualOutput,
                'total_rework_qty' => $totalReworkQty,
                'rework_rate_pct' => $reworkRatePct,
                'earned_standard_minutes' => $this->round2($earnedStandardMinutes),
                'target_standard_minutes' => $this->round2($targetStandardMinutes),
                'actual_working_minutes' => $actualWorkingMinutes,
                'available_working_minutes' => $actualWorkingMinutes,
                'downtime_excluded_from_score' => true,
            ],
            'profile_code' => $profile?->code,
            'profile_version' => $profile?->version,
            'executed_formulas' => $executedFormulas,
        ];
    }

    /**
     * Evaluate a single Line / Department's overall production performance (Non-SMV Line Mode)
     * across all recorded line working days in the period.
     *
     * @return array{
     *   has_data: bool,
     *   working_days_count: int,
     *   records_count: int,
     *   total_target_output: int,
     *   total_actual_output: int,
     *   target_achievement_score: ?string,
     *   manpower_productivity_score: ?string,
     *   target_consistency_score: ?string,
     *   total_score: ?string,
     *   consistent_days: int,
     *   consistency_threshold_pct: string,
     *   avg_actual_manpower: string,
     *   avg_standard_manpower: string
     * }
     */
    public function evaluateLineSummary(
        Department $department,
        CarbonInterface|string $periodStart,
        CarbonInterface|string $periodEnd,
    ): array {
        $start = $periodStart instanceof CarbonInterface ? $periodStart->copy()->startOfDay() : Carbon::parse($periodStart)->startOfDay();
        $end = $periodEnd instanceof CarbonInterface ? $periodEnd->copy()->startOfDay() : Carbon::parse($periodEnd)->startOfDay();

        $records = LineProductionRecord::query()
            ->where('department_id', $department->id)
            ->whereDate('record_date', '>=', $start->toDateString())
            ->whereDate('record_date', '<=', $end->toDateString())
            ->orderBy('record_date')
            ->get();

        if ($records->isEmpty()) {
            return [
                'has_data' => false,
                'working_days_count' => 0,
                'records_count' => 0,
                'total_target_output' => 0,
                'total_actual_output' => 0,
                'target_achievement_score' => null,
                'manpower_productivity_score' => null,
                'target_consistency_score' => null,
                'total_score' => null,
                'consistent_days' => 0,
                'consistency_threshold_pct' => '95',
                'avg_actual_manpower' => '0',
                'avg_standard_manpower' => '0',
            ];
        }

        $resolver = $this->runtimeConfigResolver ?? new KpiRuntimeConfigResolver;
        $canonical = KpiRuntimeConfigResolver::canonicalRegistryFor(AssessmentSource::PRODUCTION, false);
        $calc = $this->computeLineNonSmvScores(
            $records,
            '100',
            '100',
            '95',
            '0.00',
            '100.00'
        );

        $weighted = '0.0000';
        $weights = [
            'PROD-TGT' => (string) ($canonical['PROD-TGT']['weight'] ?? '45.00'),
            'PROD-PRD' => (string) ($canonical['PROD-PRD']['weight'] ?? '35.00'),
            'PROD-CST' => (string) ($canonical['PROD-CST']['weight'] ?? '20.00'),
        ];
        $weighted = bcadd($weighted, bcdiv(bcmul($calc['target_score'], $weights['PROD-TGT'], 4), '100', 4), 4);
        $weighted = bcadd($weighted, bcdiv(bcmul($calc['productivity_score'], $weights['PROD-PRD'], 4), '100', 4), 4);
        $weighted = bcadd($weighted, bcdiv(bcmul($calc['consistency_score'], $weights['PROD-CST'], 4), '100', 4), 4);

        return [
            'has_data' => true,
            'working_days_count' => $calc['working_days_count'],
            'records_count' => $records->count(),
            'total_target_output' => $calc['total_target_output'],
            'total_actual_output' => $calc['total_actual_output'],
            'target_achievement_score' => $this->round2($calc['target_score']),
            'manpower_productivity_score' => $this->round2($calc['productivity_score']),
            'target_consistency_score' => $this->round2($calc['consistency_score']),
            'total_score' => $this->round2($this->clampScore($weighted)),
            'consistent_days' => $calc['consistent_days'],
            'consistency_threshold_pct' => '95',
            'avg_actual_manpower' => $this->round2(bcdiv((string) $records->sum('actual_manpower'), (string) $records->count(), 4)),
            'avg_standard_manpower' => $this->round2(bcdiv((string) $records->sum('standard_manpower'), (string) $records->count(), 4)),
        ];
    }

    /**
     * Mode Per-Line Non-SMV (A1 + A2 + A3):
     * - Pulls LineProductionRecord ONLY on days the employee actually attended (PRESENT / LATE via HRD attendance)
     * - Mid-month transfers automatically attribute attended dates to the historical line on each date
     * - 3 indicators = 100%: Target Line (45%) + Produktivitas Manpower Line (35%) + Konsistensi Target Line (20%)
     *
     * @param  array<string, array<string, mixed>>  $indicatorDefs
     * @param  array<string, array<string, mixed>>  $executedFormulas
     * @return array<string, mixed>
     */
    private function evaluateLineNonSmv(
        Employee $employee,
        Carbon $start,
        Carbon $end,
        ?AssessmentProfile $profile,
        KpiRuntimeConfigResolver $resolver,
        array $indicatorDefs,
        array $executedFormulas,
    ): array {
        $attendanceResolver = $this->lineAttendanceResolver ?? new EmployeeLineAttendanceResolver;
        $att = $attendanceResolver->resolve($employee, $start, $end);

        if (! $att['has_attendance']) {
            return $this->pendingLineResponse(
                $indicatorDefs,
                $executedFormulas,
                $profile,
                $att['missing_reason'] ?? 'Catatan kehadiran aktif periode ini belum tersedia.',
                ['scoring_mode' => 'line_non_smv', 'attended_days_count' => 0, 'records_count' => 0]
            );
        }

        $deptIds = array_keys($att['dates_by_department']);
        $allRecords = LineProductionRecord::query()
            ->whereIn('department_id', $deptIds)
            ->whereDate('record_date', '>=', $start->toDateString())
            ->whereDate('record_date', '<=', $end->toDateString())
            ->orderBy('record_date')
            ->get();

        // Filter strictly to (department_id, record_date) pairs where this employee actually attended that line
        $matchedRecords = $allRecords->filter(static function (LineProductionRecord $rec) use ($att): bool {
            $dateKey = $rec->record_date->toDateString();

            return isset($att['date_to_department'][$dateKey])
                && (int) $att['date_to_department'][$dateKey] === (int) $rec->department_id;
        })->values();

        if ($matchedRecords->isEmpty()) {
            $lineNames = implode(', ', array_values($att['department_names']));
            $reason = "Belum ada catatan output produksi harian line ({$lineNames}) pada hari hadir karyawan periode ini.";

            return $this->pendingLineResponse(
                $indicatorDefs,
                $executedFormulas,
                $profile,
                $reason,
                [
                    'scoring_mode' => 'line_non_smv',
                    'attended_days_count' => $att['attended_days_count'],
                    'matched_line_days' => 0,
                    'records_count' => 0,
                    'lines_covered' => array_values($att['department_names']),
                ]
            );
        }

        $tgtCapMax = $resolver->numericParam($indicatorDefs['PROD-TGT']['parameters'] ?? [], 'cap_max', (string) ($indicatorDefs['PROD-TGT']['max_score'] ?? '100.00'), '1', '200');
        $prdCapMax = $resolver->numericParam($indicatorDefs['PROD-PRD']['parameters'] ?? [], 'cap_max', (string) ($indicatorDefs['PROD-PRD']['max_score'] ?? '100.00'), '1', '200');
        $consistencyThreshold = $resolver->numericParam($indicatorDefs['PROD-CST']['parameters'] ?? [], 'consistency_threshold_pct', '95', '1', '150');

        $calc = $this->computeLineNonSmvScores(
            $matchedRecords,
            $tgtCapMax,
            $prdCapMax,
            $consistencyThreshold,
            (string) ($indicatorDefs['PROD-TGT']['min_score'] ?? '0.00'),
            (string) ($indicatorDefs['PROD-CST']['max_score'] ?? '100.00'),
        );

        // Per-line attended days breakdown (for transparent transfer/multi-line audit)
        $lineBreakdown = [];
        $matchedByDept = $matchedRecords->groupBy('department_id');
        foreach ($matchedByDept as $deptId => $deptRecs) {
            $daysInLine = $deptRecs->map(static fn (LineProductionRecord $r): string => $r->record_date->toDateString())->unique()->count();
            $lineBreakdown[] = [
                'department_id' => (int) $deptId,
                'department_name' => $att['department_names'][(int) $deptId] ?? "Line #{$deptId}",
                'matched_days' => $daysInLine,
                'actual_output' => (int) $deptRecs->sum('actual_output'),
                'target_output' => (int) $deptRecs->sum('target_output'),
            ];
        }

        $lineSummaryText = collect($lineBreakdown)
            ->map(static fn (array $b): string => "{$b['department_name']} ({$b['matched_days']} hr)")
            ->implode(' + ');

        $threshLabel = rtrim(rtrim($consistencyThreshold, '0'), '.');
        $scoresMap = [
            'PROD-TGT' => [
                'score' => $calc['target_score'],
                'detail' => "Output Line {$calc['total_actual_output']} / Target {$calc['total_target_output']} pcs ({$calc['target_raw_pct']}% · Cap ".rtrim(rtrim($tgtCapMax, '0'), '.')."% · {$lineSummaryText})",
            ],
            'PROD-PRD' => [
                'score' => $calc['productivity_score'],
                'detail' => "Rata-rata produktivitas manpower line {$calc['productivity_raw_pct']}% dari {$calc['working_days_count']} hari hadir aktif (Cap ".rtrim(rtrim($prdCapMax, '0'), '.').'%)',
            ],
            'PROD-CST' => [
                'score' => $calc['consistency_score'],
                'detail' => "{$calc['consistent_days']} dari {$calc['working_days_count']} hari hadir line mencapai ≥ {$threshLabel}% target harian",
            ],
        ];

        $indicatorResults = [];
        $weightedSum = '0.0000';

        foreach ($indicatorDefs as $code => $meta) {
            $rawScore = $scoresMap[$code]['score'] ?? '0.00';
            $wPct = $meta['weight_pct'];
            $contribution = bcdiv(bcmul($rawScore, $wPct, 4), '100', 4);
            $weightedSum = bcadd($weightedSum, $contribution, 4);

            $indicatorResults[$code] = [
                'code' => $code,
                'name' => $meta['name'],
                'weight_pct' => $wPct,
                'score' => $this->round2($rawScore),
                'weighted_score' => $this->round2($contribution),
                'detail' => $scoresMap[$code]['detail'] ?? '',
            ];
        }

        return [
            'is_complete' => true,
            'status' => 'COMPLETE',
            'total_score' => $this->round2($this->clampScore($weightedSum)),
            'missing_reasons' => [],
            'indicators' => $indicatorResults,
            'metrics' => [
                'scoring_mode' => 'line_non_smv',
                'records_count' => $matchedRecords->count(),
                'attended_days_count' => $att['attended_days_count'],
                'working_days_count' => $calc['working_days_count'],
                'total_actual_output' => $calc['total_actual_output'],
                'total_target_output' => $calc['total_target_output'],
                'consistent_days' => $calc['consistent_days'],
                'consistency_threshold_pct' => $threshLabel,
                'line_breakdown' => $lineBreakdown,
                'downtime_excluded_from_score' => true,
            ],
            'profile_code' => $profile?->code,
            'profile_version' => $profile?->version,
            'executed_formulas' => $executedFormulas,
        ];
    }

    /**
     * @param  Collection<int, LineProductionRecord>  $records
     * @return array{
     *   working_days_count: int,
     *   total_target_output: int,
     *   total_actual_output: int,
     *   target_raw_pct: string,
     *   target_score: string,
     *   productivity_raw_pct: string,
     *   productivity_score: string,
     *   consistent_days: int,
     *   consistency_score: string
     * }
     */
    private function computeLineNonSmvScores(
        Collection $records,
        string $tgtCapMax,
        string $prdCapMax,
        string $consistencyThreshold,
        string $minScore,
        string $maxConsistencyScore,
    ): array {
        $totalActualOutput = 0;
        $totalTargetOutput = 0;
        $consistentDays = 0;
        $sumDailyProductivity = '0.000000';

        // Group by (department_id + record_date) so multiple styles on the same day count as 1 working day
        $byLineDay = $records->groupBy(static fn (LineProductionRecord $r): string => $r->department_id.'|'.$r->record_date->toDateString());
        $workingDaysCount = $byLineDay->count();

        foreach ($byLineDay as $dayRecords) {
            $dayTarget = 0;
            $dayActual = 0;
            $dayProdWeightedSum = '0.000000';
            $dayProdWeightTotal = 0;

            /** @var LineProductionRecord $rec */
            foreach ($dayRecords as $rec) {
                $dayTarget += $rec->target_output;
                $dayActual += $rec->actual_output;

                if (
                    $rec->target_output > 0
                    && $rec->actual_manpower > 0
                    && $rec->actual_working_minutes > 0
                    && $rec->standard_manpower > 0
                    && $rec->standard_working_minutes > 0
                ) {
                    $num = bcmul(
                        bcmul((string) $rec->actual_output, (string) ($rec->standard_manpower * $rec->standard_working_minutes), 6),
                        '100',
                        6
                    );
                    $den = bcmul(
                        (string) $rec->target_output,
                        (string) ($rec->actual_manpower * $rec->actual_working_minutes),
                        6
                    );
                    $rowProd = bccomp($den, '0', 6) > 0 ? bcdiv($num, $den, 6) : '0.000000';
                    $dayProdWeightedSum = bcadd($dayProdWeightedSum, bcmul($rowProd, (string) $rec->target_output, 6), 6);
                    $dayProdWeightTotal += $rec->target_output;
                }
            }

            $totalTargetOutput += $dayTarget;
            $totalActualOutput += $dayActual;

            $dayAchievement = $dayTarget > 0
                ? bcdiv(bcmul((string) $dayActual, '100', 6), (string) $dayTarget, 6)
                : '0.000000';

            if (bccomp($dayAchievement, $consistencyThreshold, 4) >= 0) {
                $consistentDays++;
            }

            $dayProdPct = $dayProdWeightTotal > 0
                ? bcdiv($dayProdWeightedSum, (string) $dayProdWeightTotal, 6)
                : '0.000000';
            $sumDailyProductivity = bcadd($sumDailyProductivity, $dayProdPct, 6);
        }

        $targetRawPct = $totalTargetOutput > 0
            ? $this->percentage((string) $totalActualOutput, (string) $totalTargetOutput)
            : '0.00';
        $targetScore = $this->clampScore($targetRawPct, $minScore, $tgtCapMax);

        $productivityRawPct = $workingDaysCount > 0
            ? $this->round2(bcdiv($sumDailyProductivity, (string) $workingDaysCount, 6))
            : '0.00';
        $productivityScore = $this->clampScore($productivityRawPct, $minScore, $prdCapMax);

        $consistencyRaw = $workingDaysCount > 0
            ? $this->percentage((string) $consistentDays, (string) $workingDaysCount)
            : '0.00';
        $consistencyScore = $this->clampScore($consistencyRaw, $minScore, $maxConsistencyScore);

        return [
            'working_days_count' => $workingDaysCount,
            'total_target_output' => $totalTargetOutput,
            'total_actual_output' => $totalActualOutput,
            'target_raw_pct' => $targetRawPct,
            'target_score' => $targetScore,
            'productivity_raw_pct' => $productivityRawPct,
            'productivity_score' => $productivityScore,
            'consistent_days' => $consistentDays,
            'consistency_score' => $consistencyScore,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $indicatorDefs
     * @param  array<string, array<string, mixed>>  $executedFormulas
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    private function pendingLineResponse(
        array $indicatorDefs,
        array $executedFormulas,
        ?AssessmentProfile $profile,
        string $reason,
        array $metrics,
    ): array {
        $emptyIndicators = [];
        foreach ($indicatorDefs as $code => $meta) {
            $emptyIndicators[$code] = [
                'code' => $code,
                'name' => $meta['name'],
                'weight_pct' => $meta['weight_pct'],
                'score' => null,
                'weighted_score' => null,
                'detail' => $reason,
            ];
        }

        return [
            'is_complete' => false,
            'status' => 'PENDING ASSESSMENT',
            'total_score' => null,
            'missing_reasons' => [$reason],
            'indicators' => $emptyIndicators,
            'metrics' => $metrics,
            'profile_code' => $profile?->code,
            'profile_version' => $profile?->version,
            'executed_formulas' => $executedFormulas,
        ];
    }

    private function percentage(string $numerator, string $denominator): string
    {
        if (bccomp($denominator, '0', 4) <= 0) {
            return '0.00';
        }

        return $this->round2(bcdiv(bcmul($numerator, '100', 6), $denominator, 6));
    }

    private function clampScore(string $value, string $min = '0.000000', string $max = '100.000000'): string
    {
        if (bccomp($value, $min, 6) < 0) {
            return $min;
        }
        if (bccomp($value, $max, 6) > 0) {
            return $max;
        }

        return $value;
    }

    private function round2(string $value): string
    {
        $sign = str_starts_with($value, '-') ? -1 : 1;
        $abs = ltrim($value, '-');
        $rounded = bcadd($abs, '0.005', 2);

        return ($sign < 0 && bccomp($rounded, '0.00', 2) !== 0) ? '-'.$rounded : $rounded;
    }
}
