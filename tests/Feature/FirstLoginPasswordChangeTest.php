<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FirstLoginPasswordChangeTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_must_change_the_temporary_password_before_accessing_their_account(): void
    {
        $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);
        $user = User::factory()->create([
            'role_id' => $employeeRole->id,
            'password' => 'password',
            'must_change_password' => true,
        ]);
        Employee::create([
            'user_id' => $user->id,
            'employee_id' => 'EMP-FIRST-LOGIN',
            'first_name' => 'New',
            'last_name' => 'Employee',
            'email' => $user->email,
            'joining_date' => '2026-01-01',
        ]);

        $this->post(route('login.post'), [
            'email' => $user->email,
            'password' => 'password',
        ])->assertRedirect(route('change-password'))
            ->assertSessionHas('password_change_required');

        $this->get(route('employee.attendance.index'))
            ->assertRedirect(route('change-password'));

        $this->get(route('change-password'))
            ->assertOk()
            ->assertSee('Change your temporary password before accessing your account.');

        $this->post(route('change-password.post'), [
            'current_password' => 'password',
            'password' => 'SecurePassword123!',
            'password_confirmation' => 'SecurePassword123!',
        ])->assertRedirect(route('employee.attendance.index'));

        $this->assertFalse($user->fresh()->must_change_password);
        $this->assertTrue(Hash::check('SecurePassword123!', $user->fresh()->password));
        $this->get(route('employee.attendance.index'))->assertOk();
    }
}
