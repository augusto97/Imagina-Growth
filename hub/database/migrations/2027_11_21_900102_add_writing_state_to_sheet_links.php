<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo va cada hoja de «Guardar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.2). Estas columnas las escribe el proceso que
 * guarda; `columns` y `options`, la persona desde la pantalla: así ninguno pisa al otro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sheet_links', function (Blueprint $table) {
            $table->json('layout')->nullable()->after('options');              // dónde estaba cada columna la última vez y si le cambiaron el título
            $table->timestamp('since')->nullable()->after('layout');           // desde qué fecha entra un registro
            $table->timestamp('filled_at')->nullable()->after('since');        // null: falta poner en la cola lo que ya existía
            $table->timestamp('next_at')->nullable()->after('filled_at');      // no intentar antes
            $table->unsignedTinyInteger('tries')->default(0)->after('next_at');
            $table->timestamp('swept_at')->nullable()->after('tries');         // último repaso de lo que cambió sin avisar
            $table->index(['use', 'status', 'next_at'], 'sheet_links_due');
        });
    }

    public function down(): void
    {
        Schema::table('sheet_links', function (Blueprint $table) {
            $table->dropIndex('sheet_links_due');
            $table->dropColumn(['layout', 'since', 'filled_at', 'next_at', 'tries', 'swept_at']);
        });
    }
};
