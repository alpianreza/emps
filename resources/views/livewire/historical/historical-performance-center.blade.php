<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Histori Performa Multi-Tahun &amp; Pembobotan Historis</h1>
            <p class="mt-1 text-sm text-slate-500">
                Pembobotan otomatis <strong>12 Bln Terakhir 50% · 12 Bln Sebelumnya 30% · Periode Lebih Awal 20%</strong> (normalisasi otomatis bila masa kerja &lt; 3 tahun) dengan pelacakan KPI lintas jabatan.
            </p>
        </div>

        @can('scoring.run')
            <button type="button" wire:click="syncAllHistory" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap shrink-0">
                <x-lucide-refresh-cw class="w-3.5 h-3.5" /> Sinkronkan Histori Multi-Tahun
            </button>
        @endcan
    </div>

    <!-- 4 KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Skor Kumulatif</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgCumulativeScore ?? '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Skor tertimbang historis (50/30/20%)</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Karyawan Memiliki Histori</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $withHistoryCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Berbasis hasil COMPLETE terverifikasi</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Histori ≥ 3 Tahun (50/30/20%)</p>
            <p class="mt-2 text-3xl font-semibold text-blue-700 tabular-nums">{{ $multiYear3PlusCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Memenuhi bobot penuh lintas tahun</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Tren Meningkat (Improving)</p>
            <p class="mt-2 text-3xl font-semibold text-emerald-700 tabular-nums">{{ $improvingCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Kenaikan skor ≥ +2.00 poin lintas tahun</p>
        </div>
    </div>

    <!-- Filters & Historical Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="p-4 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2.5">
            <div class="flex flex-wrap items-center gap-2.5">
                <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-64">
                    <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                    <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama atau NIK YHS..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
                </div>

                <select wire:model.live="filterDepartmentId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Departemen</option>
                    @foreach ($departments as $d)
                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                    @endforeach
                </select>

                <select wire:model.live="filterTrend" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Arah Tren</option>
                    @foreach ($trends as $tr)
                        <option value="{{ $tr->value }}">{{ $tr->label() }}</option>
                    @endforeach
                </select>
            </div>

            <span class="text-[11px] text-slate-500">Urut berdasarkan Skor Kumulatif Tertinggi</span>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan &amp; Masa Kerja</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Riwayat Skor Tahunan</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Skema Bobot</th>
                        <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Kumulatif</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tren</th>
                        <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Timeline</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($rows as $row)
                        @php
                            $emp = $row['employee'];
                            $sum = $row['summary'];
                        @endphp
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-3 py-3">
                                <a href="{{ route('employees.show', $emp) }}" class="font-medium text-slate-900 hover:text-blue-700 block truncate max-w-[180px]">
                                    {{ $emp->full_name }}
                                </a>
                                <p class="text-[11px] font-mono text-slate-500">
                                    {{ $emp->employee_code }} · {{ $emp->tenureLabel() }}
                                </p>
                            </td>

                            <td class="px-3 py-3">
                                @if ($sum['has_history'])
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        @foreach ($sum['timeline'] as $yr)
                                            <span class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-slate-50 px-2 py-0.5 font-mono text-[11px]">
                                                <span class="text-slate-500">{{ $yr['assessment_year'] }}:</span>
                                                <strong class="text-slate-900">{{ $yr['average_score'] }}</strong>
                                                <span class="text-[10px] text-slate-400">({{ (float) $yr['applied_weight_pct'] }}%)</span>
                                            </span>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="text-slate-400">Belum ada periode COMPLETE</span>
                                @endif
                            </td>

                            <td class="px-3 py-3 text-slate-600 whitespace-nowrap">
                                {{ $sum['weighting_scheme_label'] }}
                            </td>

                            <td class="px-3 py-3 text-right whitespace-nowrap">
                                @if ($sum['has_history'] && $sum['cumulative_score'] !== null)
                                    @php $cs = (float) $sum['cumulative_score']; @endphp
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-xs font-semibold ring-1 ring-inset tabular-nums {{ $cs >= 90 ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : ($cs >= 85 ? 'bg-blue-50 text-blue-700 ring-blue-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20') }}">
                                        {{ $sum['cumulative_score'] }}
                                    </span>
                                @else
                                    <span class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20">PENDING</span>
                                @endif
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                @if ($sum['has_history'])
                                    <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $sum['trend_direction']->badgeClasses() }}">
                                        {{ $sum['trend_direction']->shortLabel() }}
                                        @if ($sum['trend_delta'] !== null)
                                            <span class="font-mono">({{ bccomp($sum['trend_delta'], '0', 2) >= 0 ? '+'.$sum['trend_delta'] : $sum['trend_delta'] }})</span>
                                        @endif
                                    </span>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>

                            <td class="px-3 py-3 text-right whitespace-nowrap">
                                <button type="button" wire:click="openTimeline({{ $emp->id }})" class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                    <x-lucide-trending-up class="w-3.5 h-3.5" /> Detail
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada karyawan cocok.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($employeesPaginator && $employeesPaginator->hasPages())
            <div class="px-4 py-3 border-t border-slate-200">{{ $employeesPaginator->links() }}</div>
        @endif
    </div>

    <!-- DRAWER: Multi-Year Timeline & Historical Position KPI -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dSum = $detailRow['summary'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeTimeline">
            <div class="w-full max-w-2xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Timeline Performa Historis &amp; Mutasi KPI</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Masa Kerja: {{ $dEmp->tenureLabel() }}</p>
                    </div>
                    <button type="button" wire:click="closeTimeline" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dSum['has_history'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="font-medium text-slate-600">Skor Kumulatif Historis ({{ $dSum['weighting_scheme_label'] }})</p>
                            <div class="mt-1 flex items-center gap-2">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $dSum['trend_direction']->badgeClasses() }}">
                                    {{ $dSum['trend_direction']->label() }}
                                    @if ($dSum['trend_delta'] !== null)
                                        ({{ bccomp($dSum['trend_delta'], '0', 2) >= 0 ? '+'.$dSum['trend_delta'] : $dSum['trend_delta'] }})
                                    @endif
                                </span>
                                <span class="text-slate-500">{{ $dSum['years_count'] }} tahun tercatat</span>
                            </div>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dSum['cumulative_score'] ?? '—' }}</p>
                    </div>

                    @if ($dSum['has_history'])
                        <!-- Visual Score Progression Bars -->
                        <div class="rounded-lg border border-slate-200 p-4 space-y-3">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Grafik Progresi Skor Tahunan</h4>
                            @foreach ($dSum['timeline'] as $yr)
                                @php $pct = min(100, max(0, (float) $yr['average_score'])); @endphp
                                <div class="space-y-1">
                                    <div class="flex items-center justify-between">
                                        <span class="font-mono font-semibold text-slate-800">Tahun {{ $yr['year_index'] }} ({{ $yr['assessment_year'] }})</span>
                                        <span class="font-mono text-slate-700">
                                            Skor <strong>{{ $yr['average_score'] }}</strong> × {{ $yr['applied_weight_pct'] }}% = <strong class="text-slate-900">{{ $yr['weighted_contribution'] }}</strong>
                                        </span>
                                    </div>
                                    <div class="h-2.5 w-full rounded-full bg-slate-100 overflow-hidden">
                                        <div class="h-full rounded-full {{ $pct >= 90 ? 'bg-emerald-600' : ($pct >= 80 ? 'bg-blue-600' : 'bg-amber-500') }}" style="width: {{ $pct }}%"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>

                        <!-- Yearly Position & Historical KPI Details -->
                        <div class="space-y-3">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Rincian Jabatan &amp; Profil KPI Berlaku per Tahun</h4>
                            @foreach ($dSum['timeline'] as $yr)
                                <div class="rounded-lg border border-slate-200 p-4 space-y-2">
                                    <div class="flex items-center justify-between">
                                        <span class="font-semibold text-slate-900">Tahun {{ $yr['year_index'] }} — {{ $yr['assessment_year'] }}</span>
                                        <span class="font-mono font-semibold text-slate-900">Rata-rata: {{ $yr['average_score'] }}</span>
                                    </div>

                                    <div class="flex flex-wrap gap-1.5">
                                        @foreach ($yr['positions_held'] as $pos)
                                            <span class="inline-flex items-center gap-1 rounded-md bg-slate-50 border border-slate-200 px-2 py-1 text-[11px] text-slate-700">
                                                <strong>{{ $pos['position'] }}</strong>
                                                <span>({{ $pos['department'] }}{{ $pos['section'] ? ' / '.$pos['section'] : '' }})</span>
                                                @if (! empty($pos['kpi_profile']))
                                                    <span class="font-mono text-blue-700 font-semibold">[{{ $pos['kpi_profile'] }}]</span>
                                                @endif
                                            </span>
                                        @endforeach
                                    </div>

                                    @if (! empty($yr['source_breakdown']))
                                        <div class="grid grid-cols-3 sm:grid-cols-6 gap-1.5 pt-1 text-[11px] font-mono">
                                            @foreach (['hrd' => 'HRD', 'production' => 'PROD', 'qc' => 'QC', 'ie' => 'IE', 'hse' => 'HSE', 'five_s' => '5S'] as $sk => $sl)
                                                <div class="rounded bg-slate-50 px-2 py-1 text-center">
                                                    <span class="block text-[9px] text-slate-400">{{ $sl }}</span>
                                                    <span class="font-semibold text-slate-800">{{ $yr['source_breakdown'][$sk] ?? '—' }}</span>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-800">
                            Karyawan ini belum memiliki hasil penilaian berstatus <strong>COMPLETE</strong> pada periode mana pun, sehingga histori performa belum terbentuk.
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
