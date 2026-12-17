<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_off_days')) {
            Schema::create('user_off_days', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->date('date');
                $table->string('note', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['user_id', 'date'], 'user_off_days_user_date_unique');
                $table->index('date', 'user_off_days_date_index');
            });
        }

        if (! Schema::hasTable('user_attendances')) {
            Schema::create('user_attendances', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->date('date');
                $table->string('status', 20); // hadir | tidak_hadir
                $table->timestamp('first_activity_at')->nullable();
                $table->string('source', 30)->nullable(); // page_visit | scheduler
                $table->timestamps();

                $table->unique(['user_id', 'date'], 'user_attendances_user_date_unique');
                $table->index(['date', 'status'], 'user_attendances_date_status_index');
            });
        }

        // Catat tanggal mulai aktif fitur kehadiran (WIB) jika belum ada.
        // Tanggal sebelum tanggal ini tampil "Tidak ada data", bukan "Tidak Hadir".
        if (Schema::hasTable('settings')) {
            $exists = DB::table('settings')->where('key', 'attendance_tracking_started_at')->exists();
            if (! $exists) {
                DB::table('settings')->insert([
                    'key' => 'attendance_tracking_started_at',
                    'value' => now()->timezone('Asia/Jakarta')->toDateString(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_attendances');
        Schema::dropIfExists('user_off_days');
    }
};
