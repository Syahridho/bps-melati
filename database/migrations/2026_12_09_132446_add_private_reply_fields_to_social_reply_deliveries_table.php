<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->string('reply_channel', 24)->default('comment')->after('platform');
            $table->string('dm_status', 24)->nullable()->after('sent_at');
            $table->string('dm_message_id', 191)->nullable()->after('dm_status');
            $table->string('dm_recipient_id', 191)->nullable()->after('dm_message_id');
            $table->string('dm_conversation_id', 191)->nullable()->after('dm_recipient_id');
            $table->timestamp('dm_window_expires_at')->nullable()->after('dm_conversation_id');
            $table->string('dm_error_code', 64)->nullable()->after('dm_window_expires_at');
            $table->unsignedInteger('dm_error_subcode')->nullable()->after('dm_error_code');
            $table->text('dm_error_message')->nullable()->after('dm_error_subcode');
            $table->unsignedSmallInteger('dm_attempts')->default(0)->after('dm_error_message');
            $table->timestamp('dm_sent_at')->nullable()->after('dm_attempts');

            $table->index(['platform', 'target_external_id', 'dm_status'], 'social_reply_dm_target_idx');
            $table->index(['dm_recipient_id', 'dm_window_expires_at'], 'social_reply_dm_window_idx');
        });
    }

    public function down(): void
    {
        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->dropIndex('social_reply_dm_target_idx');
            $table->dropIndex('social_reply_dm_window_idx');
            $table->dropColumn([
                'reply_channel',
                'dm_status',
                'dm_message_id',
                'dm_recipient_id',
                'dm_conversation_id',
                'dm_window_expires_at',
                'dm_error_code',
                'dm_error_subcode',
                'dm_error_message',
                'dm_attempts',
                'dm_sent_at',
            ]);
        });
    }
};
