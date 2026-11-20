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
            ->where('status', 'Overtime')
            ->where('overtime_reason', 'Auto-detected from checkout time.')
            ->where(function ($query) {
                $query->whereNull('overtime_approval_status')
                    ->orWhere('overtime_approval_status', 'Pending');
            })
            ->where(function ($query) {
                $query->whereNull('check_out_time')
                    ->orWhere('check_out_time', '<=', '18:00:00');
            })
            ->orderBy('id')
            ->chunkById(100, function ($attendances) {
                foreach ($attendances as $attendance) {
                    $date = Carbon::parse($attendance->attendance_date)->toDateString();
                    $checkOutDate = $attendance->check_out_date
                        ? Carbon::parse($attendance->check_out_date)->toDateString()
                        : null;

                    DB::table('attendances')
                        ->where('id', $attendance->id)
                        ->update([
                            'status' => Attendance::statusForTimes(
                                $attendance->check_in_time,
                                $attendance->check_out_time,
                                $date,
                                $checkOutDate
                            ),
                            'overtime_approval_status' => null,
                            'overtime_reason' => null,
                            'updated_at' => now(),
                        ]);
                }
            });
    }

    public function down(): void
    {
        // Previous automatic overtime statuses cannot be restored reliably.
    }
};
