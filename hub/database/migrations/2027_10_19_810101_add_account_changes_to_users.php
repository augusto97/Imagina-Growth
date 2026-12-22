<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Mi cuenta» y restablecer la verificación en dos pasos (0.81.0, modulos.md M01):
 * - `pending_email`, `pending_email_token` (sha256) y `pending_email_expires_at`: el correo nuevo que falta confirmar
 *   (`EmailChange`); mientras tanto sigue sirviendo el de siempre.
 * - `two_factor_reset_at`: la plataforma quitó su verificación en dos pasos y la app se la pide otra vez al entrar, con
 *   cualquier rol; vuelve a null al activarla (`TwoFactorRequirement`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('pending_email')->nullable();
            $table->char('pending_email_token', 64)->nullable();
            $table->timestamp('pending_email_expires_at')->nullable();
            $table->timestamp('two_factor_reset_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['pending_email', 'pending_email_token', 'pending_email_expires_at', 'two_factor_reset_at']);
        });
    }
};
