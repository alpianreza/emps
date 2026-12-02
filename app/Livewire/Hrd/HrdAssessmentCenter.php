<?php

namespace App\Livewire\Hrd;

use App\Livewire\Concerns\HasEmployeePicker;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Models\Employee;
use App\Modules\Hrd\Enums\AttendanceStatus;
use App\Modules\Hrd\Enums\DisciplinaryLetterType;
use App\Modules\Hrd\Enums\LeaveApprovalStatus;
use App\Modules\Hrd\Enums\LeaveType;
use App\Modules\Hrd\Enums\TrainingCategory;
use App\Modules\Hrd\Enums\TrainingCompletionStatus;
use App\Modules\Hrd\Models\AttendanceRecord;
use App\Modules\Hrd\Models\DisciplinaryRecord;
use App\Modules\Hrd\Models\LeaveRecord;
use App\Modules\Hrd\Models\TrainingRecord;
use App\Modules\Hrd\Services\DailyAbsenceExcelImportService;
use App\Modules\Hrd\Services\HrdScoringService;
use App\Modules\Hrd\Services\HrdService;
use App\Modules\Organization\Models\Department;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class HrdAssessmentCenter extends Component
{
    use HasEmployeePicker;
    use WithFileUploads;
    use WithPagination;

    public string $activeTab = 'scores';

    public string $selectedMonth = '2026-11';

    public string $search = '';

    public string $filterDepartmentId = '';

    public string $filterAttendanceStatus = '';

    // Breakdown Drawer
    public ?int $detailEmployeeId = null;

    // Schedule Generator Modal
    public bool $showScheduleModal = false;

    public string $sched_shift_code = 'SHIFT-1';

    public string $sched_start = '07:30';

    public string $sched_end = '16:30';

    public int $sched_break_minutes = 60;

    public bool $sched_include_saturday = false;

    // Manual/Verified Attendance Modal
    public bool $showAttendanceModal = false;

    public string $att_employee_id = '';

    public string $att_date = '';

    public string $att_clock_in = '07:25';

    public string $att_clock_out = '16:30';

    public string $att_status = '';

    public string $att_notes = '';

    // Fingerprint CSV Import Modal
    public bool $showImportModal = false;

    public $csv_file = null;

    /** @var array<string, mixed>|null */
    public ?array $importResult = null;

    // Daily Absence Excel (.xlsx) Reconciliation Import Modal
    public bool $showAbsenceExcelModal = false;

    public $absence_excel_file = null;

    public bool $absence_filter_selected_month = true;

    /** @var array<string, mixed>|null */
    public ?array $absencePreview = null;

    /** @var array<string, mixed>|null */
    public ?array $absenceImportResult = null;

    // Leave Modal
    public bool $showLeaveModal = false;

    public string $leave_employee_id = '';

    public string $leave_type = 'annual';

    public string $leave_start_date = '';

    public string $leave_end_date = '';

    public string $leave_reason = '';

    public bool $leave_auto_approve = true;

    public $leave_document = null;

    // Disciplinary Modal
    public bool $showDisciplinaryModal = false;

    public string $disc_employee_id = '';

    public string $disc_letter_type = 'sp1';

    public string $disc_letter_number = '';

    public string $disc_issued_date = '';

    public string $disc_valid_until = '';

    public string $disc_violation_category = '';

    public string $disc_description = '';

    public $disc_document = null;

    // Revoke Disciplinary Modal
    public bool $showRevokeModal = false;

    public ?int $revokingRecordId = null;

    public string $revoke_reason = '';

    // Training Modal
    public bool $showTrainingModal = false;

    public ?int $editingTrainingId = null;

    public string $trn_employee_id = '';

    public string $trn_code = '';

    public string $trn_name = '';

    public string $trn_category = 'sop';

    public string $trn_scheduled_date = '';

    public string $trn_completed_date = '';

    public bool $trn_is_mandatory = true;

    public string $trn_status = 'completed';

    public string $trn_score = '';

    public string $trn_notes = '';

    public function mount(): void
    {
        abort_unless(Auth::user()?->can('hrd.view'), 403);
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['scores', 'attendance', 'leaves', 'disciplinary', 'training'], true)) {
            $this->activeTab = $tab;
            $this->resetPage();
        }
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingSelectedMonth(): void
    {
        $this->resetPage();
    }

    public function updatingFilterDepartmentId(): void
    {
        $this->resetPage();
    }

    public function updatingFilterAttendanceStatus(): void
    {
        $this->resetPage();
    }

    public function openDetail(int $employeeId): void
    {
        $this->detailEmployeeId = $employeeId;
    }

    public function closeDetail(): void
    {
        $this->detailEmployeeId = null;
    }

    // --- Schedule Generator ---
    public function openScheduleModal(): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->showScheduleModal = true;
    }

    public function generateSchedules(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);

        $this->validate([
            'sched_shift_code' => ['required', 'string', 'max:30'],
            'sched_start' => ['required', 'date_format:H:i'],
            'sched_end' => ['required', 'date_format:H:i', 'after:sched_start'],
            'sched_break_minutes' => ['required', 'integer', 'min:0', 'max:180'],
        ]);

        [$year, $month] = $this->parseYearMonth();

        $count = $hrdService->generateMonthlySchedules(
            year: $year,
            month: $month,
            shiftCode: $this->sched_shift_code,
            scheduledStart: $this->sched_start.':00',
            scheduledEnd: $this->sched_end.':00',
            breakMinutes: $this->sched_break_minutes,
            includeSaturday: $this->sched_include_saturday,
            departmentId: $this->filterDepartmentId !== '' ? (int) $this->filterDepartmentId : null,
        );

        $this->showScheduleModal = false;
        $this->dispatch('toast', type: 'success', message: "Jadwal kerja periode {$this->selectedMonth} berhasil dibuat ({$count} baris jadwal).");
    }

    // --- Attendance Entry ---
    public function openAttendanceModal(): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->resetEmployeePicker();
        $this->att_employee_id = '';
        $this->att_date = Carbon::parse($this->selectedMonth.'-01')->toDateString();
        $this->att_clock_in = '07:25';
        $this->att_clock_out = '16:30';
        $this->att_status = '';
        $this->att_notes = '';
        $this->showAttendanceModal = true;
    }

    public function saveAttendance(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('att_employee_id');

        $validated = $this->validate([
            'att_employee_id' => ['required', 'exists:employees,id'],
            'att_date' => ['required', 'date'],
            'att_status' => ['nullable', Rule::enum(AttendanceStatus::class)],
            'att_clock_in' => ['nullable', 'date_format:H:i'],
            'att_clock_out' => ['nullable', 'date_format:H:i'],
            'att_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'att_employee_id.required' => 'Karyawan wajib dipilih.',
            'att_date.required' => 'Tanggal absensi wajib diisi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['att_employee_id']);

        $hrdService->recordAttendance($employee, [
            'attendance_date' => $validated['att_date'],
            'clock_in' => $validated['att_clock_in'] ?: null,
            'clock_out' => $validated['att_clock_out'] ?: null,
            'status' => $validated['att_status'] ?: null,
            'source' => 'manual_verified',
            'notes' => $validated['att_notes'] ?: 'Pencatatan terverifikasi oleh HRD',
        ]);

        $this->showAttendanceModal = false;
        $this->dispatch('toast', type: 'success', message: "Data absensi {$employee->full_name} berhasil dicatat dan direkonsiliasi.");
    }

    // --- Fingerprint CSV Import ---
    public function openImportModal(): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->csv_file = null;
        $this->importResult = null;
        $this->showImportModal = true;
    }

    public function runCsvImport(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);

        $this->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:20480'],
        ], [
            'csv_file.required' => 'Pilih file CSV log fingerprint terlebih dahulu.',
            'csv_file.mimes' => 'File harus berformat CSV atau TXT.',
            'csv_file.max' => 'Ukuran maksimal file CSV adalah 20 MB.',
        ]);

        $this->importResult = $hrdService->importFingerprintCsv($this->csv_file);
        $this->csv_file = null;

        if (($this->importResult['format'] ?? null) === 'raw_machine_csv') {
            $empCnt = number_format((int) ($this->importResult['matched_employees'] ?? 0));
            $recCnt = number_format((int) ($this->importResult['imported'] ?? 0));
            $this->dispatch('toast', type: 'success', message: "Impor mesin fingerprint selesai: {$empCnt} karyawan cocok, {$recCnt} catatan absensi harian tersimpan.");
        } else {
            $this->dispatch('toast', type: 'success', message: "Impor selesai: {$this->importResult['imported']} berhasil, {$this->importResult['skipped']} dilewati.");
        }
    }

    // --- Daily Absence Excel (.xlsx) Reconciliation Import ---
    public function openAbsenceExcelModal(): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->absence_excel_file = null;
        $this->absence_filter_selected_month = true;
        $this->absencePreview = null;
        $this->absenceImportResult = null;
        $this->showAbsenceExcelModal = true;
    }

    public function updatedAbsenceExcelFile(): void
    {
        $this->absencePreview = null;
        $this->absenceImportResult = null;
    }

    public function updatedAbsenceFilterSelectedMonth(): void
    {
        $this->absencePreview = null;
        $this->absenceImportResult = null;
    }

    public function previewAbsenceExcel(DailyAbsenceExcelImportService $importService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);

        $this->validate([
            'absence_excel_file' => ['required', 'file', 'mimes:xlsx,xls', 'max:15360'],
        ], [
            'absence_excel_file.required' => 'Pilih file Excel rekap absensi harian (.xlsx) terlebih dahulu.',
            'absence_excel_file.mimes' => 'File harus berformat Excel (.xlsx atau .xls).',
            'absence_excel_file.max' => 'Ukuran maksimal file Excel adalah 15 MB.',
        ]);

        $filterMonth = $this->absence_filter_selected_month ? $this->selectedMonth : null;
        $this->absenceImportResult = null;
        $this->absencePreview = $importService->previewUploadedFile($this->absence_excel_file, $filterMonth);
    }

    public function runAbsenceExcelImport(DailyAbsenceExcelImportService $importService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);

        $this->validate([
            'absence_excel_file' => ['required', 'file', 'mimes:xlsx,xls', 'max:15360'],
        ], [
            'absence_excel_file.required' => 'Pilih file Excel rekap absensi harian (.xlsx) terlebih dahulu.',
            'absence_excel_file.mimes' => 'File harus berformat Excel (.xlsx atau .xls).',
            'absence_excel_file.max' => 'Ukuran maksimal file Excel adalah 15 MB.',
        ]);

        $filterMonth = $this->absence_filter_selected_month ? $this->selectedMonth : null;
        $result = $importService->importUploadedFile($this->absence_excel_file, $filterMonth, Auth::id());

        $this->absenceImportResult = $result;
        $this->absencePreview = null;
        $this->absence_excel_file = null;

        $written = number_format((int) ($result['records_to_write'] ?? 0));
        $reconciled = number_format((int) ($result['reconciled_from_absent'] ?? 0));
        $retro = (int) ($result['retroactive_reclassifications_count'] ?? 0);
        $conflicts = (int) ($result['conflicts_count'] ?? 0);

        $msg = "Rekonsiliasi rekap absensi selesai: {$written} catatan tersimpan ({$reconciled} dikoreksi dari Mangkir ke Sakit/Cuti";
        if ($retro > 0) {
            $msg .= ", termasuk {$retro} hari Alpa diubah otomatis ke Sakit dari keterangan 2x/3x+";
        }
        $msg .= ').';
        if ($conflicts > 0) {
            $msg .= " {$conflicts} konflik fingerprint dipertahankan untuk dicek HRD.";
        }

        $this->dispatch('toast', type: 'success', message: $msg);
    }

    // --- Leave Management ---
    public function openLeaveModal(): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->reset(['leave_employee_id', 'leave_reason', 'leave_document']);
        $this->resetEmployeePicker();
        $this->leave_type = LeaveType::ANNUAL->value;
        $this->leave_start_date = now()->toDateString();
        $this->leave_end_date = now()->toDateString();
        $this->leave_auto_approve = true;
        $this->showLeaveModal = true;
    }

    public function saveLeave(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('leave_employee_id');

        $validated = $this->validate([
            'leave_employee_id' => ['required', 'exists:employees,id'],
            'leave_type' => ['required', Rule::enum(LeaveType::class)],
            'leave_start_date' => ['required', 'date'],
            'leave_end_date' => ['required', 'date', 'after_or_equal:leave_start_date'],
            'leave_reason' => ['required', 'string', 'min:5', 'max:500'],
            'leave_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'leave_employee_id.required' => 'Karyawan wajib dipilih.',
            'leave_end_date.after_or_equal' => 'Tanggal selesai cuti harus sama atau setelah tanggal mulai.',
            'leave_reason.required' => 'Alasan cuti / izin wajib diisi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['leave_employee_id']);

        $hrdService->createLeaveRecord($employee, [
            'leave_type' => $validated['leave_type'],
            'start_date' => $validated['leave_start_date'],
            'end_date' => $validated['leave_end_date'],
            'reason' => $validated['leave_reason'],
        ], $this->leave_document, $this->leave_auto_approve);

        $this->showLeaveModal = false;
        $this->dispatch('toast', type: 'success', message: "Data cuti/izin {$employee->full_name} berhasil dicatat tanpa mengurangi skor kehadiran.");
    }

    public function approveLeave(int $leaveId, HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $leave = LeaveRecord::query()->with('employee')->findOrFail($leaveId);
        $hrdService->decideLeave($leave, LeaveApprovalStatus::APPROVED, 'Disetujui oleh HRD — disinkronkan ke absensi tanpa penalti.');
        $this->dispatch('toast', type: 'success', message: "Cuti {$leave->employee->full_name} disetujui dan disinkronkan.");
    }

    public function rejectLeave(int $leaveId, HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $leave = LeaveRecord::query()->with('employee')->findOrFail($leaveId);
        $hrdService->decideLeave($leave, LeaveApprovalStatus::REJECTED, 'Pengajuan cuti ditolak oleh HRD.');
        $this->dispatch('toast', type: 'success', message: "Pengajuan cuti {$leave->employee->full_name} ditolak.");
    }

    // --- Disciplinary (Official SP) ---
    public function openDisciplinaryModal(): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->reset(['disc_employee_id', 'disc_letter_number', 'disc_violation_category', 'disc_description', 'disc_document']);
        $this->resetEmployeePicker();
        $this->disc_letter_type = DisciplinaryLetterType::SP1->value;
        $this->disc_issued_date = now()->toDateString();
        $this->disc_valid_until = now()->addMonths(6)->toDateString();
        $this->showDisciplinaryModal = true;
    }

    public function saveDisciplinary(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('disc_employee_id');

        $validated = $this->validate([
            'disc_employee_id' => ['required', 'exists:employees,id'],
            'disc_letter_type' => ['required', Rule::enum(DisciplinaryLetterType::class)],
            'disc_letter_number' => ['required', 'string', 'max:80', 'unique:disciplinary_records,letter_number'],
            'disc_issued_date' => ['required', 'date'],
            'disc_valid_until' => ['nullable', 'date', 'after_or_equal:disc_issued_date'],
            'disc_violation_category' => ['required', 'string', 'max:100'],
            'disc_description' => ['required', 'string', 'min:5', 'max:1000'],
            'disc_document' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ], [
            'disc_letter_number.required' => 'Nomor surat resmi SP wajib diisi.',
            'disc_letter_number.unique' => 'Nomor surat tersebut sudah terdaftar.',
            'disc_violation_category.required' => 'Kategori pelanggaran wajib diisi.',
            'disc_description.required' => 'Uraian pelanggaran wajib diisi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['disc_employee_id']);

        $hrdService->issueDisciplinaryRecord($employee, [
            'letter_type' => $validated['disc_letter_type'],
            'letter_number' => $validated['disc_letter_number'],
            'issued_date' => $validated['disc_issued_date'],
            'valid_until' => $validated['disc_valid_until'] ?: null,
            'violation_category' => $validated['disc_violation_category'],
            'description' => $validated['disc_description'],
        ], $this->disc_document);

        $this->showDisciplinaryModal = false;
        $this->dispatch('toast', type: 'success', message: "Catatan disiplin resmi {$validated['disc_letter_number']} berhasil diterbitkan.");
    }

    public function openRevokeModal(int $recordId): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->revokingRecordId = $recordId;
        $this->revoke_reason = '';
        $this->showRevokeModal = true;
    }

    public function confirmRevoke(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);

        $this->validate([
            'revoke_reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'revoke_reason.required' => 'Alasan resmi pencabutan SP wajib diisi untuk audit trail.',
        ]);

        $record = DisciplinaryRecord::query()->findOrFail($this->revokingRecordId);
        $hrdService->revokeDisciplinaryRecord($record, $this->revoke_reason);

        $this->showRevokeModal = false;
        $this->dispatch('toast', type: 'success', message: "Surat {$record->letter_number} telah dicabut (tidak lagi memotong skor).");
    }

    // --- Training Records ---
    public function openTrainingModal(?int $id = null): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resetValidation();
        $this->resetEmployeePicker();
        $this->editingTrainingId = $id;

        if ($id) {
            $trn = TrainingRecord::query()->findOrFail($id);
            $this->pickEmployee('trn_employee_id', (int) $trn->employee_id);
            $this->trn_code = $trn->training_code;
            $this->trn_name = $trn->training_name;
            $this->trn_category = $trn->category->value;
            $this->trn_scheduled_date = $trn->scheduled_date->toDateString();
            $this->trn_completed_date = $trn->completed_date?->toDateString() ?? '';
            $this->trn_is_mandatory = $trn->is_mandatory;
            $this->trn_status = $trn->completion_status->value;
            $this->trn_score = $trn->score !== null ? (string) $trn->score : '';
            $this->trn_notes = (string) ($trn->notes ?? '');
        } else {
            $this->reset(['trn_employee_id', 'trn_code', 'trn_name', 'trn_completed_date', 'trn_score', 'trn_notes']);
            $this->trn_category = TrainingCategory::SOP->value;
            $this->trn_scheduled_date = Carbon::parse($this->selectedMonth.'-10')->toDateString();
            $this->trn_is_mandatory = true;
            $this->trn_status = TrainingCompletionStatus::COMPLETED->value;
        }

        $this->showTrainingModal = true;
    }

    public function saveTraining(HrdService $hrdService): void
    {
        abort_unless(Auth::user()?->can('hrd.manage'), 403);
        $this->resolveEmployeeFromPickerQuery('trn_employee_id');

        $validated = $this->validate([
            'trn_employee_id' => ['required', 'exists:employees,id'],
            'trn_code' => ['required', 'string', 'max:50'],
            'trn_name' => ['required', 'string', 'max:160'],
            'trn_category' => ['required', Rule::enum(TrainingCategory::class)],
            'trn_scheduled_date' => ['required', 'date'],
            'trn_completed_date' => ['nullable', 'date'],
            'trn_status' => ['required', Rule::enum(TrainingCompletionStatus::class)],
            'trn_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'trn_notes' => ['nullable', 'string', 'max:500'],
        ], [
            'trn_employee_id.required' => 'Karyawan wajib dipilih.',
            'trn_code.required' => 'Kode pelatihan wajib diisi.',
            'trn_name.required' => 'Nama pelatihan wajib diisi.',
        ]);

        $employee = Employee::query()->findOrFail((int) $validated['trn_employee_id']);
        $existing = $this->editingTrainingId ? TrainingRecord::query()->findOrFail($this->editingTrainingId) : null;

        $hrdService->saveTrainingRecord($employee, [
            'training_code' => $validated['trn_code'],
            'training_name' => $validated['trn_name'],
            'category' => $validated['trn_category'],
            'scheduled_date' => $validated['trn_scheduled_date'],
            'completed_date' => $validated['trn_completed_date'] ?: null,
            'is_mandatory' => $this->trn_is_mandatory,
            'completion_status' => $validated['trn_status'],
            'score' => $validated['trn_score'],
            'notes' => $validated['trn_notes'] ?: null,
        ], $existing);

        $this->showTrainingModal = false;
        $this->dispatch('toast', type: 'success', message: "Catatan pelatihan {$employee->full_name} berhasil disimpan.");
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function parseYearMonth(): array
    {
        $dt = Carbon::createFromFormat('Y-m', $this->selectedMonth) ?: now();

        return [(int) $dt->year, (int) $dt->month];
    }

    public function render(HrdScoringService $scoringService): View
    {
        [$year, $month] = $this->parseYearMonth();
        $periodStart = Carbon::createFromDate($year, $month, 1)->startOfDay();
        $periodEnd = $periodStart->copy()->endOfMonth()->startOfDay();
        $term = '%'.trim($this->search).'%';

        $activeStatuses = [EmploymentStatus::ACTIVE->value, EmploymentStatus::PROBATION->value];
        $startStr = $periodStart->toDateString();
        $endStr = $periodEnd->toDateString();

        $baseEmpQuery = Employee::query()
            ->with(['department', 'position'])
            ->whereIn('employment_status', $activeStatuses)
            ->when($this->filterDepartmentId !== '', fn ($q) => $q->where('department_id', (int) $this->filterDepartmentId))
            ->when($this->search !== '', function ($q) use ($term): void {
                $q->where(function ($sub) use ($term): void {
                    $sub->where('full_name', 'ilike', $term)
                        ->orWhere('employee_code', 'ilike', $term);
                });
            });

        $totalEmployeesCount = (clone $baseEmpQuery)->count();

        // Exact count of employees with COMPLETE HRD attendance prerequisites (both schedules & attendance records in period) in 1 fast SQL query
        $completeCount = (clone $baseEmpQuery)
            ->whereExists(function ($q) use ($startStr, $endStr): void {
                $q->selectRaw('1')
                    ->from('attendance_records')
                    ->whereColumn('attendance_records.employee_id', 'employees.id')
                    ->whereDate('attendance_date', '>=', $startStr)
                    ->whereDate('attendance_date', '<=', $endStr);
            })
            ->whereExists(function ($q) use ($startStr, $endStr): void {
                $q->selectRaw('1')
                    ->from('attendance_schedules')
                    ->whereColumn('attendance_schedules.employee_id', 'employees.id')
                    ->where('is_working_day', true)
                    ->whereDate('work_date', '>=', $startStr)
                    ->whereDate('work_date', '<=', $endStr);
            })
            ->count();

        $pendingCount = max(0, $totalEmployeesCount - $completeCount);

        // Paginate score table (15/page), putting employees WITH attendance records first via EXISTS (fast even with 1,130+ rows!)
        $evaluatedRows = [];
        $employeesPaginator = null;
        $pageScoreSum = '0.00';
        $pageScoreCount = 0;

        if ($this->activeTab === 'scores') {
            $orderedQuery = (clone $baseEmpQuery)
                ->orderByRaw(
                    'CASE WHEN EXISTS (SELECT 1 FROM attendance_records ar WHERE ar.employee_id = employees.id AND ar.attendance_date BETWEEN ? AND ?) THEN 0 ELSE 1 END',
                    [$startStr, $endStr]
                )
                ->orderBy('employee_code');

            $employeesPaginator = $orderedQuery->paginate(15, ['*'], 'scoresPage');

            foreach ($employeesPaginator->items() as $emp) {
                $ev = $scoringService->evaluate($emp, $periodStart, $periodEnd);
                $evaluatedRows[] = [
                    'employee' => $emp,
                    'evaluation' => $ev,
                ];
                if ($ev['is_complete'] && $ev['total_score'] !== null) {
                    $pageScoreCount++;
                    $pageScoreSum = bcadd($pageScoreSum, $ev['total_score'], 4);
                }
            }
        }

        $avgHrdScore = $pageScoreCount > 0 ? bcdiv($pageScoreSum, (string) $pageScoreCount, 2) : null;

        $detailRow = null;
        if ($this->detailEmployeeId) {
            $detailEmp = Employee::query()->with(['department', 'section', 'position'])->find($this->detailEmployeeId);
            if ($detailEmp) {
                $detailRow = [
                    'employee' => $detailEmp,
                    'evaluation' => $scoringService->evaluate($detailEmp, $periodStart, $periodEnd),
                ];
            }
        }

        $attendanceLogs = $this->activeTab === 'attendance'
            ? AttendanceRecord::query()
                ->with(['employee.department', 'employee.section'])
                ->whereDate('attendance_date', '>=', $periodStart->toDateString())
                ->whereDate('attendance_date', '<=', $periodEnd->toDateString())
                ->when($this->filterAttendanceStatus !== '', fn ($q) => $q->where('status', $this->filterAttendanceStatus))
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->filterDepartmentId)))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('attendance_date')
                ->orderBy('employee_id')
                ->paginate(15)
            : null;

        $leaveRecords = $this->activeTab === 'leaves'
            ? LeaveRecord::query()
                ->with(['employee.department', 'approvedByUser'])
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->filterDepartmentId)))
                ->when($this->search !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term)))
                ->orderByDesc('start_date')
                ->paginate(15)
            : null;

        $disciplinaryRecords = $this->activeTab === 'disciplinary'
            ? DisciplinaryRecord::query()
                ->with(['employee.department', 'issuedByUser'])
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->filterDepartmentId)))
                ->when($this->search !== '', function ($q) use ($term): void {
                    $q->where('letter_number', 'ilike', $term)
                        ->orWhereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term));
                })
                ->orderByDesc('issued_date')
                ->paginate(15)
            : null;

        $trainingRecords = $this->activeTab === 'training'
            ? TrainingRecord::query()
                ->with(['employee.department'])
                ->when($this->filterDepartmentId !== '', fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('department_id', (int) $this->filterDepartmentId)))
                ->when($this->search !== '', function ($q) use ($term): void {
                    $q->where('training_name', 'ilike', $term)
                        ->orWhere('training_code', 'ilike', $term)
                        ->orWhereHas('employee', fn ($e) => $e->where('full_name', 'ilike', $term)->orWhere('employee_code', 'ilike', $term));
                })
                ->orderByDesc('scheduled_date')
                ->paginate(15)
            : null;

        $pendingLeaveCount = LeaveRecord::query()->where('approval_status', LeaveApprovalStatus::PENDING->value)->count();
        $activeSpCount = DisciplinaryRecord::query()
            ->where('status', 'active')
            ->whereDate('issued_date', '<=', $periodEnd->toDateString())
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhereDate('valid_until', '>=', $periodStart->toDateString()))
            ->count();

        $anyModalOpen = $this->showAttendanceModal || $this->showLeaveModal || $this->showDisciplinaryModal || $this->showTrainingModal;
        $pickerSelectedId = match (true) {
            $this->showAttendanceModal => $this->att_employee_id,
            $this->showLeaveModal => $this->leave_employee_id,
            $this->showDisciplinaryModal => $this->disc_employee_id,
            $this->showTrainingModal => $this->trn_employee_id,
            default => '',
        };
        $pickerSuggestions = $this->searchEmployeesForPicker($anyModalOpen, $pickerSelectedId);
        $pickerSelectedLabel = $this->resolvePickerDisplayLabel($pickerSelectedId);

        return view('livewire.hrd.hrd-assessment-center', [
            'periodLabel' => $periodStart->translatedFormat('F Y'),
            'evaluatedRows' => $evaluatedRows,
            'employeesPaginator' => $employeesPaginator,
            'completeCount' => $completeCount,
            'pendingCount' => $pendingCount,
            'avgHrdScore' => $avgHrdScore,
            'pendingLeaveCount' => $pendingLeaveCount,
            'activeSpCount' => $activeSpCount,
            'detailRow' => $detailRow,
            'attendanceLogs' => $attendanceLogs,
            'leaveRecords' => $leaveRecords,
            'disciplinaryRecords' => $disciplinaryRecords,
            'trainingRecords' => $trainingRecords,
            'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(),
            'pickerSuggestions' => $pickerSuggestions,
            'pickerSelectedLabel' => $pickerSelectedLabel,
            'attendanceStatuses' => AttendanceStatus::cases(),
            'leaveTypes' => LeaveType::cases(),
            'letterTypes' => DisciplinaryLetterType::cases(),
            'trainingCategories' => TrainingCategory::cases(),
            'trainingStatuses' => TrainingCompletionStatus::cases(),
        ])->layout('layouts.app', [
            'title' => 'Penilaian HRD (Data-Driven)',
            'breadcrumbs' => [
                ['label' => 'Penilaian Operasional'],
                ['label' => 'Penilaian HRD'],
            ],
        ]);
    }
}
