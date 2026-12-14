<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.42.0 (rendimiento, trabajos de fondo): `orders.attribution_attempted_at` es la última vez que `OrderAttributor`
 * calculó los canales del pedido. `igr:attribution:backfill` (cada noche) ya no vuelve a intentar, noche tras noche, los
 * pedidos sin canal que ya se intentaron: solo los que nunca se intentaron (los importados) y los de los últimos
 * `AttributionBackfillCommand::RETRY_DAYS` días, por si los datos del navegador llegaron tarde. El índice sirve a esa
 * consulta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('attribution_attempted_at', 3)->nullable()->after('wc_attribution');
            $table->index(['workspace_id', 'channel_last', 'attribution_attempted_at'], 'orders_ws_attribution_pending');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_ws_attribution_pending');
            $table->dropColumn('attribution_attempted_at');
        });
    }
};
