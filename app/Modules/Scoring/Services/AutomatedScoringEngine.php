<?php

namespace App\Modules\Scoring\Services;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\FiveS\Services\FiveSScoringService;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Services\HrdScoringService;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Hse\Services\HseScoringService;
use App\Modules\Ie\Models\EfficiencyRecord;
use App\Modules\Ie\Services\IeScoringService;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Models\AssessmentProfile;
use App\Modules\Kpi\Services\KpiConfigurationService;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Production\Services\ProductionScoringService;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Qc\Services\QcScoringService;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AutomatedScoringEngine
{
    private static bool $engineExecuting = false;

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
        private readonly HrdScoringService $hrdScoringService,
        private readonly ProductionScoringService $productionScoringService,
        private readonly QcScoringService $qcScoringService,
        private readonly IeScoringService $ieScoringService,
        private readonly HseScoringService $hseScoringService,
        private readonly FiveSScoringService $fiveSScoringService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public static function isEngineExecuting(): bool
    {
        return self::$engineExecuting;
    }

    /**
     * Create a new Assessment Period.
     *
     * @param  array<string, mixed>  $data
     */
    public function createPeriod(array $data, ?int $actorId = null): AssessmentPeriod
    {
        $actorId ??= Auth::id();

        $start = Carbon::parse($data['start_date'])->startOfDay();
        $end = Carbon::parse($data['end_date'])->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => 'Tanggal selesai periode tidak boleh lebih awal dari tanggal mulai.',
            ]);
        }

        $type = ($data['period_type'] ?? null) instanceof PeriodType
            ? $data['period_type']
            : PeriodType::from((string) ($data['period_type'] ?? PeriodType::MONTHLY->value));

        return DB::transaction(function () use ($data, $type, $start, $end, $actorId): AssessmentPeriod {
            $period = AssessmentPeriod::query()->create([
                'code' => strtoupper(trim((string) $data['code'])),
                'name' => trim((string) $data['name']),
                'period_type' => $type,
                'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(),
                'status' => PeriodStatus::OPEN,
                'created_by' => $actorId,
            ]);

            $this->auditLogService->record(
                action: 'scoring_period_created',
                auditable: $period,
                newValues: $period->only(['code', 'name', 'period_type', 'start_date', 'end_date', 'status']),
                reason: 'Pembuatan periode penilaian kinerja EPMS',
                userId: $actorId,
            );

            return $period;
        });
    }

    /**
     * Run (or recalculate) automated scoring for all eligible employees in a period.
     *
     * @return array{run_id: string, total_processed: int, complete_count: int, pending_count: int}
     */
    public function calculatePeriod(
        AssessmentPeriod $period,
        ?int $actorId = null,
        string $reason = 'Eksekusi kalkulasi otomatis Mesin Skor EPMS',
    ): array {
        $actorId ??= Auth::id();

        if (! $period->status->allowsCalculation()) {
            throw ValidationException::withMessages([
                'period' => "Periode {$period->code} berstatus {$period->status->label()} dan tidak dapat dikalkulasi ulang sebelum dibuka kembali secara resmi.",
            ]);
        }

        $runId = 'RUN-'.now()->format('YmdHis').'-'.strtoupper(Str::random(6));
        $isRecalc = $period->results()->exists();

        $employees = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->whereDate('join_date', '<=', $period->end_date->toDateString())
            ->orderBy('employee_code')
            ->get();

        $completeCount = 0;
        $pendingCount = 0;

        foreach ($employees as $employee) {
            $result = $this->calculateEmployeeForPeriod($employee, $period, $runId, $actorId, false);
            if ($result->completeness_status === CompletenessStatus::COMPLETE) {
                $completeCount++;
            } else {
                $pendingCount++;
            }
        }

        $this->auditLogService->record(
            action: $isRecalc ? 'scoring_period_recalculated' : 'scoring_period_calculated',
            auditable: $period,
            newValues: [
                'calculation_run_id' => $runId,
                'total_processed' => $employees->count(),
                'complete_count' => $completeCount,
                'pending_count' => $pendingCount,
            ],
            reason: $reason,
            userId: $actorId,
        );

        return [
            'run_id' => $runId,
            'total_processed' => $employees->count(),
            'complete_count' => $completeCount,
            'pending_count' => $pendingCount,
        ];
    }

    /**
     * Automatically evaluate all 6 operational sources for a single employee in a period,
     * enforce the strict completeness gate, persist AssessmentResult, and append an immutable SHA-256 snapshot.
     */
    public function calculateEmployeeForPeriod(
        Employee $employee,
        AssessmentPeriod $period,
        ?string $runId = null,
        ?int $actorId = null,
        bool $recordIndividualAudit = true,
        string $reason = 'Kalkulasi / rekalkulasi otomatis karyawan dari data transaksi sumber',
    ): AssessmentResult {
        $actorId ??= Auth::id();
        $runId ??= 'RUN-'.now()->format('YmdHis').'-'.strtoupper(Str::random(6));

        if (! $period->status->allowsCalculation()) {
            throw ValidationException::withMessages([
                'period' => "Periode {$period->code} sudah terkunci; tidak dapat menjalankan kalkulasi ulang.",
            ]);
        }

        $startDate = $period->start_date->toDateString();
        $endDate = $period->end_date->toDateString();

        // 1. Resolve historical department, section, position at period end via immutable employee_movements
        $assignment = $employee->assignmentAt($endDate);
        $deptIdAtPeriod = $assignment ? $assignment->to_department_id : $employee->department_id;
        $sectionIdAtPeriod = $assignment ? $assignment->to_section_id : $employee->section_id;
        $positionIdAtPeriod = $assignment ? $assignment->to_position_id : $employee->position_id;

        // 2. Resolve active KPI Profile & versioned weights effective at period end
        $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $endDate);
        $weightsMap = $this->resolveWeightsMap($profile, $endDate);

        // 3. Evaluate all 6 operational sources automatically (bcmath)
        $evaluations = [
            AssessmentSource::HRD->value => $this->hrdScoringService->evaluate($employee, $startDate, $endDate),
            AssessmentSource::PRODUCTION->value => $this->productionScoringService->evaluate($employee, $startDate, $endDate),
            AssessmentSource::QC->value => $this->qcScoringService->evaluate($employee, $startDate, $endDate),
            AssessmentSource::IE->value => $this->ieScoringService->evaluate($employee, $startDate, $endDate),
            AssessmentSource::HSE->value => $this->hseScoringService->evaluate($employee, $startDate, $endDate),
            AssessmentSource::FIVE_S->value => $this->fiveSScoringService->evaluate($employee, $startDate, $endDate),
        ];

        // 4. Strict Data Completeness & Weight Configuration Gate (P0 + P1):
        // - Missing KPI profile -> explicit PENDING (never silently use wrong fallback config)
        // - Total source weights MUST equal exactly 100.00% (never silently drop or renormalize)
        // - Required source (is_required=true) MUST be complete
        // - Optional source with 0.00% weight does NOT block completion
        // - Optional source with >0.00% weight: if complete contributes normally; if incomplete MUST block
        //   with explicit configuration reason (no silent weight dropping or hidden renormalization!)
        $missingSources = [];
        $weightedFinalSum = '0.0000';
        $weightsSnapshot = [];
        $sourceMetrics = [];
        $indicatorBreakdown = [];

        if ($profile === null) {
            $missingSources[] = [
                'source' => 'kpi_profile',
                'label' => 'Profil KPI',
                'weight_pct' => '0.00',
                'reasons' => ['Profil KPI aktif tidak ditemukan untuk jabatan/departemen karyawan pada tanggal akhir periode; penilaian tidak menggunakan fallback diam-diam.'],
            ];
        }

        $totalSourceWeight = '0.00';
        foreach (AssessmentSource::cases() as $source) {
            $totalSourceWeight = bcadd($totalSourceWeight, $weightsMap[$source->value]['weight_pct'], 2);
        }
        if (bccomp($totalSourceWeight, '100.00', 2) !== 0) {
            $missingSources[] = [
                'source' => 'weight_configuration',
                'label' => 'Konfigurasi Bobot Sumber',
                'weight_pct' => $totalSourceWeight,
                'reasons' => ["Total bobot seluruh sumber penilaian adalah {$totalSourceWeight}% (harus tepat 100.00%)."],
            ];
        }

        foreach (AssessmentSource::cases() as $source) {
            $key = $source->value;
            $wInfo = $weightsMap[$key];
            $weightPct = $wInfo['weight_pct'];
            $isRequired = $wInfo['is_required'];
            $ev = $evaluations[$key];
            $hasPositiveWeight = bccomp($weightPct, '0.00', 2) > 0;

            $sourceScore = $ev['is_complete'] && $ev['total_score'] !== null
                ? number_format((float) $ev['total_score'], 4, '.', '')
                : null;

            $contribution = null;
            if ($sourceScore !== null && $hasPositiveWeight) {
                $contribution = bcdiv(bcmul($sourceScore, $weightPct, 6), '100', 4);
                $weightedFinalSum = bcadd($weightedFinalSum, $contribution, 4);
            }

            if ($isRequired && ! $ev['is_complete']) {
                $missingSources[] = [
                    'source' => $key,
                    'label' => $source->label(),
                    'weight_pct' => $weightPct,
                    'reasons' => $ev['missing_reasons'],
                ];
            } elseif (! $isRequired && $hasPositiveWeight && ! $ev['is_complete']) {
                // Explicit P1 policy: optional source with weight > 0 cannot be silently omitted or renormalized
                $missingSources[] = [
                    'source' => $key,
                    'label' => $source->label(),
                    'weight_pct' => $weightPct,
                    'reasons' => array_merge(
                        ["Konfigurasi opsional berbobot positif: sumber {$source->shortLabel()} bertanda is_required=false namun berbobot {$weightPct}% (>0%) dan data belum lengkap. Tanpa renormalisasi diam-diam, penilaian ditahan hingga data dilengkapi atau bobot opsional disetel 0%."],
                        $ev['missing_reasons']
                    ),
                ];
            }

            $weightsSnapshot[$key] = [
                'label' => $source->label(),
                'weight_pct' => $weightPct,
                'is_required' => $isRequired,
                'version' => $wInfo['version'],
                'source_score' => $sourceScore,
                'weighted_contribution' => $contribution,
                'is_complete' => $ev['is_complete'],
            ];

            $sourceMetrics[$key] = $ev['metrics'];
            $indicatorBreakdown[$key] = $ev['indicators'];
        }

        $isComplete = $missingSources === [];
        $completenessStatus = $isComplete ? CompletenessStatus::COMPLETE : CompletenessStatus::PENDING_ASSESSMENT;
        $finalScore = $isComplete
            ? number_format((float) $this->round2($this->clampScore($weightedFinalSum)), 4, '.', '')
            : null;

        // 5. Capture exact EXECUTED formula versions & KPI profile metadata for immutable SHA-256 snapshot
        $calculatedAt = now();
        $formulaVersions = [
            '_meta' => [
                'scoring_mode' => SystemSetting::isSmvEnabled() ? 'individual_smv' : 'line_non_smv',
                'profile_code' => $profile?->code,
                'profile_version' => $profile?->version,
                'period_code' => $period->code,
                'period_start' => $startDate,
                'period_end' => $endDate,
                'calculated_at' => $calculatedAt->toIso8601String(),
                'source_weight_sum' => $totalSourceWeight,
            ],
        ];

        // Record actual executed formulas returned by the 5 non-HRD scoring services
        foreach ([AssessmentSource::PRODUCTION, AssessmentSource::QC, AssessmentSource::IE, AssessmentSource::HSE, AssessmentSource::FIVE_S] as $src) {
            $ev = $evaluations[$src->value];
            if (! empty($ev['executed_formulas']) && is_array($ev['executed_formulas'])) {
                foreach ($ev['executed_formulas'] as $indCode => $fMeta) {
                    $formulaVersions[$indCode] = array_merge($fMeta, [
                        'source_module' => $src->value,
                    ]);
                }
            }
        }

        // Preserve HRD indicator formula metadata from profile (HRD engine untouched)
        if ($profile) {
            $profile->load('activeIndicators');
            foreach ($profile->activeIndicators as $indicator) {
                if ($indicator->source_module !== AssessmentSource::HRD) {
                    continue;
                }
                $formula = $indicator->resolveFormulaAt($endDate);
                if ($formula) {
                    $formulaVersions[$indicator->code] = [
                        'indicator_name' => $indicator->name,
                        'source_module' => $indicator->source_module->value,
                        'version' => $formula->version,
                        'formula_type' => $formula->formula_type->value,
                        'formula_expression' => $formula->formula_expression,
                        'effective_date' => $formula->effective_date->toDateString(),
                    ];
                }
            }
        }

        return DB::transaction(function () use (
            $employee,
            $period,
            $profile,
            $deptIdAtPeriod,
            $sectionIdAtPeriod,
            $positionIdAtPeriod,
            $weightsSnapshot,
            $completenessStatus,
            $finalScore,
            $missingSources,
            $formulaVersions,
            $sourceMetrics,
            $indicatorBreakdown,
            $runId,
            $actorId,
            $recordIndividualAudit,
            $reason,
        ): AssessmentResult {
            $existing = AssessmentResult::query()
                ->where('employee_id', $employee->id)
                ->where('assessment_period_id', $period->id)
                ->first();

            $oldSnapshot = $existing?->only(['final_score', 'completeness_status', 'calculation_run_id']);

            self::$engineExecuting = true;
            try {
                $result = AssessmentResult::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'assessment_period_id' => $period->id,
                    ],
                    [
                        'assessment_profile_id' => $profile?->id,
                        'department_id_at_period' => $deptIdAtPeriod,
                        'section_id_at_period' => $sectionIdAtPeriod,
                        'position_id_at_period' => $positionIdAtPeriod,
                        'hrd_score' => $weightsSnapshot['hrd']['source_score'],
                        'production_score' => $weightsSnapshot['production']['source_score'],
                        'qc_score' => $weightsSnapshot['qc']['source_score'],
                        'ie_score' => $weightsSnapshot['ie']['source_score'],
                        'hse_score' => $weightsSnapshot['hse']['source_score'],
                        'five_s_score' => $weightsSnapshot['five_s']['source_score'],
                        'final_score' => $finalScore,
                        'completeness_status' => $completenessStatus,
                        'missing_sources' => $missingSources,
                        'applied_weights_json' => $weightsSnapshot,
                        'calculated_at' => now(),
                        'calculation_run_id' => $runId,
                        'calculated_by' => $actorId,
                    ]
                );
            } finally {
                self::$engineExecuting = false;
            }

            // Append immutable versioned snapshot with SHA-256 hash
            $nextVersion = ((int) AssessmentSnapshot::query()
                ->where('assessment_result_id', $result->id)
                ->max('version_number')) + 1;

            $hash = AssessmentSnapshot::computeHash([
                'employee_id' => $employee->id,
                'assessment_period_id' => $period->id,
                'calculation_run_id' => $runId,
                'version_number' => $nextVersion,
                'completeness_status' => $completenessStatus->value,
                'final_score_snapshot' => $finalScore,
                'weights_snapshot_json' => $weightsSnapshot,
                'formula_versions_json' => $formulaVersions,
                'source_metrics_json' => $sourceMetrics,
                'indicator_breakdown_json' => $indicatorBreakdown,
            ]);

            AssessmentSnapshot::query()->create([
                'assessment_result_id' => $result->id,
                'employee_id' => $employee->id,
                'assessment_period_id' => $period->id,
                'calculation_run_id' => $runId,
                'version_number' => $nextVersion,
                'formula_versions_json' => $formulaVersions,
                'source_metrics_json' => $sourceMetrics,
                'indicator_breakdown_json' => $indicatorBreakdown,
                'weights_snapshot_json' => $weightsSnapshot,
                'final_score_snapshot' => $finalScore,
                'completeness_status' => $completenessStatus,
                'snapshot_hash' => $hash,
                'created_by' => $actorId,
                'created_at' => now(),
            ]);

            if ($recordIndividualAudit) {
                $this->auditLogService->record(
                    action: $existing ? 'scoring_employee_recalculated' : 'scoring_employee_calculated',
                    auditable: $result,
                    oldValues: $oldSnapshot,
                    newValues: [
                        'final_score' => $finalScore,
                        'completeness_status' => $completenessStatus->value,
                        'snapshot_version' => $nextVersion,
                        'snapshot_hash' => $hash,
                    ],
                    reason: $reason,
                    userId: $actorId,
                );
            }

            return $result->fresh(['latestSnapshot', 'profile', 'departmentAtPeriod', 'positionAtPeriod']);
        });
    }

    /**
     * Archive a verified historical closed-period result (e.g. audited prior-year ERP ledger import)
     * complete with historical KPI profile lookup via employee_movements and an immutable SHA-256 snapshot.
     *
     * @param  array{hrd: string, production: string, qc: string, ie: string, hse: string, five_s: string}  $sourceScores
     */
    public function archiveVerifiedHistoricalResult(
        Employee $employee,
        AssessmentPeriod $period,
        array $sourceScores,
        string $reason = 'Arsip terverifikasi hasil penilaian periode historis',
        ?int $actorId = null,
    ): AssessmentResult {
        $actorId ??= Auth::id();
        $runId = 'HIST-'.now()->format('YmdHis').'-'.strtoupper(Str::random(6));
        $endDate = $period->end_date->toDateString();

        $assignment = $employee->assignmentAt($endDate);
        $deptIdAtPeriod = $assignment ? $assignment->to_department_id : $employee->department_id;
        $sectionIdAtPeriod = $assignment ? $assignment->to_section_id : $employee->section_id;
        $positionIdAtPeriod = $assignment ? $assignment->to_position_id : $employee->position_id;

        $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $endDate);
        $weightsMap = $this->resolveWeightsMap($profile, $endDate);

        $weightedFinalSum = '0.0000';
        $weightsSnapshot = [];

        foreach (AssessmentSource::cases() as $source) {
            $key = $source->value;
            $wInfo = $weightsMap[$key];
            $weightPct = $wInfo['weight_pct'];
            $scoreVal = number_format((float) ($sourceScores[$key] ?? '0.00'), 4, '.', '');
            $contribution = bcdiv(bcmul($scoreVal, $weightPct, 6), '100', 4);
            $weightedFinalSum = bcadd($weightedFinalSum, $contribution, 4);

            $weightsSnapshot[$key] = [
                'label' => $source->label(),
                'weight_pct' => $weightPct,
                'is_required' => $wInfo['is_required'],
                'version' => $wInfo['version'],
                'source_score' => $scoreVal,
                'weighted_contribution' => $contribution,
                'is_complete' => true,
            ];
        }

        $finalScore = number_format((float) $this->round2($this->clampScore($weightedFinalSum)), 4, '.', '');

        return DB::transaction(function () use (
            $employee,
            $period,
            $profile,
            $deptIdAtPeriod,
            $sectionIdAtPeriod,
            $positionIdAtPeriod,
            $weightsSnapshot,
            $finalScore,
            $runId,
            $reason,
            $actorId,
        ): AssessmentResult {
            self::$engineExecuting = true;
            try {
                $result = AssessmentResult::query()->updateOrCreate(
                    [
                        'employee_id' => $employee->id,
                        'assessment_period_id' => $period->id,
                    ],
                    [
                        'assessment_profile_id' => $profile?->id,
                        'department_id_at_period' => $deptIdAtPeriod,
                        'section_id_at_period' => $sectionIdAtPeriod,
                        'position_id_at_period' => $positionIdAtPeriod,
                        'hrd_score' => $weightsSnapshot['hrd']['source_score'],
                        'production_score' => $weightsSnapshot['production']['source_score'],
                        'qc_score' => $weightsSnapshot['qc']['source_score'],
                        'ie_score' => $weightsSnapshot['ie']['source_score'],
                        'hse_score' => $weightsSnapshot['hse']['source_score'],
                        'five_s_score' => $weightsSnapshot['five_s']['source_score'],
                        'final_score' => $finalScore,
                        'completeness_status' => CompletenessStatus::COMPLETE,
                        'missing_sources' => [],
                        'applied_weights_json' => $weightsSnapshot,
                        'calculated_at' => $period->end_date->copy()->endOfDay(),
                        'calculation_run_id' => $runId,
                        'calculated_by' => $actorId,
                    ]
                );
            } finally {
                self::$engineExecuting = false;
            }

            $nextVersion = ((int) AssessmentSnapshot::query()
                ->where('assessment_result_id', $result->id)
                ->max('version_number')) + 1;

            $formulaVersions = ['historical_archive' => ['note' => $reason, 'profile' => $profile?->code]];
            $sourceMetrics = ['archived_period' => $period->code];
            $indicatorBreakdown = [];

            $hash = AssessmentSnapshot::computeHash([
                'employee_id' => $employee->id,
                'assessment_period_id' => $period->id,
                'calculation_run_id' => $runId,
                'version_number' => $nextVersion,
                'completeness_status' => CompletenessStatus::COMPLETE->value,
                'final_score_snapshot' => $finalScore,
                'weights_snapshot_json' => $weightsSnapshot,
                'formula_versions_json' => $formulaVersions,
                'source_metrics_json' => $sourceMetrics,
                'indicator_breakdown_json' => $indicatorBreakdown,
            ]);

            AssessmentSnapshot::query()->create([
                'assessment_result_id' => $result->id,
                'employee_id' => $employee->id,
                'assessment_period_id' => $period->id,
                'calculation_run_id' => $runId,
                'version_number' => $nextVersion,
                'formula_versions_json' => $formulaVersions,
                'source_metrics_json' => $sourceMetrics,
                'indicator_breakdown_json' => $indicatorBreakdown,
                'weights_snapshot_json' => $weightsSnapshot,
                'final_score_snapshot' => $finalScore,
                'completeness_status' => CompletenessStatus::COMPLETE,
                'snapshot_hash' => $hash,
                'created_by' => $actorId,
                'created_at' => now(),
            ]);

            return $result->fresh(['latestSnapshot', 'profile', 'departmentAtPeriod', 'positionAtPeriod']);
        });
    }

    /**
     * Lock an Assessment Period and freeze underlying operational source transactions within its date range.
     */
    public function lockPeriod(AssessmentPeriod $period, string $reason, ?int $actorId = null): AssessmentPeriod
    {
        $actorId ??= Auth::id();

        if ($period->status === PeriodStatus::LOCKED) {
            throw ValidationException::withMessages([
                'period' => 'Periode penilaian sudah dalam status terkunci.',
            ]);
        }

        if (! $period->results()->exists()) {
            throw ValidationException::withMessages([
                'period' => 'Jalankan kalkulasi otomatis terlebih dahulu sebelum mengunci periode penilaian.',
            ]);
        }

        return DB::transaction(function () use ($period, $reason, $actorId): AssessmentPeriod {
            $oldStatus = $period->status->value;
            $start = $period->start_date->toDateString();
            $end = $period->end_date->toDateString();

            $period->update([
                'status' => PeriodStatus::LOCKED,
                'locked_at' => now(),
                'locked_by' => $actorId,
                'lock_reason' => trim($reason),
            ]);

            $this->setOperationalRecordsLock($start, $end, true);

            $this->auditLogService->record(
                action: 'scoring_period_locked',
                auditable: $period,
                oldValues: ['status' => $oldStatus],
                newValues: ['status' => PeriodStatus::LOCKED->value, 'lock_reason' => trim($reason)],
                reason: $reason,
                userId: $actorId,
            );

            return $period->fresh();
        });
    }

    /**
     * Special Super Admin Unlock of a locked period with mandatory audit trail.
     */
    public function unlockPeriod(AssessmentPeriod $period, string $reason, ?int $actorId = null): AssessmentPeriod
    {
        $actorId ??= Auth::id();

        if ($period->status !== PeriodStatus::LOCKED) {
            throw ValidationException::withMessages([
                'period' => 'Hanya periode berstatus terkunci (Locked) yang dapat dibuka kembali.',
            ]);
        }

        return DB::transaction(function () use ($period, $reason, $actorId): AssessmentPeriod {
            $start = $period->start_date->toDateString();
            $end = $period->end_date->toDateString();

            $period->update([
                'status' => PeriodStatus::REOPENED,
                'reopened_at' => now(),
                'reopened_by' => $actorId,
                'reopen_reason' => trim($reason),
            ]);

            $this->setOperationalRecordsLock($start, $end, false);

            $this->auditLogService->record(
                action: 'scoring_period_reopened',
                auditable: $period,
                oldValues: ['status' => PeriodStatus::LOCKED->value],
                newValues: ['status' => PeriodStatus::REOPENED->value, 'reopen_reason' => trim($reason)],
                reason: $reason,
                userId: $actorId,
            );

            return $period->fresh();
        });
    }

    private function setOperationalRecordsLock(string $start, string $end, bool $locked): void
    {
        AttendanceRecord::query()->whereDate('attendance_date', '>=', $start)->whereDate('attendance_date', '<=', $end)->update(['is_locked' => $locked]);
        ProductionRecord::query()->whereDate('record_date', '>=', $start)->whereDate('record_date', '<=', $end)->update(['is_locked' => $locked]);
        QcInspection::query()->whereDate('inspection_date', '>=', $start)->whereDate('inspection_date', '<=', $end)->update(['is_locked' => $locked]);
        EfficiencyRecord::query()->whereDate('period_date', '>=', $start)->whereDate('period_date', '<=', $end)->update(['is_locked' => $locked]);
        SafetyInspection::query()->whereDate('inspection_date', '>=', $start)->whereDate('inspection_date', '<=', $end)->update(['is_locked' => $locked]);
        SafetyViolation::query()->whereDate('violation_date', '>=', $start)->whereDate('violation_date', '<=', $end)->update(['is_locked' => $locked]);
        FiveSAudit::query()->whereDate('audit_date', '>=', $start)->whereDate('audit_date', '<=', $end)->update(['is_locked' => $locked]);
    }

    /**
     * @return array<string, array{weight_pct: string, is_required: bool, version: int}>
     */
    private function resolveWeightsMap(?AssessmentProfile $profile, string $targetDate): array
    {
        $map = [];
        foreach (AssessmentSource::cases() as $source) {
            $map[$source->value] = [
                'weight_pct' => $source->defaultWeight(),
                'is_required' => true,
                'version' => 1,
            ];
        }

        if (! $profile) {
            return $map;
        }

        $weights = $profile->resolveWeightsAt($targetDate);
        if ($weights->isEmpty()) {
            return $map;
        }

        $resolvedVersion = (int) $weights->first()->version;
        $versionMap = [];
        foreach (AssessmentSource::cases() as $source) {
            $versionMap[$source->value] = [
                'weight_pct' => '0.00',
                'is_required' => false,
                'version' => $resolvedVersion,
            ];
        }

        foreach ($weights as $w) {
            $versionMap[$w->source_module->value] = [
                'weight_pct' => number_format((float) $w->weight_pct, 2, '.', ''),
                'is_required' => (bool) $w->is_required,
                'version' => (int) $w->version,
            ];
        }

        return $versionMap;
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
