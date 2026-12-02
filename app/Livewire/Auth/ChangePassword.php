<?php

namespace App\Livewire\Auth;

use App\Modules\Employee\Services\EmployeeAccountService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ChangePassword extends Component
{
    public string $current_password = '';

    public string $new_password = '';

    public string $new_password_confirmation = '';

    public function updatePassword(EmployeeAccountService $accountService): void
    {
        $this->validate([
            'current_password' => ['required', 'string'],
            'new_password' => ['required', 'string', 'min:8', 'confirmed'],
        ], [
            'current_password.required' => 'Kata sandi saat ini wajib diisi.',
            'new_password.required' => 'Kata sandi baru wajib diisi.',
            'new_password.min' => 'Kata sandi baru minimal 8 karakter.',
            'new_password.confirmed' => 'Konfirmasi kata sandi baru tidak cocok.',
        ]);

        $user = Auth::user();
        if (! $user || ! Hash::check($this->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'Kata sandi saat ini tidak sesuai.',
            ]);
        }

        $accountService->changeOwnPassword($user, $this->new_password);

        $this->reset(['current_password', 'new_password', 'new_password_confirmation']);
        $this->dispatch('toast', type: 'success', message: 'Kata sandi Anda berhasil diperbarui.');
    }

    public function render(): View
    {
        return view('livewire.auth.change-password')->layout('layouts.app', [
            'title' => 'Ubah Kata Sandi',
            'breadcrumbs' => [['label' => 'Keamanan Akun'], ['label' => 'Ubah Kata Sandi']],
        ]);
    }
}
