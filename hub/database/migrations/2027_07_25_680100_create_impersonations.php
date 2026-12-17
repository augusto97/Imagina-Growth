<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Entrar como esta persona» (0.68.0, modulos.md M22): quien administra la plataforma usa la cuenta de una persona de
 * un cliente para ver lo mismo que ella. Cada entrada es una fila de `impersonations` (motivo, inicio, última actividad
 * y cómo terminó) y lo que se haga adentro queda en `audit_logs` con `user_id` = la persona y `impersonator_id` = quien
 * entró (`App\Domain\Platform\Support\Impersonations`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impersonations', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('impersonator_id', 26);
            $table->char('user_id', 26);
            $table->string('reason', 255);
            $table->timestamp('started_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('ended_at')->nullable();
            // left (Volver a mi cuenta), logout, expired, replaced o invalid
            $table->string('end_reason', 16)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->index(['user_id', 'started_at']);
            $table->index(['impersonator_id', 'started_at']);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->char('impersonator_id', 26)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn('impersonator_id');
        });
        Schema::dropIfExists('impersonations');
    }
};
