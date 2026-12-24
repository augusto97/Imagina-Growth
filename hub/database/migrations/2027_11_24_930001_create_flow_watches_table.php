<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Cuando algo no pasa» (0.93.0, modelo-de-datos.md §5): una fila por cada automatización prendida que empieza con una de esas esperas.
 * Con ella, la revisión de cada minuto solo mira los negocios que tienen alguna.
 *
 * - `moment`: qué es lo que no pasa (`chat_unanswered`).
 * - `signature`: la huella de la regla; si cambia lo que espera o cuánto, vuelve a contar desde ahí.
 * - `counts_from`: solo entra lo que cumple su tiempo después de esta hora; vacío, también lo que ya estaba así y la persona pidió incluir.
 * - `next_at`: cuándo toca volver a mirarla: cada minuto las de minutos y menos seguido las de días.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_watches', function (Blueprint $table) {
            $table->char('flow_id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('moment', 40);
            $table->char('signature', 40);
            $table->dateTime('counts_from')->nullable();
            $table->dateTime('next_at');
            $table->timestamps();
            $table->index(['next_at', 'workspace_id'], 'flow_watches_due');
            $table->index('workspace_id', 'flow_watches_workspace');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_watches');
    }
};
