<?php

namespace App\Models;

use App\Modules\Employee\Models\Employee;
use App\Modules\Governance\Enums\RoleName;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'username',
        'password',
        'employee_id',
        'is_active',
        'must_change_password',
        'password_sent_at',
        'last_login_at',
        'avatar_path',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password_sent_at' => 'datetime',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'password' => 'hashed',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function primaryRoleName(): string
    {
        return $this->getRoleNames()->first() ?? RoleName::EMPLOYEE->value;
    }

    public function isSelfServiceOnly(): bool
    {
        return $this->hasRole(RoleName::EMPLOYEE->value)
            && ! $this->hasAnyRole([
                RoleName::SUPER_ADMIN->value,
                RoleName::HRD_ADMIN->value,
                RoleName::HRD_MANAGER->value,
                RoleName::PRODUCTION_ADMIN->value,
                RoleName::SUPERVISOR->value,
                RoleName::QC_ADMIN->value,
                RoleName::IE_ADMIN->value,
                RoleName::HSE_OFFICER->value,
                RoleName::FIVE_S_AUDITOR->value,
                RoleName::MANAGEMENT->value,
            ]);
    }
}
