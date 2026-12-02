<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <div class="flex items-center gap-2 flex-wrap">
                <h1 class="text-2xl font-semibold tracking-tight text-slate-900">
                    {{ $smvEnabled ? 'Penilaian Quality Control (QC) Berbasis Inspeksi Aktual' : 'Penilaian Quality Control (QC) per Line' }}
                </h1>
                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $smvEnabled ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700' }}">
                    {{ $smvEnabled ? 'Mode Individual (SMV)' : 'Mode Per-Line Non-SMV' }}
                </span>
            </div>
            <p class="mt-1 text-sm text-slate-500">
                @if ($smvEnabled)
                    Kalkulasi otomatis 3 indikator kualitas aktual (Defect 50%, First Pass Yield 30%, Rework 20%) — histori defect &amp; root cause disimpan untuk laporan analisis kualitas tanpa atribusi dugaan penyebab pada skor individu.
                @else
                    Kalkulasi otomatis 3 indikator kualitas aktual per Line murni dari inspeksi Tim QC (Defect 50%, First Pass Yield 30%, Rework 20%) — ditarik ke tiap operator sesuai hari hadir di absensi HRD.
                @endif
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
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">
                {{ $smvEnabled ? "Rata-rata Skor QC ({$selectedMonth})" : "Rata-rata Skor QC Line ({$selectedMonth})" }}
            </p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgQcScore !== null ? $avgQcScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">
                {{ $smvEnabled ? 'Otomatis dari 3 indikator inspeksi aktual' : "{$activeLinesWithQc} dari ".count($lineQcSummaries).' line terinspeksi QC' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Kelengkapan Inspeksi Operator</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs {{ $pendingCount > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                {{ $pendingCount > 0 ? "{$pendingCount} operator berstatus PENDING ASSESSMENT" : '100% operator terinspeksi QC' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Total Defect Aktual (Periode)</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">
                <span class="text-slate-900">{{ number_format($totalActualDefects) }}</span>
                <span class="text-sm font-normal text-slate-400">pcs</span>
            </p>
            <p class="mt-1 text-xs text-slate-500">Murni dari hasil pemeriksaan Tim QC (tanpa self-detected)</p>
        </div>

        @if ($smvEnabled)
            <div class="bg-white rounded-xl border border-slate-200 p-4">
                <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Catatan Investigasi Kualitas</p>
                <p class="mt-2 text-3xl font-semibold {{ $openInvestigations > 0 ? 'text-amber-700' : 'text-slate-900' }} tabular-nums">{{ $openInvestigations }}</p>
                <p class="mt-1 text-xs text-slate-500">Untuk laporan akar masalah kualitas &amp; koreksi salah catat</p>
            </div>
        @else
            <div class="bg-white rounded-xl border border-slate-200 p-4">
                <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Total Unit Diperiksa QC</p>
                <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">
                    {{ number_format($totalLineInspectedQty) }} <span class="text-sm font-normal text-slate-400">pcs</span>
                </p>
                <p class="mt-1 text-xs text-slate-500">Akumulasi inspeksi QC Endline / Inline seluruh line</p>
            </div>
        @endif
    </div>

    <!-- Navigation Tabs & Action Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @php
                    $qcTabs = $smvEnabled
                        ? [
                            'scores' => 'Skor Otomatis QC',
                            'inspections' => 'Log Inspeksi QC',
                            'defects' => 'Defect & Investigasi Root Cause',
                            'reference' => 'Klasifikasi & 6 Root Cause',
                        ]
                        : [
                            'lines' => 'Ringkasan QC per Line',
                            'scores' => 'Skor Operator (dari Line)',
                            'inspections' => 'Log Inspeksi QC Line',
                            'reference' => 'Klasifikasi Defect',
                        ];
                @endphp
                @foreach ($qcTabs as $key => $label)
                    <button
                        type="button"
                        wire:click="setTab('{{ $key }}')"
                        class="rounded-lg px-3 py-2 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $activeTab === $key ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}"
                    >
                        {{ $label }}
                    </button>
                @endforeach
            </div>

            @can('qc.manage')
                @if ($smvEnabled)
                    <button type="button" wire:click="openInspectionModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                        <x-lucide-plus class="w-3.5 h-3.5" /> Catat Inspeksi QC
                    </button>
                @else
                    <button type="button" wire:click="openLineInspectionModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                        <x-lucide-plus class="w-3.5 h-3.5" /> Catat Inspeksi QC Line
                    </button>
                @endif
            @endcan
        </div>

        @if ($activeTab !== 'reference')
            <div class="flex flex-wrap items-center gap-2.5 pt-2.5 border-t border-slate-100">
                <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-72">
                    <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                    <input type="text" wire:model.live.debounce.250ms="search" placeholder="{{ $smvEnabled ? 'Cari nama atau NIK YHS...' : 'Cari nama line, NIK YHS, operator, style...' }}" class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
                </div>

                @if ($activeTab !== 'defects')
                    <select wire:model.live="filterDepartmentId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                        <option value="">{{ $smvEnabled ? 'Semua Departemen Produksi' : 'Semua Line / Departemen Produksi' }}</option>
                        @foreach (($smvEnabled ? $prodDepartments : $prodLines) as $dept)
                            <option value="{{ $dept->id }}">{{ $dept->name }} ({{ $dept->code }})</option>
                        @endforeach
                    </select>
                @else
                    <select wire:model.live="filterCauseGroup" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                        <option value="">Semua 6 Root Cause</option>
                        @foreach ($causeGroups as $cg)
                            <option value="{{ $cg->value }}">{{ $cg->label() }}</option>
                        @endforeach
                    </select>
                    <select wire:model.live="filterInvestigationStatus" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                        <option value="">Semua Status Investigasi</option>
                        @foreach ($investigationStatuses as $is)
                            <option value="{{ $is->value }}">{{ $is->label() }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
        @endif
    </div>

    <!-- TAB 0 (Non-SMV Mode): Per-Line QC Summary -->
    @if (! $smvEnabled && $activeTab === 'lines')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                <span>Bobot QC Line: Persentase Defect Aktual 50% · First Pass Yield 30% · Persentase Rework 20%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Line / Departemen</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Hari QC</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Diperiksa / Defect / Rework</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">DEF (50%)</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">FPY (30%)</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">RWK (20%)</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor QC</th>
                            @can('qc.manage')
                                <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                            @endcan
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($lineQcSummaries as $item)
                            @php
                                $dept = $item['department'];
                                $sum = $item['summary'];
                            @endphp
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-3 py-2.5">
                                    <p class="font-semibold text-slate-900">{{ $dept->name }}</p>
                                    <p class="text-[11px] text-slate-500 font-mono">{{ $dept->code }} · {{ $item['active_employees'] }} org aktif</p>
                                </td>
                                <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">{{ $sum['inspected_days_count'] }} hr</td>
                                <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-800">
                                    @if ($sum['has_data'])
                                        <strong>{{ number_format($sum['total_inspected_qty']) }}</strong>
                                        <span class="text-red-700">/ {{ number_format($sum['actual_defect_qty']) }}d</span>
                                        <span class="text-amber-700">/ {{ number_format($sum['actual_rework_qty']) }}r</span>
                                    @else
                                        <span class="text-slate-400">—</span>
                                    @endif
                                </td>
                                <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">{{ $sum['defect_score'] ?? '—' }}</td>
                                <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">{{ $sum['fpy_score'] ?? '—' }}</td>
                                <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">{{ $sum['rework_score'] ?? '—' }}</td>
                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    @if ($sum['has_data'] && $sum['total_score'] !== null)
                                        @php $qsc = (float) $sum['total_score']; @endphp
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-xs font-semibold ring-1 ring-inset tabular-nums {{ $qsc >= 90 ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : ($qsc >= 80 ? 'bg-blue-50 text-blue-700 ring-blue-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20') }}">
                                            {{ $sum['total_score'] }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-medium text-slate-500">
                                            Belum Inspeksi
                                        </span>
                                    @endif
                                </td>
                                @can('qc.manage')
                                    <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                        <button type="button" wire:click="openLineInspectionModal({{ $dept->id }})" class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                            <x-lucide-plus class="w-3 h-3" /> Input QC
                                        </button>
                                    </td>
                                @endcan
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada line produksi ditemukan.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- TAB 1: Automated 3-Indicator Evidence-Based QC Scores -->
    @if ($activeTab === 'scores')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
                <span>Bobot QC: Persentase Defect Aktual 50% · First Pass Yield Aktual 30% · Persentase Rework Aktual 20%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Operator / Departemen</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Persentase Defect Aktual 50%">DEF (50%)</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="First Pass Yield Aktual 30%">FPY (30%)</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Persentase Rework Aktual 20%">RWK (20%)</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor QC</th>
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
                                    <p class="text-[11px] text-slate-500 font-mono">
                                        {{ $emp->employee_code }} · {{ $emp->department?->name ?? 'Produksi' }}
                                    </p>
                                </td>

                                @foreach (['QC-DEF', 'QC-FPY', 'QC-RWK'] as $code)
                                    <td class="px-2 py-2.5 text-right font-mono tabular-nums text-slate-700">
                                        {{ isset($ind[$code]) && $ind[$code]['score'] !== null ? number_format((float) $ind[$code]['score'], 1) : '—' }}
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
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada operator cocok.</td>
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

    <!-- TAB 2: Inspection Logs (Line Mode vs SMV Mode) -->
    @if ($activeTab === 'inspections' && ! $smvEnabled && $lineInspections)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Line / Departemen</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tahap &amp; Style</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Diperiksa</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Defect / FPY</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Rework</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Catatan QC</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($lineInspections as $li)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono tabular-nums text-slate-700">{{ $li->inspection_date->format('d M Y') }}</td>
                                <td class="px-3 py-2.5">
                                    <p class="font-semibold text-slate-900">{{ $li->department?->name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $li->department?->code }}</p>
                                </td>
                                <td class="px-3 py-2.5">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium bg-slate-100 text-slate-700">{{ $li->stageLabel() }}</span>
                                    <p class="mt-0.5 text-[11px] font-mono text-slate-500">{{ $li->order?->style_code ?? ($li->style_code ?: '—') }}</p>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-900 font-semibold">{{ number_format($li->inspection_qty) }}</td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums">
                                    <span class="{{ $li->defect_qty > 0 ? 'text-red-700 font-semibold' : 'text-emerald-700 font-semibold' }}">{{ number_format($li->defect_qty) }} ({{ $li->defectRatePercentage() }}%)</span>
                                    <span class="block text-[10px] text-slate-500">FPY {{ $li->firstPassYieldPercentage() }}%</span>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums {{ $li->rework_qty > 0 ? 'text-amber-700 font-semibold' : 'text-slate-400' }}">{{ number_format($li->rework_qty) }}</td>
                                <td class="px-3 py-2.5 text-slate-600 max-w-xs">
                                    @if ($li->defectCategory)
                                        <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium bg-amber-50 text-amber-800 mr-1">{{ $li->defectCategory->name }}</span>
                                    @endif
                                    <span>{{ $li->notes ?: '—' }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada catatan inspeksi QC line pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($lineInspections->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $lineInspections->links() }}</div>
            @endif
        </div>
    @endif

    @if ($activeTab === 'inspections' && $smvEnabled && $inspections)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Operator</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Order &amp; Operasi</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Inspeksi / Lolos</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Defect QC (pcs)</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Catatan Temuan (Laporan)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($inspections as $insp)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono tabular-nums text-slate-700">{{ $insp->inspection_date->format('d M Y') }}</td>
                                <td class="px-3 py-2.5">
                                    <p class="font-medium text-slate-900">{{ $insp->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $insp->employee->employee_code }} · {{ $insp->employee->department?->name ?? '—' }}</p>
                                </td>
                                <td class="px-3 py-2.5">
                                    <p class="font-medium text-slate-800">{{ $insp->operation->operation_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $insp->order->style_code }} — {{ $insp->order->style_name }} ({{ $insp->order->order_number }})</p>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-800">{{ $insp->inspection_qty }} / {{ $insp->passed_first_pass_qty }}</td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums">
                                    <span class="{{ $insp->defect_qty > 0 ? 'text-amber-700 font-semibold' : 'text-slate-400' }}">{{ $insp->defect_qty }}</span>
                                </td>
                                <td class="px-3 py-2.5">
                                    @if ($insp->defectRecords->isEmpty())
                                        <span class="text-emerald-700 font-medium">Zero Defect</span>
                                    @else
                                        <div class="flex flex-wrap gap-1">
                                            @foreach ($insp->defectRecords as $dr)
                                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $dr->rootCause->cause_group->badgeClasses() }}">
                                                    {{ $dr->rootCause->cause_group->value }} ({{ $dr->defect_qty }})
                                                </span>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada inspeksi QC pada periode {{ $selectedMonth }}.</td>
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

    <!-- TAB 3: Defects & Root Cause Investigation -->
    @if ($activeTab === 'defects' && $defects)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan &amp; Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Kategori Defect</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Root Cause &amp; Dampak Skor</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Qty</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status Investigasi</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($defects as $def)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $def->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $def->employee->employee_code }} · {{ $def->inspection->inspection_date->format('d M Y') }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $def->category->name }}</p>
                                    <div class="mt-0.5 flex items-center gap-1.5">
                                        <span class="inline-flex rounded-full px-1.5 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $def->category->severity->badgeClasses() }}">{{ $def->category->severity->label() }}</span>
                                        @if ($def->is_repeated_defect)
                                            <span class="inline-flex rounded-full bg-red-50 px-1.5 py-0.5 text-[10px] font-semibold text-red-700">Repeated</span>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $def->rootCause->cause_group->badgeClasses() }}">
                                        {{ $def->rootCause->name }}
                                    </span>
                                    <p class="mt-0.5 text-[11px] {{ $def->affects_operator_score ? 'text-red-700 font-medium' : 'text-blue-700' }}">
                                        {{ $def->affects_operator_score ? 'Memotong skor operator' : 'Tidak memotong skor (Non-Operator / Dismissed)' }}
                                    </p>
                                </td>
                                <td class="px-3 py-3 text-right font-mono font-semibold text-slate-900 tabular-nums">{{ $def->defect_qty }}</td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $def->investigation_status->badgeClasses() }}">
                                        {{ $def->investigation_status->label() }}
                                    </span>
                                    @if ($def->investigation_notes)
                                        <p class="mt-0.5 text-[11px] text-slate-500 max-w-xs line-clamp-2">{{ $def->investigation_notes }}</p>
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    @can('qc.investigate')
                                        <button type="button" wire:click="openInvestigateModal({{ $def->id }})" class="rounded-md border border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer">
                                            Investigasi / Koreksi
                                        </button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada catatan defect sesuai filter.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($defects->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $defects->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 4: Reference Classifications & 6 Mandatory Root Causes -->
    @if ($activeTab === 'reference')
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h3 class="text-sm font-semibold text-slate-900">6 Kelompok Root Cause Wajib (Aturan Atribusi Adil)</h3>
                </div>
                <div class="divide-y divide-slate-100">
                    @foreach ($rootCauses as $rc)
                        <div class="px-4 py-3 flex items-start justify-between gap-3 text-xs">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-mono font-semibold text-slate-700">{{ $rc->code }}</span>
                                    <span class="font-semibold text-slate-900">{{ $rc->name }}</span>
                                </div>
                                <p class="mt-0.5 text-slate-500">{{ $rc->description }}</p>
                            </div>
                            <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset shrink-0 {{ $rc->cause_group->badgeClasses() }}">
                                {{ $rc->affects_operator_score ? 'Pengaruhi Skor' : 'Dikecualikan' }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h3 class="text-sm font-semibold text-slate-900">Klasifikasi Defect Garmen ({{ $defectCategories->count() }})</h3>
                </div>
                <div class="divide-y divide-slate-100">
                    @foreach ($defectCategories as $cat)
                        <div class="px-4 py-3 flex items-center justify-between gap-3 text-xs">
                            <div>
                                <p class="font-medium text-slate-900"><span class="font-mono text-slate-500 mr-1.5">{{ $cat->code }}</span>{{ $cat->name }}</p>
                                <p class="text-[11px] text-slate-500">{{ $cat->description }}</p>
                            </div>
                            <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset shrink-0 {{ $cat->severity->badgeClasses() }}">
                                {{ $cat->severity->label() }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <!-- DRAWER: QC Breakdown -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dEv = $detailRow['evaluation'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Rincian Kalkulasi Otomatis QC</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Periode {{ $selectedMonth }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dEv['is_complete'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="text-slate-600 font-medium">Status Penilaian QC ({{ $dEv['profile_code'] ?? 'Default' }})</p>
                            <p class="mt-0.5 font-semibold {{ $dEv['is_complete'] ? 'text-emerald-800' : 'text-amber-800' }}">{{ $dEv['status'] }}</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dEv['total_score'] ?? '—' }}</p>
                    </div>

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">Breakdown 3 Indikator QC Aktual (bcmath)</h4>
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
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-4 space-y-3">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Ringkasan Hasil Inspeksi QC (Murni dari Tim QC)</h4>
                            <dl class="grid grid-cols-2 gap-2 text-slate-700">
                                <div>Total Unit Diinspeksi: <strong class="font-mono">{{ number_format($dEv['metrics']['total_inspected_qty']) }} pcs</strong></div>
                                <div>Lolos Pertama Kali (FPY): <strong class="font-mono text-emerald-700">{{ number_format($dEv['metrics']['actual_fpy_qty']) }} pcs</strong></div>
                                <div>Total Defect Aktual QC: <strong class="font-mono text-red-700">{{ number_format($dEv['metrics']['actual_defect_qty']) }} pcs ({{ $dEv['metrics']['actual_defect_rate_pct'] }}%)</strong></div>
                                <div>Total Rework Aktual QC: <strong class="font-mono text-amber-700">{{ number_format($dEv['metrics']['actual_rework_qty']) }} pcs ({{ $dEv['metrics']['actual_rework_rate_pct'] }}%)</strong></div>
                                <div>Jumlah Sesi Inspeksi: <strong class="font-mono">{{ $dEv['metrics']['inspections_count'] }} kali</strong></div>
                                @if (($dEv['metrics']['scoring_mode'] ?? 'individual_smv') === 'line_non_smv')
                                    <div>Hari Hadir HRD: <strong class="font-mono">{{ $dEv['metrics']['attended_days_count'] ?? 0 }} hari</strong></div>
                                @else
                                    <div>Defect Dibatalkan (Salah Catat): <strong class="font-mono text-slate-600">{{ $dEv['metrics']['dismissed_defect_qty'] ?? 0 }} pcs</strong></div>
                                @endif
                            </dl>
                            @if (! empty($dEv['metrics']['line_breakdown']))
                                <div class="pt-2 border-t border-slate-200 space-y-1">
                                    <p class="text-[11px] font-semibold text-slate-600">Proporsi Line Inspeksi QC:</p>
                                    @foreach ($dEv['metrics']['line_breakdown'] as $lb)
                                        <p class="text-[11px] text-slate-700">
                                            • <strong>{{ $lb['department_name'] }}</strong>: {{ $lb['matched_days'] }} hari hadir ({{ number_format($lb['inspected_qty']) }} diperiksa, {{ number_format($lb['defect_qty']) }} defect, {{ number_format($lb['rework_qty']) }} rework)
                                        </p>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Daily Line QC Inspection (Non-SMV Mode) -->
    @if ($showLineInspectionModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showLineInspectionModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Catat Inspeksi QC Harian Line</h3>
                        <p class="text-xs text-slate-500">Murni hasil pemeriksaan Tim QC per Line — tanpa atribusi kesalahan individu &amp; tanpa self-detected.</p>
                    </div>
                    <button type="button" wire:click="$set('showLineInspectionModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveLineInspection" class="p-6 space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Line / Departemen Diperiksa *</label>
                            <select wire:model="lqc_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Line --</option>
                                @foreach ($prodLines as $line)
                                    <option value="{{ $line->id }}">{{ $line->name }} ({{ $line->code }})</option>
                                @endforeach
                            </select>
                            @error('lqc_department_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Inspeksi *</label>
                            <input type="date" wire:model="lqc_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('lqc_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tahap Pemeriksaan QC *</label>
                            <select wire:model="lqc_stage" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="endline">QC Endline (Utama)</option>
                                <option value="inline">QC Inline</option>
                                <option value="final_aql">Final AQL</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Total Pcs Diperiksa QC *</label>
                            <input type="number" min="1" wire:model.live="lqc_inspection_qty" placeholder="Misal: 500" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('lqc_inspection_qty') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Total Defect Aktual (pcs) *</label>
                            <input type="number" min="0" wire:model.live="lqc_defect_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('lqc_defect_qty') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Total Rework Aktual (pcs) *</label>
                            <input type="number" min="0" wire:model.live="lqc_rework_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('lqc_rework_qty') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kategori Defect Dominan (Opsional)</label>
                            <select wire:model="lqc_defect_category_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Tanpa Kategori Khusus --</option>
                                @foreach ($defectCategories as $dc)
                                    <option value="{{ $dc->id }}">{{ $dc->code }} — {{ $dc->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Style (Opsional)</label>
                            <input type="text" wire:model="lqc_style_code" placeholder="Misal: STY-JKT-01" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                        </div>
                    </div>

                    @if ($lineQcModalPreview)
                        <div class="rounded-lg border border-emerald-200 bg-emerald-50/70 px-3.5 py-2.5 text-xs text-emerald-900 flex flex-wrap items-center justify-between gap-2">
                            <span>Pratinjau Inspeksi QC:</span>
                            <span class="font-mono font-semibold tabular-nums">
                                Defect {{ $lineQcModalPreview['defect_pct'] }}% · FPY {{ $lineQcModalPreview['fpy_pct'] }}% · Rework {{ $lineQcModalPreview['rework_pct'] }}%
                            </span>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan QC</label>
                        <input type="text" wire:model="lqc_notes" placeholder="Opsional..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showLineInspectionModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Inspeksi QC</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Record QC Inspection -->
    @if ($showInspectionModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showInspectionModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Hasil Inspeksi QC</h3>
                    <button type="button" wire:click="$set('showInspectionModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveInspection" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <!-- Operator / Karyawan (Live Search by NIK or Name) -->
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Operator / Karyawan *</label>
                            @if ($insp_employee_id !== '')
                                <div class="flex items-center justify-between gap-2 rounded-lg border border-emerald-300 bg-emerald-50/70 px-3 py-2">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <x-lucide-check-circle-2 class="w-4 h-4 text-emerald-600 shrink-0" />
                                        <span class="text-sm font-medium text-emerald-950 truncate">{{ $insp_employee_label }}</span>
                                    </div>
                                    <button type="button" wire:click="clearInspectionEmployee" class="shrink-0 rounded-md border border-emerald-300 bg-white px-2.5 py-1 text-xs font-medium text-emerald-800 hover:bg-emerald-100 cursor-pointer">
                                        Ganti
                                    </button>
                                </div>
                            @else
                                <div class="relative">
                                    <div class="flex items-center rounded-lg border border-slate-300 bg-white px-3 focus-within:border-blue-600 focus-within:ring-1 focus-within:ring-blue-600">
                                        <x-lucide-search class="w-4 h-4 text-slate-400 mr-2 shrink-0" />
                                        <input
                                            type="text"
                                            wire:model.live.debounce.200ms="insp_employee_query"
                                            placeholder="Ketik NIK (mis. 13968 / YHS13968) atau nama operator..."
                                            autocomplete="off"
                                            class="w-full py-2 text-sm bg-transparent border-0 focus:outline-none"
                                        >
                                    </div>

                                    <div class="mt-1.5 rounded-lg border border-slate-200 bg-white divide-y divide-slate-100 max-h-44 overflow-y-auto shadow-sm">
                                        @forelse ($modalEmployeeSuggestions as $e)
                                            <button
                                                type="button"
                                                wire:key="qc-emp-{{ $e->id }}"
                                                wire:click="selectInspectionEmployee({{ $e->id }})"
                                                class="w-full px-3 py-2 text-left hover:bg-blue-50/70 transition flex items-center justify-between gap-2 cursor-pointer"
                                            >
                                                <div class="min-w-0">
                                                    <p class="text-xs font-semibold text-slate-900 truncate">{{ $e->full_name }}</p>
                                                    <p class="text-[11px] text-slate-500 truncate">{{ $e->position?->name ?? 'Operator' }}</p>
                                                </div>
                                                <div class="flex items-center gap-1.5 shrink-0">
                                                    <span class="rounded bg-slate-100 px-1.5 py-0.5 font-mono text-[11px] font-medium text-slate-700">{{ $e->employee_code }}</span>
                                                    <span class="rounded bg-blue-50 px-1.5 py-0.5 text-[11px] font-medium text-blue-700">{{ $e->department?->name ?? '—' }}</span>
                                                </div>
                                            </button>
                                        @empty
                                            <div class="px-3 py-3 text-xs text-slate-500 text-center">
                                                @if (trim($insp_employee_query) !== '')
                                                    Tidak ada karyawan aktif cocok dengan "{{ $insp_employee_query }}".
                                                @else
                                                    Ketik NIK atau nama karyawan untuk mencari.
                                                @endif
                                            </div>
                                        @endforelse
                                    </div>
                                    <p class="mt-1 text-[11px] text-slate-500">
                                        Ketik angka NIK (contoh: <span class="font-mono">13968</span>) atau nama karyawan, lalu klik nama pada daftar.
                                    </p>
                                </div>
                            @endif
                            @error('insp_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <!-- Style / Production Order (Select Existing OR Manual Input -> Auto Saved to DB) -->
                        <div class="sm:col-span-2">
                            <div class="flex items-center justify-between gap-2 mb-1">
                                <label class="block text-xs font-medium text-slate-700">Style / Production Order *</label>
                                <button
                                    type="button"
                                    wire:click="toggleNewStyleMode"
                                    class="inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-[11px] font-medium transition cursor-pointer {{ $addingNewStyle ? 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' : 'border-blue-200 bg-blue-50 text-blue-700 hover:bg-blue-100' }}"
                                >
                                    @if ($addingNewStyle)
                                        <x-lucide-arrow-left class="w-3 h-3" /> Pilih dari Daftar
                                    @else
                                        <x-lucide-plus class="w-3 h-3" /> Input Style Baru
                                    @endif
                                </button>
                            </div>

                            @if (! $addingNewStyle)
                                <select wire:model="insp_order_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    <option value="">-- Pilih Style / Production Order --</option>
                                    @foreach ($orders as $o)
                                        <option value="{{ $o->id }}">{{ $o->style_code }} — {{ $o->style_name }} ({{ $o->order_number }})</option>
                                    @endforeach
                                </select>
                                @error('insp_order_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            @else
                                <div class="rounded-lg border border-blue-200 bg-blue-50/50 p-3.5 space-y-3">
                                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                        <div>
                                            <label class="block text-[11px] font-medium text-slate-700 mb-1">Kode Style *</label>
                                            <input type="text" wire:model="new_style_code" placeholder="mis. ST-JACKET-01" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm font-mono uppercase">
                                            @error('new_style_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                        </div>
                                        <div>
                                            <label class="block text-[11px] font-medium text-slate-700 mb-1">Nama Style (Opsional)</label>
                                            <input type="text" wire:model="new_style_name" placeholder="mis. Men Winter Jacket" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                                        </div>
                                        <div>
                                            <label class="block text-[11px] font-medium text-slate-700 mb-1">Buyer (Opsional)</label>
                                            <input type="text" wire:model="new_style_buyer" placeholder="mis. Uniqlo / H&M" class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-sm">
                                        </div>
                                    </div>
                                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                        <p class="text-[11px] text-blue-800">
                                            Otomatis tersimpan permanen ke database sehingga tidak perlu input ulang lagi.
                                        </p>
                                        <button
                                            type="button"
                                            wire:click="saveQuickStyle"
                                            class="inline-flex items-center gap-1 rounded-md bg-blue-600 px-3 py-1.5 text-xs font-medium text-white hover:bg-blue-700 cursor-pointer shrink-0"
                                        >
                                            <x-lucide-save class="w-3.5 h-3.5" /> Simpan Style ke Database
                                        </button>
                                    </div>
                                </div>
                            @endif
                        </div>

                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Operasi *</label>
                            <select wire:model="insp_operation_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Operasi --</option>
                                @foreach ($operations as $op)
                                    <option value="{{ $op->id }}">{{ $op->operation_code }} — {{ $op->operation_name }}</option>
                                @endforeach
                            </select>
                            @error('insp_operation_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:col-span-2 grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Inspeksi *</label>
                                <input type="date" wire:model="insp_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Jumlah Diinspeksi QC (pcs) *</label>
                                <input type="number" wire:model="insp_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Total Temuan Defect QC (pcs)</label>
                                <input type="number" wire:model.live="def_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                                @error('def_qty') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </div>

                    @if ((int) $def_qty > 0)
                        <div class="pt-4 border-t border-slate-100 space-y-3 rounded-lg bg-slate-50 p-4">
                            <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-700">Detail Defect untuk Laporan Kualitas (Opsional — Skor Memakai Defect Aktual)</h4>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Kategori Defect (Opsional untuk Laporan)</label>
                                    <select wire:model="def_category_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        <option value="">-- Pilih Kategori (Opsional) --</option>
                                        @foreach ($defectCategories as $cat)
                                            <option value="{{ $cat->id }}">{{ $cat->name }} ({{ $cat->severity->label() }})</option>
                                        @endforeach
                                    </select>
                                    @error('def_category_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Root Cause Laporan Kualitas (Opsional)</label>
                                    <select wire:model="def_root_cause_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        <option value="">-- Tanpa Klasifikasi Root Cause --</option>
                                        @foreach ($rootCauses as $rc)
                                            <option value="{{ $rc->id }}">{{ $rc->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('def_root_cause_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Jumlah Rework (pcs)</label>
                                    <input type="number" wire:model="def_rework_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono bg-white">
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Status Catatan Inspeksi</label>
                                    <select wire:model="def_investigation_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        @foreach ($investigationStatuses as $is)
                                            <option value="{{ $is->value }}">{{ $is->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                                <input type="checkbox" wire:model="def_is_repeated" class="rounded border-slate-300">
                                <span>Tandai sebagai Repeated Defect (catatan laporan kualitas — tidak memberi penalti tambahan pada skor)</span>
                            </label>
                        </div>
                    @endif

                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="insp_quality_compliant" class="rounded border-slate-300">
                        <span>Patuh standar kualitas &amp; prosedur pemeriksaan QC</span>
                    </label>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showInspectionModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Inspeksi</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Investigate & Re-Attribute Root Cause -->
    @if ($showInvestigateModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showInvestigateModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Investigasi &amp; Koreksi Root Cause Defect</h3>
                        <p class="text-xs text-slate-500 mt-0.5">{{ $investigatingDefectSummary }}</p>
                    </div>
                    <button type="button" wire:click="$set('showInvestigateModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="submitInvestigation" class="p-6 space-y-4">
                    <div class="rounded-lg bg-blue-50 border border-blue-200 p-3 text-xs text-blue-800">
                        Klasifikasi root cause disimpan untuk laporan analisis kualitas dan tidak mengubah skor individu berbasis dugaan penyebab. Hanya status <strong>Dibatalkan (Dismissed / Salah Catat)</strong> yang mengeluarkan catatan defect dari perhitungan skor QC aktual.
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Root Cause untuk Laporan Kualitas *</label>
                        <select wire:model="inv_root_cause_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            @foreach ($rootCauses as $rc)
                                <option value="{{ $rc->id }}">{{ $rc->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Status Hasil Investigasi *</label>
                        <select wire:model="inv_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            @foreach ($investigationStatuses as $is)
                                <option value="{{ $is->value }}">{{ $is->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Bukti &amp; Kesimpulan Investigasi (Wajib Audit) *</label>
                        <textarea wire:model="inv_notes" rows="3" placeholder="Jelaskan hasil pengecekan mekanik / QA / supervisor..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('inv_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showInvestigateModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Hasil Investigasi</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
