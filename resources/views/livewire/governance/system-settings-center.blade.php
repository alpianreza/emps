<div class="space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Pengaturan Sistem &amp; Manajemen Akses RBAC</h1>
            <p class="mt-1 text-sm text-slate-500">
                Konfigurasi kebijakan resmi EPMS PT YoungHyun Star dan pengelolaan peran 11-level pengguna. Setiap perubahan dicatat ke Jejak Audit.
            </p>
        </div>
    </div>

    <!-- Tabs -->
    <div class="flex items-center gap-2 border-b border-slate-200 pb-3">
        <button
            type="button"
            wire:click="$set('activeTab', 'settings')"
            class="rounded-lg px-4 py-2 text-xs font-medium transition cursor-pointer {{ $activeTab === 'settings' ? 'bg-slate-900 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50' }}"
        >
            Kebijakan &amp; Parameter EPMS
        </button>
        @can('users.manage')
            <button
                type="button"
                wire:click="$set('activeTab', 'users')"
                class="rounded-lg px-4 py-2 text-xs font-medium transition cursor-pointer {{ $activeTab === 'users' ? 'bg-slate-900 text-white' : 'bg-white border border-slate-200 text-slate-700 hover:bg-slate-50' }}"
            >
                Manajemen Akun &amp; Peran ({{ $users->count() }})
            </button>
        @endcan
    </div>

    @if ($activeTab === 'settings')
        <form wire:submit="saveSettings" class="bg-white rounded-xl border border-slate-200 p-6 space-y-6 max-w-4xl">
            <!-- Identitas Perusahaan -->
            <div>
                <h2 class="text-sm font-semibold text-slate-900 pb-2 border-b border-slate-100">Identitas Perusahaan</h2>
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Nama Resmi Perusahaan *</label>
                        <input type="text" wire:model="company_name" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                        @error('company_name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Kode Perusahaan (NIK) *</label>
                        <input type="text" wire:model="company_code" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono uppercase">
                        @error('company_code') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Domain Email Resmi *</label>
                        <input type="text" wire:model="company_email_domain" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                        @error('company_email_domain') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>

            <!-- Bobot Historis Multi-Tahun -->
            <div>
                <div class="flex items-center justify-between pb-2 border-b border-slate-100">
                    <h2 class="text-sm font-semibold text-slate-900">Bobot Historis Multi-Tahun (Wajib Total 100%)</h2>
                    <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-mono font-semibold {{ $weightSum === 100 ? 'bg-emerald-50 text-emerald-700' : 'bg-red-50 text-red-700' }}">
                        Total: {{ $weightSum }}%
                    </span>
                </div>
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">12 Bulan Terakhir (%)</label>
                        <input type="number" wire:model.live="historical_weight_latest_12m" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">12 Bulan Sebelumnya (%)</label>
                        <input type="number" wire:model.live="historical_weight_prev_12m" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Periode Lebih Awal (%)</label>
                        <input type="number" wire:model.live="historical_weight_earlier" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                    </div>
                </div>
                @error('historical_weight_latest_12m') <p class="mt-2 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>

            <!-- Kebijakan Pengangkatan Karyawan Tetap (PKWTT) & Kontrak -->
            <div>
                <h2 class="text-sm font-semibold text-slate-900 pb-2 border-b border-slate-100">Kebijakan Pengangkatan Karyawan Tetap (PKWTT) &amp; Kontrak</h2>
                <div class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Masa Kerja Minimum Pengangkatan Tetap (Bulan)</label>
                        <input type="number" wire:model="min_tenure_months_for_permanent" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Ambang Peringatan Kontrak PKWT Berakhir (Hari)</label>
                        <input type="number" wire:model="contract_expiry_warning_days" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-mono">
                    </div>
                </div>
                <label class="mt-4 flex items-center gap-2.5 text-xs text-slate-700 cursor-pointer">
                    <input type="checkbox" wire:model="require_complete_data_for_permanent" class="rounded border-slate-300">
                    <span>Wajibkan kelengkapan 100% data sumber sebelum rekomendasi pengangkatan karyawan tetap (PKWTT) dapat disetujui</span>
                </label>
            </div>

            <!-- Mode Penilaian Produksi & QC (Saklar Modul SMV Reversibel) -->
            <div>
                <div class="flex items-center justify-between gap-2 pb-2 border-b border-slate-100">
                    <h2 class="text-sm font-semibold text-slate-900">Mode Penilaian Produksi &amp; Modul SMV</h2>
                    <span class="inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-semibold {{ $enable_smv_module ? 'bg-blue-50 text-blue-700' : 'bg-emerald-50 text-emerald-700' }}">
                        {{ $enable_smv_module ? 'Mode SMV Individual Aktif' : 'Mode Per-Line (Non-SMV) Aktif' }}
                    </span>
                </div>
                <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-2.5">
                    <label class="flex items-start gap-2.5 text-xs text-slate-800 cursor-pointer">
                        <input type="checkbox" wire:model.live="enable_smv_module" class="mt-0.5 rounded border-slate-300">
                        <span>
                            <strong class="font-semibold text-slate-900">Aktifkan Modul SMV (Standard Minute Value) &amp; Pencatatan Produksi per Operator</strong>
                            <span class="block text-[11px] text-slate-600 mt-1 leading-relaxed">
                                Jika <strong>nonaktif (direkomendasikan saat belum menerapkan SMV)</strong>, penilaian <strong>Produksi (25%) &amp; QC (20%)</strong> berjalan dalam <strong>Mode Per-Line Non-SMV</strong> (Target Line 45%, Produktivitas Manpower 35%, Konsistensi Target 20% + QC Endline per Line), ditarik ke tiap operator sesuai hari hadir di absensi HRD. Semua tabel &amp; histori SMV tetap tersimpan aman dan dapat diaktifkan kembali sewaktu-waktu.
                            </span>
                        </span>
                    </label>
                </div>
            </div>

            <!-- Alasan Audit -->
            <div class="pt-4 border-t border-slate-200 space-y-3">
                <div>
                    <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Perubahan Pengaturan (Wajib untuk Jejak Audit) *</label>
                    <input type="text" wire:model="settings_reason" placeholder="Contoh: Penyesuaian kebijakan SDM tahun 2026 berdasarkan SK Direksi" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                    @error('settings_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-end">
                    <button type="submit" class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-5 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">
                        <x-lucide-save class="w-4 h-4" />
                        <span>Simpan Pengaturan Sistem</span>
                    </button>
                </div>
            </div>
        </form>
    @endif

    @if ($activeTab === 'users')
        <div class="space-y-4">
            <div class="bg-white rounded-xl border border-slate-200 p-4">
                <input
                    type="text"
                    wire:model.live.debounce.300ms="userSearch"
                    placeholder="Cari nama pengguna, email @ptyhs.com, atau NIK..."
                    class="w-full sm:w-96 rounded-lg border border-slate-300 px-3 py-2 text-sm"
                >
            </div>

            <div class="bg-white rounded-xl border border-slate-200 overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-4 py-3 text-left font-semibold text-slate-600">Nama &amp; Email</th>
                                <th class="px-4 py-3 text-left font-semibold text-slate-600">NIK Login</th>
                                <th class="px-4 py-3 text-left font-semibold text-slate-600">Peran RBAC</th>
                                <th class="px-4 py-3 text-left font-semibold text-slate-600">Status Akun</th>
                                <th class="px-4 py-3 text-right font-semibold text-slate-600">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            @foreach ($users as $u)
                                <tr class="hover:bg-slate-50/70">
                                    <td class="px-4 py-3">
                                        <p class="font-medium text-slate-900">{{ $u->name }}</p>
                                        <p class="text-[11px] font-mono text-slate-500">{{ $u->email ?? '— (Login NIK saja)' }}</p>
                                    </td>
                                    <td class="px-4 py-3 font-mono text-slate-700">{{ $u->username ?? '—' }}</td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-full bg-slate-100 px-2.5 py-0.5 text-[11px] font-medium text-slate-700 ring-1 ring-inset ring-slate-200">
                                            {{ $u->primaryRoleName() }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex rounded-full px-2.5 py-0.5 text-[11px] font-medium ring-1 ring-inset {{ $u->is_active ? 'bg-emerald-50 text-emerald-700 ring-emerald-600/20' : 'bg-red-50 text-red-700 ring-red-600/20' }}">
                                            {{ $u->is_active ? 'Aktif' : 'Nonaktif' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        <button
                                            type="button"
                                            wire:click="openUserModal({{ $u->id }})"
                                            class="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-100 cursor-pointer"
                                        >
                                            Ubah Akses
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    <!-- MODAL: Edit User Role & Active Status -->
    @if ($showUserModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/50 flex items-center justify-center p-4" wire:click.self="$set('showUserModal', false)">
            <div class="bg-white rounded-xl border border-slate-200 shadow-2xl w-full max-w-md overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Ubah Peran &amp; Status Akun</h3>
                        <p class="text-xs text-slate-500">{{ $editingUserName }}</p>
                    </div>
                    <button type="button" wire:click="$set('showUserModal', false)" class="p-1.5 rounded-lg text-slate-500 hover:bg-slate-100 cursor-pointer"><x-lucide-x class="w-4 h-4" /></button>
                </div>
                <form wire:submit="saveUserAccess" class="p-6 space-y-4">
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Peran RBAC *</label>
                        <select wire:model="editingUserRole" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">
                            @foreach ($roles as $r)
                                <option value="{{ $r }}">{{ $r }}</option>
                            @endforeach
                        </select>
                        @error('roleName') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <label class="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                        <input type="checkbox" wire:model="editingUserActive" class="rounded border-slate-300">
                        <span>Akun aktif dan diizinkan masuk ke EPMS</span>
                    </label>
                    @error('isActive') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                    <div>
                        <label class="block text-xs font-medium text-slate-700 mb-1">Alasan Perubahan (Audit Trail) *</label>
                        <textarea wire:model="user_change_reason" rows="2" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"></textarea>
                        @error('user_change_reason') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" wire:click="$set('showUserModal', false)" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 cursor-pointer">Batal</button>
                        <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
