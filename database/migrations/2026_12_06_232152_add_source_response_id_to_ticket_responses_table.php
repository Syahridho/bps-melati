<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table): void {
            $table->foreignId('source_response_id')
                ->nullable()
                ->after('ticket_id')
                ->constrained('ticket_responses')
                ->nullOnDelete();
            $table->unique('source_response_id', 'ticket_responses_source_response_unique');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table): void {
            $table->dropForeign(['source_response_id']);
            $table->dropUnique('ticket_responses_source_response_unique');
            $table->dropColumn('source_response_id');
        });
    }
};
