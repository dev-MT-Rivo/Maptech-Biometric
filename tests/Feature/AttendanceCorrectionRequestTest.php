<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\AttendanceCorrectionRequest;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceCorrectionRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_approval_is_required_before_a_requested_punch_changes_attendance(): void
    {
        [$hrAdmin, $superAdmin, $attendance] = $this->createUsersAndAttendance();

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.correction-requests.store', $attendance), [
                'time_field' => 'check_in_time',
                'time' => '08:15:00',
                'reason' => 'Employee reported a missed check-in.',
            ])
            ->assertSessionHas('success', 'Missing check-in punch submitted for admin approval.');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => null,
            'check_out_time' => null,
        ]);

        $correctionRequest = AttendanceCorrectionRequest::query()->firstOrFail();
        $this->assertSame('Pending', $correctionRequest->status);

        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.correction-requests.index'))
            ->assertOk()
            ->assertSee('Missing Punch Requests')
            ->assertSee('Employee reported a missed check-in.')
            ->assertSee('Approve')
            ->assertSee('Deny');

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.correction-requests.review', $correctionRequest), [
                'decision' => 'approved',
            ])
            ->assertSessionHas('success', 'Attendance correction request approved.');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => '08:15:00',
            'check_out_time' => null,
            'notes' => 'HR attendance correction (check-in 08:15:00): Employee reported a missed check-in.',
        ]);
        $this->assertDatabaseHas('attendance_correction_requests', [
            'id' => $correctionRequest->id,
            'status' => 'Approved',
            'reviewed_by' => $superAdmin->id,
        ]);
    }

    public function test_denied_request_does_not_change_attendance_and_can_be_seen_by_hr(): void
    {
        [$hrAdmin, $superAdmin, $attendance] = $this->createUsersAndAttendance();
        $correctionRequest = AttendanceCorrectionRequest::create([
            'attendance_id' => $attendance->id,
            'requested_by' => $hrAdmin->id,
            'time_field' => 'check_out_time',
            'requested_time' => '16:30:00',
            'check_out_date' => '2026-10-09',
            'reason' => 'Employee said they worked late.',
            'status' => 'Pending',
        ]);

        $this->actingAs($superAdmin)
            ->from(route('admin.attendance.correction-requests.index'))
            ->post(route('admin.attendance.correction-requests.review', $correctionRequest), [
                'decision' => 'denied',
                'decision_reason' => 'The supervisor could not confirm the hours.',
            ])
            ->assertSessionHas('success', 'Attendance correction request denied.');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => null,
            'check_out_time' => null,
        ]);
        $this->assertDatabaseHas('attendance_correction_requests', [
            'id' => $correctionRequest->id,
            'status' => 'Denied',
            'decision_reason' => 'The supervisor could not confirm the hours.',
        ]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-10-09',
                'date_to' => '2026-10-09',
                'employee_id' => $attendance->employee_id,
            ]))
            ->assertOk()
            ->assertSee('Request denied')
            ->assertSee('The supervisor could not confirm the hours.');
    }

    public function test_super_admin_can_approve_a_missing_checkout_and_update_its_status(): void
    {
        [$hrAdmin, $superAdmin, $attendance] = $this->createUsersAndAttendance();
        $attendance->forceFill(['check_in_time' => '08:00:00'])->save();

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.correction-requests.store', $attendance), [
                'time_field' => 'check_out_time',
                'time' => '15:59:00',
                'check_out_date' => '2026-10-09',
                'reason' => 'Employee forgot to punch out.',
            ])
            ->assertSessionHas('success', 'Missing check-out punch submitted for admin approval.');

        $correctionRequest = AttendanceCorrectionRequest::query()->firstOrFail();
        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.correction-requests.review', $correctionRequest), [
                'decision' => 'approved',
            ])
            ->assertSessionHas('success', 'Attendance correction request approved.');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => '08:00:00',
            'check_out_time' => '15:59:00',
            'status' => 'Undertime',
            'notes' => 'HR attendance correction (check-out 15:59:00): Employee forgot to punch out.',
        ]);
        $this->assertSame('2026-10-09', $attendance->fresh()->check_out_date->toDateString());
    }

    public function test_hr_cannot_decide_requests_and_super_admin_cannot_submit_them(): void
    {
        [$hrAdmin, $superAdmin, $attendance] = $this->createUsersAndAttendance();
        $correctionRequest = AttendanceCorrectionRequest::create([
            'attendance_id' => $attendance->id,
            'requested_by' => $hrAdmin->id,
            'time_field' => 'check_in_time',
            'requested_time' => '08:00:00',
            'reason' => 'Missed punch.',
            'status' => 'Pending',
        ]);

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.correction-requests.store', $attendance), [])
            ->assertForbidden();

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.correction-requests.review', $correctionRequest), [
                'decision' => 'approved',
            ])
            ->assertForbidden();
    }

    private function createUsersAndAttendance(): array
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $superAdminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);
        $superAdmin = User::factory()->create(['role_id' => $superAdminRole->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-CORRECTION-REQUEST',
            'first_name' => 'Request',
            'last_name' => 'Employee',
            'email' => 'correction-request@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-09',
            'check_out_time' => null,
            'status' => 'Present',
            'source' => 'ZKTeco',
        ]);

        return [$hrAdmin, $superAdmin, $attendance];
    }
}
