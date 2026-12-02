<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Governance\Services\AuditLogService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        // Support 'login' field (NIK or Email) and backwards-compatible 'email' field
        $rawIdentifier = trim((string) ($request->input('login') ?? $request->input('email') ?? ''));
        $request->merge(['login' => $rawIdentifier]);

        $validated = $request->validate([
            'login' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string'],
        ], [
            'login.required' => 'NIK Karyawan atau Email Perusahaan wajib diisi.',
            'password.required' => 'Kata sandi wajib diisi.',
        ]);

        $identifier = $validated['login'];
        $remember = $request->boolean('remember');

        /** @var User|null $user */
        $user = $this->resolveUserByIdentifier($identifier);

        if (! $user || ! $user->is_active || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => 'NIK / Email atau kata sandi salah, atau akun sedang dinonaktifkan.',
                'email' => 'NIK / Email atau kata sandi salah, atau akun sedang dinonaktifkan.',
            ]);
        }

        Auth::login($user, $remember);
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        $this->auditLogService->record(
            action: 'user_login',
            auditable: $user,
            newValues: [
                'identifier' => $identifier,
                'username' => $user->username,
                'email' => $user->email,
                'role' => $user->primaryRoleName(),
            ],
            reason: 'Autentikasi berhasil ke sistem EPMS PT YoungHyun Star',
            userId: $user->id,
        );

        if ($user->isSelfServiceOnly()) {
            return redirect()->intended(route('my-profile'));
        }

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        /** @var User|null $user */
        $user = Auth::user();

        if ($user) {
            $this->auditLogService->record(
                action: 'user_logout',
                auditable: $user,
                reason: 'Pengguna keluar dari sesi EPMS',
                userId: $user->id,
            );
        }

        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function resolveUserByIdentifier(string $identifier): ?User
    {
        if (str_contains($identifier, '@')) {
            return User::query()
                ->whereRaw('LOWER(email) = ?', [strtolower($identifier)])
                ->first();
        }

        $upper = strtoupper($identifier);

        return User::query()
            ->whereRaw('UPPER(username) = ?', [$upper])
            ->orWhereHas('employee', function ($q) use ($upper, $identifier): void {
                $q->whereRaw('UPPER(employee_code) = ?', [$upper])
                    ->orWhere('nik', $identifier);
            })
            ->first();
    }
}
