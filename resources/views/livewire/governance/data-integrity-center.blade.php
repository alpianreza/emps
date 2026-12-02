<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Integritas Data, Rekonsiliasi &amp; Deteksi Anomali</h1>
            <p class="mt-1 text-sm text-slate-500">
                Pemindaian lintas modul (Absensi vs Produksi, Produksi vs QC, Lonjakan SMV/Skor) dan audit kriptografi SHA-256 seluruh Snapshot penilaian.
            </p>
        </div>
        <div class="flex flex-wrap items-center gap-2.5">
            <select wire:model.live="periodId" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-800">
                @foreach ($periods as $p)
                    <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }}</option>
                @endforeach
            </select>
            <button
                type="button"
                wire:click="runScan"
                class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-xs font-medium text-white hover:bg-slate-800 transition cursor-pointer"
            >
                <x-lucide-shield-alert class="w-4 h-4" />
                <span>Jalankan Pemindaian Rekonsiliasi &amp; SHA-256</span>
            </button>
        </div>
    </div>

    <!-- Snapshot Integrity Banner + KPI Strip -->
    <div class="grid grid-cols-1 md:grid-cols-5 gap-4">
        <div class="md:col-span-2 rounded-xl border {{ $snapshotHealth['corrupted'] === 0 ? 'border-emerald-200 bg-emerald-50/50' : 'border-red-200 bg-red-50/50' }} p-4 flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-600">Audit Kriptografi Snapshot SHA-256</p>
                <p class="mt-1 text-xl font-semibold font-mono {{ $snapshotHealth['corrupted'] === 0 ? 'text-emerald-800' : 'text-red-700' }} tabular-nums">
                    {{ $snapshotHealth['intact'] }} / {{ $snapshotHealth['total'] }} Utuh
                </p>
                <p class="text-[11px] text-slate-500 mt-0.5">
                    {{ $snapshotHealth['corrupted'] === 0 ? 'Nihil indikasi manipulasi basis data pada periode ini.' : $snapshotHealth['corrupted'].' snapshot gagal verifikasi hash!' }}
                </p>
            </div>
            <x-lucide-shield-check class="w-9 h-9 {{ $snapshotHealth['corrupted'] === 0 ? 'text-emerald-600' : 'text-red-600' }} shrink-0" />
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Anomali Terbuka</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-red-700 tabular-nums">{{ $stats['open'] }}</p>
            <p class="text-[11px] text-slate-500">{{ $stats['high_critical'] }} Tinggi / Kritis</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Sedang Diinvestigasi</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-amber-700 tabular-nums">{{ $stats['investigating'] }}</p>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Terselesaikan / Wajar</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-emerald-700 tabular-nums">{{ $stats['resolved'] }}</p>
        </div>
    </div>

    <!-- Filters -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 flex flex-wrap gap-3">
        <select wire:model.live="severityFilter" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs">
            <option value="">Semua Tingkat Keparahan</option>
            @foreach ($severities as $sev)
                <option value="{{ $sev->value }}">{{ $sev->label() }}</option>
            @endforeach
        </select>
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs">
            <option value="">Semua Status Penanganan</option>
            @foreach ($statuses as $st)
                <option value="{{ $st->value }}">{{ $st->label() }}</option>
            @endforeach
        </select>
    </div>

    <!-- Anomaly Alerts Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Keparahan &amp; Jenis Anomali</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Karyawan</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Ringkasan Temuan Rekonsiliasi</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Status</th>
                        <th class="px-4 py-3 text-right font-semibold text-slate-600">Tindak Lanjut</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($alerts as $alert)
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-4 py-3.5 align-top">
                                <span class="inline-flex rounded-full px-2 py-0.5 text-[10px] font-semibold ring-1 ring-inset {{ $alert->severity->badgeClasses() }}">
                                    {{ $alert->severity->label() }}
                                </span>
                                <p class="mt-1 font-medium text-slate-900">{{ $alert->anomaly_type->label() }}</p>
                            </td>
                            <td class="px-4 py-3.5 align-top">
                                <a href="{{ route('employees.show', $alert->employee) }}" class="font-medium text-slate-900 hover:text-blue-700">
                                    {{ $alert->employee->full_name }}
                                </a>
                                <p class="text-[11px] font-mono text-slate-500">{{ $alert->employee->employee_code }} · {{ $alert->employee->department->name }}</p>
                            </td>
                            <td class="px-4 py-3.5 align-top max-w-md">
                                <p class="text-slate-700">{{ $alert->summary }}</p>
                                @if ($alert->resolution_notes)
                                    <p class="mt-1 text-[11px] text-emerald-700">Catatan: {{ $alert->resolution_notes }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3.5 align-top">
                                <span class="inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $alert->status->badgeClasses() }}">
                                    {{ $alert->status->label() }}
                                </span>
                            </td>
                            <td class="px-4 py-3.5 align-top text-right">
                                @can('anomalies.resolve')
                                    <button
                                        type="button"
                                        wire:click="openResolveModal({{ $alert->id }})"
                                        class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                    >
                                        <x-lucide-check-square class="w-3.5 h-3.5" /> Tindak Lanjuti
                                    </button>
                                @else
                                    <span class="text-slate-400">Hanya Lihat</span>
                                @endcan
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">
                                Tidak ada anomali tercatat untuk filter ini. Klik tombol "Jalankan Pemindaian Rekonsiliasi &amp; SHA-256" untuk memeriksa periode terpilih.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- MODAL: Resolve / Update Anomaly Status -->
    @if ($showResolveModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showResolveModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">Tindak Lanjut Anomali Data</h3>
                    <button type="button" wire:click="$set('showResolveModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveResolution" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Status Penanganan *</label>
                        <select wire:model="new_status" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            <option value="investigating">Sedang Diinvestigasi</option>
                            <option value="resolved">Terselesaikan (Sudah Dikoreksi)</option>
                            <option value="dismissed">Dinyatakan Wajar (Dismissed)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Hasil Investigasi / Audit *</label>
                        <textarea wire:model="resolution_notes" rows="3" placeholder="Jelaskan hasil verifikasi lapangan atau rujukan nomor koreksi..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('resolution_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" wire:click="$set('showResolveModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Status</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
