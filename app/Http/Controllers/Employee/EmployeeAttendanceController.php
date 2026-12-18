<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\AttendanceAbsenceReflectionRequest;
use App\Services\AttendanceAbsenceReconciler;
use App\Services\AttendanceDtrRowBuilder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeAttendanceController extends Controller
{
    public function index(
        Request $request,
        AttendanceAbsenceReconciler $absenceReconciler,
        AttendanceDtrRowBuilder $dtrRowBuilder
    )
    {
        $user = Auth::user();

        if (! $user || ! $user->employee) {
            abort(403, 'Employee profile not found.');
        }

        $employee = $user->employee()->with(['department', 'position', 'status'])->firstOrFail();
        $dateFrom = $request->get('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->get('date_to', now()->toDateString());
        $dateTo = min(Carbon::parse($dateTo)->toDateString(), Carbon::today()->toDateString());
        $absenceReconciler->reconcile($dateFrom, $dateTo);

        $recordedAttendances = Attendance::with([
            'employee.department',
            'employee.position',
            'employee.status',
            'absenceReflectionRequests.hrReviewer',
            'absenceReflectionRequests.adminReviewer',
        ])
            ->where('employee_id', $employee->id)
            ->whereDate('attendance_date', '>=', $dateFrom)
            ->whereDate('attendance_date', '<=', $dateTo)
            ->orderBy('attendance_date')
            ->get();
        $attendances = $dtrRowBuilder->build(
            $recordedAttendances,
            collect([$employee]),
            Carbon::parse($dateFrom),
            Carbon::parse($dateTo),
            $employee->id
        );

        $totalPresent = $attendances->where('status', 'Present')->count();
        $totalLate = $attendances->where('status', 'Late')->count();
        $totalAbsent = $attendances->where('status', 'Absent')->count();
        $totalLeave = $attendances->where('status', 'Leave')->count();
        $totalOvertime = $attendances->where('status', 'Overtime')->count();
        $totalUndertime = $attendances->where('status', 'Undertime')->count();
        $totalRestDay = $attendances->where('status', 'Rest Day')->count();

        return view('employee.attendance.index', compact(
            'employee',
            'attendances',
            'dateFrom',
            'dateTo',
            'totalPresent',
            'totalLate',
            'totalAbsent',
            'totalLeave',
            'totalOvertime',
            'totalUndertime',
            'totalRestDay'
        ));
    }

    public function submitAbsenceReflection(Request $request, Attendance $attendance)
    {
        $data = $request->validate([
            'reflection' => 'required|string|max:2000',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
        ]);
        $reflection = trim($data['reflection']);
        if ($reflection === '') {
            throw ValidationException::withMessages([
                'reflection' => 'Please provide your absence reflection.',
            ]);
        }

        $user = Auth::user();
        $employee = $user?->employee;
        abort_unless($employee && $attendance->employee_id === $employee->id, 404);

        DB::transaction(function () use ($attendance, $user, $reflection) {
            $lockedAttendance = Attendance::query()
                ->lockForUpdate()
                ->findOrFail($attendance->id);

            if (
                $lockedAttendance->status !== 'Absent'
                || filled($lockedAttendance->check_in_time)
                || filled($lockedAttendance->check_out_time)
                || $lockedAttendance->attendance_date->greaterThanOrEqualTo(today())
            ) {
                throw ValidationException::withMessages([
                    'reflection' => 'You can submit a reflection only for a past attendance record marked Absent with no recorded punches.',
                ]);
            }

            if (filled($lockedAttendance->absence_reflection)) {
                throw ValidationException::withMessages([
                    'reflection' => 'An approved absence reflection is already on file.',
                ]);
            }

            if ($lockedAttendance->absenceReflectionRequests()
                ->whereIn('status', ['Pending HR Approval', 'Pending Admin Approval'])
                ->exists()) {
                throw ValidationException::withMessages([
                    'reflection' => 'A reflection for this date is already awaiting approval.',
                ]);
            }

            AttendanceAbsenceReflectionRequest::create([
                'attendance_id' => $lockedAttendance->id,
                'submitted_by' => $user->id,
                'reflection' => $reflection,
                'status' => 'Pending HR Approval',
            ]);
        });

        return redirect()
            ->route('employee.attendance.index', [
                'date_from' => $data['date_from'] ?? $attendance->attendance_date->toDateString(),
                'date_to' => $data['date_to'] ?? $attendance->attendance_date->toDateString(),
            ])
            ->with('success', 'Absence reflection submitted for HR approval.');
    }

}
