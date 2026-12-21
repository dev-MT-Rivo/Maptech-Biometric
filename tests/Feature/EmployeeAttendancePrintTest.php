<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeAttendancePrintTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_attendance_shows_late_and_undertime_duration_as_hours_and_minutes(): void
    {
        $role = Role::create(['name' => 'Employee', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => $user->id,
            'employee_id' => 'EMP-PRINT-DURATION',
            'first_name' => 'Print',
            'last_name' => 'Duration',
            'email' => $user->email,
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-12',
            'check_in_time' => '08:30:00',
            'check_out_time' => '16:00:00',
            'status' => 'Undertime',
            'source' => 'Test',
        ]);

        $this->actingAs($user)
            ->get(route('employee.attendance.index', [
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-12',
            ]))
            ->assertOk()
            ->assertSee('No. of Hours Undertime')
            ->assertSee('1.30');
    }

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
