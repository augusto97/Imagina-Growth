<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El programa de puntos visible en la tienda (0.30.0, revisión de módulos W6, modulos.md M13): cómo se muestra en la web
 * (`{launcher: bool, position: left|right}`, el botón flotante de recompensas). Lo lee `Loyalty\Support\Storefront`;
 * null = los valores de fábrica (botón apagado, a la izquierda para no chocar con el chat ni WhatsApp).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            $table->json('storefront')->nullable()->after('wallet_rules');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_programs', function (Blueprint $table) {
            $table->dropColumn('storefront');
        });
    }
};
