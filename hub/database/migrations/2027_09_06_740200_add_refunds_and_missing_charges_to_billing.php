<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Lo que faltaba saber de los cobros en línea (0.74.1, modulos.md M21): cuánto se ha devuelto de un pago (una devolución de
 * una parte lo deja aprobado), por qué se rechazó y desde cuándo una suscripción activa no trae el cobro que le tocaba.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->decimal('refunded_amount', 14, 2)->default(0)->after('amount');
            $table->string('detail', 64)->nullable()->after('method'); // el código del rechazo, como lo da la pasarela
            $table->index(['provider', 'payment_id']);
        });
        Schema::table('billing_subscriptions', function (Blueprint $table) {
            $table->timestamp('missing_since')->nullable()->after('retrying');
        });
    }

    public function down(): void
    {
        Schema::table('billing_payments', function (Blueprint $table) {
            $table->dropIndex(['provider', 'payment_id']);
            $table->dropColumn(['refunded_amount', 'detail']);
        });
        Schema::table('billing_subscriptions', function (Blueprint $table) {
            $table->dropColumn('missing_since');
        });
    }
};
