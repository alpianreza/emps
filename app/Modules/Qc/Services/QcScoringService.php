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
     * Evidence-Based Simplified QC Scoring (3 pure actual-inspection indicators = 100%):
     * - QC-DEF (50%): Actual Defect Rate (all non-dismissed actual defects / total inspected qty)
     * - QC-FPY (30%): Actual First Pass Yield ((total inspected - actual defects) / total inspected)
     * - QC-RWK (20%): Actual Rework Rate (all non-dismissed actual rework / total inspected qty)
     *
     * REMOVED FROM SCORING: Operator vs Non-Operator blame attribution (affects_operator_score),
     * root-cause blame investigation for individual penalties, repeated defect flag (QC-RPT),
     * manual compliance checkbox (QC-CMP), and manual self-detection count (QC-SLF).
     * Defect categories, root causes, and investigation history remain stored for quality reports only.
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

        $defectsByInspection = DefectRecord::query()
            ->whereIn('qc_inspection_id', $inspectionIds)
            ->get()
            ->groupBy('qc_inspection_id');

        $reworks = ReworkRecord::query()
            ->with('defectRecord')
            ->where('employee_id', $employee->id)
            ->whereDate('rework_date', '>=', $start->toDateString())
            ->whereDate('rework_date', '<=', $end->toDateString())
            ->get();

        // Pure actual inspection defect total — NO operator vs non-operator blame filtering!
        // Only records explicitly DISMISSED (verified data entry error) are excluded.
        $actualDefectQty = 0;
        $dismissedDefectQty = 0;
        foreach ($inspections as $insp) {
            $inspDefects = $defectsByInspection->get($insp->id);
            if ($inspDefects && $inspDefects->isNotEmpty()) {
                foreach ($inspDefects as $def) {
                    if ($def->investigation_status === InvestigationStatus::DISMISSED) {
                        $dismissedDefectQty += (int) $def->defect_qty;
                    } else {
                        $actualDefectQty += (int) $def->defect_qty;
                    }
                }
            } else {
                // Direct inspection defect_qty without speculative root-cause breakdown
                $actualDefectQty += max(0, (int) $insp->defect_qty);
            }
        }

        // Pure actual rework total — NO operator vs non-operator blame filtering!
        $actualReworkQty = 0;
        foreach ($reworks as $rwk) {
            if ($rwk->defectRecord && $rwk->defectRecord->investigation_status === InvestigationStatus::DISMISSED) {
                continue;
            }
            $actualReworkQty += (int) $rwk->rework_qty;
        }

        $inspectionsCount = $inspections->count();

        // Parameters driven by active KPI profile & formula version effective at $periodEnd
        $defectPenaltyFactor = $resolver->numericParam($indicatorDefs['QC-DEF']['parameters'], 'penalty_multiplier', '12', '0', '100');
        $reworkPenaltyFactor = $resolver->numericParam($indicatorDefs['QC-RWK']['parameters'], 'penalty_multiplier', '10', '0', '100');

        // 1. Actual Defect Rate (50%): max(0, 100 - ((actual_defect_qty / total_inspected_qty) * 100 * penalty_multiplier))
        $rawActualDefectRatePct = bcdiv(bcmul((string) $actualDefectQty, '100', 8), (string) $totalInspectedQty, 6);
        $actualDefectRatePct = $this->round2($rawActualDefectRatePct);
        $defectPenalty = bcmul($rawActualDefectRatePct, $defectPenaltyFactor, 6);
        $defectScore = $this->clampScore(
            bcsub('100.000000', $defectPenalty, 6),
            $indicatorDefs['QC-DEF']['min_score'],
            $indicatorDefs['QC-DEF']['max_score']
        );

        // 2. Actual First Pass Yield (30%): ((total_inspected_qty - actual_defect_qty) / total_inspected_qty) * 100
        $actualCleanFirstPass = max(0, $totalInspectedQty - $actualDefectQty);
        $fpyScore = $this->clampScore(
            $this->percentage((string) $actualCleanFirstPass, (string) $totalInspectedQty),
            $indicatorDefs['QC-FPY']['min_score'],
            $indicatorDefs['QC-FPY']['max_score']
        );

        // 3. Actual Rework Rate (20%): max(0, 100 - ((actual_rework_qty / total_inspected_qty) * 100 * penalty_multiplier))
        $rawActualReworkRatePct = bcdiv(bcmul((string) $actualReworkQty, '100', 8), (string) $totalInspectedQty, 6);
        $actualReworkRatePct = $this->round2($rawActualReworkRatePct);
        $reworkPenalty = bcmul($rawActualReworkRatePct, $reworkPenaltyFactor, 6);
        $reworkScore = $this->clampScore(
            bcsub('100.000000', $reworkPenalty, 6),
            $indicatorDefs['QC-RWK']['min_score'],
            $indicatorDefs['QC-RWK']['max_score']
        );

        $scoresMap = [
            'QC-DEF' => [
                'score' => $defectScore,
                'detail' => "Defect Aktual {$actualDefectQty} pcs dari {$totalInspectedQty} inspeksi ({$actualDefectRatePct}% · penalti ".rtrim(rtrim($defectPenaltyFactor, '0'), '.').'× · berbasis hasil inspeksi aktual)',
            ],
            'QC-FPY' => [
                'score' => $fpyScore,
                'detail' => "{$actualCleanFirstPass} / {$totalInspectedQty} pcs lolos pertama kali (hasil inspeksi aktual)",
            ],
            'QC-RWK' => [
                'score' => $reworkScore,
                'detail' => "Rework Aktual {$actualReworkQty} pcs dari {$totalInspectedQty} inspeksi ({$actualReworkRatePct}% · penalti ".rtrim(rtrim($reworkPenaltyFactor, '0'), '.').'×)',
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
                'actual_defect_qty' => $actualDefectQty,
                'actual_defect_rate_pct' => $actualDefectRatePct,
                'actual_rework_qty' => $actualReworkQty,
                'actual_rework_rate_pct' => $actualReworkRatePct,
                'actual_fpy_qty' => $actualCleanFirstPass,
                'dismissed_defect_qty' => $dismissedDefectQty,
                'attribution_excluded_from_score' => true,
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
