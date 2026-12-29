<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use App\Services\ZktecoAttendanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class BiometricAttendanceSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_device_replay_window_includes_previous_month_checkouts(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');
        Cache::forget('zkteco.query-attlog.test-device');
        BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'test-device',
            'sync_mode' => 'push',
        ]);

        try {
            $this->get('/iclock/getrequest?SN=test-device')
                ->assertOk()
                ->assertSee('C:1:DATA QUERY ATTLOG StartTime=', false)
                ->assertSee('StartTime=2026-09-24 00:00:00', false)
                ->assertSee("\tEndTime=", false)
                ->assertSee('EndTime=2026-10-01 09:00:00', false);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_unknown_iClock_serial_cannot_reassign_a_registered_device(): void
    {
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'REGISTERED-SERIAL',
            'sync_mode' => 'push',
        ]);

        $this->get('/iclock/cdata?SN=browser-request')
            ->assertOk()
            ->assertSee('GET OPTION FROM: browser-request', false)
            ->assertSee('ATTLOGStamp=0', false)
            ->assertSee('OPERLOGStamp=9999', false)
            ->assertSee('TransFlag=1111000000', false);

        $this->assertDatabaseHas('biometric_devices', [
            'id' => $device->id,
            'serial_number' => 'REGISTERED-SERIAL',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=browser-request&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: "12345\t2026-07-01 08:00:00\t24\t0\t1\t0"
        )->assertOk();

        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_adms_batch_merges_multiple_scans_for_the_same_employee_and_date(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ADMS-BATCH',
            'first_name' => 'Batch',
            'last_name' => 'Employee',
            'email' => 'batch-employee@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54321',
        ]);
        BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'BATCH-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=BATCH-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: implode("\r\n", [
                "54321\t2026-07-06 08:40:00\t24\t0\t1\t0",
                "54321\t2026-07-06 08:05:00\t24\t0\t1\t0",
                "54321\t2026-07-06 18:20:00\t24\t1\t1\t0",
            ])
        )->assertOk();

        $this->assertDatabaseCount('attendances', 1);
        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-07-06')
            ->firstOrFail();

        $this->assertSame('08:05:00', $attendance->check_in_time);
        $this->assertSame('18:20:00', $attendance->check_out_time);
        $this->assertSame('Overtime', $attendance->status);
        $this->assertSame('Pending', $attendance->overtime_hr_approval_status);
        $this->assertSame('Pending', $attendance->overtime_approval_status);
    }

    public function test_overtime_requires_checkout_strictly_after_six_pm(): void
    {
        $this->assertFalse(Attendance::isOvertimeCheckout('17:59:59'));
        $this->assertFalse(Attendance::isOvertimeCheckout('18:00:00'));
        $this->assertFalse(Attendance::isOvertimeCheckout('18:00:00.000'));
        $this->assertTrue(Attendance::isOvertimeCheckout('18:00:00.001'));
        $this->assertTrue(Attendance::isOvertimeCheckout('18:00:01'));
    }

    public function test_sync_clears_stale_auto_overtime_when_checkout_is_before_six_pm(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-STALE-OVERTIME',
            'first_name' => 'Stale',
            'last_name' => 'Overtime',
            'email' => 'stale-overtime@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54329',
        ]);
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'STALE-OVERTIME-DEVICE',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-12',
            'check_in_time' => '06:47:37',
            'check_out_time' => '17:10:17',
            'status' => 'Overtime',
            'source' => $device->name,
            'overtime_approval_status' => 'Pending',
            'overtime_reason' => 'Auto-detected from checkout time.',
        ]);

        app(ZktecoAttendanceService::class)->processLogs($device, [[
            'biometric_id' => '54329',
            'timestamp' => '2026-11-12 17:10:17',
            'status' => 1,
        ]]);

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-11-12')
            ->firstOrFail();

        $this->assertSame('Present', $attendance->status);
        $this->assertNull($attendance->overtime_approval_status);
        $this->assertNull($attendance->overtime_reason);
    }

    public function test_migration_reclassifies_existing_auto_overtime_below_six_pm(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-MIGRATED-OVERTIME',
            'first_name' => 'Migrated',
            'last_name' => 'Overtime',
            'email' => 'migrated-overtime@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54330',
        ]);
        $attendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-12',
            'check_in_time' => '06:47:37',
            'check_out_time' => '17:10:17',
            'status' => 'Overtime',
            'overtime_approval_status' => 'Pending',
            'overtime_reason' => 'Auto-detected from checkout time.',
        ]);

        $migration = require database_path('migrations/2026_11_13_130500_normalize_auto_overtime_cutoff.php');
        $migration->up();
        $attendance->refresh();

        $this->assertSame('Present', $attendance->status);
        $this->assertNull($attendance->overtime_approval_status);
        $this->assertNull($attendance->overtime_reason);
    }

    public function test_adms_recognizes_status_before_verification_in_full_attlog_rows(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ADMS-STATUS-FIRST',
            'first_name' => 'Status',
            'last_name' => 'First',
            'email' => 'status-first@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54325',
        ]);
        BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'STATUS-FIRST-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=STATUS-FIRST-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: implode("\r\n", [
                "54325\t2026-07-07 08:00:00\t0\t1\t1\t0",
                "54325\t2026-07-07 17:00:00\t1\t1\t1\t0",
            ])
        )->assertOk();

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-07-07')
            ->firstOrFail();

        $this->assertSame('08:00:00', $attendance->check_in_time);
        $this->assertSame('17:00:00', $attendance->check_out_time);
    }

    public function test_adms_records_morning_checkout_without_replacing_existing_checkin(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ADMS-MORNING-PUNCH',
            'first_name' => 'Morning',
            'last_name' => 'Punch',
            'email' => 'morning-punch@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54326',
        ]);
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'MORNING-PUNCH-DEVICE',
            'sync_mode' => 'push',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-08',
            'check_in_time' => '07:26:52',
            'status' => 'Present',
            'source' => $device->name,
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=MORNING-PUNCH-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: "54326\t2026-07-08 08:14:00\t1\t1\t1\t0"
        )->assertOk();

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-07-08')
            ->firstOrFail();

        $this->assertSame('07:26:52', $attendance->check_in_time);
        $this->assertSame('08:14:00', $attendance->check_out_time);
        $this->assertSame('2026-07-08', $attendance->check_out_date->toDateString());
    }

    public function test_adms_replay_clears_a_stale_checkin_matching_the_checkout_punch(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ADMS-STALE-CHECKIN',
            'first_name' => 'Stale',
            'last_name' => 'Checkin',
            'email' => 'stale-checkin@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54329',
        ]);
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'STALE-CHECKIN-DEVICE',
            'sync_mode' => 'push',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-08',
            'check_in_time' => '08:15:11',
            'status' => 'Present',
            'source' => $device->name,
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=STALE-CHECKIN-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: "54329\t2026-07-08 08:15:11\t1\t1\t1\t0"
        )->assertOk();

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-07-08')
            ->firstOrFail();

        $this->assertNull($attendance->check_in_time);
        $this->assertSame('08:15:11', $attendance->check_out_time);
        $this->assertSame('Undertime', $attendance->status);
    }

    public function test_shared_sync_clears_a_stale_checkin_matching_the_checkout_punch(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-SYNC-MORNING-PUNCH',
            'first_name' => 'Sync',
            'last_name' => 'Morning',
            'email' => 'sync-morning@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54327',
        ]);
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'SYNC-MORNING-DEVICE',
            'sync_mode' => 'pull',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-07-09',
            'check_in_time' => '07:10:30',
            'check_out_date' => '2026-07-09',
            'check_out_time' => '07:10:30',
            'status' => 'Undertime',
            'source' => $device->name,
        ]);

        app(ZktecoAttendanceService::class)->processLogs($device, [[
            'biometric_id' => '54327',
            'timestamp' => '2026-07-09 07:10:30',
            'status' => 1,
        ]]);

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-07-09')
            ->firstOrFail();

        $this->assertNull($attendance->check_in_time);
        $this->assertSame('07:10:30', $attendance->check_out_time);
        $this->assertSame('2026-07-09', $attendance->check_out_date->toDateString());
    }

    public function test_migration_repairs_existing_zkteco_morning_checkout_only_records(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OLD-MORNING-PUNCH',
            'first_name' => 'Old',
            'last_name' => 'Punch',
            'email' => 'old-punch@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54328',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-10',
            'check_out_date' => '2026-11-10',
            'check_out_time' => '08:16:17',
            'status' => 'Undertime',
            'source' => 'ZKTeco',
        ]);

        $migration = require database_path('migrations/2026_11_10_093500_repair_morning_zkteco_checkouts.php');
        $migration->up();

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-11-10')
            ->firstOrFail();

        $this->assertSame('08:16:17', $attendance->check_in_time);
        $this->assertNull($attendance->check_out_time);
        $this->assertNull($attendance->check_out_date);
        $this->assertSame('Late', $attendance->status);
    }

    public function test_adms_marks_late_checkin_and_early_checkout_as_undertime(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ADMS-UNDERTIME',
            'first_name' => 'Early',
            'last_name' => 'Checkout',
            'email' => 'early-checkout@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54322',
        ]);
        BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'UNDERTIME-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=UNDERTIME-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: implode("\r\n", [
                "54322\t2026-10-16 08:15:01\t24\t0\t1\t0",
                "54322\t2026-10-16 15:59:59\t24\t1\t1\t0",
            ])
        )->assertOk();

        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-16 00:00:00',
            'check_in_time' => '08:15:01',
            'check_out_time' => '15:59:59',
            'status' => 'Undertime',
        ]);
    }

    public function test_adms_keeps_next_day_checkout_on_its_own_calendar_day(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OVERNIGHT',
            'first_name' => 'Overnight',
            'last_name' => 'Employee',
            'email' => 'overnight-employee@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54323',
        ]);
        BiometricDevice::create([
            'name' => 'Overnight device',
            'serial_number' => 'OVERNIGHT-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=OVERNIGHT-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: implode("\r\n", [
                "54323\t2026-10-27 08:00:00\t24\t0\t1\t0",
                "54323\t2026-10-28 04:00:00\t24\t1\t1\t0",
            ])
        )->assertOk();

        $this->assertDatabaseCount('attendances', 2);
        $october27 = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-10-27')
            ->firstOrFail();
        $october28 = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-10-28')
            ->firstOrFail();
        $this->assertSame('08:00:00', $october27->check_in_time);
        $this->assertNull($october27->check_out_time);
        $this->assertNull($october27->check_out_date);
        $this->assertNull($october28->check_in_time);
        $this->assertSame('04:00:00', $october28->check_out_time);
    }

    public function test_adms_detaches_an_exact_next_day_checkin_misfiled_as_previous_day_checkout(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-OVERNIGHT-DUPLICATE',
            'first_name' => 'Overnight',
            'last_name' => 'Duplicate',
            'email' => 'overnight-duplicate@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54324',
        ]);
        BiometricDevice::create([
            'name' => 'Overnight duplicate device',
            'serial_number' => 'OVERNIGHT-DUPLICATE-DEVICE',
            'sync_mode' => 'push',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-27',
            'check_in_time' => '07:57:58',
            'check_out_date' => '2026-10-28',
            'check_out_time' => '00:14:14',
            'status' => 'Present',
            'source' => 'Overnight duplicate device',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-28',
            'check_out_date' => '2026-10-28',
            'check_out_time' => '00:14:21',
            'status' => 'Present',
            'source' => 'Overnight duplicate device',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=OVERNIGHT-DUPLICATE-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: implode("\r\n", [
                "54324\t2026-10-28 00:14:14\t24\t0\t1\t0",
                "54324\t2026-10-28 00:14:21\t24\t1\t1\t0",
            ])
        )->assertOk();

        $this->assertDatabaseCount('attendances', 2);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-27 00:00:00',
            'check_in_time' => '07:57:58',
            'check_out_date' => null,
            'check_out_time' => null,
        ]);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-28 00:00:00',
            'check_in_time' => '00:14:14',
            'check_out_date' => '2026-10-28 00:00:00',
            'check_out_time' => '00:14:21',
        ]);
    }

    public function test_queued_historical_replay_is_returned_to_the_registered_device(): void
    {
        Carbon::setTestNow('2026-10-02 13:00:00');
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'REPLAY-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->artisan('biometric:replay-attendance', [
            'device' => $device->id,
            'from' => '2026-07-01',
            'to' => '2026-07-31',
        ])->assertSuccessful();

        $this->get('/iclock/getrequest?SN=REPLAY-DEVICE')
            ->assertOk()
            ->assertSee('C:1:DATA QUERY ATTLOG StartTime=2026-07-01 00:00:00'."\t".'EndTime=2026-07-31 23:59:59', false)
            ->assertSee('StartTime=2026-07-01 00:00:00', false)
            ->assertSee('EndTime=2026-07-31 23:59:59', false);

        $this->assertNull(Cache::get('zkteco.attlog-replay.REPLAY-DEVICE'));
        Carbon::setTestNow();
    }

    public function test_queued_user_fetch_is_returned_to_the_registered_device(): void
    {
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'USERINFO-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->artisan('biometric:request-users', [
            'device' => $device->id,
        ])->assertSuccessful();

        $this->get('/iclock/getrequest?SN=USERINFO-DEVICE')
            ->assertOk()
            ->assertSee('C:1:DATA QUERY USERINFO', false);

        $this->assertNull(Cache::get('zkteco.userinfo-query.USERINFO-DEVICE'));
    }

    public function test_userinfo_upload_imports_only_device_id_and_name(): void
    {
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'USERINFO-SERIAL',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=USERINFO-SERIAL&table=USERINFO',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: "USERINFO\r\nPIN=999\tName=Unknown User\tPrivilege=0\tCard=123456\tPassword=secret"
        )->assertOk();

        $this->assertDatabaseCount('employee_devices', 1);
        $this->assertDatabaseHas('employee_devices', [
            'employee_id' => null,
            'biometric_device_id' => $device->id,
            'device_identifier' => '999',
            'device_user_name' => 'Unknown User',
        ]);
        $this->assertDatabaseMissing('employee_devices', [
            'device_identifier' => '123456',
        ]);
        $this->assertDatabaseCount('employees', 0);
    }

    public function test_super_admin_can_request_registered_users_from_the_device_page(): void
    {
        Cache::forget('zkteco.userinfo-query.USERINFO-ADMIN-DEVICE');
        $role = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $device = BiometricDevice::create([
            'name' => 'User sync device',
            'serial_number' => 'USERINFO-ADMIN-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.biometric-devices.show', $device))
            ->assertOk()
            ->assertSee('Fetch registered users');

        $this->actingAs($admin)
            ->post(route('admin.biometric-devices.request-users', $device))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->get('/iclock/getrequest?SN=USERINFO-ADMIN-DEVICE')
            ->assertOk()
            ->assertSee('C:1:DATA QUERY USERINFO', false);
    }

    public function test_super_admin_can_queue_a_historical_date_range_from_the_device_page(): void
    {
        Carbon::setTestNow('2026-12-04 12:00:00');
        Cache::forget('zkteco.attlog-replay.HISTORY-DEVICE');
        $role = Role::create(['name' => 'Super Admin', 'permissions' => []]);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $device = BiometricDevice::create([
            'name' => 'History device',
            'serial_number' => 'HISTORY-DEVICE',
            'sync_mode' => 'push',
        ]);

        try {
            $this->actingAs($admin)
                ->get(route('admin.biometric-devices.show', $device))
                ->assertOk()
                ->assertSee('Fetch older attendance logs')
                ->assertSee('Fetch registered users')
                ->assertSee('Queue log fetch');

            $this->actingAs($admin)
                ->post(route('admin.biometric-devices.replay', $device), [
                    'from' => '2026-07-01',
                    'to' => '2026-09-10',
                ])
                ->assertRedirect()
                ->assertSessionHas('success');

            $this->get('/iclock/getrequest?SN=HISTORY-DEVICE')
                ->assertOk()
                ->assertSee('StartTime=2026-07-01 00:00:00', false)
                ->assertSee('EndTime=2026-07-31 23:59:59', false);

            $this->get('/iclock/getrequest?SN=HISTORY-DEVICE')
                ->assertOk()
                ->assertSee('StartTime=2026-08-01 00:00:00', false)
                ->assertSee('EndTime=2026-08-31 23:59:59', false);

            $this->get('/iclock/getrequest?SN=HISTORY-DEVICE')
                ->assertOk()
                ->assertSee('StartTime=2026-09-01 00:00:00', false)
                ->assertSee('EndTime=2026-09-10 23:59:59', false);

            $this->assertNull(Cache::get('zkteco.attlog-replay.HISTORY-DEVICE'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_attlog_upload_saves_stamp_returns_record_count_and_deduplicates_retries(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-ADMS-DEDUP',
            'first_name' => 'Duplicate',
            'last_name' => 'Punch',
            'email' => 'duplicate-punch@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '54326',
        ]);
        $device = BiometricDevice::create([
            'name' => 'Stamp device',
            'serial_number' => 'STAMP-DEVICE',
            'sync_mode' => 'push',
        ]);
        $payload = "54326\t2026-11-18 08:00:00\t24\t0\t1\t0";

        $this->call(
            'POST',
            '/iclock/cdata?SN=STAMP-DEVICE&table=ATTLOG&Stamp=123',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: $payload
        )->assertOk()->assertContent("OK: 1\r\n");

        $this->call(
            'POST',
            '/iclock/cdata?SN=STAMP-DEVICE&table=ATTLOG&Stamp=123',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: $payload
        )->assertOk()->assertContent("OK: 1\r\n");

        $this->assertDatabaseCount('biometric_logs', 1);
        $this->assertDatabaseHas('biometric_logs', [
            'employee_id' => $employee->id,
            'pin' => '54326',
            'occurred_at' => '2026-11-18 08:00:00',
        ]);
        $this->assertSame('123', $device->fresh()->attlog_stamp);

        $this->get('/iclock/cdata?SN=STAMP-DEVICE')
            ->assertOk()
            ->assertSee('ATTLOGStamp=123', false);
    }

    public function test_checkout_only_device_event_is_stored_as_checkout(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-TEST-1',
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'email' => 'test-employee@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '12345',
        ]);
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'TEST-SERIAL',
        ]);

        app(ZktecoAttendanceService::class)->processLogs($device, [[
            'biometric_id' => '12345',
            'timestamp' => '2026-09-30 18:00:00',
            'status' => 1,
        ]]);

        $attendance = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-09-30')
            ->firstOrFail();

        $this->assertNull($attendance->check_in_time);
        $this->assertSame('18:00:00', $attendance->check_out_time);
        $this->assertSame('Present', $attendance->status);
    }

    public function test_biometric_sync_does_not_merge_into_manual_shift_records(): void
    {
        $employee = Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-MANUAL-SHIFT',
            'first_name' => 'Manual',
            'last_name' => 'Shift',
            'email' => 'manual-shift@example.test',
            'joining_date' => '2026-01-01',
            'biometric_id' => '24680',
        ]);
        $device = BiometricDevice::create([
            'name' => 'ZKTeco',
            'serial_number' => 'MANUAL-SHIFT-DEVICE',
            'sync_mode' => 'push',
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

        app(ZktecoAttendanceService::class)->processLogs($device, [[
            'biometric_id' => '24680',
            'timestamp' => '2026-10-06 08:30:00',
            'status' => 0,
        ]]);

        $this->assertDatabaseCount('attendances', 2);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-06 00:00:00',
            'source' => 'Manual',
            'check_in_time' => '07:15',
            'check_out_date' => '2026-10-07 00:00:00',
        ]);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-06 00:00:00',
            'source' => 'ZKTeco',
            'check_in_time' => '08:30:00',
        ]);
    }

    public function test_device_user_details_are_imported_as_pending_employee_mappings(): void
    {
        $device = BiometricDevice::create([
            'name' => 'Test device',
            'serial_number' => 'TEST-SERIAL',
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=TEST-SERIAL&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: "999\t2026-09-30 18:00:00\t1\t1\t0\t0"
        )->assertOk();

        $this->call(
            'POST',
            '/iclock/cdata?SN=TEST-SERIAL&table=ENROLL_USER',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: "USER PIN=999 Name=Unknown Pri=0\tPasswd=\tCard=\tGrp=1\tTZ=0000000000"
        )->assertOk();

        $this->assertDatabaseMissing('employees', ['biometric_id' => '999']);
        $this->assertDatabaseHas('employee_devices', [
            'employee_id' => null,
            'biometric_device_id' => $device->id,
            'device_identifier' => '999',
            'device_user_name' => 'Unknown',
        ]);
        $this->assertDatabaseCount('attendances', 0);
    }
}
