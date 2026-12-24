<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Archivos que manda el agente (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): un PDF o una foto de la biblioteca que el
 * negocio marcó para que le llegue a sus clientes.
 *
 * - `sendable`: apagado de fábrica. Lo que ya está en la biblioteca sigue siendo solo del negocio.
 * - `send_when`: cuándo mandarlo, en palabras del negocio («cuando pidan la lista de precios»).
 * - `send_name`: con qué nombre le llega al cliente; vacío, con el título.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_sources', function (Blueprint $table) {
            $table->boolean('sendable')->default(false)->after('body');
            $table->string('send_when', 200)->nullable()->after('sendable');
            $table->string('send_name', 80)->nullable()->after('send_when');
            $table->index(['workspace_id', 'sendable'], 'knowledge_sources_ws_sendable');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_sources', function (Blueprint $table) {
            $table->dropIndex('knowledge_sources_ws_sendable');
            $table->dropColumn(['sendable', 'send_when', 'send_name']);
        });
    }
};
