<?php

namespace App\Modules\PermanentEmployment\Services;

use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\PermanentEmployment\Enums\ScoreCategory;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;

class EmployeeRankingService
{
    public function __construct(
        private readonly HistoricalPerformanceService $historicalService,
    ) {}

    /**
     * Rank employees fairly within configurable peer groups (Company, Department, Section, Position, Tenure Band, Period).
     * STRICT RULE: PENDING ASSESSMENT employees are NEVER ranked with 0; they are separated as unranked pending.
     *
     * @param  array{
     *   department_id?: int|string|null,
     *   section_id?: int|string|null,
     *   position_id?: int|string|null,
     *   tenure_band?: string|null,
     *   basis?: string|null,
     *   search?: string|null
     * }  $filters
     * @return array{
     *   basis: string,
     *   peer_count: int,
     *   pending_count: int,
     *   peer_average: ?string,
     *   top_score: ?string,
     *   ranked: list<array<string, mixed>>,
     *   unranked_pending: list<array<string, mixed>>
     * }
     */
    public function rankPeers(AssessmentPeriod $period, array $filters = []): array
    {
        $basis = ($filters['basis'] ?? 'cumulative') === 'period' ? 'period' : 'cumulative';
        $departmentId = ! empty($filters['department_id']) ? (int) $filters['department_id'] : null;
        $sectionId = ! empty($filters['section_id']) ? (int) $filters['section_id'] : null;
        $positionId = ! empty($filters['position_id']) ? (int) $filters['position_id'] : null;
        $tenureBand = ! empty($filters['tenure_band']) ? (string) $filters['tenure_band'] : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $results = AssessmentResult::query()
            ->with(['employee', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod', 'profile'])
            ->where('assessment_period_id', $period->id)
            ->when($departmentId, fn ($q) => $q->where('department_id_at_period', $departmentId))
            ->when($sectionId, fn ($q) => $q->where('section_id_at_period', $sectionId))
            ->when($positionId, fn ($q) => $q->where('position_id_at_period', $positionId))
            ->when($search !== '', function ($q) use ($search): void {
                $term = '%'.$search.'%';
                $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term));
            })
            ->get();

        $rankedPool = [];
        $pendingPool = [];

        foreach ($results as $res) {
            $emp = $res->employee;
            $tenureMonths = $emp->tenureMonths($period->end_date);

            if ($tenureBand !== null && ! $this->matchesTenureBand($tenureMonths, $tenureBand)) {
                continue;
            }

            $hist = $this->historicalService->getEmployeeHistoricalSummary($emp);
            $periodScore = $res->completeness_status === CompletenessStatus::COMPLETE && $res->final_score !== null
                ? number_format((float) $res->final_score, 2, '.', '')
                : null;
            $cumulativeScore = $hist['has_history'] && $hist['cumulative_score'] !== null
                ? $hist['cumulative_score']
                : $periodScore;

            $rankingScore = $basis === 'period' ? $periodScore : ($periodScore !== null ? $cumulativeScore : null);

            $entry = [
                'employee' => $emp,
                'result' => $res,
                'department_name' => $res->departmentAtPeriod?->name ?? '—',
                'section_name' => $res->sectionAtPeriod?->name,
                'position_name' => $res->positionAtPeriod?->name ?? '—',
                'profile_code' => $res->profile?->code ?? '—',
                'tenure_months' => $tenureMonths,
                'tenure_label' => $emp->tenureDescription($period->end_date),
                'period_score' => $periodScore,
                'cumulative_score' => $cumulativeScore,
                'ranking_score' => $rankingScore,
                'years_count' => $hist['years_count'],
                'trend_direction' => $hist['trend_direction'],
                'score_category' => ScoreCategory::fromScore($rankingScore),
            ];

            if ($rankingScore !== null) {
                $rankedPool[] = $entry;
            } else {
                $pendingPool[] = $entry;
            }
        }

        // Sort ranked peers descending by ranking_score (bcmath), tie-break by period_score then employee_code
        usort($rankedPool, static function (array $a, array $b): int {
            $cmp = bccomp($b['ranking_score'], $a['ranking_score'], 2);
            if ($cmp !== 0) {
                return $cmp;
            }

            if ($a['period_score'] !== null && $b['period_score'] !== null) {
                $pCmp = bccomp($b['period_score'], $a['period_score'], 2);
                if ($pCmp !== 0) {
                    return $pCmp;
                }
            }

            return strcmp($a['employee']->employee_code, $b['employee']->employee_code);
        });

        $peerCount = count($rankedPool);
        $peerSum = '0.0000';
        foreach ($rankedPool as $item) {
            $peerSum = bcadd($peerSum, $item['ranking_score'], 4);
        }
        $peerAverage = $peerCount > 0 ? bcadd(bcdiv($peerSum, (string) $peerCount, 4), '0.005', 2) : null;
        $topScore = $peerCount > 0 ? $rankedPool[0]['ranking_score'] : null;

        // Assign standard competition ranks (1, 2, 2, 4...) + gap to peer average + percentile
        $currentRank = 0;
        $prevScore = null;
        foreach ($rankedPool as $idx => &$item) {
            if ($prevScore === null || bccomp($item['ranking_score'], $prevScore, 2) !== 0) {
                $currentRank = $idx + 1;
                $prevScore = $item['ranking_score'];
            }

            $item['rank'] = $currentRank;
            $item['gap_to_average'] = $peerAverage !== null
                ? bcsub($item['ranking_score'], $peerAverage, 2)
                : null;
            $item['percentile'] = $peerCount > 0
                ? bcadd(bcdiv(bcmul((string) ($peerCount - $currentRank + 1), '100', 6), (string) $peerCount, 6), '0.005', 2)
                : null;
        }
        unset($item);

        return [
            'basis' => $basis,
            'peer_count' => $peerCount,
            'pending_count' => count($pendingPool),
            'peer_average' => $peerAverage,
            'top_score' => $topScore,
            'ranked' => $rankedPool,
            'unranked_pending' => $pendingPool,
        ];
    }

    private function matchesTenureBand(int $months, string $band): bool
    {
        return match ($band) {
            'lt_1y' => $months < 12,
            '1_2y' => $months >= 12 && $months < 24,
            '2_3y' => $months >= 24 && $months < 36,
            'gte_3y' => $months >= 36,
            default => true,
        };
    }
}
