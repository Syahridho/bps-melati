<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            if (! Schema::hasColumn('tickets', 'channel_type')) {
                $table->string('channel_type', 20)->nullable()->default('comment')->after('source_app');
            }
            if (! Schema::hasColumn('tickets', 'sender_igsid')) {
                $table->string('sender_igsid', 191)->nullable()->after('external_author_handle');
            }

            $table->index(['channel_type', 'sender_igsid'], 'tickets_channel_type_sender_igsid_idx');
        });

        Schema::table('ticket_responses', function (Blueprint $table) {
            if (! Schema::hasColumn('ticket_responses', 'external_message_id')) {
                $table->string('external_message_id', 191)->nullable()->after('ig_comment_id');
            }
            if (! Schema::hasColumn('ticket_responses', 'sender_igsid')) {
                $table->string('sender_igsid', 191)->nullable()->after('ig_username');
            }
            if (! Schema::hasColumn('ticket_responses', 'channel_type')) {
                $table->string('channel_type', 20)->nullable()->after('source');
            }
            if (! Schema::hasColumn('ticket_responses', 'is_echo')) {
                $table->boolean('is_echo')->default(false)->after('channel_type');
            }
            if (! Schema::hasColumn('ticket_responses', 'dm_attachments')) {
                $table->json('dm_attachments')->nullable()->after('message');
            }

            $table->unique('external_message_id', 'ticket_responses_external_message_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table) {
            $table->dropUnique('ticket_responses_external_message_id_unique');
            $table->dropColumn([
                'external_message_id',
                'sender_igsid',
                'channel_type',
                'is_echo',
                'dm_attachments',
            ]);
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_channel_type_sender_igsid_idx');
            $table->dropColumn(['channel_type', 'sender_igsid']);
        });
    }
};
