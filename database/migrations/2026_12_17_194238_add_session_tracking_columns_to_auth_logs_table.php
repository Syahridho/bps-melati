<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahan kolom pelacakan sesi pada `auth_logs` tanpa menghapus data lama.
     * - `role`: snapshot role user saat kejadian (data lama tetap null -> tampil "-").
     * - `session_id_hash`: HMAC-SHA256 dari session_id (bukan nilai mentah).
     * - `logged_in_at`: waktu login tercatat.
     * - `logged_out_at`: waktu logout / sesi berakhir.
     * - `logout_reason`: alasan berakhirnya sesi (logout, forced_logout, taken_over, expired).
     */
    public function up(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('auth_logs', 'role')) {
                $table->string('role', 40)->nullable()->after('user_id');
            }

            if (! Schema::hasColumn('auth_logs', 'session_id_hash')) {
                $table->string('session_id_hash', 64)->nullable()->after('event');
            }

            if (! Schema::hasColumn('auth_logs', 'logged_in_at')) {
                $table->timestamp('logged_in_at')->nullable()->after('session_id_hash');
            }

            if (! Schema::hasColumn('auth_logs', 'logged_out_at')) {
                $table->timestamp('logged_out_at')->nullable()->after('logged_in_at');
            }

            if (! Schema::hasColumn('auth_logs', 'logout_reason')) {
                $table->string('logout_reason', 30)->nullable()->after('logged_out_at');
            }

            $table->index(['session_id_hash', 'event'], 'auth_logs_session_hash_event_idx');
            $table->index(['event', 'created_at'], 'auth_logs_event_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('auth_logs', function (Blueprint $table) {
            $table->dropIndex('auth_logs_session_hash_event_idx');
            $table->dropIndex('auth_logs_event_created_idx');

            foreach (['logout_reason', 'logged_out_at', 'logged_in_at', 'session_id_hash', 'role'] as $column) {
                if (Schema::hasColumn('auth_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
