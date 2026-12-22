<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Solo quienes lo cumplan desde ahora» en una automatización por umbral (0.78.0, modelo-de-datos.md §5): quienes ya lo
 * cumplían al activarla. No entran mientras lo sigan cumpliendo; si dejan de cumplirlo, salen de aquí y vuelven a contar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_threshold_skips', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('flow_id', 26);
            $table->char('contact_id', 26);
            $table->unique(['flow_id', 'contact_id']);
            $table->index(['workspace_id', 'contact_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_threshold_skips');
    }
};
