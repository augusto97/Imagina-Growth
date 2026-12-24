<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las acciones del agente dejan de ser solo una llamada (0.90.0, docs/diseno/conexiones-abiertas.md §5 y §9):
 *
 * - `type`: quién la hace (`ActionRunner`): `http` (la de siempre), `sheet_lookup`, `sheet_append` o `mcp`.
 * - `permission`: qué hace falta para hacerla: `alone` (la usa sola), `customer` (el cliente confirma) o `team` (la autoriza el
 *   equipo). Apagada no es un permiso: es `status = paused`, y al volver a encenderla recuerda el que tenía.
 *
 * Las que ya existen siguen haciendo lo mismo: las que consultan, solas; las que cambian algo, con la confirmación del cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->string('type', 16)->default('http')->after('key');
            $table->string('permission', 10)->default('customer')->after('kind');   // sin decir nada, pregunta antes
        });
        DB::table('ai_agent_actions')->where('kind', 'read')->update(['permission' => 'alone']);
    }

    public function down(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->dropColumn(['type', 'permission']);
        });
    }
};
