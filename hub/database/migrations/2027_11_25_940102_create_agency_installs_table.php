<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Qué tiene cada cliente de la agencia (0.94.0, docs/diseno/para-la-agencia.md §7): esta pieza vino de esta plantilla, en esta versión, y así
 * quedó. Con eso se sabe si alguien la cambió en el cliente antes de llevarle una mejora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_installs', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('account_id', 26);
            $table->char('template_id', 26);
            $table->char('workspace_id', 26);
            $table->string('unit', 80)->default('main');                // la pieza dentro de un kit: agent, flow:abandoned_cart, widget:popup
            $table->string('kind', 16);
            $table->string('piece_id', 40)->nullable();                 // null: la borraron en el cliente o quedó por agregar
            $table->unsignedInteger('version');
            $table->longText('delta')->nullable();                      // {parte: huella} de lo que quedó distinto de esa versión al llegar
            $table->longText('aliases')->nullable();                    // pasos de la agencia que ahí llevan otro número: ese ya era de uno suyo
            $table->longText('names')->nullable();                      // cómo se llamaba y dónde estaba el negocio al llegar: si cambia, su pieza no cambió
            $table->timestamp('detached_at')->nullable();               // «Que siga por su lado»
            $table->char('stamp', 40)->nullable();                      // sello barato de la pieza: si no cambió, no se vuelve a comparar
            $table->boolean('changed')->nullable();                     // la cambiaron en el cliente
            $table->longText('uses')->nullable();                       // los mensajes y grupos que usa, para el sello
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
            $table->unique(['template_id', 'workspace_id', 'unit']);
            $table->index(['workspace_id', 'kind', 'piece_id']);
            $table->index('account_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_installs');
    }
};
