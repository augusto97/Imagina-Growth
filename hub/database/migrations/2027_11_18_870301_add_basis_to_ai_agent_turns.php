<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * «En qué se basó» (0.87.0, inteligencia.md §6.25): lo que usó la IA para escribir cada respuesta (las fuentes que leyó, lo que buscó
 * en la tienda, el procedimiento, lo que le pidió el equipo), solo con nombres y cantidades. Va cifrado (`App\...\ReplyBasis`). Los
 * turnos de antes quedan sin él: se arma con lo que ya guardaban.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->text('basis')->nullable()->after('validation');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->dropColumn('basis');
        });
    }
};
