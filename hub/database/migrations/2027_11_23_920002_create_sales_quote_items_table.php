<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los renglones de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.1). Cada uno lleva su copia del nombre y del precio: que
 * después cambie el catálogo no la toca.
 *
 * - `price` null: todavía no tiene precio, y así no se puede mandar. Cero es «sin costo».
 * - `discount`: un porcentaje o un valor que se le quita al renglón entero (`discount_type`).
 * - `tax_rate`: el impuesto de este renglón si no es el de la cotización; 0, no lleva.
 * - `optional` lo pone el negocio; `chosen`, si entra en el total: lo marca el negocio y lo decide el cliente al aceptar.
 * - `product_id` o `booking_service_id`: de dónde salió. `source_price`: cuánto valía ahí cuando se le puso el precio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_quote_items', function (Blueprint $table) {
            $table->char('id', 26)->primary();
            $table->char('workspace_id', 26);
            $table->char('quote_id', 26);
            $table->unsignedSmallInteger('position');
            $table->string('name', 200);
            $table->string('detail', 1000)->nullable();
            $table->string('unit', 20)->nullable();
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('price', 18, 2)->nullable();
            $table->string('discount_type', 10)->default('percent');
            $table->decimal('discount', 18, 2)->nullable();
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->boolean('optional')->default(false);
            $table->boolean('chosen')->default(false);
            $table->string('source', 10)->default('hand');
            $table->char('product_id', 26)->nullable();
            $table->char('booking_service_id', 26)->nullable();
            $table->decimal('source_price', 18, 2)->nullable();
            $table->timestamps();
            $table->index(['quote_id', 'position'], 'sales_quote_items_order');
            $table->index(['workspace_id', 'product_id'], 'sales_quote_items_product');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_quote_items');
    }
};
