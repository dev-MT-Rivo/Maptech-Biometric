<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricLog;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OvertimeApprovalWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_overtime_requires_hr_approval_before_admin_and_prints_both_stages(): void
    {
        [$hrAdmin, $superAdmin] = $this->createApprovers();
        $employee = $this->createEmployee();
        $attendance = $this->createOvertimeAttendance($employee);
        $filters = [
            'date_from' => $attendance->attendance_date->toDateString(),
            'date_to' => $attendance->attendance_date->toDateString(),
            'employee_id' => $employee->id,
        ];

        $this->actingAs($superAdmin)
            ->from(route('admin.attendance.hr-admin', $filters))
            ->post(route('admin.attendance.overtime-review', $attendance), [
                'decision' => 'approved',
                'reason' => 'Admin reviewed.',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'HR must approve the overtime before Admin can review it.');

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.overtime-hr-review', $attendance), [
                'decision' => 'approved',
                'reason' => 'HR verified the request.',
            ])
            ->assertForbidden();

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('OT Review')
            ->assertSee('HR:')
            ->assertSee('HR Approve')
            ->assertDontSee('Admin Approve');

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.overtime-hr-review', $attendance), [
                'decision' => 'approved',
                'reason' => 'HR verified the request.',
            ])
            ->assertRedirect();

        $attendance->refresh();
        $this->assertSame('Approved', $attendance->overtime_hr_approval_status);
        $this->assertSame('Pending', $attendance->overtime_approval_status);
        $this->assertSame($hrAdmin->id, $attendance->overtime_hr_approved_by);
        $this->assertNull($attendance->overtime_approved_by);

        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.index', ['date' => $filters['date_from']]))
            ->assertOk()
            ->assertSee('Overtime Approval')
            ->assertSee('Admin review reason');

        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => $filters['date_from'].' 19:00:00',
            'status_code' => '4',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => $filters['date_from'].' 20:30:00',
            'status_code' => '5',
        ]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.receipt', array_merge($filters, ['scope' => 'single'])))
            ->assertOk()
            ->assertSee('Overtime Punches')
            ->assertSee('HR Approval')
            ->assertSee('Admin Approval')
            ->assertSee('Approved')
            ->assertSee('Pending');

        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('Admin Approve')
            ->assertDontSee('HR Approve');

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.overtime-review', $attendance), [
                'decision' => 'approved',
                'reason' => 'Admin reviewed.',
            ])
            ->assertForbidden();

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.overtime-review', $attendance), [
                'decision' => 'approved',
                'reason' => 'Admin reviewed.',
            ])
            ->assertRedirect();

        $attendance->refresh();
        $this->assertSame('Approved', $attendance->overtime_hr_approval_status);
        $this->assertSame('Approved', $attendance->overtime_approval_status);
        $this->assertSame($superAdmin->id, $attendance->overtime_approved_by);
    }

    public function test_hr_rejection_blocks_admin_approval_and_is_reported_in_print(): void
    {
        [$hrAdmin, $superAdmin] = $this->createApprovers();
        $employee = $this->createEmployee();
        $attendance = $this->createOvertimeAttendance($employee);
        $filters = [
            'date_from' => $attendance->attendance_date->toDateString(),
            'date_to' => $attendance->attendance_date->toDateString(),
            'employee_id' => $employee->id,
        ];

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.overtime-hr-review', $attendance), [
                'decision' => 'rejected',
                'reason' => 'Insufficient justification.',
            ])
            ->assertRedirect();

        $attendance->refresh();
        $this->assertSame('Rejected', $attendance->overtime_hr_approval_status);
        $this->assertSame('Blocked', $attendance->overtime_approval_status);
        $this->assertSame('Present', $attendance->status);

        $this->actingAs($superAdmin)
            ->from(route('admin.attendance.hr-admin', $filters))
            ->post(route('admin.attendance.overtime-review', $attendance), [
                'decision' => 'approved',
                'reason' => 'Admin reviewed.',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'HR must approve the overtime before Admin can review it.');

        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => $filters['date_from'].' 19:00:00',
            'status_code' => '4',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => $filters['date_from'].' 20:30:00',
            'status_code' => '5',
        ]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.receipt', array_merge($filters, ['scope' => 'single'])))
            ->assertOk()
            ->assertSee('Overtime Punches')
            ->assertSee('Rejected')
            ->assertSee('Blocked');
    }

    public function test_new_manual_overtime_starts_pending_at_both_approval_stages(): void
    {
        [, $superAdmin] = $this->createApprovers();
        $employee = $this->createEmployee();
        $date = now()->toDateString();

        $this->actingAs($superAdmin)
            ->post(route('admin.attendance.store'), [
                'employee_id' => $employee->id,
                'attendance_date' => $date,
                'check_in_time' => '08:00:00',
                'check_out_time' => '18:30:00',
                'status' => 'Overtime',
                'overtime_reason' => 'Approved extra work.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => $date.' 00:00:00',
            'status' => 'Overtime',
            'overtime_hr_approval_status' => 'Pending',
            'overtime_approval_status' => 'Pending',
        ]);
    }

    private function createApprovers(): array
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $superAdminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);

        return [
            User::factory()->create(['role_id' => $hrRole->id]),
            User::factory()->create(['role_id' => $superAdminRole->id]),
        ];
    }

    private function createEmployee(): Employee
    {
        $user = User::factory()->create();

        return Employee::create([
            'user_id' => $user->id,
            'employee_id' => 'EMP-OT-WORKFLOW',
            'first_name' => 'Overtime',
            'last_name' => 'Workflow',
            'email' => $user->email,
            'joining_date' => '2026-01-01',
        ]);
    }

    private function createOvertimeAttendance(Employee $employee): Attendance
    {
        return Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => now()->toDateString(),
            'check_in_time' => '08:00:00',
            'check_out_time' => '18:30:00',
            'status' => 'Overtime',
            'source' => 'Test',
            'overtime_reason' => 'Extra work requested.',
            'overtime_hr_approval_status' => 'Pending',
            'overtime_approval_status' => 'Pending',
        ]);
    }
}
