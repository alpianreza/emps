<?php

namespace App\Modules\Production\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Production\Models\DowntimeRecord;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Models\WorkingHour;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class ProductionScoringService
{
    private const DEFAULT_WEIGHTS = [
        'PROD-TGT' => ['name' => 'Target Achievement', 'weight' => '30.00'],
        'PROD-PRD' => ['name' => 'Productivity (SMV Efficiency)', 'weight' => '25.00'],
        'PROD-UTL' => ['name' => 'Working Time Utilization', 'weight' => '10.00'],
        'PROD-CMP' => ['name' => 'Job Completion', 'weight' => '10.00'],
        'PROD-RWK' => ['name' => 'Rework Rate', 'weight' => '10.00'],
        'PROD-SOP' => ['name' => 'SOP Compliance', 'weight' => '10.00'],
        'PROD-FLX' => ['name' => 'Work Flexibility', 'weight' => '5.00'],
    ];

    private const REWORK_PENALTY_FACTOR = '8';

    private const FLEXIBILITY_TARGET_OPS = 2;

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
    ) {}

    /**
     * Automatically compute all 7 Production Assessment indicators using SMV-calibrated
     * decimal precision (bcmath). Never compares raw unit counts across different operations
     * and never penalizes non-operator downtime.
     *
     * @return array{
     *   is_complete: bool,
     *   status: string,
     *   total_score: ?string,
     *   missing_reasons: list<string>,
     *   indicators: array<string, array{code: string, name: string, weight_pct: string, score: ?string, weighted_score: ?string, detail: string}>,
     *   metrics: array<string, mixed>,
     *   profile_code: ?string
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
        $weights = self::DEFAULT_WEIGHTS;

        $records = ProductionRecord::query()
            ->with(['order', 'operation'])
            ->where('employee_id', $employee->id)
            ->whereDate('record_date', '>=', $start->toDateString())
            ->whereDate('record_date', '<=', $end->toDateString())
            ->get();

        // Data completeness check (Section 16: missing data != 0)
        if ($records->isEmpty()) {
            $emptyIndicators = [];
            foreach ($weights as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight'],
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
                'metrics' => [
                    'records_count' => 0,
                ],
                'profile_code' => $profile?->code,
            ];
        }

        $recordDates = $records->pluck('record_date')->map(static fn ($d) => $d->toDateString())->unique()->values()->all();

        $workingHours = WorkingHour::query()
            ->where('employee_id', $employee->id)
            ->whereIn('work_date', $recordDates)
            ->get()
            ->keyBy(static fn (WorkingHour $wh): string => $wh->work_date->toDateString());

        $downtimes = DowntimeRecord::query()
            ->whereDate('record_date', '>=', $start->toDateString())
            ->whereDate('record_date', '<=', $end->toDateString())
            ->where(function ($q) use ($employee): void {
                $q->where('employee_id', $employee->id)
                    ->orWhere(function ($secQ) use ($employee): void {
                        $secQ->whereNull('employee_id')
                            ->where('section_id', $employee->section_id);
                    });
            })
            ->whereIn('record_date', $recordDates)
            ->get();

        $nonOperatorDowntimeMin = (int) $downtimes->where('attributable_to_operator', false)->sum('downtime_minutes');
        $operatorDowntimeMin = (int) $downtimes->where('attributable_to_operator', true)->sum('downtime_minutes');

        // Sum effective working minutes across all active production dates
        $effectiveWorkingMinutes = 0;
        foreach ($recordDates as $dateKey) {
            /** @var WorkingHour|null $wh */
            $wh = $workingHours->get($dateKey);
            $effectiveWorkingMinutes += $wh ? ($wh->effective_working_minutes + $wh->overtime_minutes) : 480;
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

        foreach ($records as $rec) {
            $totalActualOutput += $rec->actual_output;
            $totalReworkQty += $rec->rework_qty;
            $earnedStandardMinutes = bcadd($earnedStandardMinutes, (string) $rec->earned_standard_minutes, 4);

            // SMV-calibrated target minutes ensure multi-style / multi-operation fairness
            $recTargetSmv = bcmul((string) $rec->adjusted_target_snapshot, (string) $rec->smv_applied, 4);
            $targetStandardMinutes = bcadd($targetStandardMinutes, $recTargetSmv, 4);

            if ($rec->sop_compliance_flag) {
                $sopCompliantCount++;
            }
            if ($rec->order_completed_on_time) {
                $onTimeCount++;
            }
            $distinctOperationIds[$rec->operation_id] = true;
        }

        $recordsCount = $records->count();
        $distinctOpsCount = count($distinctOperationIds);

        // 1. Target Achievement (30%): SMV-calibrated Actual Output / Adjusted Target × 100 (capped at 100)
        $targetAchievementRaw = bccomp($targetStandardMinutes, '0.0000', 4) > 0
            ? $this->percentage($earnedStandardMinutes, $targetStandardMinutes)
            : '0.00';
        $targetAchievementScore = $this->clampScore($targetAchievementRaw);

        // 2. Productivity (25%): Earned Standard Minutes / Available Working Minutes × 100 (capped at 100)
        $productivityRaw = $this->percentage($earnedStandardMinutes, (string) $availableWorkingMinutes);
        $productivityScore = $this->clampScore($productivityRaw);

        // 3. Working Time Utilization (10%): Active Production Minutes / Available Working Minutes × 100
        $utilizationScore = $this->clampScore($this->percentage((string) $activeProductionMinutes, (string) $availableWorkingMinutes));

        // 4. Job Completion (10%): On-time completed assignments / total assignments × 100
        $jobCompletionScore = $this->percentage((string) $onTimeCount, (string) $recordsCount);

        // 5. Rework Rate (10%): max(0, 100 - (rework_qty / actual_output * 100 * 8))
        $reworkRatePct = $totalActualOutput > 0
            ? $this->percentage((string) $totalReworkQty, (string) $totalActualOutput)
            : '0.00';
        $reworkPenalty = bcmul($reworkRatePct, self::REWORK_PENALTY_FACTOR, 4);
        $reworkScore = $this->clampScore(bcsub('100.0000', $reworkPenalty, 4));

        // 6. SOP Compliance (10%)
        $sopScore = $this->percentage((string) $sopCompliantCount, (string) $recordsCount);

        // 7. Work Flexibility (5%): Distinct operations executed / target multi-ops (2) × 100
        $flexibilityScore = $this->clampScore($this->percentage((string) $distinctOpsCount, (string) self::FLEXIBILITY_TARGET_OPS));

        $scoresMap = [
            'PROD-TGT' => [
                'score' => $targetAchievementScore,
                'detail' => "SMV Aktual {$this->round2($earnedStandardMinutes)} / Target Terkalibrasi {$this->round2($targetStandardMinutes)} mnt (Cap 100%; Aktual {$targetAchievementRaw}%)",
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
                'detail' => "Rework {$totalReworkQty} / {$totalActualOutput} pcs ({$reworkRatePct}% · Faktor penalti 8×)",
            ],
            'PROD-SOP' => [
                'score' => $sopScore,
                'detail' => "{$sopCompliantCount}/{$recordsCount} catatan operasional patuh SOP",
            ],
            'PROD-FLX' => [
                'score' => $flexibilityScore,
                'detail' => "{$distinctOpsCount} operasi berbeda dikerjakan pada periode (target multi-proses: ".self::FLEXIBILITY_TARGET_OPS.')',
            ],
        ];

        $indicatorResults = [];
        $weightedSum = '0.0000';

        foreach ($weights as $code => $meta) {
            $rawScore = $scoresMap[$code]['score'];
            $wPct = $meta['weight'];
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
        ];
    }

    private function percentage(string $numerator, string $denominator): string
    {
        if (bccomp($denominator, '0', 4) <= 0) {
            return '0.00';
        }

        return $this->round2(bcdiv(bcmul($numerator, '100', 6), $denominator, 6));
    }

    private function clampScore(string $value): string
    {
        if (bccomp($value, '0.00', 4) < 0) {
            return '0.00';
        }
        if (bccomp($value, '100.00', 4) > 0) {
            return '100.00';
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
