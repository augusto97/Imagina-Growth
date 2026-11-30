<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Búsqueda por significado en la biblioteca del agente (0.7.0, inteligencia.md §6.8): el vector de cada trozo
 * (float32 empaquetado, 384 números = 1.536 bytes con el modelo de fábrica) y el modelo con que se calculó, para
 * saber cuáles recalcular si el modelo cambia. Va en un BLOB y no en VECTOR: funciona igual en MariaDB 11.4 y 11.8, y
 * con el tope de la biblioteca por espacio de trabajo el recorrido en PHP es de milisegundos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('knowledge_chunks', function (Blueprint $table) {
            $table->binary('embedding')->nullable()->after('tokens');
            $table->string('embedding_model', 120)->nullable()->after('embedding');
            $table->index(['workspace_id', 'embedding_model'], 'knowledge_chunks_ws_embedding_model');
        });
    }

    public function down(): void
    {
        Schema::table('knowledge_chunks', function (Blueprint $table) {
            $table->dropIndex('knowledge_chunks_ws_embedding_model');
            $table->dropColumn(['embedding', 'embedding_model']);
        });
    }
};
