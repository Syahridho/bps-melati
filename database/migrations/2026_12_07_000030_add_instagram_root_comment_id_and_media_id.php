<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->string('ig_root_comment_id', 191)->nullable()->after('ig_parent_id');
            $table->string('media_id', 191)->nullable()->after('external_parent_id');
            $table->index('ig_root_comment_id', 'tickets_ig_root_comment_id_index');
        });

        DB::table('tickets')
            ->where('source_app', 'social_instagram')
            ->orderBy('id')
            ->chunk(500, function ($tickets): void {
                foreach ($tickets as $ticket) {
                    $root = trim((string) ($ticket->ig_parent_id ?? ''));
                    if ($root === '') {
                        $root = trim((string) ($ticket->ig_comment_id ?? $ticket->external_id ?? ''));
                    }

                    DB::table('tickets')->where('id', $ticket->id)->update([
                        'ig_root_comment_id' => $root !== '' ? $root : null,
                        'media_id' => $ticket->external_parent_id,
                    ]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table): void {
            $table->dropIndex('tickets_ig_root_comment_id_index');
            $table->dropColumn(['ig_root_comment_id', 'media_id']);
        });
    }
};
