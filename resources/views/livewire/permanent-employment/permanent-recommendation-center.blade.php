<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Rekomendasi Pengangkatan Karyawan Tetap (PKWTT)</h1>
            <p class="mt-1 text-sm text-slate-500">
                Sistem mengukur dan membuktikan kelayakan secara objektif melalui <strong>Kategori Skor</strong> &amp; <strong>Eligibility Gate</strong> terpisah; manajemen menetapkan keputusan akhir.
            </p>
        </div>

        <div class="flex flex-wrap items-center gap-2 shrink-0">
            <select wire:model.live="selectedPeriodId" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium text-slate-900">
                @foreach ($periods as $p)
                    <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }}</option>
                @endforeach
            </select>

            @can('kartap.review')
                <button type="button" wire:click="generateRecommendations" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer whitespace-nowrap">
                    <x-lucide-refresh-cw class="w-3.5 h-3.5" /> Evaluasi Ulang Kelayakan
                </button>
            @endcan
        </div>
    </div>

    <!-- 4 KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Layak Diangkat Tetap (PKWTT)</p>
            <p class="mt-2 text-3xl font-semibold text-emerald-700 tabular-nums">{{ $eligibleCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Lulus 100% syarat Eligibility Gate</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Review / Perpanjang PKWT</p>
            <p class="mt-2 text-3xl font-semibold text-blue-700 tabular-nums">{{ $reviewOrExtendCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Skor 70–84.99 atau butuh tinjauan khusus</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Diblokir (Data Belum Lengkap)</p>
            <p class="mt-2 text-3xl font-semibold {{ $blockedCount > 0 ? 'text-amber-700' : 'text-slate-900' }} tabular-nums">{{ $blockedCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Aturan EPMS: blokir otomatis bila PENDING</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs font-medium uppercase tracking-wider text-slate-500">Keputusan Manajemen Tercatat</p>
            <p class="mt-2 text-3xl font-semibold text-slate-900 tabular-nums">{{ $decidedCount }}</p>
            <p class="mt-1 text-xs text-slate-500">Keputusan resmi berjejak audit permanen</p>
        </div>
    </div>

    <!-- Score Bands Reference Strip -->
    <div class="bg-white rounded-xl border border-slate-200 px-4 py-3 flex flex-wrap items-center justify-between gap-2 text-[11px]">
        <span class="font-semibold uppercase tracking-wider text-slate-500">6 Rentang Kategori Skor:</span>
        <div class="flex flex-wrap items-center gap-1.5">
            <span class="rounded-full bg-emerald-100 text-emerald-800 px-2 py-0.5 font-medium">95–100 Outstanding</span>
            <span class="rounded-full bg-emerald-50 text-emerald-700 px-2 py-0.5 font-medium">90–94.99 Priority</span>
            <span class="rounded-full bg-blue-50 text-blue-700 px-2 py-0.5 font-medium">85–89.99 Recommended</span>
            <span class="rounded-full bg-sky-50 text-sky-700 px-2 py-0.5 font-medium">80–84.99 Consideration</span>
            <span class="rounded-full bg-amber-50 text-amber-700 px-2 py-0.5 font-medium">70–79.99 Further Eval</span>
            <span class="rounded-full bg-red-50 text-red-700 px-2 py-0.5 font-medium">&lt; 70 Not Recommended</span>
        </div>
    </div>

    <!-- Filters & Recommendations Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="p-4 border-b border-slate-200 flex flex-wrap items-center gap-2.5">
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

            <select wire:model.live="filterSystemRec" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                <option value="">Semua Rekomendasi Sistem</option>
                @foreach ($systemRecs as $sr)
                    <option value="{{ $sr->value }}">{{ $sr->shortLabel() }}</option>
                @endforeach
            </select>

            <select wire:model.live="filterDecision" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white">
                <option value="">Semua Keputusan Manajemen</option>
                @foreach ($decisions as $dec)
                    <option value="{{ $dec->value }}">{{ $dec->shortLabel() }}</option>
                @endforeach
            </select>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Kandidat &amp; Masa Kerja</th>
                        <th class="px-2 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-700">Kumulatif</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Kategori Skor</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Eligibility Gate</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Rekomendasi Sistem</th>
                        <th class="px-3 py-2.5 text-left font-semibold uppercase tracking-wider text-slate-500">Keputusan</th>
                        <th class="px-3 py-2.5 text-right font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($recommendations as $rec)
                        @php
                            $checks = $rec->eligibility_checks_json ?? [];
                            $passedCount = collect($checks)->where('passed', true)->count();
                            $totalChecks = count($checks);
                        @endphp
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-3 py-3">
                                <a href="{{ route('employees.show', $rec->employee) }}" class="font-medium text-slate-900 hover:text-blue-700 block truncate max-w-[170px]">
                                    {{ $rec->employee->full_name }}
                                </a>
                                <p class="text-[11px] font-mono text-slate-500">
                                    {{ $rec->employee->employee_code }} · {{ $rec->tenure_months }} bln
                                </p>
                            </td>

                            <td class="px-2 py-3 text-right font-mono font-semibold tabular-nums text-slate-900">
                                {{ $rec->formattedCumulativeScore() ?? '—' }}
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $rec->score_category->badgeClasses() }}">
                                    {{ $rec->score_category->shortLabel() }}
                                </span>
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex items-center gap-1 font-mono text-[11px] font-semibold {{ $rec->eligibility_passed ? 'text-emerald-700' : 'text-amber-700' }}">
                                    {{ $rec->eligibility_passed ? '✓ LULUS' : '✕ GAGAL' }} ({{ $passedCount }}/{{ $totalChecks }})
                                </span>
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $rec->system_recommendation->badgeClasses() }}">
                                    {{ $rec->system_recommendation->shortLabel() }}
                                </span>
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-medium ring-1 ring-inset {{ $rec->management_decision->badgeClasses() }}">
                                    {{ $rec->management_decision->shortLabel() }}
                                </span>
                            </td>

                            <td class="px-3 py-3 text-right whitespace-nowrap">
                                <div class="inline-flex items-center gap-1.5">
                                    <button type="button" wire:click="openDetail({{ $rec->id }})" class="rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer">
                                        Gate
                                    </button>
                                    @can('kartap.decide')
                                        <button type="button" wire:click="openDecisionModal({{ $rec->id }})" class="rounded-md border border-blue-200 bg-blue-50 px-2 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer">
                                            Putuskan
                                        </button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="px-4 py-10 text-center text-sm text-slate-500">Tidak ada kandidat sesuai filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- DRAWER: Separate Eligibility Gate Breakdown -->
    @if ($detailRec)
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Inspeksi Eligibility Gate &amp; Kategori Skor</h3>
                        <p class="text-xs text-slate-500">{{ $detailRec->employee->full_name }} ({{ $detailRec->employee->employee_code }}) · {{ $detailRec->period->code }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-xs">
                    <div class="rounded-xl border {{ $detailRec->eligibility_passed ? 'border-emerald-200 bg-emerald-50/40' : 'border-amber-200 bg-amber-50/50' }} p-4 flex items-center justify-between gap-4">
                        <div>
                            <p class="font-semibold text-slate-900">{{ $detailRec->system_recommendation->label() }}</p>
                            <p class="mt-1 text-slate-600">Kategori Skor: <strong>{{ $detailRec->score_category->label() }}</strong> · {{ $detailRec->years_evaluated }} tahun data</p>
                        </div>
                        <p class="text-3xl font-bold font-mono tabular-nums text-slate-900">{{ $detailRec->formattedCumulativeScore() ?? '—' }}</p>
                    </div>

                    <div class="space-y-2.5">
                        <h4 class="font-semibold uppercase tracking-wider text-slate-500">6 Pemeriksaan Eligibility Gate (Terpisah dari Skor)</h4>
                        @foreach ($detailRec->eligibility_checks_json as $chk)
                            <div class="rounded-lg border {{ $chk['passed'] ? 'border-emerald-200 bg-emerald-50/20' : 'border-red-200 bg-red-50/30' }} p-3 flex items-start justify-between gap-3">
                                <div>
                                    <p class="font-semibold text-slate-900">{{ $chk['label'] }}</p>
                                    <p class="mt-0.5 text-slate-600">{{ $chk['detail'] }}</p>
                                </div>
                                <span class="shrink-0 inline-flex rounded-full px-2 py-0.5 text-[10px] font-semibold {{ $chk['passed'] ? 'bg-emerald-100 text-emerald-800' : 'bg-red-100 text-red-800' }}">
                                    {{ $chk['passed'] ? 'LULUS' : 'GAGAL' }}
                                </span>
                            </div>
                        @endforeach
                    </div>

                    @if ($detailRec->management_decision !== \App\Modules\PermanentEmployment\Enums\ManagementDecision::PENDING)
                        <div class="rounded-lg bg-slate-50 border border-slate-200 p-4 space-y-1.5">
                            <h4 class="font-semibold uppercase tracking-wider text-slate-500">Keputusan Resmi Manajemen</h4>
                            <p class="font-semibold text-slate-900">{{ $detailRec->management_decision->label() }}</p>
                            @if ($detailRec->decree_number)
                                <p class="font-mono text-slate-700">No. SK: {{ $detailRec->decree_number }}</p>
                            @endif
                            <p class="text-slate-600">{{ $detailRec->decision_notes }}</p>
                            <p class="text-[11px] text-slate-400">Diputuskan oleh {{ $detailRec->decidedByUser?->name }} pada {{ $detailRec->decided_at?->format('d M Y H:i') }}</p>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Management Decision -->
    @if ($showDecisionModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showDecisionModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Keputusan Manajemen — Karyawan Tetap (PKWTT)</h3>
                        <p class="text-xs text-slate-500 mt-0.5">{{ $decidingSummary }}</p>
                    </div>
                    <button type="button" wire:click="$set('showDecisionModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="submitDecision" class="p-6 space-y-4">
                    @if (! $decidingIsDataComplete)
                        <div class="rounded-lg bg-amber-50 border border-amber-200 p-3 text-xs text-amber-900">
                            <strong>Perhatian:</strong> Data penilaian karyawan belum lengkap (PENDING ASSESSMENT). Persetujuan pengangkatan tetap (PKWTT) diblokir oleh sistem sampai 100% data wajib tersedia.
                        </div>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Keputusan Resmi Manajemen *</label>
                        <select wire:model.live="dec_decision" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="approved_permanent" @disabled(! $decidingIsDataComplete)>Disetujui — Angkat Karyawan Tetap (PKWTT)</option>
                            <option value="extend_contract">Perpanjang Kontrak (PKWT)</option>
                            <option value="deferred">Tunda Evaluasi</option>
                            <option value="rejected">Tidak Disetujui / Tidak Diperpanjang</option>
                        </select>
                        @error('management_decision') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    @if ($dec_decision === 'approved_permanent')
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nomor SK Pengangkatan Tetap (PKWTT)</label>
                            <input type="text" wire:model="dec_decree_number" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                        <label class="inline-flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                            <input type="checkbox" wire:model="dec_execute_conversion" class="rounded border-slate-300">
                            <span>Otomatis konversi status karyawan &amp; terbitkan kontrak PKWTT ke histori kepegawaian</span>
                        </label>
                    @endif

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan &amp; Dasar Keputusan Manajemen (Wajib Audit) *</label>
                        <textarea wire:model="dec_notes" rows="3" placeholder="Tuliskan dasar pertimbangan manajemen berdasarkan bukti data EPMS..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('dec_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showDecisionModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Keputusan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
