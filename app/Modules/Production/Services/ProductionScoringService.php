<?php

namespace App\Modules\Production\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Models\WorkingHour;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class ProductionScoringService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly ?KpiRuntimeConfigResolver $runtimeConfigResolver = null,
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
