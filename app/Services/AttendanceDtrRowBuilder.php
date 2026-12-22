<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AttendanceDtrRowBuilder
{
    public function build(
        Collection $recordedAttendances,
        Collection $employees,
        Carbon $dateFrom,
        Carbon $dateTo,
        int|string|null $employeeId = null
    ): Collection {
        if ($employeeId !== null) {
            $recordedAttendances = $recordedAttendances
                ->where('employee_id', $employeeId)
                ->values();
            $employees = $employees
                ->filter(fn (Employee $employee) => (string) $employee->id === (string) $employeeId)
                ->values();
        }

        $attendanceByEmployeeAndDate = $recordedAttendances->groupBy(
            fn (Attendance $attendance) => $attendance->employee_id.'|'.$attendance->attendance_date->toDateString()
        );
        $rows = $recordedAttendances
            ->filter(function (Attendance $attendance) {
                return ! $attendance->attendance_date->isWeekend()
                    || filled($attendance->check_in_time)
                    || filled($attendance->check_out_time)
                    || Holiday::isAttendanceStatus($attendance->status);
            })
            ->values();

        $date = $dateFrom->copy()->startOfDay();
        $lastDate = $dateTo->copy()->startOfDay();
        for (; $date->lte($lastDate); $date->addDay()) {
            if (! $date->isWeekend()) {
                continue;
            }

            foreach ($employees as $employee) {
                if (! $employee->joining_date || $employee->joining_date->gt($date)) {
                    continue;
                }

                $key = $employee->id.'|'.$date->toDateString();
                $hasPunchesOnDate = $attendanceByEmployeeAndDate
                    ->get($key, collect())
                    ->contains(fn (Attendance $attendance) => filled($attendance->check_in_time) || filled($attendance->check_out_time));
                $hasOvernightCheckoutOnDate = $recordedAttendances->contains(
                    fn (Attendance $attendance) => (string) $attendance->employee_id === (string) $employee->id
                        && $attendance->check_out_date?->toDateString() === $date->toDateString()
                        && filled($attendance->check_out_time)
                );
                $hasHolidayStatusOnDate = $attendanceByEmployeeAndDate
                    ->get($key, collect())
                    ->contains(fn (Attendance $attendance) => Holiday::isAttendanceStatus($attendance->status));

                if ($hasPunchesOnDate || $hasOvernightCheckoutOnDate || $hasHolidayStatusOnDate) {
                    continue;
                }

                $restDay = new Attendance([
                    'employee_id' => $employee->id,
                    'attendance_date' => $date->toDateString(),
                    'status' => 'Rest Day',
                    'source' => 'Rest Day',
                ]);
                $restDay->setRelation('employee', $employee);
                $restDay->setRelation('correctionRequests', collect());
                $restDay->setRelation('absenceReflectionRequests', collect());
                $rows->push($restDay);
            }
        }

        return $rows
            ->sort(function (Attendance $left, Attendance $right) {
                return $left->attendance_date <=> $right->attendance_date
                    ?: ((int) $left->employee_id <=> (int) $right->employee_id)
                    ?: strcmp((string) $left->check_in_time, (string) $right->check_in_time);
            })
            ->values();
    }
}
