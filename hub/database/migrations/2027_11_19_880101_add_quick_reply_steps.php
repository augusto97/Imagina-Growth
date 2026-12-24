<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respuestas rápidas con pasos (0.88.0, docs/diseno/equipo-en-orden.md §2.3): `quick_replies.steps`, lo que se hace con el chat después de
 * enviarla (etiquetas, a quién pasa, posponer, cerrar y la etapa del embudo), con la forma de `Support\QuickReplySteps`. Con pasos, el
 * texto puede ir vacío.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quick_replies', function (Blueprint $table) {
            $table->json('steps')->nullable()->after('location');
        });
    }

    public function down(): void
    {
        Schema::table('quick_replies', function (Blueprint $table) {
            $table->dropColumn('steps');
        });
    }
};
