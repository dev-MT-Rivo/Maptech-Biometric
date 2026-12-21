<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->string('overtime_hr_approval_status', 20)->nullable();
            $table->text('overtime_hr_approval_reason')->nullable();
            $table->foreignId('overtime_hr_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('overtime_hr_approved_at')->nullable();
        });

        DB::table('attendances')
            ->where('status', 'Overtime')
            ->whereNull('overtime_approval_status')
            ->update(['overtime_approval_status' => 'Pending']);

        DB::table('attendances')
            ->where('status', 'Overtime')
            ->where('overtime_approval_status', 'Pending')
            ->update(['overtime_hr_approval_status' => 'Pending']);
    }

    public function down(): void
    {
        Schema::table('attendances', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('overtime_hr_approved_by');
            $table->dropColumn([
                'overtime_hr_approval_status',
                'overtime_hr_approval_reason',
                'overtime_hr_approved_at',
            ]);
        });
    }
};
