<?php

namespace App\Modules\Qc\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Qc\Enums\InvestigationStatus;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Models\ReworkRecord;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class QcScoringService
{
    private const DEFAULT_WEIGHTS = [
        'QC-DEF' => ['name' => 'Defect Rate (Operator)', 'weight' => '35.00'],
        'QC-RWK' => ['name' => 'Rework Rate (Operator)', 'weight' => '20.00'],
        'QC-RPT' => ['name' => 'Repeated Defect', 'weight' => '15.00'],
        'QC-FPY' => ['name' => 'First Pass Yield', 'weight' => '15.00'],
        'QC-CMP' => ['name' => 'Quality Compliance', 'weight' => '10.00'],
        'QC-SLF' => ['name' => 'Self Detection', 'weight' => '5.00'],
    ];

    private const DEFECT_PENALTY_FACTOR = '12';

    private const REWORK_PENALTY_FACTOR = '10';

    private const REPEATED_DEFECT_PENALTY = '15.00';

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
    ) {}

    /**
     * Automatically compute all 6 QC Assessment indicators using bcmath.
     * STRICT RULE (Section 9): ONLY defects & reworks attributed to root_cause = 'operator'
     * (affects_operator_score = true & not dismissed) penalize the operator.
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

        $inspections = QcInspection::query()
            ->where('employee_id', $employee->id)
            ->whereDate('inspection_date', '>=', $start->toDateString())
            ->whereDate('inspection_date', '<=', $end->toDateString())
            ->get();

        if ($inspections->isEmpty()) {
            $emptyIndicators = [];
            foreach ($weights as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight'],
                    'score' => null,
                    'weighted_score' => null,
                    'detail' => 'Belum ada catatan inspeksi QC pada periode ini.',
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => ['Catatan inspeksi QC (qc_inspections) periode ini belum tersedia.'],
                'indicators' => $emptyIndicators,
                'metrics' => ['inspections_count' => 0],
                'profile_code' => $profile?->code,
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

        $totalInspectedQty = (int) $inspections->sum('inspection_qty');
        $totalSelfDetected = (int) $inspections->sum('self_detected_qty');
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

        // 1. Defect Rate (35%): max(0, 100 - (WeightedOperatorDefect / TotalInspected * 100 * 12))
        // Keep 6-decimal precision on the rate before multiplying by penalty factor to avoid rounding amplification.
        $rawOperatorDefectRatePct = $totalInspectedQty > 0
            ? bcdiv(bcmul($weightedOperatorDefectQty, '100', 8), (string) $totalInspectedQty, 6)
            : '0.000000';
        $operatorDefectRatePct = $this->round2($rawOperatorDefectRatePct);
        $defectPenalty = bcmul($rawOperatorDefectRatePct, self::DEFECT_PENALTY_FACTOR, 6);
        $defectScore = $this->clampScore(bcsub('100.000000', $defectPenalty, 6));

        // 2. Rework Rate (20%): max(0, 100 - (OperatorRework / TotalInspected * 100 * 10))
        $rawOperatorReworkRatePct = $totalInspectedQty > 0
            ? bcdiv(bcmul((string) $operatorReworkQty, '100', 8), (string) $totalInspectedQty, 6)
            : '0.000000';
        $operatorReworkRatePct = $this->round2($rawOperatorReworkRatePct);
        $reworkPenalty = bcmul($rawOperatorReworkRatePct, self::REWORK_PENALTY_FACTOR, 6);
        $reworkScore = $this->clampScore(bcsub('100.000000', $reworkPenalty, 6));

        // 3. Repeated Defect (15%): max(0, 100 - (RepeatedOperatorEvents * 15))
        $repeatPenalty = bcmul((string) $repeatedOperatorEvents, self::REPEATED_DEFECT_PENALTY, 4);
        $repeatedScore = $this->clampScore(bcsub('100.0000', $repeatPenalty, 4));

        // 4. First Pass Yield (15%): (TotalInspected - OperatorDefectQty) / TotalInspected * 100
        $operatorCleanFirstPass = max(0, $totalInspectedQty - $operatorDefectQty);
        $fpyScore = $this->percentage((string) $operatorCleanFirstPass, (string) $totalInspectedQty);

        // 5. Quality Compliance (10%)
        $complianceScore = $this->percentage((string) $compliantInspections, (string) $inspectionsCount);

        // 6. Self Detection (5%): SelfDetected / (SelfDetected + OperatorDefectQty) * 100 (or 100 if zero defects)
        $detectDenominator = $totalSelfDetected + $operatorDefectQty;
        $selfDetectionScore = $detectDenominator > 0
            ? $this->percentage((string) $totalSelfDetected, (string) $detectDenominator)
            : '100.00';

        $scoresMap = [
            'QC-DEF' => [
                'score' => $defectScore,
                'detail' => "Defect Operator {$operatorDefectQty} pcs (tertimbang {$this->round2($weightedOperatorDefectQty)}) dari {$totalInspectedQty} inspeksi ({$operatorDefectRatePct}%) · Non-Operator {$nonOperatorDefectQty} pcs dikecualikan",
            ],
            'QC-RWK' => [
                'score' => $reworkScore,
                'detail' => "Rework Operator {$operatorReworkQty} pcs ({$operatorReworkRatePct}%) · Rework Non-Operator {$nonOperatorReworkQty} pcs dikecualikan",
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
        if (bccomp($value, '0.000000', 6) < 0) {
            return '0.00';
        }
        if (bccomp($value, '100.000000', 6) > 0) {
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
