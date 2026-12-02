<?php

namespace App\Livewire\Governance;

use App\Models\User;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\SystemSetting;
use App\Modules\Governance\Services\SystemSettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

class SystemSettingsCenter extends Component
{
    public string $activeTab = 'settings';

    // Settings form fields
    public string $company_name = '';

    public string $company_code = '';

    public string $company_email_domain = '';

    public int $historical_weight_latest_12m = 50;

    public int $historical_weight_prev_12m = 30;

    public int $historical_weight_earlier = 20;

    public int $min_tenure_months_for_permanent = 24;

    public int $contract_expiry_warning_days = 60;

    public bool $require_complete_data_for_permanent = true;

    public bool $enable_smv_module = false;

    public string $settings_reason = '';

    // User management tab
    public string $userSearch = '';

    public bool $showUserModal = false;

    public ?int $editingUserId = null;

    public string $editingUserName = '';

    public string $editingUserRole = '';

    public bool $editingUserActive = true;

    public string $user_change_reason = '';

    public function mount(): void
    {
        $this->loadSettings();
    }

    public function loadSettings(): void
    {
        $this->company_name = (string) SystemSetting::getValue('company_name', 'PT YoungHyun Star');
        $this->company_code = (string) SystemSetting::getValue('company_code', 'YHS');
        $this->company_email_domain = (string) SystemSetting::getValue('company_email_domain', 'ptyhs.com');
        $this->historical_weight_latest_12m = (int) SystemSetting::getValue('historical_weight_latest_12m', 50);
        $this->historical_weight_prev_12m = (int) SystemSetting::getValue('historical_weight_prev_12m', 30);
        $this->historical_weight_earlier = (int) SystemSetting::getValue('historical_weight_earlier', 20);
        $this->min_tenure_months_for_permanent = (int) SystemSetting::getValue('min_tenure_months_for_kartap', 24);
        $this->contract_expiry_warning_days = (int) SystemSetting::getValue('contract_expiry_warning_days', 60);
        $this->require_complete_data_for_permanent = (bool) SystemSetting::getValue('require_complete_data_for_kartap', true);
        $this->enable_smv_module = SystemSetting::isSmvEnabled();
    }

    public function saveSettings(SystemSettingsService $service): void
    {
        abort_unless(Auth::user()?->can('settings.manage'), 403);

        $validated = $this->validate([
            'company_name' => ['required', 'string', 'min:3', 'max:120'],
            'company_code' => ['required', 'string', 'min:2', 'max:10'],
            'company_email_domain' => ['required', 'string', 'min:4', 'max:60'],
            'historical_weight_latest_12m' => ['required', 'integer', 'min:10', 'max:100'],
            'historical_weight_prev_12m' => ['required', 'integer', 'min:0', 'max:90'],
            'historical_weight_earlier' => ['required', 'integer', 'min:0', 'max:90'],
            'min_tenure_months_for_permanent' => ['required', 'integer', 'min:1', 'max:120'],
            'contract_expiry_warning_days' => ['required', 'integer', 'min:7', 'max:180'],
            'require_complete_data_for_permanent' => ['required', 'boolean'],
            'enable_smv_module' => ['required', 'boolean'],
            'settings_reason' => ['required', 'string', 'min:5', 'max:300'],
        ], [
            'settings_reason.required' => 'Alasan perubahan pengaturan wajib diisi untuk Jejak Audit.',
        ]);

        $service->updateSettings([
            'company_name' => $validated['company_name'],
            'company_code' => strtoupper($validated['company_code']),
            'company_email_domain' => strtolower($validated['company_email_domain']),
            'historical_weight_latest_12m' => $validated['historical_weight_latest_12m'],
            'historical_weight_prev_12m' => $validated['historical_weight_prev_12m'],
            'historical_weight_earlier' => $validated['historical_weight_earlier'],
            'min_tenure_months_for_kartap' => $validated['min_tenure_months_for_permanent'],
            'contract_expiry_warning_days' => $validated['contract_expiry_warning_days'],
            'require_complete_data_for_kartap' => $validated['require_complete_data_for_permanent'],
            'enable_smv_module' => $validated['enable_smv_module'],
        ], $validated['settings_reason']);

        $this->settings_reason = '';
        $this->dispatch('toast', type: 'success', message: 'Pengaturan sistem berhasil diperbarui dan tercatat di Jejak Audit.');
    }

    public function openUserModal(int $userId): void
    {
        abort_unless(Auth::user()?->can('users.manage'), 403);
        $user = User::query()->findOrFail($userId);

        $this->resetValidation();
        $this->editingUserId = $user->id;
        $this->editingUserName = $user->name.' ('.$user->email.')';
        $this->editingUserRole = $user->primaryRoleName();
        $this->editingUserActive = (bool) $user->is_active;
        $this->user_change_reason = '';
        $this->showUserModal = true;
    }

    public function saveUserAccess(SystemSettingsService $service): void
    {
        abort_unless(Auth::user()?->can('users.manage'), 403);

        $validated = $this->validate([
            'editingUserRole' => ['required', 'string'],
            'editingUserActive' => ['required', 'boolean'],
            'user_change_reason' => ['required', 'string', 'min:5', 'max:300'],
        ], [
            'user_change_reason.required' => 'Alasan perubahan akses pengguna wajib diisi untuk Jejak Audit.',
        ]);

        $targetUser = User::query()->findOrFail($this->editingUserId);
        $service->updateUserAccess($targetUser, $validated['editingUserRole'], (bool) $validated['editingUserActive'], $validated['user_change_reason']);

        $this->showUserModal = false;
        $this->editingUserId = null;
        $this->dispatch('toast', type: 'success', message: "Akses RBAC pengguna {$targetUser->name} berhasil diperbarui.");
    }

    public function render(): View
    {
        $users = User::query()
            ->with(['roles', 'employee'])
            ->when(trim($this->userSearch) !== '', function ($q): void {
                $term = '%'.trim($this->userSearch).'%';
                $q->where('name', 'ilike', $term)
                    ->orWhere('email', 'ilike', $term)
                    ->orWhere('username', 'ilike', $term);
            })
            ->orderBy('id')
            ->get();

        $weightSum = $this->historical_weight_latest_12m + $this->historical_weight_prev_12m + $this->historical_weight_earlier;

        return view('livewire.governance.system-settings-center', [
            'users' => $users,
            'roles' => RoleName::allValues(),
            'weightSum' => $weightSum,
        ])->layout('layouts.app', [
            'title' => 'Pengaturan Sistem & Akses',
            'breadcrumbs' => [
                ['label' => 'Tata Kelola & Integritas'],
                ['label' => 'Pengaturan Sistem & Akses'],
            ],
        ]);
    }
}
