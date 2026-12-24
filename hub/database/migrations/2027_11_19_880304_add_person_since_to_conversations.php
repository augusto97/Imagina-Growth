<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `conversations.person_since` (0.88.0, modulos.md M11): desde cuándo espera a una persona el chat que la IA pasó (`ai_hold = handoff`).
 * `awaiting_since` no alcanza: la despedida de la IA la quita, y si ella le sigue haciendo compañía al cliente la vuelve a quitar en
 * cada respuesta. El chat parecía recién llegado con cada mensaje: «Ahora» lo mostraba al final y el tiempo máximo de respuesta no
 * avisaba nunca.
 *
 * Los chats que ya estaban pasados: desde el primer traspaso después de lo último que escribió el equipo (la regla de `ResponseClock`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('person_since')->nullable()->after('awaiting_since');
        });
        DB::table('conversations')->where('ai_hold', 'handoff')->where('status', '!=', 'closed')->orderBy('id')->select(['id', 'awaiting_since', 'last_inbound_at'])
            ->chunkById(500, function ($chats): void {
                foreach ($chats as $chat) {
                    $answered = DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', 'message')->whereNotIn('actor', ['ai', 'auto', 'system', 'api'])->max('id');
                    $handed = DB::table('conversation_events')->where('conversation_id', $chat->id)->where('kind', 'handoff')->where('id', '>', (int) $answered)->orderBy('id')->value('created_at');
                    $since = array_filter([$handed, $chat->awaiting_since]);
                    DB::table('conversations')->where('id', $chat->id)->update(['person_since' => $since !== [] ? min($since) : $chat->last_inbound_at]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('person_since');
        });
    }
};
