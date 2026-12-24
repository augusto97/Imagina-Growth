<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Si el cliente dice…» (0.93.0, modelo-de-datos.md §5, docs/diseno/reglas-y-ritmo.md §3).
 *
 * `message_conditions`: las frases que el negocio usa y cuánto aciertan. La frase vive donde se usa (la automatización, la condición, la
 * regla de reparto); esta tabla se arma con ellas y nunca al revés, así que una frase no puede quedar huérfana.
 * - `phrase_key`: la huella de la frase sin tildes, mayúsculas ni signos: la misma en dos lugares es una.
 * - `blocked`: la idea busca adivinar algo delicado de la persona (`health`, `faith`…): no se pregunta.
 * - `checked_at`: cuándo la IA revisó si era delicada; vacío, falta.
 *
 * `message_condition_reads`: qué se preguntó de cada mensaje y qué se dijo. Un mensaje se pregunta una vez aunque el trabajo se repita. No
 * guarda ningún texto: de cada frase que se dijo, en qué mensaje y en qué parte está (`said`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('message_conditions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('phrase', 160);
            $table->char('phrase_key', 16);
            $table->string('blocked', 16)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unsignedInteger('hits')->default(0);
            $table->timestamp('last_hit_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'phrase_key'], 'message_conditions_phrase');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
        });

        Schema::create('message_condition_reads', function (Blueprint $table) {
            $table->char('message_id', 26)->primary(); // el último de los mensajes seguidos que se leyeron juntos
            $table->char('workspace_id', 26);
            $table->json('asked');                     // las frases que se preguntaron (`phrase_key`)
            $table->json('said');                      // {phrase_key: [message_id, desde, largo]}
            $table->string('failed', 24)->nullable();  // por qué no se pudo leer (sin saldo, sin contestar…): cuenta como «no»
            $table->timestamp('created_at')->nullable();
            $table->index(['workspace_id', 'created_at'], 'message_condition_reads_recent');
            $table->index('created_at', 'message_condition_reads_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_condition_reads');
        Schema::dropIfExists('message_conditions');
    }
};
