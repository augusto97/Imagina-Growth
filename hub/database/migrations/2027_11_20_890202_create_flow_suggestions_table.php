<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La mejora de la semana de las automatizaciones (0.89.0, docs/diseno/se-mantiene-solo.md §4; modelo-de-datos.md §5): una por negocio y semana
 * (`week`, su lunes). `base_version_id` es la versión sobre la que se pensó: si ya no es la que envía, la propuesta no vale. `change` trae el
 * recorrido como quedaría, lo que es nuevo, cambió o se quitó y los mensajes por crear; `facts`, las cifras de donde salió, nunca datos de
 * personas. `applied_at` es el momento desde el que se compara, y `result`, cómo le fue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_suggestions', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('flow_id', 26);
            $table->string('rule', 24);
            $table->date('week');
            $table->string('status', 12);
            $table->char('base_version_id', 26);
            $table->char('applied_version_id', 26)->nullable();
            $table->json('change');
            $table->json('facts')->nullable();
            $table->decimal('score', 12, 2)->default(0);
            $table->string('problem', 500)->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->char('decided_by', 26)->nullable();
            $table->json('result')->nullable();
            $table->timestamp('result_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'week']);
            $table->index(['workspace_id', 'status']);
            $table->index(['flow_id', 'rule']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_suggestions');
    }
};
