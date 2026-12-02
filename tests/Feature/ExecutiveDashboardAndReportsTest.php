<?php

namespace Tests\Feature;

use App\Livewire\Employees\EmployeeProfile;
use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ExecutiveDashboardAndReportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_executive_dashboard_renders_charts_pkwt_candidates_and_zero_forbidden_term(): void
    {
        $mgmt = User::query()->where('email', 'management@ptyhs.com')->firstOrFail();

        $response = $this->actingAs($mgmt)->get(route('dashboard'));
        $response->assertOk();
        $response->assertSee('Dashboard Eksekutif');
        $response->assertSee('Distribusi Kategori Skor Kinerja');
        $response->assertSee('Tren Kinerja Perusahaan Multi-Tahun');
        $response->assertSee('Perbandingan Skor Kinerja per Departemen');
        $response->assertSee('Kandidat Utama Pengangkatan Karyawan Tetap (PKWTT)');
        $response->assertSee('Peringatan Penilaian Belum Lengkap (Pending)');

        $html = strtolower((string) $response->getContent());
        $this->assertStringNotContainsString('kartap', $html);
        $this->assertStringNotContainsString('@ptyhs.co.id', $html);
    }

    public function test_employee_profile_renders_full_14_sections_and_dossier_pdf_link(): void
    {
        $hrd = User::query()->where('email', 'hrd.manager@ptyhs.com')->firstOrFail();
        $ani = Employee::query()->where('employee_code', 'YHS12345')->firstOrFail();

        $component = Livewire::actingAs($hrd)
            ->test(EmployeeProfile::class, ['employee' => $ani])
            ->call('setTab', 'performance');

        $component->assertSee('Ringkasan Penilaian Otomatis');
        $component->assertSee('Snapshot SHA-256 Terverifikasi Utuh');
        $component->assertSee('Rincian 6 Sumber Penilaian');
        $component->assertSee('Matriks Keahlian IE (Level L0');
        $component->assertSee('Atribusi Kualitas');
        $component->assertSee('Catatan Disiplin (SP)');
        $component->assertSee('Kepatuhan K3 (HSE)');
        $component->assertSee('Grafik Tren');
        $component->assertSee('Gerbang Kelayakan 6 Kriteria Pengangkatan Karyawan Tetap (PKWTT)');
        $component->assertSee('Unduh Dossier PDF');

        $html = strtolower($component->html());
        $this->assertStringNotContainsString('kartap', $html);
    }

    public function test_all_9_pdf_and_excel_reports_download_with_audit_log_and_transparent_metadata(): void
    {
        $hrd = User::query()->where('email', 'hrd.manager@ptyhs.com')->firstOrFail();
        $period = AssessmentPeriod::query()->where('code', 'PER-2026-11')->firstOrFail();
        $ani = Employee::query()->where('employee_code', 'YHS12345')->firstOrFail();

        // Reports Center page renders cleanly with zero forbidden wording
        $centerResponse = $this->actingAs($hrd)->get(route('reports.index'));
        $centerResponse->assertOk();
        $centerResponse->assertSee('Pusat Laporan Resmi');
        $this->assertStringNotContainsString('kartap', strtolower((string) $centerResponse->getContent()));

        // Report 1: Employee Individual Performance Dossier (PDF)
        $r1 = $this->actingAs($hrd)->get(route('reports.employee-dossier.pdf', ['employee' => $ani->id, 'period_id' => $period->id]));
        $r1->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $r1->headers->get('content-type'));
        $this->assertStringStartsWith('%PDF-', (string) $r1->getContent());

        // Report 2: Period Scoring Summary (PDF & Excel)
        $r2Pdf = $this->actingAs($hrd)->get(route('reports.period-scoring', ['format' => 'pdf', 'period_id' => $period->id]));
        $r2Pdf->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $r2Pdf->getContent());

        $r2Xlsx = $this->actingAs($hrd)->get(route('reports.period-scoring', ['format' => 'xlsx', 'period_id' => $period->id]));
        $r2Xlsx->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $r2Xlsx->headers->get('content-type'));

        // Report 3: Permanent Employment (PKWTT) Recommendation Pack (PDF & Excel)
        $r3Pdf = $this->actingAs($hrd)->get(route('reports.permanent-recommendations', ['format' => 'pdf', 'period_id' => $period->id]));
        $r3Pdf->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $r3Pdf->getContent());

        $r3Xlsx = $this->actingAs($hrd)->get(route('reports.permanent-recommendations', ['format' => 'xlsx', 'period_id' => $period->id]));
        $r3Xlsx->assertOk();

        // Report 4: Peer-Group Ranking (PDF & Excel)
        $r4Pdf = $this->actingAs($hrd)->get(route('reports.employee-ranking', ['format' => 'pdf', 'period_id' => $period->id, 'basis' => 'cumulative']));
        $r4Pdf->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $r4Pdf->getContent());

        $r4Xlsx = $this->actingAs($hrd)->get(route('reports.employee-ranking', ['format' => 'xlsx', 'period_id' => $period->id]));
        $r4Xlsx->assertOk();

        // Report 5: Multi-Year Historical Performance (PDF & Excel)
        $r5Pdf = $this->actingAs($hrd)->get(route('reports.historical-performance', ['format' => 'pdf']));
        $r5Pdf->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $r5Pdf->getContent());

        $r5Xlsx = $this->actingAs($hrd)->get(route('reports.historical-performance', ['format' => 'xlsx']));
        $r5Xlsx->assertOk();

        // Report 6: HRD Attendance, Leave & Disciplinary (Excel)
        $this->actingAs($hrd)->get(route('reports.hrd-summary.xlsx', ['period_id' => $period->id]))->assertOk();

        // Report 7: Production SMV & Downtime (Excel)
        $this->actingAs($hrd)->get(route('reports.production-smv.xlsx', ['period_id' => $period->id]))->assertOk();

        // Report 8: QC Defect Root-Cause Attribution (Excel)
        $this->actingAs($hrd)->get(route('reports.qc-defect.xlsx', ['period_id' => $period->id]))->assertOk();

        // Report 9: IE Skill Matrix & HSE/5S Compliance (Excel)
        $this->actingAs($hrd)->get(route('reports.ie-hse-fives.xlsx', ['period_id' => $period->id]))->assertOk();

        // Verify exports were permanently logged in AuditLog
        $exportLogCount = AuditLog::query()->where('action', 'report.exported')->count();
        $this->assertGreaterThanOrEqual(13, $exportLogCount);
    }

    public function test_rbac_blocks_employee_from_company_reports_and_other_employee_dossier_but_allows_self_dossier(): void
    {
        $aniUser = User::query()->where('email', 'ani.lestari@ptyhs.com')->firstOrFail();
        $ani = Employee::query()->where('employee_code', 'YHS12345')->firstOrFail();
        $other = Employee::query()->where('id', '!=', $ani->id)->firstOrFail();
        $period = AssessmentPeriod::query()->where('code', 'PER-2026-11')->firstOrFail();

        // Employee can download their OWN dossier PDF
        $ownPdf = $this->actingAs($aniUser)->get(route('reports.employee-dossier.pdf', ['employee' => $ani->id, 'period_id' => $period->id]));
        $ownPdf->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $ownPdf->getContent());

        // Employee CANNOT download another employee's dossier
        $this->actingAs($aniUser)
            ->get(route('reports.employee-dossier.pdf', ['employee' => $other->id]))
            ->assertForbidden();

        // Employee CANNOT open Reports Center or bulk company reports
        $this->actingAs($aniUser)->get(route('reports.index'))->assertForbidden();
        $this->actingAs($aniUser)->get(route('reports.period-scoring', ['format' => 'pdf', 'period_id' => $period->id]))->assertForbidden();
        $this->actingAs($aniUser)->get(route('reports.permanent-recommendations', ['format' => 'xlsx', 'period_id' => $period->id]))->assertForbidden();

        // Supervisor has reports.view (can open center) but lacks reports.export (blocked on bulk export)
        $spv = User::query()->where('email', 'spv.sewing@ptyhs.com')->firstOrFail();
        $this->actingAs($spv)->get(route('reports.index'))->assertOk();
        $this->actingAs($spv)->get(route('reports.period-scoring', ['format' => 'xlsx', 'period_id' => $period->id]))->assertForbidden();
    }
}
