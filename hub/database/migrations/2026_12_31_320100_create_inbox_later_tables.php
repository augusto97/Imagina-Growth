<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.32.0 «Recuérdame» y «Enviar más tarde» en el chat (revisión de módulos C7, modulos.md M11).
 *
 * - `inbox_reminders`: una persona del equipo pide volver a un chat a una hora (`remind_at`, UTC). A esa hora el chat
 *   sube en la bandeja y la persona recibe un aviso (`status`: pending → done, o cancelled; `cancel_reason`: `manual` o
 *   `replied` si el cliente escribió antes y `cancel_on_reply` lo pedía). La nota opcional va cifrada.
 * - `inbox_scheduled_messages`: un mensaje que sale solo a una hora (`send_at`, UTC) por `SendInboxMessage`. El
 *   contenido (texto, plantilla y sus variables o el archivo subido) va cifrado en `payload`. `status`: scheduled →
 *   sending (con `locked_until`, el alquiler del comando) → sent, failed o cancelled. La clave del despachador es
 *   `inbox:{conversación}:sched-{id}`: un reintento nunca manda dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_reminders', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('user_id', 26);
            $table->timestamp('remind_at');
            $table->boolean('cancel_on_reply')->default(false);
            $table->text('note')->nullable();               // cifrado
            $table->string('status', 12)->default('pending');
            $table->string('cancel_reason', 12)->nullable();
            $table->timestamp('fired_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'remind_at']);
            $table->index(['workspace_id', 'conversation_id', 'status'], 'inbox_reminders_ws_conv_status_idx');
        });

        Schema::create('inbox_scheduled_messages', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('user_id', 26);
            $table->timestamp('send_at');
            $table->string('type', 12);                     // text | media | template
            $table->text('payload');                        // cifrado
            $table->boolean('keep_ai')->default(false);
            $table->string('status', 12)->default('scheduled');
            $table->timestamp('locked_until')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->char('message_id', 26)->nullable();
            $table->string('reason', 64)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'send_at'], 'inbox_sched_status_send_at_idx');
            $table->index(['workspace_id', 'conversation_id', 'status'], 'inbox_sched_ws_conv_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_scheduled_messages');
        Schema::dropIfExists('inbox_reminders');
    }
};
