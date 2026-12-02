<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Penilaian K3 / HSE &amp; Proteksi Atribusi Area</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kalkulasi otomatis 5 indikator keselamatan kerja — audit area (<strong>Area Saja</strong>) tidak pernah memotong skor individu tanpa atribusi terverifikasi.
            </p>
        </div>

        <div class="flex items-center gap-2 shrink-0">
            <label class="text-xs font-medium text-slate-600">Periode:</label>
            <input type="month" wire:model.live="selectedMonth" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-900 focus:border-blue-600 focus:outline-none">
        </div>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Skor HSE ({{ $selectedMonth }})</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgHseScore !== null ? $avgHseScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Otomatis dari 5 indikator K3 (bcmath)</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Kelengkapan Inspeksi Individu</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs {{ $pendingCount > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                {{ $pendingCount > 0 ? "{$pendingCount} operator berstatus PENDING ASSESSMENT" : '100% operator terinspeksi HSE' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Pelanggaran K3 Terverifikasi</p>
            <p class="mt-2 text-3xl font-semibold {{ $verifiedViolationsCount > 0 ? 'text-red-700' : 'text-emerald-700' }} tabular-nums">{{ $verifiedViolationsCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Hanya kasus terverifikasi yang mengurangi skor</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Inspeksi Area Saja</p>
            <p class="mt-2 text-3xl font-semibold text-blue-700 tabular-nums">{{ $areaInspectionsCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Pemantauan fasilitas · 0 penalti individu</p>
        </div>
    </div>

    <!-- Navigation Tabs & Action Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    'scores' => 'Skor Otomatis HSE',
                    'inspections' => 'Log Inspeksi K3 (Individu & Area)',
                    'violations' => 'Pelanggaran K3 & Verifikasi',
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

            @can('hse.manage')
                <div class="flex flex-wrap items-center gap-2 shrink-0">
                    <button type="button" wire:click="openViolationModal" class="inline-flex items-center gap-1.5 rounded-lg border border-red-200 bg-red-50 px-3 py-1.5 text-xs font-medium text-red-700 hover:bg-red-100 cursor-pointer whitespace-nowrap">
                        <x-lucide-shield-alert class="w-3.5 h-3.5" /> Catat Pelanggaran
                    </button>
                    <button type="button" wire:click="openInspectionModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                        <x-lucide-plus class="w-3.5 h-3.5" /> Catat Inspeksi HSE
                    </button>
                </div>
            @endcan
        </div>

        <div class="flex flex-wrap items-center gap-2.5 pt-2.5 border-t border-slate-100">
            <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-72">
                <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama atau NIK YHS..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
            </div>

            @if ($activeTab === 'scores')
                <select wire:model.live="filterSectionId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Bagian Produksi</option>
                    @foreach ($prodSections as $sec)
                        <option value="{{ $sec->id }}">{{ $sec->name }}</option>
                    @endforeach
                </select>
            @elseif ($activeTab === 'inspections')
                <select wire:model.live="filterScope" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Cakupan Atribusi</option>
                    @foreach ($scopes as $sc)
                        <option value="{{ $sc->value }}">{{ $sc->label() }}</option>
                    @endforeach
                </select>
            @else
                <select wire:model.live="filterViolationStatus" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Status Pelanggaran</option>
                    @foreach ($violationStatuses as $vs)
                        <option value="{{ $vs->value }}">{{ $vs->label() }}</option>
                    @endforeach
                </select>
            @endif
        </div>
    </div>

    <!-- TAB 1: Automated 5-Indicator HSE Scores -->
    @if ($activeTab === 'scores')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
                <span>Bobot HSE: PPE Compliance 30% · Safety SOP 25% · Safety Violation 20% · Safety Training 15% · Hazard Reporting 10%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan / Departemen</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="PPE Compliance 30%">PPE</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Safety SOP 25%">SOP</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Safety Violation 20%">VIO</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Safety Training 15%">TRN</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Hazard Reporting 10%">HZD</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor HSE</th>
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
                                    <a href="{{ route('employees.show', $emp) }}" class="font-medium text-slate-900 hover:text-blue-700 block truncate max-w-[190px]">
                                        {{ $emp->full_name }}
                                    </a>
                                    <p class="text-[11px] text-slate-500 font-mono">
                                        {{ $emp->employee_code }} · {{ $emp->department?->name ?? $emp->section?->name ?? '—' }}
                                    </p>
                                </td>

                                @foreach (['HSE-PPE', 'HSE-SOP', 'HSE-VIO', 'HSE-TRN', 'HSE-HZD'] as $code)
                                    <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">
                                        {{ $ind[$code]['score'] !== null ? number_format((float) $ind[$code]['score'], 1) : '—' }}
                                    </td>
                                @endforeach

                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    @if ($ev['is_complete'] && $ev['total_score'] !== null)
                                        @php $sc = (float) $ev['total_score']; @endphp
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-xs font-semibold ring-1 ring-inset tabular-nums {{ $sc >= 90 ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : ($sc >= 80 ? 'bg-blue-50 text-blue-700 ring-blue-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20') }}">
                                            {{ $ev['total_score'] }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20">
                                            PENDING
                                        </span>
                                    @endif
                                </td>

                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    <button type="button" wire:click="openDetail({{ $emp->id }})" class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                        <x-lucide-calculator class="w-3.5 h-3.5" /> Rincian
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada operator cocok.</td>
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

    <!-- TAB 2: Inspections Log (Individual & Area) -->
    @if ($activeTab === 'inspections' && $inspections)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Cakupan &amp; Target</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Kepatuhan Checklist</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Temuan &amp; Tindak Lanjut</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Skor</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($inspections as $insp)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3 font-mono tabular-nums text-slate-700 whitespace-nowrap">{{ $insp->inspection_date->format('d M Y') }}</td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $insp->attribution_scope->badgeClasses() }}">
                                        {{ $insp->attribution_scope->shortLabel() }}
                                    </span>
                                    @if ($insp->employee)
                                        <p class="mt-1 font-medium text-slate-900">{{ $insp->employee->full_name }} <span class="font-mono text-slate-400">({{ $insp->employee->employee_code }})</span></p>
                                    @else
                                        <p class="mt-1 font-medium text-slate-800">{{ $insp->department->name }}{{ $insp->section ? ' / '.$insp->section->name : '' }}</p>
                                        <p class="text-[11px] text-blue-700">Audit Area · Tidak memotong skor individu</p>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    <div class="flex flex-wrap gap-1">
                                        <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium {{ $insp->ppe_compliant ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700' }}">APD: {{ $insp->ppe_compliant ? 'Patuh' : 'Tidak' }}</span>
                                        <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium {{ $insp->safety_sop_compliant ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700' }}">SOP: {{ $insp->safety_sop_compliant ? 'Patuh' : 'Tidak' }}</span>
                                        @if ($insp->hazard_reported_count > 0)
                                            <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium bg-blue-50 text-blue-700">+{{ $insp->hazard_reported_count }} Hazard Report</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <p class="text-slate-700 line-clamp-2">{{ $insp->findings ?? 'Tidak ada temuan penyimpangan.' }}</p>
                                    @if ($insp->evidence_path)
                                        <a href="{{ route('hse.inspections.evidence', $insp) }}" class="mt-1 inline-flex items-center gap-1 text-[11px] font-medium text-blue-700 hover:underline">
                                            <x-lucide-paperclip class="w-3 h-3" /> Bukti Inspeksi
                                        </a>
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right font-mono font-semibold text-slate-900 tabular-nums">{{ $insp->compliance_score }}%</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada catatan inspeksi HSE pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($inspections->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $inspections->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 3: Safety Violations -->
    @if ($activeTab === 'violations' && $violations)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan &amp; Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Jenis &amp; Severitas</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Uraian &amp; Tindak Lanjut</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($violations as $vio)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <p class="font-medium text-slate-900">{{ $vio->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $vio->employee->employee_code }} · {{ $vio->violation_date->format('d M Y') }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $vio->violation_type->label() }}</p>
                                    <span class="mt-0.5 inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $vio->severity->badgeClasses() }}">{{ $vio->severity->label() }}</span>
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <p class="text-slate-700 line-clamp-2">{{ $vio->description }}</p>
                                    @if ($vio->evidence_path)
                                        <a href="{{ route('hse.violations.evidence', $vio) }}" class="mt-1 inline-flex items-center gap-1 text-[11px] font-medium text-blue-700 hover:underline">
                                            <x-lucide-paperclip class="w-3 h-3" /> Bukti Foto/Dokumen
                                        </a>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $vio->status->badgeClasses() }}">
                                        {{ $vio->status->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    @can('hse.manage')
                                        <button type="button" wire:click="openReviewModal({{ $vio->id }})" class="rounded-md border border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer">
                                            Verifikasi / Koreksi
                                        </button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Nihil pelanggaran K3 pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($violations->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $violations->links() }}</div>
            @endif
        </div>
    @endif

    <!-- DRAWER: HSE Breakdown -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dEv = $detailRow['evaluation'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Rincian Kalkulasi Otomatis HSE</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Periode {{ $selectedMonth }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dEv['is_complete'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="text-slate-600 font-medium">Status Penilaian HSE ({{ $dEv['profile_code'] ?? 'Default' }})</p>
                            <p class="mt-0.5 font-semibold {{ $dEv['is_complete'] ? 'text-emerald-800' : 'text-amber-800' }}">{{ $dEv['status'] }}</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dEv['total_score'] ?? '—' }}</p>
                    </div>

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">Breakdown 5 Indikator HSE (bcmath)</h4>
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
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Record HSE Inspection -->
    @if ($showInspectionModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showInspectionModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Inspeksi Keselamatan Kerja (HSE)</h3>
                    <button type="button" wire:click="$set('showInspectionModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveInspection" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Cakupan Atribusi (Aturan Keadilan EPMS) *</label>
                            <select wire:model.live="insp_scope" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($scopes as $sc)
                                    <option value="{{ $sc->value }}">{{ $sc->label() }}</option>
                                @endforeach
                            </select>
                        </div>

                        @if ($insp_scope === 'individual')
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-700 mb-1">Karyawan / Operator *</label>
                                <select wire:model="insp_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    <option value="">-- Pilih Karyawan --</option>
                                    @foreach ($prodEmployees as $e)
                                        <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }} — {{ $e->department?->name ?? $e->section?->name ?? '—' }})</option>
                                    @endforeach
                                </select>
                                @error('insp_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @else
                            <div class="sm:col-span-2 rounded-lg bg-blue-50 border border-blue-200 p-3 text-xs text-blue-800">
                                Audit Area Saja dicatat untuk pemantauan lokasi/departemen dan <strong>tidak pernah memotong skor individu</strong>.
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Lokasi Kerja *</label>
                                <select wire:model="insp_location_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($workLocations as $loc)
                                        <option value="{{ $loc->id }}">{{ $loc->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Departemen *</label>
                                <select wire:model="insp_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($departments as $d)
                                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Inspeksi *</label>
                            <input type="date" wire:model="insp_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Laporan Bahaya Proaktif (Hazard Report)</label>
                            <input type="number" min="0" wire:model="insp_hazard_reported" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                    </div>

                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-4 space-y-2.5">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-700">Checklist Objektif K3 (Otomatis Hitung Kepatuhan)</h4>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                            <label class="flex items-start gap-2 cursor-pointer">
                                <input type="checkbox" wire:model="insp_ppe_compliant" class="mt-0.5 rounded border-slate-300">
                                <span class="text-slate-800 font-medium">Patuh APD / PPE Lengkap</span>
                            </label>
                            <label class="flex items-start gap-2 cursor-pointer">
                                <input type="checkbox" wire:model="insp_sop_compliant" class="mt-0.5 rounded border-slate-300">
                                <span class="text-slate-800 font-medium">Patuh Safety SOP Stasiun</span>
                            </label>
                            @foreach ($checklistDefs as $k => $label)
                                @if (! in_array($k, ['ppe_worn', 'safety_sop'], true))
                                    <label class="flex items-start gap-2 cursor-pointer">
                                        <input type="checkbox" wire:model="insp_checklist.{{ $k }}" class="mt-0.5 rounded border-slate-300">
                                        <span class="text-slate-700">{{ $label }}</span>
                                    </label>
                                @endif
                            @endforeach
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Temuan Lapangan</label>
                            <textarea wire:model="insp_findings" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tindakan Perbaikan (Corrective Action)</label>
                            <textarea wire:model="insp_corrective_action" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Lampiran Foto / Bukti Inspeksi (Opsional)</label>
                        <input type="file" wire:model="insp_evidence_file" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showInspectionModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Inspeksi</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Violation -->
    @if ($showViolationModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showViolationModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Pelanggaran K3 Individu</h3>
                    <button type="button" wire:click="$set('showViolationModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveViolation" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Karyawan *</label>
                        <select wire:model="vio_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">-- Pilih Karyawan --</option>
                            @foreach ($prodEmployees as $e)
                                <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }})</option>
                            @endforeach
                        </select>
                        @error('vio_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal *</label>
                            <input type="date" wire:model="vio_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Severitas *</label>
                            <select wire:model="vio_severity" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($violationSeverities as $sev)
                                    <option value="{{ $sev->value }}">{{ $sev->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Pelanggaran *</label>
                        <select wire:model="vio_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            @foreach ($violationTypes as $vt)
                                <option value="{{ $vt->value }}">{{ $vt->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Uraian Pelanggaran *</label>
                        <textarea wire:model="vio_description" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('vio_description') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="vio_auto_verify" class="rounded border-slate-300">
                        <span>Verifikasi langsung (langsung berlaku pada skor HSE)</span>
                    </label>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showViolationModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Pelanggaran</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Review Violation -->
    @if ($showReviewModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showReviewModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Verifikasi / Pembatalan Pelanggaran K3</h3>
                        <p class="text-xs text-slate-500 mt-0.5">{{ $reviewingSummary }}</p>
                    </div>
                    <button type="button" wire:click="$set('showReviewModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="submitReview" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Keputusan *</label>
                        <select wire:model="rev_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="verified">Terverifikasi (Penalti Berlaku)</option>
                            <option value="dismissed">Dibatalkan (Pulihkan Skor / 0 Penalti)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Bukti &amp; Audit *</label>
                        <textarea wire:model="rev_notes" rows="3" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('rev_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showReviewModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Keputusan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
