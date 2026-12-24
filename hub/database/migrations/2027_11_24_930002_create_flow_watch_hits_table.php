<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Una vez por cada vez que pasa» (0.93.0, modelo-de-datos.md §5): por cada automatización y cada cosa (un chat, una cita), la última espera
 * con la que ya entró. Si vuelve a pasar lo mismo —el cliente escribe otra vez, la cita cambia de hora— es otra espera y vuelve a contar.
 *
 * - `since`: desde cuándo esperaba (o la fecha de la cita, en las que miran cuánto falta).
 * - `entered_at`: cuándo entró; vacío, no se ha podido y se vuelve a intentar.
 * - `tries`: cuántas veces falló con esa espera; a las cinco se deja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('flow_watch_hits', function (Blueprint $table) {
            $table->char('flow_id', 26);
            $table->char('thing_id', 26);
            $table->char('workspace_id', 26);
            $table->dateTime('since');
            $table->dateTime('entered_at')->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->primary(['flow_id', 'thing_id']);
            $table->index('workspace_id', 'flow_watch_hits_workspace');
            $table->index('entered_at', 'flow_watch_hits_entered');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_watch_hits');
    }
};
