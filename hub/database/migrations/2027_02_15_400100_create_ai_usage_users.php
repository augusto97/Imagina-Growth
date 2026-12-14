<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.40.0 «Consumo»: el gasto de la IA por persona (inteligencia.md §6.1, modulos.md M21). `ai_usage` sigue siendo el
 * total por día, función y modelo; aquí va solo la parte que pidió una persona con la sesión abierta. Lo automático
 * (el agente, los trabajos de la noche) es el total menos la suma de las personas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_usage_users', function (Blueprint $table) {
            $table->char('workspace_id', 26);
            $table->date('date');
            $table->char('user_id', 26);
            $table->string('feature', 32);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('tokens_in')->default(0);
            $table->unsignedBigInteger('tokens_out')->default(0);
            $table->unsignedBigInteger('cache_read')->default(0);
            $table->unsignedBigInteger('cache_write')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->primary(['workspace_id', 'date', 'user_id', 'feature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_users');
    }
};
