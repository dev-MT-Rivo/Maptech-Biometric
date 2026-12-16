<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\BiometricLog;
use App\Models\Employee;
use App\Services\AttendanceAbsenceReconciler;
use App\Services\BiometricLogRecorder;
use App\Services\ZktecoAttlogParser;
use App\Services\ZktecoAttendanceService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AttendanceController extends Controller
{
    public function index(Request $request, AttendanceAbsenceReconciler $absenceReconciler)
    {
        $date = $request->get('date', now()->toDateString());
        $absenceReconciler->reconcile($date, $date);

        $attendances = Attendance::with(['employee.department', 'employee.position', 'employee.status'])
            ->whereHas('employee', fn ($query) => $query->where('is_active', true))
            ->whereDate('attendance_date', $date)
            ->orderBy('check_in_time')
            ->get();

        $employees = Employee::where('is_active', true)
            ->orderBy('first_name', 'asc')
            ->get();

        return view('admin.attendance.index', compact('attendances', 'date', 'employees'));
    }

    public function importForm()
    {
        $devices = BiometricDevice::query()->orderBy('name')->get();

        return view('admin.attendance.import', compact('devices'));
    }

    public function importDat(
        Request $request,
        ZktecoAttendanceService $attendanceService,
        ZktecoAttlogParser $attlogParser
    )
    {
        $validated = $request->validate([
            'file' => 'required|file|extensions:dat|max:10240',
            'device_id' => 'nullable|exists:biometric_devices,id',
        ]);

        $file = $validated['file'];
        $contents = $file->get();
        if (str_starts_with($contents, "\xFF\xFE")) {
            $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($contents, "\xFE\xFF")) {
            $contents = mb_convert_encoding(substr($contents, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        $logs = [];
        $skippedLines = 0;
        $dates = [];

        foreach (preg_split('/\r\n|\n|\r/', $contents) as $line) {
            $log = $attlogParser->parseLine($line);
            if ($log === null) {
                $skippedLines++;
                continue;
            }

            $logs[] = $log;
            $dates[] = Carbon::parse($log['timestamp'])->toDateString();
        }

        if ($logs === []) {
            throw ValidationException::withMessages([
                'file' => 'No valid attendance rows were found. Upload a tab-separated ZKTeco ATTLOG .dat file.',
            ]);
        }

        $device = isset($validated['device_id'])
            ? BiometricDevice::findOrFail($validated['device_id'])
            : null;
        $processed = DB::transaction(
            fn () => $attendanceService->processImportedLogs(
                $logs,
                $device?->name,
                $device,
                $file->getClientOriginalName()
            )
        );

        $skippedRows = $skippedLines + count($logs) - $processed;
        $dateFrom = min($dates);
        $dateTo = max($dates);
        $success = "Saved ".count($logs)." biometric log(s) from {$file->getClientOriginalName()}.";
        $success .= $processed > 0
            ? " Imported {$processed} attendance punch(es)."
            : ' No attendance punches matched an employee.';

        return redirect()
            ->route('admin.attendance.import')
            ->with('success', $success)
            ->with('import_result', [
                'processed' => $processed,
                'logs' => count($logs),
                'skipped' => $skippedRows,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]);
    }

    public function hrAdmin(Request $request, AttendanceAbsenceReconciler $absenceReconciler)
    {
        $perPageOptions = [10, 20, 50, 100];
        $perPageInput = $request->query('per_page', '10');
        abort_unless(
            is_scalar($perPageInput) && in_array((string) $perPageInput, array_map('strval', $perPageOptions), true),
            422,
            'Choose 10, 20, 50, or 100 records per page.'
        );
        $perPage = (int) $perPageInput;

        $this->queueAttendanceReplay();

        $dateFrom = $request->get('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->get('date_to', now()->toDateString());
        $dateTo = min(Carbon::parse($dateTo)->toDateString(), Carbon::today()->toDateString());
        $absenceReconciler->reconcile($dateFrom, $dateTo);
        $employeeId = $request->get('employee_id');
        $status = $request->get('status');

        $employees = Employee::where('is_active', true)
            ->with(['department', 'position', 'status'])
            ->orderBy('first_name', 'asc')
            ->get();
        $selectedEmployee = $employeeId
            ? Employee::where('is_active', true)->findOrFail($employeeId)
            : null;

        $query = Attendance::with(['employee.department', 'employee.position', 'employee.status'])
            ->whereHas('employee', fn ($query) => $query->where('is_active', true))
            ->whereDate('attendance_date', '>=', $dateFrom)
            ->whereDate('attendance_date', '<=', $dateTo);

        if ($employeeId) {
            $query->where('employee_id', $employeeId);
        }

        $recordedAttendances = $query->get();
        $calendarAttendanceByDate = $recordedAttendances->groupBy(
            fn (Attendance $attendance) => $attendance->attendance_date->toDateString()
        );
        $calendarDays = collect();
        $calendarDate = Carbon::parse($dateFrom)->startOfDay();
        $calendarEndDate = Carbon::parse($dateTo)->startOfDay();

        for (; $calendarDate->lte($calendarEndDate); $calendarDate->addDay()) {
            $dayAttendances = $calendarAttendanceByDate->get($calendarDate->toDateString(), collect());
            $present = $dayAttendances->whereIn('status', ['Present', 'Half Day'])->count();
            $late = $dayAttendances->where('status', 'Late')->count();
            $overtime = $dayAttendances->where('status', 'Overtime')->count();
            $undertime = $dayAttendances->where('status', 'Undertime')->count();
            $leave = $dayAttendances->where('status', 'Leave')->count();
            $absent = $dayAttendances->where('status', 'Absent')->count();

            $calendarDays->push([
                'date' => $calendarDate->copy(),
                'total' => $dayAttendances->count(),
                'present' => $present,
                'late' => $late,
                'overtime' => $overtime,
                'undertime' => $undertime,
                'leave' => $leave,
                'absent' => $absent,
                'other' => $dayAttendances->count() - $present - $late - $overtime - $undertime - $leave - $absent,
            ]);
        }
        $calendarLeadingDays = (int) Carbon::parse($dateFrom)->dayOfWeek;

        $attendances = $this->buildHrDtrRows(
            $recordedAttendances,
            $employees,
            Carbon::parse($dateFrom),
            Carbon::parse($dateTo),
            $employeeId
        );

        if (in_array($status, ['Present', 'Late', 'Overtime', 'Undertime', 'Absent', 'Leave', 'Half Day'], true)) {
            $attendances = $attendances->where('status', $status)->values();
        } else {
            $status = '';
        }

        $totalCount = $attendances->count();
        $presentCount = $attendances->whereIn('status', ['Present', 'Half Day'])->count();
        $lateCount = $attendances->where('status', 'Late')->count();
        $overtimeCount = $attendances->where('status', 'Overtime')->count();
        $undertimeCount = $attendances->where('status', 'Undertime')->count();
        $leaveCount = $attendances->where('status', 'Leave')->count();
        $absentCount = $attendances->where('status', 'Absent')->count();
        $otherCount = $totalCount - $presentCount - $lateCount - $overtimeCount - $undertimeCount - $leaveCount - $absentCount;

        $attendances = new LengthAwarePaginator(
            $attendances->forPage((int) $request->get('page', 1), $perPage)->values(),
            $totalCount,
            $perPage,
            (int) $request->get('page', 1),
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $overtimePunches = $this->getOvertimePunches($dateFrom, $dateTo, $employeeId);

        return view('admin.attendance.hr_admin', compact(
            'attendances',
            'dateFrom',
            'dateTo',
            'employees',
            'employeeId',
            'status',
            'selectedEmployee',
            'calendarDays',
            'calendarLeadingDays',
            'totalCount',
            'perPage',
            'perPageOptions',
            'presentCount',
            'lateCount',
            'overtimeCount',
            'overtimePunches',
            'undertimeCount',
            'leaveCount',
            'absentCount',
            'otherCount'
        ));
    }

    private function queueAttendanceReplay(?string $from = null, ?string $to = null): void
    {
        $devices = BiometricDevice::query()
            ->where('is_active', true)
            ->where('sync_mode', 'push')
            ->whereNotNull('serial_number')
            ->get();

        foreach ($devices as $device) {
            $throttleKey = "zkteco.attlog-auto-refresh.{$device->serial_number}";
            $hasExplicitRange = $from !== null || $to !== null;
            if (! $hasExplicitRange && ! Cache::add($throttleKey, true, now()->addMinutes(10))) {
                continue;
            }

            Cache::put($throttleKey, true, now()->addMinutes(10));
            Cache::put(
                "zkteco.attlog-replay.{$device->serial_number}",
                [
                    'from' => $this->attendanceReplayStartDate($from, $to),
                    'to' => Carbon::parse($to ?? now())->toDateString(),
                ],
                now()->addDay()
            );
        }
    }

    private function attendanceReplayStartDate(?string $from, ?string $to): string
    {
        $toDate = Carbon::parse($to ?? now())->startOfDay();
        $fromDate = Carbon::parse($from ?? $toDate->copy()->subDays(7))->startOfDay();
        $earliestAllowedDate = $toDate->copy()->subDays(30);

        return $fromDate->lt($earliestAllowedDate)
            ? $earliestAllowedDate->toDateString()
            : $fromDate->toDateString();
    }

    /**
     * Return saved attendance rows in ascending date and check-in order.
     */
    private function buildHrDtrRows($recordedAttendances, $employees, Carbon $dateFrom, Carbon $dateTo, $employeeId)
    {
        return $recordedAttendances
            ->when($employeeId, fn ($collection) => $collection->where('employee_id', $employeeId))
            ->sort(function (Attendance $left, Attendance $right) {
                return $left->attendance_date <=> $right->attendance_date
                    ?: strcmp((string) $left->check_in_time, (string) $right->check_in_time);
            })
            ->values();
    }

    private function getOvertimePunches(string $dateFrom, string $dateTo, $employeeId = null)
    {
        return BiometricLog::query()
            ->with('employee')
            ->whereHas('employee', fn ($query) => $query->where('is_active', true))
            ->whereNotNull('employee_id')
            ->whereIn('status_code', ['4', '5'])
            ->whereDate('occurred_at', '>=', $dateFrom)
            ->whereDate('occurred_at', '<=', $dateTo)
            ->when($employeeId, fn ($query) => $query->where('employee_id', $employeeId))
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($log) => $log->employee_id.'|'.$log->occurred_at->toDateString())
            ->map(function ($logs) {
                $firstLog = $logs->first();

                return [
                    'employee' => $firstLog->employee,
                    'employee_id' => $firstLog->employee?->employee_id,
                    'date' => $firstLog->occurred_at->toDateString(),
                    'overtime_in' => $logs
                        ->where('status_code', '4')
                        ->map(fn ($log) => $log->occurred_at->format('h:i:s A'))
                        ->implode(', '),
                    'overtime_out' => $logs
                        ->where('status_code', '5')
                        ->map(fn ($log) => $log->occurred_at->format('h:i:s A'))
                        ->implode(', '),
                ];
            })
            ->values();
    }

    public function receipt(Request $request, AttendanceAbsenceReconciler $absenceReconciler)
    {
        $scope = $request->get('scope', 'single');
        $dateFrom = $request->get('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->get('date_to', now()->toDateString());
        $dateTo = min(Carbon::parse($dateTo)->toDateString(), Carbon::today()->toDateString());
        $this->queueAttendanceReplay($dateFrom, $dateTo);
        $absenceReconciler->reconcile($dateFrom, $dateTo);
        $employeeId = $request->get('employee_id');

        $employee = ($scope === 'single' && $employeeId)
            ? Employee::where('is_active', true)->findOrFail($employeeId)
            : null;
        $employees = Employee::where('is_active', true)
            ->with(['department', 'position', 'status'])
            ->orderBy('first_name', 'asc')
            ->get();

        $query = Attendance::with(['employee.department', 'employee.position', 'employee.status'])
            ->whereHas('employee', fn ($query) => $query->where('is_active', true))
            ->whereDate('attendance_date', '>=', $dateFrom)
            ->whereDate('attendance_date', '<=', $dateTo);

        if ($scope === 'single' && $employeeId) {
            $query->where('employee_id', $employeeId);
        }

        $recordedAttendances = $query->get();
        $attendances = $this->buildHrDtrRows(
            $recordedAttendances,
            $employees,
            Carbon::parse($dateFrom),
            Carbon::parse($dateTo),
            $scope === 'single' ? $employeeId : null
        )->values();
        $overtimePunches = $this->getOvertimePunches(
            $dateFrom,
            $dateTo,
            $scope === 'single' ? $employeeId : null
        );

        $totalEmployees = $attendances->pluck('employee_id')->unique()->count();

        return view('admin.attendance.receipt', compact(
            'attendances',
            'overtimePunches',
            'scope',
            'employee',
            'dateFrom',
            'dateTo',
            'totalEmployees'
        ));
    }

    public function store(Request $request)
    {
        /** @var array{employee_id:int|string, attendance_date:string, check_in_time?:string|null, check_out_time?:string|null, status:string, source?:string|null, notes?:string|null, overtime_reason?:string|null} $data */
        $data = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'attendance_date' => 'required|date',
            'check_out_date' => 'nullable|date|after_or_equal:attendance_date',
            'check_in_time' => 'nullable|date_format:H:i,H:i:s',
            'check_out_time' => 'nullable|date_format:H:i,H:i:s',
            'status' => 'required|in:Present,Late,Absent,Half Day,Leave,Overtime,Undertime',
            'source' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'overtime_reason' => 'nullable|string|required_if:status,Overtime',
            'absence_reflection' => 'nullable|string|max:2000',
        ]);

        foreach (['check_in_time', 'check_out_time'] as $timeField) {
            if (! empty($data[$timeField])) {
                $data[$timeField] = Carbon::parse($data[$timeField])->format('H:i:s');
            }
        }

        if (
            ! in_array($data['status'], ['Absent', 'Leave', 'Overtime'], true)
            && (! empty($data['check_in_time']) || ! empty($data['check_out_time']))
        ) {
            $data['status'] = Attendance::statusForTimes(
                $data['check_in_time'] ?? null,
                $data['check_out_time'] ?? null,
                Carbon::parse($data['attendance_date'])->toDateString(),
                ! empty($data['check_out_time'])
                    ? Carbon::parse($data['check_out_date'] ?? $data['attendance_date'])->toDateString()
                    : null
            );
        }

        $attendanceDate = Carbon::parse($data['attendance_date'])->toDateString();
        $checkOutDate = ! empty($data['check_out_time'])
            ? Carbon::parse($data['check_out_date'] ?? $attendanceDate)->toDateString()
            : null;

        if (
            $checkOutDate === $attendanceDate
            && ! empty($data['check_in_time'])
            && ! empty($data['check_out_time'])
            && $data['check_out_time'] <= $data['check_in_time']
        ) {
            return back()
                ->withErrors(['check_out_time' => 'Check-out must be after check-in. For overnight shifts, choose a later check-out date.'])
                ->withInput();
        }

        $overtime = ($data['status'] ?? null) === 'Overtime';
        $attributes = [
            'employee_id' => $data['employee_id'],
            'attendance_date' => $attendanceDate,
            'check_out_date' => $checkOutDate,
            'check_in_time' => $data['check_in_time'] ?? null,
            'check_out_time' => $data['check_out_time'] ?? null,
            'status' => $data['status'],
            'source' => $data['source'] ?? 'Manual',
            'notes' => $data['notes'] ?? null,
            'overtime_reason' => $overtime ? ($data['overtime_reason'] ?? null) : null,
            'overtime_approval_status' => $overtime ? 'Pending' : null,
            'overtime_approval_reason' => null,
            'overtime_approved_by' => null,
            'overtime_approved_at' => null,
        ];

        $attendance = Attendance::create($attributes);

        if (
            ! $overtime
            && ! in_array($attendance->status, ['Absent', 'Leave'], true)
            && $attendance->overtime_approval_status !== 'Rejected'
            && Attendance::isOvertimeCheckout($attendance->check_out_time)
        ) {
            $attendance->forceFill([
                'status' => 'Overtime',
                'overtime_approval_status' => $attendance->overtime_approval_status ?? 'Pending',
                'overtime_reason' => $attendance->overtime_reason ?: 'Auto-detected from checkout time.',
            ])->save();
        }

        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'save_attendance',
                'model' => 'Attendance',
                'model_id' => null,
                'description' => 'Saved daily attendance record',
            ]);
        }

        return back()->with('success', 'Attendance saved.');
    }

    public function edit(Attendance $attendance)
    {
        $attendance->load('employee');

        return view('admin.attendance.edit', compact('attendance'));
    }

    public function update(Request $request, Attendance $attendance)
    {
        $attendanceDate = $attendance->attendance_date->toDateString();
        $data = $request->validate([
            'check_out_date' => ['nullable', 'date', 'after_or_equal:'.$attendanceDate],
            'check_in_time' => 'nullable|date_format:H:i,H:i:s',
            'check_out_time' => 'nullable|date_format:H:i,H:i:s',
            'status' => 'required|in:Present,Late,Absent,Half Day,Leave,Overtime,Undertime',
            'notes' => 'nullable|string',
            'overtime_reason' => 'nullable|string|required_if:status,Overtime',
            'absence_reflection' => 'nullable|string|max:2000',
        ]);

        foreach (['check_in_time', 'check_out_time'] as $timeField) {
            if (! empty($data[$timeField])) {
                $data[$timeField] = Carbon::parse($data[$timeField])->format('H:i:s');
            }
        }

        $checkOutDate = ! empty($data['check_out_time'])
            ? Carbon::parse($data['check_out_date'] ?? $attendanceDate)->toDateString()
            : null;

        if (
            $checkOutDate === $attendanceDate
            && ! empty($data['check_in_time'])
            && ! empty($data['check_out_time'])
            && $data['check_out_time'] <= $data['check_in_time']
        ) {
            return back()
                ->withErrors(['check_out_time' => 'Check-out must be after check-in. For overnight shifts, choose a later check-out date.'])
                ->withInput();
        }

        $status = $data['status'];
        if (
            ! in_array($status, ['Leave', 'Overtime'], true)
            && (! empty($data['check_in_time']) || ! empty($data['check_out_time']))
        ) {
            $status = Attendance::statusForTimes(
                $data['check_in_time'] ?? null,
                $data['check_out_time'] ?? null,
                $attendanceDate,
                $checkOutDate
            );
        }

        $overtime = $status === 'Overtime';
        $overtimeReason = $overtime ? ($data['overtime_reason'] ?? null) : null;
        if (
            ! $overtime
            && ! in_array($status, ['Absent', 'Leave'], true)
            && Attendance::isOvertimeCheckout($data['check_out_time'] ?? null)
        ) {
            $status = 'Overtime';
            $overtime = true;
            $overtimeReason = 'Auto-detected from checkout time.';
        }

        $attendance->forceFill([
            'check_out_date' => $checkOutDate,
            'check_in_time' => $data['check_in_time'] ?? null,
            'check_out_time' => $data['check_out_time'] ?? null,
            'status' => $status,
            'source' => 'Manual',
            'notes' => $data['notes'] ?? null,
            'absence_reflection' => $status === 'Absent'
                ? (array_key_exists('absence_reflection', $data) ? ($data['absence_reflection'] ? trim($data['absence_reflection']) : null) : $attendance->absence_reflection)
                : null,
            'overtime_reason' => $overtimeReason,
            'overtime_approval_status' => $overtime ? 'Pending' : null,
            'overtime_approval_reason' => null,
            'overtime_approved_by' => null,
            'overtime_approved_at' => null,
        ])->save();

        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'update_attendance',
                'model' => 'Attendance',
                'model_id' => $attendance->id,
                'description' => "Manually updated attendance record {$attendance->id}.",
            ]);
        }

        return redirect()
            ->route('admin.attendance.index', ['date' => $attendanceDate])
            ->with('success', 'Attendance record updated.');
    }

    public function fillMissingTime(Request $request, Attendance $attendance)
    {
        $attendanceDate = $attendance->attendance_date->toDateString();
        $data = $request->validate([
            'time_field' => 'required|in:check_in_time,check_out_time',
            'time' => 'required|date_format:H:i,H:i:s',
            'check_out_date' => ['nullable', 'date', 'after_or_equal:'.$attendanceDate],
            'reason' => 'required|string|max:2000',
        ]);

        $field = $data['time_field'];
        $time = Carbon::parse($data['time'])->format('H:i:s');
        $reason = trim($data['reason']);
        $label = $field === 'check_in_time' ? 'check-in' : 'check-out';

        DB::transaction(function () use ($attendance, $data, $attendanceDate, $field, $time, $reason, $label) {
            $lockedAttendance = Attendance::query()
                ->lockForUpdate()
                ->findOrFail($attendance->id);

            if (! blank($lockedAttendance->{$field})) {
                throw ValidationException::withMessages([
                    $field => 'This punch already has a time and cannot be changed here.',
                ]);
            }

            $checkOutDate = $lockedAttendance->check_out_date?->toDateString() ?? $attendanceDate;
            if ($field === 'check_out_time') {
                $checkOutDate = Carbon::parse($data['check_out_date'] ?? $attendanceDate)->toDateString();
            }

            $checkInTime = $field === 'check_in_time' ? $time : $lockedAttendance->check_in_time;
            $checkOutTime = $field === 'check_out_time' ? $time : $lockedAttendance->check_out_time;

            if (
                $checkOutTime !== null
                && $checkInTime !== null
                && $checkOutDate === $attendanceDate
                && $checkOutTime <= $checkInTime
            ) {
                throw ValidationException::withMessages([
                    'time' => 'Check-out must be after check-in. For overnight shifts, choose a later check-out date.',
                ]);
            }

            $lockedAttendance->{$field} = $time;
            if ($field === 'check_out_time') {
                $lockedAttendance->check_out_date = $checkOutDate;
            }

            if (! in_array($lockedAttendance->status, ['Leave', 'Overtime'], true)) {
                $lockedAttendance->status = Attendance::statusForTimes(
                    $lockedAttendance->check_in_time,
                    $lockedAttendance->check_out_time,
                    $attendanceDate,
                    $lockedAttendance->check_out_date?->toDateString()
                );

                if (Attendance::isOvertimeCheckout($lockedAttendance->check_out_time)) {
                    $lockedAttendance->status = 'Overtime';
                    $lockedAttendance->overtime_approval_status ??= 'Pending';
                    $lockedAttendance->overtime_reason ??= 'Auto-detected from checkout time.';
                }
            }

            $reasonNote = sprintf(
                'HR attendance correction (%s %s): %s',
                $label,
                $time,
                $reason
            );
            $lockedAttendance->notes = filled($lockedAttendance->notes)
                ? $lockedAttendance->notes."\n".$reasonNote
                : $reasonNote;
            $lockedAttendance->save();

            if (class_exists('\App\Models\ActivityLog')) {
                \App\Models\ActivityLog::create([
                    'user_id' => Auth::id(),
                    'action' => 'fill_missing_attendance_time',
                    'model' => 'Attendance',
                    'model_id' => $lockedAttendance->id,
                    'description' => "Filled missing {$label} time for attendance record {$lockedAttendance->id}. Reason: {$reason}",
                ]);
            }
        });

        return back()->with('success', "Missing {$label} time filled.");
    }

    private function attendanceReportFilters(Request $request): array
    {
        return $request->validate([
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'employee_id' => 'nullable|exists:employees,id',
            'status' => 'nullable|in:Present,Late,Overtime,Undertime,Absent,Leave,Half Day',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|in:10,20,50,100',
        ]);
    }

    public function destroy(Attendance $attendance)
    {
        $employeeId = $attendance->employee_id;
        $attendanceDate = $attendance->attendance_date?->toDateString();
        $attendanceId = $attendance->id;
        $description = "Deleted attendance record {$attendanceId} for employee {$employeeId} on {$attendanceDate}.";

        DB::transaction(function () use ($attendance, $employeeId, $attendanceDate) {
            DB::table('attendance_absence_suppressions')->insertOrIgnore([
                'employee_id' => $employeeId,
                'attendance_date' => $attendanceDate,
                'created_at' => now(),
            ]);

            $attendance->delete();
        });

        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'delete_attendance',
                'model' => 'Attendance',
                'model_id' => $attendanceId,
                'description' => $description,
            ]);
        }

        return redirect()
            ->route('admin.attendance.index', ['date' => $attendanceDate])
            ->with('success', 'Attendance record deleted.');
    }

    public function updateStatus(Request $request)
    {
        $data = $request->validate([
            'employee_id' => 'required|exists:employees,id',
            'attendance_date' => 'required|date',
            'attendance_id' => 'nullable|integer|exists:attendances,id',
            'status' => 'required|in:Absent,Leave',
            'return_url' => 'nullable|url',
        ]);

        $attributes = [
            'status' => $data['status'],
            'check_in_time' => null,
            'check_out_time' => null,
            'source' => 'HR Admin DTR',
            'notes' => $data['status'] === 'Leave'
                ? 'Marked on leave by HR Admin.'
                : 'Marked absent by HR Admin.',
            'overtime_reason' => null,
            'overtime_approval_status' => null,
            'overtime_approval_reason' => null,
            'overtime_approved_by' => null,
            'overtime_approved_at' => null,
        ];

        $identity = [
            'employee_id' => $data['employee_id'],
            'attendance_date' => $data['attendance_date'],
        ];

        $attendance = ! empty($data['attendance_id'])
            ? Attendance::query()
                ->whereKey($data['attendance_id'])
                ->where('employee_id', $data['employee_id'])
                ->whereDate('attendance_date', $data['attendance_date'])
                ->firstOrFail()
            : Attendance::query()
                ->where('employee_id', $data['employee_id'])
                ->whereDate('attendance_date', $data['attendance_date'])
                ->whereIn('status', ['Absent', 'Leave'])
                ->first();

        if ($attendance) {
            abort_unless(in_array($attendance->status, ['Absent', 'Leave'], true), 422);
            $attendance->forceFill($attributes)->save();
        } else {
            Attendance::create($identity + $attributes);
        }

        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'update_attendance_status',
                'model' => 'Attendance',
                'model_id' => null,
                'description' => "Marked employee {$data['employee_id']} as {$data['status']} for {$data['attendance_date']}.",
            ]);
        }

        return $data['return_url']
            ? redirect()->to($data['return_url'])->with('success', 'Attendance status updated.')
            : back()->with('success', 'Attendance status updated.');
    }

    public function reviewOvertime(Request $request, Attendance $attendance)
    {
        if ($attendance->status !== 'Overtime') {
            return back()
                ->withFragment('attendance-'.$attendance->id)
                ->with('error', 'Only overtime records can be reviewed.');
        }

        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'reason' => 'required|string|max:1000',
        ]);

        $approvalStatus = $data['decision'] === 'approved' ? 'Approved' : 'Rejected';
        $attendance->forceFill([
            'status' => $approvalStatus === 'Approved'
                ? 'Overtime'
                : Attendance::statusForCheckIn($attendance->check_in_time),
            'overtime_approval_status' => $approvalStatus,
            'overtime_approval_reason' => $data['reason'],
            'overtime_approved_by' => Auth::id(),
            'overtime_approved_at' => now(),
        ])->save();

        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'review_overtime',
                'model' => 'Attendance',
                'model_id' => $attendance->id,
                'description' => 'Overtime ' . $data['decision'] . ' with reason: ' . $data['reason'],
            ]);
        }

        return back()
            ->withFragment('attendance-'.$attendance->id)
            ->with('success', 'Overtime review saved.');
    }
}
