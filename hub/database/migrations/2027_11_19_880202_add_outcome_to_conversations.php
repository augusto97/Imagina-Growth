<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo terminó el chat (0.88.0, docs/diseno/equipo-en-orden.md §4): el resultado de su **último** cierre. Quedan mientras el chat sigue
 * abierto otra vez, hasta que se vuelve a cerrar. Los chats cerrados antes no tienen fecha (`outcome_at`) y no salen en «Cómo terminaron
 * los chats»: nadie dijo cómo terminaron.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->string('outcome', 24)->nullable();      // la clave de `Outcomes\CloseOutcomes`; null con fecha = se cerró sin decirlo
            $table->timestamp('outcome_at')->nullable();    // cuándo se cerró
            $table->string('outcome_by', 32)->nullable();   // quién lo cerró: una persona, `ai` o `system` (la inactividad)
            // Las cifras por periodo y, en los grupos, quiénes terminaron en algo.
            $table->index(['workspace_id', 'outcome_at'], 'conversations_closed');
            $table->index(['workspace_id', 'outcome', 'outcome_at'], 'conversations_outcome');
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropIndex('conversations_outcome');
            $table->dropIndex('conversations_closed');
            $table->dropColumn(['outcome', 'outcome_at', 'outcome_by']);
        });
    }
};
