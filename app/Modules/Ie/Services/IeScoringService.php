<?php

namespace App\Modules\Ie\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Ie\Enums\SkillType;
use App\Modules\Ie\Enums\VerificationStatus;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Models\SkillAssessment;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class IeScoringService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly ?KpiRuntimeConfigResolver $runtimeConfigResolver = null,
    ) {}

    /**
     * Automatically compute all 6 IE & Skill Matrix indicators using active KPI profile config & bcmath.
     * Evaluates point-in-time verified skill assessments up to $periodEnd so future upgrades
     * never retroactively mutate historical period scores, and uses net per-skill delta to prevent double-counting.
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
        $runtimeConfig = $resolver->resolveForModule($profile, AssessmentSource::IE, $end);

        if (! $runtimeConfig['is_valid']) {
            return [
                'is_complete' => false,
                'status' => 'INVALID KPI CONFIGURATION',
                'total_score' => null,
                'missing_reasons' => [$runtimeConfig['error'] ?? 'Konfigurasi indikator IE tidak valid.'],
                'indicators' => [],
                'metrics' => ['assessed_skills_count' => 0, 'efficiency_records_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => [],
            ];
        }

        $indicatorDefs = $runtimeConfig['indicators'];
        $executedFormulas = $resolver->toExecutedFormulaSnapshot($indicatorDefs);

        // Fetch all verified skill assessments effective up to periodEnd in chronological order
        $verifiedAssessments = SkillAssessment::query()
            ->with('skillCategory')
            ->where('employee_id', $employee->id)
            ->where('verification_status', VerificationStatus::VERIFIED->value)
            ->whereDate('assessment_date', '<=', $end->toDateString())
            ->orderBy('assessment_date')
            ->orderBy('id')
            ->get();

        $pendingVerifications = SkillAssessment::query()
            ->where('employee_id', $employee->id)
            ->where('verification_status', VerificationStatus::PENDING->value)
            ->whereDate('assessment_date', '<=', $end->toDateString())
            ->count();

        $efficiencyRecords = EfficiencyRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('period_date', '>=', $start->toDateString())
            ->whereDate('period_date', '<=', $end->toDateString())
            ->get();

        $missingReasons = [];
        if ($verifiedAssessments->isEmpty()) {
            $missingReasons[] = 'Belum ada asesmen Skill Matrix terverifikasi hingga akhir periode.';
        }
        if ($efficiencyRecords->isEmpty()) {
            $missingReasons[] = 'Catatan efisiensi SMV (efficiency_records) pada periode ini belum tersedia.';
        }

        if ($missingReasons !== []) {
            $emptyIndicators = [];
            foreach ($indicatorDefs as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight_pct'],
                    'score' => null,
                    'weighted_score' => null,
                    'detail' => $missingReasons[0],
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => $missingReasons,
                'indicators' => $emptyIndicators,
                'metrics' => [
                    'assessed_skills_count' => $verifiedAssessments->pluck('skill_category_id')->unique()->count(),
                    'pending_verifications_count' => $pendingVerifications,
                    'efficiency_records_count' => $efficiencyRecords->count(),
                ],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        // Latest verified skill state per skill_category_id before $start and at $end
        // Computing net delta (endLevel - startLevel) per skill prevents double-counting or oscillation manipulation.
        /** @var array<int, SkillAssessment> $skillsAtEnd */
        $skillsAtEnd = [];
        /** @var array<int, int> $levelBeforeStart */
        $levelBeforeStart = [];
        /** @var array<int, bool> $assessedInPeriod */
        $assessedInPeriod = [];

        foreach ($verifiedAssessments as $assessment) {
            $catId = (int) $assessment->skill_category_id;
            $skillsAtEnd[$catId] = $assessment;

            if ($assessment->assessment_date->lt($start)) {
                $levelBeforeStart[$catId] = $assessment->new_level->value;
            } elseif ($assessment->assessment_date->between($start, $end)) {
                if (! array_key_exists($catId, $levelBeforeStart)) {
                    $levelBeforeStart[$catId] = $assessment->previous_level->value;
                }
                $assessedInPeriod[$catId] = true;
            }
        }

        $periodLevelDelta = 0;
        $periodUpgradesCount = 0;
        $periodDowngradesCount = 0;
        foreach (array_keys($assessedInPeriod) as $catId) {
            $startLv = $levelBeforeStart[$catId] ?? 0;
            $endLv = $skillsAtEnd[$catId]->new_level->value;
            $delta = $endLv - $startLv;
            $periodLevelDelta += $delta;
            if ($delta > 0) {
                $periodUpgradesCount++;
            } elseif ($delta < 0) {
                $periodDowngradesCount++;
            }
        }

        $totalSkills = count($skillsAtEnd);
        $skillScoreSum = '0.0000';
        $independentOrAboveCount = 0;
        $machineScores = [];
        $operationScores = [];
        $fallbackTechnicalScores = [];

        foreach ($skillsAtEnd as $latest) {
            $sc = (string) $latest->new_score;
            $skillScoreSum = bcadd($skillScoreSum, $sc, 4);

            if ($latest->new_level->value >= 3) {
                $independentOrAboveCount++;
            }

            $type = $latest->skillCategory?->skill_type;
            if ($type === SkillType::MACHINE) {
                $machineScores[] = $sc;
            } elseif ($type === SkillType::OPERATION) {
                $operationScores[] = $sc;
            } else {
                $fallbackTechnicalScores[] = $sc;
            }
        }

        // 1. Skill Matrix: Average verified skill score across all assessed skills
        $skillMatrixScore = $this->clampScore(
            bcdiv($skillScoreSum, (string) $totalSkills, 4),
            $indicatorDefs['IE-SKL']['min_score'],
            $indicatorDefs['IE-SKL']['max_score']
        );

        // 2. Efficiency: Σ earned_minutes / Σ available_minutes * 100 (clamped)
        $effCapMax = $resolver->numericParam($indicatorDefs['IE-EFF']['parameters'], 'cap_max', $indicatorDefs['IE-EFF']['max_score'], '1', '200');
        $totalEarnedMin = '0.0000';
        $totalAvailableMin = '0.0000';
        foreach ($efficiencyRecords as $eff) {
            $totalEarnedMin = bcadd($totalEarnedMin, (string) $eff->earned_minutes, 4);
            $totalAvailableMin = bcadd($totalAvailableMin, (string) $eff->available_minutes, 4);
        }
        $rawEfficiencyPct = bccomp($totalAvailableMin, '0.0000', 4) > 0
            ? bcdiv(bcmul($totalEarnedMin, '100', 6), $totalAvailableMin, 4)
            : '0.0000';
        $efficiencyScore = $this->clampScore($rawEfficiencyPct, $indicatorDefs['IE-EFF']['min_score'], $effCapMax);

        // 3. Multi Skill: Independent-or-above (L3/L4) skills vs target count (default 3)
        $multiTarget = $resolver->numericParam($indicatorDefs['IE-MSK']['parameters'], 'target_count', '3', '1', '20');
        $multiSkillRaw = bcdiv(bcmul((string) $independentOrAboveCount, '100', 6), $multiTarget, 4);
        $multiSkillScore = $this->clampScore($multiSkillRaw, $indicatorDefs['IE-MSK']['min_score'], $indicatorDefs['IE-MSK']['max_score']);

        // 4. Machine Competency
        if ($machineScores !== []) {
            $machineScore = $this->averageScores($machineScores, $indicatorDefs['IE-MCH']['min_score'], $indicatorDefs['IE-MCH']['max_score']);
            $machineDetail = sprintf('Rata-rata %d kompetensi mesin terverifikasi (%s%%)', count($machineScores), $this->round2($machineScore));
        } elseif ($fallbackTechnicalScores !== []) {
            $machineScore = $this->averageScores($fallbackTechnicalScores, $indicatorDefs['IE-MCH']['min_score'], $indicatorDefs['IE-MCH']['max_score']);
            $machineDetail = sprintf('Rata-rata %d kompetensi teknis/alat non-mesin (%s%%)', count($fallbackTechnicalScores), $this->round2($machineScore));
        } else {
            $machineScore = $skillMatrixScore;
            $machineDetail = 'Menggunakan rata-rata Skill Matrix (belum ada skill bertipe Mesin khusus)';
        }

        // 5. Operation Competency
        if ($operationScores !== []) {
            $operationScore = $this->averageScores($operationScores, $indicatorDefs['IE-OPR']['min_score'], $indicatorDefs['IE-OPR']['max_score']);
            $operationDetail = sprintf('Rata-rata %d kompetensi operasi proses terverifikasi (%s%%)', count($operationScores), $this->round2($operationScore));
        } else {
            $operationScore = $skillMatrixScore;
            $operationDetail = 'Menggunakan rata-rata Skill Matrix (belum ada skill bertipe Operasi khusus)';
        }

        // 6. Skill Improvement (parameters driven by active KPI profile; defaults: base 75, +12.5, -25, ceiling 95)
        $impParams = $indicatorDefs['IE-IMP']['parameters'];
        $impBase = $resolver->numericParam($impParams, 'base_score', '75.0000', '0', '100');
        $impUpStep = $resolver->numericParam($impParams, 'upgrade_step', '12.5000', '0', '100');
        $impDownStep = $resolver->numericParam($impParams, 'downgrade_step', '25.0000', '0', '100');
        $impCeiling = $resolver->numericParam($impParams, 'ceiling_threshold', '95.0000', '0', '100');

        if ($periodLevelDelta > 0) {
            $improvementScore = $this->clampScore(
                bcadd($impBase, bcmul((string) $periodLevelDelta, $impUpStep, 4), 4),
                $indicatorDefs['IE-IMP']['min_score'],
                $indicatorDefs['IE-IMP']['max_score']
            );
            $improvementDetail = "Naik +{$periodLevelDelta} level terverifikasi pada periode ({$periodUpgradesCount} skill upgrade)";
        } elseif ($periodLevelDelta < 0) {
            $improvementScore = $this->clampScore(
                bcadd($impBase, bcmul((string) $periodLevelDelta, $impDownStep, 4), 4),
                $indicatorDefs['IE-IMP']['min_score'],
                $indicatorDefs['IE-IMP']['max_score']
            );
            $improvementDetail = "Penurunan {$periodLevelDelta} level terverifikasi pada periode ({$periodDowngradesCount} skill downgrade)";
        } elseif (bccomp($skillMatrixScore, $impCeiling, 4) >= 0) {
            $improvementScore = $indicatorDefs['IE-IMP']['max_score'];
            $improvementDetail = 'Mempertahankan level puncak Expert/Trainer (L4 ceiling protection)';
        } else {
            $improvementScore = $impBase;
            $improvementDetail = 'Kompetensi stabil (tanpa penurunan level pada periode berjalan)';
        }

        $scoresMap = [
            'IE-SKL' => [
                'score' => $skillMatrixScore,
                'detail' => "Rata-rata {$totalSkills} skill terverifikasi (skala baku L0=0..L4=100)",
            ],
            'IE-EFF' => [
                'score' => $efficiencyScore,
                'detail' => "Earned {$this->round2($totalEarnedMin)} mnt / Available {$this->round2($totalAvailableMin)} mnt = {$this->round2($rawEfficiencyPct)}%",
            ],
            'IE-MSK' => [
                'score' => $multiSkillScore,
                'detail' => "{$independentOrAboveCount} / ".(int) $multiTarget.' skill pada level Independent (L3) atau Expert (L4)',
            ],
            'IE-MCH' => [
                'score' => $machineScore,
                'detail' => $machineDetail,
            ],
            'IE-OPR' => [
                'score' => $operationScore,
                'detail' => $operationDetail,
            ],
            'IE-IMP' => [
                'score' => $improvementScore,
                'detail' => $improvementDetail,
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
                'assessed_skills_count' => $totalSkills,
                'independent_skills_count' => $independentOrAboveCount,
                'machine_skills_count' => count($machineScores),
                'operation_skills_count' => count($operationScores),
                'period_level_delta' => $periodLevelDelta,
                'earned_minutes' => $this->round2($totalEarnedMin),
                'available_minutes' => $this->round2($totalAvailableMin),
                'raw_efficiency_pct' => $this->round2($rawEfficiencyPct),
                'pending_verifications_count' => $pendingVerifications,
                'efficiency_records_count' => $efficiencyRecords->count(),
            ],
            'profile_code' => $profile?->code,
            'profile_version' => $profile?->version,
            'executed_formulas' => $executedFormulas,
        ];
    }

    /**
     * @param  list<string>  $scores
     */
    private function averageScores(array $scores, string $min = '0.0000', string $max = '100.0000'): string
    {
        $sum = '0.0000';
        foreach ($scores as $s) {
            $sum = bcadd($sum, $s, 4);
        }

        return $this->clampScore(bcdiv($sum, (string) count($scores), 4), $min, $max);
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
