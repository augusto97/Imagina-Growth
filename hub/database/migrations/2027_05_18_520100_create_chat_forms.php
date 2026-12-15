<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Formularios dentro del chat de WhatsApp (0.52.0, competencia-funciones-2026-12.md, modulos.md M07 y M11).
 *
 * `wa_forms`: el formulario publicado en Meta (WhatsApp Flows) por número oficial, tipo y origen: agendar (uno por
 * número), cotizar (uno por cotizador) y calificar (uno por juego de preguntas). `fingerprint` es la huella del JSON
 * publicado: si el cotizador o las preguntas cambian se publica uno nuevo y el anterior se da de baja en Meta.
 *
 * `chat_form_sends`: cada formulario que salió en un chat y en qué quedó. `data` (cifrado) guarda lo que se le mostró a
 * la persona (el servicio y los horarios); `result` solo IDs y el desenlace, nunca lo que respondió (eso queda en el
 * mensaje entrante, cifrado como todos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wa_forms', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('channel_account_id', 26);
            $table->string('kind', 12);                            // booking | quote | qualify
            $table->char('source_id', 26)->nullable();             // el cotizador o el juego de preguntas; null al agendar
            $table->char('fingerprint', 64);
            $table->string('meta_flow_id', 64)->nullable();
            $table->string('status', 12);                          // published | failed | retired
            $table->string('last_error', 500)->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'channel_account_id', 'kind', 'source_id'], 'wa_forms_lookup_idx');
        });

        Schema::create('chat_form_sends', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('contact_id', 26);
            $table->char('wa_form_id', 26);
            $table->string('kind', 12);
            $table->char('source_id', 26)->nullable();             // el servicio, el cotizador o el juego de preguntas
            $table->char('message_id', 26)->nullable();
            $table->text('data')->nullable();                      // cifrado: el servicio y los horarios que se mostraron
            $table->string('status', 12)->default('sent');         // sent | answered | failed
            $table->json('result')->nullable();                    // sin datos personales: {outcome, appointment?, quote?, lead?}
            $table->string('actor', 8)->default('team');           // team | ai
            $table->char('created_by', 26)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'conversation_id'], 'chat_form_sends_ws_conversation_idx');
            $table->index(['workspace_id', 'contact_id'], 'chat_form_sends_ws_contact_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_form_sends');
        Schema::dropIfExists('wa_forms');
    }
};
