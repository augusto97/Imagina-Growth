<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Atención medible (0.47.0, modulos.md M11).
 *
 * `inbox_presence_sessions`: las horas conectadas de cada persona en la bandeja. Una fila por tramo «Disponible»: empieza
 * con el primer latido, `last_seen_at` sube con cada latido (una escritura por minuto) y `ended_at` se llena cuando la
 * persona se pone no disponible o el tramo se corta (más de `InboxPresence::GAP_SECONDS` sin latido). Solo IDs de
 * personas del equipo: nada de contactos.
 *
 * `conversations.response_late_at`: cuándo el chat pasó el tiempo máximo de respuesta (`ServiceLevel`) en la espera en
 * curso; la lista lo marca mientras `awaiting_since` sea anterior.
 *
 * `conversations.idle_reminded_at`: cuándo salió (o se intentó) el recordatorio «¿Sigues ahí?» del cierre por
 * inactividad en el tramo de silencio en curso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_presence_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->timestamp('started_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('ended_at')->nullable();
            $table->index(['workspace_id', 'user_id', 'ended_at'], 'presence_sessions_open');
            $table->index(['workspace_id', 'started_at'], 'presence_sessions_period');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('response_late_at')->nullable()->after('awaiting_since');
            $table->timestamp('idle_reminded_at')->nullable()->after('response_late_at');
            $table->index(['workspace_id', 'status', 'awaiting_since', 'last_outbound_at'], 'conversations_idle_scan');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_idle_scan');
            $table->dropColumn(['response_late_at', 'idle_reminded_at']);
        });
        Schema::dropIfExists('inbox_presence_sessions');
    }
};
