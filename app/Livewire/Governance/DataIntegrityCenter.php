<?php

namespace App\Livewire\Governance;

use App\Modules\Governance\Enums\AnomalySeverity;
use App\Modules\Governance\Enums\AnomalyStatus;
use App\Modules\Governance\Models\AnomalyAlert;
use App\Modules\Governance\Services\DataReconciliationAndAnomalyService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class DataIntegrityCenter extends Component
{
    public string $periodId = '';

    public string $statusFilter = '';

    public string $severityFilter = '';

    /** @var array<string, int>|null */
    public ?array $lastScanSummary = null;

    // Resolution modal
    public bool $showResolveModal = false;

    public ?int $resolvingAlertId = null;

    public string $new_status = 'resolved';

    public string $resolution_notes = '';

    public function mount(): void
    {
        $latest = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        if ($latest) {
            $this->periodId = (string) $latest->id;
        }
    }

    public function runScan(DataReconciliationAndAnomalyService $service): void
    {
        abort_unless(Auth::user()?->can('anomalies.resolve') || Auth::user()?->can('anomalies.view'), 403);
        $period = AssessmentPeriod::query()->findOrFail((int) $this->periodId);

        $this->lastScanSummary = $service->runReconciliationScan($period);

        $this->dispatch(
            'toast',
            type: 'success',
            message: "Pemindaian {$period->code} selesai: {$this->lastScanSummary['alerts_created']} anomali baru, {$this->lastScanSummary['snapshots_intact']}/{$this->lastScanSummary['snapshots_checked']} Snapshot SHA-256 utuh."
        );
    }

    public function openResolveModal(int $alertId): void
    {
        abort_unless(Auth::user()?->can('anomalies.resolve'), 403);
        $this->resetValidation();
        $this->resolvingAlertId = $alertId;
        $this->new_status = AnomalyStatus::RESOLVED->value;
        $this->resolution_notes = '';
        $this->showResolveModal = true;
    }

    public function saveResolution(DataReconciliationAndAnomalyService $service): void
    {
        abort_unless(Auth::user()?->can('anomalies.resolve'), 403);
        $validated = $this->validate([
            'new_status' => ['required', 'in:investigating,resolved,dismissed'],
            'resolution_notes' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'resolution_notes.required' => 'Catatan tindak lanjut wajib diisi untuk Jejak Audit.',
        ]);

        $alert = AnomalyAlert::query()->findOrFail($this->resolvingAlertId);
        $service->updateAlertStatus($alert, AnomalyStatus::from($validated['new_status']), $validated['resolution_notes']);

        $this->showResolveModal = false;
        $this->resolvingAlertId = null;
        $this->dispatch('toast', type: 'success', message: 'Status anomali berhasil diperbarui dan dicatat di Jejak Audit.');
    }

    public function render(): View
    {
        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->get();
        $selectedPeriod = $this->periodId !== ''
            ? $periods->firstWhere('id', (int) $this->periodId)
            : $periods->first();

        $alerts = AnomalyAlert::query()
            ->with(['employee.department', 'period', 'resolver'])
            ->when($selectedPeriod, fn ($q) => $q->where('assessment_period_id', $selectedPeriod->id))
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->severityFilter !== '', fn ($q) => $q->where('severity', $this->severityFilter))
            ->orderByRaw("CASE severity WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        $periodAlertsBase = AnomalyAlert::query()
            ->when($selectedPeriod, fn ($q) => $q->where('assessment_period_id', $selectedPeriod->id));

        $stats = [
            'open' => (clone $periodAlertsBase)->where('status', AnomalyStatus::OPEN->value)->count(),
            'investigating' => (clone $periodAlertsBase)->where('status', AnomalyStatus::INVESTIGATING->value)->count(),
            'resolved' => (clone $periodAlertsBase)->whereIn('status', [AnomalyStatus::RESOLVED->value, AnomalyStatus::DISMISSED->value])->count(),
            'high_critical' => (clone $periodAlertsBase)->whereIn('severity', [AnomalySeverity::HIGH->value, AnomalySeverity::CRITICAL->value])->where('status', AnomalyStatus::OPEN->value)->count(),
        ];

        $snapshotHealth = ['total' => 0, 'intact' => 0, 'corrupted' => 0];
        if ($selectedPeriod) {
            $snaps = AssessmentSnapshot::query()->where('assessment_period_id', $selectedPeriod->id)->get();
            $snapshotHealth['total'] = $snaps->count();
            foreach ($snaps as $s) {
                if ($s->verifyIntegrity()) {
                    $snapshotHealth['intact']++;
                } else {
                    $snapshotHealth['corrupted']++;
                }
            }
        }

        return view('livewire.governance.data-integrity-center', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'alerts' => $alerts,
            'stats' => $stats,
            'snapshotHealth' => $snapshotHealth,
            'severities' => AnomalySeverity::cases(),
            'statuses' => AnomalyStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'Integritas & Deteksi Anomali',
            'breadcrumbs' => [
                ['label' => 'Tata Kelola & Integritas'],
                ['label' => 'Integritas & Deteksi Anomali'],
            ],
        ]);
    }
}
