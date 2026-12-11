<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->timestamp('first_completed_at')->nullable()->after('completed_at');
            $table->timestamp('last_reopened_at')->nullable()->after('first_completed_at');
            $table->unsignedInteger('reopen_count')->default(0)->after('last_reopened_at');
            $table->boolean('has_been_completed')->default(false)->after('reopen_count');
            $table->index(['has_been_completed', 'status'], 'tickets_lifecycle_status_idx');
        });

        Schema::create('ticket_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('reason', 64);
            $table->unsignedBigInteger('trigger_message_id')->nullable();
            $table->string('trigger_external_id', 191)->nullable();
            $table->string('trigger_author', 191)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['ticket_id', 'created_at'], 'ticket_status_histories_ticket_idx');
            $table->index(['ticket_id', 'reason', 'trigger_external_id'], 'ticket_status_histories_dedupe_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_status_histories');

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex('tickets_lifecycle_status_idx');
            $table->dropColumn([
                'first_completed_at',
                'last_reopened_at',
                'reopen_count',
                'has_been_completed',
            ]);
        });
    }
};
