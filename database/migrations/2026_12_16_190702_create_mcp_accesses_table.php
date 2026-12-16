<?php

use App\Support\FriendlyId;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What an AI agent may reach through the MCP server (McpAccess): one row per
 * agent, with its own Sanctum token, the chat channels it may use and,
 * unless `all_conversations`, the only conversations it sees and messages.
 *
 * The tokens `jarvis:mcp-token` issued before (named `mcp:…`) keep working:
 * each gets an access with every channel and every conversation, as they
 * had.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_accesses', function (Blueprint $table) {
            $table->id();
            $table->friendlyId();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('personal_access_token_id')->unique()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('all_conversations')->default(false);
            $table->timestamps();
        });

        Schema::create('chat_provider_mcp_access', function (Blueprint $table) {
            $table->foreignId('mcp_access_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_provider_id')->constrained()->cascadeOnDelete();
            $table->primary(['mcp_access_id', 'chat_provider_id']);
        });

        Schema::create('chat_conversation_mcp_access', function (Blueprint $table) {
            $table->foreignId('mcp_access_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chat_conversation_id')->constrained()->cascadeOnDelete();
            $table->primary(['mcp_access_id', 'chat_conversation_id']);
        });

        $providerIds = DB::table('chat_providers')->pluck('id');

        DB::table('personal_access_tokens')
            ->where('tokenable_type', 'user')
            ->where('name', 'like', 'mcp:%')
            ->orderBy('id')
            ->get(['id', 'tokenable_id', 'name', 'created_at'])
            ->each(function (object $token) use ($providerIds): void {
                $accessId = DB::table('mcp_accesses')->insertGetId([
                    'friendly_id' => FriendlyId::generate('mcpa'),
                    'user_id' => $token->tokenable_id,
                    'personal_access_token_id' => $token->id,
                    'name' => mb_substr(mb_substr((string) $token->name, 4), 0, 60) ?: 'agent',
                    'all_conversations' => true,
                    'created_at' => $token->created_at,
                    'updated_at' => now(),
                ]);

                DB::table('chat_provider_mcp_access')->insert($providerIds->map(fn (int $providerId): array => ['mcp_access_id' => $accessId, 'chat_provider_id' => $providerId])->all());
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_conversation_mcp_access');
        Schema::dropIfExists('chat_provider_mcp_access');
        Schema::dropIfExists('mcp_accesses');
    }
};
