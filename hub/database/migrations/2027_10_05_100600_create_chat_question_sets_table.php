<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las preguntas que el equipo arma para «Pedir datos» en un chat (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.4 y
 * §10). `questions`: `[{id, text, type, options, optional, field}]`; `shortcut` es el atajo después de `/`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chat_question_sets', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 80);
            $table->string('shortcut', 32);
            $table->string('intro', 300)->nullable();
            $table->string('outro', 300)->nullable();
            $table->json('questions');
            $table->boolean('active')->default(true);
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'shortcut'], 'chat_question_sets_shortcut');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_question_sets');
    }
};
