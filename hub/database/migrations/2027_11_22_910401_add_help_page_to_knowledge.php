<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La página de ayuda (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): qué parte de lo que sabe el agente pueden leer los clientes. **Nada queda a la
 * vista al actualizar.** De cada pregunta o texto de la biblioteca:
 *
 * - `public_at`: desde cuándo se muestra; null, no se muestra.
 * - `public_topic`: su tema; null, «Otras preguntas».
 * - `public_slug`: el final de su dirección. Se pone la primera vez que se muestra y no cambia más.
 * - `public_checked`: las huellas de lo que parecía interno y una persona ya leyó y aceptó (`Support\InternalContent`).
 * - `from_chat`: salió de un chat con un cliente (una respuesta que se le enseñó desde ahí): alguien la lee antes de mostrarla.
 *
 * `ai_agent_settings.public_profile`: lo mismo para las políticas de la ficha, por parte (`{"shipping": {"at": …, "topic": …, "checked": […]}}`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_sources', function (Blueprint $table) {
            $table->timestamp('public_at')->nullable();
            $table->string('public_topic', 40)->nullable();
            $table->string('public_slug', 80)->nullable();
            $table->json('public_checked')->nullable();
            $table->boolean('from_chat')->default(false);
            $table->unique(['workspace_id', 'public_slug'], 'knowledge_sources_slug');
            $table->index(['workspace_id', 'public_at'], 'knowledge_sources_public');
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('public_profile')->nullable();
        });

        // Lo que ya se le había enseñado desde un chat: la respuesta a algo que no supo o a una pregunta del agente.
        $mark = function (string $table, string $column, string $prefix, ?callable $where = null): void {
            $query = DB::table($table)->select('id', 'workspace_id', $column)->whereNotNull($column);
            if ($where !== null) {
                $where($query);
            }
            $query->chunkById(500, function ($rows) use ($column, $prefix): void {
                foreach ($rows->groupBy('workspace_id') as $workspaceId => $own) {
                    $ids = $own->pluck($column)->map(fn ($id): string => $prefix !== '' && str_starts_with((string) $id, $prefix) ? substr((string) $id, strlen($prefix)) : (string) $id)->unique()->values()->all();
                    DB::table('knowledge_sources')->where('workspace_id', $workspaceId)->whereIn('id', $ids)->update(['from_chat' => true]);
                }
            });
        };
        $mark('knowledge_gaps', 'source_id', '');
        $mark('ai_agent_questions', 'result_id', 'kns_', fn ($query) => $query->where('saved_as', 'faq'));
        $mark('ai_team_questions', 'learned_id', 'kns_', fn ($query) => $query->where('learned', 'saved'));
    }

    public function down(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('public_profile');
        });
        Schema::table('knowledge_sources', function (Blueprint $table) {
            $table->dropIndex('knowledge_sources_public');
            $table->dropUnique('knowledge_sources_slug');
            $table->dropColumn(['public_at', 'public_topic', 'public_slug', 'public_checked', 'from_chat']);
        });
    }
};
