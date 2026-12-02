<?php

namespace App\Modules\Hse\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class HseScoringService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly ?KpiRuntimeConfigResolver $runtimeConfigResolver = null,
    ) {}

    /**
     * Evidence-Based Simplified HSE Scoring (4 verified indicators = 100%):
     * - HSE-PPE (30%): Penggunaan APD (ppe_worn)
     * - HSE-SOP (25%): Kepatuhan SOP Keselamatan (safety_sop)
     * - HSE-CHK (25%): Checklist Keselamatan Kerja 6-Item (average 6-item compliance_score)
     * - HSE-VIO (20%): Pelanggaran K3 Terverifikasi (max(0, 100 - Σ verified penalty points))
     *
     * REMOVED FROM SCORING: Hazard Reporting (HSE-HZD: hazard_reported_count / unreported_hazards)
     * and duplicate Safety Training (HSE-TRN, already assessed in HRD module).
     * Area-only inspections NEVER affect individual employees.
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
        $runtimeConfig = $resolver->resolveForModule($profile, AssessmentSource::HSE, $end);

        if (! $runtimeConfig['is_valid']) {
            return [
                'is_complete' => false,
                'status' => 'INVALID KPI CONFIGURATION',
                'total_score' => null,
                'missing_reasons' => [$runtimeConfig['error'] ?? 'Konfigurasi indikator HSE tidak valid.'],
                'indicators' => [],
                'metrics' => ['individual_inspections_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => [],
            ];
        }

        $indicatorDefs = $runtimeConfig['indicators'];
        $executedFormulas = $resolver->toExecutedFormulaSnapshot($indicatorDefs);

        // STRICTLY individual-attributed inspections only!
        $allInspections = SafetyInspection::query()
            ->where('employee_id', $employee->id)
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereDate('inspection_date', '>=', $start->toDateString())
            ->whereDate('inspection_date', '<=', $end->toDateString())
            ->get();

        // Filter strictly to inspections with complete 6-item boolean checklist_results
        $incompleteInspections = 0;
        $inspections = $allInspections->filter(static function (SafetyInspection $insp) use (&$incompleteInspections): bool {
            $errors = HseService::validateChecklistCompleteness($insp->checklist_results);
            if ($errors !== []) {
                $incompleteInspections++;

                return false;
            }

            return true;
        })->values();

        if ($inspections->isEmpty()) {
            $emptyIndicators = [];
            $reason = $incompleteInspections > 0
                ? "Terdapat {$incompleteInspections} inspeksi HSE individu dengan checklist tidak lengkap (<6 item boolean valid)."
                : 'Catatan inspeksi HSE individu (safety_inspections) pada periode ini belum tersedia.';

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
                    'individual_inspections_count' => 0,
                    'incomplete_inspections_excluded' => $incompleteInspections,
                ],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        $inspCount = $inspections->count();
        // Read strictly from stored 6-item checklist_results
        $ppeCompliantCount = $inspections->filter(static fn (SafetyInspection $i): bool => ($i->checklist_results['ppe_worn'] ?? false) === true && (bool) $i->ppe_compliant)->count();
        $sopCompliantCount = $inspections->filter(static fn (SafetyInspection $i): bool => ($i->checklist_results['safety_sop'] ?? false) === true && (bool) $i->safety_sop_compliant)->count();

        $checklistComplianceSum = '0.0000';
        foreach ($inspections as $insp) {
            $passedItems = 0;
            foreach (array_keys(HseService::STANDARD_CHECKLIST) as $chkKey) {
                if (($insp->checklist_results[$chkKey] ?? false) === true) {
                    $passedItems++;
                }
            }
            $inspChecklistScore = bcdiv(bcmul((string) $passedItems, '100', 6), (string) count(HseService::STANDARD_CHECKLIST), 4);
            $checklistComplianceSum = bcadd($checklistComplianceSum, $inspChecklistScore, 4);
        }
        $checklistScoreRaw = bcdiv($checklistComplianceSum, (string) $inspCount, 4);
        $checklistComplianceAvg = $this->round2($checklistScoreRaw);

        // Verified safety violations only (dismissed or unverified reported violations incur 0 penalty)
        $verifiedViolations = SafetyViolation::query()
            ->where('employee_id', $employee->id)
            ->where('status', ViolationStatus::VERIFIED->value)
            ->whereDate('violation_date', '>=', $start->toDateString())
            ->whereDate('violation_date', '<=', $end->toDateString())
            ->get();

        $totalViolationPenalty = '0.0000';
        foreach ($verifiedViolations as $vio) {
            $totalViolationPenalty = bcadd($totalViolationPenalty, (string) $vio->penalty_points, 4);
        }

        // 1. Penggunaan APD (30%)
        $ppeScore = $this->percentage((string) $ppeCompliantCount, (string) $inspCount);

        // 2. Kepatuhan SOP Keselamatan (25%)
        $sopScore = $this->percentage((string) $sopCompliantCount, (string) $inspCount);

        // 3. Checklist Keselamatan Kerja 6-Item (25%)
        $checklistScore = $this->clampScore(
            $checklistScoreRaw,
            $indicatorDefs['HSE-CHK']['min_score'],
            $indicatorDefs['HSE-CHK']['max_score']
        );

        // 4. Pelanggaran K3 Terverifikasi (20%): max(0, 100 - Σ verified penalty points)
        $violationScore = $this->clampScore(
            bcsub('100.0000', $totalViolationPenalty, 4),
            $indicatorDefs['HSE-VIO']['min_score'],
            $indicatorDefs['HSE-VIO']['max_score']
        );

        $scoresMap = [
            'HSE-PPE' => [
                'score' => $this->clampScore($ppeScore, $indicatorDefs['HSE-PPE']['min_score'], $indicatorDefs['HSE-PPE']['max_score']),
                'detail' => "{$ppeCompliantCount} / {$inspCount} inspeksi individu patuh APD lengkap",
            ],
            'HSE-SOP' => [
                'score' => $this->clampScore($sopScore, $indicatorDefs['HSE-SOP']['min_score'], $indicatorDefs['HSE-SOP']['max_score']),
                'detail' => "{$sopCompliantCount} / {$inspCount} inspeksi individu patuh SOP Keselamatan",
            ],
            'HSE-CHK' => [
                'score' => $checklistScore,
                'detail' => "Rata-rata kepatuhan 6 item checklist keselamatan kerja ({$checklistComplianceAvg}%) dari {$inspCount} inspeksi",
            ],
            'HSE-VIO' => [
                'score' => $violationScore,
                'detail' => $verifiedViolations->isEmpty()
                    ? 'Nihil pelanggaran K3 terverifikasi pada periode berjalan'
                    : "{$verifiedViolations->count()} pelanggaran K3 terverifikasi (Total penalti -{$this->round2($totalViolationPenalty)})",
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
                'individual_inspections_count' => $inspCount,
                'incomplete_inspections_excluded' => $incompleteInspections,
                'ppe_compliant_count' => $ppeCompliantCount,
                'sop_compliant_count' => $sopCompliantCount,
                'checklist_compliance_avg' => $checklistComplianceAvg,
                'verified_violations_count' => $verifiedViolations->count(),
                'total_violation_penalty' => $this->round2($totalViolationPenalty),
                'hazard_reporting_excluded_from_score' => true,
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

    private function clampScore(string $value, string $min = '0.0000', string $max = '100.0000'): string
    {
        if (bccomp($value, $min, 4) < 0) {
            return $min;
        }
        if (bccomp($value, $max, 4) > 0) {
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
