<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeAbsenceReflectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_attendance_view_is_read_only_and_shows_existing_reflection(): void
    {
        Carbon::setTestNow('2026-10-16 10:00:00');

        try {
            $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);
            $employeeUser = User::factory()->create(['role_id' => $employeeRole->id]);
            $employee = Employee::create([
                'user_id' => $employeeUser->id,
                'employee_id' => 'EMP-ABSENCE-READONLY',
                'first_name' => 'Absent',
                'last_name' => 'Employee',
                'email' => 'absent-readonly@example.test',
                'joining_date' => '2026-01-01',
            ]);
            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-15',
                'status' => 'Absent',
                'source' => 'HR Admin DTR',
                'absence_reflection' => 'Existing absence information.',
            ]);

            $response = $this->actingAs($employeeUser)
                ->get(route('employee.attendance.index', [
                    'date_from' => '2026-10-15',
                    'date_to' => '2026-10-15',
                ]));

            $response->assertOk()
                ->assertSee('Existing absence information.')
                ->assertDontSee('Submit Reflection')
                ->assertDontSee('Update Reflection')
                ->assertDontSee('absence-reflection');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_employee_cannot_use_an_absence_reflection_submission_endpoint(): void
    {
        $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);
        $employeeUser = User::factory()->create(['role_id' => $employeeRole->id]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'employee_id' => 'EMP-ABSENCE-NOSUBMIT',
            'first_name' => 'No',
            'last_name' => 'Submit',
            'email' => 'no-submit@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-15',
            'status' => 'Absent',
        ]);

        $this->actingAs($employeeUser)
            ->post('/employee/attendance/'.$attendance->id.'/absence-reflection', [
                'absence_reflection' => 'This must not be saved.',
            ])
            ->assertNotFound();

        $this->assertDatabaseMissing('attendances', [
            'id' => $attendance->id,
            'absence_reflection' => 'This must not be saved.',
        ]);
    }
}
