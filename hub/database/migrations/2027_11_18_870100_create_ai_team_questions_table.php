<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «El agente le pregunta a tu equipo» (0.87.0, docs/diseno/agente-pregunta-equipo.md §2.3): una fila por pregunta. La IA sigue
 * atendiendo el chat mientras alguien contesta y vuelve con la respuesta. Lo que se escribe (la pregunta, el contexto, las
 * respuestas sugeridas y la respuesta) va cifrado.
 *
 * `status` dice en qué quedó la pregunta y `outcome` en qué quedó la respuesta: sin valor, el cliente todavía no la sabe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_team_questions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->char('turn_id', 26)->nullable();             // el turno en que la preguntó
            $table->text('question');                            // cifrado
            $table->text('context')->nullable();                 // cifrado: de qué se trata, para contestar sin leer el chat
            $table->text('options')->nullable();                 // cifrado: hasta tres respuestas cortas
            $table->boolean('reusable')->default(false);         // la respuesta sirve para otros clientes otro día
            $table->string('status', 12)->default('pending');    // pending | answered | expired | taken | canceled
            $table->timestamp('due_at')->nullable();             // hasta cuándo espera, contado en el horario del negocio
            $table->text('answer')->nullable();                  // cifrado
            $table->char('answered_by', 26)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->string('outcome', 8)->nullable();            // told (la IA la dio) | team (quedó para una persona) | closed (ya no hace falta)
            $table->string('outcome_reason', 16)->nullable();    // por qué no la dio la IA: window | ai | channel | taken
            $table->char('reply_turn_id', 26)->nullable();       // el turno que la dio (o la está dando)
            $table->string('learned', 10)->nullable();           // saved | proposed
            $table->string('learned_id', 40)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'conversation_id', 'status']);
            $table->index(['status', 'due_at']);
            $table->index(['workspace_id', 'status', 'created_at']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_team_questions');
    }
};
