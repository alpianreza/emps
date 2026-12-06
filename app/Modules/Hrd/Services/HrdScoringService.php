<?php

namespace App\Modules\Hrd\Services;

use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\AttendanceSchedule;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Kpi\Enums\AssessmentSource;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\Kpi\Models\AssessmentIndicator;
use App\Modules\Kpi\Services\KpiConfigurationService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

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
     * strictly from operational records using exact decimal arithmetic (bcmath), matching the Rust runtime
     * engine (`rust/app/src/hrd/scoring.rs`) 1:1.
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
        $startStr = $start->toDateString();
        $endStr = $end->toDateString();

        // Historical assignment & KPI profile effective at period end
        $assignment = $employee->assignmentAt($end);
        $departmentIdAtPeriod = (int) ($assignment['department_id'] ?? $employee->department_id);
        $profile = $this->kpiConfigurationService->resolveProfileForEmployeeAt($employee, $end);
        $resolvedInds = $this->resolveIndicatorConfig($profile?->id, $endStr);
        $weights = $resolvedInds['weights'];
        $dspRule = $resolvedInds['dsp_rule'];
        $trnRule = $resolvedInds['trn_rule'];

        $joinDate = $employee->join_date ? Carbon::parse($employee->join_date)->startOfDay() : null;
        $effectiveScheduleStart = ($joinDate && $joinDate->gt($start)) ? $joinDate->toDateString() : $startStr;

        // Fetch operational HRD records in [max(start, join_date), end] so pre-join dates never pollute denominator
        $schedules = AttendanceSchedule::query()
            ->where('employee_id', $employee->id)
            ->where('is_working_day', true)
            ->whereDate('work_date', '>=', $effectiveScheduleStart)
            ->whereDate('work_date', '<=', $endStr)
            ->get()
            ->keyBy(static fn (AttendanceSchedule $s): string => $s->work_date->toDateString());

        $records = AttendanceRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '>=', $effectiveScheduleStart)
            ->whereDate('attendance_date', '<=', $endStr)
            ->get()
            ->keyBy(static fn (AttendanceRecord $r): string => $r->attendance_date->toDateString());

        $approvedExcusedLeaves = LeaveRecord::query()
            ->where('employee_id', $employee->id)
            ->where('approval_status', LeaveApprovalStatus::APPROVED->value)
            ->where('is_excused', true)
            ->whereDate('start_date', '<=', $endStr)
            ->whereDate('end_date', '>=', $startStr)
            ->get();

        // Data completeness check (missing data != 0)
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

        // Daily production line target attainment in [start, end] (exempts early leave on target-met days)
        $targetMetDates = DB::table('line_production_records')
            ->selectRaw("TO_CHAR(record_date, 'YYYY-MM-DD') AS r_date")
            ->where('department_id', $departmentIdAtPeriod)
            ->whereDate('record_date', '>=', $startStr)
            ->whereDate('record_date', '<=', $endStr)
            ->groupBy('record_date')
            ->havingRaw('COALESCE(SUM(target_output), 0) > 0 AND COALESCE(SUM(actual_output), 0) >= COALESCE(SUM(target_output), 0)')
            ->pluck('r_date')
            ->flip()
            ->all();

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
        $totalEarlyLeaveMinutes = 0;
        $targetExemptDays = 0;
        $expectedAttendedMinutes = 0;
        $compliantWorkedMinutes = 0;

        foreach ($schedules as $dateKey => $schedule) {
            /** @var AttendanceRecord|null $rec */
            $rec = $records->get($dateKey);

            if ($rec) {
                if ($rec->status === AttendanceStatus::PRESENT || $rec->status === AttendanceStatus::LATE) {
                    if ($rec->status === AttendanceStatus::LATE) {
                        $lateDays++;
                        $effLate = max(0, (int) $rec->late_minutes);
                        $totalLateMinutes += $effLate;
                    } else {
                        $presentOnTimeDays++;
                        $effLate = 0;
                    }

                    $schedMins = (int) $schedule->scheduled_minutes;
                    $expectedAttendedMinutes += $schedMins;

                    $rawEarly = max(0, (int) $rec->early_leave_minutes);
                    if ($rawEarly > 0 && isset($targetMetDates[$dateKey])) {
                        $targetExemptDays++;
                        $effEarly = 0;
                    } else {
                        $totalEarlyLeaveMinutes += $rawEarly;
                        $effEarly = $rawEarly;
                    }

                    $dayWorked = max(0, min($schedMins, $schedMins - $effLate - $effEarly));
                    $compliantWorkedMinutes += $dayWorked;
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
                        $expectedAttendedMinutes += (int) $schedule->scheduled_minutes;
                    }
                }
            } elseif (isset($excusedDates[$dateKey])) {
                $excusedDays++;
            }
        }

        $attendedDays = $presentOnTimeDays + $lateDays;
        $totalExcusedDays = $excusedDays + $sickVerifiedDays;
        $requiredNonExcusedDays = $attendedDays + $unexcusedAbsentDays;

        // 1. Attendance (25%): Progressive Alpha penalty bounded above by linear ratio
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

        // 2. Punctuality (20%): On-time attended days / required non-excused days
        if ($requiredNonExcusedDays > 0) {
            $punctualityScore = $this->percentage((string) $presentOnTimeDays, (string) $requiredNonExcusedDays);
        } else {
            $punctualityScore = $totalExcusedDays > 0 ? '100.00' : '0.00';
        }

        // 3 & 4. Disciplinary Record (20%) & Company Regulation Compliance (10%)
        // Lifetime verified letters ('active', 'expired') issued up to period_end; revoked/draft/cancelled excluded
        $effectiveDisciplinary = DisciplinaryRecord::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', [DisciplinaryStatus::ACTIVE->value, DisciplinaryStatus::EXPIRED->value])
            ->whereDate('issued_date', '<=', $endStr)
            ->orderBy('issued_date')
            ->orderBy('id')
            ->get();

        $spPenaltyTotal = '0.00';
        $regPenaltyTotal = '0.00';
        $counts = ['coaching' => 0, 'sp1' => 0, 'sp2' => 0, 'sp3' => 0, 'suspension' => 0, 'reg' => 0];
        $spNumbers = [];
        $regNumbers = [];

        foreach ($effectiveDisciplinary as $disc) {
            $lt = $disc->letter_type;
            $dspPen = match ($lt) {
                DisciplinaryLetterType::COACHING => $dspRule['coaching'],
                DisciplinaryLetterType::SP1 => $dspRule['sp1'],
                DisciplinaryLetterType::SP2 => $dspRule['sp2'],
                DisciplinaryLetterType::SP3 => $dspRule['sp3'],
                DisciplinaryLetterType::SUSPENSION => $dspRule['suspension'],
                DisciplinaryLetterType::REGULATION_VIOLATION => '0.00',
            };
            $regPen = $lt->regulationPenalty();

            $spPenaltyTotal = bcadd($spPenaltyTotal, $dspPen, 2);
            $regPenaltyTotal = bcadd($regPenaltyTotal, $regPen, 2);

            if (bccomp($dspPen, '0.00', 2) > 0) {
                $spNumbers[] = $disc->letter_number;
            }
            if (bccomp($regPen, '0.00', 2) > 0) {
                $regNumbers[] = $disc->letter_number;
            }

            match ($lt) {
                DisciplinaryLetterType::COACHING => $counts['coaching']++,
                DisciplinaryLetterType::SP1 => $counts['sp1']++,
                DisciplinaryLetterType::SP2 => $counts['sp2']++,
                DisciplinaryLetterType::SP3 => $counts['sp3']++,
                DisciplinaryLetterType::SUSPENSION => $counts['suspension']++,
                DisciplinaryLetterType::REGULATION_VIOLATION => $counts['reg']++,
            };
        }

        $spSummaryParts = array_values(array_filter([
            $counts['coaching'] > 0 ? "Coaching {$counts['coaching']}x" : null,
            $counts['sp1'] > 0 ? "SP1 {$counts['sp1']}x" : null,
            $counts['sp2'] > 0 ? "SP2 {$counts['sp2']}x" : null,
            $counts['sp3'] > 0 ? "SP3 {$counts['sp3']}x" : null,
            $counts['suspension'] > 0 ? "Skorsing {$counts['suspension']}x" : null,
        ]));
        $regSummaryParts = array_values(array_filter([
            $counts['sp1'] > 0 ? "SP1 {$counts['sp1']}x" : null,
            $counts['sp2'] > 0 ? "SP2 {$counts['sp2']}x" : null,
            $counts['sp3'] > 0 ? "SP3 {$counts['sp3']}x" : null,
            $counts['suspension'] > 0 ? "Skorsing {$counts['suspension']}x" : null,
            $counts['reg'] > 0 ? "Pelanggaran PP {$counts['reg']}x" : null,
        ]));

        $disciplinaryScore = $this->clampScore(bcsub('100.00', $spPenaltyTotal, 2));
        $regulationScore = $this->clampScore(bcsub('100.00', $regPenaltyTotal, 2));

        // 5. Training Completion (10%): Lifetime 3-tier weighted training up to period_end
        $trainings = TrainingRecord::query()
            ->where('employee_id', $employee->id)
            ->whereDate('scheduled_date', '<=', $endStr)
            ->where('completion_status', '!=', TrainingCompletionStatus::EXCUSED->value)
            ->get();

        $trnSummary = $this->computeThreeTierTrainingScore($trainings, $end, $trnRule);
        $trainingScore = $trnSummary['score'];

        // 6. Administrative Compliance (5%): Valid non-expired core documents (KTP, KK, Ijazah, Kontrak/SK)
        $docTypes = $employee->documents()
            ->where(static function ($q) use ($endStr): void {
                $q->whereNull('issued_date')->orWhereDate('issued_date', '<=', $endStr);
            })
            ->where(static function ($q) use ($endStr): void {
                $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $endStr);
            })
            ->pluck('document_type')
            ->map(static fn ($t) => $t instanceof DocumentType ? $t->value : (string) $t)
            ->unique()
            ->all();

        $hasValidContract = $employee->contracts()
            ->whereIn('status', ['active', 'completed'])
            ->whereDate('start_date', '<=', $endStr)
            ->where(static function ($q) use ($startStr): void {
                $q->whereNull('end_date')->orWhereDate('end_date', '>=', $startStr);
            })
            ->exists();

        $hasContractProof = in_array(DocumentType::PKWT->value, $docTypes, true)
            || in_array(DocumentType::SK_PENGANGKATAN->value, $docTypes, true)
            || $hasValidContract;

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

        // 7. Working Hour Compliance (10%)
        if ($expectedAttendedMinutes > 0) {
            $workHourScore = $this->clampScore($this->percentage((string) $compliantWorkedMinutes, (string) $expectedAttendedMinutes));
        } else {
            $workHourScore = $totalExcusedDays > 0 ? '100.00' : '0.00';
        }

        $whcNotes = [];
        if ($totalLateMinutes > 0) {
            $whcNotes[] = "terlambat -{$totalLateMinutes}m";
        }
        if ($totalEarlyLeaveMinutes > 0) {
            $whcNotes[] = "pulang cepat -{$totalEarlyLeaveMinutes}m";
        }
        if ($targetExemptDays > 0) {
            $whcNotes[] = "{$targetExemptDays}h pulang cepat target line tercapai (tidak dipotong)";
        }
        $whcSuffix = $whcNotes === [] ? '' : ' ('.implode(', ', $whcNotes).')';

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
                'detail' => $spSummaryParts === []
                    ? 'Tidak ada catatan SP selama masa kerja'
                    : 'Riwayat SP semasa kerja: '.implode(', ', $spSummaryParts).' ['.implode(', ', $spNumbers)."] · Pengurangan -{$spPenaltyTotal}",
            ],
            'HRD-REG' => [
                'score' => $regulationScore,
                'detail' => bccomp($regPenaltyTotal, '0.00', 2) === 0
                    ? 'Patuh penuh terhadap Peraturan Perusahaan'
                    : 'Pelanggaran peraturan: '.implode(', ', $regSummaryParts).' ['.implode(', ', $regNumbers)."] · Pengurangan -{$regPenaltyTotal}",
            ],
            'HRD-TRN' => [
                'score' => $trainingScore,
                'detail' => $trnSummary['detail'],
            ],
            'HRD-ADM' => [
                'score' => $adminScore,
                'detail' => "{$coreDocsFulfilled}/4 berkas administrasi inti terpenuhi (KTP, KK, Ijazah, Kontrak/SK)",
            ],
            'HRD-WHC' => [
                'score' => $workHourScore,
                'detail' => "{$compliantWorkedMinutes}/{$expectedAttendedMinutes} menit kerja efektif terpenuhi{$whcSuffix}",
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

        // Automatic Alpha Score Cap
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
                'mandatory_trainings_total' => $trnSummary['mandatory_total'],
                'mandatory_trainings_completed' => $trnSummary['mandatory_completed'],
                'certification_trainings_total' => $trnSummary['cert_total'],
                'certification_trainings_completed' => $trnSummary['cert_completed'],
                'routine_trainings_total' => $trnSummary['routine_total'],
                'routine_trainings_completed' => $trnSummary['routine_completed'],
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
     * @param  \Illuminate\Support\Collection<int, TrainingRecord>  $trainings
     * @param  array{cert_score: string, mandatory_score: string, routine_score: string, cert_weight: int, mandatory_weight: int, routine_weight: int}  $cfg
     * @return array{score: string, cert_total: int, cert_completed: int, mandatory_total: int, mandatory_completed: int, routine_total: int, routine_completed: int, detail: string}
     */
    private function computeThreeTierTrainingScore($trainings, Carbon $periodEnd, array $cfg): array
    {
        if ($trainings->isEmpty()) {
            return [
                'score' => '100.00',
                'cert_total' => 0,
                'cert_completed' => 0,
                'mandatory_total' => 0,
                'mandatory_completed' => 0,
                'routine_total' => 0,
                'routine_completed' => 0,
                'detail' => 'Tidak ada pelatihan terjadwal pada periode ini',
            ];
        }

        $certTotal = 0;
        $certCompleted = 0;
        $certEarnedSum = '0.00';
        $mandatoryTotal = 0;
        $mandatoryCompleted = 0;
        $routineTotal = 0;
        $routineCompleted = 0;
        $totalWeight = 0;
        $completedWeight = 0;

        foreach ($trainings as $t) {
            $tierRaw = strtolower(trim((string) ($t->training_tier ?? '')));
            $tier = match ($tierRaw) {
                'certification', 'sertifikasi', 'post_test' => 'certification',
                'mandatory', 'drill', 'wajib' => 'mandatory',
                'routine', 'rutin' => 'routine',
                default => $t->is_mandatory ? 'mandatory' : 'routine',
            };

            $statusVal = $t->completion_status instanceof TrainingCompletionStatus
                ? $t->completion_status->value
                : (string) $t->completion_status;
            $completedDate = $t->completed_date ? Carbon::parse($t->completed_date)->startOfDay() : null;
            $completed = $statusVal === TrainingCompletionStatus::COMPLETED->value
                && ($completedDate === null || $completedDate->lte($periodEnd));

            if ($tier === 'certification') {
                $certTotal++;
                if ($completed) {
                    $certCompleted++;
                    if ($t->score !== null && trim((string) $t->score) !== '') {
                        $sc = $this->clampScore($this->round2((string) $t->score));
                        $earned = bccomp($sc, $cfg['cert_score'], 2) <= 0 ? $sc : $cfg['cert_score'];
                    } else {
                        $earned = $cfg['cert_score'];
                    }
                    $certEarnedSum = bcadd($certEarnedSum, $earned, 2);
                }
                $w = $cfg['cert_weight'];
            } elseif ($tier === 'mandatory') {
                $mandatoryTotal++;
                if ($completed) {
                    $mandatoryCompleted++;
                }
                $w = $cfg['mandatory_weight'];
            } else {
                $routineTotal++;
                if ($completed) {
                    $routineCompleted++;
                }
                $w = $cfg['routine_weight'];
            }

            $totalWeight += $w;
            if ($completed) {
                $completedWeight += $w;
            }
        }

        $bestBase = '0.00';
        if ($certCompleted > 0) {
            $avgCert = $this->round2(bcdiv($certEarnedSum, (string) $certCompleted, 4));
            if (bccomp($avgCert, $bestBase, 2) > 0) {
                $bestBase = $avgCert;
            }
        }
        if ($mandatoryCompleted > 0 && bccomp($cfg['mandatory_score'], $bestBase, 2) > 0) {
            $bestBase = $cfg['mandatory_score'];
        }
        if ($routineCompleted > 0 && bccomp($cfg['routine_score'], $bestBase, 2) > 0) {
            $bestBase = $cfg['routine_score'];
        }

        if ($totalWeight > 0 && $completedWeight > 0) {
            $raw = bcdiv(bcmul($bestBase, (string) $completedWeight, 4), (string) $totalWeight, 4);
            $score = $this->clampScore($this->round2($raw));
        } else {
            $score = '0.00';
        }

        $parts = array_values(array_filter([
            $certTotal > 0 ? "Sertifikasi/Post-Test {$certCompleted}/{$certTotal} (Tinggi)" : null,
            $mandatoryTotal > 0 ? "Wajib/Drill {$mandatoryCompleted}/{$mandatoryTotal} (Sedang)" : null,
            $routineTotal > 0 ? "Rutin {$routineCompleted}/{$routineTotal} (Kecil)" : null,
        ]));

        return [
            'score' => $score,
            'cert_total' => $certTotal,
            'cert_completed' => $certCompleted,
            'mandatory_total' => $mandatoryTotal,
            'mandatory_completed' => $mandatoryCompleted,
            'routine_total' => $routineTotal,
            'routine_completed' => $routineCompleted,
            'detail' => implode(', ', $parts)." · Bobot selesai {$completedWeight}/{$totalWeight} (Berlaku selamanya)",
        ];
    }

    /**
     * @return array{
     *   weights: array<string, array{name: string, weight: string}>,
     *   dsp_rule: array{coaching: string, sp1: string, sp2: string, sp3: string, suspension: string},
     *   trn_rule: array{cert_score: string, mandatory_score: string, routine_score: string, cert_weight: int, mandatory_weight: int, routine_weight: int}
     * }
     */
    private function resolveIndicatorConfig(?int $profileId, string $endStr): array
    {
        $weights = self::DEFAULT_WEIGHTS;
        $dspRule = [
            'coaching' => DisciplinaryLetterType::COACHING->disciplinaryPenalty(),
            'sp1' => DisciplinaryLetterType::SP1->disciplinaryPenalty(),
            'sp2' => DisciplinaryLetterType::SP2->disciplinaryPenalty(),
            'sp3' => DisciplinaryLetterType::SP3->disciplinaryPenalty(),
            'suspension' => DisciplinaryLetterType::SUSPENSION->disciplinaryPenalty(),
        ];
        $trnRule = [
            'cert_score' => '100.00',
            'mandatory_score' => '80.00',
            'routine_score' => '60.00',
            'cert_weight' => 3,
            'mandatory_weight' => 2,
            'routine_weight' => 1,
        ];

        if (! $profileId) {
            return ['weights' => $weights, 'dsp_rule' => $dspRule, 'trn_rule' => $trnRule];
        }

        $configured = AssessmentIndicator::query()
            ->where('assessment_profile_id', $profileId)
            ->where('source_module', AssessmentSource::HRD->value)
            ->where('is_active', true)
            ->whereDate('effective_date', '<=', $endStr)
            ->orderBy('id')
            ->get();

        foreach ($configured as $ind) {
            if (isset($weights[$ind->code])) {
                $weights[$ind->code] = [
                    'name' => $ind->name,
                    'weight' => number_format((float) $ind->weight_pct, 2, '.', ''),
                ];
            }

            if (strcasecmp($ind->code, 'HRD-DSP') === 0 || strcasecmp($ind->code, 'HRD-TRN') === 0) {
                $formula = AssessmentFormula::query()
                    ->where('assessment_indicator_id', $ind->id)
                    ->whereDate('effective_date', '<=', $endStr)
                    ->orderByDesc('effective_date')
                    ->orderByDesc('version')
                    ->first();

                $params = is_array($formula?->parameters_json) ? $formula->parameters_json : [];
                if (strcasecmp($ind->code, 'HRD-DSP') === 0) {
                    foreach (['coaching' => 'coaching_penalty', 'sp1' => 'sp1_penalty', 'sp2' => 'sp2_penalty', 'sp3' => 'sp3_penalty', 'suspension' => 'suspension_penalty'] as $k => $pKey) {
                        if (isset($params[$pKey]) && is_numeric($params[$pKey])) {
                            $dspRule[$k] = $this->clampScore(number_format((float) $params[$pKey], 2, '.', ''));
                        }
                    }
                } else {
                    foreach (['cert_score' => 'certification_score', 'mandatory_score' => 'mandatory_score', 'routine_score' => 'routine_score'] as $k => $pKey) {
                        if (isset($params[$pKey]) && is_numeric($params[$pKey])) {
                            $val = $this->clampScore(number_format((float) $params[$pKey], 2, '.', ''));
                            $trnRule[$k] = bccomp($val, '1.00', 2) < 0 ? '1.00' : $val;
                        }
                    }
                    foreach (['cert_weight' => 'certification_weight', 'mandatory_weight' => 'mandatory_weight', 'routine_weight' => 'routine_weight'] as $k => $pKey) {
                        if (isset($params[$pKey]) && is_numeric($params[$pKey])) {
                            $trnRule[$k] = max(1, min(10, (int) $params[$pKey]));
                        }
                    }
                }
            }
        }

        return ['weights' => $weights, 'dsp_rule' => $dspRule, 'trn_rule' => $trnRule];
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
