<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que cada cupón rebajó de verdad en el pedido (0.75.0): código en mayúsculas => monto, en la moneda del pedido. Un
 * cupón de saldo puede rebajar menos de lo que vale (no cubre el envío): al pagarse se cobra solo lo que se usó y el
 * resto vuelve al saldo del cliente. Vacío en los pedidos de antes y en los de un plugin sin actualizar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Al final de la tabla para que MariaDB la agregue al instante, también con millones de pedidos.
            $table->json('coupon_discounts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('coupon_discounts');
        });
    }
};
