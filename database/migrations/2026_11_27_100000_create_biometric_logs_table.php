<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('biometric_device_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ingest_source', 32)->index();
            $table->string('source_reference')->nullable();
            $table->string('pin', 100)->nullable()->index();
            $table->timestamp('occurred_at')->nullable()->index();
            $table->string('verification_code', 100)->nullable();
            $table->string('status_code', 100)->nullable();
            $table->string('work_code', 100)->nullable();
            $table->string('reserved', 255)->nullable();
            $table->text('raw_line')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->index(['pin', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_logs');
    }
};
