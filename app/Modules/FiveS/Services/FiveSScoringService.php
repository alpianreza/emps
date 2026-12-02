<?php

namespace App\Modules\FiveS\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Enums\FindingStatus;
use App\Modules\FiveS\Models\AuditFinding;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Kpi\Services\KpiConfigurationService;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class FiveSScoringService
{
    private const DEFAULT_WEIGHTS = [
        '5S-SEIRI' => ['name' => 'Seiri (Ringkas)', 'column' => 'seiri_score', 'weight' => '20.00'],
        '5S-SEITON' => ['name' => 'Seiton (Rapi)', 'column' => 'seiton_score', 'weight' => '20.00'],
        '5S-SEISO' => ['name' => 'Seiso (Resik)', 'column' => 'seiso_score', 'weight' => '20.00'],
        '5S-SEIKETSU' => ['name' => 'Seiketsu (Rawat)', 'column' => 'seiketsu_score', 'weight' => '20.00'],
        '5S-SHITSUKE' => ['name' => 'Shitsuke (Rajin)', 'column' => 'shitsuke_score', 'weight' => '20.00'],
    ];

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
    ) {}

    /**
     * Automatically compute all 5 pillars of 5S Assessment using bcmath.
     * STRICT SECTION 12 RULE: Area-only 5S audits (attribution_scope = 'area_only')
     * NEVER penalize or apply automatically to individual employees!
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

        // STRICTLY individual-attributed 5S audits only!
        $audits = FiveSAudit::query()
            ->where('employee_id', $employee->id)
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereDate('audit_date', '>=', $start->toDateString())
            ->whereDate('audit_date', '<=', $end->toDateString())
            ->get();

        if ($audits->isEmpty()) {
            $emptyIndicators = [];
            foreach (self::DEFAULT_WEIGHTS as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight'],
                    'score' => null,
                    'weighted_score' => null,
                    'detail' => 'Belum ada audit 5S beratribusi individu pada periode ini.',
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => ['Catatan audit 5S individu (five_s_audits) pada periode ini belum tersedia.'],
                'indicators' => $emptyIndicators,
                'metrics' => ['individual_audits_count' => 0],
                'profile_code' => $profile?->code,
            ];
        }

        $auditCount = $audits->count();
        $auditIds = $audits->pluck('id')->all();

        $findings = AuditFinding::query()
            ->whereIn('five_s_audit_id', $auditIds)
            ->where('employee_id', $employee->id)
            ->get();

        $openFindingsCount = $findings->whereIn('status', [FindingStatus::OPEN, FindingStatus::IN_PROGRESS])->count();
        $closedFindingsCount = $findings->where('status', FindingStatus::CLOSED)->count();

        $indicatorResults = [];
        $weightedSum = '0.0000';

        foreach (self::DEFAULT_WEIGHTS as $code => $meta) {
            $sum = '0.0000';
            $col = $meta['column'];
            foreach ($audits as $audit) {
                $sum = bcadd($sum, (string) $audit->{$col}, 4);
            }

            $avg = $this->clampScore(bcdiv($sum, (string) $auditCount, 4));
            $wPct = $meta['weight'];
            $contribution = bcdiv(bcmul($avg, $wPct, 4), '100', 4);
            $weightedSum = bcadd($weightedSum, $contribution, 4);

            $indicatorResults[$code] = [
                'code' => $code,
                'name' => $meta['name'],
                'weight_pct' => $wPct,
                'score' => $this->round2($avg),
                'weighted_score' => $this->round2($contribution),
                'detail' => "Rata-rata checklist {$meta['name']} dari {$auditCount} audit 5S individu",
            ];
        }

        return [
            'is_complete' => true,
            'status' => 'COMPLETE',
            'total_score' => $this->round2($this->clampScore($weightedSum)),
            'missing_reasons' => [],
            'indicators' => $indicatorResults,
            'metrics' => [
                'individual_audits_count' => $auditCount,
                'open_findings_count' => $openFindingsCount,
                'closed_findings_count' => $closedFindingsCount,
            ],
            'profile_code' => $profile?->code,
        ];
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
