<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.6.0 (inteligencia.md §6.7): el nombre con el que se presenta el agente y lo que costó cada respuesta
 * (tokens leídos de la caché y USD), para ver en «Probar el agente» y en la revisión cuánto gasta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->string('persona_name', 40)->nullable()->after('tone');
        });
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->unsignedInteger('tokens_cached')->default(0)->after('tokens_out');
            $table->decimal('cost_usd', 10, 6)->nullable()->after('tokens_cached');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_turns', function (Blueprint $table) {
            $table->dropColumn(['tokens_cached', 'cost_usd']);
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('persona_name');
        });
    }
};
