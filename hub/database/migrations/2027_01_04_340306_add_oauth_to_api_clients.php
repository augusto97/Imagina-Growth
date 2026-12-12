<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Conectar el MCP con OAuth (0.34.0, A14): una conexión de OAuth es un `api_clients` de tipo `mcp` atado a la persona
 * que aprobó (`user_id`) y al cliente de OAuth (`oauth_client_id`, el de `oauth_clients`). Así cada token de OAuth
 * queda en un solo espacio de trabajo, con los permisos de esa persona, y se ve y se revoca en API e integraciones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('api_clients', function (Blueprint $table) {
            $table->char('user_id', 26)->nullable()->after('created_by');
            $table->uuid('oauth_client_id')->nullable()->after('user_id');
            $table->index(['oauth_client_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('api_clients', function (Blueprint $table) {
            $table->dropIndex(['oauth_client_id', 'user_id']);
            $table->dropColumn(['user_id', 'oauth_client_id']);
        });
    }
};
