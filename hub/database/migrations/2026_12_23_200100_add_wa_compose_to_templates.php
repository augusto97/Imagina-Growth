<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp en una sola pantalla (0.28.0, revisión M2): una plantilla de WhatsApp se escribe en el editor de
 * Plantillas (el texto con variables va en `body_text`, como el SMS) y desde ahí se envía a Meta. `wa_compose`
 * guarda lo demás que viaja a Meta: el pie y los botones ({footer, buttons: [{type, text, url?}]}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->json('wa_compose')->nullable()->after('variables');
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropColumn('wa_compose');
        });
    }
};
