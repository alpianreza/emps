<?php

namespace App\Modules\Ie\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\Ie\Enums\SkillType;
use App\Modules\Ie\Enums\VerificationStatus;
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
     * Evidence-Based Simplified IE Scoring (3 periodic verified competency indicators = 100%):
     * - IE-SKL (40%): Standar Kompetensi (avg verified L0–L4 across all assessed skills)
     * - IE-MCH (30%): Penguasaan Mesin (avg verified machine competency)
     * - IE-OPR (30%): Penguasaan Operasi / Pekerjaan (avg verified operation competency)
     *
     * REMOVED FROM SCORING: Complex baseline skill improvement delta (IE-IMP), multi-skill target count
     * (IE-MSK), and duplicate SMV efficiency dependency (IE-EFF, already scored in Production).
     * Only VERIFIED periodic skill assessments (<= period_end) enter scoring; PENDING/REJECTED excluded.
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
                'metrics' => ['assessed_skills_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => [],
            ];
        }

        $indicatorDefs = $runtimeConfig['indicators'];
        $executedFormulas = $resolver->toExecutedFormulaSnapshot($indicatorDefs);

        // Verified skill assessments strictly on or before $end (point-in-time historical protection)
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

        if ($verifiedAssessments->isEmpty()) {
            $reason = 'Belum ada asesmen kompetensi Skill Matrix terverifikasi hingga akhir periode.';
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
                    'assessed_skills_count' => 0,
                    'pending_verifications_count' => $pendingVerifications,
                ],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        // Latest verified skill state per skill_category_id as of $end
        /** @var array<int, SkillAssessment> $skillsAtEnd */
        $skillsAtEnd = [];
        foreach ($verifiedAssessments as $assessment) {
            $skillsAtEnd[(int) $assessment->skill_category_id] = $assessment;
        }

        $totalSkills = count($skillsAtEnd);
        $skillScoreSum = '0.0000';
        $machineScores = [];
        $operationScores = [];
        $fallbackTechnicalScores = [];

        foreach ($skillsAtEnd as $latest) {
            $sc = (string) $latest->new_score;
            $skillScoreSum = bcadd($skillScoreSum, $sc, 4);

            $type = $latest->skillCategory?->skill_type;
            if ($type === SkillType::MACHINE) {
                $machineScores[] = $sc;
            } elseif ($type === SkillType::OPERATION) {
                $operationScores[] = $sc;
            } else {
                $fallbackTechnicalScores[] = $sc;
            }
        }

        // 1. Standar Kompetensi (40%): Average verified skill score across all assessed skills (L0=0..L4=100)
        $skillMatrixScore = $this->clampScore(
            bcdiv($skillScoreSum, (string) $totalSkills, 4),
            $indicatorDefs['IE-SKL']['min_score'],
            $indicatorDefs['IE-SKL']['max_score']
        );

        // 2. Penguasaan Mesin (30%)
        if ($machineScores !== []) {
            $machineScore = $this->averageScores($machineScores, $indicatorDefs['IE-MCH']['min_score'], $indicatorDefs['IE-MCH']['max_score']);
            $machineDetail = sprintf('Rata-rata %d kompetensi mesin terverifikasi (%s%%)', count($machineScores), $this->round2($machineScore));
        } elseif ($fallbackTechnicalScores !== []) {
            $machineScore = $this->averageScores($fallbackTechnicalScores, $indicatorDefs['IE-MCH']['min_score'], $indicatorDefs['IE-MCH']['max_score']);
            $machineDetail = sprintf('Rata-rata %d kompetensi teknis/alat terverifikasi (%s%%)', count($fallbackTechnicalScores), $this->round2($machineScore));
        } else {
            $machineScore = $skillMatrixScore;
            $machineDetail = 'Menggunakan rata-rata Standar Kompetensi (belum ada kategori mesin khusus)';
        }

        // 3. Penguasaan Operasi / Pekerjaan (30%)
        if ($operationScores !== []) {
            $operationScore = $this->averageScores($operationScores, $indicatorDefs['IE-OPR']['min_score'], $indicatorDefs['IE-OPR']['max_score']);
            $operationDetail = sprintf('Rata-rata %d kompetensi operasi pekerjaan terverifikasi (%s%%)', count($operationScores), $this->round2($operationScore));
        } else {
            $operationScore = $skillMatrixScore;
            $operationDetail = 'Menggunakan rata-rata Standar Kompetensi (belum ada kategori operasi khusus)';
        }

        $scoresMap = [
            'IE-SKL' => [
                'score' => $skillMatrixScore,
                'detail' => "Rata-rata {$totalSkills} kompetensi terverifikasi berkala (skala baku L0=0..L4=100)",
            ],
            'IE-MCH' => [
                'score' => $machineScore,
                'detail' => $machineDetail,
            ],
            'IE-OPR' => [
                'score' => $operationScore,
                'detail' => $operationDetail,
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
                'machine_skills_count' => count($machineScores),
                'operation_skills_count' => count($operationScores),
                'pending_verifications_count' => $pendingVerifications,
                'improvement_delta_excluded_from_score' => true,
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
