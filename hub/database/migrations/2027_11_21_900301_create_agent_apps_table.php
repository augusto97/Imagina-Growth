<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Otra app conectada con su enlace para que el agente use lo que sabe hacer (0.90.0, docs/diseno/conexiones-abiertas.md §4 y §9).
 *
 * `secrets` va cifrado entero: el enlace (que suele traer la clave adentro), la clave, y los permisos y datos de la entrada con cuenta. Lo
 * único que se ve de un enlace es `host`. `tools` es la lista de lo que sabe hacer, limpia y recortada; solo las que una persona prende tienen
 * fila en `ai_agent_actions` (`type = mcp`), que apunta aquí con `agent_app_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_apps', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 60);
            $table->string('service', 16)->default('other');       // zapier | make | n8n | notion | other
            $table->string('host', 191);                           // lo único del enlace que se muestra
            $table->string('auth', 8)->default('none');            // none | key | login
            $table->mediumText('secrets');                         // cifrado
            $table->string('protocol', 16)->nullable();            // cómo habla, para no preguntarlo en cada uso
            $table->json('tools')->nullable();
            $table->unsignedSmallInteger('tools_count')->default(0);
            $table->boolean('tools_complete')->default(true);      // false: tiene más de las que se leen
            $table->string('status', 8)->default('on');            // on | login (hay que volver a entrar) | down (no contesta)
            $table->string('problem', 16)->nullable();             // AppError::REASONS
            $table->timestamp('problem_at')->nullable();
            $table->unsignedSmallInteger('failures')->default(0);  // revisiones seguidas que fallaron
            $table->timestamp('expires_at')->nullable();           // cuándo vence el permiso de la entrada con cuenta
            $table->timestamp('checked_at')->nullable();           // última vez que se leyó su lista
            $table->timestamp('next_check_at')->nullable();
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status'], 'agent_apps_ws_status');
            $table->index('next_check_at', 'agent_apps_next_check');
        });
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->char('agent_app_id', 26)->nullable()->after('type');   // de qué app es la herramienta (type = mcp)
            $table->index(['workspace_id', 'agent_app_id'], 'ai_agent_actions_ws_app');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->dropIndex('ai_agent_actions_ws_app');
            $table->dropColumn('agent_app_id');
        });
        Schema::dropIfExists('agent_apps');
    }
};
