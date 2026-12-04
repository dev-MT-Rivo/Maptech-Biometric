<?php

namespace App\Services;

use App\Models\BiometricDevice;
use App\Models\BiometricLog;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use Carbon\Carbon;

class BiometricLogRecorder
{
    public function recordLogs(
        array $logs,
        string $ingestSource,
        ?BiometricDevice $device = null,
        ?string $sourceReference = null
    ): void {
        foreach ($logs as $log) {
            if (! is_array($log)) {
                $log = ['value' => $log];
            }

            $normalized = [];
            foreach ($log as $key => $value) {
                if (is_string($key)) {
                    $normalized[strtolower($key)] = $value;
                }
            }

            $pin = $this->firstValue($normalized, ['pin', 'biometric_id', 'employee_id', 'enroll_id', 'user_id']);
            $timestamp = $this->firstValue($normalized, ['timestamp', 'time', 'datetime', 'punch_time']);
            $status = $this->firstValue($normalized, ['status', 'punch_status', 'state', 'event', 'type']);
            $verificationCode = $this->firstValue($normalized, ['verification_code', 'verify_code', 'verify', 'verification']);
            $workCode = $this->firstValue($normalized, ['work_code', 'workcode']);
            $rawLine = $this->firstValue($normalized, ['raw_line']);

            if ($pin === null && $timestamp === null && $rawLine === null) {
                continue;
            }

            $occurredAt = $this->parseTimestamp($timestamp);
            $pinValue = $this->stringValue($pin);
            if (
                $pinValue !== null
                && $occurredAt !== null
                && BiometricLog::query()
                    ->where('pin', $pinValue)
                    ->where('occurred_at', $occurredAt)
                    ->exists()
            ) {
                continue;
            }

            BiometricLog::create([
                'biometric_device_id' => $device?->id,
                'employee_id' => $this->resolveEmployee($pin)?->id,
                'ingest_source' => $ingestSource,
                'source_reference' => $sourceReference ?? $device?->name,
                'pin' => $pinValue,
                'occurred_at' => $occurredAt,
                'verification_code' => $this->stringValue($verificationCode),
                'status_code' => $this->stringValue($status),
                'work_code' => $this->stringValue($workCode),
                'reserved' => $this->stringValue($this->firstValue($normalized, ['reserved'])),
                'raw_line' => $this->stringValue($rawLine),
                'raw_payload' => isset($normalized['raw_line']) ? null : $log,
            ]);
        }
    }

    private function resolveEmployee(mixed $pin): ?Employee
    {
        $identifier = $this->stringValue($pin);
        if ($identifier === null || $identifier === '') {
            return null;
        }

        return Employee::query()->where('biometric_id', $identifier)->first()
            ?? Employee::query()->where('employee_id', $identifier)->first()
            ?? optional(EmployeeDevice::query()
                ->where('device_identifier', $identifier)
                ->with('employee')
                ->first())->employee;
    }

    private function firstValue(array $data, array $keys): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null && $data[$key] !== '') {
                return $data[$key];
            }
        }

        return null;
    }

    private function parseTimestamp(mixed $timestamp): ?string
    {
        if ($timestamp === null || $timestamp === '') {
            return null;
        }

        try {
            return Carbon::parse($timestamp)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    private function stringValue(mixed $value): ?string
    {
        if ($value === null || $value === '' || is_array($value) || is_object($value)) {
            return null;
        }

        return (string) $value;
    }
}
