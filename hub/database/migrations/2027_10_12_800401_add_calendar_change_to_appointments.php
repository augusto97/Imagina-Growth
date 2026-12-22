<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La agenda se entera si la persona movió o borró una cita en su Google Calendar u Outlook (0.80.0, modulos.md M18):
 * - `calendar_start_at`: la hora que Growth escribió por última vez en ese calendario. Con ella se sabe quién cambió la
 *   cita: si el evento ya no está ahí, fue la persona; si la que cambió es la cita, falta copiarla.
 * - `calendar_change`: la pregunta que espera respuesta, `{kind: moved|deleted, start, end, at}`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->timestamp('calendar_start_at')->nullable();
            $table->json('calendar_change')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['calendar_start_at', 'calendar_change']);
        });
    }
};
