<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los dos relojes que le faltaban al chat para «Cuando algo no pasa» (0.93.0, modelo-de-datos.md §5):
 *
 * - `answered_at`: cuándo le contestaron de verdad, una persona o el agente. `last_outbound_at` no sirve: también lo mueve lo que sale
 *   solo, y un «¿Sigues ahí?» de la propia automatización volvía a empezar la cuenta y ya no se sabía si el cliente había respondido.
 * - `pending_since`: desde cuándo está en espera. Solo dice algo con `status = pending`.
 *
 * Lo de antes: lo último que salió en los abiertos que no esperan respuesta y, en los que están en espera, cuándo los dejaron así.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('answered_at')->nullable()->after('person_since');
            $table->timestamp('pending_since')->nullable()->after('answered_at');
            $table->index(['workspace_id', 'status', 'answered_at'], 'conversations_answered');
        });
        DB::table('conversations')->where('status', 'open')->whereNull('awaiting_since')->where('last_outbound_at', '>', now()->subDays(60))
            ->select('id')->chunkById(1000, function ($chats): void {
                DB::table('conversations')->whereIn('id', $chats->pluck('id')->all())->update(['answered_at' => DB::raw('last_outbound_at')]);
            });
        DB::table('conversations')->where('status', 'pending')->select(['id', 'last_message_at'])->chunkById(500, function ($chats): void {
            $since = DB::table('conversation_events')->whereIn('conversation_id', $chats->pluck('id')->all())->where('kind', 'status')
                ->whereRaw("JSON_VALUE(data, '$.to') = 'pending'")->groupBy('conversation_id')->selectRaw('conversation_id, MAX(created_at) AS at')->pluck('at', 'conversation_id');
            foreach ($chats as $chat) {
                DB::table('conversations')->where('id', $chat->id)->update(['pending_since' => $since[$chat->id] ?? $chat->last_message_at]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_answered');
            $table->dropColumn(['answered_at', 'pending_since']);
        });
    }
};
