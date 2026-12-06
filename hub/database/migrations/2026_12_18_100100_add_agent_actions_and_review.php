<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.22.0 «Acciones propias y revisor» (docs/diseno/acciones-revisor.md, inteligencia.md §6.17, modulos.md M11).
 *
 * - `ai_agent_actions` (`aga_`): las acciones que el negocio conecta a sus propios sistemas (consultar o cambiar algo por
 *   HTTP). El secreto va cifrado y nunca sale por la API; borrar es suave para conservar el historial.
 * - `ai_agent_action_runs` (`aar_`): cada ejecución (o espera de confirmación) con la entrada y la salida cifradas;
 *   `confirmation_message_id` es el mensaje del cliente que confirmó o rechazó (así el agente no le responde encima).
 * - `ai_agent_settings.review`: el revisor en temas delicados (entra en el borrador que se publica).
 * - `ai_agent_turns.approval_*`: la respuesta que espera la aprobación de una persona; `status` crece a 20 caracteres
 *   para `awaiting_approval`.
 * - `conversations.ai_review_turn_id`: el turno que espera revisión en ese chat (la IA no responde hasta resolverlo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_agent_actions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('key', 32);                        // la herramienta es action_<key>; única entre las no borradas
            $table->string('name', 60);
            $table->string('kind', 8);                        // read | write
            $table->text('when');                             // cuándo usarla (lo lee el modelo)
            $table->json('fields');                           // [{key, label, type, required, description, options, from_customer}]
            $table->json('request');                          // {method, url, headers, body, test_url}
            $table->string('auth_type', 8)->default('none');  // none | bearer | header | basic
            $table->string('auth_header', 64)->nullable();
            $table->text('auth_secret')->nullable();          // cifrado; nunca en la API
            $table->json('response_fields')->nullable();      // [{path, label}]
            $table->text('confirm_template')->nullable();     // obligatorio en write
            $table->text('done_template')->nullable();
            $table->string('status', 8)->default('draft');    // draft | active | paused
            $table->char('version_hash', 40);                 // sha1 de lo que cambia la llamada
            $table->char('tested_hash', 40)->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->json('test_result')->nullable();          // {ok, http_status, ms, error, preview} sin datos del cliente
            $table->unsignedInteger('uses_count')->default(0);
            $table->timestamp('last_used_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->char('updated_by', 26)->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['workspace_id', 'key']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('ai_agent_action_runs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('action_id', 26);
            $table->string('action_key', 32);
            $table->string('action_name', 60);                // se conserva aunque se borre la acción
            $table->string('kind', 8);                        // read | write
            $table->char('conversation_id', 26)->nullable();
            $table->char('contact_id', 26)->nullable();
            $table->char('turn_id', 26)->nullable();
            $table->string('status', 24);                     // succeeded | failed | awaiting_confirmation | confirmed | declined | expired | simulated | rejected
            $table->text('input')->nullable();                // cifrado
            $table->text('output')->nullable();               // cifrado, recortado a 4 KB
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('ms')->nullable();
            $table->string('error', 32)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->char('confirmation_message_id', 26)->nullable(); // el mensaje del cliente que confirmó o rechazó
            $table->boolean('is_test')->default(false);
            $table->timestamps();
            $table->index(['workspace_id', 'action_id', 'created_at']);
            $table->index(['conversation_id', 'status']);
            $table->index(['status', 'expires_at']);
            $table->index('contact_id');
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('review')->nullable()->after('quality');
        });

        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->string('status', 20)->change();                                     // + awaiting_approval
            $table->string('approval_status', 10)->nullable()->after('review_status');  // pending | approved | edited | discarded | expired | replaced
            $table->string('approval_topic', 40)->nullable()->after('approval_status');
            $table->timestamp('approval_due_at')->nullable()->after('approval_topic');
            $table->char('approved_by', 26)->nullable()->after('approval_due_at');
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->index(['approval_status', 'approval_due_at']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->char('ai_review_turn_id', 26)->nullable()->after('ai_resume_at');
            $table->index(['workspace_id', 'ai_review_turn_id']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'ai_review_turn_id']);
            $table->dropColumn('ai_review_turn_id');
        });
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->dropIndex(['approval_status', 'approval_due_at']);
            $table->dropColumn(['approval_status', 'approval_topic', 'approval_due_at', 'approved_by', 'approved_at']);
            $table->string('status', 16)->change();
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('review');
        });
        Schema::dropIfExists('ai_agent_action_runs');
        Schema::dropIfExists('ai_agent_actions');
    }
};
