<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.24.0 «El agente ordena el chat» (inteligencia.md §6.19, modulos.md M03 y M11).
 *
 * - `custom_attribute_defs.ai_fill` y `ai_hint`: los campos propios del contacto que el agente con IA puede llenar y qué
 *   guardar en cada uno (lo lee en la descripción de su herramienta).
 * - `contacts.ai_attributes`: lo que guardó el agente en cada campo propio ({clave: {v, at, c}}): así sabe si el valor
 *   que hay es suyo (lo puede cambiar) o de una persona, una importación o un flujo (no lo toca), y el perfil lo marca.
 * - `ai_agent_settings.organize`: qué ordena el agente en el chat (etiquetas de una lista, campos, notas y cerrar),
 *   en el borrador que se publica.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_attribute_defs', function (Blueprint $table) {
            $table->boolean('ai_fill')->default(false)->after('is_sensitive');
            $table->string('ai_hint', 200)->nullable()->after('ai_fill');
            $table->unsignedSmallInteger('position')->default(0)->after('ai_hint');
            $table->char('created_by', 26)->nullable()->after('position');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->json('ai_attributes')->nullable()->after('custom_attributes');
        });
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('organize')->nullable()->after('routing');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn('organize');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('ai_attributes');
        });
        Schema::table('custom_attribute_defs', function (Blueprint $table) {
            $table->dropColumn(['ai_fill', 'ai_hint', 'position', 'created_by']);
        });
    }
};
