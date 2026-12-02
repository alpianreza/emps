<?php

namespace App\Livewire\Ranking;

use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\PermanentEmployment\Services\EmployeeRankingService;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class EmployeeRankingCenter extends Component
{
    public ?int $selectedPeriodId = null;

    public string $basis = 'cumulative'; // cumulative | period

    public string $filterDepartmentId = '';

    public string $filterSectionId = '';

    public string $filterPositionId = '';

    public string $filterTenureBand = '';

    public string $search = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('ranking.view'), 403);

        $latest = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        $this->selectedPeriodId = $latest?->id;
    }

    public function updatedFilterDepartmentId(): void
    {
        $this->filterSectionId = '';
        $this->filterPositionId = '';
    }

    public function updatedFilterSectionId(): void
    {
        $this->filterPositionId = '';
    }

    public function render(EmployeeRankingService $rankingService): View
    {
        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->get();
        $selectedPeriod = $this->selectedPeriodId
            ? $periods->firstWhere('id', $this->selectedPeriodId)
            : $periods->first();

        $ranking = $selectedPeriod
            ? $rankingService->rankPeers($selectedPeriod, [
                'department_id' => $this->filterDepartmentId,
                'section_id' => $this->filterSectionId,
                'position_id' => $this->filterPositionId,
                'tenure_band' => $this->filterTenureBand,
                'basis' => $this->basis,
                'search' => $this->search,
            ])
            : [
                'basis' => $this->basis,
                'peer_count' => 0,
                'pending_count' => 0,
                'peer_average' => null,
                'top_score' => null,
                'ranked' => [],
                'unranked_pending' => [],
            ];

        $sections = $this->filterDepartmentId !== ''
            ? Section::query()->where('department_id', (int) $this->filterDepartmentId)->where('is_active', true)->orderBy('name')->get()
            : Section::query()->where('is_active', true)->orderBy('name')->get();

        $positions = Position::query()
            ->where('is_active', true)
            ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
            ->when($this->filterSectionId !== '', fn ($q) => $q->where('section_id', (int) $this->filterSectionId))
            ->orderBy('name')
            ->get();

        return view('livewire.ranking.employee-ranking-center', [
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'ranking' => $ranking,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'sections' => $sections,
            'positions' => $positions,
        ])->layout('layouts.app', [
            'title' => 'Peringkat Karyawan (Peer Group)',
            'breadcrumbs' => [
                ['label' => 'Evaluasi & Keputusan'],
                ['label' => 'Peringkat Karyawan'],
            ],
        ]);
    }
}
