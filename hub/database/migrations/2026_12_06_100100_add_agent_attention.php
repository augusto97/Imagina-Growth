<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.8.0 (inteligencia.md §6.7, modulos.md M11): cuándo y a quién atiende el agente con IA, y por qué una
 * conversación no sigue esos ajustes.
 *
 * - `ai_agent_settings.attention`: `when` (always | no_reply | out_of_hours), `wait_minutes`, `instant_out_of_hours`,
 *   `who` (everyone | new_contacts) y `resume_hours` (cuántas horas sin que el equipo escriba para que la IA vuelva a
 *   un chat que una persona tomó; null: cuando se cierra la conversación).
 * - `conversations.ai_hold`: null (sigue los ajustes del agente), `person` (alguien eligió el modo de este chat),
 *   `team` (el equipo escribió: la IA vuelve en `ai_resume_at`) o `handoff` (la IA lo pasó a una persona).
 * - `conversations.handoff_summary` (cifrado): lo que la IA le deja al equipo al pasarle el chat.
 *
 * Los datos de antes: el horario «solo fuera de horario» pasa a `attention.when`; las palabras y la intención de
 * traspaso que nadie cambió (las de fábrica) se quitan, porque ahora la IA decide leyendo la conversación; los chats
 * que la IA ya había pasado quedan en `handoff`, los que alguien cambió a mano en `person` y los que pasaron por
 * escribir desde el celular o en los que el equipo escribió en las últimas 12 horas, en `team`.
 */
return new class extends Migration
{
    private const OLD_KEYWORDS = ['asesor', 'humano', 'persona', 'hablar con alguien'];

    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('attention')->nullable()->after('handoff_rules');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('ai_hold', 16)->nullable()->after('ai_mode');
            $table->timestamp('ai_resume_at')->nullable()->after('ai_hold');
            $table->text('handoff_summary')->nullable()->after('handoff_reason');   // cifrado
            $table->index(['workspace_id', 'ai_hold', 'status'], 'conversations_ai_hold_idx');
        });

        foreach (DB::table('ai_agent_settings')->get(['workspace_id', 'handoff_rules']) as $row) {
            $rules = json_decode((string) ($row->handoff_rules ?? '[]'), true);
            $rules = is_array($rules) ? $rules : [];
            $when = (($rules['hours']['mode'] ?? 'always') === 'out_of_hours') ? 'out_of_hours' : 'always';
            $keywords = array_values(array_map('strval', (array) ($rules['keywords'] ?? self::OLD_KEYWORDS)));
            if ($keywords === self::OLD_KEYWORDS) {
                $rules['keywords'] = [];
                if (array_values((array) ($rules['intents'] ?? ['complaint'])) === ['complaint']) {
                    $rules['intents'] = [];
                }
            }
            $rules += ['on_sale' => false, 'on_booking' => false];
            DB::table('ai_agent_settings')->where('workspace_id', $row->workspace_id)->update([
                'handoff_rules' => json_encode($rules),
                'attention' => json_encode(['when' => $when, 'wait_minutes' => 5, 'instant_out_of_hours' => true, 'who' => 'everyone', 'resume_hours' => 12]),
            ]);
        }

        DB::table('conversations')->where('ai_mode', 'off')->whereNotNull('handoff_reason')->where('handoff_reason', '!=', 'business_app')
            ->update(['ai_hold' => 'handoff']);
        DB::table('conversations')->where('ai_mode', 'off')->where('handoff_reason', 'business_app')
            ->update(['ai_hold' => 'team', 'handoff_reason' => null, 'ai_resume_at' => now()->addHours(12)]);
        // Chats en los que alguien del equipo escribió en las últimas 12 horas: la IA queda en pausa (no se mete en una
        // conversación que atiende una persona) y vuelve 12 horas después de ese último mensaje.
        DB::table('conversation_events')->where('kind', 'message')->whereNotIn('actor', ['ai', 'system'])->where('created_at', '>=', now()->subHours(12))
            ->groupBy('conversation_id')->selectRaw('conversation_id, MAX(created_at) AS last_at')->orderBy('conversation_id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('conversations')->where('id', $row->conversation_id)->whereNull('ai_hold')
                        ->update(['ai_hold' => 'team', 'ai_mode' => 'off', 'ai_resume_at' => Carbon::parse((string) $row->last_at)->addHours(12)]);
                }
            });
        // Lo que una persona eligió a mano en un chat (el último cambio de modo lo hizo alguien del equipo) se respeta.
        DB::table('conversation_events')->where('kind', 'ai_mode')->whereNotIn('actor', ['ai', 'system'])
            ->select(['conversation_id'])->distinct()->orderBy('conversation_id')
            ->chunk(500, function ($rows): void {
                $ids = array_values(array_map(fn ($r) => (string) $r->conversation_id, $rows->all()));
                DB::table('conversations')->whereIn('id', $ids)->whereNull('ai_hold')->update(['ai_hold' => 'person']);
            });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_ai_hold_idx');
            $table->dropColumn(['ai_hold', 'ai_resume_at', 'handoff_summary']);
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('attention');
        });
    }
};
