<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices de «Del anuncio a la persona que llegó» (0.94.0): un año de citas de un negocio grande tiene que responder en menos de 1,5 s.
 *
 * - `appointments (workspace_id, created_at)`: las que se agendaron en el periodo. `(workspace_id, updated_at)`: la versión de la caché, que
 *   cambia al marcar una.
 * - `audit_logs (workspace_id, action, subject_id)`: cuáles no asistidas dijo una persona y cuáles marcó la app sola.
 * - `leads (workspace_id, created_at)`: los que nacieron del enlace de un anuncio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->index(['workspace_id', 'created_at'], 'appointments_booked');
            $table->index(['workspace_id', 'updated_at'], 'appointments_touched');
        });
        Schema::table('audit_logs', fn (Blueprint $table) => $table->index(['workspace_id', 'action', 'subject_id'], 'audit_logs_action_subject'));
        Schema::table('leads', fn (Blueprint $table) => $table->index(['workspace_id', 'created_at'], 'leads_ws_created'));
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropIndex('leads_ws_created'));
        Schema::table('audit_logs', fn (Blueprint $table) => $table->dropIndex('audit_logs_action_subject'));
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_touched');
            $table->dropIndex('appointments_booked');
        });
    }
};
