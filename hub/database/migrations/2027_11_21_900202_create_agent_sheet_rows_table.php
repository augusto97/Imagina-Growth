<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que el agente anotó en una hoja del negocio (0.90.0, docs/diseno/conexiones-abiertas.md §2.4). Una fila por anotación, sin lo que
 * dice: eso está en la hoja y, 180 días, en `ai_agent_action_runs`. Sirve para dos cosas:
 *
 * - **Una sola vez.** `digest` es la huella de quién lo pidió y con qué datos: lo mismo en 24 horas no se anota otra vez. Si Google no
 *   contestó al escribir (`unknown`), por `code` se busca en la hoja si quedó.
 * - **Borrar a una persona.** Por `code` se encuentran sus filas y se vacían.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_agent_sheet_rows', function (Blueprint $table) {
            $table->char('id', 26)->primary();                     // la de su ejecución (`ai_agent_action_runs`)
            $table->char('workspace_id', 26);
            $table->char('action_id', 26);
            $table->char('sheet_link_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->char('conversation_id', 26)->nullable();
            $table->string('code', 16);
            $table->char('digest', 64);
            $table->string('status', 8);                           // writing | written | unknown
            $table->timestamps();
            $table->index(['workspace_id', 'action_id', 'digest', 'created_at'], 'agent_sheet_rows_once');
            $table->index(['workspace_id', 'contact_id'], 'agent_sheet_rows_contact');
            $table->index(['workspace_id', 'conversation_id'], 'agent_sheet_rows_chat');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_agent_sheet_rows');
    }
};
