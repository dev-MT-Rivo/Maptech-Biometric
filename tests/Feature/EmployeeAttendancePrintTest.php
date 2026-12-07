<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeAttendancePrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_attendance_print_styles_fit_the_report_to_a_landscape_page(): void
    {
        $role = Role::create(['name' => 'Employee', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        Employee::create([
            'user_id' => $user->id,
            'employee_id' => 'EMP-PRINT',
            'first_name' => 'Print',
            'last_name' => 'Test',
            'email' => $user->email,
            'joining_date' => '2026-01-01',
        ]);

        $this->actingAs($user)
            ->get(route('employee.attendance.index', [
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-15',
            ]))
            ->assertOk()
            ->assertSee('size: landscape;', false)
            ->assertSee('height: auto !important;', false)
            ->assertSee('overflow: visible !important;', false)
            ->assertSee('table-layout: fixed !important;', false);
    }
}
