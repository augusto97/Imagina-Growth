<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Límites de una campaña (0.78.0, modelo-de-datos.md §5): hasta cuándo puede salir («No enviar después de…») y a cuántas
 * personas por día («repartirla en varios días»). Vacíos = como antes. En los destinatarios, los intentos de preparar su
 * mensaje cuando algo inesperado falla. Columnas al final y con valor fijo: MariaDB no reescribe la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dateTime('send_until')->nullable();
            $table->unsignedInteger('daily_cap')->nullable();
        });
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->unsignedTinyInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn('attempts');
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['send_until', 'daily_cap']);
        });
    }
};
