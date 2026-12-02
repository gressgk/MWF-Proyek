
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_dispatches', function (Blueprint $table) {
            $table->unsignedInteger('queue_attempts')->default(0);
            $table->timestamp('last_queued_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('notification_dispatches', function (Blueprint $table) {
            $table->dropColumn([
                'queue_attempts',
                'last_queued_at',
            ]);
        });
    }
};
