<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que alguien del equipo mandó desde el editor y todavía se puede deshacer (0.88.0, docs/diseno/equipo-en-orden.md §8,
 * `Actions\HeldSends`): una fila por clic en «Enviar», con el texto y los archivos de ese clic en orden. La guarda el hub y no el
 * navegador, para que salga aunque se cierre la pestaña. `status`: held → releasing (con `locked_until`, el alquiler de quien la
 * suelta) → sent, o undone; `failed` si no pudo salir. Vive un día más después de salir o deshacerse: así un pedido que llega
 * tarde o repetido no la manda otra vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_held_sends', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('conversation_id', 26);
            $table->char('user_id', 26);                    // quien lo escribió: solo esa persona lo puede deshacer
            $table->char('client_id', 36);                  // lo pone la pantalla: repetir el pedido no lo guarda dos veces
            $table->mediumText('items')->nullable();        // cifrado: lo que falta por salir, en orden; vacío cuando ya salió
            $table->boolean('keep_ai')->default(false);
            $table->string('status', 12)->default('held');
            $table->timestamp('clicked_at', 3)->nullable(); // la hora del clic: el orden del chat y el tiempo de respuesta
            $table->timestamp('release_at', 3)->nullable(); // cuándo lo suelta la pantalla; si no, el hub unos segundos después
            $table->timestamp('locked_until', 3)->nullable();
            $table->text('problem')->nullable();            // cifrado: por qué no salió, en palabras
            $table->timestamps();
            $table->unique(['workspace_id', 'client_id'], 'inbox_held_once');
            $table->index(['workspace_id', 'conversation_id', 'status'], 'inbox_held_ws_conv_status_idx');
            $table->index(['status', 'release_at'], 'inbox_held_status_release_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_held_sends');
    }
};
