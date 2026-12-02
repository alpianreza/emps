<?php

namespace App\Modules\Governance\Enums;

enum RoleName: string
{
    case SUPER_ADMIN = 'Super Admin';
    case HRD_ADMIN = 'HRD Admin';
    case HRD_MANAGER = 'HRD Manager';
    case PRODUCTION_ADMIN = 'Production Admin';
    case SUPERVISOR = 'Supervisor';
    case QC_ADMIN = 'QC Admin';
    case IE_ADMIN = 'IE Admin';
    case HSE_OFFICER = 'HSE Officer';
    case FIVE_S_AUDITOR = '5S Auditor';
    case MANAGEMENT = 'Management';
    case EMPLOYEE = 'Employee';

    /**
     * @return list<string>
     */
    public static function allValues(): array
    {
        return array_map(static fn (self $role): string => $role->value, self::cases());
    }
}
