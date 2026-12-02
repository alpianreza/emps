<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Peringkat Karyawan Berbasis Peer-Group</h1>
            <p class="mt-1 text-sm text-slate-500">
                Pemeringkatan adil berdasarkan kelompok setara (Perusahaan, Departemen, Jabatan, Masa Kerja, &amp; Periode) — karyawan <strong>PENDING</strong> tidak pernah dinilai nol.
            </p>
        </div>

        <div class="flex items-center gap-1.5 bg-white border border-slate-200 rounded-lg p-1 shrink-0 self-start">
            <button
                type="button"
                wire:click="$set('basis', 'cumulative')"
                class="rounded-md px-3 py-1.5 text-xs font-medium cursor-pointer transition {{ $basis === 'cumulative' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}"
            >
                Skor Kumulatif (50/30/20%)
            </button>
            <button
                type="button"
                wire:click="$set('basis', 'period')"
                class="rounded-md px-3 py-1.5 text-xs font-medium cursor-pointer transition {{ $basis === 'period' ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}"
            >
                Final Score Periode
            </button>
        </div>
    </div>

    <!-- Peer-Group Filter Controls (5 Dimensions) -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-2.5">
        <select wire:model.live="selectedPeriodId" class="rounded-lg border border-slate-300 px-2.5 py-2 text-xs bg-white font-medium text-slate-900">
            @foreach ($periods as $p)
                <option value="{{ $p->id }}">{{ $p->code }}</option>
            @endforeach
        </select>

        <select wire:model.live="filterDepartmentId" class="rounded-lg border border-slate-300 px-2.5 py-2 text-xs bg-white">
            <option value="">Seluruh Perusahaan</option>
            @foreach ($departments as $d)
                <option value="{{ $d->id }}">{{ $d->name }}</option>
            @endforeach
        </select>

        <select wire:model.live="filterPositionId" class="rounded-lg border border-slate-300 px-2.5 py-2 text-xs bg-white">
            <option value="">Semua Jabatan</option>
            @foreach ($positions as $pos)
                <option value="{{ $pos->id }}">{{ $pos->name }}</option>
            @endforeach
        </select>

        <select wire:model.live="filterTenureBand" class="rounded-lg border border-slate-300 px-2.5 py-2 text-xs bg-white">
            <option value="">Semua Masa Kerja</option>
            <option value="lt_1y">&lt; 1 Tahun</option>
            <option value="1_2y">1 – 2 Tahun</option>
            <option value="2_3y">2 – 3 Tahun</option>
            <option value="gte_3y">≥ 3 Tahun</option>
        </select>

        <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5">
            <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
            <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama / NIK..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
        </div>
    </div>

    <!-- 4 KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Karyawan Terperingkat</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $ranking['peer_count'] }}</p>
            <p class="mt-1 text-xs text-slate-500">Dalam kelompok peer-group terpilih</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Peer Group</p>
            <p class="mt-2 text-3xl font-semibold text-blue-700 tabular-nums">{{ $ranking['peer_average'] ?? '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Baseline objektif pembandingan setara</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Skor Tertinggi Peer</p>
            <p class="mt-2 text-3xl font-semibold text-emerald-700 tabular-nums">{{ $ranking['top_score'] ?? '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Peringkat #1 kelompok saat ini</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Belum Masuk Peringkat</p>
            <p class="mt-2 text-3xl font-semibold {{ $ranking['pending_count'] > 0 ? 'text-amber-700' : 'text-slate-900' }} tabular-nums">{{ $ranking['pending_count'] }}</p>
            <p class="mt-1 text-xs text-slate-500">Status PENDING ASSESSMENT (bukan 0)</p>
        </div>
    </div>

    <!-- Ranked Leaderboard Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
            <span class="font-semibold text-slate-900">Papan Peringkat Peer-Group ({{ $ranking['peer_count'] }} Karyawan)</span>
            <span>Basis: <strong>{{ $basis === 'cumulative' ? 'Skor Kumulatif Historis (50/30/20%)' : 'Final Score Periode' }}</strong></span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-2.5 text-center font-semibold uppercase tracking-wider text-slate-500 w-16">Rank</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan &amp; Peer Group</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Masa Kerja</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Periode</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor Peringkat</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Gap vs Avg</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Persentil</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Kategori</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($ranking['ranked'] as $item)
                        @php $gap = $item['gap_to_average']; @endphp
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-3 py-3 text-center">
                                <span class="inline-flex h-7 w-7 items-center justify-center rounded-full font-mono text-xs font-bold {{ $item['rank'] === 1 ? 'bg-amber-100 text-amber-800 ring-1 ring-amber-400' : ($item['rank'] <= 3 ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700') }}">
                                    #{{ $item['rank'] }}
                                </span>
                            </td>
                            <td class="px-3 py-3">
                                <a href="{{ route('employees.show', $item['employee']) }}" class="font-medium text-slate-900 hover:text-blue-700 block">
                                    {{ $item['employee']->full_name }}
                                </a>
                                <p class="text-[11px] text-slate-500">
                                    <span class="font-mono">{{ $item['employee']->employee_code }}</span> · {{ $item['position_name'] }} · {{ $item['department_name'] }}
                                </p>
                            </td>
                            <td class="px-3 py-3 text-slate-600 whitespace-nowrap">{{ $item['tenure_label'] }}</td>
                            <td class="px-2 py-3 text-right font-mono tabular-nums text-slate-600">{{ $item['period_score'] }}</td>
                            <td class="px-2 py-3 text-right font-mono font-bold tabular-nums text-slate-900">{{ $item['ranking_score'] }}</td>
                            <td class="px-2 py-3 text-right font-mono tabular-nums {{ $gap !== null && bccomp($gap, '0', 2) >= 0 ? 'text-emerald-700' : 'text-red-700' }}">
                                {{ $gap !== null ? (bccomp($gap, '0', 2) >= 0 ? '+'.$gap : $gap) : '—' }}
                            </td>
                            <td class="px-2 py-3 text-right font-mono tabular-nums text-slate-700">Top {{ number_format(max(1, 100 - (float) $item['percentile'] + 1), 0) }}%</td>
                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $item['score_category']->badgeClasses() }}">
                                    {{ $item['score_category']->shortLabel() }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada karyawan dengan data lengkap pada filter peer-group ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- Unranked Pending Employees (Never Scored as Zero) -->
    @if ($ranking['pending_count'] > 0)
        <div class="bg-white rounded-xl border border-amber-200 overflow-hidden">
            <div class="px-4 py-3 bg-amber-50/60 border-b border-amber-200 flex items-center justify-between text-xs">
                <span class="font-semibold text-amber-900">Belum Masuk Peringkat — Data Belum Lengkap ({{ $ranking['pending_count'] }} Karyawan)</span>
                <span class="text-amber-800">Dipisahkan secara jujur; tidak pernah dihitung sebagai skor 0</span>
            </div>
            <div class="p-4 flex flex-wrap gap-2">
                @foreach ($ranking['unranked_pending'] as $pItem)
                    <a href="{{ route('employees.show', $pItem['employee']) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1.5 text-xs text-slate-700 hover:bg-slate-100">
                        <span class="font-medium text-slate-900">{{ $pItem['employee']->full_name }}</span>
                        <span class="font-mono text-[10px] text-slate-500">{{ $pItem['employee']->employee_code }}</span>
                        <span class="rounded bg-amber-100 text-amber-800 px-1.5 py-0.5 text-[10px] font-semibold">PENDING</span>
                    </a>
                @endforeach
            </div>
        </div>
    @endif
</div>
