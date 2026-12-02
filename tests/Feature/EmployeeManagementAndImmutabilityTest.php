<?php

namespace Tests\Feature;

use App\Livewire\Employees\EmployeeIndex;
use App\Livewire\Employees\EmployeeProfile;
use App\Models\User;
use App\Modules\Employee\Enums\ContractStatus;
use App\Modules\Employee\Enums\ContractType;
use App\Modules\Employee\Enums\DocumentType;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Enums\MovementType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Models\EmployeeMovement;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Governance\Models\AuditLog;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class EmployeeManagementAndImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $hrdManager;

    private Department $prodDept;

    private Section $cuttingSec;

    private Section $sewingSec;

    private Position $cuttingPos;

    private Position $sewingPos;

    private Position $seniorSewingPos;

    private WorkLocation $plant1;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
        ]);

        $this->hrdManager = User::factory()->create(['is_active' => true]);
        $this->hrdManager->assignRole(RoleName::HRD_MANAGER->value);

        $this->prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $this->cuttingSec = Section::query()->where('code', 'PROD-CUT')->firstOrFail();
        $this->sewingSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $this->cuttingPos = Position::query()->where('code', 'POS-CUT-OP')->firstOrFail();
        $this->sewingPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $this->seniorSewingPos = Position::query()->where('code', 'POS-SEW-SR')->firstOrFail();
        $this->plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();
    }

    public function test_creating_employee_records_initial_movement_contract_and_audit_log(): void
    {
        $service = app(EmployeeService::class);

        $employee = $service->createEmployee([
            'employee_code' => 'EMP-TEST-001',
            'nik' => '3215040101990001',
            'full_name' => 'Siti Aminah',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->cuttingSec->id,
            'position_id' => $this->cuttingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'contract_start' => '2024-01-01',
            'contract_end' => '2024-12-31',
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        $this->assertDatabaseHas('employees', ['employee_code' => 'EMP-TEST-001']);
        $this->assertCount(1, $employee->movements);
        $this->assertEquals(MovementType::HIRING, $employee->movements->first()->movement_type);
        $this->assertNull($employee->movements->first()->end_date);

        $this->assertCount(1, $employee->contracts);
        $this->assertEquals(ContractStatus::ACTIVE, $employee->contracts->first()->status);

        $this->assertTrue(
            AuditLog::query()
                ->where('action', 'employee_created')
                ->where('auditable_id', $employee->id)
                ->exists()
        );
    }

    public function test_movement_preserves_historical_assignments_and_resolves_kpi_position_by_date(): void
    {
        $service = app(EmployeeService::class);

        $employee = $service->createEmployee([
            'employee_code' => 'EMP-HIST-001',
            'nik' => '3215040101990002',
            'full_name' => 'Dewi Anggraini',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->cuttingSec->id,
            'position_id' => $this->cuttingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'contract_start' => '2024-01-01',
            'contract_end' => '2024-12-31',
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        // Transfer from Cutting to Sewing on 2025-01-01
        $service->recordMovement($employee, [
            'movement_type' => MovementType::TRANSFER,
            'effective_date' => '2025-01-01',
            'to_department_id' => $this->prodDept->id,
            'to_section_id' => $this->sewingSec->id,
            'to_position_id' => $this->sewingPos->id,
            'decree_number' => 'SK-TRF-2025-01',
            'reason' => 'Kebutuhan ekspansi Line Sewing',
        ], $this->hrdManager->id);

        // Promotion to Senior Operator Sewing on 2026-01-01
        $service->recordMovement($employee->fresh(), [
            'movement_type' => MovementType::PROMOTION,
            'effective_date' => '2026-01-01',
            'to_department_id' => $this->prodDept->id,
            'to_section_id' => $this->sewingSec->id,
            'to_position_id' => $this->seniorSewingPos->id,
            'decree_number' => 'SK-PRO-2026-01',
            'reason' => 'Menguasai 4 operasi kunci dengan efisiensi tinggi',
        ], $this->hrdManager->id);

        $employee = $employee->fresh();
        $this->assertCount(3, $employee->movements);

        // Verify exact historical lookup for KPI engine across 3 years
        $assignment2024 = $employee->assignmentAt('2024-06-15');
        $assignment2025 = $employee->assignmentAt('2025-06-15');
        $assignment2026 = $employee->assignmentAt('2026-06-15');

        $this->assertNotNull($assignment2024);
        $this->assertEquals($this->cuttingPos->id, $assignment2024->to_position_id);
        $this->assertEquals('cutting', $assignment2024->toPosition->job_family);
        $this->assertEquals('2024-12-31', $assignment2024->end_date->toDateString());

        $this->assertNotNull($assignment2025);
        $this->assertEquals($this->sewingPos->id, $assignment2025->to_position_id);
        $this->assertEquals('sewing', $assignment2025->toPosition->job_family);
        $this->assertEquals('2025-12-31', $assignment2025->end_date->toDateString());

        $this->assertNotNull($assignment2026);
        $this->assertEquals($this->seniorSewingPos->id, $assignment2026->to_position_id);
        $this->assertNull($assignment2026->end_date);
    }

    public function test_backdated_movement_before_latest_active_movement_is_rejected(): void
    {
        $service = app(EmployeeService::class);

        $employee = $service->createEmployee([
            'employee_code' => 'EMP-BACK-001',
            'nik' => '3215040101990003',
            'full_name' => 'Rudi Hartono',
            'gender' => 'L',
            'join_date' => '2025-05-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->cuttingSec->id,
            'position_id' => $this->cuttingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        $this->expectException(ValidationException::class);

        $service->recordMovement($employee, [
            'movement_type' => MovementType::MUTATION,
            'effective_date' => '2025-01-01',
            'to_department_id' => $this->prodDept->id,
            'to_section_id' => $this->sewingSec->id,
            'to_position_id' => $this->sewingPos->id,
            'reason' => 'Percobaan backdate ilegal',
        ], $this->hrdManager->id);
    }

    public function test_database_triggers_and_eloquent_enforce_immutability_on_movements_and_audit_logs(): void
    {
        $service = app(EmployeeService::class);

        $employee = $service->createEmployee([
            'employee_code' => 'EMP-IMMUT-001',
            'nik' => '3215040101990004',
            'full_name' => 'Tono Sutrisno',
            'gender' => 'L',
            'join_date' => '2025-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->cuttingSec->id,
            'position_id' => $this->cuttingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        /** @var EmployeeMovement $movement */
        $movement = $employee->movements()->firstOrFail();
        /** @var AuditLog $auditLog */
        $auditLog = AuditLog::query()->firstOrFail();

        // 1. Eloquent guard blocks deleting movement
        try {
            $movement->delete();
            $this->fail('Expected LogicException when deleting EmployeeMovement');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // 2. Raw PostgreSQL trigger blocks deleting movement even bypassing Eloquent
        try {
            DB::transaction(static function () use ($movement): void {
                DB::table('employee_movements')->where('id', $movement->id)->delete();
            });
            $this->fail('Expected QueryException from PostgreSQL trigger when deleting employee_movements');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // 3. Raw PostgreSQL trigger blocks altering historical to_position_id
        try {
            DB::transaction(function () use ($movement): void {
                DB::table('employee_movements')
                    ->where('id', $movement->id)
                    ->update(['to_position_id' => $this->sewingPos->id]);
            });
            $this->fail('Expected QueryException from PostgreSQL trigger when updating employee_movements');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        // 4. Raw PostgreSQL trigger blocks updating or deleting audit_logs
        try {
            DB::transaction(static function () use ($auditLog): void {
                DB::table('audit_logs')->where('id', $auditLog->id)->update(['reason' => 'Tampered']);
            });
            $this->fail('Expected QueryException when updating audit_logs');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }

        try {
            DB::transaction(static function () use ($auditLog): void {
                DB::table('audit_logs')->where('id', $auditLog->id)->delete();
            });
            $this->fail('Expected QueryException when deleting audit_logs');
        } catch (QueryException $e) {
            $this->assertStringContainsString('immutable', strtolower($e->getMessage()));
        }
    }

    public function test_employee_role_strict_row_level_isolation_on_profile_and_documents(): void
    {
        Storage::fake('local');
        $service = app(EmployeeService::class);

        $empA = $service->createEmployee([
            'employee_code' => 'EMP-ISO-A',
            'nik' => '3215040101990011',
            'full_name' => 'Karyawan Satu',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewingSec->id,
            'position_id' => $this->sewingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        $empB = $service->createEmployee([
            'employee_code' => 'EMP-ISO-B',
            'nik' => '3215040101990012',
            'full_name' => 'Karyawan Dua',
            'gender' => 'L',
            'join_date' => '2024-01-01',
            'department_id' => $this->prodDept->id,
            'section_id' => $this->sewingSec->id,
            'position_id' => $this->sewingPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $this->plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->hrdManager->id);

        $docB = $service->uploadDocument($empB, [
            'document_type' => DocumentType::KTP->value,
            'title' => 'KTP Karyawan Dua',
            'document_number' => '3215040101990012',
        ], UploadedFile::fake()->create('ktp_b.pdf', 120, 'application/pdf'), $this->hrdManager->id);

        $docA = $service->uploadDocument($empA, [
            'document_type' => DocumentType::KTP->value,
            'title' => 'KTP Karyawan Satu',
            'document_number' => '3215040101990011',
        ], UploadedFile::fake()->create('ktp_a.pdf', 120, 'application/pdf'), $this->hrdManager->id);

        $userA = User::factory()->create([
            'employee_id' => $empA->id,
            'is_active' => true,
        ]);
        $userA->assignRole(RoleName::EMPLOYEE->value);

        // Employee A cannot access employee directory or other employee's profile/documents
        $this->actingAs($userA)->get('/employees')->assertForbidden();
        $this->actingAs($userA)->get("/employees/{$empB->id}")->assertForbidden();
        $this->actingAs($userA)->get(route('employees.documents.download', [$empB, $docB]))->assertForbidden();

        // Employee A CAN access own profile & own document
        $this->actingAs($userA)->get('/my-profile')->assertOk()->assertSee('Karyawan Satu');
        $this->actingAs($userA)->get("/employees/{$empA->id}")->assertOk()->assertSee('Karyawan Satu');
        $this->actingAs($userA)->get(route('employees.documents.download', [$empA, $docA]))->assertOk();
    }

    public function test_contract_conversion_to_pkwtt_records_kartap_movement_and_livewire_flows_work(): void
    {
        $this->actingAs($this->hrdManager);

        // Create employee through Livewire EmployeeIndex
        Livewire::test(EmployeeIndex::class)
            ->call('openCreateModal')
            ->set('employee_code', 'EMP-LW-001')
            ->set('nik', '3215040101990099')
            ->set('full_name', 'Nurlaila Sari')
            ->set('gender', 'P')
            ->set('join_date', '2024-06-01')
            ->set('department_id', (string) $this->prodDept->id)
            ->set('section_id', (string) $this->sewingSec->id)
            ->set('position_id', (string) $this->sewingPos->id)
            ->set('employment_type', EmploymentType::PKWT->value)
            ->set('contract_start', '2024-06-01')
            ->set('contract_end', '2026-05-31')
            ->set('work_location_id', (string) $this->plant1->id)
            ->set('employment_status', EmploymentStatus::ACTIVE->value)
            ->call('saveEmployee')
            ->assertHasNoErrors();

        $employee = Employee::query()->where('employee_code', 'EMP-LW-001')->firstOrFail();

        // Convert to PKWTT through Livewire EmployeeProfile contract modal
        Livewire::test(EmployeeProfile::class, ['employee' => $employee])
            ->call('openContractModal')
            ->set('contract_number', 'SK-KARTAP-2026-001')
            ->set('contract_type', ContractType::PKWTT->value)
            ->set('contract_start_date', '2026-06-01')
            ->set('contract_status', ContractStatus::ACTIVE->value)
            ->set('contract_notes', 'Pengangkatan menjadi karyawan tetap')
            ->call('saveContract')
            ->assertHasNoErrors();

        $employee = $employee->fresh();
        $this->assertEquals(EmploymentType::PKWTT, $employee->employment_type);
        $this->assertNull($employee->contract_end);
        $this->assertTrue(
            $employee->movements()->where('movement_type', MovementType::KARTAP_CONVERSION->value)->exists()
        );

        // Verify all main pages render cleanly with HTTP 200
        $this->get('/dashboard')->assertOk()->assertSee('Dashboard Eksekutif');
        $this->get('/employees')->assertOk()->assertSee('Nurlaila Sari');
        $this->get("/employees/{$employee->id}")->assertOk()->assertSee('Nurlaila Sari');
        $this->get('/employment-history')->assertOk()->assertSee('SK-KARTAP-2026-001');
        $this->get('/audit-logs')->assertOk()->assertSee('employee_created');
    }
}
