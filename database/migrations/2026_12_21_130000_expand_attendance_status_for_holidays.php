<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const HOLIDAY_STATUSES = ['Regular Holiday', 'Special Non-Working Holiday'];

    private const STATUS_VALUES = [
        'Present',
        'Late',
        'Absent',
        'Half Day',
        'Leave',
        'Overtime',
        'Undertime',
        'Regular Holiday',
        'Special Non-Working Holiday',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendances DROP CONSTRAINT IF EXISTS attendances_status_check');
        }

        Schema::table('attendances', function (Blueprint $table): void {
            $table->string('status', 50)->default('Present')->change();
        });

        if (DB::getDriverName() === 'pgsql') {
            $statuses = implode("', '", self::STATUS_VALUES);
            DB::statement("ALTER TABLE attendances ADD CONSTRAINT attendances_status_check CHECK (status IN ('{$statuses}'))");
        }
    }

    public function down(): void
    {
        DB::table('attendances')
            ->whereIn('status', self::HOLIDAY_STATUSES)
            ->update(['status' => 'Absent']);

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendances DROP CONSTRAINT IF EXISTS attendances_status_check');
        }

        Schema::table('attendances', function (Blueprint $table): void {
            $table->string('status', 20)->default('Present')->change();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE attendances ADD CONSTRAINT attendances_status_check CHECK (status IN ('Present', 'Late', 'Absent', 'Half Day', 'Leave', 'Overtime', 'Undertime'))");
        }
    }
};
