<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Asal rating: 'reporter' (pelapor lewat web/API) atau 'auto' (auto close).
     *
     * Nullable + default 'reporter' agar data lama tetap aman; baris tanpa
     * rating tidak dianggap berasal dari mana pun oleh UI (penanda hanya
     * ditampilkan saat nilainya 'auto').
     */
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->string('rating_source', 20)->nullable()->default('reporter')->after('rated_at');
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            $table->dropColumn('rating_source');
        });
    }
};
