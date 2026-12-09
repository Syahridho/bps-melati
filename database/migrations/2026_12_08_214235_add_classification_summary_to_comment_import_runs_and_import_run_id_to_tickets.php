<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comment_import_runs', function (Blueprint $table): void {
            $table->string('trigger_source', 24)->default('manual')->after('triggered_by');
            $table->unsignedInteger('pengaduan_count')->default(0)->after('skipped_reasons');
            $table->unsignedInteger('aspirasi_count')->default(0)->after('pengaduan_count');
            $table->unsignedInteger('permintaan_informasi_count')->default(0)->after('aspirasi_count');
            $table->unsignedInteger('thread_reply_count')->default(0)->after('permintaan_informasi_count');

            $table->index(['trigger_source', 'platform', 'started_at'], 'comment_import_runs_summary_idx');
        });

        DB::table('comment_import_runs')
            ->whereIn('triggered_by', ['scheduler', 'cli'])
            ->update(['trigger_source' => 'schedule']);

        Schema::table('tickets', function (Blueprint $table): void {
            $table->unsignedBigInteger('import_run_id')->nullable()->after('is_backfill');
            $table->index('import_run_id', 'tickets_import_run_id_idx');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_import_run_id_idx');
            $table->dropColumn('import_run_id');
        });

        Schema::table('comment_import_runs', function (Blueprint $table): void {
            $table->dropIndex('comment_import_runs_summary_idx');
            $table->dropColumn([
                'trigger_source',
                'pengaduan_count',
                'aspirasi_count',
                'permintaan_informasi_count',
                'thread_reply_count',
            ]);
        });
    }
};
