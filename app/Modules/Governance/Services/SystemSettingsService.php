<?php

namespace App\Modules\Governance\Services;

use App\Models\User;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Kpi\Services\KpiSimplifiedProfileSyncService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SystemSettingsService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly ?KpiSimplifiedProfileSyncService $kpiSyncService = null,
    ) {}

    /**
     * Update validated system settings with full audit trail.
     *
     * @param  array<string, mixed>  $values
     */
    public function updateSettings(array $values, string $reason): void
    {
        $w1 = (int) ($values['historical_weight_latest_12m'] ?? 50);
        $w2 = (int) ($values['historical_weight_prev_12m'] ?? 30);
        $w3 = (int) ($values['historical_weight_earlier'] ?? 20);

        if (($w1 + $w2 + $w3) !== 100) {
            throw ValidationException::withMessages([
                'historical_weight_latest_12m' => 'Total bobot historis multi-tahun (12 bln terakhir + 12 bln sebelumnya + lebih awal) wajib tepat 100%.',
            ]);
        }

        DB::transaction(function () use ($values, $reason): void {
            $oldSnapshot = [];
            $newSnapshot = [];

            $smvModeChanged = false;

            foreach ($values as $key => $val) {
                $setting = SystemSetting::query()->where('key', $key)->first();
                if (! $setting && $key === 'enable_smv_module') {
                    $setting = SystemSetting::query()->create([
                        'group' => 'assessment',
                        'key' => 'enable_smv_module',
                        'value' => 'false',
                        'value_type' => 'boolean',
                        'description' => 'Aktifkan modul SMV (Standard Minute Value) & input produksi per operator; nonaktifkan untuk mode Penilaian per Line (Non-SMV)',
                        'updated_by' => Auth::id(),
                    ]);
                }

                if (! $setting) {
                    continue;
                }

                $formatted = $setting->value_type === 'boolean'
                    ? ($val ? 'true' : 'false')
                    : (string) $val;

                if ($setting->value !== $formatted) {
                    $oldSnapshot[$key] = $setting->value;
                    $newSnapshot[$key] = $formatted;
                    $setting->update([
                        'value' => $formatted,
                        'updated_by' => Auth::id(),
                    ]);

                    if ($key === 'enable_smv_module') {
                        $smvModeChanged = true;
                    }
                }
            }

            if (! empty($newSnapshot)) {
                $this->auditLogService->record(
                    'settings.updated',
                    SystemSetting::class,
                    $oldSnapshot,
                    $newSnapshot,
                    $reason
                );
            }

            if ($smvModeChanged) {
                SystemSetting::clearCache();
                $syncService = $this->kpiSyncService ?? app(KpiSimplifiedProfileSyncService::class);
                $syncService->syncProfiles(
                    dryRun: false,
                    profileCodes: [],
                    syncAllModulesOnSupport: false,
                    effectiveDate: now()->toDateString(),
                    actorId: Auth::id(),
                );
            }
        });
    }

    /**
     * Update a user's primary RBAC role and active status safely.
     */
    public function updateUserAccess(User $targetUser, string $roleName, bool $isActive, string $reason): User
    {
        if (! in_array($roleName, RoleName::allValues(), true)) {
            throw ValidationException::withMessages([
                'roleName' => 'Peran RBAC tidak valid.',
            ]);
        }

        $actorId = Auth::id();
        if ((int) $targetUser->id === (int) $actorId && (! $isActive || $roleName !== RoleName::SUPER_ADMIN->value)) {
            throw ValidationException::withMessages([
                'isActive' => 'Anda tidak dapat menonaktifkan akun sendiri atau mencabut peran Super Admin Anda sendiri.',
            ]);
        }

        $wasSuperAdmin = $targetUser->hasRole(RoleName::SUPER_ADMIN->value);
        if ($wasSuperAdmin && (! $isActive || $roleName !== RoleName::SUPER_ADMIN->value)) {
            $otherActiveSuperAdmins = User::query()
                ->role(RoleName::SUPER_ADMIN->value)
                ->where('is_active', true)
                ->where('id', '!=', $targetUser->id)
                ->count();

            if ($otherActiveSuperAdmins === 0) {
                throw ValidationException::withMessages([
                    'roleName' => 'Minimal harus tersisa satu akun Super Admin aktif pada sistem.',
                ]);
            }
        }

        return DB::transaction(function () use ($targetUser, $roleName, $isActive, $reason): User {
            $old = [
                'role' => $targetUser->primaryRoleName(),
                'is_active' => $targetUser->is_active,
            ];

            $targetUser->update(['is_active' => $isActive]);
            $targetUser->syncRoles([$roleName]);

            $this->auditLogService->record(
                'user.access_updated',
                $targetUser,
                $old,
                ['role' => $roleName, 'is_active' => $isActive],
                $reason
            );

            return $targetUser->fresh();
        });
    }
}
