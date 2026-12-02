<div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Koreksi Data Sumber &amp; Persetujuan Berjenjang</h1>
            <p class="mt-1 text-sm text-slate-500">
                Anti-manipulasi EPMS: Skor akhir tidak pernah boleh diedit langsung. Seluruh koreksi wajib menyertai bukti SHA-256 dan persetujuan 2 tahap (HRD Manager → Manajemen).
            </p>
        </div>
        @can('corrections.submit')
            <button
                type="button"
                wire:click="openSubmitModal"
                class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-xs font-medium text-white hover:bg-slate-800 transition cursor-pointer self-start sm:self-auto"
            >
                <x-lucide-file-plus-2 class="w-4 h-4" />
                <span>Ajukan Permintaan Koreksi</span>
            </button>
        @endcan
    </div>

    <!-- KPI Strip -->
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Menunggu Tahap 1 (HRD Manager)</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-amber-700 tabular-nums">{{ $stats['pending_l1'] }}</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Menunggu Tahap 2 (Manajemen)</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-blue-700 tabular-nums">{{ $stats['pending_l2'] }}</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Disetujui &amp; Rekalkulasi</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-emerald-700 tabular-nums">{{ $stats['approved_applied'] }}</p>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
            <p class="text-xs text-slate-500">Ditolak</p>
            <p class="mt-1 text-2xl font-semibold font-mono text-red-700 tabular-nums">{{ $stats['rejected'] }}</p>
        </div>
    </div>

    <!-- Filters -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 flex flex-col sm:flex-row gap-3">
        <input
            type="text"
            wire:model.live.debounce.300ms="search"
            placeholder="Cari nomor koreksi (COR-...), NIK, atau nama karyawan..."
            class="flex-1 rounded-lg border border-slate-300 px-3 py-2 text-sm"
        >
        <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm sm:w-64">
            <option value="">Semua Status</option>
            @foreach ($statuses as $st)
                <option value="{{ $st->value }}">{{ $st->shortLabel() }}</option>
            @endforeach
        </select>
    </div>

    <!-- Requests Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">No. Permintaan</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Karyawan &amp; Periode</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Target Sumber &amp; Usulan</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Bukti SHA-256</th>
                        <th class="px-4 py-3 text-left font-semibold text-slate-600">Alur Persetujuan</th>
                        <th class="px-4 py-3 text-right font-semibold text-slate-600">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($requests as $req)
                        <tr class="hover:bg-slate-50/70">
                            <td class="px-4 py-3.5 align-top">
                                <p class="font-mono font-semibold text-slate-900">{{ $req->request_number }}</p>
                                <p class="text-[11px] text-slate-500 mt-0.5">{{ $req->created_at->format('d M Y, H:i') }}</p>
                                <p class="text-[11px] text-slate-400">Oleh: {{ $req->requester?->name }}</p>
                            </td>
                            <td class="px-4 py-3.5 align-top">
                                <p class="font-medium text-slate-900">{{ $req->employee->full_name }}</p>
                                <p class="text-[11px] text-slate-500 font-mono">{{ $req->employee->employee_code }} · {{ $req->period?->code ?? 'Tanpa Periode' }}</p>
                            </td>
                            <td class="px-4 py-3.5 align-top max-w-xs">
                                <p class="font-medium text-slate-800">{{ $req->targetTableLabel() }} <span class="font-mono text-slate-500">#{{ $req->target_record_id }}</span></p>
                                <p class="mt-1 font-mono text-[11px] text-blue-800 bg-blue-50/70 rounded px-2 py-0.5 inline-block">
                                    @foreach ($req->proposed_changes as $k => $v)
                                        {{ $k }} = {{ is_bool($v) ? ($v ? 'true' : 'false') : $v }}@if (! $loop->last), @endif
                                    @endforeach
                                </p>
                                <p class="mt-1 text-[11px] text-slate-500 line-clamp-2">{{ $req->reason }}</p>
                            </td>
                            <td class="px-4 py-3.5 align-top">
                                @foreach ($req->evidenceAttachments as $att)
                                    <a href="{{ route('governance.evidence.download', $att) }}" class="inline-flex items-center gap-1 text-blue-700 hover:text-blue-800 font-medium">
                                        <x-lucide-paperclip class="w-3.5 h-3.5" /> {{ \Illuminate\Support\Str::limit($att->original_filename, 20) }}
                                    </a>
                                    <p class="font-mono text-[10px] text-slate-400 mt-0.5">{{ substr($att->sha256_hash, 0, 14) }}…</p>
                                @endforeach
                            </td>
                            <td class="px-4 py-3.5 align-top space-y-1">
                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $req->status->badgeClasses() }}">
                                    {{ $req->status->shortLabel() }}
                                </span>
                                @if ($req->recalculated_snapshot_hash)
                                    <p class="font-mono text-[10px] text-emerald-700">Snapshot baru: {{ substr($req->recalculated_snapshot_hash, 0, 12) }}…</p>
                                @endif
                            </td>
                            <td class="px-4 py-3.5 align-top text-right">
                                <button
                                    type="button"
                                    wire:click="openReviewModal({{ $req->id }})"
                                    class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-2.5 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                >
                                    <x-lucide-eye class="w-3.5 h-3.5" />
                                    <span>{{ in_array($req->status->value, ['pending_l1', 'pending_l2'], true) && auth()->user()?->can('corrections.approve') ? 'Tinjau / Setujui' : 'Detail' }}</span>
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">
                                Belum ada permintaan koreksi data sumber tercatat.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <!-- MODAL: Submit Correction Request -->
    @if ($showSubmitModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showSubmitModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Ajukan Permintaan Koreksi Transaksi Sumber</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Wajib melampirkan bukti pendukung (PDF/JPG/PNG) yang akan di-hash SHA-256 secara permanen.</p>
                    </div>
                    <button type="button" wire:click="$set('showSubmitModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <form wire:submit="submitCorrection" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Karyawan *</label>
                            <select wire:model.live="employee_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white" @disabled(! auth()->user()?->can('corrections.view-any'))>
                                <option value="">-- Pilih Karyawan --</option>
                                @foreach ($employees as $emp)
                                    <option value="{{ $emp->id }}">{{ $emp->employee_code }} — {{ $emp->full_name }}</option>
                                @endforeach
                            </select>
                            @error('employee_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Periode Penilaian (Untuk Rekalkulasi)</label>
                            <select wire:model="assessment_period_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Tanpa Rekalkulasi Periode --</option>
                                @foreach ($periods as $p)
                                    <option value="{{ $p->id }}">{{ $p->code }} — {{ $p->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tabel Transaksi Sumber *</label>
                            <select wire:model.live="target_table" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="attendance_records">Absensi HRD (attendance_records)</option>
                                <option value="production_records">Output Produksi SMV (production_records)</option>
                                <option value="qc_inspections">Inspeksi QC (qc_inspections)</option>
                                <option value="safety_violations">Pelanggaran K3 (safety_violations)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Transaksi Sumber yang Dikoreksi *</label>
                            <select wire:model="target_record_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Catatan Transaksi --</option>
                                @foreach ($sourceRecords as $sr)
                                    <option value="{{ $sr['id'] }}">{{ $sr['label'] }}</option>
                                @endforeach
                            </select>
                            @error('target_record_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kolom Sumber *</label>
                            <select wire:model="proposed_field" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white font-mono">
                                @foreach ($allowedFields as $fld)
                                    <option value="{{ $fld }}">{{ $fld }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nilai Usulan Baru *</label>
                            <input type="text" wire:model="proposed_value" placeholder="Contoh: 0 atau 120 atau present" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                            @error('proposed_value') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Alasan &amp; Dasar Koreksi (Min. 10 Karakter) *</label>
                        <textarea wire:model="reason" rows="3" placeholder="Jelaskan kesalahan pencatatan awal dan rujukan bukti lapangan..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Unggah Bukti Pendukung (PDF/JPG/PNG, maks 5MB) *</label>
                        <input type="file" wire:model="evidence_file" accept=".pdf,image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium">
                        @error('evidence_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showSubmitModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Kirim ke Persetujuan Tahap 1</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Review / Approve Multi-Level Workflow -->
    @if ($showReviewModal && $reviewingCorrection)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showReviewModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Detail &amp; Persetujuan Berjenjang — {{ $reviewingCorrection->request_number }}</h3>
                        <p class="text-xs text-slate-500">{{ $reviewingCorrection->employee->full_name }} ({{ $reviewingCorrection->employee->employee_code }})</p>
                    </div>
                    <button type="button" wire:click="$set('showReviewModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>

                <div class="p-6 space-y-5 max-h-[78vh] overflow-y-auto text-xs">
                    @error('approval')
                        <div class="rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-red-700 font-medium">{{ $message }}</div>
                    @enderror

                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-4 space-y-2">
                        <div class="flex justify-between">
                            <span class="text-slate-500">Target Transaksi</span>
                            <span class="font-mono font-semibold text-slate-900">{{ $reviewingCorrection->target_table }} #{{ $reviewingCorrection->target_record_id }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span class="text-slate-500">Usulan Perubahan</span>
                            <span class="font-mono text-blue-800 font-semibold">{{ json_encode($reviewingCorrection->proposed_changes) }}</span>
                        </div>
                        <div>
                            <span class="text-slate-500 block">Alasan Pengaju:</span>
                            <p class="mt-0.5 text-slate-800">{{ $reviewingCorrection->reason }}</p>
                        </div>
                    </div>

                    <!-- Evidence SHA-256 -->
                    <div>
                        <p class="font-semibold text-slate-700 mb-2">Lampiran Bukti Audit (SHA-256 Immutable)</p>
                        @foreach ($reviewingCorrection->evidenceAttachments as $att)
                            <div class="rounded-lg border border-slate-200 p-3 flex items-center justify-between gap-3">
                                <div class="min-w-0">
                                    <p class="font-medium text-slate-900 truncate">{{ $att->original_filename }} ({{ $att->humanFileSize() }})</p>
                                    <p class="font-mono text-[10px] text-slate-500 truncate">SHA-256: {{ $att->sha256_hash }}</p>
                                </div>
                                <a href="{{ route('governance.evidence.download', $att) }}" class="rounded-lg border border-slate-200 px-3 py-1.5 font-medium text-blue-700 hover:bg-blue-50 shrink-0">
                                    Unduh Bukti
                                </a>
                            </div>
                        @endforeach
                    </div>

                    <!-- 2-Step Approval Timeline -->
                    <div>
                        <p class="font-semibold text-slate-700 mb-2">Tahapan Persetujuan Berjenjang</p>
                        <div class="space-y-2">
                            @foreach ($reviewingCorrection->approvalSteps as $step)
                                <div class="rounded-lg border border-slate-200 p-3 flex items-center justify-between gap-3">
                                    <div>
                                        <p class="font-semibold text-slate-900">Tahap {{ $step->step_order }} — {{ $step->required_role }}</p>
                                        @if ($step->approver)
                                            <p class="text-[11px] text-slate-500">Oleh {{ $step->approver->name }} pada {{ $step->acted_at?->format('d M Y, H:i') }} — "{{ $step->notes }}"</p>
                                        @endif
                                    </div>
                                    <span class="inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $step->status->badgeClasses() }}">
                                        {{ $step->status->label() }}
                                    </span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    @if (in_array($reviewingCorrection->status->value, ['pending_l1', 'pending_l2'], true) && auth()->user()?->can('corrections.approve'))
                        <div class="pt-3 border-t border-slate-200 space-y-3">
                            <div>
                                <label class="block text-xs font-medium text-slate-700 mb-1">Catatan Keputusan Persetujuan / Penolakan *</label>
                                <textarea wire:model="review_notes" rows="2" placeholder="Masukkan dasar verifikasi bukti..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                                @error('review_notes') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex justify-end gap-2">
                                <button type="button" wire:click="rejectStep" class="rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-xs font-medium text-red-700 hover:bg-red-100 cursor-pointer">
                                    Tolak Permintaan
                                </button>
                                <button type="button" wire:click="approveStep" class="rounded-lg bg-emerald-700 px-4 py-2 text-xs font-medium text-white hover:bg-emerald-800 cursor-pointer">
                                    {{ $reviewingCorrection->status->value === 'pending_l2' ? 'Setujui Final & Rekalkulasi Otomatis' : 'Setujui Tahap 1 (Teruskan ke Manajemen)' }}
                                </button>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endif
</div>
