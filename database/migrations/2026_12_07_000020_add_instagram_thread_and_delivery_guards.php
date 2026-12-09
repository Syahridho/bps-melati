<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->string('ig_comment_id', 191)->nullable()->after('external_author_handle');
            $table->string('ig_parent_id', 191)->nullable()->after('ig_comment_id');
            $table->string('ig_username', 191)->nullable()->after('ig_parent_id');
            $table->index('ig_parent_id', 'tickets_ig_parent_id_index');
        });

        // Backfill ringan: komentar yang sudah ada tetap dapat dibalas tanpa
        // menunggu command backfill. parent_id menyusul lewat command.
        DB::table('tickets')
            ->where('source_app', 'social_instagram')
            ->whereNull('ig_comment_id')
            ->select(['id', 'external_id', 'external_author_handle'])
            ->orderBy('id')
            ->chunk(500, function ($tickets): void {
                foreach ($tickets as $ticket) {
                    DB::table('tickets')->where('id', $ticket->id)->update([
                        'ig_comment_id' => $ticket->external_id,
                        'ig_username' => $ticket->external_author_handle,
                    ]);
                }
            });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->unique('ig_comment_id', 'tickets_ig_comment_id_unique');
        });

        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->string('idempotency_key', 191)->nullable()->after('platform');
            $table->string('ig_reply_id', 191)->nullable()->after('platform_reply_id');
            $table->string('error_code', 64)->nullable()->after('last_error_code');
            $table->text('error_message')->nullable()->after('error_code');
            $table->foreignId('reply_to_ticket_id')->nullable()->after('ticket_response_id')
                ->constrained('tickets')->nullOnDelete();
            $table->string('tag_username', 191)->nullable()->after('reply_to_ticket_id');
            $table->json('extra_tags')->nullable()->after('tag_username');
        });

        DB::table('social_reply_deliveries')->orderBy('id')->chunk(500, function ($deliveries): void {
            foreach ($deliveries as $delivery) {
                DB::table('social_reply_deliveries')->where('id', $delivery->id)->update([
                    'idempotency_key' => 'legacy-'.$delivery->id,
                    'ig_reply_id' => $delivery->platform === 'instagram' ? $delivery->platform_reply_id : null,
                    'error_code' => $delivery->last_error_code,
                    'error_message' => $delivery->last_error_message,
                ]);
            }
        });

        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->unique('idempotency_key', 'social_reply_deliveries_idempotency_unique');
            $table->index('ig_reply_id', 'social_reply_deliveries_ig_reply_index');
        });

        Schema::table('social_connections', function (Blueprint $table): void {
            $table->string('token_status', 32)->nullable()->after('status');
            $table->timestamp('token_expires_at')->nullable()->after('expires_at');
            $table->timestamp('last_checked_at')->nullable()->after('token_expires_at');
            $table->string('last_error_code', 64)->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('social_connections', function (Blueprint $table): void {
            $table->dropColumn(['token_status', 'token_expires_at', 'last_checked_at', 'last_error_code']);
        });

        Schema::table('social_reply_deliveries', function (Blueprint $table): void {
            $table->dropForeign(['reply_to_ticket_id']);
            $table->dropUnique('social_reply_deliveries_idempotency_unique');
            $table->dropIndex('social_reply_deliveries_ig_reply_index');
            $table->dropColumn([
                'idempotency_key',
                'ig_reply_id',
                'error_code',
                'error_message',
                'reply_to_ticket_id',
                'tag_username',
                'extra_tags',
            ]);
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropUnique('tickets_ig_comment_id_unique');
            $table->dropIndex('tickets_ig_parent_id_index');
            $table->dropColumn(['ig_comment_id', 'ig_parent_id', 'ig_username']);
        });
    }
};
