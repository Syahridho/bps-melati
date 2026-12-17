<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->foreignId('parent_ticket_id')
                ->nullable()
                ->after('merged_into_id')
                ->constrained('tickets')
                ->nullOnDelete();
            $table->timestamp('last_inbound_dm_at')->nullable()->after('external_occurred_at');
            $table->timestamp('dm_window_expires_at')->nullable()->after('last_inbound_dm_at');

            $table->index(['sender_igsid', 'channel_type', 'id'], 'tickets_igsid_channel_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_igsid_channel_id_idx');
            $table->dropConstrainedForeignId('parent_ticket_id');
            $table->dropColumn(['last_inbound_dm_at', 'dm_window_expires_at']);
        });
    }
};
