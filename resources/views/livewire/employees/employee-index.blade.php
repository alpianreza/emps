<div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
        <div class="min-w-0">
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Master Data Karyawan</h1>
            <p class="mt-1 text-sm text-slate-500">
                Kelola profil karyawan, departemen &amp; jabatan, kontrak PKWT/PKWTT, dan mutasi jabatan yang terintegrasi dengan histori KPI.
            </p>
        </div>
        @can('employees.create')
            <div class="flex flex-wrap sm:flex-nowrap items-center gap-2 shrink-0 self-start lg:self-center">
                <button
                    type="button"
                    wire:click="openMasterlistImportModal"
                    class="inline-flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3.5 py-2 text-xs font-medium text-emerald-800 hover:bg-emerald-100 transition cursor-pointer whitespace-nowrap"
                >
                    <x-lucide-file-spreadsheet class="w-4 h-4 shrink-0" />
                    <span>Impor Masterlist Excel</span>
                </button>
                <button
                    type="button"
                    wire:click="openCreateModal"
                    class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-medium text-white hover:bg-slate-800 transition cursor-pointer whitespace-nowrap"
                >
                    <x-lucide-user-plus class="w-4 h-4 shrink-0" />
                    <span>Tambah Karyawan</span>
                </button>
            </div>
        @endcan
    </div>

    <!-- Search & Filters -->
    <div class="bg-white rounded-xl border border-slate-200/90 p-4 space-y-3">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3">
            <div class="lg:col-span-5 flex items-center rounded-lg border border-slate-300 bg-white px-3 focus-within:border-slate-900 focus-within:ring-2 focus-within:ring-slate-900/10">
                <x-lucide-search class="w-4 h-4 text-slate-400 shrink-0 mr-2" />
                <input
                    type="text"
                    wire:model.live.debounce.300ms="search"
                    placeholder="Cari NIK, No. KTP, nama, atau email..."
                    class="w-full py-2 text-sm bg-transparent border-0 focus:outline-none focus:ring-0"
                >
            </div>

            <select wire:model.live="filterDepartmentId" class="lg:col-span-3 rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white text-slate-800 focus:border-slate-900 focus:outline-none">
                <option value="">Semua Departemen</option>
                @foreach ($departments as $dept)
                    <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                @endforeach
            </select>

            <select wire:model.live="filterEmploymentType" class="lg:col-span-2 rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white text-slate-800 focus:border-slate-900 focus:outline-none">
                <option value="">Tipe Kerja</option>
                @foreach ($employmentTypes as $type)
                    <option value="{{ $type->value }}">{{ $type->label() }}</option>
                @endforeach
            </select>

            <select wire:model.live="filterEmploymentStatus" class="lg:col-span-2 rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white text-slate-800 focus:border-slate-900 focus:outline-none">
                <option value="">{{ $showInactive ? 'Semua Status' : 'Aktif (Default)' }}</option>
                @foreach ($employmentStatuses as $st)
                    <option value="{{ $st->value }}">{{ $st->label() }}</option>
                @endforeach
            </select>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-3 pt-2 border-t border-slate-100 text-xs text-slate-500">
            <div class="flex flex-wrap items-center gap-2.5">
                <span>
                    Menampilkan <strong class="text-slate-800">{{ number_format($employees->total()) }}</strong>
                    {{ $showInactive || ($filterEmploymentStatus !== '' && ! in_array($filterEmploymentStatus, ['active', 'probation'], true)) ? 'karyawan (termasuk resign/nonaktif)' : 'karyawan aktif' }}
                </span>

                @if ($activePositionFilter)
                    <span class="inline-flex items-center gap-1 rounded-full bg-blue-50 px-2.5 py-0.5 text-[11px] font-medium text-blue-700 ring-1 ring-inset ring-blue-600/20">
                        Jabatan: {{ $activePositionFilter->name }}
                        <button type="button" wire:click="$set('filterPositionId', '')" class="hover:text-blue-900 cursor-pointer" aria-label="Hapus filter jabatan">
                            <x-lucide-x class="w-3 h-3" />
                        </button>
                    </span>
                @endif
            </div>

            <div class="flex flex-wrap items-center gap-4">
                <!-- Toggle: Show Resigned / Inactive Employees -->
                <label class="inline-flex items-center gap-2 cursor-pointer select-none">
                    <button
                        type="button"
                        role="switch"
                        aria-checked="{{ $showInactive ? 'true' : 'false' }}"
                        wire:click="$toggle('showInactive')"
                        class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors duration-150 focus:outline-none focus:ring-2 focus:ring-slate-900/20 cursor-pointer {{ $showInactive ? 'bg-slate-900' : 'bg-slate-200' }}"
                    >
                        <span class="inline-block h-3.5 w-3.5 transform rounded-full bg-white shadow transition-transform duration-150 {{ $showInactive ? 'translate-x-4.5' : 'translate-x-0.5' }}"></span>
                    </button>
                    <span class="font-medium {{ $showInactive ? 'text-slate-900' : 'text-slate-600' }}">Tampilkan Resign / Nonaktif</span>
                </label>

                @if ($search || $filterDepartmentId || $filterPositionId || $filterEmploymentType || $filterEmploymentStatus || $showInactive)
                    <button type="button" wire:click="resetFilters" class="inline-flex items-center gap-1 text-blue-700 hover:text-blue-800 font-medium cursor-pointer">
                        <x-lucide-rotate-ccw class="w-3.5 h-3.5" />
                        <span>Reset Filter</span>
                    </button>
                @endif
            </div>
        </div>
    </div>

    <!-- Employee Table -->
    <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <button type="button" wire:click="sort('full_name')" class="inline-flex items-center gap-1 hover:text-slate-800 cursor-pointer">
                                Karyawan
                                <x-lucide-arrow-up-down class="w-3 h-3" />
                            </button>
                        </th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Departemen &amp; Jabatan</th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Tipe &amp; Kontrak</th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">
                            <button type="button" wire:click="sort('join_date')" class="inline-flex items-center gap-1 hover:text-slate-800 cursor-pointer">
                                Masa Kerja
                                <x-lucide-arrow-up-down class="w-3 h-3" />
                            </button>
                        </th>
                        <th class="px-3 py-3 text-left text-xs font-semibold uppercase tracking-wider text-slate-500">Status</th>
                        <th class="px-3 py-3 text-right text-xs font-semibold uppercase tracking-wider text-slate-500">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($employees as $emp)
                        <tr class="hover:bg-slate-50/70 transition">
                            <td class="px-3 py-3">
                                <div class="flex items-center gap-2.5">
                                    @if ($emp->photoUrl())
                                        <img src="{{ $emp->photoUrl() }}" alt="{{ $emp->full_name }}" class="h-8 w-8 rounded-full object-cover ring-1 ring-slate-200 shrink-0">
                                    @else
                                        <div class="h-8 w-8 rounded-full bg-slate-100 text-slate-700 font-semibold text-xs flex items-center justify-center ring-1 ring-slate-200 shrink-0">
                                            {{ $emp->initials() }}
                                        </div>
                                    @endif
                                    <div class="min-w-0">
                                        <a href="{{ route('employees.show', $emp) }}" class="font-medium text-slate-900 hover:text-blue-700 block truncate max-w-[180px]">
                                            {{ $emp->full_name }}
                                        </a>
                                        <p class="text-[11px] font-mono text-slate-500 tabular-nums">{{ $emp->employee_code }}</p>
                                    </div>
                                </div>
                            </td>

                            <td class="px-3 py-3">
                                <p class="font-medium text-slate-900 text-xs">{{ $emp->position->name }}</p>
                                <p class="text-xs text-slate-500 mt-0.5">{{ $emp->department->name }}</p>
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $emp->employment_type->badgeClasses() }}">
                                    {{ $emp->employment_type->label() }}
                                </span>
                                @if ($emp->contract_end)
                                    <p class="mt-0.5 text-[11px] text-slate-500 tabular-nums">
                                        s/d {{ $emp->contract_end->format('d M Y') }}
                                    </p>
                                @else
                                    <p class="mt-0.5 text-[11px] text-slate-400">Tetap</p>
                                @endif
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <p class="text-xs font-medium text-slate-800">{{ $emp->tenureDescription() }}</p>
                                <p class="text-[11px] text-slate-500 tabular-nums">{{ $emp->join_date->format('d M Y') }}</p>
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap">
                                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $emp->employment_status->badgeClasses() }}">
                                    {{ $emp->employment_status->label() }}
                                </span>
                            </td>

                            <td class="px-3 py-3 whitespace-nowrap text-right">
                                <div class="inline-flex items-center gap-1">
                                    <a
                                        href="{{ route('employees.show', $emp) }}"
                                        class="inline-flex items-center gap-1 rounded-md border border-slate-200 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100"
                                        title="Lihat Profil Lengkap"
                                    >
                                        <x-lucide-eye class="w-3.5 h-3.5" />
                                        <span>Profil</span>
                                    </a>

                                    @can('movements.create')
                                        <button
                                            type="button"
                                            wire:click="openMovementModal({{ $emp->id }})"
                                            class="inline-flex items-center gap-1 rounded-md border border-blue-200 bg-blue-50/60 px-2 py-1 text-xs font-medium text-blue-700 hover:bg-blue-100 cursor-pointer"
                                            title="Catat Mutasi / Perubahan Jabatan"
                                        >
                                            <x-lucide-git-branch class="w-3.5 h-3.5" />
                                            <span>Mutasi</span>
                                        </button>
                                    @endcan

                                    @can('employees.update')
                                        <button
                                            type="button"
                                            wire:click="openEditModal({{ $emp->id }})"
                                            class="inline-flex items-center rounded-md border border-slate-200 p-1 text-slate-600 hover:bg-slate-100 cursor-pointer"
                                            title="Edit Biodata"
                                        >
                                            <x-lucide-pencil class="w-3.5 h-3.5" />
                                        </button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-4 py-12 text-center text-sm text-slate-500">
                                Tidak ada data karyawan yang sesuai dengan kriteria pencarian.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($employees->hasPages())
            <div class="px-4 py-3 border-t border-slate-200 bg-slate-50/50">
                {{ $employees->links() }}
            </div>
        @endif
    </div>

    <!-- Modal: Create / Edit Employee Profile -->
    @if ($showFormModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showFormModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-3xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">
                            {{ $editingEmployeeId ? 'Perbarui Biodata Karyawan' : 'Registrasi Karyawan Baru' }}
                        </h3>
                        <p class="text-xs text-slate-500 mt-0.5">
                            {{ $editingEmployeeId ? 'Perubahan departemen, jabatan, atau status dilakukan lewat tombol Mutasi agar histori KPI tetap utuh.' : 'Penerimaan awal otomatis dicatat dalam Employment History & Kontrak Kerja.' }}
                        </p>
                    </div>
                    <button type="button" wire:click="$set('showFormModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer">
                        <x-lucide-x class="w-4 h-4" />
                    </button>
                </div>

                <form wire:submit="saveEmployee" class="p-6 space-y-5 max-h-[78vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">NIK Karyawan (ID Login) *</label>
                            <input type="text" wire:model="employee_code" placeholder="YHS12345" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase focus:border-blue-600 focus:outline-none">
                            @error('employee_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">NIK (KTP) *</label>
                            <input type="text" wire:model="nik" placeholder="321504xxxxxxxxxx" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono focus:border-blue-600 focus:outline-none">
                            @error('nik') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nama Lengkap *</label>
                            <input type="text" wire:model="full_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm focus:border-blue-600 focus:outline-none">
                            @error('full_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Kelamin *</label>
                            <select wire:model="gender" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="P">Perempuan (P)</option>
                                <option value="L">Laki-laki (L)</option>
                            </select>
                            @error('gender') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Masuk (Join Date) *</label>
                            <input type="date" wire:model="join_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('join_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    @if (! $editingEmployeeId)
                        <div class="pt-4 border-t border-slate-100">
                            <h4 class="text-xs font-semibold uppercase tracking-wider text-slate-500 mb-3">Departemen, Jabatan &amp; Kontrak Awal</h4>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Departemen *</label>
                                    <select wire:model.live="department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        <option value="">-- Pilih Departemen --</option>
                                        @foreach ($departments as $dept)
                                            <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('department_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Jabatan *</label>
                                    <select wire:model="position_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white" @disabled($department_id === '')>
                                        <option value="">-- Pilih Jabatan --</option>
                                        @foreach ($formPositions as $pos)
                                            <option value="{{ $pos->id }}">{{ $pos->name }}</option>
                                        @endforeach
                                    </select>
                                    @error('position_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Tipe Hubungan Kerja *</label>
                                    <select wire:model.live="employment_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        @foreach ($employmentTypes as $type)
                                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Status Kerja *</label>
                                    <select wire:model="employment_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        @foreach ($employmentStatuses as $st)
                                            <option value="{{ $st->value }}">{{ $st->label() }}</option>
                                        @endforeach
                                    </select>
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Mulai Kontrak</label>
                                    <input type="date" wire:model="contract_start" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                </div>

                                <div>
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Akhir Kontrak</label>
                                    <input type="date" wire:model="contract_end" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" @disabled($employment_type === 'pkwtt')>
                                    @error('contract_end') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                                </div>

                                <div class="sm:col-span-2">
                                    <label class="block text-xs font-medium text-slate-700 mb-1">Atasan Langsung</label>
                                    <select wire:model="supervisor_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                        <option value="">-- Tidak Ada --</option>
                                        @foreach ($supervisors as $sup)
                                            <option value="{{ $sup->id }}">{{ $sup->full_name }} ({{ $sup->employee_code }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                        </div>
                    @endif

                    <div class="pt-4 border-t border-slate-100 grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Email (Opsional — Pribadi / Perusahaan)</label>
                            <input type="email" wire:model="email" placeholder="Kosongkan jika hanya login NIK" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('email') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nomor Telepon</label>
                            <input type="text" wire:model="phone" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        </div>

                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Foto Karyawan (JPG/PNG, maks 2MB)</label>
                            <input type="file" wire:model="photo" accept="image/*" class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-2 file:text-xs file:font-medium file:text-slate-700 hover:file:bg-slate-200">
                            @error('photo') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Catatan</label>
                            <textarea wire:model="notes" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        </div>

                        @if (! $editingEmployeeId)
                            <div class="sm:col-span-2 rounded-lg bg-blue-50/70 border border-blue-200 px-3.5 py-2.5">
                                <label class="inline-flex items-center gap-2 text-xs font-medium text-blue-900 cursor-pointer">
                                    <input type="checkbox" wire:model="auto_provision_account" class="rounded border-blue-300 text-blue-600">
                                    <span>Otomatis buatkan akun login NIK (mis. YHS12345), generate password acak, dan kirim ke email karyawan</span>
                                </label>
                            </div>
                        @endif

                        @if ($editingEmployeeId)
                            <div class="sm:col-span-2">
                                <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Pembaruan Data (Wajib untuk Audit Trail) *</label>
                                <input type="text" wire:model="update_reason" placeholder="Contoh: Koreksi ejaan nama sesuai KTP terbaru" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                                @error('update_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                            </div>
                        @endif
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex items-center justify-end gap-2.5">
                        <button type="button" wire:click="$set('showFormModal', false)" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">
                            Batal
                        </button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">
                            {{ $editingEmployeeId ? 'Simpan Pembaruan' : 'Simpan Karyawan' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- Modal: Record Immutable Movement -->
    @if ($showMovementModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showMovementModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-2xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Catat Mutasi / Perubahan Jabatan</h3>
                        <p class="text-xs text-slate-500 mt-0.5">{{ $movementEmployeeLabel }} — Histori sebelumnya akan ditutup otomatis tanpa dihapus.</p>
                    </div>
                    <button type="button" wire:click="$set('showMovementModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer">
                        <x-lucide-x class="w-4 h-4" />
                    </button>
                </div>

                <form wire:submit="saveMovement" class="p-6 space-y-4 max-h-[78vh] overflow-y-auto">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jenis Pergerakan *</label>
                            <select wire:model="movement_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($movementTypes as $mt)
                                    <option value="{{ $mt->value }}">{{ $mt->label() }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tanggal Efektif *</label>
                            <input type="date" wire:model="effective_date" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                            @error('effective_date') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Departemen Tujuan *</label>
                            <select wire:model.live="to_department_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Departemen --</option>
                                @foreach ($departments as $dept)
                                    <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                                @endforeach
                            </select>
                            @error('to_department_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Jabatan Tujuan *</label>
                            <select wire:model="to_position_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Pilih Jabatan --</option>
                                @foreach ($movementPositions as $pos)
                                    <option value="{{ $pos->id }}">{{ $pos->name }}</option>
                                @endforeach
                            </select>
                            @error('to_position_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Tipe Hubungan Kerja *</label>
                            <select wire:model="to_employment_type" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($employmentTypes as $type)
                                    <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Status Kerja *</label>
                            <select wire:model="to_employment_status" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                @foreach ($employmentStatuses as $st)
                                    <option value="{{ $st->value }}">{{ $st->label() }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Atasan Langsung Baru</label>
                            <select wire:model="to_supervisor_id" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white">
                                <option value="">-- Tidak Ada --</option>
                                @foreach ($supervisors as $sup)
                                    @if ($sup->id !== $movementEmployeeId)
                                        <option value="{{ $sup->id }}">{{ $sup->full_name }} ({{ $sup->employee_code }})</option>
                                    @endif
                                @endforeach
                            </select>
                            @error('to_supervisor_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-slate-700 mb-1">Nomor SK / Dokumen Resmi</label>
                            <input type="text" wire:model="decree_number" placeholder="SK-MUT-2026-015" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        </div>

                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Resmi Mutasi / Perubahan *</label>
                            <textarea wire:model="movement_reason" rows="3" placeholder="Jelaskan dasar operasional atau hasil evaluasi yang mendasari perubahan..." class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                            @error('movement_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                    </div>

                    <div class="pt-4 border-t border-slate-200 flex items-center justify-end gap-2.5">
                        <button type="button" wire:click="$set('showMovementModal', false)" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">
                            Batal
                        </button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">
                            Simpan Histori Mutasi
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <!-- MODAL: Import Masterlist Excel (.xls / .xlsx) -->
    @if ($showMasterlistImportModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showMasterlistImportModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-xl overflow-hidden my-8">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Impor Masterlist Karyawan Excel (.xls / .xlsx)</h3>
                        <p class="text-xs text-slate-500 mt-0.5">Format Masterlist HRD PT YoungHyun Star (sheet <span class="font-mono">ALL</span>)</p>
                    </div>
                    <button type="button" wire:click="$set('showMasterlistImportModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer">
                        <x-lucide-x class="w-4 h-4" />
                    </button>
                </div>

                <form wire:submit="runMasterlistImport" class="p-6 space-y-4">
                    <div class="rounded-lg bg-slate-50 border border-slate-200 p-3.5 text-xs text-slate-600 space-y-1.5">
                        <p class="font-semibold text-slate-800">Pemetaan Otomatis &amp; Idempoten:</p>
                        <ul class="list-disc pl-4 space-y-0.5">
                            <li>Mendukung format Excel lama (<span class="font-mono">.xls</span>) maupun baru (<span class="font-mono">.xlsx</span>) hingga 20 MB.</li>
                            <li>Kolom otomatis dikenali: <span class="font-mono">NIK, Nama, Dept, Jabatan, Status, Duty kind, Tgl Masuk, JK, Tgl Keluar, Alasan Keluar, Habis Kontrak, No KTP, Kontak, Email</span>.</li>
                            <li>Otomatis membuat Line Sewing / Seksi &amp; Jabatan baru, memperbarui karyawan yang sudah ada tanpa duplikasi, dan mencatat hasil impor ke Jejak Audit.</li>
                        </ul>
                    </div>

                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1.5">Pilih Berkas Masterlist Excel *</label>
                        <input
                            type="file"
                            wire:model="masterlist_file"
                            accept=".xls,.xlsx"
                            class="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3.5 file:py-2 file:text-xs file:font-medium hover:file:bg-slate-200 cursor-pointer"
                        >
                        @error('masterlist_file') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        <div wire:loading wire:target="masterlist_file" class="mt-1.5 text-xs text-blue-700">
                            Mengunggah berkas ke server...
                        </div>
                    </div>

                    <label class="flex items-start gap-2.5 text-xs text-slate-700 cursor-pointer rounded-lg border border-slate-200 p-3">
                        <input type="checkbox" wire:model="import_include_exited" class="rounded border-slate-300 mt-0.5">
                        <span>
                            <strong class="text-slate-900">Sertakan seluruh karyawan historis (Keluar)</strong>
                            <span class="block text-slate-500 mt-0.5">Jika dicentang, seluruh baris aktif (Kerja) dan historis (Keluar) akan diimpor. Hapus centang untuk hanya mengimpor karyawan aktif (Kerja).</span>
                        </span>
                    </label>

                    @if ($masterlistImportResult)
                        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-xs space-y-2">
                            <p class="font-semibold text-emerald-900 flex items-center gap-1.5">
                                <x-lucide-check-circle-2 class="w-4 h-4 text-emerald-600" />
                                Impor Masterlist Berhasil Diproses
                            </p>
                            <div class="grid grid-cols-2 sm:grid-cols-3 gap-2 text-[11px] font-mono">
                                <div class="bg-white rounded-md border border-emerald-200 px-2.5 py-1.5">Dibaca: <strong>{{ number_format($masterlistImportResult['total_read']) }}</strong></div>
                                <div class="bg-white rounded-md border border-emerald-200 px-2.5 py-1.5">Baru: <strong class="text-emerald-700">{{ number_format($masterlistImportResult['created']) }}</strong></div>
                                <div class="bg-white rounded-md border border-emerald-200 px-2.5 py-1.5">Diperbarui: <strong class="text-blue-700">{{ number_format($masterlistImportResult['updated']) }}</strong></div>
                                <div class="bg-white rounded-md border border-emerald-200 px-2.5 py-1.5">Aktif Kerja: <strong>{{ number_format($masterlistImportResult['active_imported']) }}</strong></div>
                                <div class="bg-white rounded-md border border-emerald-200 px-2.5 py-1.5">Historis Keluar: <strong>{{ number_format($masterlistImportResult['exited_imported']) }}</strong></div>
                                <div class="bg-white rounded-md border border-emerald-200 px-2.5 py-1.5">Dilewati: <strong>{{ number_format($masterlistImportResult['skipped']) }}</strong></div>
                            </div>
                            @if (! empty($masterlistImportResult['errors']))
                                <div class="pt-1 text-red-700 space-y-0.5">
                                    @foreach (array_slice($masterlistImportResult['errors'], 0, 5) as $err)
                                        <p>• {{ $err }}</p>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif

                    <div class="pt-4 border-t border-slate-200 flex items-center justify-end gap-2.5">
                        <button type="button" wire:click="$set('showMasterlistImportModal', false)" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 cursor-pointer">
                            Tutup
                        </button>
                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="masterlist_file,runMasterlistImport"
                            class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 disabled:opacity-50 cursor-pointer"
                        >
                            <span wire:loading.remove wire:target="runMasterlistImport">Proses Impor Masterlist</span>
                            <span wire:loading wire:target="runMasterlistImport">Memproses data Excel...</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
