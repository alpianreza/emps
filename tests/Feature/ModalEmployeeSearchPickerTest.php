<?php

namespace Tests\Feature;

use App\Livewire\FiveS\FiveSAssessmentCenter;
use App\Livewire\Governance\CorrectionRequestCenter;
use App\Livewire\Hrd\HrdAssessmentCenter;
use App\Livewire\Hse\HseAssessmentCenter;
use App\Livewire\Ie\IeAssessmentCenter;
use App\Livewire\Production\ProductionAssessmentCenter;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Models\Employee;
use App\Modules\Employee\Services\EmployeeService;
use App\Modules\Governance\Enums\RoleName;
use App\Modules\Ie\Models\SkillCategory;
use App\Modules\Organization\Models\Department;
use App\Modules\Organization\Models\Position;
use App\Modules\Organization\Models\Section;
use App\Modules\Organization\Models\WorkLocation;
use App\Modules\Production\Enums\OperationDifficulty;
use App\Modules\Production\Services\ProductionService;
use Database\Seeders\IeMasterSeeder;
use Database\Seeders\KpiTemplateSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ModalEmployeeSearchPickerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
            KpiTemplateSeeder::class,
            IeMasterSeeder::class,
        ]);

        $this->admin = User::factory()->create(['email' => 'picker.test@ptyhs.com', 'is_active' => true]);
        $this->admin->assignRole(RoleName::SUPER_ADMIN->value);

        $prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();
        $sewPos = Position::query()->where('code', 'POS-SEW-OP')->firstOrFail();
        $plant1 = WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail();

        $this->employee = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'YHS14106',
            'nik' => '3215049988776655',
            'full_name' => 'Rina Kusuma Picker',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => $prodDept->id,
            'section_id' => $sewSec->id,
            'position_id' => $sewPos->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => $plant1->id,
            'employment_status' => EmploymentStatus::ACTIVE,
        ], null, $this->admin->id);
    }

    public function test_employee_picker_searches_by_name_and_employee_nik_but_never_ktp_nik(): void
    {
        // Search by partial employee NIK ("14106") & name ("Rina Kusuma") succeeds; KTP NIK ("3215049988776655") does NOT match!
        Livewire::actingAs($this->admin)
            ->test(FiveSAssessmentCenter::class)
            ->call('openAuditModal')
            ->set('employeePickerQuery', '14106')
            ->assertSee('YHS14106')
            ->assertSee('Rina Kusuma Picker')
            ->set('employeePickerQuery', 'Rina Kusuma')
            ->assertSee('YHS14106')
            ->set('employeePickerQuery', '3215049988776655')
            ->assertViewHas('pickerSuggestions', fn ($c): bool => $c->isEmpty())
            ->assertSee('Tidak ada karyawan cocok')
            // Security guard: non-employee properties cannot be mutated via pickEmployee
            ->call('pickEmployee', 'activeTab', $this->employee->id)
            ->assertSet('activeTab', 'scores')
            // Valid pick & clear works cleanly
            ->call('pickEmployee', 'aud_employee_id', $this->employee->id)
            ->assertSet('aud_employee_id', (string) $this->employee->id)
            ->assertSee('Ganti')
            ->call('clearPickedEmployee', 'aud_employee_id')
            ->assertSet('aud_employee_id', '');
    }

    public function test_all_module_modals_support_searchable_employee_picker_and_direct_nik_submit(): void
    {
        $ps = app(ProductionService::class);
        $prodDept = Department::query()->where('code', 'PROD')->firstOrFail();
        $sewSec = Section::query()->where('code', 'PROD-SEW')->firstOrFail();

        $order = $ps->saveOrder(null, [
            'order_number' => 'PO-PCK-01',
            'buyer_name' => 'Buyer Picker',
            'style_code' => 'ST-PCK-01',
            'style_name' => 'Picker Jacket',
            'order_qty' => 500,
            'difficulty_factor' => '1.0000',
            'start_date' => '2026-11-01',
            'due_date' => '2026-11-30',
        ], $this->admin->id);

        $op = $ps->saveOperation(null, [
            'department_id' => $prodDept->id,
            'section_id' => $sewSec->id,
            'operation_code' => 'OP-PCK-1',
            'operation_name' => 'Picker Op',
            'standard_smv' => '1.0000',
            'difficulty_level' => OperationDifficulty::MEDIUM,
        ], $this->admin->id);

        // 1. Production Output Modal: direct numeric NIK entry auto-resolves YHS14106 on save
        Livewire::actingAs($this->admin)
            ->test(ProductionAssessmentCenter::class)
            ->call('openOutputModal')
            ->set('employeePickerQuery', '14106')
            ->assertSee('Rina Kusuma Picker')
            ->set('out_order_id', (string) $order->id)
            ->set('out_operation_id', (string) $op->id)
            ->set('out_date', '2026-11-10')
            ->set('out_actual_output', '400')
            ->call('saveOutput')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('production_records', ['employee_id' => $this->employee->id, 'actual_output' => 400]);

        // 2. IE Assessment Modal: pick by name search
        $skill = SkillCategory::query()->firstOrFail();
        Livewire::actingAs($this->admin)
            ->test(IeAssessmentCenter::class)
            ->call('openAssessmentModal')
            ->set('employeePickerQuery', 'Rina')
            ->assertSee('YHS14106')
            ->call('pickEmployee', 'asm_employee_id', $this->employee->id)
            ->set('asm_skill_category_id', (string) $skill->id)
            ->set('asm_new_level', '3')
            ->set('asm_date', '2026-11-10')
            ->set('asm_evidence_notes', 'Lulus uji praktik mesin standar.')
            ->call('saveAssessment')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('skill_assessments', ['employee_id' => $this->employee->id]);

        // 3. HSE Inspection & Violation Modals
        Livewire::actingAs($this->admin)
            ->test(HseAssessmentCenter::class)
            ->call('openInspectionModal')
            ->set('employeePickerQuery', 'YHS14106')
            ->assertSee('Rina Kusuma Picker')
            ->call('pickEmployee', 'insp_employee_id', $this->employee->id)
            ->call('saveInspection')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('safety_inspections', ['employee_id' => $this->employee->id]);

        // 4. HRD Attendance Modal
        Livewire::actingAs($this->admin)
            ->test(HrdAssessmentCenter::class)
            ->call('openAttendanceModal')
            ->set('employeePickerQuery', '14106')
            ->assertSee('Rina Kusuma Picker')
            ->call('pickEmployee', 'att_employee_id', $this->employee->id)
            ->set('att_date', '2026-11-10')
            ->call('saveAttendance')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('attendance_records', ['employee_id' => $this->employee->id]);

        // 5. Correction Request Modal: picking employee resets target_record_id and loads employee records
        Livewire::actingAs($this->admin)
            ->test(CorrectionRequestCenter::class)
            ->call('openSubmitModal')
            ->set('employeePickerQuery', '14106')
            ->assertSee('Rina Kusuma Picker')
            ->call('pickEmployee', 'employee_id', $this->employee->id)
            ->assertSet('employee_id', (string) $this->employee->id)
            ->assertSet('target_record_id', '');
    }
}
