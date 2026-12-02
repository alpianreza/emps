<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Jejak Audit (Audit Trail)</h1>
            <p class="mt-1 text-sm text-slate-500">
                Seluruh transaksi, perubahan profil, mutasi jabatan, dan akses dicatat permanen dan tidak dapat diubah atau dihapus.
            </p>
        </div>
        <div class="inline-flex items-center gap-1.5 rounded-lg bg-emerald-50 px-3 py-1.5 text-xs font-medium text-emerald-700 ring-1 ring-inset ring-emerald-600/20 self-start">
            <x-lucide-shield-check class="w-3.5 h-3.5" />
            <span>Immutable Append-Only Ledger</span>
        </div>
    </div>

    <!-- Filters -->
    <div class="bg-white rounded-xl border border-slate-200 p-4 flex flex-col sm:flex-row gap-3">
        <div class="flex-1 flex items-center rounded-lg border border-slate-300 bg-white px-3 focus-within:border-blue-600 focus-within:ring-2 focus-within:ring-blue-600/15">
            <x-lucide-search class="w-4 h-4 text-slate-400 shrink-0 mr-2" />
            <input
                type="text"
                wire:model.live.debounce.300ms="search"
                placeholder="Cari pengguna, aksi, alasan, entitas, atau nomor referensi..."
                class="w-full py-2 text-sm bg-transparent border-0 focus:outline-none focus:ring-0"
            >
        </div>
        <select wire:model.live="actionFilter" class="rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white focus:border-blue-600 focus:outline-none">
            <option value="">Semua Aksi</option>
            @foreach ($actions as $act)
                <option value="{{ $act }}">{{ $act }}</option>
            @endforeach
        </select>
    </div>

    <!-- Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Waktu</th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Pengguna</th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Entitas</th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Alasan</th>
                        <th class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Detail</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($logs as $log)
                        <tr class="hover:bg-slate-50/60">
                            <td class="px-3 py-2.5 whitespace-nowrap text-xs text-slate-700 tabular-nums">
                                {{ $log->created_at?->format('d M Y, H:i') }}
                            </td>
                            <td class="px-3 py-2.5">
                                <p class="text-xs font-medium text-slate-900 truncate max-w-[160px]">{{ $log->user?->name ?? 'Sistem' }}</p>
                                <p class="text-[11px] text-slate-500">{{ $log->ip_address ?? '-' }}</p>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap">
                                <span class="inline-flex items-center rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-mono font-medium text-slate-700">
                                    {{ $log->action }}
                                </span>
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap text-xs text-slate-600">
                                {{ $log->shortAuditableType() }}
                                @if ($log->auditable_id)
                                    <span class="font-mono text-slate-400">#{{ $log->auditable_id }}</span>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 text-xs text-slate-600 max-w-[200px]">
                                <p class="truncate">{{ $log->reason ?? '-' }}</p>
                                @if ($log->approval_reference)
                                    <p class="font-mono text-[11px] text-slate-400 truncate">Ref: {{ $log->approval_reference }}</p>
                                @endif
                            </td>
                            <td class="px-3 py-2.5 whitespace-nowrap text-right">
                                <button
                                    type="button"
                                    wire:click="openDetail({{ $log->id }})"
                                    class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                >
                                    <x-lucide-eye class="w-3.5 h-3.5" />
                                    <span>Periksa</span>
                                </button>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">
                                Belum ada catatan jejak audit yang cocok.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($logs->hasPages())
            <div class="px-4 py-3 border-t border-slate-200 bg-slate-50/50">
                {{ $logs->links() }}
            </div>
        @endif
    </div>

    <!-- Detail Drawer -->
    @if ($selectedLog)
        <div class="fixed inset-0 z-50 flex justify-end bg-slate-900/40" wire:click.self="closeDetail">
            <div class="w-full max-w-xl bg-white h-full shadow-2xl border-l border-slate-200 flex flex-col overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Detail Jejak Audit #{{ $selectedLog->id }}</h3>
                        <p class="text-xs text-slate-500">{{ $selectedLog->created_at?->format('d M Y, H:i:s') }}</p>
                    </div>
                    <button type="button" wire:click="closeDetail" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer">
                        <x-lucide-x class="w-4 h-4" />
                    </button>
                </div>

                <div class="flex-1 overflow-y-auto p-6 space-y-5 text-sm">
                    <dl class="grid grid-cols-2 gap-4 text-xs">
                        <div class="p-3 rounded-lg bg-slate-50 border border-slate-100">
                            <dt class="text-slate-500">Pengguna</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $selectedLog->user?->name ?? 'Sistem' }}</dd>
                        </div>
                        <div class="p-3 rounded-lg bg-slate-50 border border-slate-100">
                            <dt class="text-slate-500">Aksi</dt>
                            <dd class="mt-1 font-mono font-medium text-slate-900">{{ $selectedLog->action }}</dd>
                        </div>
                        <div class="p-3 rounded-lg bg-slate-50 border border-slate-100">
                            <dt class="text-slate-500">Entitas</dt>
                            <dd class="mt-1 font-medium text-slate-900">{{ $selectedLog->shortAuditableType() }} #{{ $selectedLog->auditable_id ?? '-' }}</dd>
                        </div>
                        <div class="p-3 rounded-lg bg-slate-50 border border-slate-100">
                            <dt class="text-slate-500">IP / Referensi</dt>
                            <dd class="mt-1 font-mono text-slate-900">{{ $selectedLog->ip_address ?? '-' }} / {{ $selectedLog->approval_reference ?? '-' }}</dd>
                        </div>
                    </dl>

                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-1.5">Alasan</p>
                        <p class="text-sm text-slate-700 bg-slate-50 border border-slate-200 rounded-lg p-3">{{ $selectedLog->reason ?? '-' }}</p>
                    </div>

                    <div class="grid grid-cols-1 gap-4">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-1.5">Nilai Sebelumnya (Old Values)</p>
                            <pre class="text-xs font-mono bg-slate-900 text-slate-200 rounded-lg p-3.5 overflow-x-auto">{{ $selectedLog->old_values ? json_encode($selectedLog->old_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : 'null' }}</pre>
                        </div>
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-1.5">Nilai Baru (New Values)</p>
                            <pre class="text-xs font-mono bg-slate-900 text-emerald-300 rounded-lg p-3.5 overflow-x-auto">{{ $selectedLog->new_values ? json_encode($selectedLog->new_values, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) : 'null' }}</pre>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
