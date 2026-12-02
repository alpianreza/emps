<?php

namespace App\Modules\Governance\Services;

use App\Modules\Governance\Enums\AnomalySeverity;
use App\Modules\Governance\Enums\AnomalyStatus;
use App\Modules\Governance\Enums\AnomalyType;
use App\Modules\Governance\Models\AnomalyAlert;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class DataReconciliationAndAnomalyService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Execute comprehensive cross-module reconciliation & SHA-256 snapshot audit for a period.
     *
     * @return array{
     *   alerts_created: int,
     *   alerts_existing: int,
     *   snapshots_checked: int,
     *   snapshots_intact: int,
     *   snapshots_corrupted: int
     * }
     */
    public function runReconciliationScan(AssessmentPeriod $period): array
    {
        $start = $period->start_date->toDateString();
        $end = $period->end_date->toDateString();

        $created = 0;
        $existing = 0;

        $register = function (
            int $employeeId,
            AnomalyType $type,
            AnomalySeverity $severity,
            string $fingerprintSuffix,
            string $summary,
            array $details
        ) use ($period, &$created, &$existing): void {
            $fingerprint = sprintf('P%d:E%d:%s:%s', $period->id, $employeeId, $type->value, $fingerprintSuffix);
            $alert = AnomalyAlert::query()->where('fingerprint_key', $fingerprint)->first();
            if ($alert) {
                $existing++;

                return;
            }

            AnomalyAlert::query()->create([
                'assessment_period_id' => $period->id,
                'employee_id' => $employeeId,
                'anomaly_type' => $type->value,
                'severity' => $severity->value,
                'fingerprint_key' => $fingerprint,
                'summary' => $summary,
                'details_json' => $details,
                'status' => AnomalyStatus::OPEN->value,
            ]);
            $created++;
        };

        // 1. Cross-Check: Production Output logged on an Absent / Leave / Sick Day
        $absentStatuses = [
            AttendanceStatus::UNEXCUSED_ABSENT->value,
            AttendanceStatus::EXCUSED_LEAVE->value,
            AttendanceStatus::SICK_VERIFIED->value,
        ];

        $absentAttendances = AttendanceRecord::query()
            ->whereDate('attendance_date', '>=', $start)
            ->whereDate('attendance_date', '<=', $end)
            ->whereIn('status', $absentStatuses)
            ->get(['id', 'employee_id', 'attendance_date', 'status']);

        foreach ($absentAttendances as $att) {
            $prodOnAbsent = ProductionRecord::query()
                ->where('employee_id', $att->employee_id)
                ->whereDate('record_date', $att->attendance_date->toDateString())
                ->where('actual_output', '>', 0)
                ->first();

            if ($prodOnAbsent) {
                $register(
                    $att->employee_id,
                    AnomalyType::OUTPUT_ON_ABSENT_DAY,
                    AnomalySeverity::HIGH,
                    $att->attendance_date->format('Ymd'),
                    "Output produksi ({$prodOnAbsent->actual_output} pcs) tercatat pada tanggal {$att->attendance_date->format('d M Y')} dengan status absensi {$att->status->label()}.",
                    [
                        'date' => $att->attendance_date->toDateString(),
                        'attendance_record_id' => $att->id,
                        'attendance_status' => $att->status->value,
                        'production_record_id' => $prodOnAbsent->id,
                        'actual_output' => $prodOnAbsent->actual_output,
                    ]
                );
            }
        }

        // 2. Extreme SMV Output Spike (> 140% of Adjusted Target)
        $prodRecords = ProductionRecord::query()
            ->whereDate('record_date', '>=', $start)
            ->whereDate('record_date', '<=', $end)
            ->where('adjusted_target_snapshot', '>', 0)
            ->get(['id', 'employee_id', 'record_date', 'actual_output', 'adjusted_target_snapshot']);

        foreach ($prodRecords as $rec) {
            $ratio = bcdiv(bcmul((string) $rec->actual_output, '100', 4), number_format((float) $rec->adjusted_target_snapshot, 2, '.', ''), 2);
            if (bccomp($ratio, '140.00', 2) > 0) {
                $register(
                    $rec->employee_id,
                    AnomalyType::EXTREME_SMV_OUTPUT,
                    AnomalySeverity::MEDIUM,
                    'PR'.$rec->id,
                    "Capaian output SMV ekstrem {$ratio}% ({$rec->actual_output} vs target {$rec->adjusted_target_snapshot}) pada {$rec->record_date->format('d M Y')}.",
                    [
                        'production_record_id' => $rec->id,
                        'date' => $rec->record_date->toDateString(),
                        'actual_output' => $rec->actual_output,
                        'adjusted_target' => (string) $rec->adjusted_target_snapshot,
                        'achievement_pct' => $ratio,
                    ]
                );
            }
        }

        // 3. Cross-Check: Total QC Inspected Qty Exceeds Total Production Output in Period
        $prodTotals = ProductionRecord::query()
            ->whereDate('record_date', '>=', $start)
            ->whereDate('record_date', '<=', $end)
            ->selectRaw('employee_id, SUM(actual_output) as total_output')
            ->groupBy('employee_id')
            ->pluck('total_output', 'employee_id');

        $qcTotals = QcInspection::query()
            ->whereDate('inspection_date', '>=', $start)
            ->whereDate('inspection_date', '<=', $end)
            ->selectRaw('employee_id, SUM(inspection_qty) as total_inspected')
            ->groupBy('employee_id')
            ->pluck('total_inspected', 'employee_id');

        foreach ($qcTotals as $empId => $qcQty) {
            $prodQty = (int) ($prodTotals[$empId] ?? 0);
            if ((int) $qcQty > $prodQty) {
                $register(
                    (int) $empId,
                    AnomalyType::QC_EXCEEDS_PRODUCTION,
                    AnomalySeverity::HIGH,
                    'QCVSP',
                    "Total qty inspeksi QC ({$qcQty} pcs) melebihi total output produksi tercatat ({$prodQty} pcs) pada periode {$period->code}.",
                    [
                        'qc_inspected_qty' => (int) $qcQty,
                        'production_output_qty' => $prodQty,
                        'excess_qty' => (int) $qcQty - $prodQty,
                    ]
                );
            }
        }

        // 4 & 5. Score Volatility (> 20 pts vs previous COMPLETE period) & Missing Required Sources
        $results = AssessmentResult::query()
            ->where('assessment_period_id', $period->id)
            ->get();

        foreach ($results as $res) {
            if ($res->completeness_status !== CompletenessStatus::COMPLETE || $res->final_score === null) {
                $missingLabels = collect($res->missing_sources ?? [])
                    ->map(static fn ($m): string => is_array($m) ? strtoupper((string) ($m['source'] ?? '')) : strtoupper((string) $m))
                    ->filter()
                    ->implode(', ');

                $register(
                    $res->employee_id,
                    AnomalyType::MISSING_REQUIRED_SOURCES,
                    AnomalySeverity::LOW,
                    'PENDING',
                    "Penilaian berstatus PENDING ASSESSMENT — sumber data belum lengkap: {$missingLabels}.",
                    [
                        'assessment_result_id' => $res->id,
                        'missing_sources' => $res->missing_sources ?? [],
                    ]
                );

                continue;
            }

            $prevResult = AssessmentResult::query()
                ->join('assessment_periods', 'assessment_periods.id', '=', 'assessment_results.assessment_period_id')
                ->where('assessment_results.employee_id', $res->employee_id)
                ->where('assessment_results.assessment_period_id', '!=', $period->id)
                ->where('assessment_results.completeness_status', CompletenessStatus::COMPLETE->value)
                ->whereNotNull('assessment_results.final_score')
                ->whereDate('assessment_periods.end_date', '<', $period->end_date->toDateString())
                ->orderByDesc('assessment_periods.end_date')
                ->select('assessment_results.*', 'assessment_periods.code as prev_period_code')
                ->first();

            if ($prevResult) {
                $curr = number_format((float) $res->final_score, 2, '.', '');
                $prev = number_format((float) $prevResult->final_score, 2, '.', '');
                $diff = bcsub($curr, $prev, 2);
                $absDiff = str_starts_with($diff, '-') ? substr($diff, 1) : $diff;

                if (bccomp($absDiff, '20.00', 2) > 0) {
                    $register(
                        $res->employee_id,
                        AnomalyType::SUDDEN_SCORE_SPIKE,
                        AnomalySeverity::MEDIUM,
                        'VOL-'.$prevResult->assessment_period_id,
                        "Perubahan skor drastis {$diff} poin ({$prev} → {$curr}) dibandingkan periode {$prevResult->prev_period_code}.",
                        [
                            'previous_period' => $prevResult->prev_period_code,
                            'previous_score' => $prev,
                            'current_score' => $curr,
                            'delta' => $diff,
                        ]
                    );
                }
            }
        }

        // 6. Mass SHA-256 Snapshot Integrity Verification
        $snapshots = AssessmentSnapshot::query()
            ->where('assessment_period_id', $period->id)
            ->get();

        $intact = 0;
        $corrupted = 0;
        foreach ($snapshots as $snap) {
            if ($snap->verifyIntegrity()) {
                $intact++;
            } else {
                $corrupted++;
                $register(
                    $snap->employee_id,
                    AnomalyType::SNAPSHOT_HASH_MISMATCH,
                    AnomalySeverity::CRITICAL,
                    'SNAP'.$snap->id,
                    "Ketidakcocokan hash SHA-256 pada Snapshot v{$snap->version_number} (ID #{$snap->id}) — indikasi manipulasi basis data!",
                    [
                        'snapshot_id' => $snap->id,
                        'version_number' => $snap->version_number,
                        'stored_hash' => $snap->snapshot_hash,
                    ]
                );
            }
        }

        $summary = [
            'alerts_created' => $created,
            'alerts_existing' => $existing,
            'snapshots_checked' => $snapshots->count(),
            'snapshots_intact' => $intact,
            'snapshots_corrupted' => $corrupted,
        ];

        $this->auditLogService->record(
            'anomaly.scan_completed',
            $period,
            null,
            $summary,
            "Pemindaian rekonsiliasi lintas modul & integritas SHA-256 periode {$period->code}"
        );

        return $summary;
    }

    public function updateAlertStatus(AnomalyAlert $alert, AnomalyStatus $status, string $notes): AnomalyAlert
    {
        return DB::transaction(function () use ($alert, $status, $notes): AnomalyAlert {
            $old = ['status' => $alert->status->value, 'resolution_notes' => $alert->resolution_notes];

            $alert->update([
                'status' => $status->value,
                'resolved_by' => in_array($status, [AnomalyStatus::RESOLVED, AnomalyStatus::DISMISSED], true) ? Auth::id() : $alert->resolved_by,
                'resolved_at' => in_array($status, [AnomalyStatus::RESOLVED, AnomalyStatus::DISMISSED], true) ? now() : $alert->resolved_at,
                'resolution_notes' => $notes,
            ]);

            $this->auditLogService->record(
                'anomaly.status_updated',
                $alert,
                $old,
                ['status' => $status->value, 'resolution_notes' => $notes],
                $notes
            );

            return $alert->fresh();
        });
    }
}
