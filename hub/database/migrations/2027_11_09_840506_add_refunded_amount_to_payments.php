<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.84.0 (modulos.md M11): devolver una parte de un cobro en la pasarela no se notaba. `payment_links.refunded_amount` es lo que se
 * devolvió a medias de uno que sigue pagado (`paid_amount` es lo que queda) y `appointments.refunded_amount`, lo de los pagos de esa
 * cita. Null: nada, o el cobro se devolvió completo (`status = refunded`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', fn (Blueprint $table) => $table->decimal('refunded_amount', 14, 2)->nullable()->after('received_amount'));
        Schema::table('appointments', fn (Blueprint $table) => $table->decimal('refunded_amount', 14, 2)->nullable()->after('balance_waived'));
    }

    public function down(): void
    {
        Schema::table('payment_links', fn (Blueprint $table) => $table->dropColumn('refunded_amount'));
        Schema::table('appointments', fn (Blueprint $table) => $table->dropColumn('refunded_amount'));
    }
};
