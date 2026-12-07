<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->timestamp('queued_at')->nullable()->after('last_error_message');
            $table->timestamp('last_attempt_at')->nullable()->after('queued_at');
            $table->timestamp('stuck_notified_at')->nullable()->after('last_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->dropColumn(['queued_at', 'last_attempt_at', 'stuck_notified_at']);
        });
    }
};
