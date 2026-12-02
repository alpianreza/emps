<?php

namespace App\Modules\Hrd\Services;

use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Services\KpiConfigurationService;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class HrdScoringService
{
    private const DEFAULT_WEIGHTS = [
        'HRD-ATT' => ['name' => 'Attendance', 'weight' => '25.00'],
        'HRD-PNC' => ['name' => 'Punctuality', 'weight' => '20.00'],
        'HRD-DSP' => ['name' => 'Disciplinary Record', 'weight' => '20.00'],
        'HRD-REG' => ['name' => 'Company Regulation Compliance', 'weight' => '10.00'],
        'HRD-TRN' => ['name' => 'Training Completion', 'weight' => '10.00'],
        'HRD-ADM' => ['name' => 'Administrative Compliance', 'weight' => '5.00'],
        'HRD-WHC' => ['name' => 'Working Hour Compliance', 'weight' => '10.00'],
    ];

    public function __construct(
        private readonly KpiConfigurationService $kpiConfigurationService,
    ) {}

    /**
     * Automatically calculate all 7 HRD Assessment indicators for an employee in [periodStart, periodEnd]
     * strictly from operational records using exact decimal arithmetic (bcmath).
     * Never returns 0 for missing data; flags PENDING ASSESSMENT instead.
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

        // Load dynamic HRD indicator weights from the employee's historical KPI profile
        $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $end);
        $weights = $this->resolveIndicatorWeights($profile?->id);

        // Fetch operational HRD records in period
        $schedules = AttendanceSchedule::query()
            ->where('employee_id', $employee->id)
            ->where('is_working_day', true)
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->get()
            ->keyBy(static fn (AttendanceSchedule $s): string => $s->work_date->toDateString());

        $records = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '>=', $start->toDateString())
            ->whereDate('attendance_date', '<=', $end->toDateString())
            ->get()
            ->keyBy(static fn (AttendanceRecord $r): string => $r->attendance_date->toDateString());

        $approvedExcusedLeaves = LeaveRecord::query()
            ->where('employee_id', $employee->id)
            ->where('approval_status', LeaveApprovalStatus::APPROVED->value)
            ->where('is_excused', true)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->get();

        // Data completeness check (Section 16: missing data != 0)
        $missingReasons = [];
        if ($schedules->isEmpty()) {
            $missingReasons[] = 'Jadwal kerja (attendance_schedules) periode ini belum tersedia.';
        }
        if ($records->isEmpty()) {
            $missingReasons[] = 'Catatan kehadiran (attendance_records) periode ini belum tersedia.';
        }

        if ($missingReasons !== []) {
            $emptyIndicators = [];
            foreach ($weights as $code => $meta) {
                $emptyIndicators[$code] = [
                    'code' => $code,
                    'name' => $meta['name'],
                    'weight_pct' => $meta['weight'],
                    'score' => null,
                    'weighted_score' => null,
                    'detail' => 'Menunggu kelengkapan data operasional HRD.',
                ];
            }

            return [
                'is_complete' => false,
                'status' => 'PENDING ASSESSMENT',
                'total_score' => null,
                'missing_reasons' => $missingReasons,
                'indicators' => $emptyIndicators,
                'metrics' => [
                    'scheduled_working_days' => $schedules->count(),
                    'attendance_records_count' => $records->count(),
                ],
                'profile_code' => $profile?->code,
            ];
        }

        // Build lookup of approved excused leave dates to guarantee zero penalty
        $excusedDates = [];
        foreach ($approvedExcusedLeaves as $leave) {
            $cursor = $leave->start_date->copy()->max($start);
            $limit = $leave->end_date->copy()->min($end);
            while ($cursor->lte($limit)) {
                $excusedDates[$cursor->toDateString()] = true;
                $cursor->addDay();
            }
        }

        $scheduledWorkingDays = $schedules->count();
        $presentOnTimeDays = 0;
        $lateDays = 0;
        $excusedDays = 0;
        $sickVerifiedDays = 0;
        $unexcusedAbsentDays = 0;
        $totalLateMinutes = 0;
        $expectedAttendedMinutes = 0;
        $compliantWorkedMinutes = 0;

        foreach ($schedules as $dateKey => $schedule) {
            /** @var AttendanceRecord|null $rec */
            $rec = $records->get($dateKey);

            if ($rec) {
                if ($rec->status === AttendanceStatus::PRESENT) {
                    $presentOnTimeDays++;
                    $expectedAttendedMinutes += $schedule->scheduled_minutes;
                    $compliantWorkedMinutes += min($rec->actual_work_minutes, $schedule->scheduled_minutes);
                } elseif ($rec->status === AttendanceStatus::LATE) {
                    $lateDays++;
                    $totalLateMinutes += $rec->late_minutes;
                    $expectedAttendedMinutes += $schedule->scheduled_minutes;
                    $compliantWorkedMinutes += min($rec->actual_work_minutes, $schedule->scheduled_minutes);
                } elseif ($rec->status === AttendanceStatus::SICK_VERIFIED) {
                    $sickVerifiedDays++;
                } elseif ($rec->status === AttendanceStatus::EXCUSED_LEAVE || $rec->status === AttendanceStatus::HOLIDAY) {
                    $excusedDays++;
                } elseif ($rec->status === AttendanceStatus::UNEXCUSED_ABSENT) {
                    if (isset($excusedDates[$dateKey])) {
                        $excusedDays++;
                    } else {
                        $unexcusedAbsentDays++;
                        // Unexcused absence counts as 0 worked minutes against required scheduled hours
                        $expectedAttendedMinutes += $schedule->scheduled_minutes;
                    }
                }
            } elseif (isset($excusedDates[$dateKey])) {
                $excusedDays++;
            }
        }

        $attendedDays = $presentOnTimeDays + $lateDays;
        $totalExcusedDays = $excusedDays + $sickVerifiedDays;
        $requiredNonExcusedDays = $attendedDays + $unexcusedAbsentDays;

        // 1. Attendance (25%): Progressive Alpha penalty (official leaves & verified sick = 0 penalty)
        // 0 Alpha=100, 1=85, 2=65, 3=45, 4=25, >=5=0 (bounded above by linear ratio for short windows)
        $nonAlphaDays = max(0, $scheduledWorkingDays - $unexcusedAbsentDays);
        $linearAttendance = $this->percentage((string) $nonAlphaDays, (string) $scheduledWorkingDays);
        $progressiveAttendance = match (true) {
            $unexcusedAbsentDays <= 0 => '100.00',
            $unexcusedAbsentDays === 1 => '85.00',
            $unexcusedAbsentDays === 2 => '65.00',
            $unexcusedAbsentDays === 3 => '45.00',
            $unexcusedAbsentDays === 4 => '25.00',
            default => '0.00',
        };
        $attendanceScore = bccomp($progressiveAttendance, $linearAttendance, 2) <= 0
            ? $progressiveAttendance
            : $linearAttendance;

        // 2. Punctuality (20%): On-time attended days / required non-excused days (Alpha hurts punctuality; excused leave = 0 penalty)
        if ($requiredNonExcusedDays > 0) {
            $punctualityScore = $this->percentage((string) $presentOnTimeDays, (string) $requiredNonExcusedDays);
        } else {
            $punctualityScore = $totalExcusedDays > 0 ? '100.00' : '0.00';
        }

        // 3 & 4. Disciplinary Record (20%) & Company Regulation Compliance (10%)
        // Only ACTIVE official letters overlapping [start, end] apply; expired or revoked letters = 0 penalty!
        $allDisciplinary = DisciplinaryRecord::query()
            ->where('employee_id', $employee->id)
            ->where('status', DisciplinaryStatus::ACTIVE->value)
            ->get();

        $effectiveDisciplinary = $allDisciplinary->filter(
            static fn (DisciplinaryRecord $d): bool => $d->isEffectiveDuring($start, $end)
        );

        $spPenaltyTotal = '0.00';
        $regPenaltyTotal = '0.00';
        $activeSpLetters = [];

        foreach ($effectiveDisciplinary as $disc) {
            $spPenaltyTotal = bcadd($spPenaltyTotal, $disc->letter_type->disciplinaryPenalty(), 2);
            $regPenaltyTotal = bcadd($regPenaltyTotal, $disc->letter_type->regulationPenalty(), 2);
            $activeSpLetters[] = "{$disc->letter_type->label()} ({$disc->letter_number})";
        }

        $disciplinaryScore = $this->clampScore(bcsub('100.00', $spPenaltyTotal, 2));
        $regulationScore = $this->clampScore(bcsub('100.00', $regPenaltyTotal, 2));

        // 5. Training Completion (10%): Mandatory trainings scheduled in period (excluding excused)
        $mandatoryTrainings = TrainingRecord::query()
            ->where('employee_id', $employee->id)
            ->where('is_mandatory', true)
            ->whereDate('scheduled_date', '>=', $start->toDateString())
            ->whereDate('scheduled_date', '<=', $end->toDateString())
            ->where('completion_status', '!=', TrainingCompletionStatus::EXCUSED->value)
            ->get();

        $mandatoryTotal = $mandatoryTrainings->count();
        $mandatoryCompleted = $mandatoryTrainings
            ->where('completion_status', TrainingCompletionStatus::COMPLETED)
            ->count();

        $trainingScore = $mandatoryTotal > 0
            ? $this->percentage((string) $mandatoryCompleted, (string) $mandatoryTotal)
            : '100.00';

        // 6. Administrative Compliance (5%): Core required employee documents (KTP, KK, Ijazah, Kontrak/SK)
        $docTypes = $employee->documents()->pluck('document_type')->map(static fn ($t) => $t instanceof DocumentType ? $t->value : (string) $t)->unique()->all();
        $hasContractProof = in_array(DocumentType::PKWT->value, $docTypes, true)
            || in_array(DocumentType::SK_PENGANGKATAN->value, $docTypes, true)
            || $employee->contracts()->exists();

        $coreDocsFulfilled = 0;
        if (in_array(DocumentType::KTP->value, $docTypes, true)) {
            $coreDocsFulfilled++;
        }
        if (in_array(DocumentType::KK->value, $docTypes, true)) {
            $coreDocsFulfilled++;
        }
        if (in_array(DocumentType::IJAZAH->value, $docTypes, true)) {
            $coreDocsFulfilled++;
        }
        if ($hasContractProof) {
            $coreDocsFulfilled++;
        }

        $adminScore = $this->percentage((string) $coreDocsFulfilled, '4');

        // 7. Working Hour Compliance (10%): Compliant worked minutes / expected minutes on attended days
        if ($expectedAttendedMinutes > 0) {
            $workHourScore = $this->clampScore($this->percentage((string) $compliantWorkedMinutes, (string) $expectedAttendedMinutes));
        } else {
            $workHourScore = $totalExcusedDays > 0 ? '100.00' : '0.00';
        }

        // Assemble indicator breakdown and weighted total using bcmath
        $scoresMap = [
            'HRD-ATT' => [
                'score' => $attendanceScore,
                'detail' => "{$nonAlphaDays}/{$scheduledWorkingDays} hari kerja efektif (Alpha: {$unexcusedAbsentDays} [penalti progresif], Cuti/Sakit Sah: {$totalExcusedDays} tanpa penalti)",
            ],
            'HRD-PNC' => [
                'score' => $punctualityScore,
                'detail' => "{$presentOnTimeDays}/{$requiredNonExcusedDays} hari kerja wajib tepat waktu (Terlambat: {$lateDays}h / {$totalLateMinutes}m, Alpha: {$unexcusedAbsentDays}h)",
            ],
            'HRD-DSP' => [
                'score' => $disciplinaryScore,
                'detail' => $activeSpLetters === []
                    ? 'Tidak ada SP resmi aktif pada periode ini'
                    : 'SP aktif: '.implode(', ', $activeSpLetters)." (Penalti -{$spPenaltyTotal})",
            ],
            'HRD-REG' => [
                'score' => $regulationScore,
                'detail' => bccomp($regPenaltyTotal, '0.00', 2) === 0
                    ? 'Patuh penuh terhadap Peraturan Perusahaan'
                    : "Potongan pelanggaran peraturan aktif (-{$regPenaltyTotal})",
            ],
            'HRD-TRN' => [
                'score' => $trainingScore,
                'detail' => $mandatoryTotal > 0
                    ? "{$mandatoryCompleted}/{$mandatoryTotal} pelatihan wajib terselesaikan"
                    : 'Tidak ada pelatihan wajib terjadwal pada periode ini',
            ],
            'HRD-ADM' => [
                'score' => $adminScore,
                'detail' => "{$coreDocsFulfilled}/4 berkas administrasi inti terpenuhi (KTP, KK, Ijazah, Kontrak/SK)",
            ],
            'HRD-WHC' => [
                'score' => $workHourScore,
                'detail' => "{$compliantWorkedMinutes}/{$expectedAttendedMinutes} menit kerja efektif terpenuhi",
            ],
        ];

        $indicatorResults = [];
        $weightedSum = '0.0000';
        $weightTotal = '0.00';

        foreach ($weights as $code => $meta) {
            $rawScore = $scoresMap[$code]['score'] ?? '100.00';
            $wPct = $meta['weight'];
            $contribution = bcdiv(bcmul($rawScore, $wPct, 4), '100', 4);
            $weightedSum = bcadd($weightedSum, $contribution, 4);
            $weightTotal = bcadd($weightTotal, $wPct, 2);

            $indicatorResults[$code] = [
                'code' => $code,
                'name' => $meta['name'],
                'weight_pct' => $wPct,
                'score' => $this->round2($rawScore),
                'weighted_score' => $this->round2($contribution),
                'detail' => $scoresMap[$code]['detail'] ?? '-',
            ];
        }

        // Normalize safely if admin customized HRD indicator weights slightly away from 100
        $finalTotal = bccomp($weightTotal, '0.00', 2) > 0 && bccomp($weightTotal, '100.00', 2) !== 0
            ? bcdiv(bcmul($weightedSum, '100', 4), $weightTotal, 4)
            : $weightedSum;

        $uncappedScore = $this->round2($this->clampScore($finalTotal));

        // Automatic Alpha Score Cap (prevents high-absence employees from receiving inflated HRD scores)
        $alphaScoreCap = match (true) {
            $unexcusedAbsentDays >= 5 => '55.00',
            $unexcusedAbsentDays === 4 => '68.00',
            $unexcusedAbsentDays === 3 => '75.00',
            default => null,
        };

        $alphaCapApplied = $alphaScoreCap !== null && bccomp($uncappedScore, $alphaScoreCap, 2) > 0;
        $cappedFinalScore = $alphaCapApplied ? $alphaScoreCap : $uncappedScore;

        return [
            'is_complete' => true,
            'status' => 'COMPLETE',
            'total_score' => $cappedFinalScore,
            'missing_reasons' => [],
            'indicators' => $indicatorResults,
            'metrics' => [
                'scheduled_working_days' => $scheduledWorkingDays,
                'attended_days' => $attendedDays,
                'present_on_time_days' => $presentOnTimeDays,
                'late_days' => $lateDays,
                'total_late_minutes' => $totalLateMinutes,
                'excused_leave_days' => $excusedDays,
                'sick_verified_days' => $sickVerifiedDays,
                'unexcused_absent_days' => $unexcusedAbsentDays,
                'active_disciplinary_count' => $effectiveDisciplinary->count(),
                'mandatory_trainings_total' => $mandatoryTotal,
                'mandatory_trainings_completed' => $mandatoryCompleted,
                'core_documents_fulfilled' => $coreDocsFulfilled,
                'expected_attended_minutes' => $expectedAttendedMinutes,
                'compliant_worked_minutes' => $compliantWorkedMinutes,
                'uncapped_total_score' => $uncappedScore,
                'alpha_score_cap' => $alphaScoreCap,
                'alpha_score_cap_applied' => $alphaCapApplied,
            ],
            'profile_code' => $profile?->code,
        ];
    }

    /**
     * @return array<string, array{name: string, weight: string}>
     */
    private function resolveIndicatorWeights(?int $profileId): array
    {
        $weights = self::DEFAULT_WEIGHTS;

        if (! $profileId) {
            return $weights;
        }

        $configured = \App\Modules\Kpi\Models\AssessmentIndicator::query()
            ->where('assessment_profile_id', $profileId)
            ->where('source_module', AssessmentSource::HRD->value)
            ->where('is_active', true)
            ->get();

        foreach ($configured as $ind) {
            if (isset($weights[$ind->code])) {
                $weights[$ind->code] = [
                    'name' => $ind->name,
                    'weight' => number_format((float) $ind->weight_pct, 2, '.', ''),
                ];
            }
        }

        return $weights;
    }

    private function percentage(string $numerator, string $denominator): string
    {
        if (bccomp($denominator, '0', 4) <= 0) {
            return '0.00';
        }

        $raw = bcdiv(bcmul($numerator, '100', 6), $denominator, 6);

        return $this->round2($raw);
    }

    private function clampScore(string $value): string
    {
        if (bccomp($value, '0.00', 4) < 0) {
            return '0.00';
        }
        if (bccomp($value, '100.00', 4) > 0) {
            return '100.00';
        }

        return $value;
    }

    private function round2(string $value): string
    {
        // Exact half-up rounding via bcadd
        $sign = str_starts_with($value, '-') ? -1 : 1;
        $abs = ltrim($value, '-');
        $rounded = bcadd($abs, '0.005', 2);

        return ($sign < 0 && bccomp($rounded, '0.00', 2) !== 0) ? '-'.$rounded : $rounded;
    }
}
