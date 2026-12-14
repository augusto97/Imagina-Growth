<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Cuenta para el revisor (0.44.1, modulos.md M22, docs/guia-apps-oauth.md §1.6): quien revisa la app en Meta o Google
 * entra con un usuario y una contraseña y no puede recibir el código de la verificación en dos pasos. Desde Plataforma
 * → Clientes se le quita esa exigencia a una persona hasta una fecha (`two_factor_exempt_until`, como mucho
 * `TwoFactorRequirement::REVIEW_MAX_DAYS` días); vencida, se le vuelve a pedir. Nunca vale para quien administra la
 * plataforma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('two_factor_exempt_until')->nullable()->after('two_factor_confirmed_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_factor_exempt_until');
        });
    }
};
