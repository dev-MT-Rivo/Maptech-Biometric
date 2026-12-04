<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\BiometricDevice;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmployeeDeviceManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_search_and_filter_employee_device_mappings(): void
    {
        $role = Role::create([
            'name' => 'HR Admin',
            'permissions' => [],
        ]);
        $admin = User::factory()->create(['role_id' => $role->id]);

        $employee = $this->createEmployee('EMP-100', 'Maya', 'Santos');
        $otherEmployee = $this->createEmployee('EMP-200', 'Noah', 'Reyes');

        EmployeeDevice::create([
            'employee_id' => $employee->id,
            'device_identifier' => 'BIO-100',
            'device_name' => 'Main entrance',
            'is_primary' => true,
        ]);
        EmployeeDevice::create([
            'employee_id' => $otherEmployee->id,
            'device_identifier' => 'BIO-200',
            'device_name' => 'Warehouse',
            'is_primary' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.employee-devices.index', ['search' => 'EMP-100', 'primary' => '1']))
            ->assertOk()
            ->assertSee('Maya Santos')
            ->assertSee('BIO-100')
            ->assertDontSee('Noah Reyes')
            ->assertDontSee('BIO-200')
            ->assertSee('Total mappings')
            ->assertSee('Employees assigned');

        $this->actingAs($admin)
            ->get(route('admin.employee-devices.index', ['primary' => '0']))
            ->assertOk()
            ->assertSee('Noah Reyes')
            ->assertSee('BIO-200')
            ->assertDontSee('BIO-100');
    }

    public function test_admin_can_match_an_imported_device_user_to_an_employee(): void
    {
        $role = Role::create(['name' => 'HR Admin', 'permissions' => []]);
        $admin = User::factory()->create(['role_id' => $role->id]);
        $employee = $this->createEmployee('EMP-300', 'Ari', 'Rivera');
        $device = BiometricDevice::create([
            'name' => 'Front gate',
            'serial_number' => 'FRONT-GATE',
        ]);
        $mapping = EmployeeDevice::create([
            'biometric_device_id' => $device->id,
            'device_identifier' => 'BIO-300',
            'device_user_name' => 'Ari Rivera',
            'device_name' => $device->name,
        ]);
        $attendancePayload = "BIO-300\t2026-12-01 08:00:00\t24\t0\t1\t0";

        $this->call(
            'POST',
            '/iclock/cdata?SN=FRONT-GATE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: $attendancePayload
        )->assertOk()->assertContent("OK: 1\r\n");
        $this->assertDatabaseCount('attendances', 0);

        $this->actingAs($admin)
            ->get(route('admin.employee-devices.show', $mapping))
            ->assertOk()
            ->assertSee('Ari Rivera')
            ->assertSee('Pending employee match');

        $this->actingAs($admin)
            ->put(route('admin.employee-devices.update', $mapping), [
                'employee_id' => $employee->id,
                'device_identifier' => 'BIO-300',
                'device_name' => $device->name,
                'is_primary' => '1',
            ])
            ->assertRedirect(route('admin.employee-devices.index'))
            ->assertSessionHas('success', 'Device updated.');

        $this->assertDatabaseHas('employee_devices', [
            'id' => $mapping->id,
            'employee_id' => $employee->id,
            'device_user_name' => 'Ari Rivera',
            'is_primary' => 1,
        ]);
        $this->assertDatabaseHas('biometric_logs', [
            'pin' => 'BIO-300',
            'employee_id' => $employee->id,
        ]);

        $this->call(
            'POST',
            '/iclock/cdata?SN=FRONT-GATE&table=ATTLOG',
            server: ['CONTENT_TYPE' => 'text/plain'],
            content: $attendancePayload
        )->assertOk()->assertContent("OK: 1\r\n");
        $this->assertDatabaseHas('attendances', [
            'employee_id' => $employee->id,
            'attendance_date' => '2026-12-01 00:00:00',
            'check_in_time' => '08:00:00',
        ]);
    }

    private function createEmployee(string $employeeId, string $firstName, string $lastName): Employee
    {
        $user = User::factory()->create();

        return Employee::create([
            'user_id' => $user->id,
            'employee_id' => $employeeId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => strtolower($employeeId).'@example.test',
            'joining_date' => '2025-01-01',
        ]);
    }
}
