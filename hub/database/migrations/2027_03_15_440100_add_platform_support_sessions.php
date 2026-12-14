<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Soporte de la plataforma (0.44.0, modulos.md M22): quien administra la plataforma entra a un negocio de un cliente
 * desde Plataforma → Clientes, con un motivo, como hace la agencia con los suyos.
 *
 * `support_sessions.kind`: `agency` (las de siempre, por ser de la agencia dueña) o `platform` (por el administrador
 * de la plataforma, que no es de esa cuenta: la sesión abierta es lo único que le da acceso).
 * `closed_at`: cuándo salió con «Salir del soporte»; una sesión de la plataforma sin cerrar vale mientras tenga actividad
 * reciente (`ended_at`, la última actividad) y no pase el tope de horas desde `started_at` (`PlatformSupport`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_sessions', function (Blueprint $table) {
            $table->string('kind', 16)->default('agency')->after('user_id');
            $table->timestamp('closed_at')->nullable()->after('ended_at');
            $table->index(['user_id', 'kind', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::table('support_sessions', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'kind', 'ended_at']);
            $table->dropColumn(['kind', 'closed_at']);
        });
    }
};
