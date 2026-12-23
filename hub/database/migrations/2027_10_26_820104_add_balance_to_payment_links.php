<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El saldo de una cita y lo que se paga en el negocio (0.82.0, docs/diseno/anticipos-citas.md §5.3).
 *
 * - `balance_for`: la cita cuyo saldo cobra (`kind = balance`). No es `booking_id`, que es el pago que confirma la cita.
 * - `payment_account_id` acepta null: lo pagado en el negocio (`provider = manual`) no pasó por ninguna cuenta de cobros.
 * - `note`: la nota de quien lo registró, cifrada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->char('balance_for', 26)->nullable();
            $table->text('note')->nullable();
            $table->char('payment_account_id', 26)->nullable()->change();
            $table->index(['balance_for', 'status'], 'payment_links_balance_idx');
        });
    }

    public function down(): void
    {
        // Lo pagado en el negocio no tiene cuenta: con '' la fila sigue contando y la columna vuelve a ser obligatoria.
        DB::table('payment_links')->whereNull('payment_account_id')->update(['payment_account_id' => '']);
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex('payment_links_balance_idx');
            $table->dropColumn(['balance_for', 'note']);
            $table->char('payment_account_id', 26)->nullable(false)->change();
        });
    }
};
