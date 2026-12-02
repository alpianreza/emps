<?php

namespace App\Http\Controllers;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Services\AuditLogService;
use App\Modules\Reporting\Exports\EpmsStyledExcelExport;
use App\Modules\Reporting\Services\ReportDataService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportController extends Controller
{
    public function __construct(
        private readonly ReportDataService $reportDataService,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Report 1: Individual Employee Performance Dossier (PDF).
     */
    public function employeeDossierPdf(Request $request, Employee $employee): Response
    {
        Gate::authorize('view', $employee);

        $user = Auth::user();
        $isSelf = $user && (int) $user->employee_id === (int) $employee->id;
        if (! $isSelf && ! ($user && ($user->can('reports.export') || $user->can('reports.view')))) {
            abort(403, 'Anda tidak memiliki izin mengunduh dossier karyawan lain.');
        }

        $period = $this->resolvePeriod($request->integer('period_id') ?: null);
        $data = $this->reportDataService->buildEmployeeDossierReport($employee, $period);

        $this->auditLogService->record(
            'report.exported',
            $employee,
            null,
            [
                'report_code' => 'RPT-01-DOSSIER',
                'format' => 'pdf',
                'period' => $period?->code,
            ],
            'Unduh Dossier Kinerja Karyawan PDF'
        );

        $filename = sprintf('YHS-EPMS-Dossier-%s-%s.pdf', $employee->employee_code, $period?->code ?? now()->format('Ymd'));

        return Pdf::loadView('reports.pdf.employee-dossier', $data)
            ->setPaper('a4', 'portrait')
            ->download($filename);
    }

    /**
     * Report 2: Monthly / Period Scoring Summary (PDF & Excel).
     */
    public function periodScoring(Request $request, string $format): Response|BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildPeriodScoringReport($period, $departmentId);

        $this->logExport('RPT-02-SCORING', $format, $period, ['department_id' => $departmentId]);

        $baseName = sprintf('YHS-EPMS-Skor-Periode-%s', $period->code);

        if ($format === 'pdf') {
            return Pdf::loadView('reports.pdf.period-scoring', $data)
                ->setPaper('a4', 'landscape')
                ->download($baseName.'.pdf');
        }

        abort_unless($format === 'xlsx', 404);

        $headings = ['NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Jabatan', 'Profil KPI', 'HRD', 'Produksi', 'QC', 'IE', 'HSE', '5R', 'Final Score', 'Kategori', 'Status', 'Sumber Kurang', 'Snapshot SHA-256'];
        $rows = array_map(static fn (array $r): array => array_values($r), $data['rows']);

        return Excel::download(
            new EpmsStyledExcelExport('Skor Periode '.$period->code, $data['metadata'], $headings, $rows),
            $baseName.'.xlsx'
        );
    }

    /**
     * Report 3: Permanent Employment (PKWTT) Recommendation & Eligibility Pack (PDF & Excel).
     */
    public function permanentRecommendations(Request $request, string $format): Response|BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildPermanentRecommendationsReport($period, $departmentId);

        $this->logExport('RPT-03-PKWTT', $format, $period, ['department_id' => $departmentId]);

        $baseName = sprintf('YHS-EPMS-Rekomendasi-PKWTT-%s', $period->code);

        if ($format === 'pdf') {
            return Pdf::loadView('reports.pdf.permanent-recommendations', $data)
                ->setPaper('a4', 'landscape')
                ->download($baseName.'.pdf');
        }

        abort_unless($format === 'xlsx', 404);

        $headings = ['NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Jabatan', 'Masa Kerja (Bln)', 'Thn Dinilai', 'Skor Periode', 'Skor Kumulatif', 'Kategori Skor', 'Kelayakan 6 Kriteria', 'Catatan Kelayakan', 'Rekomendasi Sistem', 'Keputusan Manajemen', 'Nomor SK'];
        $rows = array_map(static fn (array $r): array => array_values($r), $data['rows']);

        return Excel::download(
            new EpmsStyledExcelExport('Rekomendasi PKWTT', $data['metadata'], $headings, $rows),
            $baseName.'.xlsx'
        );
    }

    /**
     * Report 4: Peer-Group Employee Ranking Report (PDF & Excel).
     */
    public function employeeRanking(Request $request, string $format): Response|BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $filters = [
            'department_id' => $request->integer('department_id') ?: null,
            'basis' => $request->string('basis', 'cumulative')->toString(),
        ];
        $data = $this->reportDataService->buildEmployeeRankingReport($period, $filters);

        $this->logExport('RPT-04-RANKING', $format, $period, $filters);

        $baseName = sprintf('YHS-EPMS-Peringkat-Sejawat-%s', $period->code);

        if ($format === 'pdf') {
            return Pdf::loadView('reports.pdf.employee-ranking', $data)
                ->setPaper('a4', 'landscape')
                ->download($baseName.'.pdf');
        }

        abort_unless($format === 'xlsx', 404);

        $headings = ['Peringkat', 'NIK', 'Nama Karyawan', 'Departemen', 'Bagian', 'Jabatan', 'Masa Kerja', 'Skor Periode', 'Skor Kumulatif', 'Skor Acuan', 'Selisih Rata-Rata', 'Persentil', 'Kategori'];
        $rows = array_map(static fn (array $r): array => array_values($r), $data['rows']);

        return Excel::download(
            new EpmsStyledExcelExport('Peringkat Sejawat', $data['metadata'], $headings, $rows),
            $baseName.'.xlsx'
        );
    }

    /**
     * Report 5: Multi-Year Historical Performance Report (PDF & Excel).
     */
    public function historicalPerformance(Request $request, string $format): Response|BinaryFileResponse
    {
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildHistoricalPerformanceReport($departmentId);

        $this->logExport('RPT-05-HISTORICAL', $format, null, ['department_id' => $departmentId]);

        $baseName = 'YHS-EPMS-Histori-Multi-Tahun-'.now()->format('Ymd');

        if ($format === 'pdf') {
            return Pdf::loadView('reports.pdf.historical-performance', $data)
                ->setPaper('a4', 'landscape')
                ->download($baseName.'.pdf');
        }

        abort_unless($format === 'xlsx', 404);

        $headings = array_merge(
            ['NIK', 'Nama Karyawan', 'Departemen', 'Jabatan', 'Jml Tahun', 'Skema Bobot'],
            array_map(static fn (int $y): string => 'Skor '.$y, $data['years']),
            ['Skor Kumulatif', 'Tren Kinerja']
        );

        $rows = [];
        foreach ($data['rows'] as $r) {
            $row = [$r['nik'], $r['name'], $r['department'], $r['position'], $r['years_count'], $r['weighting_scheme']];
            foreach ($data['years'] as $yr) {
                $row[] = $r['year_scores'][$yr] ?? '—';
            }
            $row[] = $r['cumulative_score'];
            $row[] = $r['trend'];
            $rows[] = $row;
        }

        return Excel::download(
            new EpmsStyledExcelExport('Histori Multi-Tahun', $data['metadata'], $headings, $rows),
            $baseName.'.xlsx'
        );
    }

    /**
     * Report 6: HRD Attendance, Leave & Disciplinary Summary (Excel).
     */
    public function hrdSummaryExcel(Request $request): BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildHrdSummaryReport($period, $departmentId);

        $this->logExport('RPT-06-HRD', 'xlsx', $period, ['department_id' => $departmentId]);

        return Excel::download(
            new EpmsStyledExcelExport('Rekap HRD '.$period->code, $data['metadata'], $data['headings'], $data['rows']),
            sprintf('YHS-EPMS-HRD-Rekap-%s.xlsx', $period->code)
        );
    }

    /**
     * Report 7: Production SMV Productivity & Downtime Report (Excel).
     */
    public function productionSmvExcel(Request $request): BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildProductionSmvReport($period, $departmentId);

        $this->logExport('RPT-07-PRODUCTION', 'xlsx', $period, ['department_id' => $departmentId]);

        return Excel::download(
            new EpmsStyledExcelExport('Produksi SMV', $data['metadata'], $data['headings'], $data['rows']),
            sprintf('YHS-EPMS-Produksi-SMV-%s.xlsx', $period->code)
        );
    }

    /**
     * Report 8: QC Defect Root-Cause Attribution Report (Excel).
     */
    public function qcDefectExcel(Request $request): BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildQcDefectReport($period, $departmentId);

        $this->logExport('RPT-08-QC', 'xlsx', $period, ['department_id' => $departmentId]);

        return Excel::download(
            new EpmsStyledExcelExport('Atribusi Cacat QC', $data['metadata'], $data['headings'], $data['rows']),
            sprintf('YHS-EPMS-QC-Atribusi-%s.xlsx', $period->code)
        );
    }

    /**
     * Report 9: IE Skill Matrix (L0–L4) & HSE/5R Compliance Report (Excel).
     */
    public function ieSkillHseFiveSExcel(Request $request): BinaryFileResponse
    {
        $period = $this->resolvePeriodOrFail($request->integer('period_id') ?: null);
        $departmentId = $request->integer('department_id') ?: null;
        $data = $this->reportDataService->buildIeSkillHseFiveSReport($period, $departmentId);

        $this->logExport('RPT-09-IE-HSE-5R', 'xlsx', $period, ['department_id' => $departmentId]);

        return Excel::download(
            new EpmsStyledExcelExport('IE Skill HSE 5R', $data['metadata'], $data['headings'], $data['rows']),
            sprintf('YHS-EPMS-IE-HSE-5R-%s.xlsx', $period->code)
        );
    }

    private function resolvePeriod(?int $periodId): ?AssessmentPeriod
    {
        if ($periodId) {
            return AssessmentPeriod::query()->find($periodId);
        }

        return AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
    }

    private function resolvePeriodOrFail(?int $periodId): AssessmentPeriod
    {
        $period = $this->resolvePeriod($periodId);
        abort_unless($period !== null, 404, 'Periode penilaian tidak ditemukan.');

        return $period;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function logExport(string $reportCode, string $format, ?AssessmentPeriod $period, array $filters = []): void
    {
        $this->auditLogService->record(
            'report.exported',
            $period ?? AssessmentPeriod::class,
            null,
            [
                'report_code' => $reportCode,
                'format' => $format,
                'period_code' => $period?->code,
                'filters' => $filters,
            ],
            "Ekspor laporan {$reportCode} ({$format})"
        );
    }
}
