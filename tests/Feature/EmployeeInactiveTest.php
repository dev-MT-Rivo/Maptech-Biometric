<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class EmployeeInactiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_admin_can_deactivate_and_reactivate_an_employee_and_login_account(): void
    {
        $hrAdmin = $this->userWithRole('HR Admin');
        $employeeUser = $this->userWithRole('Employee');
        $employee = $this->employeeFor($employeeUser, 'EMP-INACTIVE-01');

        $this->actingAs($hrAdmin)
            ->patch(route('admin.employees.deactivate', $employee->id))
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('success', 'Inactive Employee deactivated successfully.');

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'is_active' => false,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $employeeUser->id,
            'is_active' => false,
        ]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.employees.index'))
            ->assertOk()
            ->assertDontSee('EMP-INACTIVE-01')
            ->assertSee('Inactive employees');
        $this->actingAs($hrAdmin)
            ->get(route('admin.employees.inactive'))
            ->assertOk()
            ->assertSee('EMP-INACTIVE-01')
            ->assertSee('Reactivate');

        Auth::logout();
        $this->post(route('login.post'), [
            'email' => $employeeUser->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->actingAs($employeeUser->fresh())
            ->get(route('employee.attendance.index'))
            ->assertRedirect(route('login'));

        $this->actingAs($hrAdmin)
            ->patch(route('admin.employees.activate', $employee->id))
            ->assertRedirect(route('admin.employees.index'))
            ->assertSessionHas('success', 'Inactive Employee reactivated successfully.');

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'is_active' => true,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $employeeUser->id,
            'is_active' => true,
        ]);

        Auth::logout();
        $this->post(route('login.post'), [
            'email' => $employeeUser->email,
            'password' => 'password',
        ])->assertRedirect(route('employee.attendance.index'));
    }

    public function test_previously_deleted_employees_are_listed_as_inactive_and_can_be_reactivated(): void
    {
        $hrAdmin = $this->userWithRole('HR Admin');
        $employeeUser = $this->userWithRole('Employee');
        $employee = $this->employeeFor($employeeUser, 'EMP-LEGACY-INACTIVE');
        $employee->delete();
        $employeeUser->update(['is_active' => false]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.employees.inactive'))
            ->assertOk()
            ->assertSee('EMP-LEGACY-INACTIVE');

        $this->actingAs($hrAdmin)
            ->patch(route('admin.employees.activate', $employee->id))
            ->assertRedirect(route('admin.employees.index'));

        $this->assertDatabaseHas('employees', [
            'id' => $employee->id,
            'is_active' => true,
            'deleted_at' => null,
        ]);
    }

    public function test_employee_inactive_flag_does_not_block_admin_login(): void
    {
        $admin = User::factory()->create([
            'role_id' => Role::create(['name' => 'Super Admin', 'permissions' => []])->id,
            'is_active' => false,
        ]);

        $this->post(route('login.post'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('admin.dashboard'));
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(
            ['name' => $roleName],
            ['permissions' => []]
        );

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function employeeFor(User $user, string $employeeId): Employee
    {
        return Employee::create([
            'user_id' => $user->id,
            'employee_id' => $employeeId,
            'first_name' => 'Inactive',
            'last_name' => 'Employee',
            'email' => $user->email,
            'joining_date' => '2026-01-01',
        ]);
    }
}
