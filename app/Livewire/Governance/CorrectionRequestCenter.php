<?php

namespace App\Livewire\Governance;

use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\CorrectionStatus;
use App\Modules\Governance\Models\CorrectionRequest;
use App\Modules\Governance\Services\CorrectionRequestService;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hse\Models\SafetyViolation;
use App\Modules\Production\Models\ProductionRecord;
use App\Modules\Qc\Models\QcInspection;
use App\Modules\Scoring\Models\AssessmentPeriod;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Livewire\WithFileUploads;

class CorrectionRequestCenter extends Component
{
    use WithFileUploads;

    public string $statusFilter = '';

    public string $search = '';

    // Submit modal
    public bool $showSubmitModal = false;

    public string $employee_id = '';

    public string $assessment_period_id = '';

    public string $target_table = 'attendance_records';

    public string $target_record_id = '';

    public string $proposed_field = 'late_minutes';

    public string $proposed_value = '';

    public string $reason = '';

    public $evidence_file = null;

    // Review / Approval modal
    public bool $showReviewModal = false;

    public ?int $reviewingId = null;

    public string $review_notes = '';

    public function mount(): void
    {
        $user = Auth::user();
        abort_unless(
            $user && ($user->can('corrections.submit') || $user->can('corrections.view-any') || $user->can('corrections.approve')),
            403
        );

        $latest = AssessmentPeriod::query()->orderByDesc('end_date')->orderByDesc('id')->first();
        if ($latest) {
            $this->assessment_period_id = (string) $latest->id;
        }
        if ($user->employee_id) {
            $this->employee_id = (string) $user->employee_id;
        }
    }

    public function updatedTargetTable(): void
    {
        $this->target_record_id = '';
        $fields = CorrectionRequestService::ALLOWED_TARGET_FIELDS[$this->target_table] ?? [];
        $this->proposed_field = $fields[0] ?? '';
        $this->proposed_value = '';
    }

    public function updatedEmployeeId(): void
    {
        $this->target_record_id = '';
    }

    public function openSubmitModal(): void
    {
        abort_unless(Auth::user()?->can('corrections.submit'), 403);
        $this->resetValidation();
        $this->reset(['target_record_id', 'proposed_value', 'reason', 'evidence_file']);
        $this->target_table = 'attendance_records';
        $this->proposed_field = 'late_minutes';

        $user = Auth::user();
        if ($user && ! $user->can('corrections.view-any') && $user->employee_id) {
            $this->employee_id = (string) $user->employee_id;
        } elseif ($this->employee_id === '') {
            $firstEmp = Employee::query()->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])->orderBy('employee_code')->first();
            $this->employee_id = $firstEmp ? (string) $firstEmp->id : '';
        }

        $this->showSubmitModal = true;
    }

    public function submitCorrection(CorrectionRequestService $service): void
    {
        $user = Auth::user();
        abort_unless($user?->can('corrections.submit'), 403);

        if (! $user->can('corrections.view-any') && $user->employee_id) {
            $this->employee_id = (string) $user->employee_id;
        }

        $validated = $this->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'assessment_period_id' => ['nullable', 'exists:assessment_periods,id'],
            'target_table' => ['required', 'in:attendance_records,production_records,qc_inspections,safety_violations'],
            'target_record_id' => ['required', 'integer', 'min:1'],
            'proposed_field' => ['required', 'string'],
            'proposed_value' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:10', 'max:1000'],
            'evidence_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'target_record_id.required' => 'Pilih transaksi sumber yang akan dikoreksi.',
            'proposed_value.required' => 'Nilai usulan koreksi wajib diisi.',
            'reason.min' => 'Alasan koreksi minimal 10 karakter untuk kelengkapan audit.',
            'evidence_file.required' => 'Bukti pendukung (PDF/JPG/PNG) wajib diunggah dan akan di-hash SHA-256.',
        ]);

        $castedValue = $this->castProposedValue($validated['proposed_field'], $validated['proposed_value']);

        $correction = $service->submit([
            'employee_id' => (int) $validated['employee_id'],
            'assessment_period_id' => $validated['assessment_period_id'] ? (int) $validated['assessment_period_id'] : null,
            'target_table' => $validated['target_table'],
            'target_record_id' => (int) $validated['target_record_id'],
            'proposed_changes' => [$validated['proposed_field'] => $castedValue],
            'reason' => $validated['reason'],
        ], $this->evidence_file);

        $this->showSubmitModal = false;
        $this->dispatch('toast', type: 'success', message: "Permintaan koreksi {$correction->request_number} berhasil diajukan ke Tahap 1 (HRD Manager).");
    }

    public function openReviewModal(int $id): void
    {
        $this->resetValidation();
        $this->reviewingId = $id;
        $this->review_notes = '';
        $this->showReviewModal = true;
    }

    public function approveStep(CorrectionRequestService $service): void
    {
        abort_unless(Auth::user()?->can('corrections.approve'), 403);
        $this->validate([
            'review_notes' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'review_notes.required' => 'Catatan persetujuan wajib diisi untuk Jejak Audit.',
        ]);

        $correction = CorrectionRequest::query()->findOrFail($this->reviewingId);
        $updated = $service->approveActiveStep($correction, $this->review_notes);

        $this->showReviewModal = false;
        $this->reviewingId = null;

        $msg = $updated->status === CorrectionStatus::APPROVED_APPLIED
            ? "Koreksi {$updated->request_number} disetujui final, diterapkan ke transaksi sumber, dan Snapshot SHA-256 baru telah dihitung otomatis."
            : "Tahap 1 koreksi {$updated->request_number} disetujui dan diteruskan ke Tahap 2 (Manajemen).";

        $this->dispatch('toast', type: 'success', message: $msg);
    }

    public function rejectStep(CorrectionRequestService $service): void
    {
        abort_unless(Auth::user()?->can('corrections.approve'), 403);
        $this->validate([
            'review_notes' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'review_notes.required' => 'Alasan penolakan wajib diisi untuk Jejak Audit.',
        ]);

        $correction = CorrectionRequest::query()->findOrFail($this->reviewingId);
        $service->rejectActiveStep($correction, $this->review_notes);

        $this->showReviewModal = false;
        $this->reviewingId = null;
        $this->dispatch('toast', type: 'success', message: "Permintaan koreksi {$correction->request_number} ditolak dan dicatat di Jejak Audit.");
    }

    public function render(): View
    {
        $user = Auth::user();
        $canViewAny = $user && ($user->can('corrections.view-any') || $user->can('corrections.approve'));

        $baseQuery = CorrectionRequest::query()
            ->with(['employee.department', 'requester', 'period', 'approvalSteps.approver', 'evidenceAttachments'])
            ->when(! $canViewAny, fn ($q) => $q->where('requested_by', $user?->id))
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->when(trim($this->search) !== '', function ($q): void {
                $term = '%'.trim($this->search).'%';
                $q->where(function ($sub) use ($term): void {
                    $sub->where('request_number', 'ilike', $term)
                        ->orWhereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term));
                });
            });

        $requests = (clone $baseQuery)->orderByDesc('created_at')->limit(50)->get();

        $countsQuery = CorrectionRequest::query()->when(! $canViewAny, fn ($q) => $q->where('requested_by', $user?->id));
        $stats = [
            'pending_l1' => (clone $countsQuery)->where('status', CorrectionStatus::PENDING_L1->value)->count(),
            'pending_l2' => (clone $countsQuery)->where('status', CorrectionStatus::PENDING_L2->value)->count(),
            'approved_applied' => (clone $countsQuery)->where('status', CorrectionStatus::APPROVED_APPLIED->value)->count(),
            'rejected' => (clone $countsQuery)->where('status', CorrectionStatus::REJECTED->value)->count(),
        ];

        $reviewingCorrection = $this->reviewingId
            ? CorrectionRequest::query()->with(['employee', 'requester', 'period', 'approvalSteps.approver', 'evidenceAttachments'])->find($this->reviewingId)
            : null;

        $employees = $this->showSubmitModal
            ? ($canViewAny
                ? Employee::query()->whereIn('employment_status', [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value])->orderBy('full_name')->limit(200)->get(['id', 'employee_code', 'full_name'])
                : Employee::query()->where('id', $user?->employee_id)->get(['id', 'employee_code', 'full_name']))
            : collect();

        $periods = AssessmentPeriod::query()->orderByDesc('end_date')->get();

        $sourceRecords = $this->showSubmitModal && $this->employee_id !== ''
            ? $this->loadCandidateSourceRecords((int) $this->employee_id, $this->target_table)
            : [];

        return view('livewire.governance.correction-request-center', [
            'requests' => $requests,
            'stats' => $stats,
            'reviewingCorrection' => $reviewingCorrection,
            'employees' => $employees,
            'periods' => $periods,
            'sourceRecords' => $sourceRecords,
            'allowedFields' => CorrectionRequestService::ALLOWED_TARGET_FIELDS[$this->target_table] ?? [],
            'statuses' => CorrectionStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'Koreksi Data & Persetujuan',
            'breadcrumbs' => [
                ['label' => 'Tata Kelola & Integritas'],
                ['label' => 'Koreksi Data & Persetujuan'],
            ],
        ]);
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    private function loadCandidateSourceRecords(int $employeeId, string $table): array
    {
        return match ($table) {
            'attendance_records' => AttendanceRecord::query()
                ->where('employee_id', $employeeId)
                ->orderByDesc('attendance_date')
                ->limit(15)
                ->get()
                ->map(fn (AttendanceRecord $r): array => [
                    'id' => $r->id,
                    'label' => "#{$r->id} · {$r->attendance_date->format('d M Y')} · {$r->status->label()} (Telat: {$r->late_minutes} mnt)",
                ])->all(),
            'production_records' => ProductionRecord::query()
                ->where('employee_id', $employeeId)
                ->orderByDesc('record_date')
                ->limit(15)
                ->get()
                ->map(fn (ProductionRecord $r): array => [
                    'id' => $r->id,
                    'label' => "#{$r->id} · {$r->record_date->format('d M Y')} · Output: {$r->actual_output} pcs (Rework: {$r->rework_qty})",
                ])->all(),
            'qc_inspections' => QcInspection::query()
                ->where('employee_id', $employeeId)
                ->orderByDesc('inspection_date')
                ->limit(15)
                ->get()
                ->map(fn (QcInspection $r): array => [
                    'id' => $r->id,
                    'label' => "#{$r->id} · {$r->inspection_date->format('d M Y')} · Qty: {$r->inspection_qty} (FPY: {$r->passed_first_pass_qty})",
                ])->all(),
            'safety_violations' => SafetyViolation::query()
                ->where('employee_id', $employeeId)
                ->orderByDesc('violation_date')
                ->limit(15)
                ->get()
                ->map(fn (SafetyViolation $r): array => [
                    'id' => $r->id,
                    'label' => "#{$r->id} · {$r->violation_date->format('d M Y')} · {$r->severity->label()} ({$r->status->label()})",
                ])->all(),
            default => [],
        };
    }

    private function castProposedValue(string $field, string $value): mixed
    {
        if (in_array($field, ['late_minutes', 'early_leave_minutes', 'actual_work_minutes', 'actual_output', 'rework_qty', 'inspection_qty', 'passed_first_pass_qty', 'self_detected_qty'], true)) {
            return (int) $value;
        }
        if (in_array($field, ['sop_compliance_flag', 'order_completed_on_time', 'quality_compliance_flag'], true)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        return trim($value);
    }
}
