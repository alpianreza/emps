<?php

namespace App\Modules\FiveS\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Enums\FindingStatus;
use App\Modules\FiveS\Enums\FiveSPillar;
use App\Modules\FiveS\Models\AuditFinding;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Kpi\Services\KpiRuntimeConfigResolver;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class FiveSScoringService
{
    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly ?KpiRuntimeConfigResolver $runtimeConfigResolver = null,
    ) {}

    /**
     * Evidence-Based 5R Assessment Scoring (5 pillars × 20% = 100%):
     * - 5R-RINGKAS (Seiri), 5R-RAPI (Seiton), 5R-RESIK (Seiso), 5R-RAWAT (Seiketsu), 5R-RAJIN (Shitsuke)
     *
     * STRICT RULES:
     * - Area-only 5R audits (attribution_scope = 'area_only') NEVER affect individual employees.
     * - Audits with incomplete/invalid 20-item checklist_json are NEVER scored as valid audits.
     * - Audit findings (open/in_progress/overdue) are stored strictly as follow-up tracking (0% score penalty).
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
        $runtimeConfig = $resolver->resolveForModule($profile, AssessmentSource::FIVE_S, $end);

        if (! $runtimeConfig['is_valid']) {
            return [
                'is_complete' => false,
                'status' => 'INVALID KPI CONFIGURATION',
                'total_score' => null,
                'missing_reasons' => [$runtimeConfig['error'] ?? 'Konfigurasi indikator 5R tidak valid.'],
                'indicators' => [],
                'metrics' => ['individual_audits_count' => 0],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => [],
            ];
        }

        $indicatorDefs = $runtimeConfig['indicators'];
        $executedFormulas = $resolver->toExecutedFormulaSnapshot($indicatorDefs);

        // STRICTLY individual-attributed 5R audits only!
        $allAudits = FiveSAudit::query()
            ->where('employee_id', $employee->id)
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereDate('audit_date', '>=', $start->toDateString())
            ->whereDate('audit_date', '<=', $end->toDateString())
            ->get();

        // Filter strictly to audits with complete 5-pillar × 4-item (20 boolean) checklists
        $incompleteAuditCount = 0;
        $validAudits = $allAudits->filter(static function (FiveSAudit $audit) use (&$incompleteAuditCount): bool {
            $errors = FiveSPillar::validateChecklistCompleteness($audit->checklist_json);
            if ($errors !== []) {
                $incompleteAuditCount++;

                return false;
            }

            return true;
        })->values();

        if ($validAudits->isEmpty()) {
            $emptyIndicators = [];
            $reason = $incompleteAuditCount > 0
                ? "Terdapat {$incompleteAuditCount} audit 5R individu dengan checklist tidak lengkap (<20 item boolean valid); tidak dapat dinilai sebagai audit lengkap."
                : 'Catatan audit 5R individu (five_s_audits) pada periode ini belum tersedia.';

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
                    'individual_audits_count' => 0,
                    'incomplete_audits_excluded' => $incompleteAuditCount,
                ],
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'executed_formulas' => $executedFormulas,
            ];
        }

        $auditCount = $validAudits->count();
        $auditIds = $validAudits->pluck('id')->all();

        // Audit findings are tracked strictly for operational follow-up — ZERO penalty on individual score!
        $findings = AuditFinding::query()
            ->whereIn('five_s_audit_id', $auditIds)
            ->where('employee_id', $employee->id)
            ->get();

        $openFindingsCount = $findings->whereIn('status', [FindingStatus::OPEN, FindingStatus::IN_PROGRESS])->count();
        $closedFindingsCount = $findings->where('status', FindingStatus::CLOSED)->count();

        $indicatorResults = [];
        $weightedSum = '0.0000';

        foreach ($indicatorDefs as $code => $meta) {
            $sum = '0.0000';
            $col = (string) $meta['column'];
            foreach ($validAudits as $audit) {
                $sum = bcadd($sum, (string) $audit->{$col}, 4);
            }

            $avg = $this->clampScore(bcdiv($sum, (string) $auditCount, 4), $meta['min_score'], $meta['max_score']);
            $wPct = $meta['weight_pct'];
            $contribution = bcdiv(bcmul($avg, $wPct, 4), '100', 4);
            $weightedSum = bcadd($weightedSum, $contribution, 4);

            $indicatorResults[$code] = [
                'code' => $code,
                'name' => $meta['name'],
                'weight_pct' => $wPct,
                'score' => $this->round2($avg),
                'weighted_score' => $this->round2($contribution),
                'detail' => "Rata-rata checklist {$meta['name']} dari {$auditCount} audit 5R individu tervalidasi",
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
                'incomplete_audits_excluded' => $incompleteAuditCount,
                'open_findings_count' => $openFindingsCount,
                'closed_findings_count' => $closedFindingsCount,
                'findings_penalty_excluded_from_score' => true,
            ],
            'profile_code' => $profile?->code,
            'profile_version' => $profile?->version,
            'executed_formulas' => $executedFormulas,
        ];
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
