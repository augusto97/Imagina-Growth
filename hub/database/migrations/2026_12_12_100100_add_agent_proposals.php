<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.14.0 (inteligencia.md §6.11, modulos.md M11): el agente con IA ordena lo que sabe.
 *
 * `ai_agent_proposals` (`akp_`): lo que el agente propone cambiar en su conocimiento (la ficha, las preguntas frecuentes,
 * los textos de la biblioteca, las reglas y las instrucciones) cuando encuentra cosas que chocan, se repiten, están en el
 * lugar equivocado o no se entienden. Nada cambia hasta que el dueño elige una opción. Los textos van cifrados.
 * `fingerprint` (único por espacio de trabajo) evita proponer dos veces lo mismo sobre las mismas versiones; si algo de lo
 * que toca cambia, la propuesta queda `stale` y la próxima revisión la vuelve a mirar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_agent_proposals', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('kind', 12);                       // conflict | duplicate | move | clarify
            $table->string('impact', 8);                      // high | medium | low
            $table->text('title');                            // cifrado: la propuesta en una línea
            $table->text('summary')->nullable();              // cifrado: por qué
            $table->text('question')->nullable();             // cifrado: lo que tiene que decidir el dueño (choques)
            $table->text('options');                          // cifrado: [{label, note?, changes: [...]}]
            $table->json('refs');                             // lo que toca: profile:<clave>, kns_…, agl_…, instructions, chk_…
            $table->json('versions');                         // {ref: huella} al proponer
            $table->string('status', 12);                     // pending | applied | dismissed | stale
            $table->unsignedTinyInteger('chosen')->nullable(); // la opción que eligió
            $table->string('origin', 12);                     // ai | rules
            $table->char('fingerprint', 40);
            $table->char('resolved_by', 26)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'fingerprint']);
            $table->index(['workspace_id', 'status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_proposals');
    }
};
