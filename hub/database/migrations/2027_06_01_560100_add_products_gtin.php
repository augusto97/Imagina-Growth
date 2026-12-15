<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * GTIN en el catálogo (0.56.0, contrato de eventos v15, eventos.md §4.3).
 *
 * `products.gtin`: el GTIN, EAN o UPC que manda el plugin 0.1.19 en `catalog.product_upserted` (solo dígitos, 8 a 14).
 * Lo usa el feed de reseñas para Google Shopping (modulos.md M15) para emparejar cada reseña con su producto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('gtin', 14)->nullable()->after('brand');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('gtin');
        });
    }
};
