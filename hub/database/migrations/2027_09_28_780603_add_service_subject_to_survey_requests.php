<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La encuesta de un negocio de servicios (0.78.0): sale después de una cita cumplida o de ganar un lead, una por
 * encuesta y cita o lead, como ya era una por pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('survey_requests', function (Blueprint $table) {
            $table->char('appointment_id', 26)->nullable()->after('order_id');
            $table->char('lead_id', 26)->nullable()->after('appointment_id');
            $table->unique(['survey_id', 'appointment_id']);
            $table->unique(['survey_id', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::table('survey_requests', function (Blueprint $table) {
            $table->dropUnique(['survey_id', 'appointment_id']);
            $table->dropUnique(['survey_id', 'lead_id']);
            $table->dropColumn(['appointment_id', 'lead_id']);
        });
    }
};
