<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Services\ZktecoWebService;
use Illuminate\Console\Command;

class PullDeviceUserDatabase extends Command
{
    protected $signature = 'device:pull-database {--device=1 : Device ID} {--force : Force pull even if recently synced}';

    protected $description = 'Pull the user database from a ZKTeco device';

    public function handle(): int
    {
        $device = BiometricDevice::find($this->option('device'));

        if (! $device) {
            $this->error('Device not found.');

            return self::FAILURE;
        }

        if (! $this->option('force') && $device->last_synced_at?->diffInMinutes(now()) < 5) {
            $this->warn('Device was synced recently. Use --force to retry.');

            return self::SUCCESS;
        }

        if (! ZktecoWebService::testConnectivity($device->ip_address, $device->port ?? 8000)) {
            $this->error("Cannot reach device at {$device->ip_address}:{$device->port}");

            return self::FAILURE;
        }

        $remoteUsers = ZktecoWebService::pullUsersFromDevice($device->ip_address, $device->port ?? 8000);

        if ($remoteUsers === null) {
            $this->warn('The device does not expose a readable HTTP user API.');
            $this->line('Push-mode user records will be imported when the device sends OPERLOG USER records.');
            $device->update(['last_synced_at' => now()]);

            return self::SUCCESS;
        }

        $pending = 0;
        $mapped = 0;

        foreach ($remoteUsers as $remoteUser) {
            $pin = trim((string) ($remoteUser['pin'] ?? $remoteUser['id'] ?? ''));
            if ($pin === '') {
                continue;
            }

            $name = trim((string) ($remoteUser['name'] ?? $remoteUser['user_name'] ?? ''));

            $employee = Employee::query()
                ->where('biometric_id', $pin)
                ->orWhere('employee_id', $pin)
                ->first();

            $mapping = EmployeeDevice::query()->firstOrNew(['device_identifier' => $pin]);
            if (! $employee && $mapping->employee) {
                $employee = $mapping->employee;
            }
            if ($employee && empty($employee->biometric_id)) {
                $employee->forceFill(['biometric_id' => $pin])->save();
            }

            $mapping->forceFill([
                'employee_id' => $employee?->id ?? $mapping->employee_id,
                'biometric_device_id' => $device->id,
                'device_user_name' => $name !== '' ? $name : $mapping->device_user_name,
                'device_name' => $device->name,
            ])->save();

            $employee ? $mapped++ : $pending++;
        }

        $device->update(['last_synced_at' => now()]);
        $this->info("Imported {$pending} device users pending employee matching and updated {$mapped} existing mappings.");

        return self::SUCCESS;
    }
}
