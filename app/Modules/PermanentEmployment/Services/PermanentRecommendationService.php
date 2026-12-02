<?php

namespace App\Modules\PermanentEmployment\Services;

use App\Modules\Employee\Enums\ContractStatus;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hse\Enums\ViolationSeverity;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\PermanentEmployment\Enums\ManagementDecision;
use App\Modules\PermanentEmployment\Enums\ScoreCategory;
use App\Modules\PermanentEmployment\Enums\SystemRecommendation;
use App\Modules\PermanentEmployment\Models\PermanentRecommendation;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PermanentRecommendationService
{
    public function __construct(
        private readonly HistoricalPerformanceService $historicalService,
        private readonly EmployeeService $employeeService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Evaluate permanent-employment (PKWTT) recommendations for all active PKWT employees in a period.
     *
     * @return array{total_evaluated: int, eligible_count: int, blocked_count: int}
     */
    public function generateForPeriod(AssessmentPeriod $period, ?int $actorId = null): array
    {
        $actorId ??= Auth::id();

        $existingEmpIds = PermanentRecommendation::query()
            ->where('assessment_period_id', $period->id)
            ->pluck('employee_id')
            ->all();

        $employees = Employee::query()
            ->with(['department', 'section', 'position'])
            ->where(function ($q) use ($existingEmpIds): void {
                $q->where(function ($pkwt): void {
                    $pkwt->where('employment_status', EmploymentStatus::ACTIVE->value)
                        ->where('employment_type', EmploymentType::PKWT->value);
                });
                if ($existingEmpIds !== []) {
                    $q->orWhereIn('id', $existingEmpIds);
                }
            })
            ->whereDate('join_date', '<=', $period->end_date->toDateString())
            ->orderBy('employee_code')
            ->get();

        $eligibleCount = 0;
        $blockedCount = 0;

        foreach ($employees as $emp) {
            $rec = $this->evaluateEmployeeForPeriod($emp, $period, $actorId);
            if ($rec->eligibility_passed) {
                $eligibleCount++;
            }
            if (! $rec->is_data_complete) {
                $blockedCount++;
            }
        }

        $this->auditLogService->record(
            action: 'permanent_recommendations_generated',
            auditable: $period,
            newValues: [
                'total_evaluated' => $employees->count(),
                'eligible_count' => $eligibleCount,
                'blocked_count' => $blockedCount,
            ],
            reason: "Evaluasi otomatis kelayakan & rekomendasi pengangkatan karyawan tetap (PKWTT) periode {$period->code}",
            userId: $actorId,
        );

        return [
            'total_evaluated' => $employees->count(),
            'eligible_count' => $eligibleCount,
            'blocked_count' => $blockedCount,
        ];
    }

    /**
     * Evaluate Score Category AND Separate Eligibility Gate for one employee in a period.
     */
    public function evaluateEmployeeForPeriod(
        Employee $employee,
        AssessmentPeriod $period,
        ?int $actorId = null,
    ): PermanentRecommendation {
        $actorId ??= Auth::id();
        $refDate = $period->end_date->copy();
        $minTenureMonths = (int) SystemSetting::getValue('min_tenure_months_for_kartap', 24);
        $minScoreThreshold = number_format((float) SystemSetting::getValue('min_score_for_permanent', 85), 2, '.', '');

        $periodResult = AssessmentResult::query()
            ->where('employee_id', $employee->id)
            ->where('assessment_period_id', $period->id)
            ->first();

        $isDataComplete = $periodResult !== null
            && $periodResult->completeness_status === CompletenessStatus::COMPLETE
            && $periodResult->final_score !== null;

        $historical = $this->historicalService->getEmployeeHistoricalSummary($employee);
        if ($isDataComplete && ! $historical['has_history']) {
            $historical = $this->historicalService->syncEmployeeHistory($employee, $actorId, false);
        }

        $latestPeriodScore = $isDataComplete ? number_format((float) $periodResult->final_score, 4, '.', '') : null;
        $cumulativeScore = $isDataComplete && $historical['has_history'] && $historical['cumulative_score'] !== null
            ? number_format((float) $historical['cumulative_score'], 4, '.', '')
            : null;
        $yearsEvaluated = $historical['years_count'];
        $tenureMonths = $employee->tenureMonths($refDate);

        // 1. Score Category (Purely from Cumulative Score when Data Complete)
        $scoreCategory = $isDataComplete
            ? ScoreCategory::fromScore($cumulativeScore !== null ? number_format((float) $cumulativeScore, 2, '.', '') : null)
            : ScoreCategory::PENDING_DATA;

        // 2. Separate Eligibility Gate (6 Auditable Rules)
        $existingRec = PermanentRecommendation::query()
            ->where('employee_id', $employee->id)
            ->where('assessment_period_id', $period->id)
            ->first();

        $alreadyApprovedHere = $existingRec && $existingRec->management_decision === ManagementDecision::APPROVED_PERMANENT;
        $isActivePkwt = ($employee->employment_status === EmploymentStatus::ACTIVE && $employee->employment_type === EmploymentType::PKWT) || $alreadyApprovedHere;
        $meetsTenure = $tenureMonths >= $minTenureMonths;
        $meetsScore = $isDataComplete && $cumulativeScore !== null && bccomp(number_format((float) $cumulativeScore, 2, '.', ''), $minScoreThreshold, 2) >= 0;

        $activeSevereSpCount = DisciplinaryRecord::query()
            ->where('employee_id', $employee->id)
            ->where('status', DisciplinaryStatus::ACTIVE->value)
            ->whereIn('letter_type', [
                DisciplinaryLetterType::SP2->value,
                DisciplinaryLetterType::SP3->value,
                DisciplinaryLetterType::SUSPENSION->value,
            ])
            ->whereDate('issued_date', '<=', $refDate->toDateString())
            ->where(function ($q) use ($refDate): void {
                $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $refDate->toDateString());
            })
            ->count();
        $noSevereSp = $activeSevereSpCount === 0;

        $criticalHseCount = SafetyViolation::query()
            ->where('employee_id', $employee->id)
            ->where('status', ViolationStatus::VERIFIED->value)
            ->where('severity', ViolationSeverity::CRITICAL->value)
            ->whereDate('violation_date', '>=', $refDate->copy()->subYear()->toDateString())
            ->whereDate('violation_date', '<=', $refDate->toDateString())
            ->count();
        $noCriticalHse = $criticalHseCount === 0;

        $checks = [
            [
                'code' => 'data_completeness',
                'label' => 'Kelengkapan 100% Data Penilaian Periode',
                'passed' => $isDataComplete,
                'detail' => $isDataComplete
                    ? "Seluruh sumber wajib periode {$period->code} lengkap (COMPLETE)."
                    : 'Diblokir — terdapat sumber data wajib berstatus PENDING ASSESSMENT.',
            ],
            [
                'code' => 'contract_status',
                'label' => 'Status Karyawan Kontrak (PKWT) Aktif',
                'passed' => $isActivePkwt,
                'detail' => $isActivePkwt
                    ? "Memenuhi ({$employee->employment_type->label()} — {$employee->employment_status->label()})."
                    : "Bukan PKWT aktif ({$employee->employment_type->label()} / {$employee->employment_status->label()}).",
            ],
            [
                'code' => 'minimum_tenure',
                'label' => "Masa Kerja Minimum ≥ {$minTenureMonths} Bulan",
                'passed' => $meetsTenure,
                'detail' => "Masa kerja aktual {$tenureMonths} bulan ({$employee->tenureDescription($refDate)}).",
            ],
            [
                'code' => 'score_threshold',
                'label' => "Skor Kumulatif Historis ≥ {$minScoreThreshold}",
                'passed' => $meetsScore,
                'detail' => $cumulativeScore !== null
                    ? 'Skor kumulatif '.number_format((float) $cumulativeScore, 2)." ({$scoreCategory->shortLabel()})."
                    : 'Skor kumulatif belum tersedia karena data belum lengkap.',
            ],
            [
                'code' => 'no_severe_sp',
                'label' => 'Bebas SP2 / SP3 / Skorsing Aktif',
                'passed' => $noSevereSp,
                'detail' => $noSevereSp
                    ? 'Nihil surat peringatan tingkat berat (SP2/SP3/Skorsing) aktif.'
                    : "Terdapat {$activeSevereSpCount} sanksi disiplin berat aktif.",
            ],
            [
                'code' => 'no_critical_hse',
                'label' => 'Bebas Pelanggaran K3 Kritis (12 Bln Terakhir)',
                'passed' => $noCriticalHse,
                'detail' => $noCriticalHse
                    ? 'Nihil pelanggaran K3 kritis terverifikasi dalam 12 bulan terakhir.'
                    : "Terdapat {$criticalHseCount} pelanggaran K3 kritis terverifikasi.",
            ],
        ];

        $eligibilityPassed = $isDataComplete && $isActivePkwt && $meetsTenure && $meetsScore && $noSevereSp && $noCriticalHse;

        // 3. System Recommendation Derivation
        if (! $isDataComplete) {
            $sysRec = SystemRecommendation::BLOCKED_INCOMPLETE_DATA;
        } elseif ($eligibilityPassed) {
            $sysRec = SystemRecommendation::RECOMMEND_PERMANENT;
        } elseif ($cumulativeScore !== null && bccomp(number_format((float) $cumulativeScore, 2, '.', ''), '80.00', 2) >= 0 && $noSevereSp && $noCriticalHse) {
            $sysRec = SystemRecommendation::RECOMMEND_WITH_REVIEW;
        } elseif ($cumulativeScore !== null && bccomp(number_format((float) $cumulativeScore, 2, '.', ''), '70.00', 2) >= 0) {
            $sysRec = SystemRecommendation::EXTEND_CONTRACT;
        } else {
            $sysRec = SystemRecommendation::NOT_RECOMMENDED;
        }

        $payload = [
            'latest_period_score' => $latestPeriodScore,
            'cumulative_score' => $cumulativeScore,
            'years_evaluated' => $yearsEvaluated,
            'tenure_months' => $tenureMonths,
            'score_category' => $scoreCategory,
            'is_data_complete' => $isDataComplete,
            'eligibility_passed' => $eligibilityPassed,
            'eligibility_checks_json' => $checks,
            'system_recommendation' => $sysRec,
            'generated_by' => $actorId,
            'generated_at' => now(),
        ];

        if (! $existingRec) {
            $payload['management_decision'] = ManagementDecision::PENDING;
        }

        return PermanentRecommendation::query()->updateOrCreate(
            [
                'employee_id' => $employee->id,
                'assessment_period_id' => $period->id,
            ],
            $payload
        )->fresh(['employee.department', 'employee.section', 'employee.position', 'period', 'decidedByUser']);
    }

    /**
     * Record official Management Decision with strict data completeness protection and optional atomic PKWTT conversion.
     */
    public function recordManagementDecision(
        PermanentRecommendation $recommendation,
        ManagementDecision $decision,
        string $decisionNotes,
        ?string $decreeNumber = null,
        bool $executePkwttConversion = false,
        ?int $actorId = null,
    ): PermanentRecommendation {
        $actorId ??= Auth::id();

        if ($decision === ManagementDecision::PENDING) {
            throw ValidationException::withMessages([
                'management_decision' => 'Silakan pilih keputusan manajemen resmi.',
            ]);
        }

        // STRICT RULE: Cannot approve permanent employment if operational data is incomplete!
        if ($decision === ManagementDecision::APPROVED_PERMANENT && ! $recommendation->is_data_complete) {
            throw ValidationException::withMessages([
                'management_decision' => 'Pengangkatan karyawan tetap (PKWTT) diblokir karena data penilaian karyawan belum lengkap (PENDING ASSESSMENT).',
            ]);
        }

        return DB::transaction(function () use ($recommendation, $decision, $decisionNotes, $decreeNumber, $executePkwttConversion, $actorId): PermanentRecommendation {
            $oldDecision = $recommendation->management_decision->value;
            $cleanDecree = $decreeNumber !== null && trim($decreeNumber) !== '' ? strtoupper(trim($decreeNumber)) : null;

            $recommendation->update([
                'management_decision' => $decision,
                'decided_by' => $actorId,
                'decided_at' => now(),
                'decision_notes' => trim($decisionNotes),
                'decree_number' => $cleanDecree,
            ]);

            $employee = $recommendation->employee->fresh();

            if ($decision === ManagementDecision::APPROVED_PERMANENT && $executePkwttConversion && $employee->employment_type !== EmploymentType::PKWTT) {
                $effectiveDate = now()->toDateString();
                $skNumber = $cleanDecree ?? sprintf('SK-PKWTT-%s-%s', now()->format('Y'), $employee->employee_code);

                $this->employeeService->recordMovement($employee, [
                    'movement_type' => MovementType::KARTAP_CONVERSION,
                    'effective_date' => $effectiveDate,
                    'to_department_id' => $employee->department_id,
                    'to_section_id' => $employee->section_id,
                    'to_position_id' => $employee->position_id,
                    'to_work_location_id' => $employee->work_location_id,
                    'to_employment_status' => EmploymentStatus::ACTIVE,
                    'to_employment_type' => EmploymentType::PKWTT,
                    'to_supervisor_id' => $employee->supervisor_id,
                    'decree_number' => $skNumber,
                    'reason' => "Pengangkatan karyawan tetap (PKWTT) disetujui manajemen: {$decisionNotes}",
                ], $actorId);

                $this->employeeService->addContract($employee->fresh(), [
                    'contract_number' => sprintf('PKWTT-%s-%s', $employee->employee_code, now()->format('Ym')),
                    'contract_type' => ContractType::PKWTT,
                    'start_date' => $effectiveDate,
                    'end_date' => null,
                    'status' => ContractStatus::ACTIVE,
                    'notes' => "Konversi resmi menjadi Karyawan Tetap (PKWTT) berdasarkan {$skNumber}.",
                ], null, $actorId);

                if (! $cleanDecree) {
                    $recommendation->update(['decree_number' => $skNumber]);
                }
            }

            $this->auditLogService->record(
                action: 'permanent_recommendation_decided',
                auditable: $recommendation,
                oldValues: ['management_decision' => $oldDecision],
                newValues: [
                    'management_decision' => $decision->value,
                    'decree_number' => $recommendation->decree_number,
                    'executed_pkwtt_conversion' => $decision === ManagementDecision::APPROVED_PERMANENT && $executePkwttConversion,
                ],
                reason: $decisionNotes,
                userId: $actorId,
            );

            return $recommendation->fresh(['employee', 'period', 'decidedByUser']);
        });
    }
}
