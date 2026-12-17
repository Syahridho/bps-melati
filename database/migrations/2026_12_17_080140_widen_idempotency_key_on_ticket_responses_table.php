<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table): void {
            $table->string('idempotency_key', 191)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table): void {
            $table->string('idempotency_key', 36)->nullable()->change();
        });
    }
};
