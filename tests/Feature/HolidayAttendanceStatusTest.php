<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\Role;
use App\Models\User;
use App\Services\AttendanceAbsenceReconciler;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class HolidayAttendanceStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_absence_reconciliation_uses_each_holiday_type_as_the_attendance_status(): void
    {
        Carbon::setTestNow('2026-07-09 09:00:00');

        try {
            $employee = $this->createEmployee('EMP-HOLIDAY-STATUS');
            Holiday::create([
                'name' => 'Regular Holiday',
                'date' => '2026-07-06',
                'type' => Holiday::TYPE_REGULAR,
            ]);
            Holiday::create([
                'name' => 'Special Holiday',
                'date' => '2026-07-07',
                'type' => Holiday::TYPE_SPECIAL_NON_WORKING,
            ]);
            $hrAdmin = $this->userWithRole('HR Admin');

            $this->actingAs($hrAdmin)
                ->get(route('admin.attendance.hr-admin', [
                    'date_from' => '2026-07-06',
                    'date_to' => '2026-07-07',
                ]))
                ->assertOk()
                ->assertSee('Regular Holiday')
                ->assertSee('Special Non-Working Holiday')
                ->assertSee('Regular Holiday: 1')
                ->assertSee('Special Non-Working Holiday: 1');

            $this->assertDatabaseHas('attendances', [
                'employee_id' => $employee->id,
                'attendance_date' => '2026-07-06',
                'status' => Holiday::STATUS_REGULAR,
            ]);
            $this->assertDatabaseHas('attendances', [
                'employee_id' => $employee->id,
                'attendance_date' => '2026-07-07',
                'status' => Holiday::STATUS_SPECIAL_NON_WORKING,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_holiday_changes_and_deletions_reclassify_generated_attendance(): void
    {
        Carbon::setTestNow('2026-07-09 09:00:00');

        try {
            $employee = $this->createEmployee('EMP-HOLIDAY-EDIT');
            $holiday = Holiday::create([
                'name' => 'Founding Day',
                'date' => '2026-07-06',
                'type' => Holiday::TYPE_REGULAR,
            ]);
            $reconciler = app(AttendanceAbsenceReconciler::class);

            $reconciler->reconcile('2026-07-06', '2026-07-06');
            $attendance = Attendance::query()->where('employee_id', $employee->id)->firstOrFail();
            $this->assertSame(Holiday::STATUS_REGULAR, $attendance->status);

            $holiday->update(['type' => Holiday::TYPE_SPECIAL_NON_WORKING]);
            $reconciler->reconcile('2026-07-06', '2026-07-06');
            $this->assertSame(Holiday::STATUS_SPECIAL_NON_WORKING, $attendance->fresh()->status);

            $holiday->delete();
            $reconciler->reconcile('2026-07-06', '2026-07-06');
            $this->assertSame('Absent', $attendance->fresh()->status);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_weekend_holidays_replace_rest_day_rows_in_attendance_views(): void
    {
        Carbon::setTestNow('2026-07-09 09:00:00');

        try {
            $employee = $this->createEmployee('EMP-HOLIDAY-WEEKEND');
            Holiday::create([
                'name' => 'Weekend Holiday',
                'date' => '2026-07-04',
                'type' => Holiday::TYPE_SPECIAL_NON_WORKING,
            ]);
            $hrAdmin = $this->userWithRole('HR Admin');

            $this->actingAs($hrAdmin)
                ->get(route('admin.attendance.hr-admin', [
                    'date_from' => '2026-07-04',
                    'date_to' => '2026-07-04',
                ]))
                ->assertOk()
                ->assertSee(Holiday::STATUS_SPECIAL_NON_WORKING);

            $this->assertDatabaseHas('attendances', [
                'employee_id' => $employee->id,
                'attendance_date' => '2026-07-04',
                'status' => Holiday::STATUS_SPECIAL_NON_WORKING,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_imported_punches_update_an_automatically_reconciled_holiday_row(): void
    {
        Carbon::setTestNow('2026-11-12 09:00:00');

        try {
            $employee = $this->createEmployee('EMP-HOLIDAY-PUNCH');
            Holiday::create([
                'name' => 'Regular Holiday',
                'date' => '2026-11-09',
                'type' => Holiday::TYPE_REGULAR,
            ]);
            $admin = $this->userWithRole('Super Admin');
            $device = BiometricDevice::create([
                'name' => 'Holiday Test Terminal',
                'serial_number' => 'HOLIDAY-STATUS-DEVICE',
            ]);

            app(AttendanceAbsenceReconciler::class)->reconcile('2026-11-09', '2026-11-09');
            $holidayAttendance = Attendance::query()->where('employee_id', $employee->id)->firstOrFail();
            $this->assertSame(Holiday::STATUS_REGULAR, $holidayAttendance->status);

            $this->actingAs($admin)
                ->post(route('admin.attendance.import.store'), [
                    'file' => UploadedFile::fake()->createWithContent(
                        'holiday-attendance.dat',
                        "1001\t2026-11-09 08:00:00\t24\t0\t1\t0"
                    ),
                    'device_id' => $device->id,
                ])
                ->assertRedirect(route('admin.attendance.import'));

            $this->assertDatabaseCount('attendances', 1);
            $this->assertDatabaseHas('attendances', [
                'id' => $holidayAttendance->id,
                'status' => 'Present',
                'source' => 'DAT Import',
                'check_in_time' => '08:00:00',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    private function createEmployee(string $employeeId): Employee
    {
        return Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => $employeeId,
            'first_name' => 'Holiday',
            'last_name' => 'Employee',
            'email' => strtolower($employeeId).'@example.test',
            'biometric_id' => '1001',
            'joining_date' => '2026-01-01',
        ]);
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::create(['name' => $roleName, 'permissions' => []]);

        return User::factory()->create(['role_id' => $role->id]);
    }
}
