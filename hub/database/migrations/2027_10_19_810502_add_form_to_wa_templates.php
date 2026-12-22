<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Formularios de WhatsApp en una plantilla (0.81.0). `wa_templates.form` guarda qué formulario abre el botón (tipo, fuente y
 * qué pregunta es cada campo): Meta solo devuelve su `flow_id` al sincronizar. Un formulario que sale en una plantilla
 * puede no tener chat todavía: `chat_form_sends.conversation_id` admite null y la respuesta trae el suyo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_templates', function (Blueprint $table) {
            $table->json('form')->nullable()->after('components');
        });
        Schema::table('chat_form_sends', function (Blueprint $table) {
            $table->char('conversation_id', 26)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('chat_form_sends')->whereNull('conversation_id')->delete();
        Schema::table('chat_form_sends', function (Blueprint $table) {
            $table->char('conversation_id', 26)->nullable(false)->change();
        });
        Schema::table('wa_templates', function (Blueprint $table) {
            $table->dropColumn('form');
        });
    }
};
