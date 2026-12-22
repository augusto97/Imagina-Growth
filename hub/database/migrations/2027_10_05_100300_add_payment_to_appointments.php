<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El pago de una cita (0.79.0, docs/diseno/acciones-chat-citas-pago.md §7.2 y §10). `payment_status` null: el servicio
 * no se cobra antes (todas las de hoy); `waived`, `paid`, `refund_due` o `refunded`. `price` y `currency` son lo que
 * valía cuando se agendó: el precio del servicio puede cambiar después.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->string('payment_status', 12)->nullable();
            $table->decimal('price', 18, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->char('payment_link_id', 26)->nullable();
            $table->index(['workspace_id', 'payment_status'], 'appointments_payment');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_payment');
            $table->dropColumn(['payment_status', 'price', 'currency', 'payment_link_id']);
        });
    }
};
