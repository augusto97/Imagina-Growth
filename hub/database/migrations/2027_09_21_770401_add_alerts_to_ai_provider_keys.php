<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El problema de la clave de IA de un negocio que ya se avisó (0.77.0, modelo-de-datos.md §5): `código|modelo` y cuándo.
 * Vacío = sin aviso pendiente; se avisa una vez por problema y otra al resolverse (`AiKeyStatus`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_provider_keys', function (Blueprint $table) {
            $table->string('alert_state', 191)->nullable();
            $table->timestamp('alert_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_keys', function (Blueprint $table) {
            $table->dropColumn(['alert_state', 'alert_sent_at']);
        });
    }
};
