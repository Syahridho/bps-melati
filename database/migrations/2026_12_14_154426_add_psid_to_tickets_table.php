<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->string('psid', 64)->nullable()->after('sender_igsid');
            $table->index(['psid', 'channel_type', 'id'], 'tickets_psid_channel_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_psid_channel_id_idx');
            $table->dropColumn('psid');
        });
    }
};
