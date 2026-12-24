<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * En qué anda cada persona que atiende la bandeja (0.88.0, docs/diseno/equipo-en-orden.md §6, `Support\TeamStatus`): una fila
 * por persona y negocio que se **reemplaza** con cada cambio. No hay historial ni se guarda cuánto duró una pausa. Sin fila,
 * manda el latido de la app, como siempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_statuses', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('user_id', 26);
            $table->string('status', 16);                   // available | pause | lunch | meeting | off | absent
            $table->timestamp('back_at')->nullable();       // a qué hora dijo que volvía (pause, lunch y meeting)
            $table->char('set_by', 26)->nullable();         // ella, alguien que administra o null (la app: «Ausente»)
            $table->timestamp('since')->nullable();         // desde cuándo vale lo de ahora; se pisa con cada cambio
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id'], 'inbox_statuses_person');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_statuses');
    }
};
