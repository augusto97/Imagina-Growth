<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una hoja de Google en uso (0.90.0, docs/diseno/conexiones-abiertas.md §2 y §9). `use`:
 *
 * - `export`: «Guardar en una hoja» (`subject`: qué se guarda; `subject_id`, el formulario si es uno).
 * - `lookup`: el agente busca en ella. `append`: el agente anota en ella.
 *
 * La pestaña va por su número (`tab_id`), que no cambia aunque la persona le cambie el nombre; `file_name` y `tab_name` son para
 * mostrar. `columns` es una lista de `{title, key, …}`: el título que tiene la columna en la hoja y qué va en ella. La clave de la
 * cuenta de Google vive en `oauth_connections` (`subject = sheets`), nunca aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_links', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('use', 8);                              // export | lookup | append
            $table->string('subject', 24)->nullable();             // export: leads, sales, appointments, charges, contacts, form
            $table->char('subject_id', 26)->nullable();
            $table->string('file_id', 128);
            $table->string('file_name', 200);
            $table->unsignedBigInteger('tab_id');
            $table->string('tab_name', 100);
            $table->json('columns');
            $table->json('options')->nullable();                   // filtros y lo propio de cada uso
            $table->string('status', 8)->default('on');            // on | off | broken
            $table->string('problem', 16)->nullable();             // SheetsError::REASONS o column_missing
            $table->string('problem_detail', 200)->nullable();     // p. ej. el título de la columna que falta
            $table->timestamp('problem_at')->nullable();
            $table->timestamp('used_at')->nullable();              // última vez que se escribió o se leyó
            $table->char('created_by', 26)->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'use', 'status'], 'sheet_links_ws_use');
            $table->index(['workspace_id', 'file_id'], 'sheet_links_ws_file');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_links');
    }
};
