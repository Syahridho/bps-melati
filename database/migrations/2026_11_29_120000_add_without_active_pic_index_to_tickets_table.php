<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            if (! Schema::hasIndex('tickets', 'tickets_status_assignment_mode_assigned_to_index')) {
                $table->index(['status', 'assignment_mode', 'assigned_to'], 'tickets_status_assignment_mode_assigned_to_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('tickets', function (Blueprint $table) {
            if (Schema::hasIndex('tickets', 'tickets_status_assignment_mode_assigned_to_index')) {
                $table->dropIndex('tickets_status_assignment_mode_assigned_to_index');
            }
        });
    }
};