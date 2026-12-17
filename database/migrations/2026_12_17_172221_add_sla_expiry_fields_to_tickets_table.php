<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public const INDEX_SLA_DEADLINE = 'tickets_status_sla_deadline_index';

    public const INDEX_IS_EXPIRED = 'tickets_is_expired_index';

    public function up(): void
    {
        if (! Schema::hasColumn('tickets', 'sla_deadline_at')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->timestamp('sla_deadline_at')->nullable()->after('last_staff_response_at');
            });
        }

        if (! Schema::hasColumn('tickets', 'is_expired')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->boolean('is_expired')->default(false)->after('closed_reason');
            });
        }

        if (! Schema::hasColumn('tickets', 'expired_at')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->timestamp('expired_at')->nullable()->after('is_expired');
            });
        }

        if (! Schema::hasIndex('tickets', self::INDEX_SLA_DEADLINE)) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->index(['status', 'sla_deadline_at'], self::INDEX_SLA_DEADLINE);
            });
        }

        if (! Schema::hasIndex('tickets', self::INDEX_IS_EXPIRED)) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->index('is_expired', self::INDEX_IS_EXPIRED);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('tickets', self::INDEX_IS_EXPIRED)) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX_IS_EXPIRED);
            });
        }

        if (Schema::hasIndex('tickets', self::INDEX_SLA_DEADLINE)) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX_SLA_DEADLINE);
            });
        }

        if (Schema::hasColumn('tickets', 'expired_at')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropColumn('expired_at');
            });
        }

        if (Schema::hasColumn('tickets', 'is_expired')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropColumn('is_expired');
            });
        }

        if (Schema::hasColumn('tickets', 'sla_deadline_at')) {
            Schema::table('tickets', function (Blueprint $table): void {
                $table->dropColumn('sla_deadline_at');
            });
        }
    }
};
