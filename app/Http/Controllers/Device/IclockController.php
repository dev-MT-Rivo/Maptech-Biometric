<?php

namespace App\Http\Controllers\Device;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Models\EmployeeDevice;
use App\Services\BiometricLogRecorder;
use App\Services\ZktecoAttlogParser;
use App\Services\ZktecoAttendanceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Handles ZKTeco ADMS (Attendance Data Management System) push protocol.
 *
 * Device flow:
 *   1. GET /iclock/cdata?SN=xxx&options=all  → server sends config
 *   2. POST /iclock/cdata                    → device pushes attendance logs
 *   3. GET /iclock/getrequest?SN=xxx         → device polls for pending commands
 *   4. POST /iclock/devicecmd               → device ACKs command result
 */
class IclockController extends Controller
{
    /**
     * GET /iclock/cdata — device registration and config handshake.
     */
    public function cdata(Request $request): Response
    {
        $sn = $request->query('SN', '');

        Log::info("ADMS: Device registration from SN={$sn}", $request->query());

        $device = $sn !== ''
            ? BiometricDevice::query()
                ->where('serial_number', $sn)
                ->where('is_active', true)
                ->first()
            : null;

        if (! $device && $sn !== '') {
            Log::warning("ADMS: Registration request from unknown or inactive serial number SN={$sn}");
        }

        $body = implode("\r\n", [
            'GET OPTION FROM: '.$sn,
            'ATTLOGStamp='.($device?->attlog_stamp ?? '0'),
            'OPERLOGStamp=9999',
            'ATTPHOTOStamp=0',
            'ErrorDelay=30',
            'Delay=10',
            'TransTimes=00:00;12:00',
            'TransInterval=1',
            'TransFlag=1111000000',
            'TimeZone=+8',
            'Realtime=1',
            'EncryptedFlag=0',
        ])."\r\n";

        return response($body, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * POST /iclock/cdata — device pushes attendance or enrollment records.
     */
    public function postCdata(
        Request $request,
        ZktecoAttendanceService $attendanceService,
        ZktecoAttlogParser $attlogParser,
        BiometricLogRecorder $logRecorder
    ): Response
    {
        $sn = $request->query('SN', $request->query('sn', ''));
        $table = $request->query('table', $request->query('action', ''));

        Log::info("ADMS: Data push SN={$sn} table={$table}", [
            'body_length' => strlen($request->getContent()),
        ]);

        $device = $sn !== ''
            ? BiometricDevice::query()
                ->where('serial_number', $sn)
                ->where('is_active', true)
                ->first()
            : null;

        if (! $device) {
            Log::warning("ADMS: Ignoring data push from unknown or inactive serial number SN={$sn}");
            return response("OK\n", 200)->header('Content-Type', 'text/plain');
        }

        $body = $request->getContent();
        $attendanceRecordCount = 0;
        $isAttendancePush = false;

        // Detect attendance log sections
        $containsAttendanceRows = preg_match(
            '/^[^\r\n\t]+\t\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}/m',
            $body
        ) === 1;

        if (stripos($table, 'ATTLOG') !== false || stripos($body, 'ATTLOG') !== false || $containsAttendanceRows) {
            $isAttendancePush = true;
            $attendanceRecordCount = $this->processAttendanceLogs(
                $device,
                $body,
                $attendanceService,
                $attlogParser,
                $logRecorder
            );

            $stamp = $request->query('Stamp', $request->query('stamp'));
            if ($attendanceRecordCount > 0 && $stamp !== null && $stamp !== '') {
                $device->forceFill(['attlog_stamp' => (string) $stamp])->save();
            }
        }

        // Device pushes enrollment user data
        if (
            stripos($table, 'USERINFO') !== false
            || stripos($table, 'ENROLL_USER') !== false
            || stripos($body, 'USERINFO') !== false
            || stripos($body, 'ENROLL_USER') !== false
            || preg_match('/(?:^|\R)USER\s+PIN=/i', $body)
            || preg_match('/(?:^|\R)PIN=\S+/i', $body)
        ) {
            $this->processEnrollment($device, $body);
        }

        $device->forceFill(['last_synced_at' => now()])->save();

        $reply = $isAttendancePush ? "OK: {$attendanceRecordCount}\r\n" : "OK\n";

        return response($reply, 200)->header('Content-Type', 'text/plain');
    }

    /**
     * GET /iclock/getrequest — device polls for pending server commands.
     */
    public function getRequest(Request $request): Response
    {
        $sn = $request->query('SN', $request->query('sn', ''));

        $device = $sn !== ''
            ? BiometricDevice::query()
                ->where('serial_number', $sn)
                ->where('is_active', true)
                ->first()
            : null;

        if (! $device) {
            if ($sn !== '') {
                Log::warning("ADMS: Ignoring command poll from unknown or inactive serial number SN={$sn}");
            }

            return response("OK\n", 200)->header('Content-Type', 'text/plain');
        }

        if (Cache::pull("zkteco.userinfo-query.{$sn}")) {
            Log::info("ADMS: Requesting registered users from device {$device->name}.");

            return response("C:1:DATA QUERY USERINFO\r\n", 200)
                ->header('Content-Type', 'text/plain');
        }

        $replay = Cache::pull("zkteco.attlog-replay.{$sn}");
        if (is_array($replay) && isset($replay['ranges']) && is_array($replay['ranges'])) {
            $ranges = $replay['ranges'];
            $replay = array_shift($ranges);
            if ($ranges !== []) {
                Cache::put("zkteco.attlog-replay.{$sn}", ['ranges' => $ranges], now()->addDay());
            }
        }

        if (! is_array($replay) || ! isset($replay['from'], $replay['to'])) {
            $replay = null;
        }

        if ($replay !== null) {
            Log::info("ADMS: Sending requested attendance replay to device {$device->name} for {$replay['from']} through {$replay['to']}.");

            return response("C:1:DATA QUERY ATTLOG StartTime={$replay['from']} 00:00:00\tEndTime={$replay['to']} 23:59:59\r\n", 200)
                ->header('Content-Type', 'text/plain');
        }

        if (Cache::add("zkteco.query-attlog.{$sn}", true, now()->addMinutes(10))) {
            $start = now()->subDays(7)->startOfDay()->format('Y-m-d H:i:s');
            $end = now()->format('Y-m-d H:i:s');

            return response("C:1:DATA QUERY ATTLOG StartTime={$start}\tEndTime={$end}\r\n", 200)
                ->header('Content-Type', 'text/plain');
        }

        return response("OK\n", 200)->header('Content-Type', 'text/plain');
    }

    /**
     * POST /iclock/devicecmd — device reports command execution result.
     */
    public function deviceCmd(Request $request): Response
    {
        return response("OK\n", 200)->header('Content-Type', 'text/plain');
    }

    // -----------------------------------------------------------------------
    // Internal helpers
    // -----------------------------------------------------------------------

    /**
     * Parse and save attendance log records from ADMS body.
     *
     * ATTLOG line format (tab-separated):
     *   PIN  Time  Verify  Status  WorkCode  Reserved
     * Example:
     *   1234\t2026-06-23 09:15:00\t24\t0\t1\t0
     */
    private function processAttendanceLogs(
        BiometricDevice $device,
        string $body,
        ZktecoAttendanceService $attendanceService,
        ZktecoAttlogParser $attlogParser,
        BiometricLogRecorder $logRecorder
    ): int {
        $lines = preg_split('/\r\n|\n|\r/', $body);
        $records = [];
        $processed = 0;

        foreach ($lines as $line) {
            $record = $attlogParser->parseLine($line);
            if ($record !== null) {
                $records[] = $record;
            }
        }

        $logRecorder->recordLogs($records, 'adms_push', $device, $device->name);

        foreach ($records as $record) {
            $pin = $record['pin'];
            $ts = Carbon::parse($record['timestamp']);
            $status = (int) $record['status'];
            $timeStr = $record['timestamp'];

            if (! in_array((string) $status, ['0', '1'], true)) {
                continue;
            }

            $employee = $this->resolveEmployee($pin, $device);
            if (! $employee) {
                Log::info("ADMS: No employee for PIN={$pin}, skipping.");
                continue;
            }

            $date    = $ts->toDateString();
            $time    = $ts->format('H:i:s');
            $statusForCheckIn = Attendance::statusForCheckIn($time);

            $attendance = Attendance::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', $date)
                ->where('source', $device->name)
                ->first();

            $isMorningCheckIn = $status === 1
                && ZktecoAttendanceService::isMorningCheckInTime($time);
            $isCheckout = $status === 1 && ! $isMorningCheckIn;

            if (! $isCheckout) {
                $attendanceService->detachMisdatedCheckout($employee, $device->name, $ts);
            }

            if (! $attendance) {
                $attendance = new Attendance([
                    'employee_id'     => $employee->id,
                    'attendance_date' => $date,
                ]);
            }

            if (
                $isMorningCheckIn
                && $attendance->check_out_time
                && $attendance->check_out_time < '13:00:00'
            ) {
                $attendance->check_out_time = null;
                $attendance->check_out_date = null;
            }

            if (! $attendance->exists) {
                if ($isCheckout) {
                    // First scan is checkout - mark as checkout instead of check-in
                    $attendance->check_in_time  = null;
                    $attendance->check_out_time = $time;
                    $attendance->status         = 'Present';
                    // Option 3: Log warning for orphaned checkout
                    Log::warning("ADMS: Orphaned checkout for employee {$employee->id} on {$date} at {$time}. No check-in recorded.");
                } else {
                    $attendance->check_in_time  = $time;
                    $attendance->check_out_time = null;
                    $attendance->status         = $statusForCheckIn;
                }
            } else {
                if ($isCheckout) {
                    if (empty($attendance->check_out_time) || $time > $attendance->check_out_time) {
                        $attendance->check_out_time = $time;
                    }
                } else {
                    if (empty($attendance->check_in_time) || $time < $attendance->check_in_time) {
                        $attendance->check_in_time = $time;
                    }
                    if ($attendance->status === 'Absent' || ! in_array($attendance->status, ['Leave', 'Overtime'], true)) {
                        $attendance->status = $statusForCheckIn;
                    }
                }
            }

            $attendance->source = $device->name;
            if ($isCheckout) {
                $attendance->check_out_date = $date;
            }
            $attendance->clearAutoOvertimeIfCheckoutDoesNotQualify();
            if (! in_array($attendance->status, ['Absent', 'Leave', 'Overtime'], true) && $attendance->check_in_time) {
                $attendance->status = Attendance::statusForTimes(
                    $attendance->check_in_time,
                    $attendance->check_out_time,
                    $attendance->attendance_date->toDateString(),
                    $attendance->check_out_date?->toDateString()
                );
            } elseif (
                ! in_array($attendance->status, ['Absent', 'Leave', 'Overtime'], true)
                && Attendance::isUndertimeCheckout($attendance->check_out_time)
            ) {
                $attendance->status = 'Undertime';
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
            try {
                $attendance->save();
            } catch (UniqueConstraintViolationException $exception) {
                $attendance = Attendance::query()
                    ->where('employee_id', $employee->id)
                    ->whereDate('attendance_date', $attendance->attendance_date->toDateString())
                    ->where('source', $device->name)
                    ->first();

                if (! $attendance) {
                    throw $exception;
                }

                if ($isCheckout) {
                    if (empty($attendance->check_out_time) || $time > $attendance->check_out_time) {
                        $attendance->check_out_time = $time;
                    }
                } elseif (empty($attendance->check_in_time) || $time < $attendance->check_in_time) {
                    $attendance->check_in_time = $time;
                }

                $attendance->source = $device->name;
                if ($isCheckout) {
                    $attendance->check_out_date = $date;
                }
                $attendance->clearAutoOvertimeIfCheckoutDoesNotQualify();
                if (! in_array($attendance->status, ['Absent', 'Leave', 'Overtime'], true) && $attendance->check_in_time) {
                    $attendance->status = Attendance::statusForTimes(
                        $attendance->check_in_time,
                        $attendance->check_out_time,
                        $attendance->attendance_date->toDateString(),
                        $attendance->check_out_date?->toDateString()
                    );
                } elseif (
                    ! in_array($attendance->status, ['Absent', 'Leave', 'Overtime'], true)
                    && Attendance::isUndertimeCheckout($attendance->check_out_time)
                ) {
                    $attendance->status = 'Undertime';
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
                Log::debug("ADMS: Merged concurrent attendance scan for employee {$employee->id} on {$date}.");
            }
            $processed++;
        }

        Log::info("ADMS: Processed {$processed} attendance record(s) from {$device->name}.");

        return count($records);
    }

    /**
     * Process ENROLL_USER data (save biometric ID mapping).
     */
    private function processEnrollment(BiometricDevice $device, string $body): void
    {
        $lines = preg_split('/\r\n|\n|\r/', $body);
        $processed = 0;

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^(?:ENROLL_USER|USERINFO)\b/i', $line)) {
                continue;
            }

            $pin = null;
            $userName = null;

            if (preg_match('/(?:^|\s)PIN=([^\s\t]+)/i', $line, $matches)) {
                $pin = trim($matches[1]);
                if (preg_match('/(?:^|\s)Name=(.*?)(?=\s+(?:Pri|Privilege|Passwd|Card|Grp|TZ)=|\s*$)/i', $line, $nameMatches)) {
                    $userName = trim($nameMatches[1]);
                }
            } else {
                $parts = preg_split('/\t+/', $line);
                if (count($parts) >= 1) {
                    $pin = trim($parts[0]);
                    $userName = trim($parts[1] ?? '');
                }
            }

            if (empty($pin) || strtoupper($pin) === 'PIN') {
                continue;
            }

            $mapping = EmployeeDevice::query()->firstOrNew(['device_identifier' => $pin]);
            $employee = Employee::query()->where('biometric_id', $pin)->first();

            if (! $employee) {
                $employee = Employee::query()->where('employee_id', $pin)->first();
            }
            if (! $employee && $mapping->employee) {
                $employee = $mapping->employee;
            }

            if ($employee && empty($employee->biometric_id)) {
                $employee->forceFill(['biometric_id' => $pin])->save();
            }

            $mapping->forceFill([
                'employee_id' => $employee?->id ?? $mapping->employee_id,
                'biometric_device_id' => $device->id,
                'device_user_name' => filled($userName) ? $userName : $mapping->device_user_name,
                'device_name' => $device->name,
            ])->save();

            $processed++;
        }

        Log::info("ADMS: Imported {$processed} device user record(s) from {$device->name}.");
    }

    /**
     * Resolve an employee by PIN / biometric ID.
     */
    private function resolveEmployee(string $pin, BiometricDevice $device): ?Employee
    {
        $employee = Employee::query()->where('biometric_id', $pin)->first()
            ?? Employee::query()->where('employee_id', $pin)->first()
            ?? optional(
                EmployeeDevice::query()->where('device_identifier', $pin)->with('employee')->first()
            )->employee;

        if (! $employee) {
            Log::warning("ADMS: Skipping attendance for unassigned PIN={$pin} on device {$device->name}.");
        }

        return $employee;
    }
}
