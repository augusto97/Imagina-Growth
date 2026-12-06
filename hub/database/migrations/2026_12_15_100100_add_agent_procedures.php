<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.17.0 «Procedimientos» (inteligencia.md §6.14, modulos.md M11).
 *
 * - `ai_agent_settings.instruction_sections`: las instrucciones del negocio por secciones (tono y estilo, cómo vende,
 *   límites, casos especiales y las que agregue el dueño), cada una con su condición opcional (en horario o fuera de él,
 *   por canal, cliente nuevo o que ya compró). Sin secciones guardadas, las instrucciones de antes (`instructions`) son la
 *   primera sección; al guardar secciones, `instructions` queda con el texto unido (para volver atrás).
 * - `ai_agent_procedures` (`apr_`): lo que hace el equipo en una situación concreta (devoluciones, agendar, contraentrega):
 *   cuándo aplica, los pasos, cuándo pasar el chat a una persona, las herramientas que usa y su condición. El agente ve
 *   solo el índice (nombre, cuándo aplica y la condición) y abre el detalle con `open_procedure`. `key` es el nombre
 *   corto que usa la herramienta (único por espacio de trabajo). `uses_count` cuenta las veces que un chat real lo abrió.
 *   Se escribe como «Cuando… / Haz… / Cuidado con…» (`trigger`, `steps`, `cautions`).
 * - Borrador y publicar (0.17.0): la configuración del agente se edita en un borrador y el agente usa lo publicado.
 *   `ai_agent_settings.draft` guarda lo que cambió y aún no se publica (`{settings: {campo: valor}, updated_by, updated_at}`);
 *   la fila de cada procedimiento es su borrador y `published` lo que lee el agente (null: nunca publicado);
 *   `pending_delete`: se borra al publicar. `ai_agent_versions` (`agv_`) guarda la foto completa de cada publicación (quién,
 *   cuándo y qué cambió) para el historial y «Volver a esta versión» de la 0.18.0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('instruction_sections')->nullable()->after('instructions');
            $table->json('draft')->nullable()->after('learning');
        });

        Schema::create('ai_agent_procedures', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('key', 40);                        // nombre corto para open_procedure (devoluciones, agendar…)
            $table->string('name', 80);
            $table->string('trigger', 400);                   // cuándo aplica, en palabras del dueño
            $table->text('steps');                            // los pasos (hasta 4.000 caracteres)
            $table->string('cautions', 600)->nullable();      // «Cuidado con…»: lo que no debe hacer o prometer
            $table->string('handoff', 600)->nullable();       // cuándo pasar el chat a una persona
            $table->json('tools')->nullable();                // herramientas del agente que usa (search_products, book_appointment…)
            $table->json('conditions')->nullable();           // {hours: any|open|closed, channels: [], customer: any|new|returning}
            $table->string('status', 10);                     // active | off
            $table->string('origin', 10);                     // own | template | ai
            $table->string('template_key', 40)->nullable();
            $table->string('example', 300)->nullable();       // una pregunta de cliente para probarlo
            $table->unsignedSmallInteger('position')->default(0);
            $table->unsignedInteger('uses_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->boolean('reviewed')->default(true);       // false: borrador de la IA que espera en «Por revisar»
            $table->json('published')->nullable();            // lo que lee el agente (snapshot()); null: nunca publicado
            $table->boolean('pending_delete')->default(false); // se borra al publicar
            $table->char('created_by', 26)->nullable();
            $table->char('updated_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'key']);
            $table->index(['workspace_id', 'status', 'position']);
        });

        Schema::create('ai_agent_versions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->unsignedInteger('number');                // 0: la foto de antes de la primera publicación
            $table->longText('snapshot');                     // AgentConfig::snapshot(), cifrado
            $table->json('changes')->nullable();              // lo que cambió frente a la anterior (tipo, clave, nombre)
            $table->char('published_by', 26)->nullable();
            $table->timestamp('published_at');
            $table->timestamps();
            $table->unique(['workspace_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_versions');
        Schema::dropIfExists('ai_agent_procedures');
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn(['instruction_sections', 'draft']);
        });
    }
};
