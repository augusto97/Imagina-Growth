<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campañas al ritmo del equipo (0.93.0, docs/diseno/reglas-y-ritmo.md §5, modelo-de-datos.md §5).
 *
 * - `pace`: el ritmo que eligió la persona ({size, every, hours, pause_at, resume_at}); null = sale de una vez, como siempre.
 * - `pace_state`: en qué va (la tanda abierta, si espera por los chats, si alguien dijo «Seguir ya», la prueba de la primera tanda y los
 *   avisos que ya se dieron). Va aparte de `stats`, que varios procesos escriben entera.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->json('pace')->nullable()->after('daily_cap');
            $table->json('pace_state')->nullable()->after('pace');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropColumn(['pace', 'pace_state']);
        });
    }
};
