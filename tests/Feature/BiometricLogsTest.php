<?php

namespace Tests\Feature;

use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class BiometricLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_review_uploaded_rows_with_interpreted_status_and_source_fields(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Main Office Terminal',
            'serial_number' => 'LOGS-DAT-DEVICE',
        ]);

        $this->actingAs($admin)
            ->post(route('admin.attendance.import.store'), [
                'file' => UploadedFile::fake()->createWithContent('attendance.dat', implode("\r\n", [
                    "1001\t2026-10-12 08:00:00\t24\t0\t1\t0",
                    "UNKNOWN\t2026-10-12 17:00:00\t24\t2\t2\t0",
                ])),
                'device_id' => $device->id,
            ])
            ->assertRedirect(route('admin.attendance.import'))
            ->assertSessionHas('import_result.logs', 2);

        $this->actingAs($admin)
            ->get(route('admin.biometric-logs.index', [
                'date_from' => '2026-10-12',
                'date_to' => '2026-10-12',
            ]))
            ->assertOk()
            ->assertSee('Biometrics Logs')
            ->assertSee('1001')
            ->assertSee('UNKNOWN')
            ->assertSee($employee->full_name)
            ->assertSee('Unmapped PIN')
            ->assertSee('Check In')
            ->assertSee('Break Out')
            ->assertSee('24')
            ->assertSee('attendance.dat')
            ->assertSee('WorkCode')
            ->assertSee('DAT Upload');
    }

    public function test_device_push_archives_every_valid_attlog_row_including_unmapped_pins(): void
    {
        $admin = $this->createSuperAdmin();
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Push Terminal',
            'serial_number' => 'LOGS-PUSH-DEVICE',
            'sync_mode' => 'push',
        ]);

        $this->actingAs($admin)->call(
            'POST',
            '/iclock/cdata?SN=LOGS-PUSH-DEVICE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: implode("\r\n", [
                "1001\t2026-10-12 08:00:00\t24\t0\t1\t0",
                "UNKNOWN\t2026-10-12 17:00:00\t24\t1\t2\t0",
                "1001\t2026-10-12 18:30:00\t24\t4\t3\t0",
            ])
        )->assertOk();

        $this->assertDatabaseCount('biometric_logs', 3);
        $this->assertDatabaseCount('attendances', 1);
        $this->assertDatabaseHas('biometric_logs', [
            'biometric_device_id' => $device->id,
            'employee_id' => $employee->id,
            'ingest_source' => 'adms_push',
            'pin' => '1001',
            'verification_code' => '24',
            'status_code' => '0',
            'work_code' => '1',
            'reserved' => '0',
        ]);
        $this->assertDatabaseHas('biometric_logs', [
            'biometric_device_id' => $device->id,
            'employee_id' => null,
            'pin' => 'UNKNOWN',
            'status_code' => '1',
        ]);
        $this->assertDatabaseHas('biometric_logs', [
            'biometric_device_id' => $device->id,
            'employee_id' => $employee->id,
            'pin' => '1001',
            'verification_code' => '24',
            'status_code' => '4',
            'work_code' => '3',
        ]);

        $this->actingAs($admin)
            ->get(route('admin.biometric-logs.index', ['source' => 'adms_push']))
            ->assertOk()
            ->assertSee('Device Push')
            ->assertSee('Overtime In');
    }

    public function test_hr_admin_can_access_biometrics_logs(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $user = User::factory()->create(['role_id' => $role->id]);
        $device = BiometricDevice::create([
            'name' => 'HR history terminal',
            'serial_number' => 'LOGS-HR-HISTORY-DEVICE',
            'sync_mode' => 'push',
            'is_active' => true,
        ]);
        $cacheKey = 'zkteco.attlog-replay.LOGS-HR-HISTORY-DEVICE';
        Cache::forget($cacheKey);

        try {
            $this->actingAs($user)
                ->get(route('admin.biometric-logs.index'))
                ->assertOk()
                ->assertSee('Biometrics Logs')
                ->assertSee('Fetch older attendance logs')
                ->assertSee('HR history terminal');

            $from = now()->subDays(3)->toDateString();
            $to = now()->subDay()->toDateString();
            $this->actingAs($user)
                ->post(route('admin.biometric-logs.replay'), [
                    'device_id' => $device->id,
                    'replay_from' => $from,
                    'replay_to' => $to,
                ])
                ->assertRedirect()
                ->assertSessionHas('success');

            $this->assertSame([
                'ranges' => [[
                    'from' => $from,
                    'to' => $to,
                ]],
            ], Cache::get($cacheKey));
        } finally {
            Cache::forget($cacheKey);
        }
    }

    public function test_super_admin_can_queue_historical_fetch_from_biometrics_logs(): void
    {
        Carbon::setTestNow('2026-12-04 12:00:00');
        $admin = $this->createSuperAdmin();
        $device = BiometricDevice::create([
            'name' => 'Logs history terminal',
            'serial_number' => 'LOGS-HISTORY-DEVICE',
            'sync_mode' => 'push',
            'is_active' => true,
        ]);
        Cache::forget('zkteco.attlog-replay.LOGS-HISTORY-DEVICE');

        try {
            $this->actingAs($admin)
                ->get(route('admin.biometric-logs.index'))
                ->assertOk()
                ->assertSee('Fetch older attendance logs')
                ->assertSee('Logs history terminal')
                ->assertSee('Queue log fetch');

            $this->actingAs($admin)
                ->post(route('admin.biometric-logs.replay'), [
                    'device_id' => $device->id,
                    'replay_from' => '2026-09-01',
                    'replay_to' => '2026-09-10',
                ])
                ->assertRedirect()
                ->assertSessionHas('success');

            $this->assertSame([
                'ranges' => [[
                    'from' => '2026-09-01',
                    'to' => '2026-09-10',
                ]],
            ], Cache::get('zkteco.attlog-replay.LOGS-HISTORY-DEVICE'));
        } finally {
            Carbon::setTestNow();
            Cache::forget('zkteco.attlog-replay.LOGS-HISTORY-DEVICE');
        }
    }

    public function test_webhook_attendance_rows_are_archived_with_their_source_fields(): void
    {
        $employee = $this->createEmployee();
        $device = BiometricDevice::create([
            'name' => 'Webhook Terminal',
            'serial_number' => 'LOGS-WEBHOOK-DEVICE',
        ]);

        $this->postJson(route('zkteco.webhook.compat', $device->device_token), [
            'logs' => [[
                'pin' => '1001',
                'timestamp' => '2026-10-12 17:00:00',
                'verify_code' => 24,
                'status' => 1,
                'work_code' => 7,
                'reserved' => 0,
            ]],
        ])
            ->assertOk()
            ->assertJsonPath('processed', 1);

        $this->assertDatabaseHas('biometric_logs', [
            'biometric_device_id' => $device->id,
            'employee_id' => $employee->id,
            'ingest_source' => 'webhook',
            'pin' => '1001',
            'occurred_at' => '2026-10-12 17:00:00',
            'verification_code' => '24',
            'status_code' => '1',
            'work_code' => '7',
            'reserved' => '0',
        ]);
    }

    private function createSuperAdmin(): User
    {
        $role = Role::create(['name' => 'Super Admin', 'permissions' => []]);

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function createEmployee(): Employee
    {
        return Employee::create([
            'user_id' => User::factory()->create()->id,
            'employee_id' => 'EMP-BIO-LOG-1001',
            'first_name' => 'Biometric',
            'last_name' => 'Employee',
            'email' => 'biometric-log@example.test',
            'joining_date' => '2025-01-01',
            'biometric_id' => '1001',
        ]);
    }
}
