<?php

namespace App\Modules\Production\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use App\Modules\Production\Models\DowntimeRecord;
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
     * Automatically compute all 7 Production Assessment indicators using active KPI profile config
     * and SMV-calibrated decimal precision (bcmath). Never compares raw unit counts across different
     * operations, never penalizes non-operator downtime, and requires working_hours coverage.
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

        // P6 #14 Coverage Check: every production date MUST have a valid WorkingHour record (never silently invent 480m!)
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

        $downtimes = DowntimeRecord::query()
            ->whereDate('record_date', '>=', $start->toDateString())
            ->whereDate('record_date', '<=', $end->toDateString())
            ->where(function ($q) use ($employee): void {
                $q->where('employee_id', $employee->id);
                if ($employee->section_id !== null) {
                    $q->orWhere(function ($secQ) use ($employee): void {
                        $secQ->whereNull('employee_id')
                            ->where('section_id', $employee->section_id);
                    });
                }
            })
            ->whereIn('record_date', $recordDates)
            ->get();

        $nonOperatorDowntimeMin = (int) $downtimes->where('attributable_to_operator', false)->sum('downtime_minutes');
        $operatorDowntimeMin = (int) $downtimes->where('attributable_to_operator', true)->sum('downtime_minutes');

        $nonOpDowntimeByDate = [];
        foreach ($downtimes->where('attributable_to_operator', false) as $dt) {
            $dKey = $dt->record_date->toDateString();
            $nonOpDowntimeByDate[$dKey] = ($nonOpDowntimeByDate[$dKey] ?? 0) + (int) $dt->downtime_minutes;
        }

        // Sum effective working minutes across all active production dates and track per-date net available minutes
        $effectiveWorkingMinutes = 0;
        $availableMinutesByDate = [];
        foreach ($recordDates as $dateKey) {
            /** @var WorkingHour $wh */
            $wh = $workingHours->get($dateKey);
            $dayEffective = $wh->effective_working_minutes + $wh->overtime_minutes;
            $effectiveWorkingMinutes += $dayEffective;
            $availableMinutesByDate[$dateKey] = max(1, $dayEffective - ($nonOpDowntimeByDate[$dateKey] ?? 0));
        }

        // Available Working Minutes excludes non-operator downtime (machine breakdown, material wait, power outage)
        $availableWorkingMinutes = max(1, $effectiveWorkingMinutes - $nonOperatorDowntimeMin);
        $activeProductionMinutes = max(0, $availableWorkingMinutes - $operatorDowntimeMin);

        // Aggregate SMV-calibrated output, adjusted target SMV, rework, SOP, on-time completion, distinct operations
        $totalActualOutput = 0;
        $totalReworkQty = 0;
        $earnedStandardMinutes = '0.0000';
        $targetStandardMinutes = '0.0000';
        $sopCompliantCount = 0;
        $onTimeCount = 0;
        $distinctOperationIds = [];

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

                if ($rec->sop_compliance_flag) {
                    $sopCompliantCount++;
                }
                if ($rec->order_completed_on_time) {
                    $onTimeCount++;
                }
                if ($rec->actual_output > 0) {
                    $distinctOperationIds[$rec->operation_id] = true;
                }
            }

            // Prevent same-day multi-operation double-counted full-day targets & protect against post-output logged non-op downtime
            $dayAvailStr = number_format((float) $availableMinutesByDate[$dateKey], 4, '.', '');
            $hasNonOpDowntime = ($nonOpDowntimeByDate[$dateKey] ?? 0) > 0;
            if (($dayRecords->count() > 1 || $hasNonOpDowntime) && bccomp($dayRawTargetSmv, $dayAvailStr, 4) > 0) {
                $dayRawTargetSmv = $dayAvailStr;
            }

            $targetStandardMinutes = bcadd($targetStandardMinutes, $dayRawTargetSmv, 4);
        }

        $recordsCount = $records->count();
        $distinctOpsCount = count($distinctOperationIds);

        // Runtime parameters from active KPI profile
        $tgtCapMax = $resolver->numericParam($indicatorDefs['PROD-TGT']['parameters'], 'cap_max', $indicatorDefs['PROD-TGT']['max_score'], '1', '200');
        $prdCapMax = $resolver->numericParam($indicatorDefs['PROD-PRD']['parameters'], 'cap_max', $indicatorDefs['PROD-PRD']['max_score'], '1', '200');
        $reworkPenaltyFactor = $resolver->numericParam($indicatorDefs['PROD-RWK']['parameters'], 'penalty_multiplier', '8', '0', '100');
        $flexTargetOps = $resolver->numericParam($indicatorDefs['PROD-FLX']['parameters'], 'target_ops', '2', '1', '20');

        // 1. Target Achievement: SMV-calibrated Actual Output / Adjusted Target × 100
        $targetAchievementRaw = bccomp($targetStandardMinutes, '0.0000', 4) > 0
            ? $this->percentage($earnedStandardMinutes, $targetStandardMinutes)
            : '0.00';
        $targetAchievementScore = $this->clampScore($targetAchievementRaw, $indicatorDefs['PROD-TGT']['min_score'], $tgtCapMax);

        // 2. Productivity: Earned Standard Minutes / Available Working Minutes × 100
        $productivityRaw = $this->percentage($earnedStandardMinutes, (string) $availableWorkingMinutes);
        $productivityScore = $this->clampScore($productivityRaw, $indicatorDefs['PROD-PRD']['min_score'], $prdCapMax);

        // 3. Working Time Utilization: Active Production Minutes / Available Working Minutes × 100
        $utilizationScore = $this->clampScore(
            $this->percentage((string) $activeProductionMinutes, (string) $availableWorkingMinutes),
            $indicatorDefs['PROD-UTL']['min_score'],
            $indicatorDefs['PROD-UTL']['max_score']
        );

        // 4. Job Completion: On-time completed assignments / total assignments × 100
        $jobCompletionScore = $this->clampScore(
            $this->percentage((string) $onTimeCount, (string) $recordsCount),
            $indicatorDefs['PROD-CMP']['min_score'],
            $indicatorDefs['PROD-CMP']['max_score']
        );

        // 5. Rework Rate: max(0, 100 - (rework_qty / actual_output * 100 * penalty_multiplier))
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

        // 6. SOP Compliance
        $sopScore = $this->clampScore(
            $this->percentage((string) $sopCompliantCount, (string) $recordsCount),
            $indicatorDefs['PROD-SOP']['min_score'],
            $indicatorDefs['PROD-SOP']['max_score']
        );

        // 7. Work Flexibility: Distinct productive operations executed / target multi-ops × 100
        $flexibilityScore = $this->clampScore(
            $this->percentage((string) $distinctOpsCount, $flexTargetOps),
            $indicatorDefs['PROD-FLX']['min_score'],
            $indicatorDefs['PROD-FLX']['max_score']
        );

        $scoresMap = [
            'PROD-TGT' => [
                'score' => $targetAchievementScore,
                'detail' => "SMV Aktual {$this->round2($earnedStandardMinutes)} / Target Terkalibrasi {$this->round2($targetStandardMinutes)} mnt (Cap ".rtrim(rtrim($tgtCapMax, '0'), '.')."%; Aktual {$targetAchievementRaw}%)",
            ],
            'PROD-PRD' => [
                'score' => $productivityScore,
                'detail' => "Earned SMV {$this->round2($earnedStandardMinutes)} mnt / Waktu Tersedia {$availableWorkingMinutes} mnt (Downtime Non-Op {$nonOperatorDowntimeMin}m dikecualikan; Efisiensi {$productivityRaw}%)",
            ],
            'PROD-UTL' => [
                'score' => $utilizationScore,
                'detail' => "Waktu Aktif {$activeProductionMinutes} / {$availableWorkingMinutes} mnt (Downtime Operator: {$operatorDowntimeMin}m)",
            ],
            'PROD-CMP' => [
                'score' => $jobCompletionScore,
                'detail' => "{$onTimeCount}/{$recordsCount} penugasan order selesai tepat waktu",
            ],
            'PROD-RWK' => [
                'score' => $reworkScore,
                'detail' => "Rework {$totalReworkQty} / {$totalActualOutput} pcs ({$reworkRatePct}% · Faktor penalti ".rtrim(rtrim($reworkPenaltyFactor, '0'), '.').'×)',
            ],
            'PROD-SOP' => [
                'score' => $sopScore,
                'detail' => "{$sopCompliantCount}/{$recordsCount} catatan operasional patuh SOP",
            ],
            'PROD-FLX' => [
                'score' => $flexibilityScore,
                'detail' => "{$distinctOpsCount} operasi produktif berbeda dikerjakan pada periode (target multi-proses: ".(int) $flexTargetOps.')',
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
                'records_count' => $recordsCount,
                'production_days' => count($recordDates),
                'total_actual_output' => $totalActualOutput,
                'total_rework_qty' => $totalReworkQty,
                'rework_rate_pct' => $reworkRatePct,
                'earned_standard_minutes' => $this->round2($earnedStandardMinutes),
                'target_standard_minutes' => $this->round2($targetStandardMinutes),
                'effective_working_minutes' => $effectiveWorkingMinutes,
                'non_operator_downtime_minutes' => $nonOperatorDowntimeMin,
                'operator_downtime_minutes' => $operatorDowntimeMin,
                'available_working_minutes' => $availableWorkingMinutes,
                'raw_efficiency_pct' => $productivityRaw,
                'distinct_operations_count' => $distinctOpsCount,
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
