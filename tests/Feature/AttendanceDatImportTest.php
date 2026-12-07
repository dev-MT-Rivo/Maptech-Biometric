<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AttendanceDatImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_import_historical_zkteco_dat_attendance(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Main Office Terminal',
            'serial_number' => 'DAT-IMPORT-DEVICE',
        ]);
        $file = UploadedFile::fake()->createWithContent('attendance.dat', implode("\r\n", [
            "1001\t2026-10-12 08:00:00\t24\t0\t1\t0",
            "1001\t2026-10-12 15:30:00\t24\t1\t1\t0",
            "UNKNOWN\t2026-10-12 09:00:00\t24\t0\t1\t0",
            'invalid row',
        ]));

        $this->actingAs($admin)
            ->get(route('admin.attendance.import'))
            ->assertOk()
            ->assertSee('Import biometrics logs')
            ->assertSee('Main Office Terminal');

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => $file,
                'device_id' => $device->id,
            ])
            ->assertRedirect(route('admin.attendance.import'))
            ->assertSessionHas('import_result', [
                'processed' => 2,
                'logs' => 3,
                'skipped' => 2,
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-12',
            ]);

        $this->assertDatabaseCount('biometric_logs', 3);
        $this->assertDatabaseHas('biometric_logs', [
            'biometric_device_id' => $device->id,
            'employee_id' => $employee->id,
            'ingest_source' => 'dat_import',
            'source_reference' => 'attendance.dat',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 08:00:00',
            'verification_code' => '24',
            'status_code' => '0',
            'work_code' => '1',
            'reserved' => '0',
            'raw_line' => "1001\t2026-10-12 08:00:00\t24\t0\t1\t0",
        ]);
        $this->assertDatabaseHas('biometric_logs', [
            'employee_id' => null,
            'pin' => 'UNKNOWN',
            'status_code' => '0',
        ]);

        $attendance = Attendance::where('employee_id', $employee->id)->firstOrFail();
        $this->assertSame('DAT Import', $attendance->source);
        $this->assertSame('08:00:00', $attendance->check_in_time);
        $this->assertSame('15:30:00', $attendance->check_out_time);
        $this->assertSame('Undertime', $attendance->status);

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent(
                    'attendance.dat',
                    "1001\t2026-10-12 07:55:00\t24\t0\t1\t0"
                ),
                'device_id' => $device->id,
            ])
            ->assertRedirect(route('admin.attendance.import'));

        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'source' => 'DAT Import',
            'check_in_time' => '07:55:00',
            'check_out_time' => '15:30:00',
        ]);
    }

    public function test_only_super_admin_can_open_attendance_import(): void
    {
        $hrRole = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $hrAdmin = User::factory()->create(['role_id' => $hrRole->id]);

        $this->actingAs($hrAdmin)
            ->get(route('admin.attendance.import'))
            ->assertForbidden();

        $this->actingAs($hrAdmin)
            ->post(route('admin.attendance.import.store'))
            ->assertForbidden();
    }

    public function test_dat_import_is_available_from_biometrics_logs_not_daily_attendance(): void
    {
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)
            ->get(route('admin.attendance.index'))
            ->assertOk()
            ->assertDontSee('Import .dat');

        $this->actingAs($admin)
            ->get(route('admin.biometric-logs.index'))
            ->assertOk()
            ->assertSee('Import .dat')
            ->assertSee(route('admin.attendance.import'));

        $this->assertSame(
            '/admin/biometric-logs/import',
            parse_url(route('admin.attendance.import'), PHP_URL_PATH)
        );
    }

    public function test_import_recognizes_status_before_verify_rows(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent('attendance.dat', implode("\r\n", [
                    "1001\t2026-11-09 08:00:00\t0\t1\t0\t0",
                    "1001\t2026-11-09 17:00:00\t1\t1\t0\t0",
                ])),
            ])
            ->assertRedirect(route('admin.attendance.import'));

        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-09 00:00:00',
            'check_in_time' => '08:00:00',
            'check_out_time' => '17:00:00',
            'source' => 'DAT Import',
        ]);
    }

    public function test_import_reuses_reconciled_absence_and_keeps_first_check_in_and_last_checkout(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Main Office Terminal',
            'serial_number' => 'DAT-ABSENCE-DEVICE',
        ]);
        $absence = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-09',
            'check_in_time' => null,
            'check_out_time' => null,
            'status' => 'Absent',
            'source' => 'Attendance Reconciliation',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent('attendance.dat', implode("\r\n", [
                    "1001\t2026-11-09 08:10:00\t24\t0\t1\t0",
                    "1001\t2026-11-09 08:00:00\t24\t0\t1\t0",
                    "1001\t2026-11-09 15:00:00\t24\t1\t1\t0",
                    "1001\t2026-11-09 15:30:00\t24\t1\t1\t0",
                ])),
                'device_id' => $device->id,
            ])
            ->assertRedirect(route('admin.attendance.import'));

        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('attendances', [
            'id' => $absence->id,
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-09 00:00:00',
            'check_in_time' => '08:00:00',
            'check_out_time' => '15:30:00',
            'source' => 'DAT Import',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-11-09',
                'date_to' => '2026-11-09',
            ]))
            ->assertOk()
            ->assertSee('08:00:00 AM')
            ->assertSee('03:30:00 PM');

        $this->assertSame(1, substr_count($response->getContent(), 'id="attendance-'.$absence->id.'"'));
    }

    public function test_dat_import_and_zkteco_punches_merge_into_one_dtr_row_in_either_order(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Main Office Terminal',
            'serial_number' => 'DAT-ZK-MERGE-DEVICE',
        ]);
        $zktecoAttendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-09',
            'check_in_time' => '08:05:00',
            'check_out_time' => '16:00:00',
            'status' => 'Present',
            'source' => $device->name,
        ]);
        $datAttendance = Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-11-10',
            'check_in_time' => '08:10:00',
            'check_out_time' => '17:00:00',
            'status' => 'Present',
            'source' => 'DAT Import',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent('attendance.dat', implode("\r\n", [
                    "1001\t2026-11-09 08:00:00\t24\t0\t1\t0",
                ])),
            ])
            ->assertRedirect(route('admin.attendance.import'));

        app(\App\Services\ZktecoAttendanceService::class)->processLogs($device, [
            [
                'biometric_id' => '1001',
                'timestamp' => '2026-11-10 08:05:00',
                'status' => 0,
            ],
        ]);

        $this->assertDatabaseCount('attendances', 2);
        $this->assertDatabaseHas('attendances', [
            'id' => $zktecoAttendance->id,
            'check_in_time' => '08:00:00',
            'check_out_time' => '16:00:00',
            'source' => 'DAT Import and '.$device->name,
        ]);
        $this->assertDatabaseHas('attendances', [
            'id' => $datAttendance->id,
            'check_in_time' => '08:05:00',
            'check_out_time' => '17:00:00',
            'source' => $device->name.' and DAT Import',
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-11-09',
                'date_to' => '2026-11-10',
            ]))
            ->assertOk()
            ->assertSee('04:00:00 PM')
            ->assertSee('05:00:00 PM')
            ->assertSee('DAT Import and '.$device->name)
            ->assertSee($device->name.' and DAT Import');

        $this->assertSame(1, substr_count($response->getContent(), 'id="attendance-'.$zktecoAttendance->id.'"'));
        $this->assertSame(1, substr_count($response->getContent(), 'id="attendance-'.$datAttendance->id.'"'));
    }

    public function test_import_keeps_next_day_punches_on_their_calendar_day_and_detaches_a_misdated_checkout(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Night Shift Terminal',
            'serial_number' => 'NIGHT-SHIFT-DEVICE',
        ]);
        Attendance::create([
            'employee_id' => $employee->id,
            'attendance_date' => '2026-10-27',
            'check_in_time' => '08:00:00',
            'check_out_date' => '2026-10-28',
            'check_out_time' => '00:14:14',
            'status' => 'Present',
            'source' => $device->name,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent('night-shift.dat', implode("\r\n", [
                    "1001\t2026-10-27 08:00:00\t24\t0\t1\t0",
                    "1001\t2026-10-28 00:14:14\t24\t0\t1\t0",
                    "1001\t2026-10-28 00:14:21\t24\t1\t1\t0",
                ])),
                'device_id' => $device->id,
            ])
            ->assertRedirect(route('admin.attendance.import'));

        $this->assertDatabaseCount('attendances', 2);
        $october27 = Attendance::where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-10-27')
            ->firstOrFail();
        $october28 = Attendance::where('employee_id', $employee->id)
            ->whereDate('attendance_date', '2026-10-28')
            ->firstOrFail();
        $this->assertSame('08:00:00', $october27->check_in_time);
        $this->assertNull($october27->check_out_time);
        $this->assertNull($october27->check_out_date);
        $this->assertSame('00:14:14', $october28->check_in_time);
        $this->assertSame('00:14:21', $october28->check_out_time);

        $this->actingAs($admin)
            ->get(route('admin.attendance.hr-admin', [
                'date_from' => '2026-10-27',
                'date_to' => '2026-10-27',
            ]))
            ->assertOk()
            ->assertDontSee('Oct 28, 2026')
            ->assertDontSee('00:14:14 AM');
    }

    public function test_import_requires_a_dat_file_and_archives_unknown_employee_pins(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();

        $this->actingAs($admin)
            ->from(route('admin.attendance.import'))
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent('attendance.txt', '1001'),
            ])
            ->assertSessionHasErrors('file');

        $this->actingAs($admin)
            ->from(route('admin.attendance.import'))
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent(
                    'unknown.dat',
                    "UNKNOWN\t2026-10-12 09:00:00\t0"
                ),
            ])
            ->assertRedirect(route('admin.attendance.import'))
            ->assertSessionHas('import_result', [
                'processed' => 0,
                'logs' => 1,
                'skipped' => 1,
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-12',
            ]);

        $this->assertDatabaseMissing('attendances', ['employee_id' => $employee->id]);
        $this->assertDatabaseHas('biometric_logs', [
            'pin' => 'UNKNOWN',
            'employee_id' => null,
            'ingest_source' => 'dat_import',
            'source_reference' => 'unknown.dat',
        ]);
    }

    private function createSuperAdmin(): User
    {
        $role = Role::create(['name' => 'Super Admin', 'permissions' => []]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function createEmployee(): Employee
    {
        $user = User::factory()->create();

        return Employee::create([
            'user_id' => $user->id,
            'employee_id' => 'EMP-DAT-1001',
            'first_name' => 'Dana',
            'last_name' => 'Reyes',
            'email' => 'dana@example.test',
            'joining_date' => '2025-01-01',
            'biometric_id' => '1001',
        ]);
    }
}
