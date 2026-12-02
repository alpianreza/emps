<?php

namespace App\Livewire\Scoring;

use App\Modules\Organization\Models\Department;
use App\Modules\Scoring\Enums\CompletenessStatus;
use App\Modules\Scoring\Enums\PeriodStatus;
use App\Modules\Scoring\Enums\PeriodType;
use App\Modules\Scoring\Models\AssessmentPeriod;
use App\Modules\Scoring\Models\AssessmentResult;
use App\Modules\Scoring\Models\AssessmentSnapshot;
use App\Modules\Scoring\Services\AutomatedScoringEngine;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class ScoringEngineCenter extends Component
{
    use WithPagination;

    public ?int $selectedPeriodId = null;

    public string $search = '';

    public string $filterDepartmentId = '';

    public string $filterCompleteness = '';

    // Snapshot Inspector Drawer
    public ?int $detailResultId = null;

    public ?int $selectedSnapshotId = null;

    // Create Period Modal
    public bool $showCreatePeriodModal = false;

    public string $per_code = '';

    public string $per_name = '';

    public string $per_type = 'monthly';

    public string $per_start_date = '';

    public string $per_end_date = '';

    // Run / Recalculate Modal
    public bool $showCalculateModal = false;

    public string $calc_reason = '';

    // Lock / Unlock Modal
    public bool $showLockModal = false;

    public string $lock_mode = 'lock'; // lock | unlock

    public string $lock_reason = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('scoring.view'), 403);

        $latestPeriod = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        $this->selectedPeriodId = $latestPeriod?->id;
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFilterDepartmentId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterCompleteness(): void
    {
        $this->resetPage();
    }

    public function updatingSelectedPeriodId(): void
    {
        $this->detailResultId = null;
        $this->selectedSnapshotId = null;
        $this->resetPage();
    }

    public function openSnapshot(int $resultId): void
    {
        $this->detailResultId = $resultId;
        $latestSnap = AssessmentSnapshot::query()
            ->where('assessment_result_id', $resultId)
            ->orderByDesc('version_number')
            ->first();
        $this->selectedSnapshotId = $latestSnap?->id;
    }

    public function selectSnapshotVersion(int $snapshotId): void
    {
        $this->selectedSnapshotId = $snapshotId;
    }

    public function closeSnapshot(): void
    {
        $this->detailResultId = null;
        $this->selectedSnapshotId = null;
    }

    // --- Create Period ---
    public function openCreatePeriodModal(): void
    {
        abort_unless(Auth::user()?->can('periods.manage'), 403);
        $this->resetValidation();
        $this->per_code = 'PER-2026-12';
        $this->per_name = 'Penilaian Kinerja Desember 2026';
        $this->per_type = PeriodType::MONTHLY->value;
        $this->per_start_date = '2026-12-01';
        $this->per_end_date = '2026-12-31';
        $this->showCreatePeriodModal = true;
    }

    public function savePeriod(AutomatedScoringEngine $engine): void
    {
        abort_unless(Auth::user()?->can('periods.manage'), 403);

        $validated = $this->validate([
            'per_code' => ['required', 'string', 'max:40', 'unique:assessment_periods,code'],
            'per_name' => ['required', 'string', 'max:140'],
            'per_type' => ['required', Rule::enum(PeriodType::class)],
            'per_start_date' => ['required', 'date'],
            'per_end_date' => ['required', 'date', 'after_or_equal:per_start_date'],
        ], [
            'per_code.unique' => 'Kode periode sudah terdaftar.',
            'per_end_date.after_or_equal' => 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai.',
        ]);

        $period = $engine->createPeriod([
            'code' => $validated['per_code'],
            'name' => $validated['per_name'],
            'period_type' => $validated['per_type'],
            'start_date' => $validated['per_start_date'],
            'end_date' => $validated['per_end_date'],
        ]);

        $this->selectedPeriodId = $period->id;
        $this->showCreatePeriodModal = false;
        $this->dispatch('toast', type: 'success', message: "Periode {$period->code} berhasil dibuat.");
    }

    // --- Run / Recalculate Period ---
    public function openCalculateModal(): void
    {
        abort_unless(Auth::user()?->can('scoring.run'), 403);
        $this->resetValidation();
        $this->calc_reason = 'Eksekusi kalkulasi otomatis dari data transaksi operasional terverifikasi.';
        $this->showCalculateModal = true;
    }

    public function runPeriodCalculation(AutomatedScoringEngine $engine): void
    {
        abort_unless(Auth::user()?->can('scoring.run'), 403);

        $validated = $this->validate([
            'calc_reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'calc_reason.required' => 'Alasan kalkulasi/rekalkulasi wajib dicatat untuk jejak audit.',
        ]);

        $period = AssessmentPeriod::query()->findOrFail($this->selectedPeriodId);
        $summary = $engine->calculatePeriod($period, null, $validated['calc_reason']);

        $this->showCalculateModal = false;
        $this->dispatch(
            'toast',
            type: 'success',
            message: "Kalkulasi selesai ({$summary['complete_count']} Complete, {$summary['pending_count']} Pending Assessment · Run {$summary['run_id']})."
        );
    }

    public function recalculateSingleEmployee(int $resultId, AutomatedScoringEngine $engine): void
    {
        abort_unless(Auth::user()?->can('scoring.run'), 403);

        $result = AssessmentResult::query()->with(['employee', 'period'])->findOrFail($resultId);
        $updated = $engine->calculateEmployeeForPeriod(
            $result->employee,
            $result->period,
            null,
            null,
            true,
            'Rekalkulasi individu otomatis setelah pembaruan transaksi sumber.'
        );

        $this->openSnapshot($updated->id);
        $this->dispatch('toast', type: 'success', message: "Skor {$result->employee->full_name} berhasil direkalkulasi (Snapshot v{$updated->latestSnapshot?->version_number}).");
    }

    // --- Lock / Special Super Admin Unlock ---
    public function openLockModal(string $mode): void
    {
        if ($mode === 'unlock') {
            abort_unless(Auth::user()?->can('periods.unlock'), 403);
        } else {
            abort_unless(Auth::user()?->can('periods.lock'), 403);
        }

        $this->resetValidation();
        $this->lock_mode = $mode === 'unlock' ? 'unlock' : 'lock';
        $this->lock_reason = '';
        $this->showLockModal = true;
    }

    public function submitPeriodLockAction(AutomatedScoringEngine $engine): void
    {
        if ($this->lock_mode === 'unlock') {
            abort_unless(Auth::user()?->can('periods.unlock'), 403);
        } else {
            abort_unless(Auth::user()?->can('periods.lock'), 403);
        }

        $validated = $this->validate([
            'lock_reason' => ['required', 'string', 'min:8', 'max:1000'],
        ], [
            'lock_reason.required' => 'Alasan resmi penguncian/pembukaan kunci wajib diisi minimal 8 karakter.',
            'lock_reason.min' => 'Alasan resmi minimal 8 karakter untuk jejak audit.',
        ]);

        $period = AssessmentPeriod::query()->findOrFail($this->selectedPeriodId);

        if ($this->lock_mode === 'unlock') {
            $engine->unlockPeriod($period, $validated['lock_reason']);
            $msg = "Periode {$period->code} dibuka kembali secara resmi dengan jejak audit Super Admin.";
        } else {
            $engine->lockPeriod($period, $validated['lock_reason']);
            $msg = "Periode {$period->code} dan seluruh transaksi operasionalnya resmi dikunci.";
        }

        $this->showLockModal = false;
        $this->dispatch('toast', type: 'success', message: $msg);
    }

    public function render(): View
    {
        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->get();
        $selectedPeriod = $this->selectedPeriodId
            ? $periods->firstWhere('id', $this->selectedPeriodId)
            : $periods->first();

        if ($selectedPeriod && $this->selectedPeriodId !== $selectedPeriod->id) {
            $this->selectedPeriodId = $selectedPeriod->id;
        }

        $term = '%'.trim($this->search).'%';

        $results = null;
        $completeCount = 0;
        $pendingCount = 0;
        $avgFinalScore = null;
        $snapshotsCount = 0;

        if ($selectedPeriod) {
            $allForStats = AssessmentResult::query()
                ->where('assessment_period_id', $selectedPeriod->id)
                ->get(['final_score', 'completeness_status']);

            $completeRows = $allForStats->where('completeness_status', CompletenessStatus::COMPLETE);
            $completeCount = $completeRows->count();
            $pendingCount = $allForStats->where('completeness_status', CompletenessStatus::PENDING_ASSESSMENT)->count();

            if ($completeCount > 0) {
                $sum = '0.0000';
                foreach ($completeRows as $cr) {
                    $sum = bcadd($sum, (string) $cr->final_score, 4);
                }
                $avgFinalScore = bcdiv($sum, (string) $completeCount, 2);
            }

            $snapshotsCount = AssessmentSnapshot::query()
                ->where('assessment_period_id', $selectedPeriod->id)
                ->count();

            $results = AssessmentResult::query()
                ->with(['employee', 'profile', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod', 'latestSnapshot'])
                ->where('assessment_period_id', $selectedPeriod->id)
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id_at_period', (int) $this->filterDepartmentId))
                ->when($this->filterCompleteness !== '', fn ($q) => $q->where('completeness_status', $this->filterCompleteness))
                ->when($this->search !== '', function ($q) use ($term): void {
                    $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term));
                })
                ->orderByRaw('final_score DESC NULLS LAST')
                ->orderBy('employee_id')
                ->paginate(15);
        }

        $detailResult = null;
        $detailSnapshots = collect();
        $activeSnapshot = null;
        $activeSnapshotValid = false;

        if ($this->detailResultId) {
            $detailResult = AssessmentResult::query()
                ->with(['employee', 'period', 'profile', 'departmentAtPeriod', 'sectionAtPeriod', 'positionAtPeriod', 'calculatedByUser'])
                ->find($this->detailResultId);

            if ($detailResult) {
                $detailSnapshots = AssessmentSnapshot::query()
                    ->with('createdByUser')
                    ->where('assessment_result_id', $detailResult->id)
                    ->orderByDesc('version_number')
                    ->get();

                $activeSnapshot = $this->selectedSnapshotId
                    ? ($detailSnapshots->firstWhere('id', $this->selectedSnapshotId) ?? $detailSnapshots->first())
                    : $detailSnapshots->first();

                if ($activeSnapshot) {
                    $activeSnapshotValid = $activeSnapshot->verifyIntegrity();
                }
            }
        }

        return view('livewire.scoring.scoring-engine-center', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'results' => $results,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgFinalScore' => $avgFinalScore,
            'snapshotsCount' => $snapshotsCount,
            'detailResult' => $detailResult,
            'detailSnapshots' => $detailSnapshots,
            'activeSnapshot' => $activeSnapshot,
            'activeSnapshotValid' => $activeSnapshotValid,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'periodTypes' => PeriodType::cases(),
        ])->layout('layouts.app', [
            'title' => 'Mesin Skor Otomatis',
            'breadcrumbs' => [
                ['label' => 'Evaluasi & Keputusan'],
                ['label' => 'Mesin Skor Otomatis'],
            ],
        ]);
    }
}
