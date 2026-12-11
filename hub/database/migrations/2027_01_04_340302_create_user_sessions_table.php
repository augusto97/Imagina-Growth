<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sesiones activas de cada persona (0.34.0, revisión de módulos A14, modulos.md M01). Las sesiones del panel viven en
 * Redis y no se pueden listar por persona: esta tabla lleva una fila por inicio de sesión (el ID va dentro de la
 * sesión) con el navegador, el sistema, el tipo de equipo, una pista de la IP (los dos primeros bloques, nunca la IP
 * completa) y su huella HMAC. Cerrar una sesión deja `revoked_at` y la petición siguiente de ese navegador sale.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_sessions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('user_id', 26);
            $table->string('device_type', 16)->default('');
            $table->string('os', 40)->default('');
            $table->string('browser', 40)->default('');
            $table->string('ip_hint', 40)->nullable();
            $table->char('ip_hash', 64)->nullable();
            $table->timestamp('created_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('revoked_at')->nullable();
            $table->index(['user_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_sessions');
    }
};
