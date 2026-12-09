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
        Schema::table('ticket_responses', function (Blueprint $table) {
            $table->string('ig_comment_id', 191)->nullable()->unique()->after('reply_to_ticket_id');
            $table->string('ig_parent_comment_id', 191)->nullable()->after('ig_comment_id');
            $table->string('ig_username', 191)->nullable()->after('ig_parent_comment_id');
            $table->string('source', 32)->nullable()->after('ig_username');
            $table->timestamp('ig_deleted_at')->nullable()->after('source');
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('ig_deleted_at')->nullable()->after('ig_username');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table) {
            $table->dropUnique(['ig_comment_id']);
            $table->dropColumn([
                'ig_comment_id',
                'ig_parent_comment_id',
                'ig_username',
                'source',
                'ig_deleted_at',
            ]);
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('ig_deleted_at');
        });
    }
};
