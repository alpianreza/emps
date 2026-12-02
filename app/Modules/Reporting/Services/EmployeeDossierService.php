<?php

namespace App\Modules\Reporting\Services;

use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hrd\Services\HrdScoringService;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Ie\Models\EmployeeSkill;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\PermanentEmployment\Models\PermanentRecommendation;
use App\Modules\PermanentEmployment\Services\EmployeeRankingService;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;

class EmployeeDossierService
{
    public function __construct(
        private readonly HrdScoringService $hrdScoringService,
        private readonly ProductionScoringService $productionScoringService,
        private readonly QcScoringService $qcScoringService,
        private readonly IeScoringService $ieScoringService,
        private readonly HseScoringService $hseScoringService,
        private readonly FiveSScoringService $fiveSScoringService,
        private readonly HistoricalPerformanceService $historicalPerformanceService,
        private readonly EmployeeRankingService $employeeRankingService,
    ) {}

    /**
     * Build the complete 14-section Employee Performance Dossier payload.
     * Single source of truth consumed by both EmployeeProfile Livewire UI and Official Dossier PDF Export.
     *
     * @return array<string, mixed>
     */
    public function build(Employee $employee, ?AssessmentPeriod $period = null): array
    {
        $employee->load([
            'department',
            'section',
            'position',
            'workLocation',
            'supervisor.position',
            'subordinates.position',
            'contracts.createdByUser',
            'movements.fromDepartment',
            'movements.toDepartment',
            'movements.fromSection',
            'movements.toSection',
            'movements.fromPosition',
            'movements.toPosition',
            'movements.toWorkLocation',
            'movements.approvedByUser',
            'documents.uploadedByUser',
        ]);

        $selectedPeriod = $period
            ?? AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();

        $periodStart = $selectedPeriod?->start_date?->toDateString() ?? '2026-11-01';
        $periodEnd = $selectedPeriod?->end_date?->toDateString() ?? '2026-11-30';

        // Section 6 & 7: Automated Final Score, Snapshot SHA-256 & 6-Source Breakdown
        $assessmentResult = $selectedPeriod
            ? AssessmentResult::query()
                ->with(['period', 'profile', 'latestSnapshot', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod'])
                ->where('employee_id', $employee->id)
                ->where('assessment_period_id', $selectedPeriod->id)
                ->first()
            : AssessmentResult::query()
                ->with(['period', 'profile', 'latestSnapshot', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod'])
                ->where('employee_id', $employee->id)
                ->orderByDesc('calculated_at')
                ->first();

        $latestSnapshot = $assessmentResult?->latestSnapshot;
        $snapshotIntegrityOk = $latestSnapshot ? $latestSnapshot->verifyIntegrity() : null;

        $sourceEvaluations = [
            'hrd' => $this->hrdScoringService->evaluate($employee, $periodStart, $periodEnd),
            'production' => $this->productionScoringService->evaluate($employee, $periodStart, $periodEnd),
            'qc' => $this->qcScoringService->evaluate($employee, $periodStart, $periodEnd),
            'ie' => $this->ieScoringService->evaluate($employee, $periodStart, $periodEnd),
            'hse' => $this->hseScoringService->evaluate($employee, $periodStart, $periodEnd),
            'five_s' => $this->fiveSScoringService->evaluate($employee, $periodStart, $periodEnd),
        ];

        $appliedWeights = $assessmentResult?->applied_weights_json ?? [];
        $sourceBreakdownRows = $this->buildSourceBreakdownRows($sourceEvaluations, $appliedWeights, $assessmentResult);

        // Section 8: IE Skill Matrix (L0-L4)
        $skills = EmployeeSkill::query()
            ->with(['skillCategory', 'lastAssessment', 'verifiedByUser'])
            ->where('employee_id', $employee->id)
            ->orderByDesc('current_level')
            ->orderBy('skill_category_id')
            ->get();

        // Section 9: HRD Disciplinary & Training Records
        $disciplinaryRecords = DisciplinaryRecord::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('issued_date')
            ->limit(10)
            ->get();

        $trainingRecords = TrainingRecord::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('scheduled_date')
            ->limit(12)
            ->get();

        // Section 10: QC Defect Attribution Summary
        $qcInspections = QcInspection::query()
            ->where('employee_id', $employee->id)
            ->whereDate('inspection_date', '>=', $periodStart)
            ->whereDate('inspection_date', '<=', $periodEnd)
            ->get();

        $qcDefects = DefectRecord::query()
            ->with(['category', 'rootCause', 'inspection'])
            ->where('employee_id', $employee->id)
            ->whereHas('inspection', fn ($q) => $q->whereDate('inspection_date', '>=', $periodStart)->whereDate('inspection_date', '<=', $periodEnd))
            ->orderByDesc('id')
            ->get();

        $totalInspectedQty = (int) $qcInspections->sum('inspection_qty');
        $totalPassedFpyQty = (int) $qcInspections->sum('passed_first_pass_qty');
        $operatorDefectQty = (int) $qcDefects->where('affects_operator_score', true)->sum('defect_qty');
        $externalDefectQty = (int) $qcDefects->where('affects_operator_score', false)->sum('defect_qty');

        $fpyRate = $totalInspectedQty > 0
            ? bcadd(bcdiv(bcmul((string) $totalPassedFpyQty, '100', 6), (string) $totalInspectedQty, 6), '0.005', 2)
            : null;
        $operatorDefectRate = $totalInspectedQty > 0
            ? bcadd(bcdiv(bcmul((string) $operatorDefectQty, '100', 6), (string) $totalInspectedQty, 6), '0.005', 2)
            : null;

        $qcSummary = [
            'inspections_count' => $qcInspections->count(),
            'total_inspected_qty' => $totalInspectedQty,
            'fpy_rate' => $fpyRate,
            'operator_defect_qty' => $operatorDefectQty,
            'operator_defect_rate' => $operatorDefectRate,
            'external_defect_qty' => $externalDefectQty,
            'recent_defects' => $qcDefects->take(8),
        ];

        // Section 11: HSE & 5S Individual Compliance Summary
        $hseInspections = SafetyInspection::query()
            ->where('employee_id', $employee->id)
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereDate('inspection_date', '>=', $periodStart)
            ->whereDate('inspection_date', '<=', $periodEnd)
            ->orderByDesc('inspection_date')
            ->get();

        $safetyViolations = SafetyViolation::query()
            ->where('employee_id', $employee->id)
            ->orderByDesc('violation_date')
            ->limit(10)
            ->get();

        $fiveSAudits = FiveSAudit::query()
            ->where('employee_id', $employee->id)
            ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
            ->whereDate('audit_date', '>=', $periodStart)
            ->whereDate('audit_date', '<=', $periodEnd)
            ->orderByDesc('audit_date')
            ->get();

        $fiveSPillars = null;
        if ($fiveSAudits->isNotEmpty()) {
            $cnt = (string) $fiveSAudits->count();
            $avgPillar = static function (string $col) use ($fiveSAudits, $cnt): string {
                $sum = '0.0000';
                foreach ($fiveSAudits as $a) {
                    $sum = bcadd($sum, number_format((float) $a->{$col}, 4, '.', ''), 4);
                }

                return bcadd(bcdiv($sum, $cnt, 4), '0.005', 2);
            };
            $fiveSPillars = [
                'Ringkas (Seiri)' => $avgPillar('seiri_score'),
                'Rapi (Seiton)' => $avgPillar('seiton_score'),
                'Resik (Seiso)' => $avgPillar('seiso_score'),
                'Rawat (Seiketsu)' => $avgPillar('seiketsu_score'),
                'Rajin (Shitsuke)' => $avgPillar('shitsuke_score'),
                'Total 5R' => $avgPillar('total_score'),
            ];
        }

        $hseFiveSSummary = [
            'hse_inspections_count' => $hseInspections->count(),
            'ppe_compliant_count' => $hseInspections->where('ppe_compliant', true)->count(),
            'sop_compliant_count' => $hseInspections->where('safety_sop_compliant', true)->count(),
            'hazard_reports_count' => (int) $hseInspections->sum('hazard_reported_count'),
            'violations' => $safetyViolations,
            'five_s_audits_count' => $fiveSAudits->count(),
            'five_s_pillars' => $fiveSPillars,
        ];

        // Section 12: Multi-Year Historical Performance + Chart.js Data
        $historicalSummary = $this->historicalPerformanceService->getEmployeeHistoricalSummary($employee);
        $historicalChartLabels = [];
        $historicalChartScores = [];
        if ($historicalSummary['has_history']) {
            foreach ($historicalSummary['timeline'] as $row) {
                $historicalChartLabels[] = (string) $row['assessment_year'];
                $historicalChartScores[] = (float) $row['average_score'];
            }
        }

        // Section 13: Permanent Employment (PKWTT) Recommendation & 6-Rule Eligibility Gate
        $recommendation = PermanentRecommendation::query()
            ->with(['period', 'decidedByUser'])
            ->where('employee_id', $employee->id)
            ->when($selectedPeriod, fn ($q) => $q->where('assessment_period_id', $selectedPeriod->id))
            ->first()
            ?? PermanentRecommendation::query()
                ->with(['period', 'decidedByUser'])
                ->where('employee_id', $employee->id)
                ->orderByDesc('generated_at')
                ->first();

        // Section 14: Peer-Group Ranking Snapshot (Company & Department)
        $peerRankingSnapshot = null;
        if ($selectedPeriod) {
            $companyRanking = $this->employeeRankingService->rankPeers($selectedPeriod, ['basis' => 'cumulative']);
            $deptRanking = $this->employeeRankingService->rankPeers($selectedPeriod, [
                'department_id' => $assessmentResult?->department_id_at_period ?? $employee->department_id,
                'basis' => 'cumulative',
            ]);

            $companyEntry = collect($companyRanking['ranked'])->first(fn (array $r): bool => $r['employee']->id === $employee->id);
            $deptEntry = collect($deptRanking['ranked'])->first(fn (array $r): bool => $r['employee']->id === $employee->id);

            $peerRankingSnapshot = [
                'period_code' => $selectedPeriod->code,
                'company_rank' => $companyEntry['rank'] ?? null,
                'company_total' => $companyRanking['peer_count'],
                'company_average' => $companyRanking['peer_average'],
                'company_percentile' => $companyEntry['percentile'] ?? null,
                'department_rank' => $deptEntry['rank'] ?? null,
                'department_total' => $deptRanking['peer_count'],
                'department_average' => $deptRanking['peer_average'],
                'department_gap' => $deptEntry['gap_to_average'] ?? null,
            ];
        }

        return [
            'employee' => $employee,
            'period' => $selectedPeriod,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'assessment_result' => $assessmentResult,
            'is_complete' => $assessmentResult && $assessmentResult->completeness_status === CompletenessStatus::COMPLETE,
            'latest_snapshot' => $latestSnapshot,
            'snapshot_integrity_ok' => $snapshotIntegrityOk,
            'source_evaluations' => $sourceEvaluations,
            'source_breakdown_rows' => $sourceBreakdownRows,
            'skills' => $skills,
            'disciplinary_records' => $disciplinaryRecords,
            'training_records' => $trainingRecords,
            'qc_summary' => $qcSummary,
            'hse_five_s_summary' => $hseFiveSSummary,
            'historical_summary' => $historicalSummary,
            'historical_chart_labels' => $historicalChartLabels,
            'historical_chart_scores' => $historicalChartScores,
            'recommendation' => $recommendation,
            'peer_ranking_snapshot' => $peerRankingSnapshot,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $sourceEvaluations
     * @param  array<string, mixed>  $appliedWeights
     * @return list<array<string, mixed>>
     */
    private function buildSourceBreakdownRows(
        array $sourceEvaluations,
        array $appliedWeights,
        ?AssessmentResult $assessmentResult,
    ): array {
        $meta = [
            'hrd' => ['label' => 'HRD (Absensi, Ketepatan Waktu, SP, Pelatihan)', 'col' => 'hrd_score'],
            'production' => ['label' => 'Production / SPV (Target SMV, Produktivitas Aktual, Rework)', 'col' => 'production_score'],
            'qc' => ['label' => 'QC Inspection (Defect Aktual, First Pass Yield, Rework Aktual)', 'col' => 'qc_score'],
            'ie' => ['label' => 'IE & Skill Matrix (Kompetensi L0–L4, Mesin, Operasi)', 'col' => 'ie_score'],
            'hse' => ['label' => 'K3 / HSE (APD, SOP, Checklist 6-Item, Pelanggaran Terverifikasi)', 'col' => 'hse_score'],
            'five_s' => ['label' => 'Audit 5R (Checklist 5 Pilar Ringkas–Rajin)', 'col' => 'five_s_score'],
        ];

        $weightLookup = [];
        foreach ($appliedWeights as $key => $val) {
            if (is_array($val) && isset($val['source'])) {
                $weightLookup[(string) $val['source']] = (string) ($val['weight_pct'] ?? $val['weight'] ?? '0');
            } elseif (is_string($key)) {
                $weightLookup[$key] = is_array($val) ? (string) ($val['weight_pct'] ?? $val['weight'] ?? '0') : (string) $val;
            }
        }

        $rows = [];
        foreach ($meta as $key => $info) {
            $eval = $sourceEvaluations[$key] ?? null;
            $weightInfo = isset($appliedWeights[$key]) && is_array($appliedWeights[$key]) ? $appliedWeights[$key] : null;
            $storedScore = $assessmentResult?->{$info['col']};
            $scoreStr = $storedScore !== null
                ? number_format((float) $storedScore, 2, '.', '')
                : ($eval && ($eval['total_score'] ?? null) !== null ? number_format((float) $eval['total_score'], 2, '.', '') : null);
            $weightPct = $weightInfo !== null
                ? (string) ($weightInfo['weight_pct'] ?? '0')
                : ($weightLookup[$key] ?? null);
            $isRequired = $weightInfo !== null
                ? (bool) ($weightInfo['is_required'] ?? (bccomp($weightPct ?? '0', '0', 2) > 0))
                : ($weightPct === null || bccomp($weightPct, '0', 2) > 0);
            $contribution = ($weightInfo !== null && isset($weightInfo['weighted_contribution']) && $weightInfo['weighted_contribution'] !== null)
                ? number_format((float) $weightInfo['weighted_contribution'], 2, '.', '')
                : (($scoreStr !== null && $weightPct !== null && bccomp($weightPct, '0', 2) > 0)
                    ? bcadd(bcdiv(bcmul($scoreStr, $weightPct, 6), '100', 6), '0.005', 2)
                    : null);

            $rows[] = [
                'key' => $key,
                'label' => $weightInfo['label'] ?? $info['label'],
                'is_complete' => $weightInfo !== null && array_key_exists('is_complete', $weightInfo)
                    ? (bool) $weightInfo['is_complete']
                    : (bool) ($eval['is_complete'] ?? ($storedScore !== null)),
                'is_required' => $isRequired,
                'weight_pct' => $weightPct !== null ? number_format((float) $weightPct, 2, '.', '') : null,
                'weight_version' => $weightInfo['version'] ?? null,
                'score' => $scoreStr,
                'weighted_contribution' => $contribution,
                'missing_reason' => $eval['missing_reason'] ?? null,
            ];
        }

        return $rows;
    }
}
