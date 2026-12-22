<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * De qué está hecho y para qué sirve un producto (0.80.0, eventos v22): lo lee y lo busca el agente con IA. Texto y no JSON:
 * `LIKE` sobre JSON distingue tildes. Las columnas nuevas y nulas se agregan al instante, también en catálogos grandes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->text('short_description')->nullable();
            $table->text('description')->nullable();
            $table->text('specs')->nullable();
            $table->text('tags')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['short_description', 'description', 'specs', 'tags']);
        });
    }
};
