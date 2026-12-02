<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Penilaian Produksi Berbasis SMV &amp; Output Aktual</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kalkulasi otomatis 7 indikator produksi dengan kalibrasi SMV, tingkat kesulitan style, dan pengecualian downtime non-operator.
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
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Skor Produksi</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgProdScore !== null ? $avgProdScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Terkalibrasi SMV · Tanpa perbandingan output mentah</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Kelengkapan Data Produksi</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs {{ $pendingCount > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                {{ $pendingCount > 0 ? "{$pendingCount} operator berstatus PENDING ASSESSMENT" : '100% operator lini produksi lengkap' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Total Earned Standard Minutes</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ number_format((float) $totalEarnedSmv, 0) }} <span class="text-sm font-normal text-slate-500">mnt</span></p>
            <p class="mt-1 text-xs text-slate-500">Akumulasi Output Aktual × SMV Terkalibrasi</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Downtime Non-Operator</p>
            <p class="mt-2 text-3xl font-semibold text-blue-700 tabular-nums">{{ number_format($nonOpDowntimeTotal) }} <span class="text-sm font-normal text-slate-500">mnt</span></p>
            <p class="mt-1 text-xs text-slate-500">Otomatis mengurangi pembagi &amp; target (tanpa penalti)</p>
        </div>
    </div>

    <!-- Navigation Tabs & Action Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    'scores' => 'Skor Otomatis Produksi',
                    'outputs' => 'Log Output Harian',
                    'orders' => 'Order & Standar SMV',
                    'downtime' => 'Downtime & Atribusi',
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

            @can('production.manage')
                <div class="flex flex-wrap items-center gap-1.5">
                    <button type="button" wire:click="openOutputModal" class="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                        <x-lucide-plus class="w-3.5 h-3.5" /> Catat Output Harian
                    </button>
                    <button type="button" wire:click="openDowntimeModal" class="inline-flex items-center gap-1 rounded-lg border border-blue-200 bg-blue-50 px-2.5 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer whitespace-nowrap">
                        <x-lucide-timer-off class="w-3.5 h-3.5" /> Catat Downtime
                    </button>
                    @if ($activeTab === 'orders')
                        <button type="button" wire:click="openOrderModal" class="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap">
                            <x-lucide-package-plus class="w-3.5 h-3.5" /> Tambah Order
                        </button>
                        <button type="button" wire:click="openOperationModal" class="inline-flex items-center gap-1 rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap">
                            <x-lucide-gauge class="w-3.5 h-3.5" /> Tambah SMV Operasi
                        </button>
                    @endif
                </div>
            @endcan
        </div>

        <div class="flex flex-wrap items-center gap-2.5 pt-2.5 border-t border-slate-100">
            <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-72">
                <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama, NIK YHS, order, style..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
            </div>

            <select wire:model.live="filterSectionId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                <option value="">Semua Bagian Produksi</option>
                @foreach ($prodSections as $sec)
                    <option value="{{ $sec->id }}">{{ $sec->name }}</option>
                @endforeach
            </select>
        </div>
    </div>

    <!-- TAB 1: Automated 7-Indicator Production Scores -->
    @if ($activeTab === 'scores')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
                <span>Bobot Produksi: Target 30% · Produktivitas SMV 25% · Utilisasi Waktu 10% · Penyelesaian 10% · Rework 10% · SOP 10% · Fleksibilitas 5%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Operator / Departemen</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Target Achievement 30%">TGT</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="SMV Productivity 25%">PRD</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Working Time Utilization 10%">UTL</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Job Completion 10%">CMP</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Rework Rate 10%">RWK</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="SOP Compliance 10%">SOP</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Work Flexibility 5%">FLX</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor Prod</th>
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
                                    <p class="text-[11px] text-slate-500 font-mono">{{ $emp->employee_code }} · {{ $emp->department?->name ?? $emp->section?->name ?? 'Produksi' }}</p>
                                </td>

                                @foreach (['PROD-TGT', 'PROD-PRD', 'PROD-UTL', 'PROD-CMP', 'PROD-RWK', 'PROD-SOP', 'PROD-FLX'] as $code)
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
                                <td colspan="10" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada karyawan produksi cocok.</td>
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

    <!-- TAB 2: Daily Output Logs -->
    @if ($activeTab === 'outputs' && $outputLogs)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Operator</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Order / Style &amp; Operasi</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">SMV</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Output / Target</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Earned SMV</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Rework</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($outputLogs as $log)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono tabular-nums text-slate-700">{{ $log->record_date->format('d M Y') }}</td>
                                <td class="px-3 py-2.5">
                                    <p class="font-medium text-slate-900">{{ $log->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $log->employee->employee_code }} · {{ $log->employee->section?->name }}</p>
                                </td>
                                <td class="px-3 py-2.5">
                                    <p class="font-medium text-slate-800">{{ $log->operation->operation_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $log->order->order_number }} · {{ $log->order->style_code }}</p>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-700">{{ number_format((float) $log->smv_applied, 2) }}</td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-900">
                                    <strong>{{ $log->actual_output }}</strong> <span class="text-slate-400">/ {{ number_format((float) $log->adjusted_target_snapshot, 0) }}</span>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono font-semibold text-blue-700 tabular-nums">{{ number_format((float) $log->earned_standard_minutes, 1) }}m</td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums {{ $log->rework_qty > 0 ? 'text-amber-700 font-semibold' : 'text-slate-400' }}">{{ $log->rework_qty }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada output tercatat pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($outputLogs->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $outputLogs->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 3: Production Orders & Operations SMV -->
    @if ($activeTab === 'orders')
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h3 class="text-sm font-semibold text-slate-900">Production Orders ({{ $orders->count() }})</h3>
                </div>
                <div class="divide-y divide-slate-100">
                    @foreach ($orders as $ord)
                        <div class="px-4 py-3 flex items-center justify-between gap-3 text-xs">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-mono font-semibold text-slate-900">{{ $ord->order_number }}</span>
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $ord->status->badgeClasses() }}">{{ $ord->status->label() }}</span>
                                </div>
                                <p class="mt-0.5 font-medium text-slate-800">{{ $ord->style_name }} <span class="font-mono text-slate-500">({{ $ord->style_code }})</span></p>
                                <p class="text-[11px] text-slate-500">Buyer: {{ $ord->buyer_name }} · Faktor Kesulitan: <strong class="font-mono">{{ number_format((float) $ord->difficulty_factor, 2) }}×</strong></p>
                            </div>
                            <div class="text-right shrink-0 font-mono tabular-nums">
                                <p class="font-semibold text-slate-900">{{ number_format($ord->completed_qty) }} / {{ number_format($ord->order_qty) }}</p>
                                <p class="text-[11px] text-slate-500">Due {{ $ord->due_date->format('d M Y') }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h3 class="text-sm font-semibold text-slate-900">Standar Operasi &amp; SMV ({{ $operations->count() }})</h3>
                </div>
                <div class="divide-y divide-slate-100">
                    @foreach ($operations as $op)
                        <div class="px-4 py-3 flex items-center justify-between gap-3 text-xs">
                            <div>
                                <div class="flex items-center gap-2">
                                    <span class="font-mono font-semibold text-slate-700">{{ $op->operation_code }}</span>
                                    <span class="text-[11px] text-slate-500">{{ $op->section?->name }}</span>
                                </div>
                                <p class="mt-0.5 font-medium text-slate-900">{{ $op->operation_name }}</p>
                                <p class="text-[11px] text-slate-500">{{ $op->machine_type ?? 'Manual' }} · {{ $op->difficulty_level->label() }}</p>
                            </div>
                            <div class="text-right shrink-0">
                                <span class="inline-flex items-center rounded-lg bg-slate-100 px-2.5 py-1 font-mono font-semibold text-slate-900 tabular-nums">
                                    {{ number_format((float) $op->standard_smv, 2) }} SMV
                                </span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <!-- TAB 4: Downtime & Attribution Fairness -->
    @if ($activeTab === 'downtime' && $downtimeLogs)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan / Bagian</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Kategori &amp; Atribusi</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Durasi</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Keterangan</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($downtimeLogs as $dwn)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3 whitespace-nowrap font-mono tabular-nums text-slate-700">{{ $dwn->record_date->format('d M Y') }}</td>
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $dwn->employee?->full_name ?? 'Seluruh Bagian' }}</p>
                                    <p class="text-[11px] text-slate-500">{{ $dwn->section?->name ?? '-' }} {{ $dwn->order ? '· '.$dwn->order->order_number : '' }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $dwn->category->badgeClasses() }}">
                                        {{ $dwn->category->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right font-mono font-semibold text-slate-900 tabular-nums">{{ $dwn->downtime_minutes }} mnt</td>
                                <td class="px-3 py-3 text-slate-600 max-w-md">{{ $dwn->reason }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada catatan downtime pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($downtimeLogs->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $downtimeLogs->links() }}</div>
            @endif
        </div>
    @endif

    <!-- DRAWER: SMV Production Calculation Breakdown -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dEv = $detailRow['evaluation'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Rincian Kalkulasi Produksi Berbasis SMV</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Periode {{ $selectedMonth }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dEv['is_complete'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="text-slate-600 font-medium">Status Penilaian Produksi ({{ $dEv['profile_code'] ?? 'Default' }})</p>
                            <p class="mt-0.5 font-semibold {{ $dEv['is_complete'] ? 'text-emerald-800' : 'text-amber-800' }}">{{ $dEv['status'] }}</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dEv['total_score'] ?? '—' }}</p>
                    </div>

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">Breakdown 7 Indikator Produksi (bcmath)</h4>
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
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500 mb-2">Metrik SMV &amp; Waktu Kerja Aktual</h4>
                            <dl class="grid grid-cols-2 gap-2 text-slate-700">
                                <div>Total Output Aktual: <strong class="font-mono">{{ number_format($dEv['metrics']['total_actual_output']) }} pcs</strong></div>
                                <div>Earned Standard Minutes: <strong class="font-mono text-blue-700">{{ $dEv['metrics']['earned_standard_minutes'] }} mnt</strong></div>
                                <div>Jam Kerja Efektif: <strong class="font-mono">{{ $dEv['metrics']['effective_working_minutes'] }} mnt</strong></div>
                                <div>Available Working Min: <strong class="font-mono">{{ $dEv['metrics']['available_working_minutes'] }} mnt</strong></div>
                                <div>Downtime Non-Operator: <strong class="font-mono text-blue-700">{{ $dEv['metrics']['non_operator_downtime_minutes'] }} mnt</strong></div>
                                <div>Downtime Operator: <strong class="font-mono text-red-700">{{ $dEv['metrics']['operator_downtime_minutes'] }} mnt</strong></div>
                                <div>Total Rework: <strong class="font-mono">{{ $dEv['metrics']['total_rework_qty'] }} pcs ({{ $dEv['metrics']['rework_rate_pct'] }}%)</strong></div>
                                <div>Variasi Operasi: <strong class="font-mono">{{ $dEv['metrics']['distinct_operations_count'] }} proses</strong></div>
                            </dl>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Daily Production Output -->
    @if ($showOutputModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showOutputModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Output Produksi Harian</h3>
                    <button type="button" wire:click="$set('showOutputModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveOutput" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Karyawan / Operator *</label>
                        <select wire:model="out_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">-- Pilih Operator --</option>
                            @foreach ($prodEmployees as $e)
                                <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }} — {{ $e->department?->name ?? $e->section?->name ?? 'Produksi' }})</option>
                            @endforeach
                        </select>
                        @error('out_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Production Order *</label>
                            <select wire:model="out_order_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Order --</option>
                                @foreach ($orders as $o)
                                    <option value="{{ $o->id }}">{{ $o->order_number }} ({{ $o->style_code }})</option>
                                @endforeach
                            </select>
                            @error('out_order_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Operasi &amp; SMV *</label>
                            <select wire:model="out_operation_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Operasi --</option>
                                @foreach ($operations as $op)
                                    <option value="{{ $op->id }}">{{ $op->operation_code }} — {{ $op->operation_name }} ({{ number_format((float) $op->standard_smv, 2) }} SMV)</option>
                                @endforeach
                            </select>
                            @error('out_operation_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal *</label>
                            <input type="date" wire:model="out_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jam Kerja Efektif (Menit) *</label>
                            <input type="number" wire:model="out_working_minutes" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Output Aktual (pcs) *</label>
                            <input type="number" wire:model="out_actual_output" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('out_actual_output') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Rework (pcs)</label>
                            <input type="number" wire:model="out_rework_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('out_rework_qty') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-4 text-xs text-slate-700">
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" wire:model="out_sop_compliant" class="rounded border-slate-300">
                            <span>Patuh SOP Operasi</span>
                        </label>
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" wire:model="out_on_time" class="rounded border-slate-300">
                            <span>Order Selesai Tepat Waktu</span>
                        </label>
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showOutputModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Output</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Downtime -->
    @if ($showDowntimeModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showDowntimeModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Downtime Produksi</h3>
                    <button type="button" wire:click="$set('showDowntimeModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveDowntime" class="p-6 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Operator (Opsional)</label>
                            <select wire:model="dwn_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Seluruh Bagian --</option>
                                @foreach ($prodEmployees as $e)
                                    <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Bagian</label>
                            <select wire:model="dwn_section_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Bagian --</option>
                                @foreach ($prodSections as $s)
                                    <option value="{{ $s->id }}">{{ $s->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal *</label>
                            <input type="date" wire:model="dwn_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Durasi (Menit) *</label>
                            <input type="number" wire:model="dwn_minutes" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Kategori &amp; Atribusi *</label>
                        <select wire:model="dwn_category" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            @foreach ($downtimeCategories as $cat)
                                <option value="{{ $cat->value }}">{{ $cat->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Keterangan *</label>
                        <textarea wire:model="dwn_reason" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('dwn_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showDowntimeModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Downtime</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Add Order -->
    @if ($showOrderModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showOrderModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Tambah Production Order Baru</h3>
                    <button type="button" wire:click="$set('showOrderModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveOrder" class="p-6 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nomor Order *</label>
                            <input type="text" wire:model="ord_number" placeholder="PO-YHS-2026-104" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                            @error('ord_number') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Buyer *</label>
                            <input type="text" wire:model="ord_buyer" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Style *</label>
                            <input type="text" wire:model="ord_style_code" placeholder="STY-2026-01" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Style *</label>
                            <input type="text" wire:model="ord_style_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Qty Order *</label>
                            <input type="number" wire:model="ord_qty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Faktor Kesulitan (1.00–1.50)</label>
                            <input type="number" step="0.01" wire:model="ord_difficulty_factor" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Mulai *</label>
                            <input type="date" wire:model="ord_start_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Target Selesai *</label>
                            <input type="date" wire:model="ord_due_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showOrderModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Order</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Add Operation & SMV -->
    @if ($showOperationModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showOperationModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Tambah Standar Operasi &amp; SMV</h3>
                    <button type="button" wire:click="$set('showOperationModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveOperation" class="p-6 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Bagian *</label>
                            <select wire:model="op_section_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Bagian --</option>
                                @foreach ($prodSections as $s)
                                    <option value="{{ $s->id }}">{{ $s->name }}</option>
                                @endforeach
                            </select>
                            @error('op_section_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Operasi *</label>
                            <input type="text" wire:model="op_code" placeholder="OP-SEW-05" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                            @error('op_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Operasi *</label>
                            <input type="text" wire:model="op_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Standard SMV (Menit/pcs) *</label>
                            <input type="number" step="0.0001" wire:model="op_smv" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tingkat Kesulitan *</label>
                            <select wire:model="op_difficulty" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($difficultyLevels as $dl)
                                    <option value="{{ $dl->value }}">{{ $dl->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tipe Mesin</label>
                            <input type="text" wire:model="op_machine" placeholder="Single Needle / Overlock 4T" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showOperationModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan SMV</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
