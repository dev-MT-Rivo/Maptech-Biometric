<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Attendance extends Model
{
    protected $fillable = [
        'employee_id',
        'attendance_date',
        'check_out_date',
        'check_in_time',
        'check_out_time',
        'status',
        'source',
        'notes',
        'absence_reflection',
        'overtime_reason',
        'overtime_approval_status',
        'overtime_approval_reason',
        'overtime_approved_by',
        'overtime_approved_at',
    ];

    protected $casts = [
        'attendance_date' => 'date',
        'check_out_date' => 'date',
        'overtime_approved_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function correctionRequests(): HasMany
    {
        return $this->hasMany(AttendanceCorrectionRequest::class);
    }

    public function absenceReflectionRequests(): HasMany
    {
        return $this->hasMany(AttendanceAbsenceReflectionRequest::class);
    }

    public function overtimeApprovedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'overtime_approved_by');
    }

    public function timeCorrectionReasons(): array
    {
        return array_column($this->timeCorrectionEntries(), 'reason');
    }

    public function timeCorrectionEntries(): array
    {
        return collect(preg_split('/(?=HR attendance correction \()/', $this->notes ?? ''))
            ->map(fn ($note) => trim($note))
            ->filter(fn ($note) => str_starts_with($note, 'HR attendance correction ('))
            ->map(function ($note) {
                if (! preg_match('/^HR attendance correction \((check-in|check-out) ([^)]+)\): (.*)$/s', $note, $matches)) {
                    return null;
                }

                return [
                    'field' => $matches[1],
                    'time' => $matches[2],
                    'reason' => trim($matches[3]),
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public static function isOvertimeCheckout(?string $checkOutTime): bool
    {
        if (empty($checkOutTime)) {
            return false;
        }

        try {
            $time = Carbon::parse($checkOutTime)->format('H:i:s.u');
        } catch (\Throwable) {
            return false;
        }

        return $time > '18:00:00.000000';
    }

    public function clearAutoOvertimeIfCheckoutDoesNotQualify(): bool
    {
        if (
            $this->status !== 'Overtime'
            || $this->overtime_reason !== 'Auto-detected from checkout time.'
            || ! in_array($this->overtime_approval_status, [null, 'Pending'], true)
            || self::isOvertimeCheckout($this->check_out_time)
        ) {
            return false;
        }

        $this->status = self::statusForTimes(
            $this->check_in_time,
            $this->check_out_time,
            $this->attendance_date?->toDateString(),
            $this->check_out_date?->toDateString()
        );
        $this->overtime_approval_status = null;
        $this->overtime_reason = null;

        return true;
    }

    public static function isHalfDayCheckIn(?string $checkInTime): bool
    {
        if (empty($checkInTime)) {
            return false;
        }

        try {
            // Check-ins from 1:00 PM onward are treated as half day.
            return Carbon::parse($checkInTime)->format('H:i:s') >= '13:00:00';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function statusForCheckIn(?string $checkInTime): string
    {
        if (empty($checkInTime)) {
            return 'Present';
        }

        if (self::isHalfDayCheckIn($checkInTime)) {
            return 'Half Day';
        }

        try {
            return Carbon::parse($checkInTime)->format('H:i:s') > '08:15:00'
                ? 'Late'
                : 'Present';
        } catch (\Throwable) {
            return 'Present';
        }
    }

    public static function isUndertimeCheckout(
        ?string $checkOutTime,
        ?string $attendanceDate = null,
        ?string $checkOutDate = null
    ): bool {
        if (empty($checkOutTime)) {
            return false;
        }

        if ($attendanceDate && $checkOutDate && $attendanceDate !== $checkOutDate) {
            return false;
        }

        try {
            return Carbon::parse($checkOutTime)->format('H:i:s') < '16:00:00';
        } catch (\Throwable) {
            return false;
        }
    }

    public static function statusForTimes(
        ?string $checkInTime,
        ?string $checkOutTime,
        ?string $attendanceDate = null,
        ?string $checkOutDate = null
    ): string {
        if (self::isUndertimeCheckout($checkOutTime, $attendanceDate, $checkOutDate)) {
            return 'Undertime';
        }

        return self::statusForCheckIn($checkInTime);
    }
}
