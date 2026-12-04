<?php

namespace App\Console\Commands;

use App\Models\BiometricDevice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class RequestBiometricDeviceUsers extends Command
{
    protected $signature = 'biometric:request-users
        {device : The ID of the active ADMS push-mode device}';

    protected $description = 'Ask an ADMS device to send its registered user IDs and names';

    public function handle(): int
    {
        $device = BiometricDevice::query()
            ->where('is_active', true)
            ->where('sync_mode', 'push')
            ->find($this->argument('device'));

        if (! $device) {
            $this->error('An active push-mode device with that ID was not found.');

            return self::FAILURE;
        }

        if (empty($device->serial_number)) {
            $this->error('The device must have a registered serial number before requesting users.');

            return self::FAILURE;
        }

        $cacheKey = "zkteco.userinfo-query.{$device->serial_number}";
        if (! Cache::add($cacheKey, true, now()->addDay())) {
            $this->error('A user fetch request is already queued for this device.');

            return self::FAILURE;
        }

        $this->info("Queued a registered-user fetch for {$device->name} ({$device->serial_number}).");
        $this->line('The device must be online and polling this server to receive the request.');

        return self::SUCCESS;
    }
}
