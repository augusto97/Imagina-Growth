<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que pasa en la página de ayuda (0.91.0, docs/diseno/casos-pqr-ayuda.md §6), sumado por día y **sin nada de la persona**: ni quién fue ni desde
 * dónde. Lo escribe `HelpPage\Actions\RecordHelpFeedback`, con topes por día.
 *
 * - `kind`: `search` (buscó y no encontró), `yes` o `no` («¿Te sirvió?»).
 * - `ref`: la respuesta (`kns_…` o `profile:shipping`); vacío en una búsqueda.
 * - `query`: lo que buscaba, cifrado y ya sin correos ni teléfonos. `query_hash`: la huella de sus palabras, para sumar las iguales.
 * - `done_at`: el negocio ya la contestó o la quitó de la lista.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_feedback', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->date('day');
            $table->string('kind', 8);
            $table->string('ref', 40)->default('');
            $table->text('query')->nullable();
            $table->char('query_hash', 40)->default('');
            $table->unsignedInteger('times')->default(1);
            $table->timestamp('last_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->unique(['workspace_id', 'day', 'kind', 'ref', 'query_hash'], 'help_feedback_day');
            $table->index(['workspace_id', 'kind', 'query_hash'], 'help_feedback_query');
            $table->index(['day'], 'help_feedback_old');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_feedback');
    }
};
