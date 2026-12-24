<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo responde la IA en los comentarios de las redes (0.86.0, docs/diseno/comentarios-ia.md §4): una fila por negocio con la
 * voz, qué contesta en público según el comentario, lo que evita y los ejemplos (`CommentStyle`). Sin fila, los de fábrica.
 * Qué hace en cada cuenta sigue en `channel_accounts.config.comment_ai`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('comment_ai_styles', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26)->unique();     // una por espacio de trabajo
            $table->longText('settings');                   // cifrado: los ejemplos los escribe la gente
            $table->char('updated_by', 26)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('comment_ai_styles');
    }
};
