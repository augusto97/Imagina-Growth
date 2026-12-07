<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.23.0 «Varios agentes por función» (docs/diseno/varios-agentes.md, inteligencia.md §6.18, modulos.md M11).
 *
 * - `ai_agents` (`agp_`): los agentes con una función además del principal. La fila es el borrador; `published` es la
 *   foto que usan los chats (como `ai_agent_procedures`); `status` (activo o en pausa) se cambia al instante.
 * - `ai_agent_settings.routing`: las reglas de a quién va cada chat (entran en el borrador que se publica).
 * - `ai_agent_procedures.agents`: para qué agentes es cada procedimiento (null = todos, como hasta hoy).
 * - `conversations.ai_agent_id` (null = el principal), `ai_transfer` (cifrado: el último traspaso entre agentes) y
 *   `ai_routed_at` (cuándo se decidió el agente del ciclo: si es anterior a `opened_at`, el ciclo nuevo vuelve a decidir).
 * - `ai_agent_turns.ai_agent_id` y `ai_conversation_scores.ai_agent_id`: qué agente atendió el turno o el chat calificado.
 *   Sin clave foránea: un agente borrado conserva su historia (los repartos por agente lo saltan).
 * - Los planes guardados que no tienen el tope `ai_agents` lo toman de `config/igr-plans.php`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_agents', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('key', 32);                         // única por espacio de trabajo, nunca `main`
            $table->string('name', 40);
            $table->string('role', 12)->default('custom');     // sales | support | collections | booking | custom
            $table->string('avatar', 16)->nullable();          // emoji
            $table->string('description', 300)->nullable();    // para qué sirve (la leen los demás agentes)
            $table->string('persona_name', 60)->nullable();    // lo que personaliza; null = lo del principal
            $table->json('personality')->nullable();
            $table->text('scope')->nullable();
            $table->json('instruction_sections')->nullable();
            $table->json('skills')->nullable();
            $table->json('actions')->nullable();               // claves de acciones propias; null = todas las activas
            $table->json('discount_rules')->nullable();
            $table->json('follow_up')->nullable();
            $table->unsignedTinyInteger('max_steps')->nullable();
            $table->json('handoff_assignees')->nullable();     // usuarios (ids internos) al pasar el chat al equipo
            $table->json('transfer')->nullable();              // {enabled, to, when}
            $table->string('status', 8)->default('active');    // active | paused (al instante, fuera del borrador)
            $table->unsignedSmallInteger('position')->default(0);
            $table->json('published')->nullable();             // la foto publicada; null = nunca publicado
            $table->boolean('pending_delete')->default(false);
            $table->char('created_by', 26)->nullable();
            $table->char('updated_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'key']);
            $table->index(['workspace_id', 'position']);
        });

        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('routing')->nullable()->after('review');
        });

        Schema::table('ai_agent_procedures', function (Blueprint $table) {
            $table->json('agents')->nullable()->after('conditions');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->char('ai_agent_id', 26)->nullable()->after('ai_review_turn_id');
            $table->text('ai_transfer')->nullable()->after('ai_agent_id');          // cifrado
            $table->timestamp('ai_routed_at')->nullable()->after('ai_transfer');
            $table->index(['workspace_id', 'ai_agent_id']);
        });

        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->char('ai_agent_id', 26)->nullable()->after('conversation_id');
            $table->index(['workspace_id', 'ai_agent_id', 'created_at']);
        });

        Schema::table('ai_conversation_scores', function (Blueprint $table) {
            $table->char('ai_agent_id', 26)->nullable()->after('conversation_id');
            $table->index(['workspace_id', 'ai_agent_id', 'scored_at']);
        });

        // Los planes ya guardados toman el tope de agentes de la configuración (sin pisar uno que ya lo tenga).
        $defaults = (array) config('igr-plans.plans', []);
        foreach (DB::table('plans')->get(['id', 'limits']) as $plan) {
            $def = $defaults[(string) $plan->id]['limits'] ?? null;
            if (! is_array($def) || ! array_key_exists('ai_agents', $def)) {
                continue;
            }
            $limits = is_string($plan->limits) ? (array) json_decode($plan->limits, true) : [];
            if (array_key_exists('ai_agents', $limits)) {
                continue;
            }
            $limits['ai_agents'] = $def['ai_agents'];
            DB::table('plans')->where('id', $plan->id)->update(['limits' => json_encode($limits)]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_conversation_scores', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'ai_agent_id', 'scored_at']);
            $table->dropColumn('ai_agent_id');
        });
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'ai_agent_id', 'created_at']);
            $table->dropColumn('ai_agent_id');
        });
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'ai_agent_id']);
            $table->dropColumn(['ai_agent_id', 'ai_transfer', 'ai_routed_at']);
        });
        Schema::table('ai_agent_procedures', function (Blueprint $table) {
            $table->dropColumn('agents');
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('routing');
        });
        Schema::dropIfExists('ai_agents');
    }
};
