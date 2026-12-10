<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plataforma → Marca: el nombre, las imágenes y los estilos del panel (una sola fila, id = 1). Sin fila o con todo
 * vacío, la plataforma se ve como de fábrica (Imagina Growth, iris, esquinas suaves, tema del sistema). Las imágenes
 * van en el disco privado `local` bajo `brand/` con el nombre que lleva el hash de su contenido; aquí solo el nombre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_branding', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('name', 60)->nullable();
            $table->string('logo_light', 64)->nullable();     // logo para fondo claro
            $table->string('logo_dark', 64)->nullable();      // logo para fondo oscuro
            $table->string('icon', 64)->nullable();           // ícono cuadrado (barra contraída y app instalada)
            $table->string('icon_192', 64)->nullable();       // el ícono en PNG para el manifiesto (de un PNG o WebP)
            $table->string('icon_512', 64)->nullable();
            $table->string('favicon', 64)->nullable();        // si no hay, sale del ícono o se genera
            $table->char('primary_color', 7)->nullable();     // #RRGGBB; null = el de fábrica
            $table->char('accent_color', 7)->nullable();
            $table->string('radius', 8)->default('soft');      // sharp | soft | round
            $table->string('default_theme', 8)->default('system'); // light | dark | system
            $table->char('updated_by', 26)->nullable();       // users.id
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_branding');
    }
};
