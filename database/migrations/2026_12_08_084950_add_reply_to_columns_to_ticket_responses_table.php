<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table): void {
            $table->foreignId('reply_to_id')
                ->nullable()
                ->after('source_response_id')
                ->constrained('ticket_responses')
                ->nullOnDelete();
            $table->foreignId('reply_to_ticket_id')
                ->nullable()
                ->after('reply_to_id')
                ->constrained('tickets')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table): void {
            $table->dropForeign(['reply_to_ticket_id']);
            $table->dropForeign(['reply_to_id']);
            $table->dropColumn(['reply_to_id', 'reply_to_ticket_id']);
        });
    }
};
