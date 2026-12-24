<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.92.0: «Traer mi embudo» desde otro programa (docs/diseno/venta-en-el-chat.md §8 y §10). Una importación guarda lo que se leyó
 * del archivo, lo que la persona decidió, por dónde va y lo que trajo; y cada fila, qué hizo, para no traer dos veces lo mismo y
 * para poder deshacerlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_imports', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('user_id', 26)->nullable();
            $table->string('source', 16);                       // kommo | hubspot | pipedrive | zoho | bitrix24 | clientify | sheet | other
            $table->string('filename', 255);
            $table->string('people_filename', 255)->nullable(); // el archivo de contactos, si se subió aparte
            $table->char('file_hash', 64);                      // para avisar si ese mismo archivo ya se había traído
            $table->string('path', 255)->nullable();            // cifrado en disco; se borra al terminar o a los 7 días
            $table->string('people_path', 255)->nullable();
            $table->string('status', 12)->default('draft');     // draft | checking | ready | queued | running | completed | failed | undoing | undone
            $table->longText('facts')->nullable();              // lo que se leyó: columnas, valores de cada etapa, responsable y motivo (cifrado)
            $table->longText('choices')->nullable();            // lo que decidió la persona (cifrado)
            $table->longText('preview')->nullable();            // el resumen y la muestra de «cómo queda» (cifrado)
            $table->json('totals')->nullable();
            $table->longText('errors')->nullable();             // las primeras filas con problemas (cifrado)
            $table->json('created_stages')->nullable();         // las etapas y los embudos que creó, para deshacerlos
            $table->json('undo')->nullable();                   // qué se quitó y qué se dejó, y por qué
            $table->unsignedInteger('cursor')->default(0);      // última fila guardada: va en la misma transacción que las filas
            $table->unsignedInteger('issue_parts')->default(0);
            $table->timestamp('started_at')->nullable();        // desde aquí lo que pase cuenta; lo del archivo queda antes
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('settled_at')->nullable();        // los grupos ya se calcularon con estas personas, sin avisar
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'file_hash']);
        });

        Schema::create('lead_import_rows', function (Blueprint $table) {
            $table->id();
            $table->char('workspace_id', 26);
            $table->char('lead_import_id', 26);
            $table->unsignedInteger('line');
            $table->char('ref', 64)->nullable();                // la venta en el otro programa (huella): no entra dos veces
            $table->string('outcome', 12);                      // created | completed | joined
            $table->char('contact_id', 26)->nullable();
            $table->char('lead_id', 26)->nullable();
            $table->boolean('new_contact')->default(false);
            $table->char('lead_mark', 64)->nullable();          // cómo quedó el lead: si cambia, alguien lo tocó
            $table->char('contact_mark', 64)->nullable();
            $table->text('filled')->nullable();                 // lo que completó en quien ya estaba (cifrado); se borra a los 7 días
            $table->string('undone', 16)->nullable();           // removed | restored o por qué se dejó
            $table->timestamp('created_at')->nullable();
            $table->unique(['lead_import_id', 'line']);
            $table->index(['workspace_id', 'ref']);
            $table->index(['workspace_id', 'contact_id']);
            $table->index(['workspace_id', 'lead_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_import_rows');
        Schema::dropIfExists('lead_imports');
    }
};
