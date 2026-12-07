<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            if (!Schema::hasColumn('campaigns', 'shipping_destination_id')) {
                $table->unsignedInteger('shipping_destination_id')->nullable()->after('satuan_barang');
            }
            if (!Schema::hasColumn('campaigns', 'shipping_destination_label')) {
                $table->string('shipping_destination_label', 255)->nullable()->after('shipping_destination_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $columnsToDrop = [];
            if (Schema::hasColumn('campaigns', 'shipping_destination_label')) {
                $columnsToDrop[] = 'shipping_destination_label';
            }
            if (Schema::hasColumn('campaigns', 'shipping_destination_id')) {
                $columnsToDrop[] = 'shipping_destination_id';
            }
            if ($columnsToDrop !== []) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
