<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que falta de una cita que se reservó con un anticipo (0.82.0, docs/diseno/anticipos-citas.md §5.2 y §5.3). `price` sigue
 * siendo lo que se pagó para reservar. Las tres del saldo las escribe solo `BalanceBook`.
 *
 * - `total`: el precio completo; null si no hubo anticipo (todas las de antes).
 * - `balance_due`: lo que falta por cobrar. `balance_paid`: lo que ya se pagó del saldo.
 * - `balance_waived`: lo que el negocio decidió no cobrar. Va aparte porque el saldo se recalcula desde los pagos: sin
 *   esta columna, el siguiente cálculo lo volvería a cobrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->decimal('total', 18, 2)->nullable();
            $table->decimal('balance_due', 18, 2)->default(0);
            $table->decimal('balance_paid', 18, 2)->default(0);
            $table->decimal('balance_waived', 18, 2)->default(0);
            $table->index(['workspace_id', 'balance_due'], 'appointments_balance');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_balance');
            $table->dropColumn(['total', 'balance_due', 'balance_paid', 'balance_waived']);
        });
    }
};
