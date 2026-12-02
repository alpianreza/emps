<div class="space-y-6">
    <!-- Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Struktur Organisasi</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kelola daftar Departemen dan Jabatan resmi PT YoungHyun Star secara dinamis.
            </p>
        </div>

        @can('organization.manage')
            <div class="flex flex-wrap items-center gap-2 shrink-0">
                <button type="button" wire:click="openDeptModal()" class="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 transition cursor-pointer whitespace-nowrap">
                    <x-lucide-plus class="w-3.5 h-3.5" /> Tambah Departemen
                </button>
                <button type="button" wire:click="openPositionModal()" class="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3.5 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50 transition cursor-pointer whitespace-nowrap">
                    <x-lucide-plus class="w-3.5 h-3.5" /> Tambah Jabatan
                </button>
            </div>
        @endcan
    </div>

    <!-- Clean 3-Card Summary Strip -->
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
        <div class="bg-white rounded-xl border border-slate-200/90 p-5 flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-500">Departemen Aktif</p>
                <p class="mt-1.5 text-2xl font-semibold text-slate-900 tabular-nums">{{ number_format($stats['departments']) }}</p>
            </div>
            <div class="h-10 w-10 rounded-xl bg-slate-100 text-slate-700 flex items-center justify-center">
                <x-lucide-building-2 class="w-5 h-5" />
            </div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200/90 p-5 flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-500">Jabatan Aktif</p>
                <p class="mt-1.5 text-2xl font-semibold text-slate-900 tabular-nums">{{ number_format($stats['positions']) }}</p>
            </div>
            <div class="h-10 w-10 rounded-xl bg-blue-50 text-blue-700 flex items-center justify-center">
                <x-lucide-briefcase class="w-5 h-5" />
            </div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200/90 p-5 flex items-center justify-between">
            <div>
                <p class="text-xs font-medium text-slate-500">Total Karyawan Aktif</p>
                <p class="mt-1.5 text-2xl font-semibold text-emerald-700 tabular-nums">{{ number_format($stats['active_employees']) }}</p>
            </div>
            <div class="h-10 w-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center">
                <x-lucide-users class="w-5 h-5" />
            </div>
        </div>
    </div>

    <!-- Tabs & Search Toolbar -->
    <div class="bg-white rounded-xl border border-slate-200/90 p-4 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="inline-flex items-center rounded-lg bg-slate-100 p-1 self-start">
            @foreach ([
                'departments' => 'Departemen',
                'positions' => 'Jabatan',
            ] as $key => $label)
                <button
                    type="button"
                    wire:click="setTab('{{ $key }}')"
                    class="rounded-md px-4 py-1.5 text-xs font-medium whitespace-nowrap transition cursor-pointer {{ $activeTab === $key ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900' }}"
                >
                    {{ $label }}
                </button>
            @endforeach
        </div>

        <div class="flex flex-wrap items-center gap-2">
            @if ($activeTab === 'positions')
                <select wire:model.live="filterDepartmentId" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs bg-white text-slate-800">
                    <option value="">Semua Departemen</option>
                    @foreach ($allDepartments as $d)
                        <option value="{{ $d->id }}">{{ $d->name }}</option>
                    @endforeach
                </select>
            @endif
            <div class="flex items-center rounded-lg border border-slate-300 bg-white px-3 w-full sm:w-72">
                <x-lucide-search class="w-3.5 h-3.5 text-slate-400 mr-2 shrink-0" />
                <input type="text" wire:model.live.debounce.250ms="search" placeholder="Cari kode atau nama..." class="w-full py-1.5 text-xs bg-transparent border-0 focus:outline-none">
            </div>
        </div>
    </div>

    <!-- TAB 1: Departments Table -->
    @if ($activeTab === 'departments' || $activeTab === 'tree')
        <div class="bg-white rounded-xl border border-slate-200/90 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50/80">
                        <tr>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Kode</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Departemen</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Jabatan</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Karyawan Aktif</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($departments as $dept)
                            @php
                                $deptEmployeesUrl = route('employees.index', ['department' => $dept->id, 'status' => 'active']);
                            @endphp
                            <tr class="group hover:bg-blue-50/40 transition">
                                <td class="px-5 py-3.5 font-mono text-xs font-semibold text-slate-700 whitespace-nowrap">
                                    @can('employees.view-any')
                                        <a href="{{ $deptEmployeesUrl }}" class="hover:text-blue-700 transition">{{ $dept->code }}</a>
                                    @else
                                        {{ $dept->code }}
                                    @endcan
                                </td>
                                <td class="px-5 py-3.5">
                                    @can('employees.view-any')
                                        <a href="{{ $deptEmployeesUrl }}" class="block group/link">
                                            <div class="flex items-center gap-1.5">
                                                <span class="font-medium text-slate-900 group-hover/link:text-blue-700 transition">{{ $dept->name }}</span>
                                                <x-lucide-arrow-up-right class="w-3.5 h-3.5 text-slate-300 group-hover/link:text-blue-600 transition shrink-0" />
                                            </div>
                                            @if ($dept->description)
                                                <p class="text-xs text-slate-500 truncate max-w-md mt-0.5">{{ $dept->description }}</p>
                                            @endif
                                        </a>
                                    @else
                                        <p class="font-medium text-slate-900">{{ $dept->name }}</p>
                                        @if ($dept->description)
                                            <p class="text-xs text-slate-500 truncate max-w-md mt-0.5">{{ $dept->description }}</p>
                                        @endif
                                    @endcan
                                </td>
                                <td class="px-5 py-3.5 text-right text-xs font-mono text-slate-600 tabular-nums">{{ $dept->positions_count }}</td>
                                <td class="px-5 py-3.5 text-right text-xs font-mono font-semibold tabular-nums">
                                    @can('employees.view-any')
                                        <a
                                            href="{{ $deptEmployeesUrl }}"
                                            class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 transition {{ $dept->active_employees_count > 0 ? 'bg-blue-50 text-blue-700 hover:bg-blue-100' : 'text-slate-400 hover:text-slate-700' }}"
                                            title="Lihat daftar karyawan {{ $dept->name }}"
                                        >
                                            {{ number_format($dept->active_employees_count) }}
                                            @if ($dept->active_employees_count > 0)
                                                <x-lucide-chevron-right class="w-3 h-3" />
                                            @endif
                                        </a>
                                    @else
                                        <span class="text-slate-900">{{ number_format($dept->active_employees_count) }}</span>
                                    @endcan
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-medium {{ $dept->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">
                                        {{ $dept->is_active ? 'Aktif' : 'Nonaktif' }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 text-right space-x-2 whitespace-nowrap">
                                    @can('organization.manage')
                                        <button type="button" wire:click="openDeptModal({{ $dept->id }})" class="text-xs font-medium text-blue-700 hover:text-blue-800 cursor-pointer">Ubah</button>
                                        <button type="button" wire:click="toggleDepartment({{ $dept->id }})" class="text-xs font-medium text-slate-500 hover:text-slate-800 cursor-pointer">
                                            {{ $dept->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                                        </button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="px-5 py-10 text-center text-sm text-slate-500">Tidak ada departemen yang cocok.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- TAB 2: Positions Table -->
    @if ($activeTab === 'positions')
        <div class="bg-white rounded-xl border border-slate-200/90 overflow-hidden">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50/80">
                        <tr>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Kode</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Jabatan</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Departemen</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Keluarga KPI</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Karyawan Aktif</th>
                            <th class="px-5 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Status</th>
                            <th class="px-5 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($positions as $pos)
                            @php
                                $posEmployeesUrl = route('employees.index', ['department' => $pos->department_id, 'position' => $pos->id, 'status' => 'active']);
                                $posDeptUrl = route('employees.index', ['department' => $pos->department_id, 'status' => 'active']);
                            @endphp
                            <tr class="hover:bg-blue-50/40 transition">
                                <td class="px-5 py-3.5 font-mono text-xs text-slate-600 whitespace-nowrap">{{ $pos->code }}</td>
                                <td class="px-5 py-3.5">
                                    @can('employees.view-any')
                                        <a href="{{ $posEmployeesUrl }}" class="block group/link">
                                            <p class="font-medium text-slate-900 group-hover/link:text-blue-700 transition">{{ $pos->name }}</p>
                                            <p class="text-[11px] text-slate-400">Level {{ $pos->level }}</p>
                                        </a>
                                    @else
                                        <p class="font-medium text-slate-900">{{ $pos->name }}</p>
                                        <p class="text-[11px] text-slate-400">Level {{ $pos->level }}</p>
                                    @endcan
                                </td>
                                <td class="px-5 py-3.5 text-xs font-medium text-slate-700">
                                    @can('employees.view-any')
                                        <a href="{{ $posDeptUrl }}" class="hover:text-blue-700 transition">{{ $pos->department->name }}</a>
                                    @else
                                        {{ $pos->department->name }}
                                    @endcan
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-mono text-slate-700">{{ $pos->job_family }}</span>
                                </td>
                                <td class="px-5 py-3.5 text-right text-xs font-mono font-semibold tabular-nums">
                                    @can('employees.view-any')
                                        <a
                                            href="{{ $posEmployeesUrl }}"
                                            class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 transition {{ $pos->active_employees_count > 0 ? 'bg-blue-50 text-blue-700 hover:bg-blue-100' : 'text-slate-400 hover:text-slate-700' }}"
                                            title="Lihat karyawan jabatan {{ $pos->name }}"
                                        >
                                            {{ number_format($pos->active_employees_count) }}
                                            @if ($pos->active_employees_count > 0)
                                                <x-lucide-chevron-right class="w-3 h-3" />
                                            @endif
                                        </a>
                                    @else
                                        <span class="text-slate-900">{{ number_format($pos->active_employees_count) }}</span>
                                    @endcan
                                </td>
                                <td class="px-5 py-3.5">
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-[11px] font-medium {{ $pos->is_active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-500' }}">
                                        {{ $pos->is_active ? 'Aktif' : 'Nonaktif' }}
                                    </span>
                                </td>
                                <td class="px-5 py-3.5 text-right space-x-2 whitespace-nowrap">
                                    @can('organization.manage')
                                        <button type="button" wire:click="openPositionModal({{ $pos->id }})" class="text-xs font-medium text-blue-700 hover:text-blue-800 cursor-pointer">Ubah</button>
                                        <button type="button" wire:click="togglePosition({{ $pos->id }})" class="text-xs font-medium text-slate-500 hover:text-slate-800 cursor-pointer">
                                            {{ $pos->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                                        </button>
                                    @endcan
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-5 py-10 text-center text-sm text-slate-500">Tidak ada jabatan yang cocok.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    <!-- MODAL: Department -->
    @if ($showDeptModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showDeptModal', false)">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">{{ $editingDeptId ? 'Ubah Departemen' : 'Tambah Departemen Baru' }}</h3>
                    <button type="button" wire:click="$set('showDeptModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveDepartment" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Kode Departemen *</label>
                        <input type="text" wire:model="dept_code" placeholder="Contoh: SEC atau CUT" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                        @error('dept_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Nama Departemen *</label>
                        <input type="text" wire:model="dept_name" placeholder="Contoh: Security" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @error('dept_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Deskripsi</label>
                        <textarea wire:model="dept_description" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>
                    <div class="pt-3 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showDeptModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Position (Department -> Position directly, no Section) -->
    @if ($showPositionModal)
        <div class="fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showPositionModal', false)">
            <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h3 class="text-base font-semibold text-slate-900">{{ $editingPositionId ? 'Ubah Jabatan' : 'Tambah Jabatan Baru' }}</h3>
                    <button type="button" wire:click="$set('showPositionModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="savePosition" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Departemen *</label>
                        <select wire:model="pos_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                            <option value="">-- Pilih Departemen --</option>
                            @foreach ($allDepartments as $d)
                                <option value="{{ $d->id }}">{{ $d->name }}</option>
                            @endforeach
                        </select>
                        @error('pos_department_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Kode Jabatan *</label>
                            <input type="text" wire:model="pos_code" placeholder="POS-SEC-OP" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                            @error('pos_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Level (1–5) *</label>
                            <input type="number" min="1" max="10" wire:model="pos_level" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Jabatan *</label>
                            <input type="text" wire:model="pos_name" placeholder="Contoh: Chief Security" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('pos_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Keluarga KPI *</label>
                            <select wire:model="pos_job_family" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white font-mono">
                                @foreach ($jobFamilies as $jf)
                                    <option value="{{ $jf }}">{{ $jf }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Deskripsi</label>
                        <textarea wire:model="pos_description" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                    </div>
                    <div class="pt-3 border-t border-slate-200 flex justify-end gap-2">
                        <button type="button" wire:click="$set('showPositionModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-xs font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-xs font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
