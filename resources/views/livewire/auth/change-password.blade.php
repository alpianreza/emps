<div class="max-w-lg mx-auto space-y-6">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight text-slate-900">Ubah Kata Sandi Akun</h1>
        <p class="mt-1 text-sm text-slate-500">
            Perbarui kata sandi sementara dari HRD menjadi kata sandi pribadi yang aman dan mudah Anda ingat.
        </p>
    </div>

    <div class="bg-white rounded-xl border border-slate-200 p-6">
        <form wire:submit="updatePassword" class="space-y-4">
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">Kata Sandi Saat Ini *</label>
                <input type="password" wire:model="current_password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                @error('current_password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">Kata Sandi Baru (Min. 8 karakter) *</label>
                <input type="password" wire:model="new_password" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
                @error('new_password') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label class="block text-xs font-medium text-slate-700 mb-1">Konfirmasi Kata Sandi Baru *</label>
                <input type="password" wire:model="new_password_confirmation" class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
            </div>
            <div class="pt-3 border-t border-slate-200 flex justify-end">
                <button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 cursor-pointer">
                    Simpan Kata Sandi Baru
                </button>
            </div>
        </form>
    </div>
</div>
