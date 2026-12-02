<?php

namespace App\Modules\Governance\Support;

use App\Modules\Governance\Enums\RoleName;

final class PermissionCatalog
{
    /**
     * Complete granular permission catalog mapped across all EPMS modules.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            // Dashboard
            'dashboard.view',
            'dashboard.view-executive',

            // Organization
            'organization.view',
            'organization.manage',

            // Employee Management
            'employees.view-any',
            'employees.view-self',
            'employees.create',
            'employees.update',
            'employees.deactivate',

            // Employment History & Contracts & Documents
            'movements.view-any',
            'movements.create',
            'contracts.view-any',
            'contracts.manage',
            'documents.view-any',
            'documents.manage',

            // Operational Assessment Modules (Phases 3-7)
            'hrd.view',
            'hrd.manage',
            'production.view',
            'production.manage',
            'qc.view',
            'qc.manage',
            'qc.investigate',
            'ie.view',
            'ie.manage',
            'ie.verify',
            'hse.view',
            'hse.manage',
            'five-s.view',
            'five-s.manage',

            // KPI, Scoring, Historical, KARTAP & Ranking (Phases 2, 8-10)
            'kpi.view',
            'kpi.manage',
            'scoring.view',
            'scoring.run',
            'periods.manage',
            'periods.lock',
            'periods.unlock',
            'kartap.view',
            'kartap.review',
            'kartap.decide',
            'ranking.view',

            // Governance, Corrections & Reports (Phases 1, 11-12)
            'audit-logs.view',
            'corrections.submit',
            'corrections.view-any',
            'corrections.approve',
            'anomalies.view',
            'anomalies.resolve',
            'reports.view',
            'reports.export',
            'settings.manage',
            'users.manage',
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function roleMatrix(): array
    {
        return [
            RoleName::SUPER_ADMIN->value => self::all(),

            RoleName::HRD_ADMIN->value => [
                'dashboard.view',
                'organization.view',
                'organization.manage',
                'employees.view-any',
                'employees.view-self',
                'employees.create',
                'employees.update',
                'movements.view-any',
                'movements.create',
                'contracts.view-any',
                'contracts.manage',
                'documents.view-any',
                'documents.manage',
                'hrd.view',
                'hrd.manage',
                'kpi.view',
                'scoring.view',
                'kartap.view',
                'ranking.view',
                'corrections.submit',
                'corrections.view-any',
                'reports.view',
                'reports.export',
            ],

            RoleName::HRD_MANAGER->value => [
                'dashboard.view',
                'dashboard.view-executive',
                'organization.view',
                'organization.manage',
                'employees.view-any',
                'employees.view-self',
                'employees.create',
                'employees.update',
                'employees.deactivate',
                'movements.view-any',
                'movements.create',
                'contracts.view-any',
                'contracts.manage',
                'documents.view-any',
                'documents.manage',
                'hrd.view',
                'hrd.manage',
                'kpi.view',
                'kpi.manage',
                'scoring.view',
                'scoring.run',
                'periods.manage',
                'periods.lock',
                'kartap.view',
                'kartap.review',
                'ranking.view',
                'audit-logs.view',
                'corrections.submit',
                'corrections.view-any',
                'corrections.approve',
                'anomalies.view',
                'anomalies.resolve',
                'reports.view',
                'reports.export',
            ],

            RoleName::PRODUCTION_ADMIN->value => [
                'dashboard.view',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'movements.view-any',
                'production.view',
                'production.manage',
                'kpi.view',
                'scoring.view',
                'ranking.view',
                'corrections.submit',
                'reports.view',
                'reports.export',
            ],

            RoleName::SUPERVISOR->value => [
                'dashboard.view',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'movements.view-any',
                'hrd.view',
                'production.view',
                'production.manage',
                'qc.view',
                'ie.view',
                'hse.view',
                'five-s.view',
                'scoring.view',
                'ranking.view',
                'corrections.submit',
                'reports.view',
            ],

            RoleName::QC_ADMIN->value => [
                'dashboard.view',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'qc.view',
                'qc.manage',
                'qc.investigate',
                'kpi.view',
                'scoring.view',
                'corrections.submit',
                'reports.view',
                'reports.export',
            ],

            RoleName::IE_ADMIN->value => [
                'dashboard.view',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'ie.view',
                'ie.manage',
                'ie.verify',
                'kpi.view',
                'scoring.view',
                'corrections.submit',
                'reports.view',
                'reports.export',
            ],

            RoleName::HSE_OFFICER->value => [
                'dashboard.view',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'hse.view',
                'hse.manage',
                'kpi.view',
                'scoring.view',
                'corrections.submit',
                'reports.view',
                'reports.export',
            ],

            RoleName::FIVE_S_AUDITOR->value => [
                'dashboard.view',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'five-s.view',
                'five-s.manage',
                'kpi.view',
                'scoring.view',
                'corrections.submit',
                'reports.view',
                'reports.export',
            ],

            RoleName::MANAGEMENT->value => [
                'dashboard.view',
                'dashboard.view-executive',
                'organization.view',
                'employees.view-any',
                'employees.view-self',
                'movements.view-any',
                'contracts.view-any',
                'documents.view-any',
                'hrd.view',
                'production.view',
                'qc.view',
                'ie.view',
                'hse.view',
                'five-s.view',
                'kpi.view',
                'scoring.view',
                'kartap.view',
                'kartap.review',
                'kartap.decide',
                'ranking.view',
                'audit-logs.view',
                'corrections.view-any',
                'corrections.approve',
                'anomalies.view',
                'reports.view',
                'reports.export',
            ],

            RoleName::EMPLOYEE->value => [
                'dashboard.view',
                'employees.view-self',
                'corrections.submit',
            ],
        ];
    }
}
