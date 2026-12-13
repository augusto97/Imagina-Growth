<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * «Entrenar» (0.38.0, inteligencia.md §6.20, modulos.md M11): un chat donde el agente con IA le pregunta a una persona
 * del equipo lo que le falta saber, recibe correcciones («así no se responde a eso») y propone dónde guardar cada cosa
 * (la ficha, las preguntas frecuentes, las reglas o las instrucciones). Nada cambia hasta que alguien toca «Aplicar».
 *
 * `ai_agent_trainings` (`ats_`): una conversación de entrenamiento de una persona. `context` (cifrado) dice de dónde
 * salió: una respuesta del agente para corregir (lo que escribió el cliente y lo que respondió, sin datos personales),
 * una pregunta de «Te pregunta» o nada. `conversation_id` es el chat de esa respuesta, para borrar el contexto si se
 * borran los datos de la persona.
 *
 * `ai_agent_training_messages` (`atm_`): cada mensaje (`agent` u `owner`), cifrado. Los del agente pueden traer cambios
 * (`changes`, cifrados, con la forma de las propuestas de «Por revisar») y las huellas de lo que tocan (`versions`):
 * `pending` hasta que se aplican (`applied`), se mandan a revisión (`sent`, con la propuesta en `proposal_id`), se
 * descartan (`dismissed`) o algo de lo que tocan cambió antes (`stale`). `ask` dice qué preguntó el agente (la parte de
 * la ficha, la pregunta de «Te pregunta» o la respuesta a corregir), sin texto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_agent_trainings', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->string('status', 8);                      // open | closed
            $table->text('context')->nullable();              // cifrado: {kind, turn?, question?, customer?, reply?}
            $table->char('conversation_id', 26)->nullable();  // el chat de la respuesta a corregir
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'user_id', 'status', 'updated_at']);
            $table->index(['workspace_id', 'conversation_id']);
        });

        Schema::create('ai_agent_training_messages', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('training_id', 26);
            $table->string('role', 8);                        // agent | owner
            $table->text('text');                             // cifrado
            $table->json('ask')->nullable();                  // {kind: profile|question|turn|free, key?, question?}
            $table->text('changes')->nullable();              // cifrado: [{op, ref?, target?, key?, question?, text?}]
            $table->json('versions')->nullable();             // {ref: huella} al proponer
            $table->string('change_status', 10)->nullable();  // pending | applied | sent | dismissed | stale
            $table->string('origin', 8)->nullable();          // ai | rules
            $table->char('proposal_id', 26)->nullable();      // la propuesta de «Por revisar» (quien no administra la bandeja)
            $table->char('resolved_by', 26)->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['training_id', 'id']);
            $table->index(['workspace_id', 'change_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_training_messages');
        Schema::dropIfExists('ai_agent_trainings');
    }
};
