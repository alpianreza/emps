<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Penilaian HRD Berbasis Data Operasional</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kalkulasi otomatis 7 indikator HRD dari log fingerprint, jadwal kerja, cuti resmi, SP resmi, pelatihan, dan kelengkapan administrasi.
            </p>
        </div>

        <div class="flex items-center gap-2 shrink-0">
            <label class="text-xs font-medium text-slate-600">Periode:</label>
            <input
                type="month"
                wire:model.live="selectedMonth"
                class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-900 focus:border-blue-600 focus:outline-none"
            >
        </div>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Skor HRD ({{ $selectedMonth }})</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgHrdScore !== null ? $avgHrdScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Otomatis dari 7 indikator · Tanpa edit manual</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Kelengkapan Data HRD</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs {{ $pendingCount > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                {{ $pendingCount > 0 ? "{$pendingCount} karyawan berstatus PENDING ASSESSMENT" : '100% data absensi periode lengkap' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Cuti Menunggu Persetujuan</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $pendingLeaveCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Cuti &amp; sakit sah dikecualikan dari penalti</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">SP Resmi Aktif (Periode)</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $activeSpCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Hanya SP berdokumen resmi &amp; belum kadaluarsa</p>
        </div>
    </div>

    <!-- Navigation Tabs & Filter Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    'scores' => 'Skor Otomatis HRD',
                    'attendance' => 'Absensi & Fingerprint',
                    'leaves' => 'Cuti & Sakit Resmi',
                    'disciplinary' => 'Catatan Disiplin (SP)',
                    'training' => 'Pelatihan (Training)',
                ] as $key => $label)
                    <button
                        type="button"
                        wire:click="setTab('{{ $key }}')"
                        class="rounded-lg px-3 py-2 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $activeTab === $key ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @can('hrd.manage')
                <div class="flex flex-wrap items-center gap-1.5">
                    @if ($activeTab === 'attendance' || $activeTab === 'scores')
                        <button type="button" wire:click="openScheduleModal" class="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap">
                            <x-lucide-calendar-days class="w-3.5 h-3.5" /> Generate Jadwal
                        </button>
                        <button type="button" wire:click="openImportModal" class="inline-flex items-center gap-1 rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer whitespace-nowrap">
                            <x-lucide-upload class="w-3.5 h-3.5" /> Impor Fingerprint CSV
                        </button>
                        <button type="button" wire:click="openAbsenceExcelModal" class="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-100 cursor-pointer whitespace-nowrap">
                            <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Impor Rekap Absen (.xlsx)
                        </button>
                        <button type="button" wire:click="openAttendanceModal" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-2.5 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Catat Absensi
                        </button>
                    @elseif ($activeTab === 'leaves')
                        <button type="button" wire:click="openAbsenceExcelModal" class="inline-flex items-center gap-1 rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1.5 text-xs font-medium text-emerald-700 hover:bg-emerald-100 cursor-pointer whitespace-nowrap">
                            <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Impor Rekap Absen (.xlsx)
                        </button>
                        <button type="button" wire:click="openLeaveModal" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Catat Cuti / Sakit Resmi
                        </button>
                    @elseif ($activeTab === 'disciplinary')
                        <button type="button" wire:click="openDisciplinaryModal" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Terbitkan SP Resmi
                        </button>
                    @elseif ($activeTab === 'training')
                        <button type="button" wire:click="openTrainingModal()" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Catat Pelatihan
                        </button>
                    @endif
                </div>
            @endcan
        </div>

        <div class="flex flex-wrap items-center gap-2.5 pt-2.5 border-t border-slate-100">
            <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-72">
                <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama, ID, nomor surat..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
            </div>

            <select wire:model.live="filterDepartmentId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                <option value="">Semua Departemen</option>
                @foreach ($departments as $dept)
                    <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                @endforeach
            </select>

            @if ($activeTab === 'attendance')
                <select wire:model.live="filterAttendanceStatus" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Status Kehadiran</option>
                    @foreach ($attendanceStatuses as $st)
                        <option value="{{ $st->value }}">{{ $st->label() }}</option>
                    @endforeach
                </select>
            @endif
        </div>
    </div>

    <!-- TAB 1: Automated 7-Indicator HRD Scores -->
    @if ($activeTab === 'scores')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
                <span>Bobot Indikator HRD: Kehadiran 25% · Ketepatan 20% · Disiplin 20% · Peraturan 10% · Pelatihan 10% · Administrasi 5% · Jam Kerja 10%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Attendance (25%)">ATT</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Punctuality (20%)">PNC</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Disciplinary Record (20%)">DSP</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Regulation Compliance (10%)">REG</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Training Completion (10%)">TRN</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Administrative Compliance (5%)">ADM</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Working Hour Compliance (10%)">WHC</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor HRD</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Rincian</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($evaluatedRows as $row)
                            @php
                                $emp = $row['employee'];
                                $ev = $row['evaluation'];
                                $ind = $ev['indicators'];
                            @endphp
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-3 py-2.5">
                                    <a href="{{ route('employees.show', $emp) }}" class="font-medium text-slate-900 hover:text-blue-700 block truncate max-w-[180px]">
                                        {{ $emp->full_name }}
                                    </a>
                                    <p class="text-[11px] text-slate-500 font-mono">{{ $emp->employee_code }} · {{ $emp->department->code }}</p>
                                </td>

                                @foreach (['HRD-ATT', 'HRD-PNC', 'HRD-DSP', 'HRD-REG', 'HRD-TRN', 'HRD-ADM', 'HRD-WHC'] as $code)
                                    <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">
                                        {{ $ind[$code]['score'] !== null ? number_format((float) $ind[$code]['score'], 1) : '—' }}
                                    </td>
                                @endforeach

                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    @if ($ev['is_complete'] && $ev['total_score'] !== null)
                                        @php
                                            $sc = (float) $ev['total_score'];
                                            $badgeColor = $sc >= 90
                                                ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20'
                                                : ($sc >= 80
                                                    ? 'bg-blue-50 text-blue-700 ring-blue-600/20'
                                                    : ($sc >= 70
                                                        ? 'bg-amber-50 text-amber-700 ring-amber-600/20'
                                                        : 'bg-red-50 text-red-700 ring-red-600/20'));
                                        @endphp
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-xs font-semibold ring-1 ring-inset tabular-nums {{ $badgeColor }}">
                                            {{ $ev['total_score'] }}
                                        </span>
                                        @if (! empty($ev['metrics']['alpha_score_cap_applied']))
                                            <span class="block text-[10px] font-medium text-red-600 mt-0.5">
                                                Cap Alpha ({{ $ev['metrics']['unexcused_absent_days'] }}h)
                                            </span>
                                        @endif
                                    @else
                                        <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20">
                                            PENDING
                                        </span>
                                    @endif
                                </td>

                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    <button
                                        type="button"
                                        wire:click="openDetail({{ $emp->id }})"
                                        class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                    >
                                        <x-lucide-calculator class="w-3.5 h-3.5" /> Rincian
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada karyawan cocok.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($employeesPaginator && $employeesPaginator->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $employeesPaginator->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 2: Attendance & Fingerprint Logs -->
    @if ($activeTab === 'attendance' && $attendanceLogs)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Masuk / Pulang</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Terlambat / Pulang Awal</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Menit Kerja</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Sumber</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($attendanceLogs as $log)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono text-slate-700 tabular-nums">{{ $log->attendance_date->format('d M Y') }}</td>
                                <td class="px-3 py-2.5">
                                    <p class="font-medium text-slate-900">{{ $log->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $log->employee->employee_code }} · {{ $log->employee->department->name }}</p>
                                </td>
                                <td class="px-3 py-2.5 font-mono tabular-nums text-slate-700">
                                    {{ $log->clock_in ? substr($log->clock_in, 0, 5) : '—' }} / {{ $log->clock_out ? substr($log->clock_out, 0, 5) : '—' }}
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums">
                                    <span class="{{ $log->late_minutes > 0 ? 'text-amber-700 font-semibold' : 'text-slate-400' }}">{{ $log->late_minutes }}m</span>
                                    /
                                    <span class="{{ $log->early_leave_minutes > 0 ? 'text-red-700 font-semibold' : 'text-slate-400' }}">{{ $log->early_leave_minutes }}m</span>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-800">{{ $log->actual_work_minutes }}m</td>
                                <td class="px-3 py-2.5 whitespace-nowrap">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $log->status->badgeClasses() }}">
                                        {{ $log->status->label() }}
                                    </span>
                                    @if (is_array($log->raw_payload) && ! empty($log->raw_payload['is_holiday_overtime']))
                                        <span class="ml-1 inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 text-[10px] font-medium text-indigo-700 ring-1 ring-inset ring-indigo-600/20">
                                            Lembur Libur
                                        </span>
                                    @elseif (is_array($log->raw_payload) && ! empty($log->raw_payload['is_morning_overtime']))
                                        <span class="ml-1 inline-flex items-center rounded-full bg-sky-50 px-2 py-0.5 text-[10px] font-medium text-sky-700 ring-1 ring-inset ring-sky-600/20">
                                            Lembur Pagi
                                        </span>
                                    @endif
                                </td>
                                <td class="px-3 py-2.5 text-[11px] text-slate-500">
                                    @if ($log->source === 'hrd_absence_excel')
                                        <span class="font-medium text-emerald-700">Rekap Absen HRD (XLSX)</span>
                                    @else
                                        <span class="font-mono text-slate-600">{{ $log->fingerprint_device_id ?? $log->source }}</span>
                                    @endif
                                    @if ($log->notes)
                                        <p class="text-[10px] text-slate-400 truncate max-w-[220px]" title="{{ $log->notes }}">{{ $log->notes }}</p>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada data absensi pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($attendanceLogs->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $attendanceLogs->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 3: Leave Management -->
    @if ($activeTab === 'leaves' && $leaveRecords)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Jenis Cuti / Izin</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal &amp; Durasi</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Alasan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($leaveRecords as $lv)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $lv->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $lv->employee->employee_code }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-800">{{ $lv->leave_type->label() }}</p>
                                    <span class="text-[10px] text-emerald-700 font-medium">Tidak mengurangi skor absensi</span>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap font-mono tabular-nums text-slate-700">
                                    {{ $lv->start_date->format('d M Y') }} – {{ $lv->end_date->format('d M Y') }} ({{ $lv->total_days }}h)
                                </td>
                                <td class="px-3 py-3 text-slate-600 max-w-xs">{{ $lv->reason }}</td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $lv->approval_status->badgeClasses() }}">
                                        {{ $lv->approval_status->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap text-right">
                                    <div class="inline-flex items-center gap-1">
                                        @if ($lv->document_path)
                                            <a href="{{ route('hrd.leaves.document', $lv) }}" class="rounded-md border border-slate-200 px-2 py-1 text-xs text-blue-700 hover:bg-slate-100">Berkas</a>
                                        @endif
                                        @can('hrd.manage')
                                            @if ($lv->approval_status === \App\Modules\Hrd\Enums\LeaveApprovalStatus::PENDING)
                                                <button type="button" wire:click="approveLeave({{ $lv->id }})" class="rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-medium text-white hover:bg-emerald-700 cursor-pointer">Setujui</button>
                                                <button type="button" wire:click="rejectLeave({{ $lv->id }})" class="rounded-md border border-red-200 px-2.5 py-1 text-xs font-medium text-red-700 hover:bg-red-50 cursor-pointer">Tolak</button>
                                            @endif
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada data cuti / sakit resmi tercatat.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($leaveRecords->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $leaveRecords->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 4: Official Disciplinary Records (SP) -->
    @if ($activeTab === 'disciplinary' && $disciplinaryRecords)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Nomor Surat &amp; Jenis</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Masa Berlaku</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Pelanggaran</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($disciplinaryRecords as $disc)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $disc->letter_type->badgeClasses() }}">
                                        {{ $disc->letter_type->label() }}
                                    </span>
                                    <p class="mt-1 font-mono text-[11px] text-slate-700">{{ $disc->letter_number }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $disc->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $disc->employee->employee_code }}</p>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap font-mono tabular-nums text-slate-700">
                                    {{ $disc->issued_date->format('d M Y') }} – {{ $disc->valid_until ? $disc->valid_until->format('d M Y') : 'Terbuka' }}
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <p class="font-medium text-slate-800">{{ $disc->violation_category }}</p>
                                    <p class="text-slate-500 line-clamp-2">{{ $disc->description }}</p>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $disc->status->badgeClasses() }}">
                                        {{ $disc->status->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap text-right">
                                    <div class="inline-flex items-center gap-1">
                                        @if ($disc->document_path)
                                            <a href="{{ route('hrd.disciplinary.document', $disc) }}" class="rounded-md border border-slate-200 px-2 py-1 text-xs text-blue-700 hover:bg-slate-100">Dokumen</a>
                                        @endif
                                        @can('hrd.manage')
                                            @if ($disc->status === \App\Modules\Hrd\Enums\DisciplinaryStatus::ACTIVE)
                                                <button type="button" wire:click="openRevokeModal({{ $disc->id }})" class="rounded-md border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">Cabut SP</button>
                                            @endif
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada catatan disiplin resmi.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($disciplinaryRecords->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $disciplinaryRecords->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 5: Training Records -->
    @if ($activeTab === 'training' && $trainingRecords)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Pelatihan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Jadwal / Selesai</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Nilai Uji</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($trainingRecords as $trn)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $trn->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $trn->employee->employee_code }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex items-center gap-1.5">
                                        <span class="font-mono text-[11px] text-slate-500">{{ $trn->training_code }}</span>
                                        @if ($trn->is_mandatory)
                                            <span class="text-[10px] px-1.5 py-0.5 rounded bg-blue-50 text-blue-700 font-medium">Wajib</span>
                                        @endif
                                    </div>
                                    <p class="font-medium text-slate-900 mt-0.5">{{ $trn->training_name }}</p>
                                    <p class="text-[11px] text-slate-500">{{ $trn->category->label() }}</p>
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap font-mono tabular-nums text-slate-700">
                                    {{ $trn->scheduled_date->format('d M Y') }} / {{ $trn->completed_date ? $trn->completed_date->format('d M Y') : '—' }}
                                </td>
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $trn->completion_status->badgeClasses() }}">
                                        {{ $trn->completion_status->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right font-mono tabular-nums text-slate-800">{{ $trn->score ?? '—' }}</td>
                                <td class="px-3 py-3 text-right">
                                    @can('hrd.manage')
                                        <button type="button" wire:click="openTrainingModal({{ $trn->id }})" class="rounded-md border border-slate-200 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">Perbarui</button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada catatan pelatihan.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($trainingRecords->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $trainingRecords->links() }}</div>
            @endif
        </div>
    @endif

    <!-- DRAWER: Transparent Automated HRD Score Breakdown -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dEv = $detailRow['evaluation'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Rincian Kalkulasi Otomatis HRD</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Periode {{ $selectedMonth }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dEv['is_complete'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="text-slate-600 font-medium">Status Penilaian HRD ({{ $dEv['profile_code'] ?? 'Default' }})</p>
                            <p class="mt-0.5 font-semibold {{ $dEv['is_complete'] ? 'text-emerald-800' : 'text-amber-800' }}">{{ $dEv['status'] }}</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dEv['total_score'] ?? '—' }}</p>
                    </div>

                    @if (! empty($dEv['metrics']['alpha_score_cap_applied']))
                        <div class="rounded-lg bg-red-50 border border-red-200 p-3.5 text-red-800 space-y-1">
                            <p class="font-semibold">Pembatas Skor Alpha Diterapkan (Maks. {{ $dEv['metrics']['alpha_score_cap'] }})</p>
                            <p>
                                Karyawan memiliki <strong>{{ $dEv['metrics']['unexcused_absent_days'] }} hari Mangkir (Alpha)</strong> pada periode ini, sehingga total skor HRD dibatasi dari <span class="font-mono font-semibold">{{ $dEv['metrics']['uncapped_total_score'] }}</span> menjadi <span class="font-mono font-semibold">{{ $dEv['total_score'] }}</span>.
                            </p>
                        </div>
                    @endif

                    @if (! $dEv['is_complete'])
                        <div class="rounded-lg bg-amber-50 border border-amber-200 p-3.5 text-amber-800 space-y-1">
                            <p class="font-semibold">Alasan PENDING ASSESSMENT:</p>
                            @foreach ($dEv['missing_reasons'] as $reason)
                                <p>• {{ $reason }}</p>
                            @endforeach
                        </div>
                    @endif

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">Breakdown 7 Indikator HRD (bcmath)</h4>
                        @foreach ($dEv['indicators'] as $ind)
                            <div class="rounded-lg border border-slate-200 p-3 space-y-1">
                                <div class="flex items-center justify-between">
                                    <span class="font-semibold text-slate-900">{{ $ind['name'] }} <span class="font-mono text-slate-400">({{ $ind['weight_pct'] }}%)</span></span>
                                    <span class="font-mono font-semibold text-slate-900 tabular-nums">
                                        {{ $ind['score'] ?? '—' }} <span class="text-slate-400 font-normal">→ {{ $ind['weighted_score'] ?? '—' }}</span>
                                    </span>
                                </div>
                                <p class="text-slate-600">{{ $ind['detail'] }}</p>
                            </div>
                        @endforeach
                    </div>

                    @if ($dEv['is_complete'])
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-4">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500 mb-2">Metrik Data Aktual Terverifikasi</h4>
                            <dl class="grid grid-cols-2 gap-2 text-slate-700">
                                <div>Hari Kerja Terjadwal: <strong class="font-mono">{{ $dEv['metrics']['scheduled_working_days'] }}</strong></div>
                                <div>Hadir Tepat Waktu: <strong class="font-mono">{{ $dEv['metrics']['present_on_time_days'] }}</strong></div>
                                <div>Terlambat: <strong class="font-mono">{{ $dEv['metrics']['late_days'] }}h ({{ $dEv['metrics']['total_late_minutes'] }}m)</strong></div>
                                <div>Mangkir (Alpha): <strong class="font-mono text-red-700">{{ $dEv['metrics']['unexcused_absent_days'] }}</strong></div>
                                <div>Cuti Resmi: <strong class="font-mono text-blue-700">{{ $dEv['metrics']['excused_leave_days'] }}</strong></div>
                                <div>Sakit (Surat Dokter): <strong class="font-mono text-blue-700">{{ $dEv['metrics']['sick_verified_days'] }}</strong></div>
                                <div>SP Aktif Periode: <strong class="font-mono">{{ $dEv['metrics']['active_disciplinary_count'] }}</strong></div>
                                <div>Berkas Inti: <strong class="font-mono">{{ $dEv['metrics']['core_documents_fulfilled'] }}/4</strong></div>
                            </dl>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Generate Monthly Schedules -->
    @if ($showScheduleModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showScheduleModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Generate Jadwal Kerja ({{ $selectedMonth }})</h3>
                    <button type="button" wire:click="$set('showScheduleModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="generateSchedules" class="p-6 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Shift *</label>
                            <input type="text" wire:model="sched_shift_code" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Istirahat (Menit) *</label>
                            <input type="number" wire:model="sched_break_minutes" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jam Masuk *</label>
                            <input type="time" wire:model="sched_start" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jam Pulang *</label>
                            <input type="time" wire:model="sched_end" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="sched_include_saturday" class="rounded border-slate-300">
                        <span>Sertakan hari Sabtu sebagai hari kerja (6 hari/minggu)</span>
                    </label>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showScheduleModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Generate</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Import Fingerprint CSV -->
    @if ($showImportModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showImportModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Impor Log Mesin Fingerprint (CSV)</h3>
                    <button type="button" wire:click="$set('showImportModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="runCsvImport" class="p-6 space-y-4">
                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3.5 text-xs text-slate-600 space-y-2">
                        <p class="font-semibold text-slate-800">Mendukung 2 Format CSV (Deteksi Otomatis):</p>
                        <ul class="list-disc pl-4 space-y-1">
                            <li>
                                <strong>Export Mentah Mesin Fingerprint PT YHS</strong> (3 kolom tanpa header):
                                <code class="font-mono text-slate-900">YYYY-MM-DD HH:MM:SS,MASUK/PULANG,PIN</code>
                            </li>
                            <li>
                                <strong>Template Terstruktur EPMS</strong>:
                                <code class="font-mono text-slate-900">employee_code,date,clock_in,clock_out,device_id</code>
                            </li>
                        </ul>
                        <p class="text-[11px] text-slate-500 pt-1 border-t border-slate-200/80">
                            Aturan otomatis: Reguler <strong>Senin–Kamis 07:30–16:30</strong> (istirahat 60m) &amp; <strong>Jumat 07:30–17:00</strong> (istirahat 90m) → <strong>480 mnt efektif/hari</strong> (scan &lt;06:30 = <em>Lembur Pagi</em>, Sabtu/Minggu = <em>Lembur Hari Libur</em>) · <strong>Security 3 Shift</strong> (07:00, 15:00, 23:00 lintas hari).
                        </p>
                        <a href="{{ route('hrd.fingerprint-template') }}" class="inline-flex items-center gap-1 text-blue-700 font-medium hover:underline">
                            <x-lucide-download class="w-3.5 h-3.5" /> Unduh Template CSV Terstruktur
                        </a>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Berkas CSV Fingerprint (Maks. 20 MB) *</label>
                        <input type="file" wire:model="csv_file" accept=".csv,.txt" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                        @error('csv_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    @if ($importResult)
                        <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3.5 text-xs text-emerald-900 space-y-1.5">
                            @if (($importResult['format'] ?? null) === 'raw_machine_csv')
                                <p class="font-semibold">
                                    Impor Mesin Fingerprint Berhasil ({{ $importResult['date_from'] }} s/d {{ $importResult['date_to'] }})
                                </p>
                                <div class="grid grid-cols-2 gap-1.5 text-[11px] pt-1">
                                    <span>Karyawan Cocok: <strong>{{ number_format($importResult['matched_employees']) }}</strong> ({{ $importResult['security_employees'] }} Security)</span>
                                    <span>Absensi Tersimpan: <strong>{{ number_format($importResult['imported']) }}</strong></span>
                                    <span>Hadir Tepat Waktu: <strong>{{ number_format($importResult['present_days']) }}</strong></span>
                                    <span>Terlambat: <strong>{{ number_format($importResult['late_days']) }}</strong></span>
                                    <span>Lembur Pagi (&lt;06:30): <strong>{{ number_format($importResult['morning_overtime_days']) }}</strong></span>
                                    <span>Lembur Hari Libur: <strong>{{ number_format($importResult['holiday_overtime_days']) }}</strong></span>
                                    <span>Shift Security (3 Shift): <strong>{{ number_format($importResult['security_shifts_imported']) }}</strong></span>
                                    <span>Tanpa Scan (Hari Kerja): <strong>{{ number_format($importResult['absent_days']) }}</strong></span>
                                </div>
                            @else
                                <p class="font-semibold">Hasil Impor: {{ $importResult['imported'] }} berhasil · {{ $importResult['skipped'] }} dilewati</p>
                            @endif
                            @foreach (array_slice($importResult['errors'] ?? [], 0, 5) as $err)
                                <p class="text-amber-800">• {{ $err }}</p>
                            @endforeach
                        </div>
                    @endif

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showImportModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Tutup</button>
                        <button type="submit" wire:loading.attr="disabled" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer disabled:opacity-50">
                            <span wire:loading.remove wire:target="runCsvImport">Proses Impor</span>
                            <span wire:loading wire:target="runCsvImport">Memproses CSV...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Import Daily Absence Excel (.xlsx) Reconciliation -->
    @if ($showAbsenceExcelModal)
        @php
            $absReport = $absenceImportResult ?? $absencePreview;
            $isPreviewMode = $absenceImportResult === null && $absencePreview !== null;
        @endphp
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showAbsenceExcelModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-6">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Impor Rekap Absensi Harian HRD (.xlsx)</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Rekonsiliasi Alpa, Sakit, dan Cuti/Izin terhadap data Fingerprint (tanpa menimpa scan hadir).</p>
                    </div>
                    <button type="button" wire:click="$set('showAbsenceExcelModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="p-6 space-y-4 max-h-[80vh] overflow-y-auto">
                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3.5 text-xs text-slate-600 space-y-1.5">
                        <p class="font-semibold text-slate-800">Aturan Rekonsiliasi Otomatis:</p>
                        <ul class="list-disc pl-4 space-y-1">
                            <li>Membaca otomatis semua sheet tanggal berformat <code class="font-mono text-slate-900">dd-mm-yyyy</code> (blok <strong>ALPA</strong>, <strong>SAKIT</strong> + diagnosa multi-baris, dan <strong>CUTI &amp; IZIN</strong>); sheet non-tanggal dan catatan bawah tabel diabaikan.</li>
                            <li><strong>Koreksi Retroaktif Sakit Beruntun (<code class="font-mono text-slate-900">2x/3x+</code>):</strong> Jika karyawan awalnya tercatat <em>Alpa</em> lalu di hari kerja berikutnya tercatat <em>Sakit 2x/3x/5x</em>, hari-hari kerja <em>Alpa</em> sebelumnya (melewati akhir pekan) otomatis diubah menjadi <strong>Sakit</strong> dengan diagnosa yang sama.</li>
                            <li><strong>Sakit, Cuti Tahunan/Melahirkan/Khusus/Keguguran, dan Ijin</strong> dicatat resmi (<code class="font-mono text-slate-900">excused</code>) &amp; digabung otomatis ke tab <em>Cuti &amp; Sakit Resmi</em> tanpa mengurangi skor kehadiran.</li>
                            <li><strong>Perlindungan Bukti Fingerprint:</strong> Jika karyawan memiliki bukti scan <em>Hadir/Terlambat</em> pada hari yang sama, data fingerprint <strong>dipertahankan</strong> dan baris ditampilkan sebagai peringatan konflik.</li>
                        </ul>
                    </div>

                    <div class="space-y-3">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Berkas Excel Rekap Absensi Harian (.xlsx / .xls, Maks. 15 MB) *</label>
                            <input
                                type="file"
                                wire:model="absence_excel_file"
                                accept=".xlsx,.xls"
                                class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-emerald-50 file:text-emerald-700 file:px-3 file:py-2 file:text-xs file:font-medium hover:file:bg-emerald-100"
                            >
                            <div wire:loading wire:target="absence_excel_file" class="mt-1 text-[11px] text-slate-500">Mengunggah berkas...</div>
                            @error('absence_excel_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <label class="inline-flex items-start gap-2 text-xs text-slate-700 cursor-pointer">
                            <input type="checkbox" wire:model.live="absence_filter_selected_month" class="mt-0.5 rounded border-slate-300">
                            <span>
                                Hanya impor sheet tanggal pada periode terpilih (<strong class="font-mono">{{ $selectedMonth }}</strong>)
                                <span class="block text-[11px] text-slate-500">Hilangkan centang jika ingin mengimpor seluruh sheet tanggal lintas bulan dalam workbook.</span>
                            </span>
                        </label>
                    </div>

                    @if ($absReport)
                        <div class="rounded-xl border {{ $isPreviewMode ? 'border-blue-200 bg-blue-50/40' : 'border-emerald-200 bg-emerald-50/60' }} p-4 space-y-3 text-xs">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p class="font-semibold {{ $isPreviewMode ? 'text-blue-900' : 'text-emerald-900' }}">
                                        @if ($isPreviewMode)
                                            Pratinjau (Dry-Run — Belum Disimpan)
                                        @else
                                            Rekonsiliasi &amp; Impor Berhasil Disimpan
                                        @endif
                                    </p>
                                    <p class="text-[11px] {{ $isPreviewMode ? 'text-blue-700' : 'text-emerald-800' }}">
                                        {{ count($absReport['processed_sheets']) }} sheet tanggal diproses
                                        @if ($absReport['date_from'] && $absReport['date_to'])
                                            (<span class="font-mono">{{ $absReport['date_from'] }}</span> s/d <span class="font-mono">{{ $absReport['date_to'] }}</span>)
                                        @endif
                                        · {{ number_format($absReport['matched_employees']) }} karyawan cocok
                                    </p>
                                </div>
                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold font-mono {{ $isPreviewMode ? 'bg-blue-100 text-blue-800' : 'bg-emerald-100 text-emerald-800' }}">
                                    {{ number_format($absReport['records_to_write']) }} baris {{ $isPreviewMode ? 'siap disimpan' : 'tersimpan' }}
                                </span>
                            </div>

                            <!-- 4-Block Summary -->
                            <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                <div class="rounded-lg bg-white border border-slate-200/80 p-2.5">
                                    <p class="text-[10px] uppercase tracking-wider text-slate-500">Alpa</p>
                                    <p class="mt-0.5 text-base font-semibold font-mono tabular-nums text-red-700">{{ number_format($absReport['counts_by_block']['ALPA'] ?? 0) }}</p>
                                </div>
                                <div class="rounded-lg bg-white border border-slate-200/80 p-2.5">
                                    <p class="text-[10px] uppercase tracking-wider text-slate-500">Sakit</p>
                                    <p class="mt-0.5 text-base font-semibold font-mono tabular-nums text-blue-700">{{ number_format($absReport['counts_by_block']['SAKIT'] ?? 0) }}</p>
                                </div>
                                <div class="rounded-lg bg-white border border-slate-200/80 p-2.5">
                                    <p class="text-[10px] uppercase tracking-wider text-slate-500">Cuti &amp; Izin</p>
                                    <p class="mt-0.5 text-base font-semibold font-mono tabular-nums text-emerald-700">{{ number_format($absReport['counts_by_block']['CUTI_IZIN'] ?? 0) }}</p>
                                </div>
                                <div class="rounded-lg bg-white border border-slate-200/80 p-2.5">
                                    <p class="text-[10px] uppercase tracking-wider text-slate-500">Rentang Cuti</p>
                                    <p class="mt-0.5 text-base font-semibold font-mono tabular-nums text-slate-900">{{ number_format($absReport['leave_spans_count'] ?? 0) }}</p>
                                </div>
                            </div>

                            <!-- Reconciliation Impact Breakdown -->
                            <div class="rounded-lg bg-white border border-slate-200/80 p-3 grid grid-cols-1 sm:grid-cols-2 gap-1.5 text-[11px] text-slate-700">
                                <span>Dikoreksi Mangkir → Sakit/Cuti: <strong class="font-mono text-emerald-700">{{ number_format($absReport['reconciled_from_absent']) }}</strong></span>
                                <span>Dikonfirmasi Alpa: <strong class="font-mono text-slate-900">{{ number_format($absReport['confirmed_absent']) }}</strong></span>
                                <span>Dibuat Baru (Tanpa Scan): <strong class="font-mono text-blue-700">{{ number_format($absReport['created_new']) }}</strong> ({{ number_format($absReport['schedules_to_create']) }} jadwal baru)</span>
                                <span>Diperbarui / Sama: <strong class="font-mono text-slate-700">{{ number_format($absReport['updated_existing']) }}</strong></span>
                                @if (! $isPreviewMode && ! empty($absReport['leave_sync']))
                                    <span class="sm:col-span-2 pt-1 border-t border-slate-100 text-slate-600">
                                        Sinkronisasi Tab Cuti &amp; Sakit Resmi:
                                        <strong class="font-mono text-emerald-700">{{ $absReport['leave_sync']['created'] }}</strong> baru ·
                                        <strong class="font-mono text-blue-700">{{ $absReport['leave_sync']['updated'] }}</strong> diperbarui ·
                                        <strong class="font-mono text-slate-700">{{ $absReport['leave_sync']['unchanged'] }}</strong> tetap sama
                                    </span>
                                @endif
                            </div>

                            @if (! empty($absReport['counts_by_leave_label']))
                                <div class="flex flex-wrap items-center gap-1.5 text-[11px]">
                                    <span class="text-slate-500">Rincian Cuti/Izin:</span>
                                    @foreach ($absReport['counts_by_leave_label'] as $lbl => $cnt)
                                        <span class="inline-flex items-center rounded-md bg-white border border-slate-200 px-2 py-0.5 text-slate-700">
                                            {{ $lbl }}: <strong class="ml-1 font-mono">{{ $cnt }}</strong>
                                        </span>
                                    @endforeach
                                </div>
                            @endif

                            <!-- Sheet & Parser Info -->
                            <div class="text-[11px] text-slate-600 space-y-0.5">
                                @if (! empty($absReport['out_of_period_sheets']))
                                    <p>
                                        Sheet di luar periode <span class="font-mono">{{ $absReport['filter_month'] }}</span> (tidak diimpor):
                                        @foreach ($absReport['out_of_period_sheets'] as $oos)
                                            <span class="font-mono font-medium">{{ $oos['sheet'] }}</span> ({{ $oos['rows'] }} baris){{ ! $loop->last ? ', ' : '' }}
                                        @endforeach
                                    </p>
                                @endif
                                @if (! empty($absReport['ignored_sheets']))
                                    <p>Sheet non-tanggal diabaikan: <span class="font-mono">{{ implode(', ', $absReport['ignored_sheets']) }}</span></p>
                                @endif
                                @if (($absReport['merged_multiline_diagnoses'] ?? 0) > 0)
                                    <p>{{ $absReport['merged_multiline_diagnoses'] }} baris lanjutan diagnosa <em>Sakit</em> digabung otomatis.</p>
                                @endif
                            </div>

                            <!-- Retroactive ALPA -> SAKIT (Nx) Reclassification Table -->
                            @if (($absReport['retroactive_reclassifications_count'] ?? 0) > 0)
                                <div class="rounded-lg border border-sky-200 bg-sky-50/70 p-3 space-y-2">
                                    <div class="flex items-start gap-2">
                                        <x-lucide-refresh-cw class="w-4 h-4 text-sky-700 shrink-0 mt-0.5" />
                                        <div>
                                            <p class="font-semibold text-sky-900">
                                                {{ $absReport['retroactive_reclassifications_count'] }} Hari Alpa Otomatis Diubah ke Sakit (Keterangan 2x/3x+)
                                            </p>
                                            <p class="text-[11px] text-sky-800">
                                                Karyawan di bawah awalnya masuk blok Alpa lalu di hari kerja berikutnya tercatat Sakit beruntun (mis. 2x/3x/5x), sehingga hari Alpa sebelumnya otomatis direklasifikasi menjadi Sakit.
                                            </p>
                                        </div>
                                    </div>
                                    <div class="overflow-x-auto max-h-40 rounded-md border border-sky-200 bg-white">
                                        <table class="min-w-full divide-y divide-sky-100 text-[11px]">
                                            <thead class="bg-sky-50/70 sticky top-0">
                                                <tr>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-sky-900">Tgl Diubah</th>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-sky-900">Karyawan</th>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-sky-900">Rujukan Sakit</th>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-sky-900">Diagnosa</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-slate-100">
                                                @foreach ($absReport['retroactive_reclassifications'] as $rc)
                                                    <tr>
                                                        <td class="px-2.5 py-1.5 font-mono whitespace-nowrap text-slate-700">{{ $rc['date'] }}</td>
                                                        <td class="px-2.5 py-1.5">
                                                            <span class="font-medium text-slate-900">{{ $rc['employee_name'] }}</span>
                                                            <span class="block font-mono text-[10px] text-slate-500">{{ $rc['employee_code'] }} · {{ $rc['department'] }}</span>
                                                        </td>
                                                        <td class="px-2.5 py-1.5 font-mono whitespace-nowrap text-sky-800">
                                                            {{ $rc['source_date'] }} ({{ $rc['streak_label'] }})
                                                        </td>
                                                        <td class="px-2.5 py-1.5 text-slate-700 max-w-[180px] truncate" title="{{ $rc['diagnosis'] }}">
                                                            {{ $rc['diagnosis'] !== '' ? $rc['diagnosis'] : 'Sakit' }}
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @endif

                            <!-- Fingerprint Conflicts Table (Rule A1: Preserved & Flagged) -->
                            @if (($absReport['conflicts_count'] ?? 0) > 0)
                                <div class="rounded-lg border border-amber-300 bg-amber-50 p-3 space-y-2">
                                    <div class="flex items-start gap-2">
                                        <x-lucide-alert-triangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                                        <div>
                                            <p class="font-semibold text-amber-900">
                                                {{ $absReport['conflicts_count'] }} Konflik dengan Bukti Scan Fingerprint (Scan Dipertahankan)
                                            </p>
                                            <p class="text-[11px] text-amber-800">
                                                Karyawan di bawah tercatat Alpa/Sakit/Cuti di Excel tetapi memiliki scan masuk/pulang di mesin fingerprint. Status fingerprint tidak ditimpa — silakan verifikasi manual bila diperlukan.
                                            </p>
                                        </div>
                                    </div>
                                    <div class="overflow-x-auto max-h-44 rounded-md border border-amber-200 bg-white">
                                        <table class="min-w-full divide-y divide-amber-100 text-[11px]">
                                            <thead class="bg-amber-50/70 sticky top-0">
                                                <tr>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-amber-900">Tanggal</th>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-amber-900">Karyawan</th>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-amber-900">Di Excel</th>
                                                    <th class="px-2.5 py-1.5 text-left font-semibold text-amber-900">Bukti Fingerprint</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-slate-100">
                                                @foreach ($absReport['conflicts'] as $cf)
                                                    <tr>
                                                        <td class="px-2.5 py-1.5 font-mono whitespace-nowrap text-slate-700">{{ $cf['date'] }}</td>
                                                        <td class="px-2.5 py-1.5">
                                                            <span class="font-medium text-slate-900">{{ $cf['employee_name'] }}</span>
                                                            <span class="block font-mono text-[10px] text-slate-500">{{ $cf['employee_code'] }} · {{ $cf['department'] }}</span>
                                                        </td>
                                                        <td class="px-2.5 py-1.5 text-slate-700 max-w-[180px] truncate" title="{{ $cf['excel_detail'] }}">{{ $cf['excel_detail'] }}</td>
                                                        <td class="px-2.5 py-1.5 whitespace-nowrap">
                                                            <span class="font-medium text-emerald-700">{{ $cf['db_status_label'] }}</span>
                                                            <span class="block font-mono text-[10px] text-slate-500">
                                                                {{ $cf['clock_in'] ?? '—' }} – {{ $cf['clock_out'] ?? '—' }}
                                                            </span>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @endif

                            @if (! empty($absReport['warnings']))
                                <div class="rounded-lg border border-amber-200 bg-amber-50/80 p-2.5 text-[11px] text-amber-900 space-y-0.5">
                                    <p class="font-semibold">Peringatan Tambahan:</p>
                                    @foreach (array_slice($absReport['warnings'], 0, 8) as $warn)
                                        <p>• {{ $warn }}</p>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="px-6 py-4 border-t border-slate-200 bg-slate-50/50 flex flex-wrap items-center justify-end gap-2">
                    <button type="button" wire:click="$set('showAbsenceExcelModal', false)" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">
                        Tutup
                    </button>

                    <button
                        type="button"
                        wire:click="previewAbsenceExcel"
                        wire:loading.attr="disabled"
                        wire:target="absence_excel_file,previewAbsenceExcel,runAbsenceExcelImport"
                        class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-800 hover:bg-slate-100 cursor-pointer disabled:opacity-50"
                    >
                        <span wire:loading.remove wire:target="previewAbsenceExcel">Pratinjau (Dry-Run)</span>
                        <span wire:loading wire:target="previewAbsenceExcel">Membaca Excel...</span>
                    </button>

                    @if ($absencePreview !== null && ($absencePreview['records_to_write'] ?? 0) > 0)
                        <button
                            type="button"
                            wire:click="runAbsenceExcelImport"
                            wire:loading.attr="disabled"
                            wire:target="absence_excel_file,previewAbsenceExcel,runAbsenceExcelImport"
                            class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-800 cursor-pointer disabled:opacity-50"
                        >
                            <span wire:loading.remove wire:target="runAbsenceExcelImport">Konfirmasi &amp; Simpan Impor</span>
                            <span wire:loading wire:target="runAbsenceExcelImport">Menyimpan Rekonsiliasi...</span>
                        </button>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Single Attendance -->
    @if ($showAttendanceModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showAttendanceModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat / Verifikasi Absensi Harian</h3>
                    <button type="button" wire:click="$set('showAttendanceModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveAttendance" class="p-6 space-y-4">
                    <x-employee-searchable-picker
                        field="att_employee_id"
                        label="Karyawan"
                        :selected-id="$att_employee_id"
                        :selected-label="$pickerSelectedLabel"
                        :suggestions="$pickerSuggestions"
                        :query="$employeePickerQuery"
                    />
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal *</label>
                            <input type="date" wire:model="att_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('att_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Status (Kosong = Auto dari Jam)</label>
                            <select wire:model="att_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">Otomatis (Rekonsiliasi Jam)</option>
                                @foreach ($attendanceStatuses as $st)
                                    <option value="{{ $st->value }}">{{ $st->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jam Masuk (Clock-In)</label>
                            <input type="time" wire:model="att_clock_in" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jam Pulang (Clock-Out)</label>
                            <input type="time" wire:model="att_clock_out" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Verifikasi</label>
                        <input type="text" wire:model="att_notes" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showAttendanceModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Absensi</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Leave Record -->
    @if ($showLeaveModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showLeaveModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Cuti / Sakit Resmi</h3>
                    <button type="button" wire:click="$set('showLeaveModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveLeave" class="p-6 space-y-4">
                    <x-employee-searchable-picker
                        field="leave_employee_id"
                        label="Karyawan"
                        :selected-id="$leave_employee_id"
                        :selected-label="$pickerSelectedLabel"
                        :suggestions="$pickerSuggestions"
                        :query="$employeePickerQuery"
                    />
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Cuti / Izin *</label>
                        <select wire:model="leave_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            @foreach ($leaveTypes as $lt)
                                <option value="{{ $lt->value }}">{{ $lt->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Mulai *</label>
                            <input type="date" wire:model="leave_start_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Selesai *</label>
                            <input type="date" wire:model="leave_end_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('leave_end_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Keterangan / Alasan *</label>
                        <textarea wire:model="leave_reason" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('leave_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Lampiran Surat Dokter / Izin (PDF/JPG/PNG)</label>
                        <input type="file" wire:model="leave_document" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs">
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="leave_auto_approve" class="rounded border-slate-300">
                        <span>Setujui langsung &amp; sinkronkan ke absensi (tanpa penalti)</span>
                    </label>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showLeaveModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Cuti</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Issue Official Disciplinary Letter (SP) -->
    @if ($showDisciplinaryModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showDisciplinaryModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Terbitkan Catatan Disiplin / SP Resmi</h3>
                    <button type="button" wire:click="$set('showDisciplinaryModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveDisciplinary" class="p-6 space-y-4">
                    <x-employee-searchable-picker
                        field="disc_employee_id"
                        label="Karyawan"
                        :selected-id="$disc_employee_id"
                        :selected-label="$pickerSelectedLabel"
                        :suggestions="$pickerSuggestions"
                        :query="$employeePickerQuery"
                    />
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Surat *</label>
                            <select wire:model="disc_letter_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($letterTypes as $lt)
                                    <option value="{{ $lt->value }}">{{ $lt->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nomor Surat Resmi *</label>
                            <input type="text" wire:model="disc_letter_number" placeholder="SP1/HRD/2026/12/001" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                            @error('disc_letter_number') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Terbit *</label>
                            <input type="date" wire:model="disc_issued_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Berlaku Sampai</label>
                            <input type="date" wire:model="disc_valid_until" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('disc_valid_until') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Kategori Pelanggaran *</label>
                        <input type="text" wire:model="disc_violation_category" placeholder="Contoh: Ketidakhadiran Tanpa Keterangan" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @error('disc_violation_category') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Uraian Pelanggaran *</label>
                        <textarea wire:model="disc_description" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('disc_description') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Scan Dokumen Resmi SP (PDF/JPG/PNG)</label>
                        <input type="file" wire:model="disc_document" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs">
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showDisciplinaryModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Terbitkan SP</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Revoke Disciplinary Letter -->
    @if ($showRevokeModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showRevokeModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200">
                    <h3 class="text-base font-semibold text-slate-900">Cabut Surat Peringatan (Revoke)</h3>
                    <p class="text-xs text-slate-500 mt-0.5">Surat tidak dihapus, melainkan diubah menjadi status Dicabut dengan jejak audit.</p>
                </div>
                <form wire:submit="confirmRevoke" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Resmi Pencabutan *</label>
                        <textarea wire:model="revoke_reason" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('revoke_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="$set('showRevokeModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Konfirmasi Pencabutan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Training Record -->
    @if ($showTrainingModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showTrainingModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">{{ $editingTrainingId ? 'Perbarui Catatan Pelatihan' : 'Catat Pelatihan Karyawan' }}</h3>
                    <button type="button" wire:click="$set('showTrainingModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveTraining" class="p-6 space-y-4">
                    <x-employee-searchable-picker
                        field="trn_employee_id"
                        label="Karyawan"
                        :disabled="(bool) $editingTrainingId"
                        :selected-id="$trn_employee_id"
                        :selected-label="$pickerSelectedLabel"
                        :suggestions="$pickerSuggestions"
                        :query="$employeePickerQuery"
                    />
                    <div class="grid grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode *</label>
                            <input type="text" wire:model="trn_code" placeholder="TRN-SOP-01" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                            @error('trn_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Pelatihan *</label>
                            <input type="text" wire:model="trn_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('trn_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kategori *</label>
                            <select wire:model="trn_category" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($trainingCategories as $cat)
                                    <option value="{{ $cat->value }}">{{ $cat->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Status Penyelesaian *</label>
                            <select wire:model="trn_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($trainingStatuses as $ts)
                                    <option value="{{ $ts->value }}">{{ $ts->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Jadwal *</label>
                            <input type="date" wire:model="trn_scheduled_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nilai Uji (0–100)</label>
                            <input type="number" step="0.01" wire:model="trn_score" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="trn_is_mandatory" class="rounded border-slate-300">
                        <span>Pelatihan Wajib (Memengaruhi indikator Training Completion)</span>
                    </label>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showTrainingModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Pelatihan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
