<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Mesin Skor Otomatis &amp; Snapshot SHA-256</h1>
            <p class="mt-1 text-sm text-slate-500">
                Agregasi otomatis seluruh 6 sumber data operasional (HRD, Produksi, QC, IE, HSE, 5S) berbasis bobot KPI — <strong>tanpa edit manual Final Score</strong>.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            @can('periods.manage')
                <button type="button" wire:click="openCreatePeriodModal" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap">
                    <x-lucide-calendar-plus class="w-3.5 h-3.5" /> Periode Baru
                </button>
            @endcan

            @if ($selectedPeriod && $selectedPeriod->status->allowsCalculation())
                @can('scoring.run')
                    <button type="button" wire:click="openCalculateModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                        <x-lucide-play class="w-3.5 h-3.5" /> Jalankan / Rekalkulasi
                    </button>
                @endcan

                @if ($completeCount + $pendingCount > 0)
                    @can('periods.lock')
                        <button type="button" wire:click="openLockModal('lock')" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-800 hover:bg-emerald-100 cursor-pointer whitespace-nowrap">
                            <x-lucide-lock class="w-3.5 h-3.5" /> Kunci Periode
                        </button>
                    @endcan
                @endif
            @elseif ($selectedPeriod && $selectedPeriod->status === \App\Modules\Scoring\Enums\PeriodStatus::LOCKED)
                @can('periods.unlock')
                    <button type="button" wire:click="openLockModal('unlock')" class="inline-flex items-center gap-1.5 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs font-medium text-amber-800 hover:bg-amber-100 cursor-pointer whitespace-nowrap">
                        <x-lucide-unlock class="w-3.5 h-3.5" /> Buka Kunci (Super Admin)
                    </button>
                @endcan
            @endif
        </div>
    </div>

    <!-- Period Selector Banner -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div class="flex flex-wrap items-center gap-3">
            <label class="text-xs font-semibold uppercase tracking-wider text-slate-500">Periode Penilaian:</label>
            <select wire:model.live="selectedPeriodId" class="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm font-medium text-slate-900">
                @forelse ($periods as $p)
                    <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }} ({{ $p->start_date->format('d M') }}–{{ $p->end_date->format('d M Y') }})</option>
                @empty
                    <option value="">Belum ada periode penilaian</option>
                @endforelse
            </select>
            @if ($selectedPeriod)
                <span class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $selectedPeriod->status->badgeClasses() }}">
                    {{ $selectedPeriod->status->label() }}
                </span>
            @endif
        </div>

        @if ($selectedPeriod)
            <div class="text-xs text-slate-500 font-mono">
                {{ $selectedPeriod->start_date->format('d M Y') }} s/d {{ $selectedPeriod->end_date->format('d M Y') }} · {{ $selectedPeriod->period_type->label() }}
            </div>
        @endif
    </div>

    <!-- 4 KPI Summary Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Final Score</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgFinalScore !== null ? $avgFinalScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Hanya dari karyawan berstatus COMPLETE</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Penilaian Lengkap (Complete)</p>
            <p class="mt-2 text-3xl font-semibold text-emerald-700 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs text-slate-500">100% sumber wajib lengkap &amp; terhitung</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Pending Assessment</p>
            <p class="mt-2 text-3xl font-semibold {{ $pendingCount > 0 ? 'text-amber-700' : 'text-slate-900' }} tabular-nums">{{ $pendingCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Data sumber wajib belum lengkap (bukan 0)</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Snapshot SHA-256 Tercatat</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $snapshotsCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Append-only immutable · Trigger DB aktif</p>
        </div>
    </div>

    <!-- Filters & Results Table -->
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

                <select wire:model.live="filterCompleteness" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Kelengkapan</option>
                    <option value="complete">COMPLETE (Tersedia Final Score)</option>
                    <option value="pending_assessment">PENDING ASSESSMENT</option>
                </select>
            </div>

            <span class="text-[11px] text-slate-500">Prinsip EPMS: Final Score tidak dapat diedit manual</span>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan &amp; Profil KPI</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">HRD</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">PROD</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">QC</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">IE</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">HSE</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">5S</th>
                        <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Final Score</th>
                        <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Snapshot</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @if ($results)
                        @forelse ($results as $res)
                            <tr class="hover:bg-slate-50/70">
                                <td class="px-3 py-2.5">
                                    <a href="{{ route('employees.show', $res->employee) }}" class="font-medium text-slate-900 hover:text-blue-700 block truncate max-w-[180px]">
                                        {{ $res->employee->full_name }}
                                    </a>
                                    <p class="text-[11px] text-slate-500 font-mono">
                                        {{ $res->employee->employee_code }} · {{ $res->profile?->code ?? $res->departmentAtPeriod->code }}
                                    </p>
                                </td>

                                @foreach (['hrd_score', 'production_score', 'qc_score', 'ie_score', 'hse_score', 'five_s_score'] as $col)
                                    <td class="px-2 py-2.5 text-right font-mono tabular-nums {{ $res->{$col} !== null ? 'text-slate-800' : 'text-slate-300' }}">
                                        {{ $res->{$col} !== null ? number_format((float) $res->{$col}, 1) : '—' }}
                                    </td>
                                @endforeach

                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    @if ($res->completeness_status === \App\Modules\Scoring\Enums\CompletenessStatus::COMPLETE && $res->final_score !== null)
                                        @php $fs = (float) $res->final_score; @endphp
                                        <span class="inline-flex items-center rounded-full px-2.5 py-0.5 font-mono text-xs font-semibold ring-1 ring-inset tabular-nums {{ $fs >= 90 ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : ($fs >= 80 ? 'bg-blue-50 text-blue-700 ring-blue-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20') }}">
                                            {{ number_format($fs, 2) }}
                                        </span>
                                    @else
                                        <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-700 ring-1 ring-inset ring-amber-600/20" title="{{ count($res->missing_sources ?? []) }} sumber wajib belum tersedia">
                                            PENDING ({{ count($res->missing_sources ?? []) }})
                                        </span>
                                    @endif
                                </td>

                                <td class="px-3 py-2.5 text-right whitespace-nowrap">
                                    <button type="button" wire:click="openSnapshot({{ $res->id }})" class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                        <x-lucide-shield-check class="w-3.5 h-3.5 text-emerald-600" />
                                        <span>v{{ $res->latestSnapshot?->version_number ?? 1 }}</span>
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9" class="px-4 py-10 text-center text-sm text-slate-500">
                                    Belum ada hasil kalkulasi untuk periode ini. Klik <strong>Jalankan / Rekalkulasi</strong> untuk memproses otomatis.
                                </td>
                            </tr>
                        @endforelse
                    @else
                        <tr>
                            <td colspan="9" class="px-4 py-10 text-center text-sm text-slate-500">Buat periode penilaian terlebih dahulu.</td>
                        </tr>
                    @endif
                </tbody>
            </table>
        </div>

        @if ($results && $results->hasPages())
            <div class="px-4 py-3 border-t border-slate-200">{{ $results->links() }}</div>
        @endif
    </div>

    <!-- DRAWER: Immutable SHA-256 Snapshot & Formula Inspector -->
    @if ($detailResult && $activeSnapshot)
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeSnapshot">
            <div class="w-full max-w-2xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Inspektor Snapshot Penilaian (Immutable)</h3>
                        <p class="text-xs text-slate-500">
                            {{ $detailResult->employee->full_name }} ({{ $detailResult->employee->employee_code }}) · {{ $detailResult->period->code }} · {{ $detailResult->positionAtPeriod->name }}
                        </p>
                    </div>
                    <button type="button" wire:click="closeSnapshot" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <!-- Score & Integrity Header -->
                    <div class="rounded-xl border {{ $activeSnapshot->completeness_status === \App\Modules\Scoring\Enums\CompletenessStatus::COMPLETE ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between gap-4">
                        <div>
                            <div class="flex items-center gap-2">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ring-inset {{ $activeSnapshot->completeness_status->badgeClasses() }}">
                                    {{ $activeSnapshot->completeness_status->label() }}
                                </span>
                                <span class="font-mono text-slate-600">Snapshot v{{ $activeSnapshot->version_number }}</span>
                            </div>
                            <p class="mt-1.5 text-slate-700">
                                Profil KPI: <strong class="font-mono">{{ $detailResult->profile?->code ?? 'Default' }}</strong> · Run: <span class="font-mono">{{ $activeSnapshot->calculation_run_id }}</span>
                            </p>
                            <p class="mt-0.5 text-[11px] {{ $activeSnapshotValid ? 'text-emerald-700 font-medium' : 'text-red-700 font-semibold' }}">
                                {{ $activeSnapshotValid ? '✓ Integritas SHA-256 Terverifikasi (Bebas Manipulasi)' : '✕ Peringatan: Hash Snapshot Tidak Cocok!' }}
                            </p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">
                            {{ $activeSnapshot->final_score_snapshot !== null ? number_format((float) $activeSnapshot->final_score_snapshot, 2) : '—' }}
                        </p>
                    </div>

                    <!-- SHA-256 Hash Box -->
                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3">
                        <p class="text-[10px] font-semibold uppercase tracking-wider text-slate-500">SHA-256 Snapshot Hash (Immutable DB Trigger)</p>
                        <p class="mt-1 font-mono text-[11px] text-slate-800 break-all">{{ $activeSnapshot->snapshot_hash }}</p>
                    </div>

                    <!-- Missing Sources Alert if Pending -->
                    @if (! empty($detailResult->missing_sources))
                        <div class="rounded-lg border border-amber-200 bg-amber-50 p-4 space-y-2">
                            <p class="font-semibold text-amber-900">Final Score Diblokir (PENDING ASSESSMENT) — Sumber Wajib Belum Lengkap:</p>
                            @foreach ($detailResult->missing_sources as $ms)
                                <div class="text-amber-800">
                                    <strong>{{ $ms['label'] }} ({{ $ms['weight_pct'] }}%):</strong>
                                    {{ implode('; ', $ms['reasons'] ?? ['Belum tersedia']) }}
                                </div>
                            @endforeach
                        </div>
                    @endif

                    <!-- 6-Source Weighted Aggregation -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Agregasi Tertimbang 6 Sumber (bcmath)</h4>
                            @if ($detailResult->period->status->allowsCalculation())
                                @can('scoring.run')
                                    <button type="button" wire:click="recalculateSingleEmployee({{ $detailResult->id }})" class="inline-flex items-center gap-1 rounded-md border border-blue-200 bg-blue-50 px-2.5 py-1 text-[11px] font-medium text-blue-700 hover:bg-blue-100 cursor-pointer">
                                        <x-lucide-refresh-cw class="w-3 h-3" /> Rekalkulasi Karyawan Ini
                                    </button>
                                @endcan
                            @endif
                        </div>

                        <div class="overflow-hidden rounded-lg border border-slate-200">
                            <table class="min-w-full divide-y divide-slate-200 text-xs">
                                <thead class="bg-slate-50">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-semibold text-slate-600">Sumber Data</th>
                                        <th class="px-2 py-2 text-right font-semibold text-slate-600">Bobot</th>
                                        <th class="px-2 py-2 text-right font-semibold text-slate-600">Nilai Sumber</th>
                                        <th class="px-3 py-2 text-right font-semibold text-slate-600">Kontribusi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($activeSnapshot->weights_snapshot_json as $srcKey => $w)
                                        <tr>
                                            <td class="px-3 py-2 font-medium text-slate-800">
                                                {{ $w['label'] ?? strtoupper($srcKey) }}
                                                <span class="text-[10px] text-slate-400 font-mono">v{{ $w['version'] ?? 1 }}</span>
                                            </td>
                                            <td class="px-2 py-2 text-right font-mono tabular-nums text-slate-600">{{ $w['weight_pct'] }}%</td>
                                            <td class="px-2 py-2 text-right font-mono tabular-nums {{ $w['source_score'] !== null ? 'text-slate-900 font-medium' : 'text-amber-700' }}">
                                                {{ $w['source_score'] !== null ? number_format((float) $w['source_score'], 2) : 'PENDING' }}
                                            </td>
                                            <td class="px-3 py-2 text-right font-mono font-semibold tabular-nums text-slate-900">
                                                {{ $w['weighted_contribution'] !== null ? number_format((float) $w['weighted_contribution'], 2) : '—' }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Formula Versions Captured -->
                    @if (! empty($activeSnapshot->formula_versions_json))
                        <div class="space-y-2">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Versi Formula Terkunci pada Snapshot ({{ count($activeSnapshot->formula_versions_json) }} Indikator)</h4>
                            <div class="max-h-48 overflow-y-auto rounded-lg border border-slate-200 divide-y divide-slate-100">
                                @foreach ($activeSnapshot->formula_versions_json as $indCode => $fv)
                                    <div class="px-3 py-2 flex items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <p class="font-medium text-slate-800 truncate"><span class="font-mono text-slate-500 mr-1">{{ $indCode }}</span>{{ $fv['indicator_name'] }}</p>
                                            <p class="font-mono text-[10px] text-slate-500 truncate">{{ $fv['formula_expression'] }}</p>
                                        </div>
                                        <span class="shrink-0 font-mono text-[10px] rounded bg-slate-100 px-1.5 py-0.5 text-slate-700">v{{ $fv['version'] }}</span>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <!-- Snapshot Version History -->
                    @if ($detailSnapshots->count() > 1)
                        <div class="space-y-2">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Riwayat Versi Snapshot ({{ $detailSnapshots->count() }})</h4>
                            <div class="flex flex-wrap gap-1.5">
                                @foreach ($detailSnapshots as $snap)
                                    <button
                                        type="button"
                                        wire:click="selectSnapshotVersion({{ $snap->id }})"
                                        class="rounded-md px-2.5 py-1 font-mono text-[11px] border cursor-pointer {{ $snap->id === $activeSnapshot->id ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50' }}"
                                    >
                                        v{{ $snap->version_number }} ({{ $snap->final_score_snapshot !== null ? number_format((float) $snap->final_score_snapshot, 2) : 'PENDING' }})
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Create Assessment Period -->
    @if ($showCreatePeriodModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showCreatePeriodModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Buat Periode Penilaian Baru</h3>
                    <button type="button" wire:click="$set('showCreatePeriodModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="savePeriod" class="p-6 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Periode *</label>
                            <input type="text" wire:model="per_code" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('per_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tipe Periode *</label>
                            <select wire:model="per_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($periodTypes as $pt)
                                    <option value="{{ $pt->value }}">{{ $pt->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Nama Periode *</label>
                        <input type="text" wire:model="per_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Mulai *</label>
                            <input type="date" wire:model="per_start_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Selesai *</label>
                            <input type="date" wire:model="per_end_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('per_end_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showCreatePeriodModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Periode</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Run / Recalculate Scoring -->
    @if ($showCalculateModal && $selectedPeriod)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showCalculateModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Jalankan Kalkulasi Otomatis — {{ $selectedPeriod->code }}</h3>
                    <button type="button" wire:click="$set('showCalculateModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="runPeriodCalculation" class="p-6 space-y-4">
                    <div class="rounded-lg bg-blue-50 border border-blue-200 p-3 text-xs text-blue-800">
                        Sistem akan menghitung ulang seluruh karyawan aktif berdasarkan transaksi aktual HRD, Produksi, QC, IE, HSE, &amp; 5S, lalu menambahkan <strong>Snapshot SHA-256 versi baru</strong> tanpa menghapus histori lama.
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Kalkulasi / Rekalkulasi (Wajib Audit) *</label>
                        <textarea wire:model="calc_reason" rows="3" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('calc_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showCalculateModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Jalankan Mesin Skor</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Lock / Special Unlock Period -->
    @if ($showLockModal && $selectedPeriod)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showLockModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">
                        {{ $lock_mode === 'unlock' ? 'Buka Kunci Periode Khusus (Super Admin)' : 'Kunci Periode Penilaian — '.$selectedPeriod->code }}
                    </h3>
                    <button type="button" wire:click="$set('showLockModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="submitPeriodLockAction" class="p-6 space-y-4">
                    <div class="rounded-lg {{ $lock_mode === 'unlock' ? 'bg-amber-50 border-amber-200 text-amber-900' : 'bg-emerald-50 border-emerald-200 text-emerald-900' }} border p-3 text-xs">
                        @if ($lock_mode === 'unlock')
                            Pembukaan kunci periode terkunci hanya diperbolehkan dengan otorisasi khusus Super Admin untuk tindak lanjut koreksi resmi dan tercatat permanen di Jejak Audit.
                        @else
                            Mengunci periode akan membekukan seluruh hasil skor &amp; transaksi sumber operasional pada rentang tanggal periode agar bebas dari manipulasi pascapenilaian.
                        @endif
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Resmi (Wajib Audit) *</label>
                        <textarea wire:model="lock_reason" rows="3" placeholder="Tuliskan dasar keputusan / nomor memo persetujuan..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('lock_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showLockModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg {{ $lock_mode === 'unlock' ? 'bg-amber-600 hover:bg-amber-700' : 'bg-slate-900 hover:bg-slate-800' }} px-4 py-2 text-sm font-medium text-white cursor-pointer">
                            {{ $lock_mode === 'unlock' ? 'Buka Kunci Periode' : 'Kunci Periode Sekarang' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
