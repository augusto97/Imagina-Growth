<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.15.0 «Enfoque» (docs/diseno/enfoque-v3.md §4), por persona y espacio de trabajo:
 *
 * - `home_dismissals`: lo que la persona descartó de «Para hoy» con su motivo (`done` ya lo hice, `not_relevant` no
 *   aplica, `later` ahora no). No vuelve a salir hasta `until` (30 días). Deshacer borra la fila.
 * - `onboarding_user_states.home_seen_at` y `away_from`: cuándo abrió el Inicio por última vez y desde cuándo cuenta
 *   «Mientras no estabas» (la visita anterior, si pasaron más de 30 minutos; recargar no lo reinicia).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_dismissals', function (Blueprint $table) {
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->string('item_key', 120);                    // la `key` de la entrada de «Para hoy»
            $table->string('reason', 16);                       // done | not_relevant | later
            $table->timestamp('until');
            $table->timestamp('created_at')->nullable();
            $table->primary(['workspace_id', 'user_id', 'item_key']);
        });

        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->timestamp('home_seen_at')->nullable()->after('nav_pins');
            $table->timestamp('away_from')->nullable()->after('home_seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->dropColumn(['home_seen_at', 'away_from']);
        });
        Schema::dropIfExists('home_dismissals');
    }
};
