<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_devices', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->change();
            $table->foreignId('biometric_device_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('biometric_devices')
                ->nullOnDelete();
            $table->string('device_user_name')->nullable()->after('device_identifier');
        });
    }

    public function down(): void
    {
        DB::table('employee_devices')->whereNull('employee_id')->delete();

        Schema::table('employee_devices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('biometric_device_id');
            $table->dropColumn('device_user_name');
            $table->foreignId('employee_id')->nullable(false)->change();
        });
    }
};
