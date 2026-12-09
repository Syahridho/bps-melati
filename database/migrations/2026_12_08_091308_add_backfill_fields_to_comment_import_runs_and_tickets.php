<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comment_import_runs', function (Blueprint $table): void {
            $table->boolean('is_backfill')->default(false)->after('platform');
            $table->string('range_preset', 32)->nullable()->after('is_backfill');
            $table->timestamp('since')->nullable()->after('range_preset');
            $table->timestamp('until')->nullable()->after('since');
            $table->boolean('skip_existing')->default(true)->after('until');
            $table->unsignedInteger('max_comments')->nullable()->after('skip_existing');
            $table->unsignedInteger('media_total')->default(0)->after('max_comments');
            $table->unsignedInteger('media_processed')->default(0)->after('media_total');
            $table->json('cursor_state')->nullable()->after('skipped_reasons');
            $table->timestamp('cancel_requested_at')->nullable()->after('finished_at');
        });

        Schema::table('tickets', function (Blueprint $table): void {
            $table->boolean('is_backfill')->default(false)->after('source_app');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropColumn('is_backfill');
        });

        Schema::table('comment_import_runs', function (Blueprint $table): void {
            $table->dropColumn([
                'is_backfill',
                'range_preset',
                'since',
                'until',
                'skip_existing',
                'max_comments',
                'media_total',
                'media_processed',
                'cursor_state',
                'cancel_requested_at',
            ]);
        });
    }
};
