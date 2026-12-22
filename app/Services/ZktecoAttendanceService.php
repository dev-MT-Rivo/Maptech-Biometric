<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Support\Arr;

class ZktecoAttendanceService
{
    public function __construct(private BiometricLogRecorder $logRecorder)
    {
    }

    public function processLogs(BiometricDevice $device, array $logs, string $ingestSource = 'device_pull'): int
    {
        $this->logRecorder->recordLogs($logs, $ingestSource, $device, $device->name);
        $processed = $this->processRecords($device->name, $logs, true);
        $device->forceFill(['last_synced_at' => now()])->save();

        return $processed;
    }

    public function processImportedLogs(
        array $logs,
        ?string $preferredDeviceSource = null,
        ?BiometricDevice $device = null,
        ?string $fileName = null
    ): int
    {
        $this->logRecorder->recordLogs($logs, 'dat_import', $device, $fileName);

        return $this->processRecords('DAT Import', $logs, true, $preferredDeviceSource);
    }

    public function detachMisdatedCheckout(
        Employee $employee,
        string $source,
        Carbon $checkInTimestamp,
        array $biometricSources = []
    ): void
    {
        $checkInDate = $checkInTimestamp->toDateString();
        $sourceCandidates = array_unique(array_merge(
            [$source],
            $this->biometricSourceCandidates($source, $biometricSources)
        ));
        $previousShift = Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', $checkInTimestamp->copy()->subDay()->toDateString())
            ->whereDate('check_out_date', $checkInDate)
            ->where('check_out_time', $checkInTimestamp->format('H:i:s'))
            ->whereIn('source', $sourceCandidates)
            ->whereNotNull('check_in_time')
            ->first();

        if (! $previousShift) {
            return;
        }

        $previousShift->check_out_time = null;
        $previousShift->check_out_date = null;
        $previousShift->status = Attendance::statusForTimes(
            $previousShift->check_in_time,
            null,
            $previousShift->attendance_date->toDateString()
        );
        $previousShift->save();
    }

    private function processRecords(
        string $source,
        array $logs,
        bool $mergeBiometricRecords = false,
        ?string $preferredDeviceSource = null
    ): int
    {
        $records = $this->normalizeLogs($logs);
        $biometricSources = $mergeBiometricRecords
            ? BiometricDevice::query()->pluck('name')->all()
            : [];
        $processed = 0;

        foreach ($records as $log) {
            $event = $log['status'] ?? $log['event'] ?? $log['type'] ?? null;
            if (is_numeric($event) && ! in_array((string) (int) $event, ['0', '1'], true)) {
                continue;
            }

            $employee = $this->resolveEmployee($log);
            if (! $employee) {
                continue;
            }

            $timestamp = $this->resolveTimestamp($log);
            if (! $timestamp) {
                continue;
            }

            $date = $timestamp->toDateString();
            $time = $timestamp->format('H:i:s');
            $status = $this->resolveStatus($log, $time);
            $isMorningCheckIn = $this->isCheckoutLog($log) && self::isMorningCheckInTime($time);
            $isCheckout = $this->isCheckoutLog($log) && ! $isMorningCheckIn;

            if (! $isCheckout) {
                $this->detachMisdatedCheckout($employee, $source, $timestamp, $biometricSources);
            }

            $attendanceQuery = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $date);
            $attendance = (clone $attendanceQuery)
                ->where('source', $source)
                ->first();

            if (! $attendance && $mergeBiometricRecords) {
                $otherSources = $this->biometricSourceCandidates($source, $biometricSources);

                if ($source === 'DAT Import' && $preferredDeviceSource) {
                    $preferredSources = [
                        $preferredDeviceSource,
                        "DAT Import and {$preferredDeviceSource}",
                        "{$preferredDeviceSource} and DAT Import",
                    ];
                    $attendance = (clone $attendanceQuery)
                        ->whereIn('source', $preferredSources)
                        ->first();
                }

                if (! $attendance && $otherSources !== []) {
                    $attendance = (clone $attendanceQuery)
                        ->whereIn('source', $otherSources)
                        ->orderBy('id')
                        ->first();
                }
            }

            if (! $attendance && $mergeBiometricRecords) {
                $attendance = (clone $attendanceQuery)
                    ->where('source', 'Attendance Reconciliation')
                    ->whereIn('status', array_merge(['Absent'], Holiday::ATTENDANCE_STATUSES))
                    ->whereNull('check_in_time')
                    ->whereNull('check_out_time')
                    ->orderBy('id')
                    ->first();
            }

            if (! $attendance) {
                $attendance = new Attendance([
                    'employee_id' => $employee->id,
                    'attendance_date' => $date,
                ]);
            }

            [$checkInSource, $checkOutSource] = $this->resolvePunchSources($attendance, $biometricSources);

            if (
                $isMorningCheckIn
                && $attendance->check_out_time
                && $attendance->check_out_time < '13:00:00'
            ) {
                $attendance->check_out_time = null;
                $attendance->check_out_date = null;
                $checkOutSource = null;
            }

            if (! $attendance->exists) {
                $attendance->check_in_time = $isCheckout ? null : $time;
                $attendance->check_out_time = $isCheckout ? $time : null;
                $attendance->status = $isCheckout ? 'Present' : $status;
                if ($isCheckout) {
                    $checkOutSource = $source;
                } else {
                    $checkInSource = $source;
                }
            } else {
                if (! $isCheckout && (empty($attendance->check_in_time) || $time < $attendance->check_in_time)) {
                    $attendance->check_in_time = $time;
                    $checkInSource = $source;
                }

                if ($isCheckout && (empty($attendance->check_out_time) || $time > $attendance->check_out_time)) {
                    $attendance->check_out_time = $time;
                    $checkOutSource = $source;
                }

                if ($attendance->status === 'Absent' && $attendance->check_in_time) {
                    $attendance->status = $status;
                } elseif (! in_array($attendance->status, ['Leave', 'Overtime'], true) && $attendance->check_in_time) {
                    $attendance->status = Attendance::statusForTimes(
                        $attendance->check_in_time,
                        $attendance->check_out_time
                    );
                }
            }

            if ($mergeBiometricRecords) {
                $attendance->source = $this->formatPunchSources($checkInSource, $checkOutSource);
            } else {
                $attendance->source = $source;
            }
            if ($isCheckout) {
                $attendance->check_out_date = $date;
            }
            $attendance->clearAutoOvertimeIfCheckoutDoesNotQualify();
            if (
                ! in_array($attendance->status, ['Absent', 'Leave', 'Overtime'], true)
                && ($attendance->check_in_time || $attendance->check_out_time)
            ) {
                $attendance->status = Attendance::statusForTimes(
                    $attendance->check_in_time,
                    $attendance->check_out_time,
                    $attendance->attendance_date->toDateString(),
                    $attendance->check_out_date?->toDateString()
                );
            }
            if (
                ! in_array($attendance->status, ['Absent', 'Leave'], true)
                && $attendance->overtime_hr_approval_status !== 'Rejected'
                && $attendance->overtime_approval_status !== 'Rejected'
                && Attendance::isOvertimeCheckout($attendance->check_out_time)
            ) {
                $attendance->status = 'Overtime';
                if (empty($attendance->overtime_hr_approval_status)) {
                    $attendance->overtime_hr_approval_status = 'Pending';
                }
                if (empty($attendance->overtime_approval_status)) {
                    $attendance->overtime_approval_status = 'Pending';
                }
                if (empty($attendance->overtime_reason)) {
                    $attendance->overtime_reason = 'Auto-detected from checkout time.';
                }
            }
            $attendance->save();

            if ($mergeBiometricRecords) {
                (clone $attendanceQuery)
                    ->where('source', 'Attendance Reconciliation')
                    ->whereIn('status', array_merge(['Absent'], Holiday::ATTENDANCE_STATUSES))
                    ->whereNull('check_in_time')
                    ->whereNull('check_out_time')
                    ->where('id', '!=', $attendance->id)
                    ->delete();
            }

            $processed++;
        }

        return $processed;
    }

    private function biometricSourceCandidates(string $source, array $biometricSources): array
    {
        if ($source === 'DAT Import') {
            $candidates = [];
            foreach ($biometricSources as $biometricSource) {
                $candidates[] = $biometricSource;
                $candidates[] = "DAT Import and {$biometricSource}";
                $candidates[] = "{$biometricSource} and DAT Import";
            }

            return $candidates;
        }

        if (in_array($source, $biometricSources, true)) {
            return [
                'DAT Import',
                "DAT Import and {$source}",
                "{$source} and DAT Import",
            ];
        }

        return [];
    }

    private function resolvePunchSources(Attendance $attendance, array $biometricSources): array
    {
        foreach ($biometricSources as $biometricSource) {
            if ($attendance->source === "DAT Import and {$biometricSource}") {
                return [
                    $attendance->check_in_time ? 'DAT Import' : null,
                    $attendance->check_out_time ? $biometricSource : null,
                ];
            }

            if ($attendance->source === "{$biometricSource} and DAT Import") {
                return [
                    $attendance->check_in_time ? $biometricSource : null,
                    $attendance->check_out_time ? 'DAT Import' : null,
                ];
            }
        }

        return [
            $attendance->check_in_time ? $attendance->source : null,
            $attendance->check_out_time ? $attendance->source : null,
        ];
    }

    private function formatPunchSources(?string $checkInSource, ?string $checkOutSource): ?string
    {
        if ($checkInSource && $checkOutSource) {
            return $checkInSource === $checkOutSource
                ? $checkInSource
                : "{$checkInSource} and {$checkOutSource}";
        }

        return $checkInSource ?? $checkOutSource;
    }

    public static function isMorningCheckInTime(string $time): bool
    {
        return $time >= '05:00:00' && $time < '13:00:00';
    }

    protected function normalizeLogs(array $logs): array
    {
        if (Arr::isAssoc($logs)) {
            return [$logs];
        }

        return $logs;
    }

    protected function resolveEmployee(array $log): ?Employee
    {
        $identifier = $log['biometric_id']
            ?? $log['employee_id']
            ?? $log['enroll_id']
            ?? $log['pin']
            ?? $log['user_id']
            ?? null;

        if (! $identifier) {
            return null;
        }

        return Employee::query()->where('biometric_id', (string) $identifier)->first()
            ?? Employee::query()->where('employee_id', (string) $identifier)->first()
            ?? optional(EmployeeDevice::query()->where('device_identifier', (string) $identifier)->with('employee')->first())->employee;
    }

    protected function resolveTimestamp(array $log): ?Carbon
    {
        $value = $log['timestamp']
            ?? $log['time']
            ?? $log['datetime']
            ?? $log['punch_time']
            ?? null;

        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function resolveStatus(array $log, string $time): string
    {
        $status = strtolower((string) ($log['status'] ?? $log['event'] ?? $log['type'] ?? ''));

        if (str_contains($status, 'leave')) {
            return 'Leave';
        }

        if (str_contains($status, 'absent')) {
            return 'Absent';
        }

        if (str_contains($status, 'half')) {
            return 'Half Day';
        }

        return Attendance::statusForCheckIn($time);
    }

    protected function isCheckoutLog(array $log): bool
    {
        $event = $log['status'] ?? $log['event'] ?? $log['type'] ?? null;

        if (is_numeric($event)) {
            return (int) $event === 1;
        }

        return str_contains(strtolower((string) $event), 'check-out')
            || str_contains(strtolower((string) $event), 'checkout');
    }
}
