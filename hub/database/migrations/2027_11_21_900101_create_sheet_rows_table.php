<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cada registro que se guarda en una hoja (0.90.0, docs/diseno/conexiones-abiertas.md §2.2 y §9). Es la cola: lo pendiente se sabe
 * aunque el proceso se corte. No guarda ningún dato de la persona: de quién es, y la huella de lo último que se escribió.
 *
 * - `state`: `new` nunca se ha escrito; `sending` se mandó y no se sabe si quedó (se busca por su código antes de repetirlo);
 *   `written` está en la hoja; `gone` la persona borró la fila y no vuelve.
 * - `rev` sube con cada cambio: lo que cambió mientras se escribía queda pendiente otra vez.
 * - `erase`: hay que vaciar la fila, aunque la hoja esté en pausa: `deleted`, el registro ya no existe; `merged`, ese contacto se unió con
 *   otro (se queda marcado por si se deshace); `person`, el registro queda y la persona no.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_rows', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('link_id', 26);
            $table->string('record', 12);                          // lead | order | charge | appointment | contact | submission | landing | widget | ad
            $table->string('record_id', 26);
            $table->char('contact_id', 26)->nullable();
            $table->string('state', 8)->default('new');
            $table->boolean('pending')->default(true);
            $table->boolean('old')->default(false);                // de «Traer también lo anterior»: va después de lo nuevo
            $table->string('erase', 8)->nullable();
            $table->unsignedInteger('rev')->default(1);
            $table->char('hash', 32)->nullable();
            $table->char('claim', 16)->nullable();                 // qué proceso la mandó
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('written_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['link_id', 'record_id'], 'sheet_rows_link_record');
            $table->index(['link_id', 'pending', 'old', 'id'], 'sheet_rows_queue');
            $table->index(['workspace_id', 'contact_id'], 'sheet_rows_ws_contact');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_rows');
    }
};
