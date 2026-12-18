<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceAbsenceReflectionRequest;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeAbsenceReflectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_absence_reflection_requires_hr_approval_then_final_super_admin_approval(): void
    {
        [$employeeUser, $hrAdmin, $superAdmin, $attendance] = $this->createUsersAndAttendance();
        $reflection = 'I was absent because of an unexpected family emergency.';

        $this->actingAs($employeeUser)
            ->get(route('employee.attendance.index', [
                'date_from' => '2026-10-15',
                'date_to' => '2026-10-15',
            ]))
            ->assertOk()
            ->assertSee('Submit reflection')
            ->assertSee('absence-reflections');

        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => $reflection,
            ])
            ->assertSessionHas('success', 'Absence reflection submitted for HR approval.');

        $reflectionRequest = AttendanceAbsenceReflectionRequest::query()->firstOrFail();
        $this->assertSame('Pending HR Approval', $reflectionRequest->status);
        $this->assertNull($attendance->fresh()->absence_reflection);

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.absence-reflections.hr-review', $reflectionRequest), [
                'decision' => 'approved',
            ])
            ->assertForbidden();

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.absence-reflections.index'))
            ->assertOk()
            ->assertSee($reflection)
            ->assertSee('Approve for admin');

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.absence-reflections.hr-review', $reflectionRequest), [
                'decision' => 'approved',
            ])
            ->assertSessionHas('success', 'Absence reflection forwarded for final admin approval.');

        $reflectionRequest->refresh();
        $this->assertSame('Pending Admin Approval', $reflectionRequest->status);
        $this->assertSame($hrAdmin->id, $reflectionRequest->hr_reviewed_by);
        $this->assertNull($attendance->fresh()->absence_reflection);

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.absence-reflections.admin-review', $reflectionRequest), [
                'decision' => 'approved',
            ])
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.absence-reflections.index'))
            ->assertOk()
            ->assertSee($reflection)
            ->assertSee($hrAdmin->name)
            ->assertSee('Final approve');

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.absence-reflections.admin-review', $reflectionRequest), [
                'decision' => 'approved',
            ])
            ->assertSessionHas('success', 'Absence reflection approved.');

        $this->assertSame($reflection, $attendance->fresh()->absence_reflection);
        $this->assertDatabaseHas('attendance_absence_reflection_requests', [
            'id' => $reflectionRequest->id,
            'status' => 'Approved',
            'admin_reviewed_by' => $superAdmin->id,
        ]);

        $this->actingAs($employeeUser)
            ->get(route('employee.attendance.index', [
                'date_from' => '2026-10-15',
                'date_to' => '2026-10-15',
            ]))
            ->assertOk()
            ->assertSee($reflection)
            ->assertSee('Approved')
            ->assertDontSee('Submit reflection')
            ->assertDontSee('Submit updated reflection')
            ->assertDontSee('absence-reflection-'.$attendance->id);

        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'I want to change the approved reflection.',
            ])
            ->assertSessionHasErrors('reflection');
        $this->assertSame(1, AttendanceAbsenceReflectionRequest::query()->count());
    }

    public function test_hr_denial_leaves_reflection_unsaved_and_employee_can_resubmit(): void
    {
        [$employeeUser, $hrAdmin, , $attendance] = $this->createUsersAndAttendance();
        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'I had a family emergency.',
            ]);

        $reflectionRequest = AttendanceAbsenceReflectionRequest::query()->firstOrFail();
        $this->actingAs($hrAdmin)
            ->from(route('admin.attendance.absence-reflections.index'))
            ->post(route('admin.attendance.absence-reflections.hr-review', $reflectionRequest), [
                'decision' => 'denied',
            ])
            ->assertSessionHasErrors('decision_reason');

        $this->actingAs($hrAdmin)
            ->from(route('admin.attendance.absence-reflections.index'))
            ->post(route('admin.attendance.absence-reflections.hr-review', $reflectionRequest), [
                'decision' => 'denied',
                'decision_reason' => 'Please provide more information.',
            ])
            ->assertSessionHas('success', 'Absence reflection denied by HR.');

        $this->assertNull($attendance->fresh()->absence_reflection);
        $this->assertDatabaseHas('attendance_absence_reflection_requests', [
            'id' => $reflectionRequest->id,
            'status' => 'Denied by HR',
            'hr_decision_reason' => 'Please provide more information.',
        ]);

        $this->actingAs($employeeUser)
            ->get(route('employee.attendance.index', [
                'date_from' => '2026-10-15',
                'date_to' => '2026-10-15',
            ]))
            ->assertOk()
            ->assertSee('Denied by HR')
            ->assertSee('Please provide more information.')
            ->assertSee('Submit updated reflection');

        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'Here is additional information.',
            ])
            ->assertSessionHas('success', 'Absence reflection submitted for HR approval.');

        $this->assertSame(2, AttendanceAbsenceReflectionRequest::query()->count());
    }

    public function test_submitting_reflection_preserves_the_selected_attendance_date_range(): void
    {
        [$employeeUser, , , $attendance] = $this->createUsersAndAttendance();
        Attendance::create([
            'employee_id' => $attendance->employee_id,
            'attendance_date' => '2026-10-16',
            'status' => 'Present',
            'source' => 'Biometric',
        ]);

        $dateFrom = '2026-10-15';
        $dateTo = '2026-10-16';
        $this->actingAs($employeeUser)
            ->get(route('employee.attendance.index', [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]))
            ->assertOk()
            ->assertSee('name="date_from" value="'.$dateFrom.'"', false)
            ->assertSee('name="date_to" value="'.$dateTo.'"', false);

        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'I had a family emergency.',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ])
            ->assertRedirect(route('employee.attendance.index', [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]));

        $this->actingAs($employeeUser)
            ->get(route('employee.attendance.index', [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]))
            ->assertOk()
            ->assertSee('Oct 15, 2026')
            ->assertSee('Oct 16, 2026');
    }

    public function test_final_admin_denial_keeps_reflection_off_the_attendance_record(): void
    {
        [$employeeUser, $hrAdmin, $superAdmin, $attendance] = $this->createUsersAndAttendance();
        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'I had a family emergency.',
            ]);

        $reflectionRequest = AttendanceAbsenceReflectionRequest::query()->firstOrFail();
        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.absence-reflections.hr-review', $reflectionRequest), [
                'decision' => 'approved',
            ]);

        $reflectionRequest->refresh();
        $this->actingAs($superAdmin)
            ->from(route('admin.attendance.absence-reflections.index'))
            ->post(route('admin.attendance.absence-reflections.admin-review', $reflectionRequest), [
                'decision' => 'denied',
            ])
            ->assertSessionHasErrors('decision_reason');

        $this->actingAs($superAdmin)
            ->from(route('admin.attendance.absence-reflections.index'))
            ->post(route('admin.attendance.absence-reflections.admin-review', $reflectionRequest), [
                'decision' => 'denied',
                'decision_reason' => 'The submitted explanation could not be verified.',
            ])
            ->assertSessionHas('success', 'Absence reflection denied by admin.');

        $this->assertNull($attendance->fresh()->absence_reflection);
        $this->assertDatabaseHas('attendance_absence_reflection_requests', [
            'id' => $reflectionRequest->id,
            'status' => 'Denied by Admin',
            'admin_decision_reason' => 'The submitted explanation could not be verified.',
        ]);
    }

    public function test_employee_can_submit_only_for_their_own_absent_attendance(): void
    {
        [$employeeUser, , , $attendance, $otherAttendance] = $this->createUsersAndAttendance(true);

        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $otherAttendance), [
                'reflection' => 'This belongs to another employee.',
            ])
            ->assertNotFound();

        $attendance->forceFill(['status' => 'Present'])->save();
        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'This record is not absent.',
            ])
            ->assertSessionHasErrors('reflection');

        $attendance->forceFill([
            'status' => 'Absent',
            'attendance_date' => today()->toDateString(),
        ])->save();
        $this->actingAs($employeeUser)
            ->post(route('employee.attendance.absence-reflections.store', $attendance), [
                'reflection' => 'This is for today.',
            ])
            ->assertSessionHasErrors('reflection');

        $this->assertDatabaseCount('attendance_absence_reflection_requests', 0);
    }

    private function createUsersAndAttendance(bool $withOtherAttendance = false): array
    {
        $employeeRole = Role::create(['name' => 'Employee', 'permissions' => []]);
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $superAdminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);

        $employeeUser = User::factory()->create(['role_id' => $employeeRole->id]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);
        $superAdmin = User::factory()->create(['role_id' => $superAdminRole->id]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'employee_id' => 'EMP-ABSENCE-REFLECTION',
            'first_name' => 'Absent',
            'last_name' => 'Employee',
            'email' => 'absence-reflection@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-15',
            'status' => 'Absent',
            'source' => 'Attendance Reconciliation',
        ]);

        $records = [$employeeUser, $hrAdmin, $superAdmin, $attendance];
        if ($withOtherAttendance) {
            $otherEmployee = Employee::create([
                'user_id' => User::factory()->create(['role_id' => $employeeRole->id])->id,
                'employee_id' => 'EMP-OTHER-REFLECTION',
                'first_name' => 'Other',
                'last_name' => 'Employee',
                'email' => 'other-reflection@example.test',
                'joining_date' => '2026-01-01',
            ]);
            $records[] = Attendance::create([
                'employee_id' => $otherEmployee->id,
                'attendance_date' => '2026-10-15',
                'status' => 'Absent',
            ]);
        }

        return $records;
    }
}
