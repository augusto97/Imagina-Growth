<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El aviso del momento (0.93.0, modelo-de-datos.md §5, docs/diseno/reglas-y-ritmo.md §4): lo que el agente tiene que saber hoy y mañana ya no
 * («Hoy cerramos a las 3»). Vale hasta `ends_at` y sale solo: nadie tiene que acordarse de quitarlo.
 * - `incident_id`: si se escribió desde «Muchos escriben por lo mismo».
 * - `removed_at` y `removed_by`: lo quitaron antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_moments', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('text', 400);
            $table->timestamp('ends_at');
            $table->char('incident_id', 26)->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->char('removed_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'ends_at'], 'agent_moments_live');
            $table->index('ends_at', 'agent_moments_ended');
            $table->foreign('workspace_id')->references('id')->on('workspaces')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_moments');
    }
};
