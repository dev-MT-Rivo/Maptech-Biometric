<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('password');
        });

        $employeeRoleId = DB::table('roles')->where('name', 'Employee')->value('id');

        if ($employeeRoleId !== null) {
            DB::table('users')
                ->where('role_id', $employeeRoleId)
                ->whereIn('id', function ($query) {
                    $query->select('user_id')
                        ->from('employees')
                        ->where(function ($query) {
                            $query->where('is_active', false)
                                ->orWhereNotNull('deleted_at');
                        });
                })
                ->update(['is_active' => false]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
