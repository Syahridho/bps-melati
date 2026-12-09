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
        Schema::create('instagram_threads', function (Blueprint $table) {
            $table->id();
            $table->string('media_id', 191)->nullable()->index();
            $table->string('top_level_comment_id', 191)->unique();
            $table->string('own_username', 191)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->foreignId('instagram_thread_id')
                ->nullable()
                ->after('ig_root_comment_id')
                ->constrained('instagram_threads')
                ->nullOnDelete();
        });

        Schema::table('ticket_responses', function (Blueprint $table) {
            $table->foreignId('instagram_thread_id')
                ->nullable()
                ->after('ticket_id')
                ->constrained('instagram_threads')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('instagram_thread_id');
        });

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('instagram_thread_id');
        });

        Schema::dropIfExists('instagram_threads');
    }
};
