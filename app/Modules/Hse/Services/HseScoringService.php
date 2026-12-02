<?php

namespace App\Modules\Hse\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Enums\ViolationType;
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
     * Automatically compute all 5 HSE Assessment indicators using active KPI profile config & bcmath.
     * STRICT RULES:
     * - Area-only safety inspections (attribution_scope = 'area_only') NEVER affect individual employees.
     * - Only individual inspections with complete, valid 6-item checklists enter scoring.
     * - Only VERIFIED violations incur penalty; HSE trainings respect point-in-time completed_date <= $end.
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
        // Read strictly from stored checklist_results (guaranteed consistent with boolean columns)
        $ppeCompliantCount = $inspections->filter(static fn (SafetyInspection $i): bool => ($i->checklist_results['ppe_worn'] ?? false) === true && (bool) $i->ppe_compliant)->count();
        $sopCompliantCount = $inspections->filter(static fn (SafetyInspection $i): bool => ($i->checklist_results['safety_sop'] ?? false) === true && (bool) $i->safety_sop_compliant)->count();
        $hazardReportedTotal = (int) $inspections->sum('hazard_reported_count');

        $checklistComplianceSum = '0.0000';
        foreach ($inspections as $insp) {
            $checklistComplianceSum = bcadd($checklistComplianceSum, (string) $insp->compliance_score, 4);
        }
        $checklistComplianceAvg = $this->round2(bcdiv($checklistComplianceSum, (string) $inspCount, 4));

        // Verified safety violations only (dismissed or unverified reported violations incur 0 penalty)
        $verifiedViolations = SafetyViolation::query()
            ->where('employee_id', $employee->id)
            ->where('status', ViolationStatus::VERIFIED->value)
            ->whereDate('violation_date', '>=', $start->toDateString())
            ->whereDate('violation_date', '<=', $end->toDateString())
            ->get();

        $totalViolationPenalty = '0.0000';
        $unreportedHazardCount = 0;
        foreach ($verifiedViolations as $vio) {
            $totalViolationPenalty = bcadd($totalViolationPenalty, (string) $vio->penalty_points, 4);
            if ($vio->violation_type === ViolationType::HAZARD_UNREPORTED) {
                $unreportedHazardCount++;
            }
        }

        // Mandatory HSE Trainings with point-in-time completed_date <= $end guard
        $hseTrainings = TrainingRecord::query()
            ->where('employee_id', $employee->id)
            ->where('category', TrainingCategory::HSE->value)
            ->where('is_mandatory', true)
            ->whereDate('scheduled_date', '<=', $end->toDateString())
            ->get();

        $assignedHseTrainings = $hseTrainings->where('completion_status', '!=', TrainingCompletionStatus::EXCUSED)->count();
        $completedHseTrainings = $hseTrainings->filter(static function (TrainingRecord $t) use ($end): bool {
            if ($t->completion_status !== TrainingCompletionStatus::COMPLETED) {
                return false;
            }

            return $t->completed_date === null || $t->completed_date->copy()->startOfDay()->lte($end);
        })->count();

        // 1. PPE Compliance
        $ppeScore = $this->percentage((string) $ppeCompliantCount, (string) $inspCount);

        // 2. Safety SOP Compliance
        $sopScore = $this->percentage((string) $sopCompliantCount, (string) $inspCount);

        // 3. Safety Violation: max(0, 100 - Σ verified penalty points)
        $violationScore = $this->clampScore(
            bcsub('100.0000', $totalViolationPenalty, 4),
            $indicatorDefs['HSE-VIO']['min_score'],
            $indicatorDefs['HSE-VIO']['max_score']
        );

        // 4. Safety Training
        $trainingScore = $assignedHseTrainings > 0
            ? $this->percentage((string) $completedHseTrainings, (string) $assignedHseTrainings)
            : '100.00';

        // 5. Hazard Reporting (parameters driven by active KPI profile version; default base 80 + 10*r - 25*u)
        $hzdParams = $indicatorDefs['HSE-HZD']['parameters'];
        $hzdBase = $resolver->numericParam($hzdParams, 'base_score', '80.0000', '0', '100');
        $hzdBonusRate = $resolver->numericParam($hzdParams, 'bonus_per_report', '10.0000', '0', '100');
        $hzdPenaltyRate = $resolver->numericParam($hzdParams, 'penalty_per_unreported', '25.0000', '0', '100');

        $hazardBonus = bcmul((string) $hazardReportedTotal, $hzdBonusRate, 4);
        $hazardPenalty = bcmul((string) $unreportedHazardCount, $hzdPenaltyRate, 4);
        $hazardScore = $this->clampScore(
            bcsub(bcadd($hzdBase, $hazardBonus, 4), $hazardPenalty, 4),
            $indicatorDefs['HSE-HZD']['min_score'],
            $indicatorDefs['HSE-HZD']['max_score']
        );

        $scoresMap = [
            'HSE-PPE' => [
                'score' => $this->clampScore($ppeScore, $indicatorDefs['HSE-PPE']['min_score'], $indicatorDefs['HSE-PPE']['max_score']),
                'detail' => "{$ppeCompliantCount} / {$inspCount} inspeksi individu patuh APD lengkap",
            ],
            'HSE-SOP' => [
                'score' => $this->clampScore($sopScore, $indicatorDefs['HSE-SOP']['min_score'], $indicatorDefs['HSE-SOP']['max_score']),
                'detail' => "{$sopCompliantCount} / {$inspCount} inspeksi individu patuh Safety SOP",
            ],
            'HSE-VIO' => [
                'score' => $violationScore,
                'detail' => $verifiedViolations->isEmpty()
                    ? 'Nihil pelanggaran K3 terverifikasi pada periode berjalan'
                    : "{$verifiedViolations->count()} pelanggaran K3 terverifikasi (Total penalti -{$this->round2($totalViolationPenalty)})",
            ],
            'HSE-TRN' => [
                'score' => $this->clampScore($trainingScore, $indicatorDefs['HSE-TRN']['min_score'], $indicatorDefs['HSE-TRN']['max_score']),
                'detail' => $assignedHseTrainings > 0
                    ? "{$completedHseTrainings} / {$assignedHseTrainings} pelatihan wajib K3/HSE selesai hingga akhir periode"
                    : 'Tidak ada jadwal pelatihan wajib HSE tertunda (100.00%)',
            ],
            'HSE-HZD' => [
                'score' => $hazardScore,
                'detail' => "{$hazardReportedTotal} laporan bahaya proaktif · {$unreportedHazardCount} kasus bahaya tidak dilaporkan",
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
                'hazard_reported_count' => $hazardReportedTotal,
                'hse_trainings_assigned' => $assignedHseTrainings,
                'hse_trainings_completed' => $completedHseTrainings,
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
