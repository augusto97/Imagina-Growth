<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lote 0.10.0 (inteligencia.md §6.7, modulos.md M11): el estudio del agente con IA.
 *
 * - `personality`: cómo habla (style, address tú/usted, emojis, length, greeting) y su avatar (`avatar`, un emoji).
 * - `instructions`: las instrucciones propias del negocio (texto, hasta 2.000 caracteres).
 * - `skills`: qué puede hacer (products, cart, orders, loyalty, booking, qualification, knowledge); null: todo lo que el
 *   negocio tiene conectado.
 * - `follow_up`: el seguimiento automático cuando el cliente deja de responder (enabled, after_hours, max).
 *
 * Todo nullable: sin valores, el agente sigue como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->json('personality')->nullable()->after('persona_name');
            $table->string('avatar', 16)->nullable()->after('personality');
            $table->text('instructions')->nullable()->after('avatar');
            $table->json('skills')->nullable()->after('instructions');
            $table->json('follow_up')->nullable()->after('attention');
        });
    }

    public function down(): void
    {
        Schema::table('ai_agent_settings', function (Blueprint $table) {
            $table->dropColumn(['personality', 'avatar', 'instructions', 'skills', 'follow_up']);
        });
    }
};
