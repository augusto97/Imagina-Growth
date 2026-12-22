<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cambiar una plantilla de WhatsApp aprobada sin parar los envíos (0.78.0): el cambio va a Meta como otra plantilla, que
 * espera aquí con sus variables; cuando Meta la aprueba, toma el lugar de la enlazada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->char('wa_next_template_id', 26)->nullable()->after('wa_template_id')->index();
            $table->json('wa_next_variables')->nullable()->after('variables');
        });
    }

    public function down(): void
    {
        Schema::table('templates', function (Blueprint $table) {
            $table->dropIndex(['wa_next_template_id']);
            $table->dropColumn(['wa_next_template_id', 'wa_next_variables']);
        });
    }
};
