<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `tickets` ADD COLUMN `merged_into_id` BIGINT UNSIGNED NULL AFTER `instagram_thread_id`, ADD COLUMN `deleted_at` TIMESTAMP NULL AFTER `updated_at`, ALGORITHM=INSTANT');
            DB::statement('ALTER TABLE `tickets` ADD INDEX `tickets_merged_into_id_index` (`merged_into_id`), ADD INDEX `tickets_deleted_at_index` (`deleted_at`), ALGORITHM=INPLACE, LOCK=NONE');

            return;
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->unsignedBigInteger('merged_into_id')->nullable()->after('instagram_thread_id')->index();
            $table->softDeletes()->index();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `tickets` DROP INDEX `tickets_merged_into_id_index`, DROP INDEX `tickets_deleted_at_index`, ALGORITHM=INPLACE, LOCK=NONE');
            DB::statement('ALTER TABLE `tickets` DROP COLUMN `merged_into_id`, DROP COLUMN `deleted_at`, ALGORITHM=INSTANT');

            return;
        }

        Schema::table('tickets', function (Blueprint $table) {
            $table->dropIndex(['merged_into_id']);
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['merged_into_id', 'deleted_at']);
        });
    }
};
