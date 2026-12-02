<?php

namespace App\Livewire\PermanentEmployment;

use App\Modules\Organization\Models\Department;
use App\Modules\PermanentEmployment\Enums\ManagementDecision;
use App\Modules\PermanentEmployment\Enums\SystemRecommendation;
use App\Modules\PermanentEmployment\Models\PermanentRecommendation;
use App\Modules\PermanentEmployment\Services\PermanentRecommendationService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;

class PermanentRecommendationCenter extends Component
{
    public ?int $selectedPeriodId = null;

    public string $search = '';

    public string $filterDepartmentId = '';

    public string $filterSystemRec = '';

    public string $filterDecision = '';

    // Detail Eligibility Gate Drawer
    public ?int $detailRecId = null;

    // Management Decision Modal
    public bool $showDecisionModal = false;

    public ?int $decidingRecId = null;

    public string $decidingSummary = '';

    public bool $decidingIsDataComplete = false;

    public string $dec_decision = 'approved_permanent';

    public string $dec_decree_number = '';

    public string $dec_notes = '';

    public bool $dec_execute_conversion = true;

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('kartap.view'), 403);

        $latest = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        $this->selectedPeriodId = $latest?->id;
    }

    public function generateRecommendations(PermanentRecommendationService $service): void
    {
        abort_unless(Auth::user()?->can('kartap.review'), 403);
        $period = AssessmentPeriod::query()->findOrFail($this->selectedPeriodId);
        $summary = $service->generateForPeriod($period);

        $this->dispatch(
            'toast',
            type: 'success',
            message: "Evaluasi kelayakan selesai ({$summary['eligible_count']} layak PKWTT, {$summary['blocked_count']} diblokir data belum lengkap)."
        );
    }

    public function openDetail(int $recId): void
    {
        $this->detailRecId = $recId;
    }

    public function closeDetail(): void
    {
        $this->detailRecId = null;
    }

    public function openDecisionModal(int $recId): void
    {
        abort_unless(Auth::user()?->can('kartap.decide'), 403);

        $rec = PermanentRecommendation::query()->with(['employee', 'period'])->findOrFail($recId);
        $this->resetValidation();
        $this->decidingRecId = $rec->id;
        $this->decidingSummary = "{$rec->employee->full_name} ({$rec->employee->employee_code}) · Kumulatif: ".($rec->formattedCumulativeScore() ?? 'PENDING')." · {$rec->system_recommendation->shortLabel()}";
        $this->decidingIsDataComplete = $rec->is_data_complete;
        $this->dec_decision = $rec->is_data_complete && $rec->eligibility_passed
            ? ManagementDecision::APPROVED_PERMANENT->value
            : ManagementDecision::EXTEND_CONTRACT->value;
        $this->dec_decree_number = $rec->decree_number ?? sprintf('SK-PKWTT-%s-%s', now()->format('Y'), $rec->employee->employee_code);
        $this->dec_notes = (string) ($rec->decision_notes ?? '');
        $this->dec_execute_conversion = $rec->is_data_complete && $rec->eligibility_passed;
        $this->showDecisionModal = true;
    }

    public function submitDecision(PermanentRecommendationService $service): void
    {
        abort_unless(Auth::user()?->can('kartap.decide'), 403);

        $validated = $this->validate([
            'dec_decision' => ['required', Rule::in([
                ManagementDecision::APPROVED_PERMANENT->value,
                ManagementDecision::EXTEND_CONTRACT->value,
                ManagementDecision::DEFERRED->value,
                ManagementDecision::REJECTED->value,
            ])],
            'dec_decree_number' => ['nullable', 'string', 'max:80'],
            'dec_notes' => ['required', 'string', 'min:8', 'max:1000'],
        ], [
            'dec_notes.required' => 'Catatan resmi keputusan manajemen wajib diisi minimal 8 karakter.',
            'dec_notes.min' => 'Catatan resmi keputusan manajemen minimal 8 karakter.',
        ]);

        $rec = PermanentRecommendation::query()->with('employee')->findOrFail($this->decidingRecId);
        $decision = ManagementDecision::from($validated['dec_decision']);

        $updated = $service->recordManagementDecision(
            $rec,
            $decision,
            $validated['dec_notes'],
            $decision === ManagementDecision::APPROVED_PERMANENT ? ($validated['dec_decree_number'] ?: null) : null,
            $decision === ManagementDecision::APPROVED_PERMANENT && $this->dec_execute_conversion
        );

        $this->showDecisionModal = false;
        $this->dispatch('toast', type: 'success', message: "Keputusan manajemen untuk {$updated->employee->full_name} disimpan ({$updated->management_decision->shortLabel()}).");
    }

    public function render(): View
    {
        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->get();
        $selectedPeriod = $this->selectedPeriodId
            ? $periods->firstWhere('id', $this->selectedPeriodId)
            : $periods->first();

        $term = '%'.trim($this->search).'%';

        $allPeriodRecs = $selectedPeriod
            ? PermanentRecommendation::query()
                ->with(['employee.department', 'employee.section', 'employee.position', 'period', 'decidedByUser'])
                ->where('assessment_period_id', $selectedPeriod->id)
                ->orderByRaw('cumulative_score DESC NULLS LAST')
                ->orderBy('employee_id')
                ->get()
            : collect();

        $eligibleCount = $allPeriodRecs->where('eligibility_passed', true)->count();
        $reviewOrExtendCount = $allPeriodRecs->whereIn('system_recommendation', [
            SystemRecommendation::RECOMMEND_WITH_REVIEW,
            SystemRecommendation::EXTEND_CONTRACT,
        ])->count();
        $blockedCount = $allPeriodRecs->where('is_data_complete', false)->count();
        $decidedCount = $allPeriodRecs->where('management_decision', '!=', ManagementDecision::PENDING)->count();

        $filteredRecs = $allPeriodRecs->filter(function (PermanentRecommendation $rec) use ($term): bool {
            if ($this->filterDepartmentId !== '' && $rec->employee->department_id !== (int) $this->filterDepartmentId) {
                return false;
            }
            if ($this->filterSystemRec !== '' && $rec->system_recommendation->value !== $this->filterSystemRec) {
                return false;
            }
            if ($this->filterDecision !== '' && $rec->management_decision->value !== $this->filterDecision) {
                return false;
            }
            if ($this->search !== '') {
                $needle = strtolower(trim($this->search));
                if (! str_contains(strtolower($rec->employee->full_name), $needle) && ! str_contains(strtolower($rec->employee->employee_code), $needle)) {
                    return false;
                }
            }

            return true;
        })->values();

        $detailRec = $this->detailRecId
            ? PermanentRecommendation::query()
                ->with(['employee.department', 'employee.section', 'employee.position', 'period', 'decidedByUser'])
                ->find($this->detailRecId)
            : null;

        return view('livewire.permanent-employment.permanent-recommendation-center', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'recommendations' => $filteredRecs,
            'eligibleCount' => $eligibleCount,
            'reviewOrExtendCount' => $reviewOrExtendCount,
            'blockedCount' => $blockedCount,
            'decidedCount' => $decidedCount,
            'detailRec' => $detailRec,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'systemRecs' => SystemRecommendation::cases(),
            'decisions' => ManagementDecision::cases(),
        ])->layout('layouts.app', [
            'title' => 'Rekomendasi Pengangkatan Tetap (PKWTT)',
            'breadcrumbs' => [
                ['label' => 'Evaluasi & Keputusan'],
                ['label' => 'Pengangkatan Tetap (PKWTT)'],
            ],
        ]);
    }
}
