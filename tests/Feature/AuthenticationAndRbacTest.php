<?php

namespace Tests\Feature;

use App\Livewire\Auth\ChangePassword;
use App\Mail\EmployeeCredentialsMail;
use App\Models\User;
use App\Modules\Employee\Enums\EmploymentStatus;
use App\Modules\Employee\Enums\EmploymentType;
use App\Modules\Employee\Services\EmployeeAccountService;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

class AuthenticationAndRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([
            RolesAndPermissionsSeeder::class,
            OrganizationSeeder::class,
            SystemSettingSeeder::class,
        ]);
    }

    public function test_all_eleven_mandatory_roles_are_seeded(): void
    {
        foreach (RoleName::allValues() as $roleName) {
            $this->assertDatabaseHas('roles', ['name' => $roleName]);
        }
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/employees')->assertRedirect('/login');
        $this->get('/employment-history')->assertRedirect('/login');
        $this->get('/audit-logs')->assertRedirect('/login');
    }

    public function test_active_user_can_login_and_logout_with_audit_trail(): void
    {
        $user = User::factory()->create([
            'email' => 'hrd@test.local',
            'password' => Hash::make('secret123'),
            'is_active' => true,
        ]);
        $user->assignRole(RoleName::HRD_ADMIN->value);

        $this->post('/login', [
            'email' => 'hrd@test.local',
            'password' => 'secret123',
        ])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertTrue(AuditLog::query()->where('action', 'user_login')->where('user_id', $user->id)->exists());

        $this->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertTrue(AuditLog::query()->where('action', 'user_logout')->where('user_id', $user->id)->exists());
    }

    public function test_inactive_user_cannot_login(): void
    {
        $user = User::factory()->create([
            'email' => 'inactive@test.local',
            'password' => Hash::make('secret123'),
            'is_active' => false,
        ]);
        $user->assignRole(RoleName::HRD_ADMIN->value);

        $this->post('/login', [
            'email' => 'inactive@test.local',
            'password' => 'secret123',
        ])->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_hrd_admin_cannot_access_audit_logs_but_hrd_manager_can(): void
    {
        $hrdAdmin = User::factory()->create(['is_active' => true]);
        $hrdAdmin->assignRole(RoleName::HRD_ADMIN->value);

        $this->actingAs($hrdAdmin)
            ->get('/employees')
            ->assertOk();

        $this->actingAs($hrdAdmin)
            ->get('/audit-logs')
            ->assertForbidden();

        $hrdManager = User::factory()->create(['is_active' => true]);
        $hrdManager->assignRole(RoleName::HRD_MANAGER->value);

        $this->actingAs($hrdManager)
            ->get('/audit-logs')
            ->assertOk();
    }

    public function test_login_page_shows_pt_younghyun_star_branding_without_kartap(): void
    {
        $this->get('/login')
            ->assertOk()
            ->assertSee('PT YoungHyun Star')
            ->assertSee('logo-yhs-full.png')
            ->assertSee('YHS12345')
            ->assertSee('@ptyhs.com')
            ->assertDontSee('KARTAP');
    }

    public function test_hrd_auto_generates_password_emails_employee_and_employee_logs_in_with_nik(): void
    {
        Mail::fake();

        $hrdAdmin = User::factory()->create(['is_active' => true]);
        $hrdAdmin->assignRole(RoleName::HRD_ADMIN->value);

        $employee = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'YHS12345',
            'nik' => '3215049911223344',
            'full_name' => 'Ani Lestari',
            'gender' => 'P',
            'join_date' => '2024-01-01',
            'department_id' => Department::query()->where('code', 'PROD')->firstOrFail()->id,
            'section_id' => Section::query()->where('code', 'PROD-SEW')->firstOrFail()->id,
            'position_id' => Position::query()->where('code', 'POS-SEW-OP')->firstOrFail()->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail()->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => 'ani.lestari@ptyhs.com',
        ], null, $hrdAdmin->id);

        $accountService = app(EmployeeAccountService::class);
        $result = $accountService->provisionAndSendCredentials($employee, true, $hrdAdmin->id);

        $this->assertTrue($result['email_sent']);
        $this->assertEquals('YHS12345', $result['nik_login']);
        $this->assertStringStartsWith('Yhs-', $result['plain_password']);

        // Email sent to employee @ptyhs.com with NIK and auto-generated password
        Mail::assertSent(EmployeeCredentialsMail::class, function (EmployeeCredentialsMail $mail) use ($result): bool {
            return $mail->hasTo('ani.lestari@ptyhs.com')
                && $mail->nikLogin === 'YHS12345'
                && $mail->plainPassword === $result['plain_password'];
        });

        // Audit log must NEVER store plaintext password
        $audit = AuditLog::query()->where('action', 'employee_account_provisioned')->latest('id')->firstOrFail();
        $this->assertStringNotContainsString($result['plain_password'], json_encode($audit->new_values));

        // Employee logs in using NIK "YHS12345" (case-insensitive) + auto-generated password
        $this->post('/login', [
            'login' => 'yhs12345',
            'password' => $result['plain_password'],
        ])->assertRedirect('/my-profile');

        $this->assertAuthenticatedAs($result['user']);
        $this->assertTrue($result['user']->fresh()->must_change_password);

        // Employee changes temporary password cleanly
        Livewire::actingAs($result['user'])
            ->test(ChangePassword::class)
            ->set('current_password', $result['plain_password'])
            ->set('new_password', 'YoungHyunStar#2026')
            ->set('new_password_confirmation', 'YoungHyunStar#2026')
            ->call('updatePassword')
            ->assertHasNoErrors();

        $this->assertFalse($result['user']->fresh()->must_change_password);
    }

    public function test_shop_floor_employee_without_email_can_be_provisioned_and_log_in_with_nik_only(): void
    {
        Mail::fake();

        $hrdAdmin = User::factory()->create(['is_active' => true]);
        $hrdAdmin->assignRole(RoleName::HRD_ADMIN->value);

        $operator = app(EmployeeService::class)->createEmployee([
            'employee_code' => 'YHS55001',
            'nik' => '3215098877665544',
            'full_name' => 'Rina Operator Jahit',
            'gender' => 'P',
            'join_date' => '2025-01-10',
            'department_id' => Department::query()->where('code', 'PROD')->firstOrFail()->id,
            'section_id' => Section::query()->where('code', 'PROD-SEW')->firstOrFail()->id,
            'position_id' => Position::query()->where('code', 'POS-SEW-OP')->firstOrFail()->id,
            'employment_type' => EmploymentType::PKWT,
            'work_location_id' => WorkLocation::query()->where('code', 'PLANT-01')->firstOrFail()->id,
            'employment_status' => EmploymentStatus::ACTIVE,
            'email' => null,
        ], null, $hrdAdmin->id);

        $result = app(EmployeeAccountService::class)->provisionAndSendCredentials($operator, false, $hrdAdmin->id);

        $this->assertFalse($result['email_sent']);
        $this->assertNull($result['recipient_email']);
        $this->assertNull($result['user']->email);
        $this->assertEquals('YHS55001', $result['user']->username);
        Mail::assertNothingSent();

        // Operator logs in purely with NIK (no email needed)
        $this->post('/login', [
            'login' => 'YHS55001',
            'password' => $result['plain_password'],
        ])->assertRedirect('/my-profile');

        $this->assertAuthenticatedAs($result['user']);
    }
}
