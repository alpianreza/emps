<div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Dashboard Eksekutif &amp; Operasional SDM</h1>
            <p class="mt-1 text-sm text-slate-500">
                PT YoungHyun Star — Ringkasan kinerja aktual berbasis data, tren multi-tahun, dan kesiapan pengangkatan karyawan tetap (PKWTT).
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
            @if ($periods->isNotEmpty())
                <div class="flex items-center gap-2 bg-white border border-slate-200 rounded-lg px-3 py-1.5">
                    <span class="text-xs font-medium text-slate-500">Periode:</span>
                    <select wire:model.live="selectedPeriodId" class="text-xs font-semibold text-slate-900 bg-transparent border-0 focus:ring-0 pr-6 py-0.5 cursor-pointer">
                        @foreach ($periods as $p)
                            <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @can('reports.view')
                <a
                    href="{{ route('reports.index') }}"
                    class="inline-flex items-center gap-2 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 transition"
                >
                    <x-lucide-file-spreadsheet class="w-4 h-4 text-slate-500" />
                    <span>Pusat Laporan PDF/Excel</span>
                </a>
            @endcan

            @can('employees.view-any')
                <a
                    href="{{ route('employees.index') }}"
                    class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 transition"
                >
                    <x-lucide-users class="w-4 h-4" />
                    <span>Master Karyawan</span>
                </a>
            @endcan
        </div>
    </div>

    <!-- Executive KPI Summary Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wider text-slate-500">Total Karyawan Aktif</span>
                <div class="h-8 w-8 rounded-lg bg-slate-100 text-slate-700 flex items-center justify-center">
                    <x-lucide-users class="w-4 h-4" />
                </div>
            </div>
            <p class="mt-3 text-3xl font-semibold text-slate-900 tabular-nums">{{ number_format($totalEmployees) }}</p>
            <p class="mt-1 text-xs text-slate-500">
                {{ number_format($permanentEmployees) }} Tetap (PKWTT) · {{ number_format($contractEmployees) }} PKWT
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-Rata Skor Periode</span>
                <div class="h-8 w-8 rounded-lg bg-blue-50 text-blue-700 flex items-center justify-center">
                    <x-lucide-gauge class="w-4 h-4" />
                </div>
            </div>
            <div class="mt-3 flex items-baseline gap-2.5">
                <p class="text-3xl font-semibold text-slate-900 tabular-nums font-mono">{{ $companyAverageScore ?? '—' }}</p>
                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $companyScoreCategory->badgeClasses() }}">
                    {{ $companyScoreCategory->shortLabel() }}
                </span>
            </div>
            <p class="mt-1 text-xs text-slate-500">
                {{ $selectedPeriod?->code ?? 'Belum ada periode' }} · dari {{ number_format($scoringCompleteCount) }} penilaian lengkap
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wider text-slate-500">Layak Karyawan Tetap (PKWTT)</span>
                <div class="h-8 w-8 rounded-lg bg-emerald-50 text-emerald-700 flex items-center justify-center">
                    <x-lucide-award class="w-4 h-4" />
                </div>
            </div>
            <p class="mt-3 text-3xl font-semibold text-emerald-700 tabular-nums">{{ number_format($eligiblePermanentCount) }}</p>
            <p class="mt-1 text-xs text-slate-500">
                Lolos 6 gerbang kelayakan · {{ number_format($potentialPermanentCount) }} PKWT ≥ {{ $minTenureMonths }} bln
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between">
                <span class="text-xs font-medium uppercase tracking-wider text-slate-500">Data Pending &amp; Kontrak</span>
                <div class="h-8 w-8 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center">
                    <x-lucide-alert-triangle class="w-4 h-4" />
                </div>
            </div>
            <p class="mt-3 text-3xl font-semibold text-slate-900 tabular-nums">{{ number_format($scoringPendingCount) }}</p>
            <p class="mt-1 text-xs text-slate-600">
                <span class="font-medium text-amber-700">{{ number_format($expiringCount) }} kontrak</span> berakhir ≤ {{ $warningDays }} hari
            </p>
        </div>
    </div>

    <!-- Data Completeness Banner (Honest 7-Source Data-Driven Indicator) -->
    <div class="rounded-xl border border-slate-200 bg-white p-5">
        <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-3 pb-4 border-b border-slate-100">
            <div>
                <h2 class="text-sm font-semibold text-slate-900">Indikator Kelengkapan 6 Sumber Data Penilaian ({{ $selectedPeriod?->code ?? '—' }})</h2>
                <p class="text-xs text-slate-500 mt-0.5">
                    Data sumber yang belum tersedia berstatus <strong>PENDING ASSESSMENT</strong> (tidak pernah dinilai 0) hingga seluruh sumber wajib terisi lengkap.
                </p>
            </div>
            <div class="flex items-center gap-2 self-start md:self-auto">
                @if ($scoringPendingCount === 0 && $scoringCompleteCount > 0)
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-3 py-1 text-xs font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20">
                        <x-lucide-shield-check class="w-3.5 h-3.5" />
                        ALL COMPLETE ({{ $scoringCompleteCount }})
                    </span>
                @else
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-amber-50 px-3 py-1 text-xs font-medium text-amber-700 ring-1 ring-inset ring-amber-600/20">
                        <x-lucide-clock class="w-3.5 h-3.5" />
                        {{ $scoringCompleteCount }} COMPLETE · {{ $scoringPendingCount }} PENDING
                    </span>
                @endif
            </div>
        </div>
        <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
            <div class="rounded-lg border border-emerald-200 bg-emerald-50/50 px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">Master SDM</p>
                <p class="mt-1 text-xs font-semibold text-emerald-700 flex items-center gap-1">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> Lengkap
                </p>
            </div>
            <div class="rounded-lg border {{ $hrdEmployeesWithAttendance >= $totalEmployees && $totalEmployees > 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-blue-200 bg-blue-50/50' }} px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">Absensi HRD</p>
                <p class="mt-1 text-xs font-semibold {{ $hrdEmployeesWithAttendance >= $totalEmployees && $totalEmployees > 0 ? 'text-emerald-700' : 'text-blue-700' }} flex items-center gap-1 tabular-nums">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> {{ $hrdEmployeesWithAttendance }}/{{ $totalEmployees }}
                </p>
            </div>
            <div class="rounded-lg border {{ $prodEmployeesWithOutput >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-blue-200 bg-blue-50/50' }} px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">Produksi (SMV)</p>
                <p class="mt-1 text-xs font-semibold {{ $prodEmployeesWithOutput >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'text-emerald-700' : 'text-blue-700' }} flex items-center gap-1 tabular-nums">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> {{ $prodEmployeesWithOutput }}/{{ $prodEmployeesTotal }}
                </p>
            </div>
            <div class="rounded-lg border {{ $qcEmployeesInspected >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-blue-200 bg-blue-50/50' }} px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">Inspeksi QC</p>
                <p class="mt-1 text-xs font-semibold {{ $qcEmployeesInspected >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'text-emerald-700' : 'text-blue-700' }} flex items-center gap-1 tabular-nums">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> {{ $qcEmployeesInspected }}/{{ $prodEmployeesTotal }}
                </p>
            </div>
            <div class="rounded-lg border {{ $ieEmployeesComplete >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-blue-200 bg-blue-50/50' }} px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">IE &amp; Skill</p>
                <p class="mt-1 text-xs font-semibold {{ $ieEmployeesComplete >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'text-emerald-700' : 'text-blue-700' }} flex items-center gap-1 tabular-nums">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> {{ $ieEmployeesComplete }}/{{ $prodEmployeesTotal }}
                </p>
            </div>
            <div class="rounded-lg border {{ $hseEmployeesInspected >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-blue-200 bg-blue-50/50' }} px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">K3 / HSE</p>
                <p class="mt-1 text-xs font-semibold {{ $hseEmployeesInspected >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'text-emerald-700' : 'text-blue-700' }} flex items-center gap-1 tabular-nums">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> {{ $hseEmployeesInspected }}/{{ $prodEmployeesTotal }}
                </p>
            </div>
            <div class="rounded-lg border {{ $fiveSEmployeesAudited >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-blue-200 bg-blue-50/50' }} px-3 py-2.5">
                <p class="text-[11px] font-medium text-slate-500">Audit 5R</p>
                <p class="mt-1 text-xs font-semibold {{ $fiveSEmployeesAudited >= $prodEmployeesTotal && $prodEmployeesTotal > 0 ? 'text-emerald-700' : 'text-blue-700' }} flex items-center gap-1 tabular-nums">
                    <x-lucide-check-circle-2 class="w-3.5 h-3.5" /> {{ $fiveSEmployeesAudited }}/{{ $prodEmployeesTotal }}
                </p>
            </div>
        </div>
    </div>

    <!-- Executive Charts Row 1: Score Distribution + Multi-Year Trend -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Distribusi Kategori Skor Kinerja</h2>
                    <p class="text-xs text-slate-500">Sebaran 6 kategori skor EPMS &amp; status Pending Data ({{ $selectedPeriod?->code ?? '—' }})</p>
                </div>
                @can('scoring.view')
                    <a href="{{ route('scoring.index') }}" class="text-xs font-medium text-blue-700 hover:text-blue-800">Mesin Skor →</a>
                @endcan
            </div>
            <div
                class="h-64 relative"
                wire:key="chart-score-dist-{{ $selectedPeriod?->id ?? 0 }}"
                x-data
                x-init="(() => {
                    const cfg = {
                        type: 'bar',
                        data: {
                            labels: @js($scoreDistLabels),
                            datasets: [{
                                label: 'Jumlah Karyawan',
                                data: @js($scoreDistCounts),
                                backgroundColor: @js($scoreDistColors),
                                borderRadius: 6,
                                maxBarThickness: 32,
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: { legend: { display: false } },
                            scales: {
                                y: { beginAtZero: true, ticks: { precision: 0, color: '#64748b' }, grid: { color: '#f1f5f9' } },
                                x: { ticks: { color: '#475569', font: { size: 10 } }, grid: { display: false } }
                            }
                        }
                    };
                    const boot = () => window.mountEpmsChart ? window.mountEpmsChart($refs.canvas, cfg) : setTimeout(boot, 40);
                    $nextTick(boot);
                })()"
            >
                <canvas x-ref="canvas"></canvas>
            </div>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Tren Kinerja Perusahaan Multi-Tahun</h2>
                    <p class="text-xs text-slate-500">Rata-rata skor historis terverifikasi per tahun ({{ count($multiYearLabels) }} tahun terekam)</p>
                </div>
                @can('scoring.view')
                    <a href="{{ route('historical.index') }}" class="text-xs font-medium text-blue-700 hover:text-blue-800">Histori Multi-Tahun →</a>
                @endcan
            </div>
            @if (count($multiYearLabels) > 0)
                <div
                    class="h-64 relative"
                    wire:key="chart-multi-year-{{ implode('-', $multiYearLabels) }}"
                    x-data
                    x-init="(() => {
                        const cfg = {
                            type: 'line',
                            data: {
                                labels: @js($multiYearLabels),
                                datasets: [{
                                    label: 'Rata-Rata Skor Perusahaan',
                                    data: @js($multiYearAverages),
                                    borderColor: '#1d4ed8',
                                    backgroundColor: 'rgba(29, 78, 216, 0.08)',
                                    fill: true,
                                    tension: 0.3,
                                    borderWidth: 2.5,
                                    pointRadius: 5,
                                    pointBackgroundColor: '#1d4ed8',
                                    pointBorderColor: '#ffffff',
                                    pointBorderWidth: 2,
                                }]
                            },
                            options: {
                                responsive: true,
                                maintainAspectRatio: false,
                                plugins: { legend: { display: false } },
                                scales: {
                                    y: { min: 60, max: 100, ticks: { color: '#64748b' }, grid: { color: '#f1f5f9' } },
                                    x: { ticks: { color: '#475569', font: { size: 12, weight: '600' } }, grid: { display: false } }
                                }
                            }
                        };
                        const boot = () => window.mountEpmsChart ? window.mountEpmsChart($refs.canvas, cfg) : setTimeout(boot, 40);
                        $nextTick(boot);
                    })()"
                >
                    <canvas x-ref="canvas"></canvas>
                </div>
            @else
                <div class="h-64 flex items-center justify-center text-sm text-slate-500">
                    Belum ada arsip skor tahunan pada Histori Performa.
                </div>
            @endif
        </div>
    </div>

    <!-- Executive Charts Row 2: Department/Section Performance + Headcount & Employment Composition -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 p-5">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Perbandingan Skor Kinerja per Departemen</h2>
                    <p class="text-xs text-slate-500">Rata-rata skor otomatis (COMPLETE) berdasarkan departemen pada {{ $selectedPeriod?->code ?? '—' }}</p>
                </div>
                @can('ranking.view')
                    <a href="{{ route('ranking.index') }}" class="text-xs font-medium text-blue-700 hover:text-blue-800">Peringkat Sejawat →</a>
                @endcan
            </div>
            @if (count($unitPerfLabels) > 0)
                <div
                    class="h-64 relative"
                    wire:key="chart-unit-perf-{{ $selectedPeriod?->id ?? 0 }}"
                    x-data
                    x-init="(() => {
                        const cfg = {
                            type: 'bar',
                            data: {
                                labels: @js($unitPerfLabels),
                                datasets: [{
                                    label: 'Rata-Rata Skor',
                                    data: @js($unitPerfScores),
                                    backgroundColor: @js(array_map(fn ($v) => $v >= 90 ? '#059669' : ($v >= 85 ? '#2563eb' : ($v >= 80 ? '#0284c7' : '#d97706')), $unitPerfScores)),
                                    borderRadius: 6,
                                    maxBarThickness: 38,
                                }]
                            },
                            options: {
                                responsive: true,
                                maintainAspectRatio: false,
                                plugins: { legend: { display: false } },
                                scales: {
                                    y: { min: 0, max: 100, ticks: { color: '#64748b' }, grid: { color: '#f1f5f9' } },
                                    x: { ticks: { color: '#475569', font: { size: 11 } }, grid: { display: false } }
                                }
                            }
                        };
                        const boot = () => window.mountEpmsChart ? window.mountEpmsChart($refs.canvas, cfg) : setTimeout(boot, 40);
                        $nextTick(boot);
                    })()"
                >
                    <canvas x-ref="canvas"></canvas>
                </div>
            @else
                <div class="h-64 flex items-center justify-center text-sm text-slate-500">
                    Belum ada unit dengan penilaian COMPLETE pada periode ini.
                </div>
            @endif
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-5">
            <div class="mb-4">
                <h2 class="text-sm font-semibold text-slate-900">Komposisi Status Hubungan Kerja</h2>
                <p class="text-xs text-slate-500">PKWT, Karyawan Tetap (PKWTT), Percobaan &amp; Harian</p>
            </div>
            <div
                class="h-64 relative"
                wire:key="chart-emp-type"
                x-data
                x-init="(() => {
                    const cfg = {
                        type: 'doughnut',
                        data: {
                            labels: @js($typeLabels),
                            datasets: [{
                                data: @js($typeCounts),
                                backgroundColor: ['#1d4ed8', '#059669', '#d97706', '#94a3b8'],
                                borderWidth: 2,
                                borderColor: '#ffffff',
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            cutout: '66%',
                            plugins: {
                                legend: {
                                    position: 'bottom',
                                    labels: { boxWidth: 10, padding: 12, color: '#334155', font: { size: 11 } }
                                }
                            }
                        }
                    };
                    const boot = () => window.mountEpmsChart ? window.mountEpmsChart($refs.canvas, cfg) : setTimeout(boot, 40);
                    $nextTick(boot);
                })()"
            >
                <canvas x-ref="canvas"></canvas>
            </div>
        </div>
    </div>

    <!-- Executive Decision & Alert Widgets Row -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Top Candidates for Permanent Employment (PKWTT) -->
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Kandidat Utama Pengangkatan Karyawan Tetap (PKWTT)</h2>
                    <p class="text-xs text-slate-500">Karyawan PKWT yang lolos seluruh 6 kriteria gerbang kelayakan</p>
                </div>
                @can('kartap.view')
                    <a href="{{ route('permanent-recommendations.index') }}" class="text-xs font-medium text-blue-700 hover:text-blue-800 whitespace-nowrap">
                        Kelola Rekomendasi →
                    </a>
                @endcan
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($topPermanentCandidates as $rec)
                    <div class="px-5 py-3.5 flex items-center justify-between gap-4 hover:bg-slate-50/70 transition">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <a href="{{ route('employees.show', $rec->employee) }}" class="text-sm font-medium text-slate-900 hover:text-blue-700 truncate">
                                    {{ $rec->employee->full_name }}
                                </a>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $rec->score_category->badgeClasses() }}">
                                    {{ $rec->score_category->shortLabel() }}
                                </span>
                            </div>
                            <p class="text-xs text-slate-500 truncate mt-0.5">
                                <span class="font-mono">{{ $rec->employee->employee_code }}</span>
                                · {{ $rec->employee->department->name }}{{ $rec->employee->section ? ' / '.$rec->employee->section->name : '' }}
                                · {{ $rec->tenure_months }} bln
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <p class="text-sm font-semibold font-mono text-emerald-700 tabular-nums">{{ $rec->formattedCumulativeScore() }}</p>
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $rec->management_decision->badgeClasses() }}">
                                {{ $rec->management_decision->shortLabel() }}
                            </span>
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-8 text-center text-sm text-slate-500">
                        Belum ada kandidat PKWT yang lolos gerbang kelayakan pada periode ini.
                    </div>
                @endforelse
            </div>
        </div>

        <!-- Incomplete Data & Pending Assessment Alerts -->
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between gap-2">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Peringatan Penilaian Belum Lengkap (Pending)</h2>
                    <p class="text-xs text-slate-500">Sumber data wajib yang belum terisi — tidak dinilai 0</p>
                </div>
                @can('scoring.view')
                    <a href="{{ route('scoring.index') }}" class="text-xs font-medium text-blue-700 hover:text-blue-800 whitespace-nowrap">
                        Audit Kelengkapan →
                    </a>
                @endcan
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($pendingSample as $res)
                    <div class="px-5 py-3.5 flex items-start justify-between gap-4 hover:bg-slate-50/70 transition">
                        <div class="min-w-0">
                            <a href="{{ route('employees.show', $res->employee) }}" class="text-sm font-medium text-slate-900 hover:text-blue-700 truncate block">
                                {{ $res->employee->full_name }}
                            </a>
                            <p class="text-xs text-slate-500 truncate">
                                <span class="font-mono">{{ $res->employee->employee_code }}</span>
                                · {{ $res->departmentAtPeriod?->name ?? $res->employee->department->name }}
                            </p>
                        </div>
                        <div class="flex flex-wrap justify-end gap-1 shrink-0 max-w-[50%]">
                            @foreach ($res->missing_sources ?? [] as $src)
                                <span class="inline-flex items-center rounded bg-amber-50 px-1.5 py-0.5 text-[10px] font-mono font-medium text-amber-800 ring-1 ring-inset ring-amber-600/20 uppercase">
                                    {{ is_array($src) ? ($src['source'] ?? $src['label'] ?? '—') : $src }}
                                </span>
                            @endforeach
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-8 text-center text-sm text-emerald-700">
                        Seluruh karyawan pada periode ini telah memiliki data sumber lengkap.
                    </div>
                @endforelse
            </div>
        </div>
    </div>

    <!-- Operational Tables Row: Expiring Contracts & Recent Movements -->
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
        <!-- Expiring Contracts -->
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Kontrak PKWT Mendekati Berakhir</h2>
                    <p class="text-xs text-slate-500">Dalam {{ $warningDays }} hari ke depan</p>
                </div>
                <span class="text-xs font-medium text-slate-500 tabular-nums">{{ $expiringContracts->count() }} ditampilkan</span>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($expiringContracts as $emp)
                    @php $daysLeft = $emp->daysUntilContractEnd(); @endphp
                    <div class="px-5 py-3.5 flex items-center justify-between gap-4 hover:bg-slate-50/70 transition">
                        <div class="min-w-0">
                            <a href="{{ route('employees.show', $emp) }}" class="text-sm font-medium text-slate-900 hover:text-blue-700 truncate block">
                                {{ $emp->full_name }}
                            </a>
                            <p class="text-xs text-slate-500 truncate">
                                <span class="font-mono">{{ $emp->employee_code }}</span> · {{ $emp->department->name }}{{ $emp->section ? ' / '.$emp->section->name : '' }}
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <p class="text-xs font-medium text-slate-900 tabular-nums">{{ $emp->contract_end?->format('d M Y') }}</p>
                            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $daysLeft !== null && $daysLeft <= 30 ? 'bg-red-50 text-red-700 ring-red-600/20' : 'bg-amber-50 text-amber-700 ring-amber-600/20' }}">
                                {{ $daysLeft }} hari lagi
                            </span>
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-8 text-center text-sm text-slate-500">
                        Tidak ada kontrak PKWT yang berakhir dalam {{ $warningDays }} hari ke depan.
                    </div>
                @endforelse
            </div>
        </div>

        <!-- Recent Movements -->
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-semibold text-slate-900">Riwayat Pergerakan &amp; Mutasi Terbaru</h2>
                    <p class="text-xs text-slate-500">Catatan immutable histori jabatan karyawan</p>
                </div>
                @can('movements.view-any')
                    <a href="{{ route('employment-history.index') }}" class="text-xs font-medium text-blue-700 hover:text-blue-800">
                        Lihat Semua →
                    </a>
                @endcan
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($recentMovements as $movement)
                    <div class="px-5 py-3.5 flex items-start justify-between gap-4 hover:bg-slate-50/70 transition">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <a href="{{ route('employees.show', $movement->employee) }}" class="text-sm font-medium text-slate-900 hover:text-blue-700">
                                    {{ $movement->employee->full_name }}
                                </a>
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $movement->movement_type->badgeClasses() }}">
                                    {{ $movement->movement_type->label() }}
                                </span>
                            </div>
                            <p class="mt-0.5 text-xs text-slate-500 truncate">
                                {{ $movement->toPosition->name }} · {{ $movement->toDepartment->name }}{{ $movement->toSection ? ' / '.$movement->toSection->name : '' }}
                            </p>
                        </div>
                        <div class="text-right shrink-0">
                            <p class="text-xs font-medium text-slate-700 tabular-nums">{{ $movement->effective_date->format('d M Y') }}</p>
                            @if ($movement->decree_number)
                                <p class="text-[11px] font-mono text-slate-400">{{ $movement->decree_number }}</p>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="px-5 py-8 text-center text-sm text-slate-500">
                        Belum ada histori pergerakan tercatat.
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</div>
