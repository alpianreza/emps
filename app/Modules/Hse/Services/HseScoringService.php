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
use App\Modules\Kpi\Services\KpiConfigurationService;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class HseScoringService
{
    private const DEFAULT_WEIGHTS = [
        'HSE-PPE' => ['name' => 'PPE Compliance (APD)', 'weight' => '30.00'],
        'HSE-SOP' => ['name' => 'Safety SOP Compliance', 'weight' => '25.00'],
        'HSE-VIO' => ['name' => 'Safety Violation Record', 'weight' => '20.00'],
        'HSE-TRN' => ['name' => 'Safety Training', 'weight' => '15.00'],
        'HSE-HZD' => ['name' => 'Hazard Reporting', 'weight' => '10.00'],
    ];

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
    ) {}

    /**
     * Automatically compute all 5 HSE Assessment indicators using bcmath.
     * STRICT SECTION 12 RULE: Area-only safety inspections (attribution_scope = 'area_only')
     * NEVER penalize or automatically apply to individual employees!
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

        // STRICTLY individual-attributed inspections only!
        $inspections = SafetyInspection::query()
            ->where('employee_id', $employee->id)
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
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
                    'detail' => 'Belum ada inspeksi HSE beratribusi individu pada periode ini.',
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => ['Catatan inspeksi HSE individu (safety_inspections) pada periode ini belum tersedia.'],
                'indicators' => $emptyIndicators,
                'metrics' => ['individual_inspections_count' => 0],
                'profile_code' => $profile?->code,
            ];
        }

        $inspCount = $inspections->count();
        $ppeCompliantCount = $inspections->where('ppe_compliant', true)->count();
        $sopCompliantCount = $inspections->where('safety_sop_compliant', true)->count();
        $hazardReportedTotal = (int) $inspections->sum('hazard_reported_count');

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

        // Mandatory HSE Trainings from Phase 3 training_records
        $hseTrainings = TrainingRecord::query()
            ->where('employee_id', $employee->id)
            ->where('category', TrainingCategory::HSE->value)
            ->where('is_mandatory', true)
            ->whereDate('scheduled_date', '<=', $end->toDateString())
            ->get();

        $assignedHseTrainings = $hseTrainings->where('completion_status', '!=', TrainingCompletionStatus::EXCUSED)->count();
        // Point-in-time protection: only count training as completed in this period if completed_date <= $end
        $completedHseTrainings = $hseTrainings->filter(static function (TrainingRecord $t) use ($end): bool {
            if ($t->completion_status !== TrainingCompletionStatus::COMPLETED) {
                return false;
            }

            return $t->completed_date === null || $t->completed_date->copy()->startOfDay()->lte($end);
        })->count();

        // 1. PPE Compliance (30%)
        $ppeScore = $this->percentage((string) $ppeCompliantCount, (string) $inspCount);

        // 2. Safety SOP (25%)
        $sopScore = $this->percentage((string) $sopCompliantCount, (string) $inspCount);

        // 3. Safety Violation (20%): max(0, 100 - Σ verified penalty points)
        $violationScore = $this->clampScore(bcsub('100.0000', $totalViolationPenalty, 4));

        // 4. Safety Training (15%)
        $trainingScore = $assignedHseTrainings > 0
            ? $this->percentage((string) $completedHseTrainings, (string) $assignedHseTrainings)
            : '100.00';

        // 5. Hazard Reporting (10%): Base 80 + 10*reported - 25*unreported_violations, clamped 0..100
        $hazardBonus = bcmul((string) $hazardReportedTotal, '10.0000', 4);
        $hazardPenalty = bcmul((string) $unreportedHazardCount, '25.0000', 4);
        $hazardScore = $this->clampScore(bcsub(bcadd('80.0000', $hazardBonus, 4), $hazardPenalty, 4));

        $scoresMap = [
            'HSE-PPE' => [
                'score' => $ppeScore,
                'detail' => "{$ppeCompliantCount} / {$inspCount} inspeksi individu patuh APD lengkap",
            ],
            'HSE-SOP' => [
                'score' => $sopScore,
                'detail' => "{$sopCompliantCount} / {$inspCount} inspeksi individu patuh Safety SOP",
            ],
            'HSE-VIO' => [
                'score' => $violationScore,
                'detail' => $verifiedViolations->isEmpty()
                    ? 'Nihil pelanggaran K3 terverifikasi pada periode berjalan'
                    : "{$verifiedViolations->count()} pelanggaran K3 terverifikasi (Total penalti -{$this->round2($totalViolationPenalty)})",
            ],
            'HSE-TRN' => [
                'score' => $trainingScore,
                'detail' => $assignedHseTrainings > 0
                    ? "{$completedHseTrainings} / {$assignedHseTrainings} pelatihan wajib K3/HSE selesai"
                    : 'Tidak ada jadwal pelatihan wajib HSE tertunda (100.00%)',
            ],
            'HSE-HZD' => [
                'score' => $hazardScore,
                'detail' => "{$hazardReportedTotal} laporan bahaya proaktif · {$unreportedHazardCount} kasus bahaya tidak dilaporkan",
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
                'individual_inspections_count' => $inspCount,
                'ppe_compliant_count' => $ppeCompliantCount,
                'sop_compliant_count' => $sopCompliantCount,
                'verified_violations_count' => $verifiedViolations->count(),
                'total_violation_penalty' => $this->round2($totalViolationPenalty),
                'hazard_reported_count' => $hazardReportedTotal,
                'hse_trainings_assigned' => $assignedHseTrainings,
                'hse_trainings_completed' => $completedHseTrainings,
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
        if (bccomp($value, '0.0000', 4) < 0) {
            return '0.0000';
        }
        if (bccomp($value, '100.0000', 4) > 0) {
            return '100.0000';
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
