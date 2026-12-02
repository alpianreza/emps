<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">IE &amp; Skill Matrix (Kompetensi L0–L4 &amp; Efisiensi SMV)</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kalkulasi otomatis 6 indikator Industrial Engineering dengan histori level skill immutable, bukti asesmen, dan verifikasi IE.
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
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Skor IE ({{ $selectedMonth }})</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgIeScore !== null ? $avgIeScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Otomatis dari 6 indikator · Skala L0–L4 &amp; SMV</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Kelengkapan IE &amp; Skill</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs {{ $pendingCount > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                {{ $pendingCount > 0 ? "{$pendingCount} operator berstatus PENDING ASSESSMENT" : '100% operator lengkap data IE' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Operator Multi-Skill (≥ 3 L3+)</p>
            <p class="mt-2 text-3xl font-semibold text-emerald-700 tabular-nums">{{ $multiSkillCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Menguasai ≥ 3 kompetensi level Independent / Expert</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Antrean Verifikasi Skill</p>
            <p class="mt-2 text-3xl font-semibold {{ $pendingVerifications > 0 ? 'text-amber-700' : 'text-slate-900' }} tabular-nums">{{ $pendingVerifications }}</p>
            <p class="mt-1 text-xs text-slate-500">Asesmen menunggu verifikasi asesor IE</p>
        </div>
    </div>

    <!-- Navigation Tabs & Action Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    'scores' => 'Skor Otomatis IE',
                    'matrix' => 'Skill Matrix (L0–L4)',
                    'assessments' => 'Riwayat & Verifikasi',
                    'efficiency' => 'Efisiensi SMV',
                    'standards' => 'Master Skill & SMV',
                ] as $key => $label)
                    <button
                        type="button"
                        wire:click="setTab('{{ $key }}')"
                        class="rounded-lg px-3 py-2 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $activeTab === $key ? 'bg-slate-900 text-white' : 'text-slate-600 hover:bg-slate-100' }}"
                    >
                        {{ $label }}
                        @if ($key === 'assessments' && $pendingVerifications > 0)
                            <span class="ml-1 inline-flex items-center justify-center rounded-full px-1.5 py-0.2 text-[10px] font-semibold {{ $activeTab === $key ? 'bg-amber-400 text-slate-900' : 'bg-amber-100 text-amber-800' }}">
                                {{ $pendingVerifications }}
                            </span>
                        @endif
                    </button>
                @endforeach
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
                @can('ie.manage')
                    @if ($activeTab === 'efficiency')
                        <button type="button" wire:click="syncProductionEfficiency" class="inline-flex items-center gap-1.5 rounded-lg border border-blue-200 bg-blue-50 px-3 py-1.5 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer whitespace-nowrap">
                            <x-lucide-refresh-cw class="w-3.5 h-3.5" /> Sinkron dari Produksi
                        </button>
                        <button type="button" wire:click="openEfficiencyModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Catat Efisiensi
                        </button>
                    @elseif ($activeTab === 'standards')
                        <button type="button" wire:click="openSkillCatModal" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Tambah Skill
                        </button>
                        <button type="button" wire:click="openSmvModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-clock class="w-3.5 h-3.5" /> Publikasi SMV
                        </button>
                    @else
                        <button type="button" wire:click="openAssessmentModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                            <x-lucide-plus class="w-3.5 h-3.5" /> Catat Asesmen Skill
                        </button>
                    @endif
                @endcan
            </div>
        </div>

        @if ($activeTab !== 'standards')
            <div class="flex flex-wrap items-center gap-2.5 pt-2.5 border-t border-slate-100">
                <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-72">
                    <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                    <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama atau NIK YHS..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
                </div>

                @if ($activeTab !== 'assessments')
                    <select wire:model.live="filterSectionId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                        <option value="">Semua Bagian Produksi</option>
                        @foreach ($prodSections as $sec)
                            <option value="{{ $sec->id }}">{{ $sec->name }}</option>
                        @endforeach
                    </select>
                @else
                    <select wire:model.live="filterVerificationStatus" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                        <option value="">Semua Status Verifikasi</option>
                        @foreach ($verificationStatuses as $vs)
                            <option value="{{ $vs->value }}">{{ $vs->label() }}</option>
                        @endforeach
                    </select>
                @endif
            </div>
        @endif
    </div>

    <!-- TAB 1: Automated 6-Indicator IE Scores -->
    @if ($activeTab === 'scores')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
                <span>Bobot IE: Skill Matrix 25% · Efficiency 25% · Multi-Skill 15% · Machine 15% · Operation 10% · Improvement 10%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Operator / Departemen</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Skill Matrix 25%">SKL</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Efficiency SMV 25%">EFF</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Multi Skill 15%">MSK</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Machine Competency 15%">MCH</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Operation Competency 10%">OPR</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500" title="Skill Improvement 10%">IMP</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor IE</th>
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
                                        {{ $emp->employee_code }} · {{ $emp->department?->name ?? $emp->section?->name ?? 'Produksi' }}
                                        @if (($ev['metrics']['pending_verifications_count'] ?? 0) > 0)
                                            <span class="text-amber-700 font-sans font-medium">· {{ $ev['metrics']['pending_verifications_count'] }} Pending</span>
                                        @endif
                                    </p>
                                </td>

                                @foreach (['IE-SKL', 'IE-EFF', 'IE-MSK', 'IE-MCH', 'IE-OPR', 'IE-IMP'] as $code)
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
                                <td colspan="9" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada operator cocok.</td>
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

    <!-- TAB 2: Verified Skill Matrix (L0-L4) -->
    @if ($activeTab === 'matrix')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <span class="font-medium text-slate-900">Matriks Kompetensi Terverifikasi per Operator</span>
                <div class="flex flex-wrap items-center gap-1.5">
                    @foreach ($skillLevels as $lvl)
                        <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $lvl->badgeClasses() }}">
                            {{ $lvl->code() }} ({{ (int) $lvl->score() }})
                        </span>
                    @endforeach
                </div>
            </div>
            <div class="divide-y divide-slate-100">
                @forelse ($prodEmployees as $emp)
                    @php $empSkills = $matrixByEmployee->get($emp->id, collect()); @endphp
                    <div class="px-4 py-3.5 flex flex-col md:flex-row md:items-center justify-between gap-3 hover:bg-slate-50/60">
                        <div class="min-w-[200px] shrink-0">
                            <a href="{{ route('employees.show', $emp) }}" class="text-sm font-medium text-slate-900 hover:text-blue-700">{{ $emp->full_name }}</a>
                            <p class="text-[11px] font-mono text-slate-500">{{ $emp->employee_code }} · {{ $emp->section?->name ?? 'Produksi' }}</p>
                        </div>
                        <div class="flex-1 flex flex-wrap gap-1.5">
                            @forelse ($empSkills as $es)
                                <span class="inline-flex items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-2.5 py-1 text-xs">
                                    <span class="font-medium text-slate-800">{{ $es->skillCategory->name }}</span>
                                    <span class="inline-flex rounded-full px-1.5 py-0.5 text-[10px] font-mono font-semibold ring-1 ring-inset {{ $es->current_level->badgeClasses() }}">
                                        {{ $es->current_level->code() }} · {{ (int) $es->current_score }}
                                    </span>
                                </span>
                            @empty
                                <span class="text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-md px-2.5 py-1">
                                    Belum ada asesmen skill terverifikasi (PENDING)
                                </span>
                            @endforelse
                        </div>
                        @can('ie.manage')
                            <button type="button" wire:click="openAssessmentModal({{ $emp->id }})" class="rounded-md border border-slate-200 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer whitespace-nowrap shrink-0 self-start md:self-center">
                                + Nilai Skill
                            </button>
                        @endcan
                    </div>
                @empty
                    <div class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada data karyawan.</div>
                @endforelse
            </div>
        </div>
    @endif

    <!-- TAB 3: Immutable Assessment History & Verification Queue -->
    @if ($activeTab === 'assessments' && $assessments)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal &amp; Karyawan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Skill &amp; Transisi Level</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Bukti &amp; Asesor</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Verifikasi</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($assessments as $asm)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3 whitespace-nowrap">
                                    <p class="font-medium text-slate-900">{{ $asm->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $asm->employee->employee_code }} · {{ $asm->assessment_date->format('d M Y') }}</p>
                                </td>
                                <td class="px-3 py-3">
                                    <p class="font-medium text-slate-900">{{ $asm->skillCategory->name }}</p>
                                    <div class="mt-1 flex items-center gap-1.5">
                                        <span class="inline-flex rounded-full px-1.5 py-0.5 text-[10px] font-mono font-semibold ring-1 ring-inset {{ $asm->previous_level->badgeClasses() }}">{{ $asm->previous_level->code() }}</span>
                                        <span class="text-slate-400">→</span>
                                        <span class="inline-flex rounded-full px-1.5 py-0.5 text-[10px] font-mono font-semibold ring-1 ring-inset {{ $asm->new_level->badgeClasses() }}">{{ $asm->new_level->code() }} ({{ (int) $asm->new_score }})</span>
                                    </div>
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <p class="text-slate-700 line-clamp-2">{{ $asm->evidence_notes ?? '—' }}</p>
                                    <p class="mt-0.5 text-[11px] text-slate-400">Asesor: {{ $asm->assessor->name }}</p>
                                    @if ($asm->evidence_path)
                                        <a href="{{ route('ie.assessments.evidence', $asm) }}" class="mt-1 inline-flex items-center gap-1 text-[11px] font-medium text-blue-700 hover:underline">
                                            <x-lucide-paperclip class="w-3 h-3" /> Unduh Bukti
                                        </a>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $asm->verification_status->badgeClasses() }}">
                                        {{ $asm->verification_status->label() }}
                                    </span>
                                    @if ($asm->verifiedByUser)
                                        <p class="mt-0.5 text-[11px] text-slate-500">Oleh {{ $asm->verifiedByUser->name }}</p>
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    @if ($asm->verification_status === \App\Modules\Ie\Enums\VerificationStatus::PENDING)
                                        @can('ie.verify')
                                            <button type="button" wire:click="openVerifyModal({{ $asm->id }})" class="rounded-md border border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer">
                                                Verifikasi / Tolak
                                            </button>
                                        @endcan
                                    @else
                                        <span class="text-[11px] text-slate-400 font-mono">Immutable</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada riwayat asesmen skill.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($assessments->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $assessments->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 4: SMV Efficiency Records -->
    @if ($activeTab === 'efficiency' && $efficiencyRecords)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Operator</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Earned SMV (mnt)</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Available (mnt)</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Efisiensi (%)</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Sumber Data</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($efficiencyRecords as $eff)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-2.5 font-mono tabular-nums text-slate-700 whitespace-nowrap">{{ $eff->period_date->format('d M Y') }}</td>
                                <td class="px-3 py-2.5">
                                    <p class="font-medium text-slate-900">{{ $eff->employee->full_name }}</p>
                                    <p class="text-[11px] font-mono text-slate-500">{{ $eff->employee->employee_code }} · {{ $eff->employee->section?->name }}</p>
                                </td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-800">{{ number_format((float) $eff->earned_minutes, 2) }}</td>
                                <td class="px-3 py-2.5 text-right font-mono tabular-nums text-slate-800">{{ number_format((float) $eff->available_minutes, 2) }}</td>
                                <td class="px-3 py-2.5 text-right font-mono font-semibold tabular-nums {{ (float) $eff->efficiency_pct >= 90 ? 'text-emerald-700' : 'text-blue-700' }}">
                                    {{ number_format((float) $eff->efficiency_pct, 2) }}%
                                </td>
                                <td class="px-3 py-2.5">
                                    <span class="inline-flex rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-mono text-slate-700">{{ $eff->source_reference }}</span>
                                    @if ($eff->notes)
                                        <p class="mt-0.5 text-[11px] text-slate-500 max-w-xs truncate">{{ $eff->notes }}</p>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada data efisiensi SMV pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($efficiencyRecords->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $efficiencyRecords->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 5: Master Skill Categories & Versioned SMV Standards -->
    @if ($activeTab === 'standards')
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h3 class="text-sm font-semibold text-slate-900">Standar SMV Berversi ({{ $smvStandards->count() }})</h3>
                    <p class="text-[11px] text-slate-500">Standar waktu baku GSD / time study per operasi &amp; style garmen</p>
                </div>
                <div class="divide-y divide-slate-100">
                    @forelse ($smvStandards as $std)
                        <div class="px-4 py-3 flex items-center justify-between gap-3 text-xs">
                            <div>
                                <p class="font-medium text-slate-900">
                                    <span class="font-mono text-slate-500 mr-1">{{ $std->operation->operation_code }}</span>
                                    {{ $std->operation->operation_name }}
                                </p>
                                <p class="text-[11px] text-slate-500 font-mono">
                                    Style: {{ $std->style_code }} · v{{ $std->version }} · Efektif {{ $std->effective_date->format('d M Y') }}
                                </p>
                            </div>
                            <div class="text-right shrink-0">
                                <span class="font-mono font-semibold text-slate-900">{{ number_format((float) $std->smv_minutes, 4) }} mnt</span>
                                @if ($std->is_current)
                                    <span class="block text-[10px] font-semibold text-emerald-700">Aktif</span>
                                @endif
                            </div>
                        </div>
                    @empty
                        <div class="px-4 py-8 text-center text-xs text-slate-500">Belum ada standar SMV.</div>
                    @endforelse
                </div>
            </div>

            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="px-4 py-3 border-b border-slate-200">
                    <h3 class="text-sm font-semibold text-slate-900">Katalog Kategori Skill ({{ $skillCategories->count() }})</h3>
                    <p class="text-[11px] text-slate-500">Skala baku: L0=0 · L1=25 · L2=50 · L3=75 · L4=100</p>
                </div>
                <div class="divide-y divide-slate-100">
                    @foreach ($skillCategories as $cat)
                        <div class="px-4 py-3 flex items-center justify-between gap-3 text-xs">
                            <div>
                                <p class="font-medium text-slate-900"><span class="font-mono text-slate-500 mr-1.5">{{ $cat->code }}</span>{{ $cat->name }}</p>
                                <p class="text-[11px] text-slate-500">{{ $cat->description }}</p>
                            </div>
                            <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset shrink-0 {{ $cat->skill_type->badgeClasses() }}">
                                {{ $cat->skill_type->label() }}
                            </span>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    <!-- DRAWER: IE Breakdown -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dEv = $detailRow['evaluation'];
            $dSkills = $detailRow['skills'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Rincian Kalkulasi Otomatis IE &amp; Skill</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Periode {{ $selectedMonth }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dEv['is_complete'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="text-slate-600 font-medium">Status Penilaian IE ({{ $dEv['profile_code'] ?? 'Default' }})</p>
                            <p class="mt-0.5 font-semibold {{ $dEv['is_complete'] ? 'text-emerald-800' : 'text-amber-800' }}">{{ $dEv['status'] }}</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dEv['total_score'] ?? '—' }}</p>
                    </div>

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">Breakdown 6 Indikator IE (bcmath)</h4>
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

                    @if ($dSkills->isNotEmpty())
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-4 space-y-2">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Kompetensi Skill Terverifikasi ({{ $dSkills->count() }})</h4>
                            @foreach ($dSkills as $sk)
                                <div class="flex items-center justify-between gap-2 bg-white rounded-md border border-slate-200 px-3 py-2">
                                    <div>
                                        <p class="font-medium text-slate-900">{{ $sk->skillCategory->name }}</p>
                                        <p class="text-[11px] text-slate-500">Asesmen terakhir: {{ $sk->last_assessed_at->format('d M Y') }}</p>
                                    </div>
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-mono font-semibold ring-1 ring-inset {{ $sk->current_level->badgeClasses() }}">
                                        {{ $sk->current_level->code() }} ({{ (int) $sk->current_score }})
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Skill Assessment -->
    @if ($showAssessmentModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showAssessmentModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Asesmen Skill (Histori Immutable)</h3>
                    <button type="button" wire:click="$set('showAssessmentModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveAssessment" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                    <div class="rounded-lg bg-blue-50 border border-blue-200 p-3 text-xs text-blue-800">
                        Level sebelumnya dicatat otomatis dari Skill Matrix. Perubahan level tidak diizinkan tanpa histori asesmen &amp; bukti yang terverifikasi.
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Operator / Karyawan *</label>
                            <select wire:model="asm_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Karyawan --</option>
                                @foreach ($prodEmployees as $e)
                                    <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }} — {{ $e->department?->name ?? $e->section?->name ?? 'Produksi' }})</option>
                                @endforeach
                            </select>
                            @error('asm_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kompetensi / Skill *</label>
                            <select wire:model="asm_skill_category_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Skill --</option>
                                @foreach ($skillCategories as $cat)
                                    <option value="{{ $cat->id }}">{{ $cat->code }} — {{ $cat->name }} ({{ $cat->skill_type->label() }})</option>
                                @endforeach
                            </select>
                            @error('asm_skill_category_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Level Baru (L0–L4) *</label>
                            <select wire:model="asm_new_level" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($skillLevels as $lvl)
                                    <option value="{{ $lvl->value }}">{{ $lvl->label() }} (Skor {{ (int) $lvl->score() }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Asesmen *</label>
                            <input type="date" wire:model="asm_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Bukti Observasi / Hasil Uji Praktik (Wajib) *</label>
                            <textarea wire:model="asm_evidence_notes" rows="3" placeholder="Contoh: Lulus uji 100 pcs operasi pasang kerah dengan efisiensi 98% dan 0 defect..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                            @error('asm_evidence_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Lampiran Berkas Bukti (Opsional, PDF/JPG/PNG, maks 5MB)</label>
                            <input type="file" wire:model="asm_evidence_file" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                            @error('asm_evidence_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    @can('ie.verify')
                        <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                            <input type="checkbox" wire:model="asm_auto_verify" class="rounded border-slate-300">
                            <span>Verifikasi langsung sekarang (otomatis perbarui Skill Matrix)</span>
                        </label>
                    @endcan

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showAssessmentModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Asesmen</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Verify Pending Assessment -->
    @if ($showVerifyModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showVerifyModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Verifikasi Asesmen Skill</h3>
                        <p class="text-xs text-slate-500 mt-0.5">{{ $verifyingSummary }}</p>
                    </div>
                    <button type="button" wire:click="$set('showVerifyModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="submitVerification" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Keputusan Verifikasi *</label>
                        <select wire:model="ver_decision" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="verified">Setujui &amp; Verifikasi (Perbarui Skill Matrix)</option>
                            <option value="rejected">Tolak (Pertahankan Level Lama)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Verifikasi (Wajib Audit) *</label>
                        <textarea wire:model="ver_notes" rows="3" placeholder="Jelaskan hasil validasi kompetensi di lini produksi..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('ver_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showVerifyModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Keputusan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Record Efficiency -->
    @if ($showEfficiencyModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showEfficiencyModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Efisiensi SMV (Time Study IE)</h3>
                    <button type="button" wire:click="$set('showEfficiencyModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveEfficiency" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Operator *</label>
                        <select wire:model="eff_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">-- Pilih Operator --</option>
                            @foreach ($prodEmployees as $e)
                                <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }})</option>
                            @endforeach
                        </select>
                        @error('eff_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal *</label>
                            <input type="date" wire:model="eff_period_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Referensi Sumber *</label>
                            <input type="text" wire:model="eff_source_reference" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Earned Minutes (SMV) *</label>
                            <input type="number" step="0.01" wire:model="eff_earned_minutes" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Available Minutes *</label>
                            <input type="number" step="0.01" wire:model="eff_available_minutes" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan</label>
                        <textarea wire:model="eff_notes" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showEfficiencyModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Efisiensi</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Publish SMV Standard -->
    @if ($showSmvModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showSmvModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Publikasi Standar SMV Baru</h3>
                    <button type="button" wire:click="$set('showSmvModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveSmvStandard" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Operasi Produksi *</label>
                        <select wire:model="smv_operation_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">-- Pilih Operasi --</option>
                            @foreach ($operations as $op)
                                <option value="{{ $op->id }}">{{ $op->operation_code }} — {{ $op->operation_name }}</option>
                            @endforeach
                        </select>
                        @error('smv_operation_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Style *</label>
                            <input type="text" wire:model="smv_style_code" placeholder="JKT-2026-88" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">SMV (Menit) *</label>
                            <input type="number" step="0.0001" wire:model="smv_minutes" placeholder="2.5000" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <div class="col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Efektif *</label>
                            <input type="date" wire:model="smv_effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>
                    </div>
                    <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="smv_sync_operation" class="rounded border-slate-300">
                        <span>Sinkronkan nilai SMV ini ke master operasi produksi</span>
                    </label>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showSmvModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Publikasikan SMV</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Add Skill Category -->
    @if ($showSkillCatModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showSkillCatModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Tambah Kategori Skill</h3>
                    <button type="button" wire:click="$set('showSkillCatModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveSkillCategory" class="p-6 space-y-4">
                    <div class="grid grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Skill *</label>
                            <input type="text" wire:model="cat_code" placeholder="SKL-OPR-PKT" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('cat_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tipe Skill *</label>
                            <select wire:model="cat_skill_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($skillTypes as $st)
                                    <option value="{{ $st->value }}">{{ $st->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Nama Kompetensi Skill *</label>
                        <input type="text" wire:model="cat_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Bagian Produksi</label>
                        <select wire:model="cat_section_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">-- Lintas Bagian --</option>
                            @foreach ($prodSections as $sec)
                                <option value="{{ $sec->id }}">{{ $sec->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Deskripsi</label>
                        <textarea wire:model="cat_description" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showSkillCatModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Skill</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
