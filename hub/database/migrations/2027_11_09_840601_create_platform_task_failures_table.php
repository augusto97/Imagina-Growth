<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Las tareas programadas que fallan vuelta tras vuelta (0.84.0, docs/despliegue.md §6): enteras (`workspace_id` vacío) o en un
 * negocio. Es de la plataforma: la escribe `TaskFailures` y solo la lee Plataforma → Instalación. Una fila por tarea y negocio,
 * que se borra cuando la tarea sale bien. Nunca guarda el mensaje del error: puede traer datos de personas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_task_failures', function (Blueprint $table) {
            $table->id();
            $table->string('task', 64);
            $table->char('workspace_id', 26)->default('');
            $table->string('label', 160);
            $table->unsignedInteger('failures')->default(1);
            $table->timestamp('since');
            $table->timestamp('last_at');
            $table->string('error', 160);
            $table->timestamp('notified_at')->nullable();
            $table->unique(['task', 'workspace_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_task_failures');
    }
};
