<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los ajustes de una automatización también van a borrador (0.78.0, modelo-de-datos.md §5): el disparador, la meta, la
 * reentrada y las exclusiones que se cambian en una ya publicada esperan aquí hasta publicar. Vacío = los de `flows`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('flow_versions', function (Blueprint $table) {
            $table->json('settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('flow_versions', function (Blueprint $table) {
            $table->dropColumn('settings');
        });
    }
};
