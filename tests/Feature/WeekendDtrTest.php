<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WeekendDtrTest extends TestCase
{
    use RefreshDatabase;

    public function test_weekend_punches_keep_their_status_and_unworked_weekend_days_show_as_rest_day(): void
    {
        Carbon::setTestNow('2026-07-06 09:00:00');

        try {
            $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);
            $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
            $employeeUser = User::factory()->create(['role_id' => $employeeRole->id]);
            $hrUser = User::factory()->create(['role_id' => $hrRole->id]);
            $employee = Employee::create([
                'user_id' => $employeeUser->id,
                'employee_id' => 'EMP-WEEKEND-DTR',
                'first_name' => 'Weekend',
                'last_name' => 'Employee',
                'email' => 'weekend-dtr@example.test',
                'joining_date' => '2026-01-01',
            ]);
            $attendance = Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-07-04',
                'check_in_time' => '08:30:00',
                'check_out_time' => '17:00:00',
                'status' => 'Late',
                'source' => 'Test',
            ]);

            $this->actingAs($hrUser)
                ->get(route('admin.attendance.hr-admin', [
                    'date_from' => '2026-07-04',
                    'date_to' => '2026-07-05',
                    'employee_id' => $employee->id,
                ]))
                ->assertOk()
                ->assertSee('Jul 04, 2026')
                ->assertSee('Jul 05, 2026')
                ->assertSee('Late')
                ->assertSee('Rest Day');

            $restDayFilterResponse = $this->actingAs($hrUser)
                ->get(route('admin.attendance.hr-admin', [
                    'date_from' => '2026-07-04',
                    'date_to' => '2026-07-05',
                    'employee_id' => $employee->id,
                    'status' => 'Rest Day',
                ]))
                ->assertOk()
                ->assertSee('Rest Day');
            $restDayFilterResponse->assertDontSee('id="attendance-'.$attendance->id.'"', false);

            $this->actingAs($employeeUser)
                ->get(route('employee.attendance.index', [
                    'date_from' => '2026-07-04',
                    'date_to' => '2026-07-05',
                ]))
                ->assertOk()
                ->assertSee('Late')
                ->assertSee('Rest Day');

            $this->actingAs($hrUser)
                ->get(route('admin.attendance.receipt', [
                    'scope' => 'single',
                    'employee_id' => $employee->id,
                    'date_from' => '2026-07-04',
                    'date_to' => '2026-07-05',
                ]))
                ->assertOk()
                ->assertSee('Late')
                ->assertSee('Rest Day');

            $this->assertDatabaseCount('attendances', 1);
        } finally {
            Carbon::setTestNow();
        }
    }
}
