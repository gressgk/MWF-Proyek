<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            if (!Schema::hasColumn('shipments', 'origin_destination_id')) {
                $table->unsignedInteger('origin_destination_id')->nullable()->after('no_resi');
            }
            if (!Schema::hasColumn('shipments', 'destination_id')) {
                $table->unsignedInteger('destination_id')->nullable()->after('origin_destination_id');
            }
            if (!Schema::hasColumn('shipments', 'berat_gram')) {
                $table->unsignedInteger('berat_gram')->nullable()->after('destination_id');
            }
            if (!Schema::hasColumn('shipments', 'layanan_kurir')) {
                $table->string('layanan_kurir', 100)->nullable()->after('berat_gram');
            }
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $columnsToDrop = [];
            foreach (['layanan_kurir', 'berat_gram', 'destination_id', 'origin_destination_id'] as $col) {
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
