<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 0.85.0 (docs/diseno/anticipos-citas.md §5.3, modulos.md M18): un anticipo suma en las ventas solo lo que ya pagaron.
 * `leads.won_by_payment` dice que al lead lo ganó un pago: en las ventas cuenta cada pago en su fecha, y no el valor completo del
 * lead el día del primero. El que ganó el equipo a mano sigue contando con su valor.
 *
 * Los que ya se habían ganado así quedan marcados: el primer pago entró antes de ganarlo o en ese mismo momento (la pasarela pone
 * la hora del pago y el lead se gana al recibir su aviso; se dejan dos minutos por si los relojes no van iguales).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('leads', 'won_by_payment')) {
            Schema::table('leads', fn (Blueprint $table) => $table->boolean('won_by_payment')->default(false)->after('won_order_id'));
        }
        DB::statement(<<<'SQL'
            UPDATE leads l
            JOIN (SELECT workspace_id, lead_id, MIN(paid_at) AS first_paid FROM payment_links
                  WHERE status = 'paid' AND counts_in = 'lead' AND lead_id IS NOT NULL GROUP BY workspace_id, lead_id) p
              ON p.workspace_id = l.workspace_id AND p.lead_id = l.id
            SET l.won_by_payment = 1, l.updated_at = l.updated_at
            WHERE l.won_at IS NOT NULL AND l.won_order_id IS NULL AND p.first_paid <= l.won_at + INTERVAL 2 MINUTE
            SQL);
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('won_by_payment'));
    }
};
