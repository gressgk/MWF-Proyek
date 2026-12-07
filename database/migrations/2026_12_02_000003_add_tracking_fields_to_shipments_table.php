<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (!Schema::hasColumn('shipments', 'recipient_phone_last5')) {
                $table->text('recipient_phone_last5')->nullable()->after('last_tracked_at');
            }
            if (!Schema::hasColumn('shipments', 'last_tracking_attempt_at')) {
                $table->timestamp('last_tracking_attempt_at')->nullable()->after('recipient_phone_last5');
            }
            if (!Schema::hasColumn('shipments', 'tracking_attempt_token')) {
                $table->string('tracking_attempt_token', 64)->nullable()->after('last_tracking_attempt_at');
            }
            if (!Schema::hasColumn('shipments', 'tracking_failure_count')) {
                $table->unsignedInteger('tracking_failure_count')->nullable()->after('tracking_attempt_token');
            }
            if (!Schema::hasColumn('shipments', 'next_tracking_attempt_at')) {
                $table->timestamp('next_tracking_attempt_at')->nullable()->after('tracking_failure_count');
            }
            if (!Schema::hasIndex('shipments', 'shipments_tracking_poll_idx')) {
                $table->index(['status', 'next_tracking_attempt_at'], 'shipments_tracking_poll_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (Schema::hasIndex('shipments', 'shipments_tracking_poll_idx')) {
                $table->dropIndex('shipments_tracking_poll_idx');
            }

            $columnsToDrop = [];
            foreach ([
                'next_tracking_attempt_at',
                'tracking_failure_count',
                'tracking_attempt_token',
                'last_tracking_attempt_at',
                'recipient_phone_last5',
            ] as $col) {
                if (Schema::hasColumn('shipments', $col)) {
                    $columnsToDrop[] = $col;
                }
            }

            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
