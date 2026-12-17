<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Correos verificados (0.67.0, auditoría de seguridad A1): desde esta versión, una cuenta creada sin abrir el correo de la
 * invitación queda sin verificar, y restablecer su contraseña con el enlace del correo le quita la verificación en dos
 * pasos que haya puesto quien la creó. Las cuentas que ya existen se dan por verificadas (llevan tiempo usándose y se
 * crearon con las reglas de antes), para que ese cambio no les quite la 2FA.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNull('email_verified_at')->update(['email_verified_at' => DB::raw('COALESCE(created_at, CURRENT_TIMESTAMP)')]);
    }

    public function down(): void
    {
        // Sin vuelta atrás: no se sabe cuáles estaban sin verificar.
    }
};
