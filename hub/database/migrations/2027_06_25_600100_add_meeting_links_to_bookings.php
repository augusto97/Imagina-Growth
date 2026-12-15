<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Google Meet y Microsoft Teams en la agenda (0.60.0, modulos.md M18).
 *
 * - Servicio: `meeting_provider` (`google_meet` o `teams`; null = el enlace fijo de `location_detail` o ninguno). Solo
 *   cuenta en los servicios en línea.
 * - Cita: `meeting_url` (el enlace de la reunión de esa cita, cifrado: deja entrar a la reunión) y `meeting_provider`
 *   (quién la creó). Se crean en el calendario de la persona que atiende, con el evento de la cita.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_services', function (Blueprint $table) {
            $table->string('meeting_provider', 20)->nullable()->after('location_detail');
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->text('meeting_url')->nullable()->after('external_calendar_event_id');
            $table->string('meeting_provider', 20)->nullable()->after('meeting_url');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn(['meeting_url', 'meeting_provider']);
        });
        Schema::table('booking_services', function (Blueprint $table) {
            $table->dropColumn('meeting_provider');
        });
    }
};
