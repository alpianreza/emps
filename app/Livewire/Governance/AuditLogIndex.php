<?php

namespace App\Livewire\Governance;

use App\Modules\Governance\Models\AuditLog;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class AuditLogIndex extends Component
{
    use WithPagination;

    public string $search = '';

    public string $actionFilter = '';

    public ?int $selectedLogId = null;

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingActionFilter(): void
    {
        $this->resetPage();
    }

    public function openDetail(int $logId): void
    {
        $this->selectedLogId = $logId;
    }

    public function closeDetail(): void
    {
        $this->selectedLogId = null;
    }

    public function render(): View
    {
        $logs = AuditLog::query()
            ->with('user')
            ->when($this->search !== '', function ($q): void {
                $term = '%'.trim($this->search).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->where('action', 'ilike', $term)
                        ->orWhere('reason', 'ilike', $term)
                        ->orWhere('auditable_type', 'ilike', $term)
                        ->orWhere('approval_reference', 'ilike', $term)
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'ilike', $term)->orWhere('email', 'ilike', $term));
                });
            })
            ->when($this->actionFilter !== '', fn ($q) => $q->where('action', $this->actionFilter))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20);

        $actions = AuditLog::query()
            ->select('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action');

        $selectedLog = $this->selectedLogId
            ? AuditLog::query()->with('user')->find($this->selectedLogId)
            : null;

        return view('livewire.governance.audit-log-index', [
            'logs' => $logs,
            'actions' => $actions,
            'selectedLog' => $selectedLog,
        ])->layout('layouts.app', [
            'title' => 'Jejak Audit (Audit Trail)',
            'breadcrumbs' => [
                ['label' => 'Tata Kelola'],
                ['label' => 'Jejak Audit'],
            ],
        ]);
    }
}
