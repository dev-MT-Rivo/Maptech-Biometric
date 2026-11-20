<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\BiometricDevice;
use App\Models\Employee;
use App\Services\AttendanceAbsenceReconciler;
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
            ->whereDate('attendance_date', $date)
            ->orderBy('check_in_time')
            ->get();

        $employees = Employee::orderBy('first_name', 'asc')->get();

        return view('admin.attendance.index', compact('attendances', 'date', 'employees'));
    }

    public function importForm()
    {
        $devices = BiometricDevice::query()->orderBy('name')->get();

        return view('admin.attendance.import', compact('devices'));
    }

    public function importDat(Request $request, ZktecoAttendanceService $attendanceService)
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
            $line = trim($line);
            if ($line === '' || stripos($line, 'ATTLOG') !== false || str_starts_with($line, 'SN=')) {
                continue;
            }

            $parts = preg_split('/\t+/', $line);
            if (count($parts) < 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
                $skippedLines++;
                continue;
            }

            $status = trim($parts[2] ?? '0');
            if (count($parts) >= 4 && ! in_array($status, ['0', '1'], true)) {
                $status = trim($parts[3]);
            }
            if ($status !== '' && ! is_numeric($status)) {
                $skippedLines++;
                continue;
            }

            try {
                $timestamp = Carbon::parse(trim($parts[1]));
            } catch (\Throwable) {
                $skippedLines++;
                continue;
            }

            $logs[] = [
                'pin' => trim($parts[0]),
                'timestamp' => $timestamp->toDateTimeString(),
                'status' => $status === '' ? 0 : (int) $status,
            ];
            $dates[] = $timestamp->toDateString();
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
            fn () => $attendanceService->processImportedLogs($logs, $device?->name)
        );

        if ($processed === 0) {
            throw ValidationException::withMessages([
                'file' => 'No attendance was imported. Check that the file contains employee IDs or biometric IDs mapped in the system.',
            ]);
        }

        $skippedRows = $skippedLines + count($logs) - $processed;
        $dateFrom = min($dates);
        $dateTo = max($dates);

        return redirect()
            ->route('admin.attendance.import')
            ->with('success', "Imported {$processed} attendance punch(es) from {$file->getClientOriginalName()}.")
            ->with('import_result', [
                'processed' => $processed,
                'skipped' => $skippedRows,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ]);
    }

    public function hrAdmin(Request $request, AttendanceAbsenceReconciler $absenceReconciler)
    {
        $perPageOptions = [10, 20, 50, 100];
        $perPageInput = $request->query('per_page', '100');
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

        $employees = Employee::with(['department', 'position', 'status'])
            ->orderBy('first_name', 'asc')
            ->get();
        $selectedEmployee = $employeeId ? Employee::findOrFail($employeeId) : null;

        $query = Attendance::with(['employee.department', 'employee.position', 'employee.status'])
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

    public function receipt(Request $request, AttendanceAbsenceReconciler $absenceReconciler)
    {
        $scope = $request->get('scope', 'single');
        $dateFrom = $request->get('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->get('date_to', now()->toDateString());
        $dateTo = min(Carbon::parse($dateTo)->toDateString(), Carbon::today()->toDateString());
        $this->queueAttendanceReplay($dateFrom, $dateTo);
        $absenceReconciler->reconcile($dateFrom, $dateTo);
        $employeeId = $request->get('employee_id');

        $employee = ($scope === 'single' && $employeeId) ? Employee::findOrFail($employeeId) : null;
        $employees = Employee::with(['department', 'position', 'status'])
            ->orderBy('first_name', 'asc')
            ->get();

        $query = Attendance::with(['employee.department', 'employee.position', 'employee.status'])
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

        $totalEmployees = $attendances->pluck('employee_id')->unique()->count();

        return view('admin.attendance.receipt', compact(
            'attendances',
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

    public function fillMissingForm(Request $request, Attendance $attendance)
    {
        abort_if($attendance->check_in_time !== null && $attendance->check_out_time !== null, 404);

        $attendance->load('employee');
        $filters = $this->attendanceReportFilters($request);

        return view('admin.attendance.fill_missing', compact('attendance', 'filters'));
    }

    public function storeMissingTimes(Request $request, Attendance $attendance)
    {
        abort_if($attendance->check_in_time !== null && $attendance->check_out_time !== null, 404);

        $attendanceDate = $attendance->attendance_date->toDateString();
        $data = $request->validate([
            'check_out_date' => ['nullable', 'date', 'after_or_equal:'.$attendanceDate],
            'check_in_time' => 'nullable|date_format:H:i,H:i:s',
            'check_out_time' => 'nullable|date_format:H:i,H:i:s',
        ]);
        $filters = $this->attendanceReportFilters($request);

        $newTimes = [];
        foreach (['check_in_time', 'check_out_time'] as $timeField) {
            if (empty($data[$timeField])) {
                continue;
            }

            if ($attendance->{$timeField} !== null) {
                throw ValidationException::withMessages([
                    $timeField => 'This punch is already recorded and cannot be changed here.',
                ]);
            }

            $newTimes[$timeField] = Carbon::parse($data[$timeField])->format('H:i:s');
        }

        if ($newTimes === []) {
            $missingField = $attendance->check_in_time === null ? 'check_in_time' : 'check_out_time';
            throw ValidationException::withMessages([
                $missingField => 'Enter a time to fill at least one missing punch.',
            ]);
        }

        $checkInTime = $newTimes['check_in_time'] ?? $attendance->check_in_time;
        $checkOutTime = $newTimes['check_out_time'] ?? $attendance->check_out_time;
        $checkOutDate = $attendance->check_out_time !== null
            ? ($attendance->check_out_date?->toDateString() ?? $attendanceDate)
            : (isset($newTimes['check_out_time'])
                ? Carbon::parse($data['check_out_date'] ?? $attendanceDate)->toDateString()
                : null);

        if (
            $checkOutDate === $attendanceDate
            && ! empty($checkInTime)
            && ! empty($checkOutTime)
            && $checkOutTime <= $checkInTime
        ) {
            throw ValidationException::withMessages([
                'check_out_time' => 'Check-out must be after check-in. For overnight shifts, choose a later check-out date.',
            ]);
        }

        $status = $attendance->status === 'Overtime'
            ? 'Overtime'
            : Attendance::statusForTimes($checkInTime, $checkOutTime, $attendanceDate, $checkOutDate);
        $overtimeReason = $status === 'Overtime' ? $attendance->overtime_reason : null;
        if (
            $status !== 'Overtime'
            && ! in_array($status, ['Absent', 'Leave'], true)
            && Attendance::isOvertimeCheckout($checkOutTime)
        ) {
            $status = 'Overtime';
            $overtimeReason = 'Auto-detected from checkout time.';
        }

        $attendance->forceFill([
            'check_in_time' => $checkInTime,
            'check_out_date' => $checkOutDate,
            'check_out_time' => $checkOutTime,
            'status' => $status,
            'source' => 'Manual',
            'overtime_reason' => $overtimeReason,
            'overtime_approval_status' => $status === 'Overtime' ? 'Pending' : null,
            'overtime_approval_reason' => null,
            'overtime_approved_by' => null,
            'overtime_approved_at' => null,
        ])->save();

        if (class_exists('\App\Models\ActivityLog')) {
            \App\Models\ActivityLog::create([
                'user_id' => Auth::id(),
                'action' => 'fill_missing_attendance_time',
                'model' => 'Attendance',
                'model_id' => $attendance->id,
                'description' => "Filled missing punch time on attendance record {$attendance->id}.",
            ]);
        }

        return redirect()
            ->route('admin.attendance.hr-admin', $filters)
            ->with('success', 'Missing attendance time saved.');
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
