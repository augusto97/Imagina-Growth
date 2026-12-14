<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * La ventana gratis de los anuncios de clic a WhatsApp (0.45.0, modulos.md M07 y M11): quien escribe desde un anuncio
 * abre una ventana en la que Meta no cobra los mensajes si el negocio responde dentro de las primeras 24 horas
 * (`Messaging\Support\AdFreeWindow`). `ad_entry_at` es cuándo llegó del anuncio y `ad_free_until` hasta cuándo es
 * gratis desde la primera respuesta (null mientras nadie responde). Sin datos personales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->timestamp('ad_entry_at')->nullable()->after('window_expires_at');
            $table->timestamp('ad_free_until')->nullable()->after('ad_entry_at');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['ad_entry_at', 'ad_free_until']);
        });
    }
};
