<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

class AttendanceAbsenceReconciler
{
    public function reconcile(string $dateFrom, string $dateTo): void
    {
        DB::table('attendances as stale_absences')
            ->whereDate('stale_absences.attendance_date', '>=', $dateFrom)
            ->whereDate('stale_absences.attendance_date', '<=', $dateTo)
            ->whereIn('stale_absences.status', array_merge(['Absent'], Holiday::ATTENDANCE_STATUSES))
            ->where('stale_absences.source', 'Attendance Reconciliation')
            ->whereNull('stale_absences.check_in_time')
            ->whereNull('stale_absences.check_out_time')
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('attendances as recorded')
                    ->whereColumn('recorded.employee_id', 'stale_absences.employee_id')
                    ->whereColumn('recorded.id', '!=', 'stale_absences.id')
                    ->where('recorded.status', '!=', 'Absent')
                    ->where(function ($query) {
                        $query->whereRaw('DATE(recorded.attendance_date) = DATE(stale_absences.attendance_date)')
                            ->orWhere(function ($query) {
                                $query->whereRaw('DATE(recorded.attendance_date) < DATE(stale_absences.attendance_date)')
                                    ->whereRaw('DATE(recorded.check_out_date) >= DATE(stale_absences.attendance_date)');
                            });
                    });
            })
            ->delete();

        $date = Carbon::parse($dateFrom)->startOfDay();
        $requestedThrough = Carbon::parse($dateTo)->startOfDay()
            ->min(Carbon::today());
        $lastCompletedDate = $requestedThrough->copy()
            ->min(Carbon::today()->subDay());

        if ($date->gt($requestedThrough)) {
            return;
        }

        $holidayRecords = Holiday::query()
            ->whereDate('date', '>=', $date->toDateString())
            ->whereDate('date', '<=', $requestedThrough->toDateString())
            ->orderBy('id')
            ->get(['date', 'type']);
        $holidayStatuses = $holidayRecords
            ->groupBy(fn ($holiday) => $holiday->date->toDateString())
            ->map(fn ($holidays) => $holidays->first()->attendanceStatus());

        /** @var EloquentCollection<int, Employee> $employees */
        $employees = Employee::query()
            ->where('is_active', true)
            ->where('employment_status', 'Active')
            ->whereDate('joining_date', '<=', $requestedThrough)
            ->get(['id', 'joining_date']);

        for (; $date->lte($requestedThrough); $date->addDay()) {
            $dateString = $date->toDateString();
            $holidayStatus = $holidayStatuses->get($dateString);
            $isCompletedWeekday = $date->lte($lastCompletedDate) && $date->isWeekday();
            $targetStatus = $holidayStatus ?? ($isCompletedWeekday ? 'Absent' : null);

            $autoAttendanceQuery = Attendance::query()
                ->whereDate('attendance_date', $dateString)
                ->where('source', 'Attendance Reconciliation')
                ->whereNull('check_in_time')
                ->whereNull('check_out_time')
                ->whereIn('status', array_merge(['Absent'], Holiday::ATTENDANCE_STATUSES));

            if ($targetStatus !== null) {
                $autoAttendanceQuery->update([
                    'status' => $targetStatus,
                    'notes' => $holidayStatus
                        ? "Automatically marked {$holidayStatus} because this date is configured as a holiday."
                        : 'Automatically marked absent because no attendance was recorded for this weekday.',
                    'updated_at' => now(),
                ]);
            } else {
                Attendance::query()
                    ->whereDate('attendance_date', $dateString)
                    ->where('source', 'Attendance Reconciliation')
                    ->whereNull('check_in_time')
                    ->whereNull('check_out_time')
                    ->whereIn('status', Holiday::ATTENDANCE_STATUSES)
                    ->delete();
            }

            if ($targetStatus === null) {
                continue;
            }

            if (! $date->isWeekday() && ! $holidayStatus) {
                continue;
            }

            $eligibleEmployeeIds = $employees
                ->filter(fn (Employee $employee) => $employee->joining_date->lte($date))
                ->modelKeys();

            if ($eligibleEmployeeIds === []) {
                continue;
            }

            $existingEmployeeIds = Attendance::query()
                ->where(function ($query) use ($date) {
                    $query->whereDate('attendance_date', $date->toDateString())
                        ->orWhere(function ($query) use ($date) {
                            $query->whereDate('attendance_date', '<', $date->toDateString())
                                ->whereDate('check_out_date', '>=', $date->toDateString());
                        });
                })
                ->whereIn('employee_id', $eligibleEmployeeIds)
                ->pluck('employee_id')
                ->all();
            $suppressedEmployeeIds = $holidayStatus
                ? []
                : DB::table('attendance_absence_suppressions')
                    ->whereDate('attendance_date', $dateString)
                    ->whereIn('employee_id', $eligibleEmployeeIds)
                    ->pluck('employee_id')
                    ->all();
            $existingEmployeeIds = array_fill_keys($existingEmployeeIds, true);
            foreach ($suppressedEmployeeIds as $employeeId) {
                $existingEmployeeIds[$employeeId] = true;
            }
            $now = now();
            $missingAttendances = [];

            foreach ($eligibleEmployeeIds as $employeeId) {
                if (isset($existingEmployeeIds[$employeeId])) {
                    continue;
                }

                $missingAttendances[] = [
                    'employee_id' => $employeeId,
                    'attendance_date' => $date->toDateString(),
                    'check_in_time' => null,
                    'check_out_time' => null,
                    'status' => $targetStatus,
                    'source' => 'Attendance Reconciliation',
                    'notes' => $holidayStatus
                        ? "Automatically marked {$holidayStatus} because this date is configured as a holiday."
                        : 'Automatically marked absent because no attendance was recorded for this weekday.',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($missingAttendances, 100) as $attendanceChunk) {
                Attendance::query()->insertOrIgnore($attendanceChunk);
            }
        }
    }
}
