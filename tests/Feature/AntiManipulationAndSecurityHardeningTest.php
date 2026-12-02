<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\AnomalyStatus;
use App\Modules\Governance\Enums\AnomalyType;
use App\Modules\Governance\Enums\CorrectionStatus;
use App\Modules\Governance\Models\AnomalyAlert;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Governance\Models\EvidenceAttachment;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Governance\Services\CorrectionRequestService;
use App\Modules\Governance\Services\DataReconciliationAndAnomalyService;
use App\Modules\Governance\Services\SystemSettingsService;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AntiManipulationAndSecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_cross_module_reconciliation_detects_anomalies_verifies_sha256_snapshots_and_resolves(): void
    {
        $admin = User::query()->where('email', 'superadmin@ptyhs.com')->firstOrFail();
        $this->actingAs($admin);

        $period = AssessmentPeriod::query()->where('code', 'PER-2026-11')->firstOrFail();
        $ani = Employee::query()->where('employee_code', 'YHS12345')->firstOrFail();

        // Inject an extreme SMV spike (>140%) & absent-day output anomaly on a specific date
        $prodRec = ProductionRecord::query()
            ->where('employee_id', $ani->id)
            ->orderByDesc('record_date')
            ->firstOrFail();

        $prodRec->update([
            'actual_output' => (int) ceil((float) $prodRec->adjusted_target_snapshot * 1.60),
        ]);

        $attOnProdDate = AttendanceRecord::query()
            ->where('employee_id', $ani->id)
            ->whereDate('attendance_date', $prodRec->record_date->toDateString())
            ->first();

        if ($attOnProdDate) {
            $attOnProdDate->update(['status' => AttendanceStatus::UNEXCUSED_ABSENT->value]);
        }

        $service = app(DataReconciliationAndAnomalyService::class);
        $summary = $service->runReconciliationScan($period);

        $this->assertGreaterThan(0, $summary['snapshots_checked']);
        $this->assertSame($summary['snapshots_checked'], $summary['snapshots_intact']);
        $this->assertSame(0, $summary['snapshots_corrupted']);

        $extremeAlert = AnomalyAlert::query()
            ->where('assessment_period_id', $period->id)
            ->where('employee_id', $ani->id)
            ->where('anomaly_type', AnomalyType::EXTREME_SMV_OUTPUT->value)
            ->first();
        $this->assertNotNull($extremeAlert);

        if ($attOnProdDate) {
            $this->assertTrue(
                AnomalyAlert::query()
                    ->where('assessment_period_id', $period->id)
                    ->where('employee_id', $ani->id)
                    ->where('anomaly_type', AnomalyType::OUTPUT_ON_ABSENT_DAY->value)
                    ->exists()
            );
        }

        // Resolve alert with audit trail
        $resolved = $service->updateAlertStatus($extremeAlert, AnomalyStatus::RESOLVED, 'Sudah diverifikasi oleh SPV Sewing sebagai lembur batch khusus.');
        $this->assertSame(AnomalyStatus::RESOLVED, $resolved->status);
        $this->assertTrue(AuditLog::query()->where('action', 'anomaly.status_updated')->exists());
    }

    public function test_two_level_correction_workflow_enforces_sha256_evidence_immutability_and_auto_recalculates_snapshot_v2(): void
    {
        Storage::fake('local');

        $hrdAdmin = User::query()->where('email', 'hrd.admin@ptyhs.com')->firstOrFail();
        $hrdManager = User::query()->where('email', 'hrd.manager@ptyhs.com')->firstOrFail();
        $management = User::query()->where('email', 'management@ptyhs.com')->firstOrFail();
        $otherEmpUser = User::query()->where('email', 'ani.lestari@ptyhs.com')->firstOrFail();

        $period = AssessmentPeriod::query()->where('code', 'PER-2026-11')->firstOrFail();
        $ani = Employee::query()->where('employee_code', 'YHS12345')->firstOrFail();

        $attRecord = AttendanceRecord::query()
            ->where('employee_id', $ani->id)
            ->whereDate('attendance_date', '>=', $period->start_date->toDateString())
            ->firstOrFail();

        $beforeResult = AssessmentResult::query()
            ->where('employee_id', $ani->id)
            ->where('assessment_period_id', $period->id)
            ->firstOrFail();
        $beforeSnapshotCount = $beforeResult->snapshots()->count();

        $service = app(CorrectionRequestService::class);
        $evidence = UploadedFile::fake()->create('bukti-fingerprint-resmi.pdf', 64, 'application/pdf');

        // 1. Direct correction of assessment_results is strictly rejected
        $this->actingAs($hrdAdmin);
        try {
            $service->submit([
                'employee_id' => $ani->id,
                'assessment_period_id' => $period->id,
                'target_table' => 'assessment_results',
                'target_record_id' => $beforeResult->id,
                'proposed_changes' => ['final_score' => '100.00'],
                'reason' => 'Mencoba ubah skor akhir secara langsung',
            ], $evidence);
            $this->fail('Direct correction on assessment_results must be blocked.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // 2. Submit legitimate source transaction correction with SHA-256 evidence
        $correction = $service->submit([
            'employee_id' => $ani->id,
            'assessment_period_id' => $period->id,
            'target_table' => 'attendance_records',
            'target_record_id' => $attRecord->id,
            'proposed_changes' => ['late_minutes' => 15, 'status' => AttendanceStatus::LATE->value],
            'reason' => 'Rekonsiliasi log mesin fingerprint gerbang barat menunjukkan keterlambatan 15 menit.',
        ], $evidence);

        $this->assertSame(CorrectionStatus::PENDING_L1, $correction->status);
        $this->assertCount(2, $correction->approvalSteps);
        $this->assertCount(1, $correction->evidenceAttachments);

        /** @var EvidenceAttachment $att */
        $att = $correction->evidenceAttachments->first();
        $this->assertSame(64, strlen($att->sha256_hash));
        $this->assertTrue($att->verifyFileIntegrity());

        // DB trigger blocks silent tampering of evidence_attachments
        $blocked = false;
        try {
            DB::transaction(static function () use ($att): void {
                DB::table('evidence_attachments')->where('id', $att->id)->delete();
            });
        } catch (\Throwable) {
            $blocked = true;
        }
        $this->assertTrue($blocked, 'PostgreSQL trigger must block deleting evidence_attachments.');

        // Unauthorized employee cannot download another user's evidence attachment
        $this->actingAs($otherEmpUser)->get(route('governance.evidence.download', $att))->assertForbidden();
        // HRD Manager can download evidence attachment
        $this->actingAs($hrdManager)->get(route('governance.evidence.download', $att))->assertOk();

        // 3. Management cannot skip Step 1 (HRD Manager must approve first)
        $this->actingAs($management);
        try {
            $service->approveActiveStep($correction, 'Mencoba melompati tahap 1');
            $this->fail('Management must not approve Step 1.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // 4. Step 1 Approved by HRD Manager
        $this->actingAs($hrdManager);
        $afterStep1 = $service->approveActiveStep($correction, 'Bukti log fingerprint sudah sesuai.');
        $this->assertSame(CorrectionStatus::PENDING_L2, $afterStep1->status);

        // 5. Step 2 Approved by Management -> mutates source & triggers Scoring Engine Snapshot v2!
        $this->actingAs($management);
        $afterStep2 = $service->approveActiveStep($afterStep1, 'Disetujui final untuk rekalkulasi otomatis.');
        $this->assertSame(CorrectionStatus::APPROVED_APPLIED, $afterStep2->status);
        $this->assertNotNull($afterStep2->recalculated_snapshot_hash);

        $attRecord->refresh();
        $this->assertSame(15, $attRecord->late_minutes);
        $this->assertSame(AttendanceStatus::LATE, $attRecord->status);

        $afterResult = AssessmentResult::query()->findOrFail($beforeResult->id);
        $this->assertSame($beforeSnapshotCount + 1, $afterResult->snapshots()->count());
        $this->assertTrue($afterResult->latestSnapshot->verifyIntegrity());

        $this->assertTrue(
            AuditLog::query()
                ->where('action', 'correction.approved_and_applied')
                ->where('approval_reference', $correction->request_number)
                ->exists()
        );
    }

    public function test_system_settings_validation_user_access_guards_and_full_rbac_matrix(): void
    {
        $superAdmin = User::query()->where('email', 'superadmin@ptyhs.com')->firstOrFail();
        $hrdManager = User::query()->where('email', 'hrd.manager@ptyhs.com')->firstOrFail();
        $employee = User::query()->where('email', 'ani.lestari@ptyhs.com')->firstOrFail();

        $settingsService = app(SystemSettingsService::class);
        $this->actingAs($superAdmin);

        // Reject historical weights != 100%
        try {
            $settingsService->updateSettings([
                'historical_weight_latest_12m' => 60,
                'historical_weight_prev_12m' => 30,
                'historical_weight_earlier' => 20,
            ], 'Uji bobot 110%');
            $this->fail('Historical weights summing to 110% must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // Valid update writes AuditLog
        $settingsService->updateSettings([
            'historical_weight_latest_12m' => 50,
            'historical_weight_prev_12m' => 30,
            'historical_weight_earlier' => 20,
            'contract_expiry_warning_days' => 45,
        ], 'Penyesuaian ambang peringatan kontrak 45 hari');
        $this->assertSame(45, SystemSetting::getValue('contract_expiry_warning_days'));
        $this->assertTrue(AuditLog::query()->where('action', 'settings.updated')->exists());

        // Super Admin cannot deactivate themselves
        try {
            $settingsService->updateUserAccess($superAdmin, 'Super Admin', false, 'Self disable test');
            $this->fail('Super Admin must not deactivate own account.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        // RBAC matrix checks across Phase 12 routes + zero forbidden term
        foreach ([route('corrections.index'), route('anomalies.index'), route('settings.index')] as $url) {
            $resp = $this->actingAs($superAdmin)->get($url);
            $resp->assertOk();
            $html = strtolower((string) $resp->getContent());
            $this->assertStringNotContainsString('kartap', $html);
            $this->assertStringNotContainsString('@ptyhs.co.id', $html);
        }

        // HRD Manager can view corrections & anomalies, NOT settings
        $this->actingAs($hrdManager)->get(route('corrections.index'))->assertOk();
        $this->actingAs($hrdManager)->get(route('anomalies.index'))->assertOk();
        $this->actingAs($hrdManager)->get(route('settings.index'))->assertForbidden();

        // Employee can access /corrections (to submit own correction), NOT /anomalies or /settings
        $this->actingAs($employee)->get(route('corrections.index'))->assertOk();
        $this->actingAs($employee)->get(route('anomalies.index'))->assertForbidden();
        $this->actingAs($employee)->get(route('settings.index'))->assertForbidden();
    }
}
