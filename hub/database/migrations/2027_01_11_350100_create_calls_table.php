<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Llamadas de WhatsApp (0.35.0, docs/diseno/llamadas-whatsapp.md §4): una fila por llamada de un número oficial
 * (`meta_cloud`). Solo los datos de la llamada (quién, cuándo, cuánto duró y quién la atendió): **sin audio ni texto**,
 * porque el hub manda siempre `recording` y `transcription` en `DISABLED`. La oferta SDP de Meta tampoco se guarda aquí:
 * vive cifrada en la caché a lo sumo 2 minutos, mientras suena. `provider_call_id` (el `wacid.…` de Meta) es único por
 * número: el webhook es idempotente por él.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calls', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('channel_account_id', 26);
            $table->char('conversation_id', 26)->nullable();
            $table->char('contact_id', 26)->nullable();
            $table->string('provider_call_id', 191);
            $table->string('direction', 3);                    // in | out
            $table->string('status', 12);                      // ringing | answered | completed | missed | rejected | failed
            $table->char('answered_by', 26)->nullable();       // usuario que contestó
            $table->char('rejected_by', 26)->nullable();       // usuario que rechazó (null = el hub, por la regla)
            $table->timestamp('started_at');                   // cuando empezó a sonar
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->unsignedBigInteger('cost_minor')->nullable(); // solo las salientes (segunda parte), de call_analytics
            $table->char('currency', 3)->nullable();
            $table->string('end_reason', 32)->nullable();      // no_one_available | out_of_hours | timeout | rejected | customer | agent | failed
            $table->timestamps();
            $table->unique(['channel_account_id', 'provider_call_id']);
            $table->index(['workspace_id', 'started_at']);
            $table->index(['workspace_id', 'status']);
            $table->index(['conversation_id', 'started_at']);
            $table->index(['contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
    }
};
