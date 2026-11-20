<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('attendances')
            ->where('source', 'ZKTeco')
            ->whereNull('check_in_time')
            ->whereNotNull('check_out_time')
            ->where('check_out_time', '>=', '05:00:00')
            ->where('check_out_time', '<', '13:00:00')
            ->where('status', 'Undertime')
            ->where(function ($query) {
                $query->whereNull('check_out_date')
                    ->orWhereColumn('check_out_date', 'attendance_date');
            })
            ->update([
                'status' => DB::raw("CASE WHEN check_out_time > '08:15:00' THEN 'Late' ELSE 'Present' END"),
                'check_in_time' => DB::raw('check_out_time'),
                'check_out_time' => null,
                'check_out_date' => null,
            ]);
    }

    public function down(): void
    {
        // The original punch direction cannot be recovered after correcting these records.
    }
};
