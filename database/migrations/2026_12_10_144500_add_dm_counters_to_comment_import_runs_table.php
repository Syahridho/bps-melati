<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comment_import_runs', function (Blueprint $table) {
            if (! Schema::hasColumn('comment_import_runs', 'appended')) {
                $table->unsignedInteger('appended')->default(0)->after('created');
            }
            if (! Schema::hasColumn('comment_import_runs', 'reopened')) {
                $table->unsignedInteger('reopened')->default(0)->after('appended');
            }
            if (! Schema::hasColumn('comment_import_runs', 'echo')) {
                $table->unsignedInteger('echo')->default(0)->after('reopened');
            }
        });
    }

    public function down(): void
    {
        Schema::table('comment_import_runs', function (Blueprint $table) {
            $table->dropColumn(['appended', 'reopened', 'echo']);
        });
    }
};
