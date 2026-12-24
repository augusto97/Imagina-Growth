<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.87.0 (docs/diseno/agente-pregunta-equipo.md §8): otro asistente conectado en Meta contesta un número de WhatsApp o uno de
 * sus chats. En el chat, la última vez que se supo que lo tiene; en el número, desde cuándo pasa y qué se vio (`OtherAssistant`):
 * un JSON pequeño, sin datos de personas, como `restriction`. Vacíos en todo lo que ya existe: nada cambia hasta que Meta lo diga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->timestamp('other_assistant_at')->nullable()->after('blocked_scope'));
        Schema::table('channel_accounts', fn (Blueprint $table) => $table->json('other_assistant')->nullable()->after('restriction'));
    }

    public function down(): void
    {
        Schema::table('conversations', fn (Blueprint $table) => $table->dropColumn('other_assistant_at'));
        Schema::table('channel_accounts', fn (Blueprint $table) => $table->dropColumn('other_assistant'));
    }
};
