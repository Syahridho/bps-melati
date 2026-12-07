<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table) {
            // Tanggapan internal hanya terlihat petugas dan tidak pernah
            // dikirim ke pelapor (kanal sosial maupun email).
            $table->boolean('is_internal')->default(false)->after('type');
            $table->index(['ticket_id', 'is_internal']);
        });
    }

    public function down(): void
    {
        Schema::table('ticket_responses', function (Blueprint $table) {
            $table->dropIndex(['ticket_id', 'is_internal']);
            $table->dropColumn('is_internal');
        });
    }
};
