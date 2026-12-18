<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The files a message scheduled on the chat screen sends with its text
     * (`[{path, name, mime}]`, on the private disk), on the channels that
     * take files.
     */
    public function up(): void
    {
        Schema::table('chat_scheduled_messages', function (Blueprint $table) {
            $table->json('files')->nullable()->after('poll');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('chat_scheduled_messages', function (Blueprint $table) {
            $table->dropColumn('files');
        });
    }
};
