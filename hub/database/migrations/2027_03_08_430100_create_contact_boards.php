<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Tableros con columnas propias (0.43.0, modulos.md M11): cada asesor arma su tablero (por ejemplo «Por llamar →
 * Enviado catálogo → Esperando pago → Despachado») y mueve a las personas de columna desde el tablero o desde el chat.
 * No es el embudo de leads: las columnas no son ganado ni perdido y no mueven dinero.
 *
 * `contact_boards` (`brd_`): el nombre, las columnas en orden (`columns`: `[{key, label, color}]`), si lo ve todo el
 * espacio de trabajo (`shared`) o solo quien lo creó, y quién lo creó (`created_by`, puede editarlo; también quien
 * administra la bandeja).
 *
 * `contact_board_cards` (`bcd_`): una persona en un tablero (una sola vez por tablero), su columna (`column_key`), su
 * lugar en la columna (`position`, de menor a mayor) y quién la agregó y la movió por última vez. Sin datos personales:
 * solo IDs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_boards', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->string('name', 60);
            $table->json('columns');                       // [{key, label, color}] en orden
            $table->boolean('shared')->default(true);      // false: solo quien lo creó
            $table->char('created_by', 26)->nullable();    // users.id
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::create('contact_board_cards', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('board_id', 26);
            $table->char('contact_id', 26);
            $table->string('column_key', 16);
            $table->integer('position')->default(0);
            $table->char('added_by', 26)->nullable();
            $table->char('moved_by', 26)->nullable();
            $table->timestamp('moved_at')->nullable();
            $table->timestamps();
            $table->unique(['board_id', 'contact_id']);
            $table->index(['workspace_id', 'contact_id']);
            $table->index(['board_id', 'column_key', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_board_cards');
        Schema::dropIfExists('contact_boards');
    }
};
