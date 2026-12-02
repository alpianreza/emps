<div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Pusat Laporan Resmi &amp; Ekspor PDF / Excel</h1>
            <p class="mt-1 text-sm text-slate-500">
                PT YoungHyun Star — Seluruh laporan mencantumkan sumber data, periode kalkulasi, referensi Snapshot SHA-256, dan versi rumus aktif.
            </p>
        </div>
        <span class="inline-flex items-center gap-1.5 rounded-full bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700 ring-1 ring-inset ring-slate-200 self-start lg:self-auto">
            <x-lucide-shield-check class="w-4 h-4 text-emerald-600" />
            Setiap unduhan tercatat di Jejak Audit
        </span>
    </div>

    <!-- Filter Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-5">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1.5">Periode Penilaian</label>
                <select wire:model.live="periodId" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900">
                    @foreach ($periods as $p)
                        <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1.5">Filter Departemen</label>
                <select wire:model.live="departmentId" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900">
                    <option value="">Semua Departemen (Perusahaan)</option>
                    @foreach ($departments as $dept)
                        <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-600 mb-1.5">Basis Laporan Peringkat Sejawat</label>
                <select wire:model.live="rankingBasis" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900">
                    <option value="cumulative">Skor Kumulatif Historis (50/30/20%)</option>
                    <option value="period">Skor Periode Tunggal Terpilih</option>
                </select>
            </div>
        </div>

        <!-- Live Data Readiness Metrics -->
        <div class="mt-4 pt-4 border-t border-slate-100 grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
            <div class="rounded-lg bg-slate-50 border border-slate-200 px-3.5 py-2.5">
                <p class="text-slate-500">Penilaian COMPLETE</p>
                <p class="mt-0.5 text-lg font-semibold font-mono text-emerald-700 tabular-nums">{{ $completeCount }}</p>
            </div>
            <div class="rounded-lg bg-slate-50 border border-slate-200 px-3.5 py-2.5">
                <p class="text-slate-500">Pending Assessment</p>
                <p class="mt-0.5 text-lg font-semibold font-mono text-amber-700 tabular-nums">{{ $pendingCount }}</p>
            </div>
            <div class="rounded-lg bg-slate-50 border border-slate-200 px-3.5 py-2.5">
                <p class="text-slate-500">Layak Tetap (PKWTT)</p>
                <p class="mt-0.5 text-lg font-semibold font-mono text-blue-700 tabular-nums">{{ $eligibleCount }}</p>
            </div>
            <div class="rounded-lg bg-slate-50 border border-slate-200 px-3.5 py-2.5">
                <p class="text-slate-500">Snapshot SHA-256</p>
                <p class="mt-0.5 text-lg font-semibold font-mono text-slate-900 tabular-nums">{{ $snapshotCount }}</p>
            </div>
        </div>
    </div>

    @php
        $queryParams = array_filter([
            'period_id' => $periodId ?: null,
            'department_id' => $departmentId ?: null,
        ]);
        $rankingQueryParams = array_merge($queryParams, ['basis' => $rankingBasis]);
        $canExport = auth()->user()?->can('reports.export') ?? false;
    @endphp

    <!-- Report 1: Individual Employee Dossier PDF (Featured Card) -->
    <div class="bg-white rounded-xl border border-slate-200 p-6">
        <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-4">
            <div class="space-y-1">
                <div class="flex items-center gap-2">
                    <span class="inline-flex rounded bg-slate-900 px-2 py-0.5 text-[10px] font-mono font-semibold text-white">RPT-01</span>
                    <h2 class="text-sm font-semibold text-slate-900">Dossier Kinerja &amp; Kelayakan Individu Karyawan (PDF)</h2>
                </div>
                <p class="text-xs text-slate-500">
                    Dokumen lengkap 14 bagian: Biodata, Histori Mutasi Immutable, Skor 6 Sumber, Snapshot SHA-256, Skill Matrix IE (L0–L4), QC, HSE/5R, Disiplin, Tren Multi-Tahun, Peringkat Sejawat &amp; Gerbang 6 Kriteria PKWTT.
                </p>
            </div>
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2.5 shrink-0">
                <select wire:model.live="selectedEmployeeId" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-800 min-w-[240px]">
                    @foreach ($employees as $emp)
                        <option value="{{ $emp->id }}">{{ $emp->employee_code }} — {{ $emp->full_name }}</option>
                    @endforeach
                </select>
                @if ($selectedEmployeeId !== '')
                    <a
                        href="{{ route('reports.employee-dossier.pdf', ['employee' => (int) $selectedEmployeeId, 'period_id' => $periodId ?: null]) }}"
                        class="inline-flex items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-4 py-2 text-xs font-medium text-white hover:bg-slate-800 transition whitespace-nowrap"
                    >
                        <x-lucide-file-down class="w-4 h-4" />
                        <span>Unduh Dossier PDF</span>
                    </a>
                @endif
            </div>
        </div>
    </div>

    <!-- Reports 2–9 Catalog Grid -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-5">
        <!-- Report 2 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-blue-50 px-2 py-0.5 text-[10px] font-mono font-semibold text-blue-800 ring-1 ring-inset ring-blue-600/20">RPT-02 · PDF &amp; EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">{{ $selectedPeriod?->code ?? '—' }}</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Ringkasan Skor Penilaian Periode</h3>
                <p class="text-xs text-slate-500">
                    Rekap seluruh karyawan beserta nilai 6 sumber (HRD, Produksi, QC, IE, HSE, 5R), Final Score otomatis, status kelengkapan, sumber kurang, dan referensi Snapshot SHA-256.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.period-scoring', array_merge(['format' => 'pdf'], $queryParams)) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800">
                        <x-lucide-file-text class="w-3.5 h-3.5" /> Unduh PDF
                    </a>
                    <a href="{{ route('reports.period-scoring', array_merge(['format' => 'xlsx'], $queryParams)) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 3 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-emerald-50 px-2 py-0.5 text-[10px] font-mono font-semibold text-emerald-800 ring-1 ring-inset ring-emerald-600/20">RPT-03 · PDF &amp; EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">{{ $selectedPeriod?->code ?? '—' }}</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Paket Rekomendasi &amp; Kelayakan Karyawan Tetap (PKWTT)</h3>
                <p class="text-xs text-slate-500">
                    Daftar kandidat PKWT, hasil verifikasi 6 kriteria gerbang kelayakan, kategori skor, rekomendasi sistem, keputusan manajemen, dan nomor SK pengangkatan.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.permanent-recommendations', array_merge(['format' => 'pdf'], $queryParams)) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800">
                        <x-lucide-file-text class="w-3.5 h-3.5" /> Unduh PDF
                    </a>
                    <a href="{{ route('reports.permanent-recommendations', array_merge(['format' => 'xlsx'], $queryParams)) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 4 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-blue-50 px-2 py-0.5 text-[10px] font-mono font-semibold text-blue-800 ring-1 ring-inset ring-blue-600/20">RPT-04 · PDF &amp; EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">Basis: {{ $rankingBasis === 'period' ? 'Periode' : 'Kumulatif' }}</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Laporan Peringkat Karyawan per Kelompok Sejawat</h3>
                <p class="text-xs text-slate-500">
                    Pemeringkatan objektif beserta selisih terhadap rata-rata sejawat dan persentil. Karyawan berstatus PENDING dipisahkan agar tidak tercampur dengan nilai 0.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.employee-ranking', array_merge(['format' => 'pdf'], $rankingQueryParams)) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800">
                        <x-lucide-file-text class="w-3.5 h-3.5" /> Unduh PDF
                    </a>
                    <a href="{{ route('reports.employee-ranking', array_merge(['format' => 'xlsx'], $rankingQueryParams)) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 5 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-blue-50 px-2 py-0.5 text-[10px] font-mono font-semibold text-blue-800 ring-1 ring-inset ring-blue-600/20">RPT-05 · PDF &amp; EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">Multi-Tahun</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Laporan Histori Kinerja Multi-Tahun</h3>
                <p class="text-xs text-slate-500">
                    Rekap skor tahunan terverifikasi lintas jabatan dengan skema bobot 50% / 30% / 20% (normalisasi otomatis untuk masa kerja &lt; 3 tahun) dan indikator tren kinerja.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport)
                    <a href="{{ route('reports.historical-performance', array_filter(['format' => 'pdf', 'department_id' => $departmentId ?: null])) }}" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800">
                        <x-lucide-file-text class="w-3.5 h-3.5" /> Unduh PDF
                    </a>
                    <a href="{{ route('reports.historical-performance', array_filter(['format' => 'xlsx', 'department_id' => $departmentId ?: null])) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 6 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-slate-100 px-2 py-0.5 text-[10px] font-mono font-semibold text-slate-700 ring-1 ring-inset ring-slate-300">RPT-06 · EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">Sumber: HRD</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Rekap Absensi, Cuti &amp; Disiplin HRD</h3>
                <p class="text-xs text-slate-500">
                    Log kehadiran fingerprint, keterlambatan, perlindungan sakit surat dokter / cuti resmi, dan status Surat Peringatan (SP) aktif per karyawan.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.hrd-summary.xlsx', $queryParams) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 7 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-slate-100 px-2 py-0.5 text-[10px] font-mono font-semibold text-slate-700 ring-1 ring-inset ring-slate-300">RPT-07 · EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">Sumber: Produksi SMV</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Laporan Produktivitas SMV &amp; Downtime Produksi</h3>
                <p class="text-xs text-slate-500">
                    Output aktual vs target terkalibrasi SMV, Earned Standard Minutes, rasio rework, dan pemisahan downtime non-operator (mesin/material) dari downtime operator.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.production-smv.xlsx', $queryParams) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 8 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-slate-100 px-2 py-0.5 text-[10px] font-mono font-semibold text-slate-700 ring-1 ring-inset ring-slate-300">RPT-08 · EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">Sumber: Quality Control</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Laporan Hasil Inspeksi &amp; Analisis Defect QC</h3>
                <p class="text-xs text-slate-500">
                    Data murni inspeksi QC aktual: First Pass Yield (FPY), jumlah &amp; persentase defect aktual, serta histori klasifikasi root cause untuk analisis kualitas.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.qc-defect.xlsx', $queryParams) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>

        <!-- Report 9 -->
        <div class="bg-white rounded-xl border border-slate-200 p-5 flex flex-col justify-between gap-4">
            <div class="space-y-2">
                <div class="flex items-center justify-between gap-2">
                    <span class="inline-flex rounded bg-slate-100 px-2 py-0.5 text-[10px] font-mono font-semibold text-slate-700 ring-1 ring-inset ring-slate-300">RPT-09 · EXCEL</span>
                    <span class="text-[11px] font-mono text-slate-400">Sumber: IE, HSE &amp; 5R</span>
                </div>
                <h3 class="text-sm font-semibold text-slate-900">Laporan Matriks Keahlian IE (L0–L4) &amp; Kepatuhan HSE/5R</h3>
                <p class="text-xs text-slate-500">
                    Ringkasan kompetensi terverifikasi IE (L0–L4), inspeksi APD individu, pelanggaran K3 terverifikasi, serta rata-rata skor Audit 5R 5 pilar.
                </p>
            </div>
            <div class="flex items-center gap-2 pt-3 border-t border-slate-100">
                @if ($canExport && $selectedPeriod)
                    <a href="{{ route('reports.ie-hse-fives.xlsx', $queryParams) }}" class="inline-flex items-center gap-1.5 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-800 hover:bg-emerald-100">
                        <x-lucide-file-spreadsheet class="w-3.5 h-3.5" /> Unduh Excel (.xlsx)
                    </a>
                @else
                    <span class="text-xs text-slate-400">Memerlukan izin ekspor laporan.</span>
                @endif
            </div>
        </div>
    </div>
</div>
