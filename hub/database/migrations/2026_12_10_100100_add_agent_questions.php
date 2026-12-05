<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.13.0 (inteligencia.md §6.10, modulos.md M11): el agente con IA le pregunta al dueño para mejorar.
 *
 * `ai_agent_questions` (`aqs_`): lo que el agente quiere saber o confirmar (lo que los clientes preguntan y no sabe, lo
 * que respondió con duda, lo que respondió el equipo en su lugar, lo que falta en la ficha). Los textos van cifrados y
 * sin datos de los clientes. Lo que el dueño responde pasa a «Lo que sabe» (pregunta frecuente o la ficha) o a una
 * lección. La pregunta repetida no se vuelve a hacer (`question_hash`, único por espacio de trabajo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_agent_questions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->text('question');                         // cifrado: la pregunta para el dueño
            $table->text('context')->nullable();              // cifrado: {why, situation, examples}
            $table->string('kind', 12);                       // unknown | confirm | behavior | profile
            $table->string('target', 24);                     // faq | lesson | profile:<clave de la ficha>
            $table->text('proposed_answer')->nullable();      // cifrado: la respuesta que vio en el equipo o que quiere confirmar
            $table->string('status', 12);                     // pending | answered | dismissed
            $table->text('answer')->nullable();               // cifrado: lo que respondió el dueño
            $table->string('saved_as', 24)->nullable();       // faq | lesson | profile:<clave> | handoff
            $table->string('result_id', 40)->nullable();      // la fuente o la lección que quedó
            $table->json('refs')->nullable();                 // {gaps: [...], turns: [...]} de dónde salió
            $table->unsignedInteger('asks')->default(1);      // cuántas veces lo preguntaron los clientes
            $table->string('origin', 12);                     // ai | gaps | profile
            $table->char('question_hash', 40);
            $table->char('answered_by', 26)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'question_hash']);
            $table->index(['workspace_id', 'status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_questions');
    }
};
