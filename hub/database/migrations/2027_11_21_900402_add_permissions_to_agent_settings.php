<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Un permiso para lo que el agente ya sabía hacer (0.90.0, docs/diseno/conexiones-abiertas.md §5, `Support\OwnThings`).
 *
 * - `ai_agent_settings.permissions`: qué hace falta para dar un cupón, mandar un cobro, cancelar una cita o moverla. Vacío: como
 *   siempre. Se cambia al instante, fuera del borrador y de las versiones, igual que encender o apagar el agente.
 * - `onboarding_user_states.alone_understood_at`: cuándo leyó esa persona qué significa «La usa sola» en algo que cambia algo. Se
 *   explica la primera vez y nunca más.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('permissions')->nullable()->after('charges');
        });
        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->timestamp('alone_understood_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_user_states', fn (Blueprint $table) => $table->dropColumn('alone_understood_at'));
        Schema::table('ai_agent_settings', fn (Blueprint $table) => $table->dropColumn('permissions'));
    }
};
