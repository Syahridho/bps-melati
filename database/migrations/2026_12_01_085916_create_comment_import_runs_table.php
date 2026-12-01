<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comment_import_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('platform', 32)->index();
            $table->string('status', 24)->default('running')->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('fetched')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('skipped')->default(0);
            $table->json('skipped_reasons')->nullable();
            $table->text('error_message')->nullable();
            $table->string('triggered_by', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['platform', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_import_runs');
    }
};
