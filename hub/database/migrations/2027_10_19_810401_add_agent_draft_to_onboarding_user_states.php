<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * El borrador de «Tu agente aprende» (0.81.0): lo que cada persona escribió del negocio en el asistente y todavía no
 * guardó, para encontrarlo al volver. Va por persona: el borrador de una no toca lo que ya guardó otra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->json('agent_draft')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('onboarding_user_states', function (Blueprint $table) {
            $table->dropColumn('agent_draft');
        });
    }
};
