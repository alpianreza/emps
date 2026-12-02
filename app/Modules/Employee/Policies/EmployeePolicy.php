<?php

namespace App\Modules\Employee\Policies;

use App\Models\User;
use App\Modules\Employee\Models\Employee;

class EmployeePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('employees.view-any');
    }

    public function view(User $user, Employee $employee): bool
    {
        if ($user->can('employees.view-any')) {
            return true;
        }

        return $user->can('employees.view-self') && $user->employee_id === $employee->id;
    }

    public function create(User $user): bool
    {
        return $user->can('employees.create');
    }

    public function update(User $user, Employee $employee): bool
    {
        return $user->can('employees.update');
    }

    public function recordMovement(User $user, Employee $employee): bool
    {
        return $user->can('movements.create');
    }

    public function manageContracts(User $user, Employee $employee): bool
    {
        return $user->can('contracts.manage');
    }

    public function manageDocuments(User $user, Employee $employee): bool
    {
        return $user->can('documents.manage');
    }

    public function delete(User $user, Employee $employee): bool
    {
        // Hard delete is prohibited to preserve historical assessment integrity.
        return false;
    }
}
