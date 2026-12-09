<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('duty_schedule_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('duty_schedule_id')->nullable()->constrained('duty_schedules')->restrictOnDelete();
            $table->date('date')->unique();
            $table->foreignId('original_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('replacement_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reason', 500);
            $table->timestamps();
        });

        Schema::table('duty_schedules', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('duty_schedules', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::dropIfExists('duty_schedule_overrides');
    }
};
