<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agenda rediseñada (0.59.0, modulos.md M18): lo que faltaba para configurarla como Cal.com o Calendly.
 *
 * - Servicio: color, detalle del lugar (dirección, enlace de la videollamada o número), tiempo libre antes de la cita
 *   (`buffer_min` sigue siendo el de después), intervalo propio de los horarios, tope de citas por día y preguntas
 *   propias al reservar (`questions`: `[{id, label, type: text|textarea|select, required, options}]`).
 * - Persona: color en el calendario.
 * - Cita: las respuestas a esas preguntas (`answers`, cifradas: `[{id, label, value}]`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('booking_services', function (Blueprint $table) {
            $table->string('color', 7)->nullable()->after('location');
            $table->string('location_detail', 500)->nullable()->after('color');
            $table->unsignedSmallInteger('buffer_before_min')->default(0)->after('buffer_min');
            $table->unsignedSmallInteger('slot_interval_min')->nullable()->after('max_days_ahead');
            $table->unsignedSmallInteger('max_per_day')->nullable()->after('slot_interval_min');
            $table->json('questions')->nullable()->after('max_per_day');
        });
        Schema::table('booking_staff', function (Blueprint $table) {
            $table->string('color', 7)->nullable()->after('timezone');
        });
        Schema::table('appointments', function (Blueprint $table) {
            $table->text('answers')->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropColumn('answers');
        });
        Schema::table('booking_staff', function (Blueprint $table) {
            $table->dropColumn('color');
        });
        Schema::table('booking_services', function (Blueprint $table) {
            $table->dropColumn(['color', 'location_detail', 'buffer_before_min', 'slot_interval_min', 'max_per_day', 'questions']);
        });
    }
};
