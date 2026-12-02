<div class="space-y-6" x-data="{ showGuide: false }">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div class="min-w-0">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Konfigurasi KPI &amp; Aturan Penilaian</h1>
            <p class="mt-1 text-sm text-slate-500">
                Atur pembagian bobot nilai akhir (total 100%) dan aspek penilaian otomatis untuk setiap departemen PT YoungHyun Star.
            </p>
        </div>

        <div class="flex flex-wrap sm:flex-nowrap items-center gap-2 shrink-0 self-start lg:self-center">
            <button
                type="button"
                @click="showGuide = !showGuide"
                class="inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50/70 px-3.5 py-2 text-xs font-medium text-blue-800 hover:bg-blue-100 transition cursor-pointer whitespace-nowrap"
            >
                <x-lucide-help-circle class="w-4 h-4 shrink-0" />
                <span x-text="showGuide ? 'Tutup Panduan' : 'Cara Kerja KPI'"></span>
            </button>

            @can('kpi.manage')
                <button
                    type="button"
                    wire:click="openProfileModal()"
                    class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 transition cursor-pointer whitespace-nowrap"
                >
                    <x-lucide-plus class="w-4 h-4 shrink-0" />
                    <span>Buat Profil KPI Baru</span>
                </button>
            @endcan
        </div>
    </div>

    <!-- Collapsible Plain-Language 3-Step Guide -->
    <div x-show="showGuide" x-cloak x-transition class="rounded-xl border border-blue-200 bg-blue-50/50 p-4">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 text-xs text-slate-700">
            <div class="flex items-start gap-2.5">
                <span class="h-6 w-6 rounded-full bg-blue-600 text-white font-semibold flex items-center justify-center shrink-0">1</span>
                <div>
                    <p class="font-semibold text-slate-900">Pilih Departemen di Kiri</p>
                    <p class="mt-0.5 text-slate-600">Tiap departemen punya komposisi bobot berbeda. Departemen non-produksi (mis. <em>Security, Office, Driver</em>) tidak memakai penilaian mesin/IE (0%).</p>
                </div>
            </div>
            <div class="flex items-start gap-2.5">
                <span class="h-6 w-6 rounded-full bg-blue-600 text-white font-semibold flex items-center justify-center shrink-0">2</span>
                <div>
                    <p class="font-semibold text-slate-900">Nilai Akhir = Gabungan 6 Sumber (100%)</p>
                    <p class="mt-0.5 text-slate-600">Skor tiap sumber (0–100) dikalikan bobotnya lalu dijumlahkan. Jika sumber <strong>Wajib Diisi</strong> belum ada datanya, status tetap <strong>PENDING</strong> (tidak dinilai 0).</p>
                </div>
            </div>
            <div class="flex items-start gap-2.5">
                <span class="h-6 w-6 rounded-full bg-blue-600 text-white font-semibold flex items-center justify-center shrink-0">3</span>
                <div>
                    <p class="font-semibold text-slate-900">Perubahan Aman untuk Histori</p>
                    <p class="mt-0.5 text-slate-600">Setiap kali bobot atau rumus diubah, sistem menyimpan versi baru mulai tanggal efektifnya — nilai periode bulan lalu tidak pernah ikut berubah.</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Split Workspace -->
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
        <!-- Left Department Profile List -->
        <div class="lg:col-span-4 xl:col-span-3 bg-white rounded-xl border border-slate-200/90 overflow-hidden">
            <div class="p-3.5 border-b border-slate-100 space-y-2.5">
                <div class="flex items-center justify-between">
                    <span class="text-xs font-semibold text-slate-800">Pilih Departemen</span>
                    <span class="text-[11px] text-slate-500">{{ $profiles->count() }} profil</span>
                </div>
                <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 focus-within:border-slate-900">
                    <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                    <input
                        type="text"
                        wire:model.live.debounce.250ms="profileSearch"
                        placeholder="Cari departemen..."
                        class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none"
                    >
                </div>
            </div>

            <div class="divide-y divide-slate-100 max-h-[640px] overflow-y-auto">
                @forelse ($profiles as $prof)
                    @php
                        $isSelected = $selectedProfile && $selectedProfile->id === $prof->id;
                        $covCount = (int) ($prof->getAttribute('covered_employees_count') ?? 0);
                        $dispName = (string) ($prof->getAttribute('display_name') ?? $prof->name);
                    @endphp
                    <button
                        type="button"
                        wire:click="selectProfile({{ $prof->id }})"
                        class="w-full text-left px-3.5 py-3 transition cursor-pointer {{ $isSelected ? 'bg-slate-900 text-white' : 'hover:bg-slate-50 text-slate-800' }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-xs font-semibold truncate {{ $isSelected ? 'text-white' : 'text-slate-900' }}">
                                {{ $dispName }}
                            </p>
                            @if ($covCount > 0)
                                <span class="text-[10px] font-semibold px-2 py-0.5 rounded-full shrink-0 tabular-nums {{ $isSelected ? 'bg-emerald-500/20 text-emerald-200 ring-1 ring-emerald-400/30' : 'bg-emerald-50 text-emerald-700' }}">
                                    {{ number_format($covCount) }} org
                                </span>
                            @else
                                <span class="text-[10px] px-1.5 py-0.5 rounded-full shrink-0 {{ $isSelected ? 'bg-slate-800 text-slate-300' : 'bg-slate-100 text-slate-500' }}">
                                    Template
                                </span>
                            @endif
                        </div>
                        <div class="mt-1 flex items-center justify-between gap-2 text-[11px] {{ $isSelected ? 'text-slate-300' : 'text-slate-500' }}">
                            <span class="font-mono text-[10px] truncate">{{ $prof->code }}</span>
                            <span class="shrink-0">{{ $prof->indicators_count }} aspek</span>
                        </div>
                    </button>
                @empty
                    <div class="p-6 text-center text-xs text-slate-500">Departemen tidak ditemukan.</div>
                @endforelse
            </div>

            @if ($extraProfilesCount > 0 && $profileSearch === '')
                <div class="p-2.5 border-t border-slate-100 bg-slate-50/70">
                    <button
                        type="button"
                        wire:click="$toggle('showExtraTemplates')"
                        class="w-full text-center text-[11px] font-medium text-slate-600 hover:text-slate-900 py-1 cursor-pointer"
                    >
                        {{ $showExtraTemplates ? 'Sembunyikan template tambahan (0 org)' : "Lihat {$extraProfilesCount} template tambahan lainnya" }}
                    </button>
                </div>
            @endif
        </div>

        <!-- Right Selected Profile Detail -->
        <div class="lg:col-span-8 xl:col-span-9 space-y-5 min-w-0">
            @if ($selectedProfile)
                @php
                    $selName = (string) ($selectedProfile->getAttribute('display_name') ?? $selectedProfile->name);
                    $selCovered = (int) ($selectedProfile->getAttribute('covered_employees_count') ?? 0);
                    $weightsBySource = [];
                    foreach ($sources as $s) {
                        $wObj = $selectedProfile->activeWeights->firstWhere('source_module', $s);
                        $wPct = $wObj ? (float) $wObj->weight_pct : 0.0;
                        $weightsBySource[$s->value] = [
                            'pct' => $wPct,
                            'pct_str' => \App\Livewire\Kpi\KpiManager::formatPct($wPct),
                            'required' => $wObj ? (bool) $wObj->is_required : false,
                        ];
                    }
                @endphp

                <!-- Profile Overview Card -->
                <div class="bg-white rounded-xl border border-slate-200/90 p-5">
                    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <h2 class="text-lg font-semibold text-slate-900">{{ $selName }}</h2>
                                <span class="font-mono text-[11px] font-medium px-2 py-0.5 rounded bg-slate-100 text-slate-600">{{ $selectedProfile->code }}</span>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium {{ $selectedProfile->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">
                                    {{ $selectedProfile->is_active ? 'Aktif' : 'Nonaktif' }}
                                </span>
                            </div>
                            <p class="mt-1.5 text-xs text-slate-600 leading-relaxed">{{ $selectedProfile->description }}</p>

                            <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs text-slate-500">
                                @if ($selCovered > 0)
                                    @if ($selectedProfile->department_id && $selectedProfile->code !== 'KPI-SEWING')
                                        <a href="{{ route('employees.index', ['department' => $selectedProfile->department_id, 'status' => 'active']) }}" class="inline-flex items-center gap-1 font-medium text-blue-700 hover:underline">
                                            <x-lucide-users class="w-3.5 h-3.5" />
                                            <span>Berlaku untuk {{ number_format($selCovered) }} karyawan aktif →</span>
                                        </a>
                                    @else
                                        <span class="inline-flex items-center gap-1 font-medium text-slate-700">
                                            <x-lucide-users class="w-3.5 h-3.5 text-emerald-600" />
                                            <span>Berlaku untuk {{ number_format($selCovered) }} karyawan aktif</span>
                                        </span>
                                    @endif
                                @endif
                                <span>Mulai berlaku: <strong class="text-slate-800">{{ $selectedProfile->effective_date->format('d M Y') }}</strong></span>
                                <span>Revisi: <strong class="text-slate-800">Versi {{ $selectedProfile->version }}</strong></span>
                            </div>
                        </div>

                        @can('kpi.manage')
                            <button
                                type="button"
                                wire:click="openProfileModal({{ $selectedProfile->id }})"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer shrink-0 whitespace-nowrap"
                            >
                                <x-lucide-pencil class="w-3.5 h-3.5" /> Edit Profil
                            </button>
                        @endcan
                    </div>
                </div>

                <!-- Card 1: Visual 100% Weight Breakdown -->
                <div class="bg-white rounded-xl border border-slate-200/90 p-5 space-y-4">
                    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">1. Pembagian Bobot Nilai Akhir (Total 100%)</h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Menentukan seberapa besar pengaruh masing-masing departemen penilai terhadap skor akhir karyawan.
                            </p>
                        </div>
                        <div class="flex items-center gap-2 shrink-0">
                            <button
                                type="button"
                                wire:click="$set('showWeightHistoryDrawer', true)"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap"
                            >
                                <x-lucide-history class="w-3.5 h-3.5" /> Riwayat
                            </button>
                            @can('kpi.manage')
                                <button
                                    type="button"
                                    wire:click="openWeightModal"
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap"
                                >
                                    <x-lucide-sliders-horizontal class="w-3.5 h-3.5" /> Ubah Bobot
                                </button>
                            @endcan
                        </div>
                    </div>

                    <!-- Stacked Horizontal 100% Proportion Bar -->
                    <div>
                        <div class="h-3.5 w-full rounded-full bg-slate-100 overflow-hidden flex gap-0.5">
                            @foreach ($sources as $src)
                                @php
                                    $pctVal = $weightsBySource[$src->value]['pct'];
                                    $pctStr = $weightsBySource[$src->value]['pct_str'];
                                @endphp
                                @if ($pctVal > 0)
                                    <div
                                        class="h-full {{ $src->barColorClass() }} transition-all"
                                        style="width: {{ $pctVal }}%"
                                        title="{{ $src->shortLabel() }}: {{ $pctStr }}%"
                                    ></div>
                                @endif
                            @endforeach
                        </div>
                        <div class="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-600">
                            @foreach ($sources as $src)
                                @php
                                    $pctVal = $weightsBySource[$src->value]['pct'];
                                    $pctStr = $weightsBySource[$src->value]['pct_str'];
                                @endphp
                                @if ($pctVal > 0)
                                    <span class="inline-flex items-center gap-1.5">
                                        <span class="h-2.5 w-2.5 rounded-sm {{ $src->barColorClass() }}"></span>
                                        <span>{{ $src->shortLabel() }} <strong>{{ $pctStr }}%</strong></span>
                                    </span>
                                @endif
                            @endforeach
                        </div>
                    </div>

                    <!-- 6 Plain-Language Source Cards -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                        @foreach ($sources as $src)
                            @php
                                $info = $weightsBySource[$src->value];
                                $isUnused = $info['pct'] <= 0;
                                $srcIndCount = $indicatorCountsBySource[$src->value] ?? 0;
                            @endphp
                            <div class="rounded-xl border p-3.5 transition {{ $isUnused ? 'border-slate-200/70 bg-slate-50/40 opacity-70' : 'border-slate-200 bg-white hover:border-slate-300' }}">
                                <div class="flex items-start justify-between gap-2">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <span class="h-2.5 w-2.5 rounded-full shrink-0 {{ $isUnused ? 'bg-slate-300' : $src->barColorClass() }}"></span>
                                        <span class="text-xs font-semibold text-slate-900 truncate">{{ $src->shortLabel() }}</span>
                                    </div>
                                    <span class="text-[10px] font-medium px-2 py-0.5 rounded-full shrink-0 {{ $isUnused ? 'bg-slate-100 text-slate-500' : ($info['required'] ? 'bg-blue-50 text-blue-700' : 'bg-amber-50 text-amber-700') }}">
                                        {{ $isUnused ? 'Tidak Dinilai' : ($info['required'] ? 'Wajib' : 'Opsional (>0%)') }}
                                    </span>
                                </div>
                                <div class="mt-2 flex items-baseline justify-between gap-2">
                                    <p class="text-2xl font-bold tracking-tight tabular-nums {{ $isUnused ? 'text-slate-400' : 'text-slate-900' }}">
                                        {{ $info['pct_str'] }}%
                                    </p>
                                    @if (! $isUnused)
                                        <span class="text-[11px] text-slate-500 tabular-nums">
                                            {{ $srcIndCount > 0 ? "{$srcIndCount} indikator aktif" : 'Standar sistem' }}
                                        </span>
                                    @endif
                                </div>
                                <p class="mt-1 text-[11px] text-slate-500 leading-snug">
                                    {{ $src->plainDescription() }}
                                </p>
                            </div>
                        @endforeach
                    </div>

                    <div class="rounded-lg bg-slate-50 border border-slate-200/80 px-3.5 py-2.5 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                        <span>
                            <strong>Aturan Adil:</strong> Jika sumber bertanda <em>Wajib Diisi</em> belum lengkap datanya, nilai karyawan berstatus <strong>PENDING</strong> (tidak pernah dianggap 0).
                        </span>
                        <span class="font-semibold text-emerald-700 tabular-nums shrink-0">
                            Total Bobot: {{ $selectedProfile->activeWeightSum() }}%
                        </span>
                    </div>
                </div>

                <!-- Card 2: Plain-Language Active Indicators & Formulas (Grouped by Module) -->
                <div class="bg-white rounded-xl border border-slate-200/90 overflow-hidden">
                    <div class="px-5 py-4 border-b border-slate-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">2. Rincian Aspek yang Dinilai ({{ $allIndicatorsCount }} Indikator Aktif)</h3>
                            <p class="text-xs text-slate-500 mt-0.5">
                                Setiap indikator dihitung otomatis dari data operasional aktual — indikator lama yang telah diganti tersimpan aman di arsip.
                            </p>
                        </div>
                        <div class="flex flex-wrap items-center gap-2 shrink-0 self-start sm:self-center">
                            @if ($archivedIndicatorsCount > 0)
                                <button
                                    type="button"
                                    wire:click="$toggle('showArchivedIndicators')"
                                    class="inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-xs font-medium transition cursor-pointer whitespace-nowrap {{ $showArchivedIndicators ? 'border-slate-800 bg-slate-100 text-slate-900' : 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50' }}"
                                >
                                    <x-lucide-archive class="w-3.5 h-3.5" />
                                    <span>{{ $showArchivedIndicators ? 'Sembunyikan Arsip' : "Arsip Lama ({$archivedIndicatorsCount})" }}</span>
                                </button>
                            @endif
                            @can('kpi.manage')
                                <button
                                    type="button"
                                    wire:click="openIndicatorModal()"
                                    class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap"
                                >
                                    <x-lucide-plus class="w-3.5 h-3.5" /> Tambah Indikator
                                </button>
                            @endcan
                        </div>
                    </div>

                    @if (! empty($unbalancedModules))
                        <div class="px-5 py-2.5 bg-amber-50 border-b border-amber-200 flex items-start gap-2 text-xs text-amber-900">
                            <x-lucide-alert-triangle class="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                            <div>
                                <span class="font-semibold">Total bobot internal modul belum 100%:</span>
                                @foreach ($unbalancedModules as $modKey => $modWarn)
                                    <span class="inline-flex items-center gap-1 ml-1 px-1.5 py-0.5 rounded bg-amber-100 font-medium">
                                        {{ $modWarn['label'] }} ({{ \App\Livewire\Kpi\KpiManager::formatPct($modWarn['sum']) }}%)
                                    </span>
                                @endforeach
                                — sesuaikan bobot indikator aktif di modul tersebut agar tepat 100%.
                            </div>
                        </div>
                    @endif

                    <!-- Source Filter Pills with Active Counts -->
                    <div class="px-5 py-3 bg-slate-50/70 border-b border-slate-100 flex items-center gap-1.5 overflow-x-auto">
                        <button
                            type="button"
                            wire:click="$set('sourceFilter', '')"
                            class="rounded-full px-3 py-1 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $sourceFilter === '' ? 'bg-slate-900 text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-100' }}"
                        >
                            Semua ({{ $allIndicatorsCount }})
                        </button>
                        @foreach ($sources as $src)
                            @php
                                $srcCnt = $indicatorCountsBySource[$src->value] ?? 0;
                                $srcWeight = $weightsBySource[$src->value]['pct'];
                                $isModUnbalanced = isset($unbalancedModules[$src->value]);
                            @endphp
                            @if ($srcCnt > 0 || $srcWeight > 0)
                                <button
                                    type="button"
                                    wire:click="$set('sourceFilter', '{{ $src->value }}')"
                                    class="inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $sourceFilter === $src->value ? 'bg-slate-900 text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-100' }}"
                                >
                                    <span>{{ $src->shortLabel() }} ({{ $srcCnt }})</span>
                                    @if ($isModUnbalanced)
                                        <span class="h-1.5 w-1.5 rounded-full bg-amber-500" title="Total bobot internal modul belum 100%"></span>
                                    @endif
                                </button>
                            @endif
                        @endforeach
                    </div>

                    <!-- Grouped Active Indicators -->
                    <div>
                        @forelse ($groupedIndicators as $group)
                            @php
                                $groupSrc = $group['source'];
                                $groupSrcWeight = $weightsBySource[$groupSrc->value]['pct'] ?? 0.0;
                                $groupSrcWeightStr = $weightsBySource[$groupSrc->value]['pct_str'] ?? '0';
                                $groupSumStr = \App\Livewire\Kpi\KpiManager::formatPct($group['weight_sum']);
                            @endphp
                            <div class="border-b border-slate-200 last:border-b-0">
                                <!-- Module Group Header Strip -->
                                <div class="px-5 py-2.5 bg-slate-50/90 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <span class="h-2.5 w-2.5 rounded-full shrink-0 {{ $groupSrc->barColorClass() }}"></span>
                                        <span class="text-xs font-semibold text-slate-900">{{ $groupSrc->shortLabel() }}</span>
                                        <span class="text-[11px] text-slate-500">
                                            · Porsi Nilai Akhir:
                                            <strong class="text-slate-800">{{ $groupSrcWeight > 0 ? "{$groupSrcWeightStr}%" : '0% (Tidak Dinilai)' }}</strong>
                                        </span>
                                    </div>
                                    <div class="flex items-center gap-2 shrink-0 text-[11px]">
                                        <span class="text-slate-500">{{ $group['items']->count() }} indikator</span>
                                        <span class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 font-semibold tabular-nums {{ $group['is_balanced'] ? 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20' : 'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/25' }}">
                                            Total Modul: {{ $groupSumStr }}% {{ $group['is_balanced'] ? '✓' : '≠ 100%' }}
                                        </span>
                                    </div>
                                </div>

                                <div class="divide-y divide-slate-100">
                                    @foreach ($group['items'] as $ind)
                                        @php
                                            $srcW = $groupSrcWeight;
                                            $indW = (float) $ind->weight_pct;
                                            $indWStr = \App\Livewire\Kpi\KpiManager::formatPct($indW);
                                            $effectivePct = ($srcW * $indW) / 100.0;
                                            $effectivePctStr = \App\Livewire\Kpi\KpiManager::formatPct($effectivePct);
                                            $humanSource = \App\Livewire\Kpi\KpiManager::humanizeDataSource((string) $ind->data_source);
                                        @endphp
                                        <div class="px-5 py-4 hover:bg-slate-50/60 transition" x-data="{ showFormula: false }">
                                            <div class="flex flex-col md:flex-row md:items-start justify-between gap-4">
                                                <!-- Left: Human Name, Explanation & Plain Data Source -->
                                                <div class="min-w-0 flex-1 space-y-1">
                                                    <div class="flex items-center gap-2 flex-wrap">
                                                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ring-inset {{ $ind->source_module->badgeClasses() }}">
                                                            {{ $ind->source_module->shortLabel() }}
                                                        </span>
                                                        <span class="text-sm font-semibold text-slate-900">{{ $ind->name }}</span>
                                                        <span class="font-mono text-[10px] text-slate-400">{{ $ind->code }}</span>
                                                        @if ($ind->applicablePosition)
                                                            <span class="text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600">
                                                                Jabatan: {{ $ind->applicablePosition->name }}
                                                            </span>
                                                        @endif
                                                    </div>

                                                    @if ($ind->description)
                                                        <p class="text-xs text-slate-600 leading-relaxed">{{ $ind->description }}</p>
                                                    @endif

                                                    <div class="pt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-[11px] text-slate-500">
                                                        <span class="inline-flex items-center gap-1">
                                                            <x-lucide-database class="w-3 h-3 text-slate-400 shrink-0" />
                                                            <span>Data: <strong class="font-medium text-slate-700">{{ $humanSource }}</strong></span>
                                                        </span>
                                                        @if ($ind->currentFormula)
                                                            <span class="inline-flex items-center gap-1">
                                                                <x-lucide-calculator class="w-3 h-3 text-slate-400 shrink-0" />
                                                                <span>Metode: <strong class="font-medium text-slate-700">{{ $ind->currentFormula->formula_type->label() }}</strong></span>
                                                            </span>
                                                            <button
                                                                type="button"
                                                                @click="showFormula = !showFormula"
                                                                class="text-blue-700 hover:underline font-medium cursor-pointer"
                                                            >
                                                                <span x-text="showFormula ? 'Sembunyikan rumus' : 'Lihat rumus teknis'"></span>
                                                            </button>
                                                        @endif
                                                    </div>

                                                    @if ($ind->currentFormula)
                                                        <div x-show="showFormula" x-cloak class="mt-2 rounded-lg bg-slate-900 text-emerald-300 px-3 py-2 text-[11px] font-mono overflow-x-auto">
                                                            <span class="text-slate-400 select-none">v{{ $ind->currentFormula->version }} · </span>{{ $ind->currentFormula->formula_expression }}
                                                        </div>
                                                    @endif
                                                </div>

                                                <!-- Right: Weight, Effective Contribution & Actions -->
                                                <div class="flex items-center md:flex-col md:items-end justify-between gap-2 shrink-0">
                                                    <div class="text-left md:text-right">
                                                        <p class="text-sm font-bold font-mono text-slate-900 tabular-nums">
                                                            {{ $indWStr }}%
                                                            <span class="text-[11px] font-sans font-normal text-slate-500">di {{ $ind->source_module->shortLabel() }}</span>
                                                        </p>
                                                        @if ($srcW > 0)
                                                            <p class="text-[11px] text-emerald-700 font-medium tabular-nums">
                                                                ≈ {{ $effectivePctStr }}% dari Nilai Akhir
                                                            </p>
                                                        @else
                                                            <p class="text-[11px] text-slate-400">Tidak dihitung (sumber 0%)</p>
                                                        @endif
                                                    </div>

                                                    <div class="inline-flex items-center gap-1.5">
                                                        <button
                                                            type="button"
                                                            wire:click="openFormulaHistory({{ $ind->id }})"
                                                            class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-[11px] font-medium text-slate-600 hover:bg-slate-100 cursor-pointer"
                                                            title="Lihat Riwayat Versi Rumus"
                                                        >
                                                            <x-lucide-history class="w-3 h-3" />
                                                            <span>v{{ $ind->formulas_count }}</span>
                                                        </button>
                                                        @can('kpi.manage')
                                                            <button
                                                                type="button"
                                                                wire:click="openFormulaModal({{ $ind->id }})"
                                                                class="inline-flex items-center gap-1 rounded-md border border-blue-200 bg-blue-50/70 px-2.5 py-1 text-[11px] font-medium text-blue-700 hover:bg-blue-100 cursor-pointer"
                                                                title="Atur Cara Penilaian Indikator Ini"
                                                            >
                                                                <x-lucide-sliders-horizontal class="w-3 h-3" />
                                                                <span>Atur Aturan</span>
                                                            </button>
                                                            <button
                                                                type="button"
                                                                wire:click="openIndicatorModal({{ $ind->id }})"
                                                                class="inline-flex items-center rounded-md border border-slate-200 p-1 text-slate-600 hover:bg-slate-100 cursor-pointer"
                                                                title="Edit Nama, Bobot & Status Indikator"
                                                            >
                                                                <x-lucide-pencil class="w-3.5 h-3.5" />
                                                            </button>
                                                        @endcan
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        @empty
                            <div class="px-5 py-10 text-center text-sm text-slate-500">
                                @if ($sourceFilter !== '' && ($weightsBySource[$sourceFilter]['pct'] ?? 0) > 0)
                                    Belum ada indikator khusus pada modul ini — sistem menggunakan standar penilaian bawaan atau Anda dapat menambahkan indikator.
                                @else
                                    Belum ada indikator aktif untuk filter sumber ini.
                                @endif
                            </div>
                        @endforelse
                    </div>

                    <!-- Optional Non-Destructive Archived / Retired Indicators Section -->
                    @if ($showArchivedIndicators && $archivedIndicators->isNotEmpty())
                        <div class="border-t-2 border-slate-200 bg-slate-50/80">
                            <div class="px-5 py-3 border-b border-slate-200 flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <x-lucide-archive class="w-4 h-4 text-slate-500 shrink-0" />
                                    <div>
                                        <p class="text-xs font-semibold text-slate-700">Arsip Indikator Nonaktif ({{ $archivedIndicators->count() }})</p>
                                        <p class="text-[11px] text-slate-500">Tidak digunakan pada penilaian baru — disimpan non-destruktif untuk audit trail &amp; riwayat formula lama.</p>
                                    </div>
                                </div>
                            </div>
                            <div class="divide-y divide-slate-200/70">
                                @foreach ($archivedIndicators as $arch)
                                    @php
                                        $archWStr = \App\Livewire\Kpi\KpiManager::formatPct((float) $arch->weight_pct);
                                        $archSource = \App\Livewire\Kpi\KpiManager::humanizeDataSource((string) $arch->data_source);
                                    @endphp
                                    <div class="px-5 py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3 opacity-80">
                                        <div class="min-w-0 flex-1 space-y-0.5">
                                            <div class="flex items-center gap-2 flex-wrap">
                                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-semibold bg-slate-200 text-slate-600">
                                                    Arsip Nonaktif
                                                </span>
                                                <span class="text-xs font-semibold text-slate-700 line-through decoration-slate-400">{{ $arch->name }}</span>
                                                <span class="font-mono text-[10px] text-slate-400">{{ $arch->code }}</span>
                                                <span class="text-[10px] text-slate-500">({{ $arch->source_module->shortLabel() }} · eks {{ $archWStr }}%)</span>
                                            </div>
                                            <p class="text-[11px] text-slate-500">Data lama: {{ $archSource }}</p>
                                        </div>
                                        <div class="inline-flex items-center gap-1.5 shrink-0">
                                            <button
                                                type="button"
                                                wire:click="openFormulaHistory({{ $arch->id }})"
                                                class="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-white px-2 py-1 text-[11px] font-medium text-slate-600 hover:bg-slate-100 cursor-pointer"
                                                title="Lihat Riwayat Versi Rumus Lama"
                                            >
                                                <x-lucide-history class="w-3 h-3" />
                                                <span>Riwayat v{{ $arch->formulas_count }}</span>
                                            </button>
                                            @can('kpi.manage')
                                                <button
                                                    type="button"
                                                    wire:click="openIndicatorModal({{ $arch->id }})"
                                                    class="inline-flex items-center rounded-md border border-slate-200 bg-white p-1 text-slate-500 hover:bg-slate-100 cursor-pointer"
                                                    title="Edit / Aktifkan Kembali Indikator"
                                                >
                                                    <x-lucide-pencil class="w-3.5 h-3.5" />
                                                </button>
                                            @endcan
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <!-- MODAL: Create / Edit KPI Profile -->
    @if ($showProfileModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showProfileModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">{{ $editingProfileId ? 'Ubah Profil KPI Departemen' : 'Buat Profil KPI Baru' }}</h3>
                    <button type="button" wire:click="$set('showProfileModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveProfile" class="p-6 space-y-4">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Profil *</label>
                            <input type="text" wire:model="prof_code" placeholder="Contoh: KPI-SECURITY" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                            @error('prof_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Profil Departemen *</label>
                            <input type="text" wire:model="prof_name" placeholder="Contoh: Security" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('prof_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Departemen Terkait</label>
                            <select wire:model.live="prof_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Global / Beberapa Lini --</option>
                                @foreach ($departments as $d)
                                    <option value="{{ $d->id }}">{{ $d->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Khusus Jabatan (Opsional)</label>
                            <select wire:model="prof_position_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white" @disabled($prof_department_id === '')>
                                <option value="">-- Berlaku untuk Semua Jabatan --</option>
                                @foreach ($profPositions as $p)
                                    <option value="{{ $p->id }}">{{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kelompok Pekerjaan *</label>
                            <input type="text" wire:model="prof_job_family" placeholder="Contoh: sewing, security, office" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Mulai Berlaku Tanggal *</label>
                            <input type="date" wire:model="prof_effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Penjelasan Singkat Aturan Penilaian</label>
                        <textarea wire:model="prof_description" rows="2" placeholder="Jelaskan apa saja fokus penilaian departemen ini..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>
                    @if ($editingProfileId)
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Perubahan (Catatan Audit) *</label>
                            <input type="text" wire:model="prof_reason" placeholder="Contoh: Penyesuaian deskripsi departemen" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('prof_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showProfileModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Profil</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Configure Source Weights (With 1-Click Presets) -->
    @if ($showWeightModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showWeightModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Atur Bobot Nilai Akhir (Total 100%)</h3>
                        <p class="text-xs text-slate-500">Perubahan mulai berlaku sesuai tanggal efektif; nilai bulan lalu tetap aman.</p>
                    </div>
                    <button type="button" wire:click="$set('showWeightModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveWeights" class="p-6 space-y-4">
                    @error('weights')
                        <div class="rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-700">{{ $message }}</div>
                    @enderror

                    <!-- 1-Click Preset Templates -->
                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3 space-y-2">
                        <p class="text-[11px] font-semibold text-slate-600">Pilih Cepat Preset Standar Pabrik:</p>
                        <div class="flex flex-wrap gap-1.5">
                            <button type="button" wire:click="applyWeightPreset('production')" class="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                Produksi (20 / 25 / 20 / 15 / 10 / 10)
                            </button>
                            <button type="button" wire:click="applyWeightPreset('support')" class="rounded-md border border-slate-300 bg-white px-2.5 py-1 text-[11px] font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                Penunjang (25 / 35 / 15 / 5 / 10 / 10)
                            </button>
                            <button type="button" wire:click="applyWeightPreset('non_production')" class="rounded-md border border-blue-200 bg-blue-50 px-2.5 py-1 text-[11px] font-medium text-blue-800 hover:bg-blue-100 cursor-pointer">
                                Non-Produksi / Security / Office (30 / 40 / 10 / 0 / 10 / 10)
                            </button>
                        </div>
                    </div>

                    <div class="space-y-2">
                        @foreach ($sources as $src)
                            @php
                                $rowWeight = (float) ($weightInputs[$src->value]['weight_pct'] ?? 0);
                                $rowRequired = (bool) ($weightInputs[$src->value]['is_required'] ?? false);
                            @endphp
                            <div class="rounded-lg border border-slate-200 px-3.5 py-2.5 bg-white space-y-1.5">
                                <div class="flex items-center justify-between gap-3">
                                    <div class="min-w-0">
                                        <p class="text-xs font-semibold text-slate-900">{{ $src->shortLabel() }}</p>
                                        <p class="text-[11px] text-slate-500 truncate">{{ $src->plainDescription() }}</p>
                                    </div>
                                    <div class="flex items-center gap-3 shrink-0">
                                        <label class="inline-flex items-center gap-1.5 text-xs {{ $rowWeight <= 0 ? 'text-slate-400 cursor-not-allowed' : 'text-slate-600 cursor-pointer' }}">
                                            <input type="checkbox" wire:model.live="weightInputs.{{ $src->value }}.is_required" class="rounded border-slate-300" @disabled($rowWeight <= 0)>
                                            <span>Wajib</span>
                                        </label>
                                        <div class="flex items-center gap-1">
                                            <input
                                                type="number"
                                                step="0.01"
                                                min="0"
                                                max="100"
                                                wire:model.live="weightInputs.{{ $src->value }}.weight_pct"
                                                class="w-20 rounded-md border border-slate-300 px-2 py-1 text-right text-sm font-mono tabular-nums bg-white"
                                            >
                                            <span class="text-xs text-slate-500">%</span>
                                        </div>
                                    </div>
                                </div>
                                @if ($rowWeight > 0 && ! $rowRequired)
                                    <p class="text-[11px] text-amber-700 bg-amber-50 border border-amber-200/80 rounded px-2.5 py-1">
                                        Catatan: Sumber berbobot &gt;0% yang tidak dicentang Wajib tetap menahan skor ke PENDING jika datanya belum lengkap. Setel bobot 0% jika sumber ini tidak digunakan.
                                    </p>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <div class="flex items-center justify-between rounded-lg px-4 py-2.5 text-sm font-semibold {{ bccomp($liveWeightSum, '100.00', 2) === 0 ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-red-50 text-red-800 border border-red-200' }}">
                        <span>Total Bobot</span>
                        <span class="font-mono tabular-nums">{{ $liveWeightSum }}% {{ bccomp($liveWeightSum, '100.00', 2) === 0 ? '✓ Pas 100%' : '(Harus tepat 100%)' }}</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Mulai Berlaku Tanggal *</label>
                            <input type="date" wire:model="weight_effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('weight_effective_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Perubahan Bobot *</label>
                            <input type="text" wire:model="weight_change_notes" placeholder="Contoh: Penyesuaian target 2027..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('weight_change_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showWeightModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Bobot Baru</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Create / Edit Indicator -->
    @if ($showIndicatorModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showIndicatorModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">{{ $editingIndicatorId ? 'Ubah Indikator Penilaian' : 'Tambah Indikator Penilaian Baru' }}</h3>
                        <p class="text-xs text-slate-500">{{ $editingIndicatorId ? 'Untuk mengganti rumus hitungnya, gunakan tombol Ubah Rumus agar histori lama tetap tersimpan.' : 'Isi nama aspek penilaian, bobot di dalam modul, dan rumus awalnya.' }}</p>
                    </div>
                    <button type="button" wire:click="$set('showIndicatorModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveIndicator" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Sumber Penilaian *</label>
                            <select wire:model.live="ind_source_module" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white" @disabled((bool) $editingIndicatorId)>
                                @foreach ($sources as $src)
                                    <option value="{{ $src->value }}">{{ $src->shortLabel() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Singkat *</label>
                            <input type="text" wire:model="ind_code" placeholder="Contoh: SEC-PTR" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase" @disabled((bool) $editingIndicatorId)>
                            @error('ind_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Bobot di Modul (%) *</label>
                            <input type="number" step="0.01" wire:model.live="ind_weight_pct" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('ind_weight_pct') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    @if ($indicatorModulePreview)
                        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg px-3.5 py-2 text-xs {{ $indicatorModulePreview['is_exact_100'] ? 'bg-emerald-50 text-emerald-800 border border-emerald-200' : 'bg-amber-50 text-amber-900 border border-amber-200' }}">
                            <span>
                                Total bobot aktif di modul ini setelah disimpan
                                (indikator lain: {{ \App\Livewire\Kpi\KpiManager::formatPct($indicatorModulePreview['other_sum']) }}%):
                            </span>
                            <span class="font-mono font-semibold tabular-nums">
                                {{ \App\Livewire\Kpi\KpiManager::formatPct($indicatorModulePreview['projected_sum']) }}%
                                {{ $indicatorModulePreview['is_exact_100'] ? '✓ Pas 100%' : '(Idealnya tepat 100%)' }}
                            </span>
                        </div>
                    @endif

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Aspek Penilaian *</label>
                            <input type="text" wire:model="ind_name" placeholder="Contoh: Realisasi Patroli Pos" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('ind_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Sumber Data Acuan *</label>
                            <input type="text" wire:model="ind_data_source" placeholder="Contoh: Log Patroli & Buku Mutasi" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('ind_data_source') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Penjelasan Sederhana (Ditampilkan ke User)</label>
                        <textarea wire:model="ind_description" rows="2" placeholder="Jelaskan apa yang dinilai dari aspek ini..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nilai Minimum *</label>
                            <input type="number" step="0.01" wire:model="ind_min_score" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nilai Maksimum *</label>
                            <input type="number" step="0.01" wire:model="ind_max_score" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('ind_max_score') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Khusus Jabatan</label>
                            <select wire:model="ind_applicable_position_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">Semua Jabatan di Departemen</option>
                                @foreach ($profilePositions as $p)
                                    <option value="{{ $p->id }}">{{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    @if (! $editingIndicatorId)
                        <div class="pt-4 border-t border-slate-100 space-y-3">
                            <div>
                                <h4 class="text-xs font-semibold text-slate-800">Cara Perhitungan Nilai Awal</h4>
                                <p class="text-[11px] text-slate-500">Cukup pilih metode penilaian — rumus teknis akan dibuat otomatis oleh sistem.</p>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Metode Penilaian *</label>
                                    <select wire:model.live="ind_formula_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        @foreach ($formulaTypes as $ft)
                                            <option value="{{ $ft->value }}">{{ $ft->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Mulai Berlaku *</label>
                                    <input type="date" wire:model="ind_effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                </div>
                            </div>

                            <button
                                type="button"
                                wire:click="$toggle('showAdvancedIndicatorFormula')"
                                class="inline-flex items-center gap-1 text-[11px] font-medium text-slate-500 hover:text-slate-800 cursor-pointer"
                            >
                                <x-lucide-code-2 class="w-3.5 h-3.5" />
                                <span>{{ $showAdvancedIndicatorFormula ? 'Sembunyikan pengaturan teknis' : 'Pengaturan teknis rumus & JSON (Opsional — khusus Admin IT)' }}</span>
                            </button>

                            @if ($showAdvancedIndicatorFormula)
                                <div class="rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-3">
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Rumus Perhitungan Teknis *</label>
                                        <input type="text" wire:model="ind_formula_expression" placeholder="(realisasi / target) * 100" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono bg-white">
                                        @error('ind_formula_expression') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Parameter Tambahan (JSON)</label>
                                        <textarea wire:model="ind_parameters_json" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono bg-white"></textarea>
                                        @error('ind_parameters_json') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                    </div>
                                </div>
                            @endif
                        </div>
                    @else
                        <div class="rounded-lg border border-slate-200 bg-slate-50/70 px-3.5 py-2.5">
                            <label class="inline-flex items-start gap-2.5 text-xs text-slate-800 cursor-pointer">
                                <input type="checkbox" wire:model.live="ind_is_active" class="mt-0.5 rounded border-slate-300">
                                <span>
                                    <strong class="font-semibold">Indikator Aktif (masuk perhitungan skor)</strong>
                                    <span class="block text-[11px] text-slate-500 mt-0.5">Hilangkan centang untuk mengarsipkan indikator secara aman tanpa menghapus histori penilaian lama.</span>
                                </span>
                            </label>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Perubahan (Catatan Audit) *</label>
                            <input type="text" wire:model="ind_update_reason" placeholder="Contoh: Penyesuaian bobot internal modul agar tepat 100%" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('ind_update_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showIndicatorModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Indikator</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Visual No-Code Rule Builder (Publish New Formula Version) -->
    @if ($showFormulaModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showFormulaModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between gap-3">
                    <div class="min-w-0">
                        <h3 class="text-base font-semibold text-slate-900">Atur Cara Penilaian</h3>
                        <p class="text-xs text-slate-500 truncate">{{ $formulaIndicatorLabel }}</p>
                    </div>
                    <button type="button" wire:click="$set('showFormulaModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer shrink-0"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="publishNewFormula" class="p-6 space-y-4 max-h-[82vh] overflow-y-auto">
                    @if ($formulaIndicatorDescription)
                        <div class="rounded-lg bg-slate-50 border border-slate-200 px-3.5 py-2.5 text-xs text-slate-700">
                            <span class="font-semibold text-slate-900">Yang Dinilai:</span> {{ $formulaIndicatorDescription }}
                        </div>
                    @endif

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Metode Penilaian *</label>
                            <select wire:model.live="new_formula_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($formulaTypes as $ft)
                                    <option value="{{ $ft->value }}">{{ $ft->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Mulai Berlaku Tanggal *</label>
                            <input type="date" wire:model="new_formula_effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('new_formula_effective_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <!-- Contextual Visual Parameters (Zero JSON / Zero Code Required!) -->
                    <div class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-3">
                        <p class="text-xs font-semibold text-slate-800">Pengaturan Standar Nilai</p>

                        @if ($new_formula_type === 'defect_rate')
                            <div class="space-y-2.5">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Potongan Poin per 1% Cacat / Rework Aktual</label>
                                    <div class="flex items-center gap-1.5">
                                        <input type="number" min="1" max="50" wire:model.live="rule_penalty_multiplier" class="w-24 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                        <span class="text-xs text-slate-500">poin / 1% cacat aktual</span>
                                    </div>
                                </div>
                                <p class="text-[11px] text-slate-600 bg-white border border-slate-200 rounded-lg px-3 py-2">
                                    Prinsip Evidence-Based: dihitung dari total defect / rework aktual hasil inspeksi QC atau produksi tanpa atribusi dugaan penyebab.
                                </p>
                            </div>
                        @elseif ($new_formula_type === 'threshold')
                            @if ($formulaIndicatorCode === 'HRD-DSP')
                                <div class="grid grid-cols-3 gap-3">
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Potongan SP 1</label>
                                        <input type="number" min="0" max="100" wire:model.live="rule_sp1_penalty" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Potongan SP 2</label>
                                        <input type="number" min="0" max="100" wire:model.live="rule_sp2_penalty" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Potongan SP 3</label>
                                        <input type="number" min="0" max="100" wire:model.live="rule_sp3_penalty" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    </div>
                                </div>
                            @elseif ($formulaIndicatorCode === 'HSE-VIO')
                                <div class="grid grid-cols-3 gap-3">
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Pelanggaran Ringan</label>
                                        <input type="number" min="0" max="100" wire:model.live="rule_minor_penalty" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Pelanggaran Sedang</label>
                                        <input type="number" min="0" max="100" wire:model.live="rule_major_penalty" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    </div>
                                    <div>
                                        <label class="block text-xs font-medium text-slate-700 mb-1">Pelanggaran Kritis</label>
                                        <input type="number" min="0" max="100" wire:model.live="rule_critical_penalty" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    </div>
                                </div>
                            @elseif (str_contains($formulaIndicatorCode, 'MTTR') || str_contains($formulaIndicatorCode, 'RSP'))
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Target Batas Waktu Penanganan (SLA)</label>
                                    <div class="flex items-center gap-2">
                                        <input type="number" min="5" max="240" wire:model.live="rule_sla_minutes" class="w-28 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                        <span class="text-xs text-slate-500">menit (selesai ≤ batas ini = nilai 100)</span>
                                    </div>
                                </div>
                            @else
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Potongan Poin per Kasus / Insiden</label>
                                    <div class="flex items-center gap-2">
                                        <input type="number" min="1" max="100" wire:model.live="rule_penalty_per_case" class="w-28 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                        <span class="text-xs text-slate-500">poin dipotong per insiden terverifikasi</span>
                                    </div>
                                </div>
                            @endif
                        @elseif ($new_formula_type === 'productivity')
                            <div class="space-y-2.5">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Batas Nilai Maksimal</label>
                                    <div class="flex items-center gap-1.5">
                                        <input type="number" min="100" max="120" wire:model.live="rule_cap_max" class="w-28 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                        <span class="text-xs text-slate-500">poin</span>
                                    </div>
                                </div>
                                <p class="text-[11px] text-slate-600 bg-white border border-slate-200 rounded-lg px-3 py-2">
                                    @if (\App\Modules\Governance\Models\SystemSetting::isSmvEnabled())
                                        Prinsip Evidence-Based: dihitung langsung dari <strong>Earned SMV ÷ Jam Kerja Aktual</strong> tanpa pencatatan downtime manual.
                                    @else
                                        Prinsip Evidence-Based (Mode Per-Line Non-SMV): membandingkan <strong>Output per Orang-Jam Aktual Line</strong> terhadap standar target Line pada hari hadir operator.
                                    @endif
                                </p>
                            </div>
                        @elseif ($formulaIndicatorCode === 'PROD-CST')
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Ambang Pencapaian Target Harian Line (%)</label>
                                <div class="flex items-center gap-2">
                                    <input type="number" min="50" max="100" wire:model.live="rule_consistency_threshold" class="w-24 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    <span class="text-xs text-slate-500">% (hari dengan pencapaian ≥ ambang ini dihitung konsisten)</span>
                                </div>
                            </div>
                        @elseif ($new_formula_type === 'skill_based')
                            <div class="flex flex-wrap gap-2">
                                @foreach (['L0 = 0', 'L1 = 25', 'L2 = 50', 'L3 = 75', 'L4 = 100'] as $lvl)
                                    <span class="rounded-lg bg-white border border-slate-200 px-2.5 py-1 text-xs font-semibold text-slate-800">{{ $lvl }}</span>
                                @endforeach
                            </div>
                        @elseif ($formulaIndicatorCode === 'HRD-PNC')
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Toleransi Keterlambatan (Grace Period)</label>
                                <div class="flex items-center gap-2">
                                    <input type="number" min="0" max="30" wire:model.live="rule_grace_minutes" class="w-24 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    <span class="text-xs text-slate-500">menit setelah jam masuk (0 = ketat tepat waktu)</span>
                                </div>
                            </div>
                        @elseif ($formulaIndicatorCode === 'HRD-REG')
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Potongan Poin per Pelanggaran PP</label>
                                <div class="flex items-center gap-2">
                                    <input type="number" min="1" max="50" wire:model.live="rule_penalty_per_case" class="w-24 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                    <span class="text-xs text-slate-500">poin per pelanggaran terverifikasi</span>
                                </div>
                            </div>
                        @else
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Batas Nilai Maksimal</label>
                                    <div class="flex items-center gap-1.5">
                                        <input type="number" min="100" max="120" wire:model.live="rule_cap_max" class="w-24 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                        <span class="text-xs text-slate-500">poin</span>
                                    </div>
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Target Minimal Lulus (Opsional)</label>
                                    <div class="flex items-center gap-1.5">
                                        <input type="number" min="0" max="100" wire:model.live="rule_target_min" placeholder="Misal: 90" class="w-28 rounded-lg border border-slate-300 px-3 py-1.5 text-sm font-mono bg-white">
                                        <span class="text-xs text-slate-500">%</span>
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>

                    <!-- Live Plain-Indonesian Calculation Simulation -->
                    @if (! empty($formulaPreviewLines))
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50/70 p-3.5 space-y-1.5">
                            <p class="text-xs font-semibold text-emerald-900 flex items-center gap-1.5">
                                <x-lucide-sparkles class="w-3.5 h-3.5 text-emerald-700" />
                                <span>Contoh Hasil Penilaian Otomatis</span>
                            </p>
                            <ul class="space-y-1 text-xs text-emerald-800">
                                @foreach ($formulaPreviewLines as $line)
                                    <li>• {{ $line }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Perubahan Aturan (Wajib untuk Audit) *</label>
                        <textarea wire:model="new_formula_change_notes" rows="2" placeholder="Contoh: Penyesuaian standar penilaian mulai bulan depan..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('new_formula_change_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <!-- Collapsed Technical Override (Hidden from Normal Users!) -->
                    <div class="pt-1">
                        <button
                            type="button"
                            wire:click="$toggle('showAdvancedFormula')"
                            class="inline-flex items-center gap-1.5 text-[11px] font-medium text-slate-500 hover:text-slate-800 cursor-pointer"
                        >
                            <x-lucide-code-2 class="w-3.5 h-3.5" />
                            <span>{{ $showAdvancedFormula ? 'Sembunyikan mode teknis' : 'Mode Teknis: Edit Rumus & JSON Manual (Khusus Admin IT)' }}</span>
                        </button>

                        @if ($showAdvancedFormula)
                            <div class="mt-2.5 rounded-lg border border-slate-200 bg-slate-50 p-3 space-y-3">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Ekspresi Rumus Teknis *</label>
                                    <textarea wire:model="new_formula_expression" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono bg-white"></textarea>
                                    @error('new_formula_expression') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Parameter JSON</label>
                                    <textarea wire:model="new_parameters_json" rows="3" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs font-mono bg-white"></textarea>
                                    @error('new_parameters_json') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>
                            </div>
                        @endif
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex items-center justify-between gap-2">
                        <span class="text-[11px] text-slate-500">Aturan lama tetap tersimpan di riwayat.</span>
                        <div class="flex items-center gap-2">
                            <button type="button" wire:click="$set('showFormulaModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                            <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Aturan Baru</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- DRAWER: Formula Version History -->
    @if ($historyIndicator)
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeFormulaHistory">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Riwayat Perubahan Rumus</h3>
                        <p class="text-xs text-slate-500">{{ $historyIndicator->name }} ({{ $historyIndicator->code }})</p>
                    </div>
                    <button type="button" wire:click="closeFormulaHistory" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <div class="flex-1 overflow-y-auto p-6 space-y-4">
                    @foreach ($historyIndicator->formulas as $f)
                        <div class="rounded-xl border {{ $f->is_current ? 'border-blue-300 bg-blue-50/30' : 'border-slate-200 bg-slate-50/50' }} p-4 space-y-2.5">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <span class="font-mono text-xs font-bold px-2 py-0.5 rounded {{ $f->is_current ? 'bg-blue-600 text-white' : 'bg-slate-200 text-slate-700' }}">v{{ $f->version }}</span>
                                    <span class="text-xs font-semibold text-slate-800">{{ $f->formula_type->label() }}</span>
                                </div>
                                <span class="text-xs text-slate-500 tabular-nums">Efektif {{ $f->effective_date->format('d M Y') }}</span>
                            </div>
                            <code class="block text-xs font-mono bg-slate-900 text-emerald-300 rounded-lg p-3 overflow-x-auto">{{ $f->formula_expression }}</code>
                            @if (! empty($f->parameters_json))
                                <pre class="text-[11px] font-mono bg-white border border-slate-200 rounded-lg p-2.5 text-slate-700 overflow-x-auto">{{ json_encode($f->parameters_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                            <p class="text-xs text-slate-600"><strong>Catatan:</strong> {{ $f->change_notes }}</p>
                            <p class="text-[11px] text-slate-400">Diterbitkan oleh {{ $f->createdByUser?->name ?? 'Sistem' }} · {{ $f->created_at->format('d M Y H:i') }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <!-- DRAWER: Weight Version History -->
    @if ($showWeightHistoryDrawer && $selectedProfile)
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="$set('showWeightHistoryDrawer', false)">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Riwayat Perubahan Bobot</h3>
                        <p class="text-xs text-slate-500">{{ $selectedProfile->getAttribute('display_name') ?? $selectedProfile->name }}</p>
                    </div>
                    <button type="button" wire:click="$set('showWeightHistoryDrawer', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <div class="flex-1 overflow-y-auto p-6 space-y-4">
                    @foreach ($weightHistoryByVersion as $ver => $rows)
                        @php $first = $rows->first(); @endphp
                        <div class="rounded-xl border {{ $first->is_active ? 'border-blue-300 bg-blue-50/30' : 'border-slate-200 bg-slate-50/50' }} p-4 space-y-3">
                            <div class="flex items-center justify-between">
                                <div class="flex items-center gap-2">
                                    <span class="font-mono text-xs font-bold px-2 py-0.5 rounded {{ $first->is_active ? 'bg-blue-600 text-white' : 'bg-slate-200 text-slate-700' }}">v{{ $ver }}</span>
                                    <span class="text-xs font-medium text-slate-700">{{ $first->is_active ? 'Aktif Saat Ini' : 'Arsip Lama' }}</span>
                                </div>
                                <span class="text-xs text-slate-500 tabular-nums">Efektif {{ $first->effective_date->format('d M Y') }}</span>
                            </div>
                            <div class="grid grid-cols-3 gap-2">
                                @foreach ($rows as $r)
                                    <div class="rounded-md bg-white border border-slate-200 px-2.5 py-1.5 text-xs">
                                        <span class="text-slate-500 block text-[10px]">{{ $r->source_module->shortLabel() }}</span>
                                        <span class="font-mono font-semibold text-slate-900">{{ \App\Livewire\Kpi\KpiManager::formatPct((float) $r->weight_pct) }}%</span>
                                    </div>
                                @endforeach
                            </div>
                            <p class="text-xs text-slate-600"><strong>Catatan:</strong> {{ $first->change_notes ?? '-' }}</p>
                            <p class="text-[11px] text-slate-400">Oleh {{ $first->createdByUser?->name ?? 'Sistem' }} · {{ $first->created_at->format('d M Y H:i') }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif
</div>
