<?php

use App\Models\Attendance;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('attendances')
            ->select([
                'id',
                'attendance_date',
                'check_out_date',
                'check_in_time',
                'check_out_time',
                'status',
            ])
            ->whereIn('status', ['Present', 'Late', 'Undertime', 'Half Day'])
            ->where(function ($query) {
                $query->whereNotNull('check_in_time')
                    ->orWhereNotNull('check_out_time');
            })
            ->orderBy('id')
            ->chunkById(100, function ($attendances) {
                foreach ($attendances as $attendance) {
                    $date = Carbon::parse($attendance->attendance_date)->toDateString();
                    $checkOutDate = $attendance->check_out_date
                        ? Carbon::parse($attendance->check_out_date)->toDateString()
                        : null;
                    $status = Attendance::statusForTimes(
                        $attendance->check_in_time,
                        $attendance->check_out_time,
                        $date,
                        $checkOutDate
                    );

                    if ($attendance->status === 'Half Day' && $status !== 'Undertime') {
                        continue;
                    }

                    if ($attendance->status !== $status) {
                        DB::table('attendances')
                            ->where('id', $attendance->id)
                            ->update([
                                'status' => $status,
                                'updated_at' => now(),
                            ]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Previously stored statuses cannot be restored reliably.
    }
};
