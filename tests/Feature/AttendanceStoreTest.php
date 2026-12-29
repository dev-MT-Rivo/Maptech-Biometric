<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_entry_adds_another_shift_for_an_existing_employee_date(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ATTENDANCE-STORE',
            'first_name' => 'Attendance',
            'last_name' => 'Employee',
            'email' => 'attendance-store@example.test',
            'joining_date' => '2026-01-01',
        ]);

        DB::table('attendances')->insert([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-07 00:00:00',
            'check_in_time' => '08:01:41',
            'check_out_time' => '11:01:20',
            'status' => 'Present',
            'source' => 'ZKTeco',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($user)
            ->post(route('admin.attendance.store'), [
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-07',
                'check_in_time' => '08:00:11',
                'check_out_time' => '12:00:59',
                'status' => 'Present',
                'source' => 'Manual',
            ])
            ->assertRedirect()
            ->assertSessionHas('success', 'Attendance saved.');

        $this->assertDatabaseCount('attendances', 2);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-07 00:00:00',
            'check_in_time' => '08:01:41',
            'check_out_time' => '11:01:20',
            'source' => 'ZKTeco',
        ]);
        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->where('source', 'Manual')
            ->firstOrFail();
        $this->assertSame('2026-10-07', $attendance->attendance_date->toDateString());
        $this->assertSame('08:00:11', $attendance->check_in_time);
        $this->assertSame('12:00:59', $attendance->check_out_time);

        $this->actingAs($user)
            ->get(route('admin.attendance.index', ['date' => '2026-10-07']))
            ->assertOk()
            ->assertSee('08:00:11 AM')
            ->assertSee('12:00:59 PM')
            ->assertSee('step="1"', false);

        $this->actingAs($user)
            ->post(route('admin.attendance.store'), [
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-07',
                'check_in_time' => '07:15:11.000',
                'check_out_time' => '08:00:00',
                'status' => 'Present',
            ])
            ->assertSessionHasErrors('check_in_time');
    }

    public function test_super_admin_can_edit_an_existing_attendance_record_with_missing_times(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-FILL-MISSING-TIMES',
            'first_name' => 'Missing',
            'last_name' => 'Times',
            'email' => 'missing-times@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-09',
            'status' => 'Absent',
            'source' => 'Attendance Reconciliation',
        ]);

        $this->actingAs($user)
            ->get(route('admin.attendance.edit', $attendance))
            ->assertOk()
            ->assertSee('Edit Attendance');

        $this->actingAs($user)
            ->get(route('admin.attendance.index', ['date' => '2026-10-09']))
            ->assertOk()
            ->assertSee('Edit')
            ->assertDontSee('Fill missing time');

        $this->actingAs($user)
            ->put(route('admin.attendance.update', $attendance), [
                'check_in_time' => '08:15:01',
                'check_out_time' => '15:59:59',
                'status' => 'Absent',
            ])
            ->assertRedirect(route('admin.attendance.index', ['date' => '2026-10-09']))
            ->assertSessionHas('success', 'Attendance record updated.');

        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => '08:15:01',
            'check_out_time' => '15:59:59',
            'check_out_date' => '2026-10-09 00:00:00',
            'status' => 'Undertime',
            'source' => 'Manual',
        ]);
    }

    public function test_super_admin_can_remove_absence_reflection(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-CLEAR-ABSENCE-REFLECTION',
            'first_name' => 'Clear',
            'last_name' => 'Reflection',
            'email' => 'clear-reflection@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-09',
            'status' => 'Absent',
            'source' => 'Manual',
            'absence_reflection' => 'Existing reflection.',
        ]);

        $this->actingAs($user)
            ->put(route('admin.attendance.update', $attendance), [
                'status' => 'Absent',
                'absence_reflection' => '',
            ])
            ->assertRedirect(route('admin.attendance.index', ['date' => '2026-10-09']))
            ->assertSessionHas('success', 'Attendance record updated.');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'absence_reflection' => null,
        ]);
    }

    public function test_manual_attendance_edit_rejects_checkout_before_checkin(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-INVALID-EDIT-TIMES',
            'first_name' => 'Invalid',
            'last_name' => 'Times',
            'email' => 'invalid-edit-times@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-09',
            'check_in_time' => '08:00:00',
            'status' => 'Present',
            'source' => 'Manual',
        ]);

        $this->actingAs($user)
            ->put(route('admin.attendance.update', $attendance), [
                'check_in_time' => '08:00:00',
                'check_out_time' => '07:59:59',
                'status' => 'Present',
            ])
            ->assertSessionHasErrors('check_out_time');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_out_time' => null,
        ]);
    }

    public function test_manual_attendance_can_record_overnight_and_repeated_shifts(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OVERNIGHT-SHIFT',
            'first_name' => 'Overnight',
            'last_name' => 'Employee',
            'email' => 'overnight-shift@example.test',
            'joining_date' => '2026-01-01',
        ]);

        $this->actingAs($user)->post(route('admin.attendance.store'), [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-06',
            'check_in_time' => '07:15:11',
            'check_out_date' => '2026-10-07',
            'check_out_time' => '08:00:11',
            'status' => 'Overtime',
            'overtime_reason' => 'Overnight duty.',
        ])->assertRedirect()->assertSessionHas('success', 'Attendance saved.');

        $this->actingAs($user)->post(route('admin.attendance.store'), [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-08',
            'check_in_time' => '08:01',
            'check_out_time' => '11:01',
            'status' => 'Present',
        ])->assertRedirect()->assertSessionHas('success', 'Attendance saved.');

        $this->actingAs($user)->post(route('admin.attendance.store'), [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-08',
            'check_in_time' => '12:00',
            'check_out_time' => '13:00',
            'status' => 'Present',
        ])->assertRedirect()->assertSessionHas('success', 'Attendance saved.');

        $this->assertDatabaseCount('attendances', 3);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-06 00:00:00',
            'check_out_date' => '2026-10-07 00:00:00',
            'check_in_time' => '07:15:11',
            'check_out_time' => '08:00:11',
            'status' => 'Overtime',
        ]);
        $this->assertSame(2, Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-10-08')
            ->count());

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-10-06',
                'date_to' => '2026-10-08',
            ]))
            ->assertOk()
            ->assertSee('Check-out Date')
            ->assertSee('Oct 07, 2026')
            ->assertSee('07:15:11 AM')
            ->assertSee('08:01:00 AM')
            ->assertSee('12:00:00 PM');
    }

    public function test_manual_attendance_applies_status_and_duration_cutoffs(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-TIME-THRESHOLDS',
            'first_name' => 'Time',
            'last_name' => 'Thresholds',
            'email' => 'time-thresholds@example.test',
            'joining_date' => '2026-01-01',
        ]);

        foreach ([
            ['2026-10-12', '08:14:59', '17:00:00', null, 'Present'],
            ['2026-10-13', '08:15:00', '17:00:00', null, 'Present'],
            ['2026-10-14', '08:16:00', '17:00:00', null, 'Present'],
            ['2026-10-15', '08:16:01', '17:00:00', null, 'Late'],
            ['2026-10-16', '08:00:00', '16:59:59', null, 'Undertime'],
            ['2026-10-17', '08:15:00', '16:00:00', null, 'Undertime'],
            ['2026-10-18', '08:10:00', '08:00:00', '2026-10-19', 'Present'],
        ] as [$date, $checkIn, $checkOut, $checkOutDate, $expectedStatus]) {
            $this->actingAs($user)->post(route('admin.attendance.store'), [
                'employee_id' => $employee->id,
                'attendance_date' => $date,
                'check_in_time' => $checkIn,
                'check_out_time' => $checkOut,
                'check_out_date' => $checkOutDate,
                'status' => 'Present',
            ])->assertSessionHas('success', 'Attendance saved.');

            $this->assertDatabaseHas('attendances', [
                'employee_id' => $employee->id,
                'attendance_date' => $date . ' 00:00:00',
                'status' => $expectedStatus,
            ]);

            $attendance = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $date)
                ->firstOrFail();

            if ($date === '2026-10-13') {
                $this->assertSame('0.00', $attendance->lateUndertimeDuration());
            } elseif ($date === '2026-10-17') {
                $this->assertSame('1.00', $attendance->lateUndertimeDuration());
            }
        }
    }

    public function test_migration_reclassifies_existing_attendance_using_updated_cutoffs(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-STATUS-BACKFILL',
            'first_name' => 'Status',
            'last_name' => 'Backfill',
            'email' => 'status-backfill@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $lateCheckIn = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-19',
            'check_in_time' => '10:48:58',
            'check_out_time' => '17:09:48',
            'status' => 'Late',
        ]);
        $earlyCheckout = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-20',
            'check_in_time' => '08:00:00',
            'check_out_time' => '16:59:59',
            'status' => 'Present',
        ]);
        $gracePeriodCheckIn = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-21',
            'check_in_time' => '08:16:00',
            'check_out_time' => '17:00:00',
            'status' => 'Undertime',
        ]);
        $manualHalfDay = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-22',
            'check_in_time' => '08:00:00',
            'check_out_time' => '17:00:00',
            'status' => 'Half Day',
        ]);
        $previouslyAutomaticHalfDay = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-23',
            'check_in_time' => '13:00:00',
            'check_out_time' => '17:00:00',
            'status' => 'Half Day',
        ]);

        $migration = require database_path('migrations/2026_12_29_085500_reclassify_attendance_status_cutoffs.php');
        $migration->up();

        $this->assertSame('Late', $lateCheckIn->fresh()->status);
        $this->assertSame('Undertime', $earlyCheckout->fresh()->status);
        $this->assertSame('Present', $gracePeriodCheckIn->fresh()->status);
        $this->assertSame('Half Day', $manualHalfDay->fresh()->status);
        $this->assertSame('Half Day', $previouslyAutomaticHalfDay->fresh()->status);
    }

    public function test_overnight_shift_prevents_absence_reconciliation_on_checkout_date(): void
    {
        Carbon::setTestNow('2026-10-09 09:00:00');

        try {
            $employee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-OVERNIGHT-ABSENCE',
                'first_name' => 'Overnight',
                'last_name' => 'Worker',
                'email' => 'overnight-absence@example.test',
                'joining_date' => '2026-01-01',
            ]);

            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-06',
                'check_out_date' => '2026-10-07',
                'check_in_time' => '07:15',
                'check_out_time' => '08:00',
                'status' => 'Overtime',
                'source' => 'Manual',
            ]);

            app(\App\Services\AttendanceAbsenceReconciler::class)
                ->reconcile('2026-10-07', '2026-10-07');

            $this->assertDatabaseCount('attendances', 1);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_reconciliation_removes_generated_absence_when_attendance_is_later_recorded(): void
    {
        Carbon::setTestNow('2026-10-09 09:00:00');

        try {
            $employee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-STALE-ABSENCE',
                'first_name' => 'Stale',
                'last_name' => 'Absence',
                'email' => 'stale-absence@example.test',
                'joining_date' => '2026-01-01',
            ]);

            DB::table('attendances')->insert([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-06',
                'check_in_time' => null,
                'check_out_time' => null,
                'status' => 'Absent',
                'source' => 'Attendance Reconciliation',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-06',
                'check_in_time' => '07:15:11',
                'check_out_time' => '08:00:11',
                'status' => 'Present',
                'source' => 'Manual',
            ]);

            app(\App\Services\AttendanceAbsenceReconciler::class)
                ->reconcile('2026-10-06', '2026-10-06');

            $this->assertDatabaseCount('attendances', 1);
            $this->assertDatabaseHas('attendances', [
                'employee_id' => $employee->id,
                'status' => 'Present',
                'source' => 'Manual',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_super_admin_can_delete_one_attendance_shift_without_deleting_other_shifts_that_day(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-DELETE-SHIFT',
            'first_name' => 'Delete',
            'last_name' => 'Shift',
            'email' => 'delete-shift@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $firstShift = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-08',
            'check_in_time' => '08:01',
            'check_out_time' => '11:01',
            'status' => 'Present',
            'source' => 'Manual',
        ]);
        $secondShift = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-08',
            'check_in_time' => '12:00',
            'check_out_time' => '13:00',
            'status' => 'Present',
            'source' => 'Manual',
        ]);

        $this->actingAs($user)
            ->delete(route('admin.attendance.destroy', $firstShift))
            ->assertRedirect(route('admin.attendance.index', ['date' => '2026-10-08']))
            ->assertSessionHas('success', 'Attendance record deleted.');

        $this->assertDatabaseMissing('attendances', ['id' => $firstShift->id]);
        $this->assertDatabaseHas('attendances', ['id' => $secondShift->id]);
        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendance_absence_suppressions', [
            'employee_id' => $firstShift->employee_id,
            'attendance_date' => '2026-10-08',
        ]);
    }

    public function test_hr_admin_cannot_edit_or_delete_attendance_records(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-DELETE-ACCESS',
            'first_name' => 'Delete',
            'last_name' => 'Access',
            'email' => 'delete-access@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-08',
            'check_in_time' => '08:01',
            'status' => 'Present',
            'source' => 'Manual',
        ]);

        $this->actingAs($user)
            ->get(route('admin.attendance.edit', $attendance))
            ->assertForbidden();

        $this->actingAs($user)
            ->put(route('admin.attendance.update', $attendance), [
                'status' => 'Present',
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->delete(route('admin.attendance.destroy', $attendance))
            ->assertForbidden();

        $this->assertDatabaseHas('attendances', ['id' => $attendance->id]);
    }

    public function test_deleted_attendance_does_not_reappear_as_a_blank_absence(): void
    {
        Carbon::setTestNow('2026-10-19 11:30:00');

        try {
            $role = Role::create([
                'name' => 'Super Admin',
                'permissions' => [],
            ]);
            $user = User::factory()->create(['role_id' => $role->id]);
            $employee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-DELETE-ABSENCE',
                'first_name' => 'Delete',
                'last_name' => 'Absence',
                'email' => 'delete-absence@example.test',
                'joining_date' => '2026-01-01',
            ]);
            $attendance = Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-08',
                'check_in_time' => '08:00:00',
                'status' => 'Present',
                'source' => 'Manual',
            ]);

            $this->actingAs($user)
                ->delete(route('admin.attendance.destroy', $attendance))
                ->assertRedirect(route('admin.attendance.index', ['date' => '2026-10-08']))
                ->assertSessionHas('success', 'Attendance record deleted.');

            $this->get(route('admin.attendance.index', ['date' => '2026-10-08']))
                ->assertOk();

            $this->assertDatabaseCount('attendances', 0);
        } finally {
            Carbon::setTestNow();
        }
    }
}
