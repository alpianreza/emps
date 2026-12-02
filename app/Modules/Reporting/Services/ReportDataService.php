<?php

namespace App\Modules\Reporting\Services;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\FiveS\Models\FiveSAudit;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Historical\Models\EmployeePerformanceHistory;
use App\Modules\Historical\Services\HistoricalPerformanceService;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryStatus;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hse\Enums\AttributionScope;
use App\Modules\Hse\Enums\ViolationStatus;
use App\Modules\Hse\Models\SafetyInspection;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Ie\Models\EmployeeSkill;
use App\Modules\Kpi\Models\AssessmentFormula;
use App\Modules\PermanentEmployment\Enums\ScoreCategory;
use App\Modules\PermanentEmployment\Models\PermanentRecommendation;
use App\Modules\PermanentEmployment\Services\EmployeeRankingService;
use App\Modules\Production\Models\DowntimeRecord;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Qc\Models\DefectRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use Illuminate\Support\Facades\Auth;

class ReportDataService
{
    public function __construct(
        private readonly EmployeeDossierService $dossierService,
        private readonly EmployeeRankingService $rankingService,
        private readonly HistoricalPerformanceService $historicalService,
    ) {}

    public function logoDataUri(): ?string
    {
        $path = public_path('images/logo-yhs-full.png');
        if (! is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($raw);
    }

    /**
     * Build standard transparent audit metadata included in EVERY PDF & Excel export.
     *
     * @return array{
     *   company_name: string,
     *   report_title: string,
     *   report_code: string,
     *   period_label: string,
     *   data_sources: string,
     *   snapshot_reference: string,
     *   formula_versions: string,
     *   generated_at: string,
     *   generated_by: string,
     *   logo_data_uri: ?string
     * }
     */
    public function buildMetadata(
        string $reportCode,
        string $reportTitle,
        string $dataSources,
        ?AssessmentPeriod $period = null,
        ?string $customSnapshotRef = null,
        ?string $customFormulaSummary = null,
    ): array {
        $companyName = (string) SystemSetting::getValue('company_name', 'PT YoungHyun Star');
        $user = Auth::user();
        $generatedBy = $user ? "{$user->name} ({$user->primaryRoleName()})" : 'Sistem EPMS';

        $periodLabel = $period
            ? "{$period->code} — {$period->name} ({$period->start_date->format('d M Y')} s/d {$period->end_date->format('d M Y')})"
            : 'Seluruh Periode Tercatat';

        $snapshotRef = $customSnapshotRef ?? $this->periodSnapshotSummary($period);
        $formulaSummary = $customFormulaSummary ?? $this->activeFormulaVersionSummary();

        return [
            'company_name' => $companyName,
            'report_title' => $reportTitle,
            'report_code' => $reportCode,
            'period_label' => $periodLabel,
            'data_sources' => $dataSources,
            'snapshot_reference' => $snapshotRef,
            'formula_versions' => $formulaSummary,
            'generated_at' => now()->format('d M Y, H:i:s').' WIB',
            'generated_by' => $generatedBy,
            'logo_data_uri' => $this->logoDataUri(),
        ];
    }

    /**
     * Report 1: Individual Employee Performance Dossier (PDF).
     *
     * @return array<string, mixed>
     */
    public function buildEmployeeDossierReport(Employee $employee, ?AssessmentPeriod $period = null): array
    {
        $dossier = $this->dossierService->build($employee, $period);
        $snapshot = $dossier['latest_snapshot'];

        $snapshotRef = $snapshot
            ? sprintf(
                'Snapshot v%d | SHA-256: %s (%s)',
                $snapshot->version_number,
                substr($snapshot->snapshot_hash, 0, 24).'...',
                $dossier['snapshot_integrity_ok'] ? 'TERVERIFIKASI UTUH' : 'PERLU AUDIT'
            )
            : 'Belum ada snapshot COMPLETE untuk periode ini';

        $formulaVersions = $snapshot && ! empty($snapshot->formula_versions_json)
            ? 'Snapshot Formula Terkunci ('.count($snapshot->formula_versions_json).' sumber terverifikasi)'
            : $this->activeFormulaVersionSummary();

        return [
            'metadata' => $this->buildMetadata(
                'RPT-01-DOSSIER',
                'Dossier Kinerja & Rekomendasi Karyawan — '.$employee->full_name,
                'Master Karyawan, Histori Mutasi, Kontrak, HRD, Produksi SMV, QC, IE Skill Matrix, HSE, Audit 5R, Snapshot Skor, Histori Multi-Tahun, Rekomendasi PKWTT',
                $dossier['period'],
                $snapshotRef,
                $formulaVersions
            ),
            'dossier' => $dossier,
        ];
    }

    /**
     * Report 2: Monthly / Period Scoring Summary (PDF & Excel).
     *
     * @return array<string, mixed>
     */
    public function buildPeriodScoringReport(AssessmentPeriod $period, ?int $departmentId = null): array
    {
        $results = AssessmentResult::query()
            ->with(['employee', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod', 'profile', 'latestSnapshot'])
            ->where('assessment_period_id', $period->id)
            ->when($departmentId, fn ($q) => $q->where('department_id_at_period', $departmentId))
            ->orderByRaw("CASE WHEN completeness_status = 'complete' THEN 0 ELSE 1 END")
            ->orderByDesc('final_score')
            ->get();

        $completeCount = 0;
        $pendingCount = 0;
        $sumScore = '0.0000';

        $rows = [];
        foreach ($results as $res) {
            $isComplete = $res->completeness_status === CompletenessStatus::COMPLETE && $res->final_score !== null;
            if ($isComplete) {
                $completeCount++;
                $sumScore = bcadd($sumScore, number_format((float) $res->final_score, 4, '.', ''), 4);
            } else {
                $pendingCount++;
            }

            $finalFormatted = $isComplete ? $res->formattedFinalScore() : null;
            $cat = ScoreCategory::fromScore($finalFormatted);

            $rows[] = [
                'nik' => $res->employee->employee_code,
                'name' => $res->employee->full_name,
                'department' => $res->departmentAtPeriod?->name ?? '—',
                'section' => $res->sectionAtPeriod?->name ?? '—',
                'position' => $res->positionAtPeriod?->name ?? '—',
                'profile_code' => $res->profile?->code ?? '—',
                'hrd_score' => $res->hrd_score !== null ? number_format((float) $res->hrd_score, 2, '.', '') : '—',
                'production_score' => $res->production_score !== null ? number_format((float) $res->production_score, 2, '.', '') : '—',
                'qc_score' => $res->qc_score !== null ? number_format((float) $res->qc_score, 2, '.', '') : '—',
                'ie_score' => $res->ie_score !== null ? number_format((float) $res->ie_score, 2, '.', '') : '—',
                'hse_score' => $res->hse_score !== null ? number_format((float) $res->hse_score, 2, '.', '') : '—',
                'five_s_score' => $res->five_s_score !== null ? number_format((float) $res->five_s_score, 2, '.', '') : '—',
                'final_score' => $finalFormatted ?? 'PENDING',
                'category' => $cat->shortLabel(),
                'status' => $isComplete ? 'COMPLETE' : 'PENDING ASSESSMENT',
                'missing_sources' => $this->formatMissingSources($res->missing_sources),
                'snapshot_hash' => $res->latestSnapshot ? substr($res->latestSnapshot->snapshot_hash, 0, 16) : '—',
            ];
        }

        $avgScore = $completeCount > 0 ? bcadd(bcdiv($sumScore, (string) $completeCount, 4), '0.005', 2) : null;

        return [
            'metadata' => $this->buildMetadata(
                'RPT-02-SCORING',
                'Ringkasan Skor Penilaian Periode ('.$period->code.')',
                'assessment_results, assessment_snapshots (SHA-256), assessment_profiles, 6 sumber operasional (HRD, Produksi SMV, QC, IE, HSE, 5R)',
                $period
            ),
            'summary' => [
                'total' => $results->count(),
                'complete' => $completeCount,
                'pending' => $pendingCount,
                'average_score' => $avgScore,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Report 3: Permanent Employment (PKWTT) Recommendation & Eligibility Pack (PDF & Excel).
     *
     * @return array<string, mixed>
     */
    public function buildPermanentRecommendationsReport(AssessmentPeriod $period, ?int $departmentId = null): array
    {
        $recs = PermanentRecommendation::query()
            ->with(['employee.department', 'employee.section', 'employee.position', 'decidedByUser'])
            ->where('assessment_period_id', $period->id)
            ->when($departmentId, fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', $departmentId)))
            ->orderByDesc('eligibility_passed')
            ->orderByDesc('cumulative_score')
            ->get();

        $rows = [];
        foreach ($recs as $rec) {
            $failedChecks = collect($rec->eligibility_checks_json ?? [])
                ->filter(static fn (array $c): bool => ! ($c['passed'] ?? false))
                ->pluck('label')
                ->implode('; ');

            $rows[] = [
                'nik' => $rec->employee->employee_code,
                'name' => $rec->employee->full_name,
                'department' => $rec->employee->department->name,
                'section' => $rec->employee->section?->name ?? '—',
                'position' => $rec->employee->position->name,
                'tenure_months' => $rec->tenure_months,
                'years_evaluated' => $rec->years_evaluated,
                'period_score' => $rec->latest_period_score !== null ? number_format((float) $rec->latest_period_score, 2, '.', '') : 'PENDING',
                'cumulative_score' => $rec->formattedCumulativeScore() ?? 'PENDING',
                'score_category' => $rec->score_category->label(),
                'eligibility_passed' => $rec->eligibility_passed ? 'LOLOS (6/6)' : 'BELUM MEMENUHI',
                'failed_reasons' => $failedChecks !== '' ? $failedChecks : 'Semua 6 kriteria terpenuhi',
                'system_recommendation' => $rec->system_recommendation->label(),
                'management_decision' => $rec->management_decision->label(),
                'decree_number' => $rec->decree_number ?? '—',
            ];
        }

        return [
            'metadata' => $this->buildMetadata(
                'RPT-03-PKWTT',
                'Paket Rekomendasi & Kelayakan Pengangkatan Karyawan Tetap (PKWTT)',
                'Rekomendasi Pengangkatan Tetap (PKWTT), Histori Kinerja Multi-Tahun, Hasil Penilaian Otomatis, Kontrak PKWT, Catatan SP & K3',
                $period
            ),
            'summary' => [
                'total' => $recs->count(),
                'eligible' => $recs->where('eligibility_passed', true)->count(),
                'blocked_incomplete' => $recs->where('is_data_complete', false)->count(),
                'approved' => $recs->filter(static fn ($r): bool => $r->management_decision->value === 'approved_permanent')->count(),
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Report 4: Peer-Group Employee Ranking Report (PDF & Excel).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildEmployeeRankingReport(AssessmentPeriod $period, array $filters = []): array
    {
        $ranking = $this->rankingService->rankPeers($period, $filters);

        $rows = [];
        foreach ($ranking['ranked'] as $item) {
            $rows[] = [
                'rank' => '#'.$item['rank'],
                'nik' => $item['employee']->employee_code,
                'name' => $item['employee']->full_name,
                'department' => $item['department_name'],
                'section' => $item['section_name'] ?? '—',
                'position' => $item['position_name'],
                'tenure' => $item['tenure_label'],
                'period_score' => $item['period_score'] ?? '—',
                'cumulative_score' => $item['cumulative_score'] ?? '—',
                'ranking_score' => $item['ranking_score'],
                'gap_to_average' => $item['gap_to_average'] !== null
                    ? (bccomp($item['gap_to_average'], '0', 2) >= 0 ? '+'.$item['gap_to_average'] : $item['gap_to_average'])
                    : '—',
                'percentile' => $item['percentile'] !== null ? $item['percentile'].'%' : '—',
                'category' => $item['score_category']->shortLabel(),
            ];
        }

        $pendingRows = [];
        foreach ($ranking['unranked_pending'] as $item) {
            $pendingRows[] = [
                'nik' => $item['employee']->employee_code,
                'name' => $item['employee']->full_name,
                'department' => $item['department_name'],
                'position' => $item['position_name'],
                'missing_sources' => $this->formatMissingSources($item['result']->missing_sources),
            ];
        }

        return [
            'metadata' => $this->buildMetadata(
                'RPT-04-RANKING',
                'Laporan Peringkat Karyawan per Kelompok Sejawat (Basis: '.($ranking['basis'] === 'period' ? 'Skor Periode' : 'Skor Kumulatif').')',
                'assessment_results, employee_performance_history, employee_movements (kelompok sejawat adil tanpa menyertakan status PENDING sebagai 0)',
                $period
            ),
            'summary' => [
                'basis' => $ranking['basis'],
                'peer_count' => $ranking['peer_count'],
                'pending_count' => $ranking['pending_count'],
                'peer_average' => $ranking['peer_average'],
                'top_score' => $ranking['top_score'],
            ],
            'rows' => $rows,
            'pending_rows' => $pendingRows,
        ];
    }

    /**
     * Report 5: Multi-Year Historical Performance Report (PDF & Excel).
     *
     * @return array<string, mixed>
     */
    public function buildHistoricalPerformanceReport(?int $departmentId = null): array
    {
        $employees = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderBy('employee_code')
            ->get();

        $years = EmployeePerformanceHistory::query()
            ->distinct()
            ->orderBy('assessment_year')
            ->pluck('assessment_year')
            ->map(static fn ($y): int => (int) $y)
            ->all();

        $rows = [];
        foreach ($employees as $emp) {
            $summary = $this->historicalService->getEmployeeHistoricalSummary($emp);
            if (! $summary['has_history']) {
                continue;
            }

            $yearScores = [];
            foreach ($summary['timeline'] as $item) {
                $yearScores[(int) $item['assessment_year']] = $item['average_score'];
            }

            $rows[] = [
                'nik' => $emp->employee_code,
                'name' => $emp->full_name,
                'department' => $emp->department->name,
                'position' => $emp->position->name,
                'years_count' => $summary['years_count'],
                'weighting_scheme' => $summary['weighting_scheme_label'],
                'year_scores' => $yearScores,
                'cumulative_score' => $summary['cumulative_score'],
                'trend' => $summary['trend_direction']->label(),
            ];
        }

        usort($rows, static fn (array $a, array $b): int => bccomp((string) $b['cumulative_score'], (string) $a['cumulative_score'], 2));

        return [
            'metadata' => $this->buildMetadata(
                'RPT-05-HISTORICAL',
                'Laporan Histori Kinerja Multi-Tahun (Pembobotan 50% / 30% / 20%)',
                'employee_performance_history, assessment_results (terverifikasi), employee_movements (histori jabatan lintas periode)',
                null,
                'Tersinkron dari '.count($rows).' karyawan dengan arsip periode COMPLETE terverifikasi'
            ),
            'years' => $years,
            'rows' => $rows,
        ];
    }

    /**
     * Report 6: HRD Attendance, Leave & Disciplinary Summary (Excel).
     *
     * @return array<string, mixed>
     */
    public function buildHrdSummaryReport(AssessmentPeriod $period, ?int $departmentId = null): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $employees = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderBy('employee_code')
            ->get();

        $rows = [];
        foreach ($employees as $emp) {
            $att = AttendanceRecord::query()
                ->where('employee_id', $emp->id)
                ->whereDate('attendance_date', '>=', $start)
                ->whereDate('attendance_date', '<=', $end)
                ->get();

            $presentDays = $att->where('status', AttendanceStatus::PRESENT)->count();
            $lateDays = $att->where('status', AttendanceStatus::LATE)->count();
            $absentDays = $att->where('status', AttendanceStatus::UNEXCUSED_ABSENT)->count();
            $sickOfficial = $att->where('status', AttendanceStatus::SICK_VERIFIED)->count();
            $totalLateMin = (int) $att->sum('late_minutes');

            $approvedLeaves = LeaveRecord::query()
                ->where('employee_id', $emp->id)
                ->where('approval_status', LeaveApprovalStatus::APPROVED->value)
                ->whereDate('start_date', '<=', $end)
                ->whereDate('end_date', '>=', $start)
                ->sum('total_days');

            $activeSp = DisciplinaryRecord::query()
                ->where('employee_id', $emp->id)
                ->where('status', DisciplinaryStatus::ACTIVE->value)
                ->get()
                ->filter(fn (DisciplinaryRecord $sp): bool => $sp->isEffectiveDuring($start, $end))
                ->map(fn (DisciplinaryRecord $sp): string => $sp->letter_type->label().' ('.$sp->letter_number.')')
                ->implode('; ');

            $rows[] = [
                $emp->employee_code,
                $emp->full_name,
                $emp->department->name,
                $emp->section?->name ?? '—',
                $att->count(),
                $presentDays,
                $lateDays,
                $totalLateMin,
                $absentDays,
                $sickOfficial,
                (int) $approvedLeaves,
                $activeSp !== '' ? $activeSp : 'Bersih (Nihil SP)',
            ];
        }

        return [
            'metadata' => $this->buildMetadata(
                'RPT-06-HRD',
                'Rekap Absensi, Cuti & Surat Peringatan HRD ('.$period->code.')',
                'attendance_records (fingerprint), leave_records (sakit dokter/cuti resmi dilindungi), disciplinary_records (SP aktif)',
                $period
            ),
            'headings' => ['NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Total Hari Tercatat', 'Hadir Tepat Waktu', 'Hari Terlambat', 'Total Menit Terlambat', 'Alpa / Mangkir', 'Sakit Surat Dokter', 'Cuti Disetujui (Hari)', 'Status SP Aktif'],
            'rows' => $rows,
        ];
    }

    /**
     * Report 7: Production SMV Productivity & Downtime Report (Excel).
     *
     * @return array<string, mixed>
     */
    public function buildProductionSmvReport(AssessmentPeriod $period, ?int $departmentId = null): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $records = ProductionRecord::query()
            ->with(['employee.department', 'employee.section', 'operation'])
            ->whereDate('record_date', '>=', $start)
            ->whereDate('record_date', '<=', $end)
            ->when($departmentId, fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', $departmentId)))
            ->get()
            ->groupBy('employee_id');

        $rows = [];
        foreach ($records as $empId => $empRecords) {
            $emp = $empRecords->first()->employee;
            $totalOutput = (int) $empRecords->sum('actual_output');
            $totalRework = (int) $empRecords->sum('rework_qty');
            $totalTarget = '0.00';
            $totalEarnedSmv = '0.0000';
            foreach ($empRecords as $r) {
                $totalTarget = bcadd($totalTarget, number_format((float) $r->adjusted_target_snapshot, 2, '.', ''), 2);
                $totalEarnedSmv = bcadd($totalEarnedSmv, number_format((float) $r->earned_standard_minutes, 4, '.', ''), 4);
            }

            $achievementPct = bccomp($totalTarget, '0', 2) > 0
                ? bcadd(bcdiv(bcmul((string) $totalOutput, '100', 6), $totalTarget, 6), '0.005', 2)
                : '0.00';
            $reworkRatePct = $totalOutput > 0
                ? bcadd(bcdiv(bcmul((string) $totalRework, '100', 6), (string) $totalOutput, 6), '0.005', 2)
                : '0.00';

            $downtime = DowntimeRecord::query()
                ->where('employee_id', $empId)
                ->whereDate('record_date', '>=', $start)
                ->whereDate('record_date', '<=', $end)
                ->get();
            $nonOpDowntime = (int) $downtime->where('attributable_to_operator', false)->sum('downtime_minutes');
            $opDowntime = (int) $downtime->where('attributable_to_operator', true)->sum('downtime_minutes');

            $rows[] = [
                $emp->employee_code,
                $emp->full_name,
                $emp->department->name,
                $emp->section?->name ?? '—',
                $empRecords->count(),
                $totalOutput,
                $totalTarget,
                $achievementPct.'%',
                number_format((float) $totalEarnedSmv, 2, '.', ''),
                $totalRework,
                $reworkRatePct.'%',
                $nonOpDowntime,
                $opDowntime,
            ];
        }

        return [
            'metadata' => $this->buildMetadata(
                'RPT-07-PRODUCTION',
                'Laporan Produktivitas SMV, Target & Log Downtime Operasional ('.$period->code.')',
                'production_records (SMV terkalibrasi), production_targets, downtime_records (disimpan sebagai data operasional pabrik; tidak memengaruhi skor operator)',
                $period
            ),
            'headings' => ['NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Hari Produksi', 'Output Aktual (pcs)', 'Target Terkalibrasi', 'Capaian Target (%)', 'Earned SMV (Menit)', 'Qty Rework', 'Rasio Rework (%)', 'Downtime Non-Operator (Mnt)', 'Downtime Operator (Mnt)'],
            'rows' => $rows,
        ];
    }

    /**
     * Report 8: QC Defect Root-Cause Attribution Report (Excel).
     *
     * @return array<string, mixed>
     */
    public function buildQcDefectReport(AssessmentPeriod $period, ?int $departmentId = null): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $inspections = QcInspection::query()
            ->with(['employee.department', 'employee.section'])
            ->whereDate('inspection_date', '>=', $start)
            ->whereDate('inspection_date', '<=', $end)
            ->when($departmentId, fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', $departmentId)))
            ->get()
            ->groupBy('employee_id');

        $rows = [];
        foreach ($inspections as $empId => $empInsp) {
            $emp = $empInsp->first()->employee;
            $inspectedQty = (int) $empInsp->sum('inspection_qty');
            $passedFpy = (int) $empInsp->sum('passed_first_pass_qty');
            $actualDefectQty = (int) $empInsp->sum('defect_qty');

            $defects = DefectRecord::query()
                ->where('employee_id', $empId)
                ->whereIn('qc_inspection_id', $empInsp->pluck('id'))
                ->get();

            $opDefects = (int) $defects->where('affects_operator_score', true)->sum('defect_qty');
            $extDefects = (int) $defects->where('affects_operator_score', false)->sum('defect_qty');
            $repeatedEvents = (int) $defects->where('is_repeated_defect', true)->count();

            $fpyPct = $inspectedQty > 0 ? bcadd(bcdiv(bcmul((string) $passedFpy, '100', 6), (string) $inspectedQty, 6), '0.005', 2) : '0.00';
            $actualDefectPct = $inspectedQty > 0 ? bcadd(bcdiv(bcmul((string) $actualDefectQty, '100', 6), (string) $inspectedQty, 6), '0.005', 2) : '0.00';

            $rows[] = [
                $emp->employee_code,
                $emp->full_name,
                $emp->department->name,
                $emp->section?->name ?? '—',
                $empInsp->count(),
                $inspectedQty,
                $passedFpy,
                $fpyPct.'%',
                $actualDefectQty,
                $actualDefectPct.'%',
                $opDefects,
                $extDefects,
                $repeatedEvents,
            ];
        }

        return [
            'metadata' => $this->buildMetadata(
                'RPT-08-QC',
                'Laporan Hasil Inspeksi & Histori Analisis Defect QC ('.$period->code.')',
                'qc_inspections, defect_records, defect_root_causes (murni data inspeksi QC aktual tanpa self-detection operator; histori root cause disimpan untuk analisis kualitas)',
                $period
            ),
            'headings' => ['NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Jml Inspeksi', 'Qty Diperiksa', 'Lolos FPY', 'FPY (%)', 'Defect Aktual QC (pcs)', 'Rasio Defect Aktual (%)', 'Catatan Root Cause Op (Laporan)', 'Catatan Root Cause Non-Op (Laporan)', 'Kasus Repeated (Laporan)'],
            'rows' => $rows,
        ];
    }

    /**
     * Report 9: IE Skill Matrix (L0–L4) & HSE/5S Compliance Report (Excel).
     *
     * @return array<string, mixed>
     */
    public function buildIeSkillHseFiveSReport(AssessmentPeriod $period, ?int $departmentId = null): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $employees = Employee::query()
            ->with(['department', 'section', 'position'])
            ->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->orderBy('employee_code')
            ->get();

        $rows = [];
        foreach ($employees as $emp) {
            $skills = EmployeeSkill::query()
                ->with('skillCategory')
                ->where('employee_id', $emp->id)
                ->orderByDesc('current_level')
                ->get();

            $skillSummary = $skills->isNotEmpty()
                ? $skills->map(fn (EmployeeSkill $s): string => ($s->skillCategory?->code ?? 'SKL').':'.$s->current_level->code())->implode(', ')
                : 'Belum ada asesmen IE';
            $maxLevel = $skills->isNotEmpty() ? $skills->first()->current_level->label() : '—';

            $hseInsp = SafetyInspection::query()
                ->where('employee_id', $emp->id)
                ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
                ->whereDate('inspection_date', '>=', $start)
                ->whereDate('inspection_date', '<=', $end)
                ->get();

            $verifiedViolations = SafetyViolation::query()
                ->where('employee_id', $emp->id)
                ->where('status', ViolationStatus::VERIFIED->value)
                ->whereDate('violation_date', '>=', $start)
                ->whereDate('violation_date', '<=', $end)
                ->count();

            $fiveS = FiveSAudit::query()
                ->where('employee_id', $emp->id)
                ->where('attribution_scope', AttributionScope::INDIVIDUAL->value)
                ->whereDate('audit_date', '>=', $start)
                ->whereDate('audit_date', '<=', $end)
                ->get();

            $fiveSAvg = null;
            if ($fiveS->isNotEmpty()) {
                $sum = '0.0000';
                foreach ($fiveS as $a) {
                    $sum = bcadd($sum, number_format((float) $a->total_score, 4, '.', ''), 4);
                }
                $fiveSAvg = bcadd(bcdiv($sum, (string) $fiveS->count(), 4), '0.005', 2);
            }

            $rows[] = [
                $emp->employee_code,
                $emp->full_name,
                $emp->department->name,
                $emp->section?->name ?? '—',
                $skills->count(),
                $maxLevel,
                $skillSummary,
                $hseInsp->count(),
                $hseInsp->where('ppe_compliant', true)->count(),
                $verifiedViolations,
                $fiveS->count(),
                $fiveSAvg ?? 'PENDING',
            ];
        }

        return [
            'metadata' => $this->buildMetadata(
                'RPT-09-IE-HSE-5R',
                'Laporan Matriks Keahlian IE (L0–L4) & Kepatuhan K3 (HSE) / Audit 5R ('.$period->code.')',
                'employee_skills, skill_assessments (terverifikasi IE), safety_inspections (individu), safety_violations (terverifikasi), five_s_audits (individu 5 pilar 5R)',
                $period
            ),
            'headings' => ['NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Jml Skill', 'Level Tertinggi', 'Ringkasan Kompetensi (L0–L4)', 'Inspeksi HSE Individu', 'Patuh APD', 'Pelanggaran K3 Terverifikasi', 'Audit 5R Individu', 'Rata-Rata Skor 5R'],
            'rows' => $rows,
        ];
    }

    private function periodSnapshotSummary(?AssessmentPeriod $period): string
    {
        if (! $period) {
            return 'Snapshot multi-periode (SHA-256 terverifikasi per hasil COMPLETE)';
        }

        $snapshots = AssessmentSnapshot::query()
            ->where('assessment_period_id', $period->id)
            ->orderByDesc('version_number')
            ->get();

        if ($snapshots->isEmpty()) {
            return 'Belum ada snapshot SHA-256 pada periode '.$period->code;
        }

        $latestHash = substr($snapshots->first()->snapshot_hash, 0, 16);

        return "{$snapshots->count()} snapshot immutable SHA-256 (terbaru: {$latestHash}...)";
    }

    private function activeFormulaVersionSummary(): string
    {
        $activeCount = AssessmentFormula::query()->where('is_current', true)->count();
        $maxVersion = (int) (AssessmentFormula::query()->where('is_current', true)->max('version') ?? 1);

        return "{$activeCount} rumus aktif (versi terkini hingga v{$maxVersion}, bcmath 4-desimal)";
    }

    /**
     * @param  array<int, mixed>|null  $missingSources
     */
    private function formatMissingSources(?array $missingSources): string
    {
        if (empty($missingSources)) {
            return '';
        }

        return collect($missingSources)
            ->map(static function (mixed $item): string {
                if (is_array($item)) {
                    return strtoupper((string) ($item['source'] ?? $item['label'] ?? ''));
                }

                return strtoupper((string) $item);
            })
            ->filter()
            ->implode(', ');
    }
}
