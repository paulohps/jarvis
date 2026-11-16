<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A repeating scheduled message may be paused for a while: nothing goes
     * out before `paused_until` (its recurrence's next run is moved past it).
     */
    public function up(): void
    {
        Schema::table('chat_scheduled_messages', function (Blueprint $table) {
            $table->timestamp('paused_until')->nullable()->after('error');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('chat_scheduled_messages', function (Blueprint $table) {
            $table->dropColumn('paused_until');
        });
    }
};
