<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const INDEX_SLA_WAITING = 'tickets_status_sla_waiting_deadline_index';

    public function up(): void
    {
        if (! Schema::hasColumn('tickets', 'sla_waiting_for')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->string('sla_waiting_for', 20)->nullable()->after('sla_deadline_at');
            });
        }

        if (! Schema::hasIndex('tickets', self::INDEX_SLA_WAITING)) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->index(['status', 'sla_waiting_for', 'sla_deadline_at'], self::INDEX_SLA_WAITING);
            });
        }

        if (! Schema::hasTable('ticket_sla_breaches')) {
            Schema::create('ticket_sla_breaches', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('ticket_id')->constrained()->cascadeOnDelete();
                $table->foreignId('pic_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('deadline_at')->nullable();
                $table->timestamp('expired_at');
                $table->timestamp('responded_at')->nullable();
                $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['ticket_id', 'responded_at'], 'ticket_sla_breaches_ticket_responded_index');
                $table->index(['pic_user_id', 'expired_at'], 'ticket_sla_breaches_pic_expired_index');
                $table->index('expired_at', 'ticket_sla_breaches_expired_at_index');
            });
        }

        // Catat waktu fitur keterlambatan SLA mulai aktif (WIB) agar data lama tidak dihukum surut.
        if (Schema::hasTable('settings')) {
            $exists = DB::table('settings')->where('key', 'sla_breach_tracking_started_at')->exists();
            if (! $exists) {
                DB::table('settings')->insert([
                    'key' => 'sla_breach_tracking_started_at',
                    'value' => now()->timezone('Asia/Jakarta')->toIso8601String(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_sla_breaches');

        if (Schema::hasIndex('tickets', self::INDEX_SLA_WAITING)) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX_SLA_WAITING);
            });
        }

        if (Schema::hasColumn('tickets', 'sla_waiting_for')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropColumn('sla_waiting_for');
            });
        }
    }
};
