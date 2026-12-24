<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las acciones listas para elegir (0.90.0, docs/diseno/conexiones-abiertas.md §3):
 *
 * - `template`: de cuál salió (`resources/actions/<clave>.json`), para volver a mostrar sus pasos y decir qué revisar según lo que contesta
 *   esa app. Vacía, es de «Tu propio sistema».
 * - `template_setup`: lo que se eligió para armarla (la tabla, las columnas, los textos), sin claves, para volver a mostrarlo. Vacía si después la
 *   cambiaron toda.
 * - `hidden_url`: la dirección cuando ella misma es la clave (Slack, Zapier): quien la tenga puede escribir ahí. Va cifrada y no se vuelve a
 *   mostrar; en `request.url` queda solo de qué app es.
 * - `fail_hint`: por qué falló, dicho por quien la hace (la columna que ya no está, el canal que archivaron). La escribe `ActionHealth`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->string('template', 40)->nullable()->after('type');
            $table->json('template_setup')->nullable()->after('template');
            $table->text('hidden_url')->nullable()->after('request');
            $table->string('fail_hint', 40)->nullable()->after('fail_status');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_actions', function (Blueprint $table) {
            $table->dropColumn(['template', 'template_setup', 'hidden_url', 'fail_hint']);
        });
    }
};
