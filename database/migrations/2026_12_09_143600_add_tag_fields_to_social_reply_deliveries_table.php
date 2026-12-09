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
        Schema::table('social_reply_deliveries', function (Blueprint $table) {
            $table->boolean('tag_requested')->default(false)->after('extra_tags');
            $table->string('tag_mode', 20)->nullable()->after('tag_requested');
            $table->string('tag_error_code', 64)->nullable()->after('tag_mode');
            $table->text('tag_error_message')->nullable()->after('tag_error_code');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('social_reply_deliveries', function (Blueprint $table) {
            $table->dropColumn([
                'tag_requested',
                'tag_mode',
                'tag_error_code',
                'tag_error_message',
            ]);
        });
    }
};
