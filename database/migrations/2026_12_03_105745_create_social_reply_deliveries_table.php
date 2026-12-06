<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_reply_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_response_id')->constrained('ticket_responses')->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('status', 24)->default('pending')->index();
            $table->string('target_external_id', 191);
            $table->string('platform_reply_id', 191)->nullable()->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->text('last_error_message')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['ticket_response_id', 'platform'], 'social_reply_deliveries_response_platform_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_reply_deliveries');
    }
};
