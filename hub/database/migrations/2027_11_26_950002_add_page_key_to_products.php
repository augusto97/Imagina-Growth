<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La huella de la dirección de cada producto (0.95.0, docs/diseno/en-cualquier-web.md §4): con ella se sabe qué producto está mirando una persona en
 * una tienda sin nuestro plugin. La calcula `ProductPage::key` y la escribe quien lee el archivo de productos; los de WooCommerce no la necesitan,
 * porque el plugin ya dice el ID.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->char('page_key', 40)->nullable()->after('permalink');
            $table->index(['site_id', 'page_key'], 'products_page_key');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_page_key');
            $table->dropColumn('page_key');
        });
    }
};
