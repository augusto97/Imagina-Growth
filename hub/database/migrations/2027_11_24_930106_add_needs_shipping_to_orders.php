<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Si el pedido se le lleva al cliente (0.93.0, docs/diseno/reglas-y-ritmo.md §2.1). Lo escribe `OrderProjector` con el método de envío de la
 * tienda: un curso, un servicio o lo que recogen en el local no «sale». Vacío si todavía no se sabe; de los de antes, solo se sabe el de los
 * que pagaron el envío, y basta con los últimos: los viejos ya no cuentan para nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('needs_shipping')->nullable()->after('is_cod');
            // Los que faltan por salir son unos pocos entre miles entregados: con 60.000 pedidos, buscarlos baja de 250 a 60 ms.
            $table->index(['workspace_id', 'needs_shipping', 'status', 'created_at'], 'orders_to_ship');
        });
        DB::table('orders')->where('created_at', '>=', now()->subDays(130))->where('shipping', '>', 0)->update(['needs_shipping' => true]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_to_ship');
            $table->dropColumn('needs_shipping');
        });
    }
};
