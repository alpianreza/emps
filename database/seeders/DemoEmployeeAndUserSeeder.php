<?php

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Employee\Enums\ContractStatus;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoEmployeeAndUserSeeder extends Seeder
{
    public function run(): void
    {
        if (Employee::query()->exists()) {
            return;
        }

        /** @var EmployeeService $employeeService */
        $employeeService = app(EmployeeService::class);

        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
        $plant2 = WorkLocation::query()->where('code', 'PLANT-02')->firstOrFail();

        $dept = fn (string $code) => Department::query()->where('code', $code)->firstOrFail();
        $sec = fn (string $code) => Section::query()->where('code', $code)->firstOrFail();
        $pos = fn (string $code) => Position::query()->where('code', $code)->firstOrFail();

        // 1. Seed Core System Users (@ptyhs.com + NIK username)
        $superAdmin = User::query()->updateOrCreate(
            ['email' => 'superadmin@ptyhs.com'],
            [
                'name' => 'Raka Pratama (Super Admin)',
                'username' => 'YHS00001',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $superAdmin->syncRoles([RoleName::SUPER_ADMIN->value]);

        $hrdManagerUser = User::query()->updateOrCreate(
            ['email' => 'hrd.manager@ptyhs.com'],
            [
                'name' => 'Dewi Kartika (HRD Manager)',
                'username' => 'YHS10002',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $hrdManagerUser->syncRoles([RoleName::HRD_MANAGER->value]);

        $hrdAdminUser = User::query()->updateOrCreate(
            ['email' => 'hrd.admin@ptyhs.com'],
            [
                'name' => 'Budi Santoso (HRD Admin)',
                'username' => 'YHS10116',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $hrdAdminUser->syncRoles([RoleName::HRD_ADMIN->value]);

        $managementUser = User::query()->updateOrCreate(
            ['email' => 'management@ptyhs.com'],
            [
                'name' => 'Hendra Wijaya (Plant GM)',
                'username' => 'YHS10001',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $managementUser->syncRoles([RoleName::MANAGEMENT->value]);

        $spvUser = User::query()->updateOrCreate(
            ['email' => 'spv.sewing@ptyhs.com'],
            [
                'name' => 'Siti Rahmawati (SPV Sewing)',
                'username' => 'YHS10005',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $spvUser->syncRoles([RoleName::SUPERVISOR->value]);

        $prodAdminUser = User::query()->updateOrCreate(
            ['email' => 'prod.admin@ptyhs.com'],
            [
                'name' => 'Agung Nugraha (Production Admin)',
                'username' => 'YHS10009',
                'password' => Hash::make('password'),
                'is_active' => true,
            ]
        );
        $prodAdminUser->syncRoles([RoleName::PRODUCTION_ADMIN->value]);

        // 2. Seed Leadership Employees (PKWTT / Supervisors)
        $gm = $employeeService->createEmployee([
            'employee_code' => 'YHS10001',
            'nik' => '3215011204780001',
            'full_name' => 'Hendra Wijaya',
            'gender' => 'L',
            'join_date' => '2019-03-01',
            'department_id' => $dept('ADM')->id,
            'section_id' => null,
            'position_id' => $pos('POS-ADM-DIR')->id,
            'employment_type' => EmploymentType::PKWTT,
            'contract_start' => '2019-03-01',
            'contract_end' => null,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'hendra.wijaya@ptyhs.com',
            'phone' => '081210000001',
        ], null, $superAdmin->id);
        $managementUser->update(['employee_id' => $gm->id]);

        $hrdMgr = $employeeService->createEmployee([
            'employee_code' => 'YHS10002',
            'nik' => '3215015508840002',
            'full_name' => 'Dewi Kartika',
            'gender' => 'P',
            'join_date' => '2020-01-15',
            'department_id' => $dept('HRD')->id,
            'section_id' => $sec('HRD-OPS')->id,
            'position_id' => $pos('POS-HRD-MGR')->id,
            'employment_type' => EmploymentType::PKWTT,
            'contract_start' => '2020-01-15',
            'supervisor_id' => $gm->id,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'dewi.kartika@ptyhs.com',
            'phone' => '081210000002',
        ], null, $superAdmin->id);
        $hrdManagerUser->update(['employee_id' => $hrdMgr->id]);

        $spvSewing = $employeeService->createEmployee([
            'employee_code' => 'YHS10005',
            'nik' => '3215024803880005',
            'full_name' => 'Siti Rahmawati',
            'gender' => 'P',
            'join_date' => '2021-02-01',
            'department_id' => $dept('PROD')->id,
            'section_id' => $sec('PROD-SEW')->id,
            'position_id' => $pos('POS-SEW-SPV')->id,
            'employment_type' => EmploymentType::PKWTT,
            'contract_start' => '2021-02-01',
            'supervisor_id' => $gm->id,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'siti.rahmawati@ptyhs.com',
            'phone' => '081210000005',
        ], null, $hrdManagerUser->id);
        $spvUser->update(['employee_id' => $spvSewing->id]);

        $spvQc = $employeeService->createEmployee([
            'employee_code' => 'YHS10008',
            'nik' => '3215021909870008',
            'full_name' => 'Agus Setiawan',
            'gender' => 'L',
            'join_date' => '2021-06-01',
            'department_id' => $dept('QC')->id,
            'section_id' => $sec('QC-FIN')->id,
            'position_id' => $pos('POS-QC-SPV')->id,
            'employment_type' => EmploymentType::PKWTT,
            'contract_start' => '2021-06-01',
            'supervisor_id' => $gm->id,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'agus.setiawan@ptyhs.com',
            'phone' => '081210000008',
        ], null, $hrdManagerUser->id);

        // 3. Star Contract Employee with NIK YHS12345 (Ani Lestari) & Multi-Year Movements
        $ani = $employeeService->createEmployee([
            'employee_code' => 'YHS12345',
            'nik' => '3215045207960101',
            'full_name' => 'Ani Lestari',
            'gender' => 'P',
            'join_date' => '2023-07-01',
            'department_id' => $dept('PROD')->id,
            'section_id' => $sec('PROD-CUT')->id,
            'position_id' => $pos('POS-CUT-OP')->id,
            'employment_type' => EmploymentType::PKWT,
            'contract_start' => '2023-07-01',
            'contract_end' => '2024-06-30',
            'supervisor_id' => $spvSewing->id,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'ani.lestari@ptyhs.com',
            'phone' => '081220000101',
            'notes' => 'Operator multi-skill berprestasi; mutasi dari Cutting ke Sewing.',
        ], null, $hrdAdminUser->id);

        // Employee self-service account: login with NIK "YHS12345" or "ani.lestari@ptyhs.com"
        $employeeUser = User::query()->updateOrCreate(
            ['email' => 'ani.lestari@ptyhs.com'],
            [
                'name' => 'Ani Lestari',
                'username' => 'YHS12345',
                'password' => Hash::make('password'),
                'employee_id' => $ani->id,
                'is_active' => true,
            ]
        );
        $employeeUser->syncRoles([RoleName::EMPLOYEE->value]);

        // Historical movement: Cutting -> Sewing -> Senior Operator Sewing
        $employeeService->recordMovement($ani, [
            'movement_type' => MovementType::TRANSFER,
            'effective_date' => '2024-07-01',
            'to_department_id' => $dept('PROD')->id,
            'to_section_id' => $sec('PROD-SEW')->id,
            'to_position_id' => $pos('POS-SEW-OP')->id,
            'to_supervisor_id' => $spvSewing->id,
            'decree_number' => 'SK-YHS-2024-042',
            'reason' => 'Transfer ke Line Sewing A berdasarkan hasil asesmen keterampilan mesin jarum 1 & obras.',
        ], $hrdManagerUser->id);

        $employeeService->addContract($ani, [
            'contract_number' => 'CTR-YHS12345-02',
            'contract_type' => ContractType::PKWT_2,
            'start_date' => '2024-07-01',
            'end_date' => '2025-12-31',
            'status' => ContractStatus::ACTIVE,
            'notes' => 'Perpanjangan PKWT Tahap 2.',
        ], null, $hrdAdminUser->id);

        $employeeService->recordMovement($ani, [
            'movement_type' => MovementType::PROMOTION,
            'effective_date' => '2026-01-01',
            'to_department_id' => $dept('PROD')->id,
            'to_section_id' => $sec('PROD-SEW')->id,
            'to_position_id' => $pos('POS-SEW-SR')->id,
            'to_supervisor_id' => $spvSewing->id,
            'decree_number' => 'SK-YHS-2026-009',
            'reason' => 'Promosi menjadi Senior Operator Sewing karena menguasai 4 operasi kritis.',
        ], $hrdManagerUser->id);

        $employeeService->addContract($ani, [
            'contract_number' => 'CTR-YHS12345-03',
            'contract_type' => ContractType::PKWT_3,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => ContractStatus::ACTIVE,
            'notes' => 'PKWT Tahap 3 — kandidat evaluasi pengangkatan karyawan tetap akhir tahun.',
        ], null, $hrdAdminUser->id);

        // Additional realistic PT YoungHyun Star garment employees
        $roster = [
            ['YHS10102', '3215041105950102', 'Dedi Kurniawan', 'L', '2023-09-01', 'PROD', 'PROD-CUT', 'POS-CUT-LDR', EmploymentType::PKWT, '2025-09-01', '2026-12-20', $spvSewing->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10103', '3215046308980103', 'Rina Marlina', 'P', '2024-01-10', 'PROD', 'PROD-SEW', 'POS-SEW-OP', EmploymentType::PKWT, '2026-01-10', '2027-01-09', $spvSewing->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10104', '3215044402990104', 'Yulia Puspita', 'P', '2024-02-01', 'PROD', 'PROD-SEW', 'POS-SEW-OP', EmploymentType::PKWT, '2026-02-01', '2027-01-31', $spvSewing->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10105', '3215045911970105', 'Nurhayati', 'P', '2024-03-15', 'PROD', 'PROD-FIN', 'POS-FIN-OP', EmploymentType::PKWT, '2025-03-15', '2026-12-15', $spvSewing->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10106', '3215040804940106', 'Fajar Nugroho', 'L', '2024-04-01', 'PROD', 'PROD-PCK', 'POS-PCK-OP', EmploymentType::PKWT, '2026-04-01', '2027-03-31', $spvSewing->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10107', '3215042209930107', 'Wahyu Hidayat', 'L', '2023-11-01', 'PROD', 'PROD-EMB', 'POS-EMB-OP', EmploymentType::PKWT, '2025-11-01', '2026-12-28', $spvSewing->id, $plant2->id, EmploymentStatus::ACTIVE],
            ['YHS10108', '3215041701960108', 'Taufik Rahman', 'L', '2024-05-01', 'PROD', 'PROD-PRT', 'POS-PRT-OP', EmploymentType::PKWT, '2026-05-01', '2027-04-30', $spvSewing->id, $plant2->id, EmploymentStatus::ACTIVE],
            ['YHS10109', '3215045506950109', 'Mega Wulandari', 'P', '2023-08-15', 'QC', 'QC-INL', 'POS-QC-INSP', EmploymentType::PKWT, '2025-08-15', '2026-12-25', $spvQc->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10110', '3215046803970110', 'Intan Permata', 'P', '2024-06-01', 'QC', 'QC-INL', 'POS-QC-INSP', EmploymentType::PKWT, '2026-06-01', '2027-05-31', $spvQc->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10111', '3215040410920111', 'Dimas Prasetyo', 'L', '2023-05-01', 'IE', null, 'POS-IE-STF', EmploymentType::PKWT, '2025-05-01', '2027-04-30', $gm->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10112', '3215041508910112', 'Eko Supriyadi', 'L', '2024-01-20', 'WH', 'WH-FAB', 'POS-WH-OP', EmploymentType::PKWT, '2026-01-20', '2027-01-19', $gm->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10113', '3215042903900113', 'Slamet Riyadi', 'L', '2022-10-01', 'MTC', 'MTC-MC', 'POS-MTC-TECH', EmploymentType::PKWTT, '2024-10-01', null, $gm->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10114', '3215046107960114', 'Laila Rahma', 'P', '2024-08-01', 'PPIC', null, 'POS-PPIC-STF', EmploymentType::PKWT, '2026-08-01', '2027-07-31', $gm->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10115', '3215044905940115', 'Fitri Handayani', 'P', '2024-09-01', 'SMP', null, 'POS-SMP-MKR', EmploymentType::PKWT, '2026-09-01', '2027-08-31', $gm->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10116', '3215042012930116', 'Budi Santoso', 'L', '2023-04-01', 'HRD', 'HRD-OPS', 'POS-HRD-ADM', EmploymentType::PKWTT, '2025-04-01', null, $hrdMgr->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10117', '3215041306950117', 'Rizky Ramadhan', 'L', '2024-10-01', 'HSE', null, 'POS-HSE-OFF', EmploymentType::PKWT, '2026-10-01', '2027-09-30', $gm->id, $plant1->id, EmploymentStatus::ACTIVE],
            ['YHS10118', '3215045109020118', 'Nadia Safitri', 'P', '2026-10-01', 'PROD', 'PROD-SEW', 'POS-SEW-OP', EmploymentType::PROBATION, '2026-10-01', '2026-12-31', $spvSewing->id, $plant2->id, EmploymentStatus::PROBATION],
        ];

        foreach ($roster as $row) {
            $emp = $employeeService->createEmployee([
                'employee_code' => $row[0],
                'nik' => $row[1],
                'full_name' => $row[2],
                'gender' => $row[3],
                'join_date' => $row[4],
                'department_id' => $dept($row[5])->id,
                'section_id' => $row[6] ? $sec($row[6])->id : null,
                'position_id' => $pos($row[7])->id,
                'employment_type' => $row[8],
                'contract_start' => $row[9],
                'contract_end' => $row[10],
                'supervisor_id' => $row[11],
                'work_location_id' => $row[12],
                'employment_status' => $row[13],
                'email' => strtolower(str_replace(' ', '.', $row[2])).'@ptyhs.com',
            ], null, $hrdAdminUser->id);

            if ($row[0] === 'YHS10116') {
                $hrdAdminUser->update(['employee_id' => $emp->id]);
            }
        }
    }
}
