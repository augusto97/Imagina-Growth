<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Te confirmo y vuelvo» (0.87.0, docs/diseno/agente-pregunta-equipo.md §3): el agente quedó de avisarle a una persona cuando su pedido
 * salga, se pague o cambie. Una fila por pedido y chat; no lleva nada escrito por la persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_order_checks', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->char('turn_id', 26)->nullable();             // el turno en que lo prometió
            $table->char('site_id', 26);
            $table->char('order_id', 26)->nullable();            // el del hub, si ya había llegado: la revisión lo busca por su llave
            $table->string('order_number', 64);                  // el que ve la persona
            $table->string('waiting_for', 10);                   // shipment | payment | status
            $table->json('seen');                                // cómo estaba al prometerlo: status, paid, shipment y guides
            $table->json('news')->nullable();                    // lo que contestó la tienda y el hub todavía no sabe: kind, order y at
            $table->unsignedTinyInteger('attempts')->default(0); // cuántas veces se le preguntó a la tienda
            $table->timestamp('next_at')->nullable();            // cuándo se le vuelve a preguntar
            $table->timestamp('telling_at')->nullable();         // cuándo se mandó a contárselo, para no mandarlo dos veces
            $table->string('status', 14)->default('pending');    // pending | told | already_told | expired | canceled | team
            $table->string('reason', 16)->nullable();            // por qué le quedó al equipo: window | taken | channel | gone | same | unknown
            $table->char('reply_turn_id', 26)->nullable();       // el turno que se lo contó (o se lo está contando)
            $table->timestamps();
            $table->index(['workspace_id', 'conversation_id', 'status']);
            $table->index(['status', 'next_at']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_order_checks');
    }
};
