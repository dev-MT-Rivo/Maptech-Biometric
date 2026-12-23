<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\BiometricLog;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class HrAdminDtrAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_admin_can_access_dashboard_and_sees_only_allowed_navigation(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Dashboard');

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin'))
            ->assertOk()
            ->assertSee('HR Admin DTR')
            ->assertSee('Live updates refresh every 30 seconds.')
            ->assertSee('window.setInterval', false)
            ->assertDontSee('Quick Attendance Entry')
            ->assertDontSee('Biometric Devices')
            ->assertSee('Biometrics Logs')
            ->assertDontSee('>Filter</button>', false)
            ->assertSee('data-auto-submit-on-change', false)
            ->assertSee('attendanceFilterForm.requestSubmit()', false)
            ->assertDontSee('Company Profile')
            ->assertDontSee('Activity Logs')
            ->assertDontSee('Settings')
            ->assertDontSee('Roles');
    }

    public function test_overtime_punches_are_separate_from_regular_times_in_dtr_and_receipt(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OT-SEPARATION',
            'first_name' => 'Overtime',
            'last_name' => 'Employee',
            'email' => 'overtime-separation@example.test',
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-12',
            'check_in_time' => '08:00:00',
            'check_out_time' => '16:00:00',
            'status' => 'Present',
            'source' => 'Test',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 16:30:00',
            'status_code' => '4',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 18:00:00',
            'status_code' => '5',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 16:15:00',
            'status_code' => '4',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 18:30:00',
            'status_code' => '5',
        ]);

        $filters = [
            'date_from' => '2026-10-12',
            'date_to' => '2026-10-12',
            'employee_id' => $employee->id,
        ];

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('Overtime Punches')
            ->assertSee('Overtime In')
            ->assertSee('Overtime Out')
            ->assertSee('Overtime Duration (H.MM)')
            ->assertSee('HR Approval')
            ->assertSee('Admin Approval')
            ->assertSee('Pending')
            ->assertSee('08:00:00 AM')
            ->assertSee('04:00:00 PM')
            ->assertSee('04:15:00 PM')
            ->assertSee('06:30:00 PM')
            ->assertDontSee('04:30:00 PM')
            ->assertDontSee('06:00:00 PM')
            ->assertSee('1.30');

        $receiptResponse = $this->actingAs($user)
            ->get(route('admin.attendance.receipt', array_merge($filters, ['scope' => 'single'])))
            ->assertOk()
            ->assertSee('Overtime Punches')
            ->assertSee('04:15:00 PM')
            ->assertSee('06:30:00 PM')
            ->assertDontSee('04:30:00 PM')
            ->assertDontSee('06:00:00 PM')
            ->assertSee('Overtime Duration (H.MM)')
            ->assertSee('HR Approval')
            ->assertSee('Admin Approval')
            ->assertSee('Pending')
            ->assertSee('1.30');

        $receiptContent = $receiptResponse->getContent();
        $this->assertLessThan(
            strpos($receiptContent, 'Overtime Punches'),
            strpos($receiptContent, 'Attendance Detail')
        );
    }

    public function test_overtime_approvals_are_blank_when_there_is_no_complete_punch_pair(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OT-INCOMPLETE',
            'first_name' => 'Incomplete',
            'last_name' => 'Overtime',
            'email' => 'incomplete-overtime@example.test',
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-12',
            'check_in_time' => '08:00:00',
            'check_out_time' => '17:00:00',
            'status' => 'Present',
            'source' => 'Test',
        ]);
        BiometricLog::create([
            'employee_id' => $employee->id,
            'ingest_source' => 'device_pull',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 19:00:00',
            'status_code' => '4',
        ]);

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-12',
                'employee_id' => $employee->id,
            ]))
            ->assertOk()
            ->assertSee('07:00:00 PM')
            ->assertDontSee('Pending');
    }

    public function test_regular_punches_do_not_show_overtime_approval_fields(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-REGULAR-APPROVALS',
            'first_name' => 'Regular',
            'last_name' => 'Employee',
            'email' => 'regular-approvals@example.test',
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-12',
            'check_in_time' => '08:00:00',
            'check_out_time' => '17:00:00',
            'status' => 'Present',
            'source' => 'Test',
            'notes' => 'HR attendance correction (check-out 17:00:00): Manual punch confirmed by supervisor.',
        ]);

        $filters = [
            'date_from' => '2026-10-12',
            'date_to' => '2026-10-12',
            'employee_id' => $employee->id,
        ];

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertDontSee('Check-out Date')
            ->assertSee('Check Out')
            ->assertDontSee('OT Review')
            ->assertDontSee('Source')
            ->assertDontSee('HR:')
            ->assertDontSee('Admin:')
            ->assertSee('RFME Details')
            ->assertSee('Manual punch confirmed by supervisor.');

        $this->actingAs($user)
            ->get(route('admin.attendance.receipt', array_merge($filters, ['scope' => 'single'])))
            ->assertOk()
            ->assertDontSee('HR Approval')
            ->assertDontSee('Admin Approval')
            ->assertSee('RFME Details')
            ->assertSee('Manual punch confirmed by supervisor.');

        $superAdminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $superAdmin = User::factory()->create(['role_id' => $superAdminRole->id]);
        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.index', ['date' => $filters['date_from']]))
            ->assertOk()
            ->assertDontSee('HR:')
            ->assertDontSee('Admin:');
    }

    public function test_dtr_shows_late_and_undertime_duration_in_hours_and_minutes(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $lateAndUndertimeEmployee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-LATE-UNDERTIME',
            'first_name' => 'Late',
            'last_name' => 'Undertime',
            'email' => 'late-undertime@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $overnightEmployee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OVERNIGHT-CHECKOUT',
            'first_name' => 'Overnight',
            'last_name' => 'Checkout',
            'email' => 'overnight-checkout@example.test',
            'joining_date' => '2026-01-01',
        ]);

        $lateAndUndertime = Attendance::create([
            'employee_id' => $lateAndUndertimeEmployee->id,
            'attendance_date' => '2026-10-12',
            'check_in_time' => '08:30:00',
            'check_out_time' => '16:00:00',
            'status' => 'Undertime',
            'source' => 'Test',
        ]);
        $overnightCheckout = Attendance::create([
            'employee_id' => $overnightEmployee->id,
            'attendance_date' => '2026-10-12',
            'check_out_date' => '2026-10-13',
            'check_in_time' => '08:00:00',
            'check_out_time' => '06:00:00',
            'status' => 'Present',
            'source' => 'Test',
        ]);

        $this->assertSame('1.30', $lateAndUndertime->lateUndertimeDuration());
        $this->assertSame('0.00', $overnightCheckout->lateUndertimeDuration());

        $filters = [
            'date_from' => '2026-10-12',
            'date_to' => '2026-10-12',
        ];

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('No. of Hours Undertime')
            ->assertSee('1.30')
            ->assertSee('0.00');

        $this->actingAs($user)
            ->get(route('admin.attendance.receipt', array_merge($filters, ['scope' => 'all'])))
            ->assertOk()
            ->assertSee('No. of Hours Undertime')
            ->assertSee('1.30')
            ->assertSee('0.00');

        $superAdminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $superAdmin = User::factory()->create(['role_id' => $superAdminRole->id]);
        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.index', ['date' => '2026-10-12']))
            ->assertOk()
            ->assertSee('No. of Hours Undertime')
            ->assertSee('1.30')
            ->assertSee('0.00');
    }

    public function test_deactivated_employees_are_excluded_from_attendance_dtr_and_printed_receipt(): void
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $superAdminRole = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);
        $superAdmin = User::factory()->create(['role_id' => $superAdminRole->id]);

        $activeEmployee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-DTR-ACTIVE',
            'first_name' => 'Active',
            'last_name' => 'Dtr',
            'email' => 'active-dtr@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $inactiveEmployee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-DTR-INACTIVE',
            'first_name' => 'Inactive',
            'last_name' => 'Dtr',
            'email' => 'inactive-dtr@example.test',
            'joining_date' => '2026-01-01',
            'is_active' => false,
        ]);

        foreach ([$activeEmployee, $inactiveEmployee] as $employee) {
            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-12',
                'check_in_time' => '08:00:00',
                'check_out_time' => '16:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);
        }

        $filters = [
            'date_from' => '2026-10-12',
            'date_to' => '2026-10-12',
        ];

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('EMP-DTR-ACTIVE')
            ->assertDontSee('EMP-DTR-INACTIVE');

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.receipt', array_merge($filters, ['scope' => 'all'])))
            ->assertOk()
            ->assertSee('EMP-DTR-ACTIVE')
            ->assertDontSee('EMP-DTR-INACTIVE');

        $this->actingAs($superAdmin)
            ->get(route('admin.attendance.index', ['date' => '2026-10-12']))
            ->assertOk()
            ->assertSee('EMP-DTR-ACTIVE')
            ->assertDontSee('EMP-DTR-INACTIVE');

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.hr-admin', array_merge($filters, [
                'employee_id' => $inactiveEmployee->id,
            ])))
            ->assertNotFound();

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.receipt', array_merge($filters, [
                'scope' => 'single',
                'employee_id' => $inactiveEmployee->id,
            ])))
            ->assertNotFound();
    }

    public function test_hr_admin_can_submit_missing_punch_requests_with_a_required_reason(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-HR-FILL-PUNCH',
            'first_name' => 'Punch',
            'last_name' => 'Employee',
            'email' => 'hr-fill-punch@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-09',
            'check_in_time' => '08:00:00',
            'status' => 'Present',
            'source' => 'Attendance Reconciliation',
            'notes' => 'Original attendance note.',
        ]);
        $secondAttendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-10',
            'check_out_time' => '16:00:00',
            'status' => 'Present',
            'source' => 'ZKTeco',
        ]);
        $filters = [
            'date_from' => '2026-10-09',
            'date_to' => '2026-10-10',
            'employee_id' => $employee->id,
        ];

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('Request fill', false)
            ->assertSee('data-time-field="check_out_time"', false)
            ->assertSee('data-time-field="check_in_time"', false)
            ->assertSee('id="missingPunchModal"', false)
            ->assertSee('name="reason"', false)
            ->assertSee('placeholder="Required RFME" required', false);

        $this->actingAs($user)
            ->post(route('admin.attendance.correction-requests.store', $attendance), [
                'time_field' => 'check_out_time',
                'time' => '15:59:59',
                'check_out_date' => '2026-10-09',
                'reason' => '',
            ])
            ->assertSessionHasErrors('reason');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => '08:00:00',
            'check_out_time' => null,
        ]);

        $this->actingAs($user)
            ->from(route('admin.attendance.hr-admin', $filters))
            ->post(route('admin.attendance.correction-requests.store', $attendance), [
                'time_field' => 'check_out_time',
                'time' => '15:59:59',
                'check_out_date' => '2026-10-09',
                'reason' => "Employee forgot to punch out.\nSupervisor confirmed the missed punch.",
            ])
            ->assertRedirect(route('admin.attendance.hr-admin', $filters))
            ->assertSessionHas('success', 'Missing check-out punch submitted for admin approval.');

        $this->assertDatabaseHas('attendances', [
            'id' => $attendance->id,
            'check_in_time' => '08:00:00',
            'check_out_time' => null,
            'source' => 'Attendance Reconciliation',
            'notes' => 'Original attendance note.',
        ]);
        $this->assertDatabaseHas('attendance_correction_requests', [
            'attendance_id' => $attendance->id,
            'time_field' => 'check_out_time',
            'requested_time' => '15:59:59',
            'status' => 'Pending',
        ]);

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('Pending approval');
    }

    public function test_hr_admin_defaults_to_ten_rows_and_can_choose_page_sizes(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-PAGE-SIZE',
            'first_name' => 'Page',
            'last_name' => 'Size',
            'email' => 'page-size@example.test',
            'joining_date' => '2026-01-01',
        ]);

        for ($day = 1; $day <= 21; $day++) {
            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => sprintf('2026-10-%02d', $day),
                'check_in_time' => '08:00:00',
                'check_out_time' => '16:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);
        }

        $filters = [
            'date_from' => '2026-10-01',
            'date_to' => '2026-10-21',
            'employee_id' => $employee->id,
        ];

        $defaultResponse = $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters))
            ->assertOk()
            ->assertSee('value="10" selected', false);

        $this->assertSame(10, $defaultResponse->viewData('attendances')->perPage());
        $this->assertCount(10, $defaultResponse->viewData('attendances')->items());

        foreach ([10 => 10, 20 => 20, 50 => 21, 100 => 21] as $pageSize => $expectedCount) {
            $response = $this->actingAs($user)
                ->get(route('admin.attendance.hr-admin', $filters + ['per_page' => $pageSize]))
                ->assertOk()
                ->assertSee('name="per_page"', false)
                ->assertSee('value="'.$pageSize.'" selected', false);

            $paginator = $response->viewData('attendances');
            $this->assertSame($pageSize, $paginator->perPage());
            $this->assertCount($expectedCount, $paginator->items());
            if ($pageSize === 10) {
                $response->assertSee('per_page=10', false);
            }
        }

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', $filters + ['per_page' => 25]))
            ->assertStatus(422);
    }

    public function test_opening_hr_admin_dtr_queues_recent_attendance_replay_for_push_devices(): void
    {
        Carbon::setTestNow('2026-10-05 13:20:00');
        $serialNumber = 'HR-REPLAY-DEVICE';
        $replayKey = "zkteco.attlog-replay.{$serialNumber}";
        $throttleKey = "zkteco.attlog-auto-refresh.{$serialNumber}";
        Cache::forget($replayKey);
        Cache::forget($throttleKey);

        try {
            BiometricDevice::create([
                'name' => 'Test push device',
                'serial_number' => $serialNumber,
                'sync_mode' => 'push',
                'is_active' => true,
            ]);

            $role = Role::create([
                'name' => 'HR Admin',
                'permissions' => [],
            ]);
            $user = User::factory()->create(['role_id' => $role->id]);

            $this->actingAs($user)
                ->get(route('admin.attendance.hr-admin'))
                ->assertOk();

            $this->assertSame([
                'from' => '2026-09-28',
                'to' => '2026-10-05',
            ], Cache::get($replayKey));

            $this->get('/iclock/getrequest?SN='.$serialNumber)
                ->assertOk()
                ->assertSee('StartTime=2026-09-28 00:00:00', false)
                ->assertSee('EndTime=2026-10-05 23:59:59', false);
        } finally {
            Cache::forget($replayKey);
            Cache::forget($throttleKey);
            Carbon::setTestNow();
        }
    }

    public function test_opening_receipt_queues_replay_for_the_selected_date_range(): void
    {
        Carbon::setTestNow('2026-11-12 18:00:00');
        $serialNumber = 'RECEIPT-REPLAY-DEVICE';
        $replayKey = "zkteco.attlog-replay.{$serialNumber}";
        $throttleKey = "zkteco.attlog-auto-refresh.{$serialNumber}";
        Cache::forget($replayKey);
        Cache::forget($throttleKey);
        Cache::put($replayKey, [
            'from' => '2026-11-05',
            'to' => '2026-11-12',
        ], now()->addDay());
        Cache::put($throttleKey, true, now()->addMinutes(10));

        try {
            BiometricDevice::create([
                'name' => 'Test push device',
                'serial_number' => $serialNumber,
                'sync_mode' => 'push',
                'is_active' => true,
            ]);

            $role = Role::create([
                'name' => 'HR Admin',
                'permissions' => [],
            ]);
            $user = User::factory()->create(['role_id' => $role->id]);

            $this->actingAs($user)
                ->get(route('admin.attendance.receipt', [
                    'scope' => 'all',
                    'date_from' => '2026-11-01',
                    'date_to' => '2026-11-12',
                ]))
                ->assertOk();

            $this->assertSame([
                'from' => '2026-11-01',
                'to' => '2026-11-12',
            ], Cache::get($replayKey));

            $this->get('/iclock/getrequest?SN='.$serialNumber)
                ->assertOk()
                ->assertSee('StartTime=2026-11-01 00:00:00', false)
                ->assertSee('EndTime=2026-11-12 23:59:59', false);
        } finally {
            Cache::forget($replayKey);
            Cache::forget($throttleKey);
            Carbon::setTestNow();
        }
    }

    public function test_hr_admin_cannot_access_super_admin_attendance_or_system_routes(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user);

        foreach ([
            '/admin/attendance',
            '/admin/biometric-devices',
            '/admin/company/profile',
            '/admin/settings',
            '/admin/roles',
            '/admin/activity-logs',
        ] as $path) {
            $this->get($path)->assertForbidden();
        }
    }

    public function test_hr_admin_calendar_marks_weekdays_absent_and_shows_weekend_rest_days_without_saving_them(): void
    {
        Carbon::setTestNow('2026-07-06 09:00:00');

        try {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-CALENDAR-1',
            'first_name' => 'Calendar',
            'last_name' => 'Employee',
            'email' => 'calendar-employee@example.test',
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-03',
            'check_in_time' => '08:00:00',
            'status' => 'Present',
            'source' => 'Test',
        ]);

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-07-01',
                'date_to' => '2026-07-05',
            ]))
            ->assertOk()
            ->assertSee('Daily Attendance Calendar')
            ->assertSee('July 5, 2026')
            ->assertSee('Jul 04, 2026')
            ->assertSee('Jul 05, 2026')
            ->assertSee('Rest Day')
            ->assertSee('Rest Day: 1')
            ->assertSee('Absent: 1')
            ->assertSee('Present: 1');

        $this->assertDatabaseCount('attendances', 3);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-01',
            'status' => 'Absent',
            'source' => 'Attendance Reconciliation',
        ]);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-02',
            'status' => 'Absent',
        ]);
        $this->assertDatabaseMissing('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-04',
        ]);
        $this->assertDatabaseMissing('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-05',
        ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_hr_admin_absence_reconciliation_preserves_attendance_leave_inactive_employees_and_today(): void
    {
        Carbon::setTestNow('2026-10-09 15:00:00');

        try {
            $role = Role::create([
                'name' => 'HR Admin',
                'permissions' => [],
            ]);
            $user = User::factory()->create(['role_id' => $role->id]);
            $activeEmployee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-RECONCILE-ACTIVE',
                'first_name' => 'Active',
                'last_name' => 'Employee',
                'email' => 'reconcile-active@example.test',
                'joining_date' => '2026-01-01',
            ]);
            $inactiveEmployee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-RECONCILE-INACTIVE',
                'first_name' => 'Inactive',
                'last_name' => 'Employee',
                'email' => 'reconcile-inactive@example.test',
                'joining_date' => '2026-01-01',
                'is_active' => false,
            ]);
            $onLeaveEmployee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-RECONCILE-ON-LEAVE',
                'first_name' => 'On Leave',
                'last_name' => 'Employee',
                'email' => 'reconcile-on-leave@example.test',
                'joining_date' => '2026-01-01',
                'employment_status' => 'On Leave',
            ]);
            Attendance::create([
                'employee_id' => $activeEmployee->id,
                'attendance_date' => '2026-10-05',
                'check_in_time' => '08:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);
            Attendance::create([
                'employee_id' => $activeEmployee->id,
                'attendance_date' => '2026-10-08',
                'status' => 'Leave',
                'source' => 'Test',
            ]);

            $this->actingAs($user)
                ->get(route('admin.attendance.hr-admin', [
                    'date_from' => '2026-10-05',
                    'date_to' => '2026-10-09',
                ]))
                ->assertOk()
                ->assertSee('Absent: 1')
                ->assertSee('Leave: 1')
                ->assertSee('Attendance Reconciliation')
                ->assertSee('Active Employee');

            $this->assertDatabaseCount('attendances', 4);
            foreach (['2026-10-06', '2026-10-07'] as $date) {
                $this->assertDatabaseHas('attendances', [
                    'employee_id' => $activeEmployee->id,
                    'attendance_date' => $date,
                    'status' => 'Absent',
                    'source' => 'Attendance Reconciliation',
                ]);
            }
            $this->assertDatabaseMissing('attendances', [
                'employee_id' => $activeEmployee->id,
                'attendance_date' => '2026-10-09',
            ]);
            $this->assertDatabaseMissing('attendances', [
                'employee_id' => $inactiveEmployee->id,
                'attendance_date' => '2026-10-06',
            ]);
            $this->assertDatabaseMissing('attendances', [
                'employee_id' => $onLeaveEmployee->id,
                'attendance_date' => '2026-10-06',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_hr_admin_status_filter_and_summary_include_half_day_records(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-HALF-DAY-1',
            'first_name' => 'Half',
            'last_name' => 'Day',
            'email' => 'half-day-employee@example.test',
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-15',
            'check_in_time' => '13:00:00',
            'status' => 'Half Day',
            'source' => 'Test',
        ]);

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-07-01',
                'date_to' => '2026-07-31',
            ]))
            ->assertOk()
            ->assertSee('value="Half Day"', false)
            ->assertSee('1 record');
    }

    public function test_hr_admin_does_not_generate_placeholder_absent_rows_for_missing_dates(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-07-01',
                'date_to' => '2026-07-31',
            ]))
            ->assertOk()
            ->assertDontSee('DTR status')
            ->assertSee('No saved records');
    }

    public function test_hr_admin_attendance_rows_and_receipt_are_ordered_from_oldest_date_to_latest_date(): void
    {
        Carbon::setTestNow('2026-10-30 17:00:00');

        try {
            $role = Role::create([
                'name' => 'HR Admin',
                'permissions' => [],
            ]);
            $user = User::factory()->create(['role_id' => $role->id]);
            $employee = Employee::create([
                'user_id' => User::factory()->create()->id,
                'employee_id' => 'EMP-ASCENDING-1',
                'first_name' => 'Ascending',
                'last_name' => 'Date',
                'email' => 'ascending-date@example.test',
                'joining_date' => '2026-01-01',
            ]);
            $firstDay = Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-01',
                'check_in_time' => '08:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);
            $lastDay = Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-30',
                'check_in_time' => '08:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);

            $response = $this->actingAs($user)->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-30',
                'employee_id' => $employee->id,
            ]))->assertOk();

            $content = $response->getContent();
            $firstRowPosition = strpos($content, 'id="attendance-'.$firstDay->id.'"');
            $lastRowPosition = strpos($content, 'id="attendance-'.$lastDay->id.'"');

            $this->assertNotFalse($firstRowPosition);
            $this->assertNotFalse($lastRowPosition);
            $this->assertLessThan($lastRowPosition, $firstRowPosition);

            $receiptResponse = $this->actingAs($user)->get(route('admin.attendance.receipt', [
                'scope' => 'all',
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-30',
            ]))->assertOk();
            $receiptRows = substr(
                $receiptResponse->getContent(),
                strpos($receiptResponse->getContent(), '<div class="section-header">Attendance Detail</div>')
            );
            $firstReceiptEmployee = strpos($receiptRows, 'EMP-ASCENDING-1');
            $secondReceiptEmployee = strpos($receiptRows, 'EMP-ASCENDING-1', $firstReceiptEmployee + 1);

            $this->assertNotFalse($firstReceiptEmployee);
            $this->assertNotFalse($secondReceiptEmployee);
            $this->assertLessThan($secondReceiptEmployee, $firstReceiptEmployee);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_employee_attendance_rows_are_ordered_from_oldest_date_to_latest_date(): void
    {
        Carbon::setTestNow('2026-10-30 17:00:00');

        try {
            $role = Role::create([
                'name' => 'Employee',
                'permissions' => [],
            ]);
            $user = User::factory()->create(['role_id' => $role->id]);
            $employee = Employee::create([
                'user_id' => $user->id,
                'employee_id' => 'EMP-EMPLOYEE-ASCENDING',
                'first_name' => 'Employee',
                'last_name' => 'Ascending',
                'email' => 'employee-ascending@example.test',
                'joining_date' => '2026-01-01',
            ]);
            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-01',
                'check_in_time' => '08:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);
            Attendance::create([
                'employee_id' => $employee->id,
                'attendance_date' => '2026-10-30',
                'check_in_time' => '08:00:00',
                'status' => 'Present',
                'source' => 'Test',
            ]);

            $response = $this->actingAs($user)->get(route('employee.attendance.index', [
                'date_from' => '2026-10-01',
                'date_to' => '2026-10-30',
            ]))->assertOk();

            $content = $response->getContent();
            $recordsPosition = strpos($content, 'Attendance Records');
            $recordsContent = substr($content, $recordsPosition);
            $firstDatePosition = strpos($recordsContent, 'Oct 01, 2026');
            $lastDatePosition = strpos($recordsContent, 'Oct 30, 2026');

            $this->assertNotFalse($firstDatePosition);
            $this->assertNotFalse($lastDatePosition);
            $this->assertLessThan($lastDatePosition, $firstDatePosition);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_daily_attendance_rows_are_ordered_by_earliest_check_in_first(): void
    {
        $role = Role::create([
            'name' => 'Super Admin',
            'permissions' => [],
        ]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $earlyEmployee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-EARLY-CHECKIN',
            'first_name' => 'Early',
            'last_name' => 'Checkin',
            'email' => 'early-checkin@example.test',
            'joining_date' => '2026-01-01',
        ]);
        $lateEmployee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-LATE-CHECKIN',
            'first_name' => 'Late',
            'last_name' => 'Checkin',
            'email' => 'late-checkin@example.test',
            'joining_date' => '2026-01-01',
        ]);
        Attendance::create([
            'employee_id' => $lateEmployee->id,
            'attendance_date' => '2026-10-01',
            'check_in_time' => '08:00:00',
            'status' => 'Present',
            'source' => 'Test',
        ]);
        Attendance::create([
            'employee_id' => $earlyEmployee->id,
            'attendance_date' => '2026-10-01',
            'check_in_time' => '07:00:00',
            'status' => 'Present',
            'source' => 'Test',
        ]);

        $response = $this->actingAs($user)->get(route('admin.attendance.index', [
            'date' => '2026-10-01',
        ]))->assertOk();

        $content = $response->getContent();
        $earlyTimePosition = strpos($content, '07:00:00 AM');
        $lateTimePosition = strpos($content, '08:00:00 AM');

        $this->assertNotFalse($earlyTimePosition);
        $this->assertNotFalse($lateTimePosition);
        $this->assertLessThan($lateTimePosition, $earlyTimePosition);
    }
}
