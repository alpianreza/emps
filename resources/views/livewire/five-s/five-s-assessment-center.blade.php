<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Audit 5R (Ringkas, Rapi, Resik, Rawat, Rajin)</h1>
            <p class="mt-1 text-sm text-slate-500">
                Skor 5 pilar 5R dihitung otomatis dari checklist objektif 20 poin — audit area (<strong>Area Saja</strong>) &amp; temuan tindak lanjut tidak pernah memotong skor individu.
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
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Rata-rata Skor 5R ({{ $selectedMonth }})</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $avgFiveSScore !== null ? $avgFiveSScore : '—' }}</p>
            <p class="mt-1 text-xs text-slate-500">Otomatis dari checklist 5 pilar 5R (20% per pilar)</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Kelengkapan Audit Individu</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $completeCount }} <span class="text-base font-normal text-slate-400">/ {{ $completeCount + $pendingCount }}</span></p>
            <p class="mt-1 text-xs {{ $pendingCount > 0 ? 'text-amber-700' : 'text-emerald-700' }}">
                {{ $pendingCount > 0 ? "{$pendingCount} operator berstatus PENDING ASSESSMENT" : '100% operator teraudit 5R' }}
            </p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Temuan 5R Terbuka</p>
            <p class="mt-2 text-3xl font-semibold {{ $openFindingsCount > 0 ? 'text-amber-700' : 'text-emerald-700' }} tabular-nums">{{ $openFindingsCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Data tindak lanjut operasional · 0 penalti skor individu</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Audit Area Saja</p>
            <p class="mt-2 text-3xl font-semibold text-blue-700 tabular-nums">{{ $areaAuditsCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Audit zona/departemen · 0 penalti individu</p>
        </div>
    </div>

    <!-- Navigation Tabs & Action Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ([
                    'scores' => 'Skor Otomatis 5R',
                    'audits' => 'Log Audit 5R (Individu & Area)',
                    'findings' => 'Temuan & Tindak Lanjut',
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

            @can('five-s.manage')
                <button type="button" wire:click="openAuditModal" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                    <x-lucide-plus class="w-3.5 h-3.5" /> Catat Audit 5R
                </button>
            @endcan
        </div>

        <div class="flex flex-wrap items-center gap-2.5 pt-2.5 border-t border-slate-100">
            <div class="flex items-center rounded-lg border border-slate-300 bg-white px-2.5 w-full sm:w-72">
                <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-1.5 shrink-0" />
                <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari nama, NIK YHS, atau temuan..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
            </div>

            @if ($activeTab === 'scores')
                <select wire:model.live="filterSectionId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Bagian Produksi</option>
                    @foreach ($prodSections as $sec)
                        <option value="{{ $sec->id }}">{{ $sec->name }}</option>
                    @endforeach
                </select>
            @elseif ($activeTab === 'audits')
                <select wire:model.live="filterScope" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Cakupan Atribusi</option>
                    @foreach ($scopes as $sc)
                        <option value="{{ $sc->value }}">{{ $sc->label() }}</option>
                    @endforeach
                </select>
            @else
                <select wire:model.live="filterFindingStatus" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                    <option value="">Semua Status Temuan</option>
                    @foreach ($findingStatuses as $fs)
                        <option value="{{ $fs->value }}">{{ $fs->label() }}</option>
                    @endforeach
                </select>
            @endif
        </div>
    </div>

    <!-- TAB 1: Automated 5-Pillar 5R Scores -->
    @if ($activeTab === 'scores')
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between text-xs text-slate-500">
                <span>Bobot 5R: Ringkas 20% · Rapi 20% · Resik 20% · Rawat 20% · Rajin 20%</span>
                <span class="font-mono font-medium text-slate-700">{{ $selectedMonth }}</span>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Karyawan / Departemen</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Ringkas</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Rapi</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Resik</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Rawat</th>
                            <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Rajin</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Skor 5R</th>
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
                                        @if (($ev['metrics']['open_findings_count'] ?? 0) > 0)
                                            <span class="text-amber-700 font-sans font-medium">· {{ $ev['metrics']['open_findings_count'] }} Temuan</span>
                                        @endif
                                    </p>
                                </td>

                                @foreach (['5R-RINGKAS', '5R-RAPI', '5R-RESIK', '5R-RAWAT', '5R-RAJIN'] as $code)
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

    <!-- TAB 2: Audits Log -->
    @if ($activeTab === 'audits' && $audits)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tanggal</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Cakupan &amp; Target</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Skor 5 Pilar (R1–R5)</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Ringkasan Audit</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Total</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($audits as $aud)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3 font-mono tabular-nums text-slate-700 whitespace-nowrap">{{ $aud->audit_date->format('d M Y') }}</td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $aud->attribution_scope->badgeClasses() }}">
                                        {{ $aud->attribution_scope->shortLabel() }}
                                    </span>
                                    @if ($aud->employee)
                                        <p class="mt-1 font-medium text-slate-900">{{ $aud->employee->full_name }} <span class="font-mono text-slate-400">({{ $aud->employee->employee_code }})</span></p>
                                    @else
                                        <p class="mt-1 font-medium text-slate-800">{{ $aud->department->name }}{{ $aud->section ? ' / '.$aud->section->name : '' }}</p>
                                        <p class="text-[11px] text-blue-700">Audit Area · 0 penalti individu</p>
                                    @endif
                                </td>
                                <td class="px-3 py-3 font-mono text-[11px] text-slate-700 whitespace-nowrap">
                                    {{ (int) $aud->seiri_score }} · {{ (int) $aud->seiton_score }} · {{ (int) $aud->seiso_score }} · {{ (int) $aud->seiketsu_score }} · {{ (int) $aud->shitsuke_score }}
                                </td>
                                <td class="px-3 py-3 max-w-xs">
                                    <p class="text-slate-700 line-clamp-2">{{ $aud->findings_summary ?? '—' }}</p>
                                    @if ($aud->evidence_path)
                                        <a href="{{ route('five-s.audits.evidence', $aud) }}" class="mt-1 inline-flex items-center gap-1 text-[11px] font-medium text-blue-700 hover:underline">
                                            <x-lucide-paperclip class="w-3 h-3" /> Bukti Audit 5R
                                        </a>
                                    @endif
                                </td>
                                <td class="px-3 py-3 text-right font-mono font-semibold text-slate-900 tabular-nums">{{ $aud->total_score }}</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Belum ada audit 5R pada periode {{ $selectedMonth }}.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($audits->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $audits->links() }}</div>
            @endif
        </div>
    @endif

    <!-- TAB 3: Audit Findings & Corrective Actions -->
    @if ($activeTab === 'findings' && $findingsList)
        <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-xs">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Target &amp; Pilar</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Deskripsi Temuan</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Tindak Lanjut &amp; Batas Waktu</th>
                            <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($findingsList as $f)
                            <tr class="hover:bg-slate-50/60">
                                <td class="px-3 py-3 whitespace-nowrap">
                                    @if ($f->employee)
                                        <p class="font-medium text-slate-900">{{ $f->employee->full_name }}</p>
                                        <p class="text-[11px] font-mono text-slate-500">{{ $f->employee->employee_code }} · {{ $f->pillar->label() }}</p>
                                    @else
                                        <p class="font-medium text-slate-800">Area {{ $f->audit->department->name }}</p>
                                        <p class="text-[11px] text-blue-700">{{ $f->pillar->label() }} · Temuan Area</p>
                                    @endif
                                </td>
                                <td class="px-3 py-3 max-w-xs text-slate-700">{{ $f->finding_description }}</td>
                                <td class="px-3 py-3 max-w-xs">
                                    <p class="text-slate-700">{{ $f->corrective_action }}</p>
                                    @if ($f->due_date)
                                        <p class="text-[11px] font-mono text-slate-400 mt-0.5">Target selesai: {{ $f->due_date->format('d M Y') }}</p>
                                    @endif
                                </td>
                                <td class="px-3 py-3">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $f->status->badgeClasses() }}">
                                        {{ $f->status->label() }}
                                    </span>
                                </td>
                                <td class="px-3 py-3 text-right whitespace-nowrap">
                                    @can('five-s.manage')
                                        <button type="button" wire:click="openFindingModal({{ $f->id }})" class="rounded-md border border-blue-200 bg-blue-50 px-2.5 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer">
                                            Perbarui Status
                                        </button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada temuan audit 5R.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($findingsList->hasPages())
                <div class="px-4 py-3 border-t border-slate-200">{{ $findingsList->links() }}</div>
            @endif
        </div>
    @endif

    <!-- DRAWER: 5R Breakdown -->
    @if ($detailRow)
        @php
            $dEmp = $detailRow['employee'];
            $dEv = $detailRow['evaluation'];
        @endphp
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Rincian Kalkulasi Otomatis Audit 5R</h3>
                        <p class="text-xs text-slate-500">{{ $dEmp->full_name }} ({{ $dEmp->employee_code }}) · Periode {{ $selectedMonth }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $dEv['is_complete'] ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between">
                        <div>
                            <p class="text-slate-600 font-medium">Status Audit 5R ({{ $dEv['profile_code'] ?? 'Default' }})</p>
                            <p class="mt-0.5 font-semibold {{ $dEv['is_complete'] ? 'text-emerald-800' : 'text-amber-800' }}">{{ $dEv['status'] }}</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $dEv['total_score'] ?? '—' }}</p>
                    </div>

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">Breakdown 5 Pilar 5R (bcmath)</h4>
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

    <!-- MODAL: Record 5R Audit with 20-Item Objective Checklist -->
    @if ($showAuditModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showAuditModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-3xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Catat Audit 5R (Checklist Objektif 5 Pilar)</h3>
                    <button type="button" wire:click="$set('showAuditModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveAudit" class="p-6 space-y-4 max-h-[80vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Cakupan Atribusi *</label>
                            <select wire:model.live="aud_scope" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($scopes as $sc)
                                    <option value="{{ $sc->value }}">{{ $sc->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Audit *</label>
                            <input type="date" wire:model="aud_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>

                        @if ($aud_scope === 'individual')
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-700 mb-1">Operator / Karyawan *</label>
                                <select wire:model="aud_employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    <option value="">-- Pilih Karyawan --</option>
                                    @foreach ($prodEmployees as $e)
                                        <option value="{{ $e->id }}">{{ $e->full_name }} ({{ $e->employee_code }} — {{ $e->department?->name ?? $e->section?->name ?? '—' }})</option>
                                    @endforeach
                                </select>
                                @error('aud_employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @else
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Lokasi Kerja *</label>
                                <select wire:model="aud_location_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($workLocations as $loc)
                                        <option value="{{ $loc->id }}">{{ $loc->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Departemen *</label>
                                <select wire:model="aud_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                    @foreach ($departments as $d)
                                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                    </div>

                    <!-- Objective 5-Pillar Checklist -->
                    <div class="space-y-3">
                        <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-700">Checklist Objektif 5 Pilar (4 Kriteria × 25 Poin per Pilar)</h4>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            @foreach ($pillars as $pillar)
                                <div class="rounded-lg bg-slate-50 border border-slate-200 p-3 space-y-1.5">
                                    <p class="text-xs font-semibold text-slate-900">{{ $pillar->label() }}</p>
                                    @foreach ($pillar->checklistItems() as $itemKey => $itemLabel)
                                        <label class="flex items-start gap-2 text-[11px] text-slate-700 cursor-pointer">
                                            <input type="checkbox" wire:model="aud_checklist.{{ $pillar->value }}.{{ $itemKey }}" class="mt-0.5 rounded border-slate-300">
                                            <span>{{ $itemLabel }}</span>
                                        </label>
                                    @endforeach
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Ringkasan Hasil Audit</label>
                        <textarea wire:model="aud_findings_summary" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>

                    <div class="rounded-lg border border-amber-200 bg-amber-50/40 p-4 space-y-3">
                        <p class="text-xs font-semibold text-amber-900">Catat Temuan &amp; Corrective Action (Opsional — isi bila ada temuan)</p>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Pilar Temuan</label>
                                <select wire:model="aud_finding_pillar" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                                    @foreach ($pillars as $p)
                                        <option value="{{ $p->value }}">{{ $p->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Target Selesai (Due Date)</label>
                                <input type="date" wire:model="aud_finding_due" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Deskripsi Temuan</label>
                                <input type="text" wire:model="aud_finding_desc" placeholder="Kosongkan jika nihil temuan" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                            </div>
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Tindakan Perbaikan</label>
                                <input type="text" wire:model="aud_finding_action" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                            </div>
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Lampiran Foto Bukti 5R (Opsional)</label>
                        <input type="file" wire:model="aud_evidence_file" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showAuditModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Audit 5R</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Update Finding Status -->
    @if ($showFindingModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showFindingModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Perbarui Status Temuan 5R</h3>
                        <p class="text-xs text-slate-500 mt-0.5">{{ $updatingFindingSummary }}</p>
                    </div>
                    <button type="button" wire:click="$set('showFindingModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveFindingStatus" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Status Baru *</label>
                        <select wire:model="find_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            @foreach ($findingStatuses as $fs)
                                <option value="{{ $fs->value }}">{{ $fs->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Tindakan Perbaikan *</label>
                        <textarea wire:model="find_notes" rows="3" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('find_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showFindingModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Status</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
