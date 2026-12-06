<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.24.0 «Voz» (docs/diseno/voz.md §3.1): `ai_agent_settings.voice` guarda cómo usa la voz el agente (`VoiceRules`:
 * modo, voz, velocidad, «también por escrito» y el botón del chat de la web). Entra en el borrador que se publica.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('voice')->nullable()->after('review');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('voice');
        });
    }
};
