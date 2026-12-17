<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El token del webhook de entrada de un flujo, rotable (0.67.0, auditoría de seguridad C15). Antes era solo un HMAC de
 * `APP_KEY` con el ID del flujo y no había cómo cambiarlo si se filtraba. Con «Regenerar la URL» el flujo guarda aquí,
 * cifrado, un token aleatorio; mientras esté vacío sigue valiendo el derivado de antes (las URL ya pegadas no se rompen).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flows', function (Blueprint $table) {
            $table->text('inbound_secret')->nullable()->after('trigger');
        });
    }

    public function down(): void
    {
        Schema::table('flows', function (Blueprint $table) {
            $table->dropColumn('inbound_secret');
        });
    }
};
