<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo atiende la IA los correos (0.96.0, docs/diseno/correo-que-entra.md §4.3, `AgentMail`): si contesta, deja el borrador o no hace nada, para todas
 * las direcciones o para una, y cómo escribe. Vacío: no contesta. Entra en el borrador del agente y en sus versiones, como lo demás.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', fn (Blueprint $t) => $t->json('mail')->nullable()->after('charges'));
    }

    public function down(): void
    {
        Schema::table('ai_agent_settings', fn (Blueprint $t) => $t->dropColumn('mail'));
    }
};
