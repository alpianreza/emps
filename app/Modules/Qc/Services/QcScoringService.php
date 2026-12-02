<?php

namespace App\Modules\Qc\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Models\ReworkRecord;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class QcScoringService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly ?KpiRuntimeConfigResolver $runtimeConfigResolver = null,
    ) {}

    /**
     * Automatically compute all 6 QC Assessment indicators using active KPI profile config & bcmath.
     * STRICT RULE: ONLY defects & reworks attributed to root_cause = 'operator'
     * (affects_operator_score = true & not dismissed) penalize the operator.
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
        $runtimeConfig = $resolver->resolveForModule($profile, AssessmentSource::QC, $end);

        if (! $runtimeConfig['is_valid']) {
            return [
                'is_complete' => false,
                'status' => 'INVALID KPI CONFIGURATION',
                'total_score' => null,
                'missing_reasons' => [$runtimeConfig['error'] ?? 'Konfigurasi indikator QC tidak valid.'],
                'indicators' => [],
                'metrics' => ['inspections_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => [],
            ];
        }

        $indicatorDefs = $runtimeConfig['indicators'];
        $executedFormulas = $resolver->toExecutedFormulaSnapshot($indicatorDefs);

        $inspections = QcInspection::query()
            ->where('employee_id', $employee->id)
            ->whereDate('inspection_date', '>=', $start->toDateString())
            ->whereDate('inspection_date', '<=', $end->toDateString())
            ->get();

        $totalInspectedQty = (int) $inspections->sum('inspection_qty');

        if ($inspections->isEmpty() || $totalInspectedQty <= 0) {
            $emptyIndicators = [];
            $reason = $inspections->isEmpty()
                ? 'Catatan inspeksi QC (qc_inspections) periode ini belum tersedia.'
                : 'Total kuantitas inspeksi QC bernilai nol/tidak valid sehingga tidak dapat dinilai.';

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
                'metrics' => ['inspections_count' => $inspections->count(), 'total_inspected_qty' => $totalInspectedQty],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        $inspectionIds = $inspections->pluck('id')->all();

        $defects = DefectRecord::query()
            ->with(['category', 'rootCause'])
            ->whereIn('qc_inspection_id', $inspectionIds)
            ->get();

        $reworks = ReworkRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('rework_date', '>=', $start->toDateString())
            ->whereDate('rework_date', '<=', $end->toDateString())
            ->get();

        $totalSelfDetected = max(0, (int) $inspections->sum('self_detected_qty'));
        $compliantInspections = $inspections->where('quality_compliance_flag', true)->count();
        $inspectionsCount = $inspections->count();

        // Separate operator-attributed vs non-operator defects strictly
        $operatorDefectQty = 0;
        $weightedOperatorDefectQty = '0.0000';
        $nonOperatorDefectQty = 0;
        $repeatedOperatorEvents = 0;
        $underInvestigationCount = 0;

        foreach ($defects as $def) {
            if ($def->investigation_status === InvestigationStatus::UNDER_INVESTIGATION) {
                $underInvestigationCount++;
            }

            if ($def->affects_operator_score && $def->investigation_status !== InvestigationStatus::DISMISSED) {
                $operatorDefectQty += $def->defect_qty;
                $mult = (string) ($def->category?->weight_multiplier ?? '1.0000');
                $weightedOperatorDefectQty = bcadd(
                    $weightedOperatorDefectQty,
                    bcmul((string) $def->defect_qty, $mult, 4),
                    4
                );
                if ($def->is_repeated_defect) {
                    $repeatedOperatorEvents++;
                }
            } elseif ($def->investigation_status !== InvestigationStatus::DISMISSED) {
                $nonOperatorDefectQty += $def->defect_qty;
            }
        }

        $operatorReworkQty = (int) $reworks->where('affects_operator_score', true)->sum('rework_qty');
        $nonOperatorReworkQty = (int) $reworks->where('affects_operator_score', false)->sum('rework_qty');

        // Parameters driven by active KPI profile & formula version effective at $periodEnd
        $defectPenaltyFactor = $resolver->numericParam($indicatorDefs['QC-DEF']['parameters'], 'penalty_multiplier', '12', '0', '100');
        $reworkPenaltyFactor = $resolver->numericParam($indicatorDefs['QC-RWK']['parameters'], 'penalty_multiplier', '10', '0', '100');
        $repeatedPenalty = $resolver->numericParam($indicatorDefs['QC-RPT']['parameters'], 'penalty_per_event', '15.00', '0', '100');

        // 1. Defect Rate: max(0, 100 - (WeightedOperatorDefect / TotalInspected * 100 * penalty_multiplier))
        $rawOperatorDefectRatePct = bcdiv(bcmul($weightedOperatorDefectQty, '100', 8), (string) $totalInspectedQty, 6);
        $operatorDefectRatePct = $this->round2($rawOperatorDefectRatePct);
        $defectPenalty = bcmul($rawOperatorDefectRatePct, $defectPenaltyFactor, 6);
        $defectScore = $this->clampScore(
            bcsub('100.000000', $defectPenalty, 6),
            $indicatorDefs['QC-DEF']['min_score'],
            $indicatorDefs['QC-DEF']['max_score']
        );

        // 2. Rework Rate: max(0, 100 - (OperatorRework / TotalInspected * 100 * penalty_multiplier))
        $rawOperatorReworkRatePct = bcdiv(bcmul((string) $operatorReworkQty, '100', 8), (string) $totalInspectedQty, 6);
        $operatorReworkRatePct = $this->round2($rawOperatorReworkRatePct);
        $reworkPenalty = bcmul($rawOperatorReworkRatePct, $reworkPenaltyFactor, 6);
        $reworkScore = $this->clampScore(
            bcsub('100.000000', $reworkPenalty, 6),
            $indicatorDefs['QC-RWK']['min_score'],
            $indicatorDefs['QC-RWK']['max_score']
        );

        // 3. Repeated Defect: max(0, 100 - (RepeatedOperatorEvents * penalty_per_event))
        $repeatPenalty = bcmul((string) $repeatedOperatorEvents, $repeatedPenalty, 4);
        $repeatedScore = $this->clampScore(
            bcsub('100.0000', $repeatPenalty, 4),
            $indicatorDefs['QC-RPT']['min_score'],
            $indicatorDefs['QC-RPT']['max_score']
        );

        // 4. First Pass Yield: (TotalInspected - OperatorDefectQty) / TotalInspected * 100
        $operatorCleanFirstPass = max(0, $totalInspectedQty - $operatorDefectQty);
        $fpyScore = $this->clampScore(
            $this->percentage((string) $operatorCleanFirstPass, (string) $totalInspectedQty),
            $indicatorDefs['QC-FPY']['min_score'],
            $indicatorDefs['QC-FPY']['max_score']
        );

        // 5. Quality Compliance
        $complianceScore = $this->clampScore(
            $this->percentage((string) $compliantInspections, (string) $inspectionsCount),
            $indicatorDefs['QC-CMP']['min_score'],
            $indicatorDefs['QC-CMP']['max_score']
        );

        // 6. Self Detection: SelfDetected / (SelfDetected + OperatorDefectQty) * 100 (or 100 if zero defects)
        $detectDenominator = $totalSelfDetected + $operatorDefectQty;
        $selfDetectionScore = $detectDenominator > 0
            ? $this->clampScore($this->percentage((string) $totalSelfDetected, (string) $detectDenominator), $indicatorDefs['QC-SLF']['min_score'], $indicatorDefs['QC-SLF']['max_score'])
            : $indicatorDefs['QC-SLF']['max_score'];

        $scoresMap = [
            'QC-DEF' => [
                'score' => $defectScore,
                'detail' => "Defect Operator {$operatorDefectQty} pcs (tertimbang {$this->round2($weightedOperatorDefectQty)}) dari {$totalInspectedQty} inspeksi ({$operatorDefectRatePct}% · penalti ".rtrim(rtrim($defectPenaltyFactor, '0'), '.')."×) · Non-Operator {$nonOperatorDefectQty} pcs dikecualikan",
            ],
            'QC-RWK' => [
                'score' => $reworkScore,
                'detail' => "Rework Operator {$operatorReworkQty} pcs ({$operatorReworkRatePct}% · penalti ".rtrim(rtrim($reworkPenaltyFactor, '0'), '.')."×) · Rework Non-Operator {$nonOperatorReworkQty} pcs dikecualikan",
            ],
            'QC-RPT' => [
                'score' => $repeatedScore,
                'detail' => $repeatedOperatorEvents === 0
                    ? 'Tidak ada defect berulang (repeated defect) tanggung jawab operator'
                    : "{$repeatedOperatorEvents} kejadian repeated defect operator (Penalti -{$this->round2($repeatPenalty)})",
            ],
            'QC-FPY' => [
                'score' => $fpyScore,
                'detail' => "{$operatorCleanFirstPass} / {$totalInspectedQty} pcs lolos pertama kali (berbasis atribusi operator)",
            ],
            'QC-CMP' => [
                'score' => $complianceScore,
                'detail' => "{$compliantInspections} / {$inspectionsCount} inspeksi patuh standar kualitas",
            ],
            'QC-SLF' => [
                'score' => $selfDetectionScore,
                'detail' => $detectDenominator > 0
                    ? "{$totalSelfDetected} self-detected / {$detectDenominator} total temuan (self + QC operator)"
                    : 'Zero defect pada periode berjalan (100.00%)',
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
                'inspections_count' => $inspectionsCount,
                'total_inspected_qty' => $totalInspectedQty,
                'operator_defect_qty' => $operatorDefectQty,
                'weighted_operator_defect_qty' => $this->round2($weightedOperatorDefectQty),
                'non_operator_defect_qty' => $nonOperatorDefectQty,
                'operator_rework_qty' => $operatorReworkQty,
                'non_operator_rework_qty' => $nonOperatorReworkQty,
                'repeated_operator_events' => $repeatedOperatorEvents,
                'self_detected_qty' => $totalSelfDetected,
                'under_investigation_count' => $underInvestigationCount,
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
