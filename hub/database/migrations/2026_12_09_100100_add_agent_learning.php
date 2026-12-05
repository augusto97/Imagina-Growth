<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.12.0 (inteligencia.md §6.7 y §6.9, modulos.md M11): el agente con IA recuerda y aprende.
 *
 * - `ai_agent_settings.learning`: cómo aprende (`mode`: auto, review u off; `memory`: si recuerda lo que dice cada
 *   persona). Null: aprende solo y recuerda (los valores por defecto de `AgentSettings::learningRules`).
 * - `ai_agent_lessons` (`agl_`): lo que aprendió del equipo (al corregir una respuesta, cuando alguien respondió en su
 *   lugar o al cambiar una sugerencia). La lección es una regla corta sin datos de la persona; el ejemplo (lo que escribió
 *   el cliente, lo que dijo la IA y lo que respondió el equipo) va cifrado y se borra a los 180 días o con el contacto.
 * - `ai_contact_memories` (`acm_`): lo que la IA sabe de cada persona por lo que ella misma escribió (qué necesita, qué
 *   ya respondió) y lo que quedó pendiente, cifrado. Uno por contacto; se borra con el contacto y se une al fusionarlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('learning')->nullable()->after('follow_up');
        });

        Schema::create('ai_agent_lessons', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('lesson', 300);                    // la regla, sin correos, teléfonos ni nombres
            $table->string('kind', 12);                       // behavior | fact (un dato con cifras siempre pide aprobación)
            $table->string('status', 12);                     // active | pending | dismissed
            $table->string('source', 16);                     // correction | team_reply | edited | manual
            $table->char('turn_id', 26)->nullable();          // el turno del agente que la originó
            $table->char('conversation_id', 26)->nullable();
            $table->text('example')->nullable();              // cifrado: {customer, ai, team}
            $table->char('lesson_hash', 40);                  // sha1 del texto normalizado (une las repetidas)
            $table->unsignedInteger('times')->default(1);     // cuántas veces se volvió a aprender lo mismo
            $table->char('created_by', 26)->nullable();
            $table->char('reviewed_by', 26)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'lesson_hash']);
            $table->index(['workspace_id', 'status', 'updated_at']);
            $table->index(['workspace_id', 'turn_id']);
        });

        Schema::create('ai_contact_memories', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('contact_id', 26);
            $table->text('facts');                            // cifrado: [{text, quote}] lo que dijo la persona
            $table->text('pending')->nullable();              // cifrado: lo que quedó pendiente en la conversación
            $table->char('conversation_id', 26)->nullable();  // la última conversación que leyó
            $table->char('last_message_id', 26)->nullable();  // hasta qué mensaje leyó
            $table->timestamps();
            $table->unique(['workspace_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_contact_memories');
        Schema::dropIfExists('ai_agent_lessons');
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('learning');
        });
    }
};
