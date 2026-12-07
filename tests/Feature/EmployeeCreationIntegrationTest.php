<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeeCreationIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_creation_also_creates_employee_login_and_primary_device_mapping(): void
    {
        $admin = $this->createAdmin();
        $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);

        $this->actingAs($admin)
            ->get(route('admin.employees.create'))
            ->assertOk()
            ->assertSee('Login account')
            ->assertSee('Imported device user')
            ->assertSee('@maptechisi.com')
            ->assertDontSee('Select User');

        $this->actingAs($admin)
            ->post(route('admin.employees.store'), $this->employeeData([
                'device_identifier' => 'BIO-NEW-01',
                'device_name' => 'Front desk terminal',
            ]))
            ->assertRedirect(route('admin.employees.index'));

        $user = User::where('email', 'maya@maptechisi.com')->firstOrFail();
        $employee = Employee::where('employee_id', 'EMP-NEW-01')->firstOrFail();

        $this->assertSame('Maya Santos', $user->name);
        $this->assertSame($employeeRole->id, $user->role_id);
        $this->assertTrue(Hash::check('password', $user->password));
        $this->assertTrue($user->must_change_password);
        $this->assertSame($user->id, $employee->user_id);
        $this->assertSame('maya@maptechisi.com', $employee->email);
        $this->assertSame('BIO-NEW-01', $employee->biometric_id);
        $this->assertDatabaseHas('employee_devices', [
            'employee_id' => $employee->id,
            'device_identifier' => 'BIO-NEW-01',
            'device_name' => 'Front desk terminal',
            'is_primary' => true,
        ]);
    }

    public function test_employee_can_be_created_with_a_login_without_a_device_mapping(): void
    {
        $admin = $this->createAdmin();
        Role::create(['name' => 'Employee', 'permissions' => []]);

        $this->actingAs($admin)
            ->post(route('admin.employees.store'), $this->employeeData())
            ->assertRedirect(route('admin.employees.index'));

        $employee = Employee::where('employee_id', 'EMP-NEW-01')->firstOrFail();

        $this->assertDatabaseHas('users', [
            'id' => $employee->user_id,
            'email' => 'maya@maptechisi.com',
        ]);
        $this->assertTrue(User::findOrFail($employee->user_id)->must_change_password);
        $this->assertNull($employee->biometric_id);
        $this->assertSame(0, EmployeeDevice::count());
    }

    public function test_employee_creation_validates_device_identifier_uniqueness(): void
    {
        $admin = $this->createAdmin();
        Role::create(['name' => 'Employee', 'permissions' => []]);
        $existingEmployee = $this->createExistingEmployee();
        EmployeeDevice::create([
            'employee_id' => $existingEmployee->id,
            'device_identifier' => 'BIO-EXISTING',
            'is_primary' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.employees.create'))
            ->post(route('admin.employees.store'), $this->employeeData([
                'device_identifier' => 'BIO-EXISTING',
            ]))
            ->assertSessionHasErrors('device_identifier');

        $this->assertDatabaseMissing('users', ['email' => 'maya@maptechisi.com']);
        $this->assertDatabaseMissing('employees', ['employee_id' => 'EMP-NEW-01']);
    }

    public function test_employee_creation_rejects_an_existing_generated_email_address(): void
    {
        $admin = $this->createAdmin();
        User::factory()->create(['email' => 'maya@maptechisi.com']);

        $this->actingAs($admin)
            ->from(route('admin.employees.create'))
            ->post(route('admin.employees.store'), $this->employeeData([
                'email_username' => 'Maya',
            ]))
            ->assertRedirect(route('admin.employees.create'))
            ->assertSessionHasErrors('email_username');

        $this->assertDatabaseMissing('employees', ['employee_id' => 'EMP-NEW-01']);
    }

    public function test_employee_creation_can_match_an_imported_device_user(): void
    {
        $admin = $this->createAdmin();
        Role::create(['name' => 'Employee', 'permissions' => []]);
        $deviceUser = EmployeeDevice::create([
            'device_identifier' => 'BIO-IMPORTED-01',
            'device_user_name' => 'Maya at terminal',
            'device_name' => 'Front desk terminal',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.employees.store'), $this->employeeData([
                'pending_device_user_id' => $deviceUser->id,
            ]))
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('success', 'Employee and login account created successfully. Biometric device ID linked.');

        $employee = Employee::where('employee_id', 'EMP-NEW-01')->firstOrFail();

        $this->assertSame('BIO-IMPORTED-01', $employee->biometric_id);
        $this->assertDatabaseHas('employee_devices', [
            'id' => $deviceUser->id,
            'employee_id' => $employee->id,
            'device_identifier' => 'BIO-IMPORTED-01',
            'device_user_name' => 'Maya at terminal',
            'is_primary' => true,
        ]);
    }

    public function test_employee_creation_rejects_both_manual_and_imported_device_users(): void
    {
        $admin = $this->createAdmin();
        Role::create(['name' => 'Employee', 'permissions' => []]);
        $deviceUser = EmployeeDevice::create([
            'device_identifier' => 'BIO-IMPORTED-03',
            'device_user_name' => 'Imported user',
        ]);

        $this->actingAs($admin)
            ->from(route('admin.employees.create'))
            ->post(route('admin.employees.store'), $this->employeeData([
                'device_identifier' => 'BIO-MANUAL-03',
                'pending_device_user_id' => $deviceUser->id,
            ]))
            ->assertRedirect(route('admin.employees.create'))
            ->assertSessionHasErrors('device_identifier');

        $this->assertDatabaseMissing('employees', ['employee_id' => 'EMP-NEW-01']);
    }

    public function test_employee_edit_can_match_a_pending_imported_device_user(): void
    {
        $admin = $this->createAdmin();
        $employee = $this->createExistingEmployee();
        $deviceUser = EmployeeDevice::create([
            'device_identifier' => 'BIO-IMPORTED-02',
            'device_user_name' => 'Existing device user',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.employees.update', $employee), [
                'user_id' => $employee->user_id,
                'employee_id' => $employee->employee_id,
                'first_name' => $employee->first_name,
                'last_name' => $employee->last_name,
                'email' => $employee->email,
                'joining_date' => '2025-01-01',
                'pending_device_user_id' => $deviceUser->id,
            ])
            ->assertRedirect(route('admin.employees.show', $employee));

        $this->assertDatabaseHas('employee_devices', [
            'id' => $deviceUser->id,
            'employee_id' => $employee->id,
            'is_primary' => true,
        ]);
        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'biometric_id' => 'BIO-IMPORTED-02',
        ]);
    }

    private function createAdmin(): User
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function createExistingEmployee(): Employee
    {
        $user = User::factory()->create();

        return Employee::create([
            'user_id' => $user->id,
            'employee_id' => 'EMP-EXISTING',
            'first_name' => 'Existing',
            'last_name' => 'Person',
            'email' => 'existing@example.test',
            'joining_date' => '2025-01-01',
        ]);
    }

    private function employeeData(array $overrides = []): array
    {
        return array_merge([
            'employee_id' => 'EMP-NEW-01',
            'first_name' => 'Maya',
            'last_name' => 'Santos',
            'email_username' => 'maya',
            'joining_date' => '2026-11-09',
            'is_active' => '1',
        ], $overrides);
    }
}
