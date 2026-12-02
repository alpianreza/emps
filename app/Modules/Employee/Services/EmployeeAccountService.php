<?php

namespace App\Modules\Employee\Services;

use App\Mail\EmployeeCredentialsMail;
use App\Models\User;
use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Services\AuditLogService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class EmployeeAccountService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * Generate a cryptographically random, unambiguous password (e.g. Yhs-4829Km).
     */
    public function generateSecurePassword(): string
    {
        $digits = str_pad((string) random_int(1000, 9999), 4, '0', STR_PAD_LEFT);
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghjkmnpqrstuvwxyz';

        $tail = $upper[random_int(0, strlen($upper) - 1)]
            .$lower[random_int(0, strlen($lower) - 1)]
            .$upper[random_int(0, strlen($upper) - 1)]
            .$lower[random_int(0, strlen($lower) - 1)];

        return "Yhs-{$digits}{$tail}";
    }

    /**
     * Provision or reset an employee's login account (using NIK / employee_code),
     * auto-generate a secure password, and email the credentials to the employee.
     *
     * @return array{user: User, nik_login: string, plain_password: string, email_sent: bool, recipient_email: ?string}
     */
    public function provisionAndSendCredentials(
        Employee $employee,
        bool $sendEmail = true,
        ?int $actorId = null,
    ): array {
        $actorId ??= Auth::id();
        $nikLogin = strtoupper(trim($employee->employee_code));

        if ($sendEmail && empty($employee->email)) {
            throw ValidationException::withMessages([
                'email' => "Karyawan {$employee->full_name} ({$nikLogin}) tidak memiliki alamat email. Hapus centang kirim email untuk membuat akun login NIK & kata sandi otomatis tanpa email.",
            ]);
        }

        $plainPassword = $this->generateSecurePassword();
        $recipientEmail = ! empty($employee->email)
            ? strtolower(trim($employee->email))
            : null;

        /** @var User $user */
        $user = DB::transaction(function () use ($employee, $nikLogin, $recipientEmail, $plainPassword, $sendEmail, $actorId): User {
            $existing = User::query()
                ->where('employee_id', $employee->id)
                ->orWhereRaw('UPPER(username) = ?', [$nikLogin])
                ->when($recipientEmail !== null, fn ($q) => $q->orWhereRaw('LOWER(email) = ?', [$recipientEmail]))
                ->first();

            $isNew = $existing === null;

            $user = $existing ?? new User();
            $user->fill([
                'employee_id' => $employee->id,
                'name' => $employee->full_name,
                'username' => $nikLogin,
                'email' => $recipientEmail,
                'password' => Hash::make($plainPassword),
                'is_active' => true,
                'must_change_password' => true,
                'password_sent_at' => $sendEmail ? now() : $user->password_sent_at,
            ]);
            $user->save();

            if ($user->roles()->count() === 0) {
                $user->assignRole(RoleName::EMPLOYEE->value);
            }

            // Never store plaintext password inside audit_logs
            $this->auditLogService->record(
                action: $isNew ? 'employee_account_provisioned' : 'employee_password_reset_generated',
                auditable: $user,
                newValues: [
                    'employee_id' => $employee->id,
                    'nik_login' => $nikLogin,
                    'email' => $recipientEmail,
                    'email_dispatched' => $sendEmail,
                ],
                reason: $sendEmail
                    ? "Generate password otomatis dan pengiriman kredensial login ke {$recipientEmail}"
                    : 'Generate password login otomatis untuk karyawan',
                userId: $actorId,
            );

            return $user;
        });

        $emailSent = false;
        if ($sendEmail && $employee->email) {
            Mail::to($employee->email)->send(new EmployeeCredentialsMail($employee, $nikLogin, $plainPassword));
            $emailSent = true;
        }

        return [
            'user' => $user,
            'nik_login' => $nikLogin,
            'plain_password' => $plainPassword,
            'email_sent' => $emailSent,
            'recipient_email' => $employee->email,
        ];
    }

    public function changeOwnPassword(User $user, string $newPassword): void
    {
        DB::transaction(function () use ($user, $newPassword): void {
            $user->forceFill([
                'password' => Hash::make($newPassword),
                'must_change_password' => false,
            ])->save();

            $this->auditLogService->record(
                action: 'user_password_changed',
                auditable: $user,
                reason: 'Pengguna memperbarui kata sandi akun secara mandiri',
                userId: $user->id,
            );
        });
    }
}
