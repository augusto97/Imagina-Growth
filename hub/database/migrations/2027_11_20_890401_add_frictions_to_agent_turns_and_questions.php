<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Lo que más te frena» (0.89.0, docs/diseno/se-mantiene-solo.md §6; modelo-de-datos.md §3).
 *
 * - `ai_agent_turns.friction_id`: por qué se quedó sin respuesta ese turno: la pregunta del agente (`ai_agent_questions.id`) o, si pidieron
 *   cita y no había espacio, el servicio (`booking_services.id`). Con ceros, ya se miró y no es algo que le falte saber (`FrictionSignals`). La
 *   cuenta de chats sale siempre de aquí: al borrar a una persona, unir contactos o purgar lo viejo, cuadra sola.
 * - `ai_agent_questions.theme`: el nombre corto del asunto («tus tiempos de entrega»), que se pone una vez y no cambia (cifrado).
 * - `ai_agent_questions.check_run_id`: la última vez que se probó la respuesta con esos chats (`ai_agent_test_runs.id`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->char('friction_id', 26)->nullable()->after('handoff_reason');
            $table->index(['workspace_id', 'friction_id', 'created_at', 'conversation_id'], 'ai_agent_turns_friction_index');
        });
        Schema::table('ai_agent_questions', function (Blueprint $table) {
            $table->text('theme')->nullable()->after('question');
            $table->char('check_run_id', 26)->nullable()->after('result_id');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_questions', function (Blueprint $table) {
            $table->dropColumn(['theme', 'check_run_id']);
        });
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->dropIndex('ai_agent_turns_friction_index');
            $table->dropColumn('friction_id');
        });
    }
};
