<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.85.0 (docs/diseno/anticipos-citas.md §5.4): al cancelar una cita pagada, el equipo puede acordar que devuelve solo una parte y quedarse
 * con lo demás, por ejemplo una penalidad. `refund_agreed` es cuánto se le devuelve en total, contando lo que ya se le hubiera devuelto; null:
 * todo lo que pagó. Las que ya estaban por devolver siguen igual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->decimal('refund_agreed', 14, 2)->nullable()->after('refunded_amount'));
    }

    public function down(): void
    {
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('refund_agreed'));
    }
};
