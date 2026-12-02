<div class="space-y-6">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Riwayat Mutasi &amp; Pergerakan Jabatan</h1>
            <p class="mt-1 text-sm text-slate-500">
                Ledger permanen (immutable) seluruh perpindahan departemen, bagian, jabatan, dan status kerja sebagai acuan KPI historis.
            </p>
        </div>
        <div class="inline-flex items-center gap-1.5 rounded-lg bg-slate-100 px-3 py-1.5 text-xs font-medium text-slate-700 self-start">
            <x-lucide-lock class="w-3.5 h-3.5 text-slate-500" />
            <span>Terproteksi Trigger PostgreSQL (Anti-Hapus)</span>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="bg-white rounded-xl border border-slate-200 p-4">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3">
            <div class="lg:col-span-2 relative">
                <x-lucide-search class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                <input
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Cari nama, ID karyawan, No. SK, alasan..."
                    class="w-full rounded-lg border border-slate-300 pl-9 pr-3 py-2 text-sm focus:border-blue-600 focus:outline-none focus:ring-2 focus:ring-blue-600/15"
                >
            </div>

            <select wire:model.live="movementType" class="rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white focus:border-blue-600 focus:outline-none">
                <option value="">Semua Jenis Pergerakan</option>
                @foreach ($movementTypes as $type)
                    <option value="{{ $type->value }}">{{ $type->label() }}</option>
                @endforeach
            </select>

            <select wire:model.live="departmentId" class="rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white focus:border-blue-600 focus:outline-none">
                <option value="">Semua Departemen</option>
                @foreach ($departments as $dept)
                    <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                @endforeach
            </select>

            <input type="date" wire:model.live="dateFrom" title="Efektif dari" class="rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white focus:border-blue-600 focus:outline-none">

            <div class="flex gap-2">
                <input type="date" wire:model.live="dateTo" title="Efektif sampai" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white focus:border-blue-600 focus:outline-none">
                @if ($search || $movementType || $departmentId || $dateFrom || $dateTo)
                    <button type="button" wire:click="resetFilters" class="px-3 py-2 rounded-lg border border-slate-300 text-xs font-medium text-slate-600 hover:bg-slate-50 cursor-pointer shrink-0">
                        Reset
                    </button>
                @endif
            </div>
        </div>
    </div>

    <!-- Movements Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Periode Berlaku</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Karyawan</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Jenis &amp; No. SK</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Penugasan Sebelumnya</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Penugasan Baru</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Alasan</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($movements as $mov)
                        <tr class="hover:bg-slate-50/60">
                            <td class="px-4 py-3.5 whitespace-nowrap">
                                <p class="font-medium text-slate-900 tabular-nums">{{ $mov->effective_date->format('d M Y') }}</p>
                                <p class="text-xs text-slate-500 tabular-nums">
                                    s/d {{ $mov->end_date ? $mov->end_date->format('d M Y') : 'Saat Ini (Aktif)' }}
                                </p>
                            </td>
                            <td class="px-4 py-3.5 whitespace-nowrap">
                                <a href="{{ route('employees.show', $mov->employee) }}" class="font-medium text-slate-900 hover:text-blue-700">
                                    {{ $mov->employee->full_name }}
                                </a>
                                <p class="text-xs font-mono text-slate-500">{{ $mov->employee->employee_code }}</p>
                            </td>
                            <td class="px-4 py-3.5 whitespace-nowrap">
                                <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium ring-1 ring-inset {{ $mov->movement_type->badgeClasses() }}">
                                    {{ $mov->movement_type->label() }}
                                </span>
                                @if ($mov->decree_number)
                                    <p class="mt-1 text-xs font-mono text-slate-500">{{ $mov->decree_number }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3.5 text-xs text-slate-600">
                                @if ($mov->fromPosition)
                                    <p class="font-medium text-slate-700">{{ $mov->fromPosition->name }}</p>
                                    <p>{{ $mov->fromDepartment?->name }}{{ $mov->fromSection ? ' / '.$mov->fromSection->name : '' }}</p>
                                @else
                                    <span class="text-slate-400 italic">Penerimaan Awal</span>
                                @endif
                            </td>
                            <td class="px-4 py-3.5 text-xs text-slate-700">
                                <p class="font-semibold text-slate-900">{{ $mov->toPosition->name }}</p>
                                <p>{{ $mov->toDepartment->name }}{{ $mov->toSection ? ' / '.$mov->toSection->name : '' }}</p>
                                <p class="text-[11px] text-slate-500 mt-0.5">{{ $mov->to_employment_type->label() }} · {{ $mov->to_employment_status->label() }}</p>
                            </td>
                            <td class="px-4 py-3.5 text-xs text-slate-600 max-w-xs">
                                <p class="line-clamp-2">{{ $mov->reason }}</p>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-10 text-center text-sm text-slate-500">
                                Tidak ada catatan histori mutasi yang sesuai dengan filter.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($movements->hasPages())
            <div class="px-4 py-3 border-t border-slate-200 bg-slate-50/50">
                {{ $movements->links() }}
            </div>
        @endif
    </div>
</div>
