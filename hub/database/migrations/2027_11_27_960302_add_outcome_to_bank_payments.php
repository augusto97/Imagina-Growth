<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Qué hizo confirmar un pago que avisó el banco (0.96.0): la venta quedó pagada, es una parte, ya estaba pagada o solo se anotó de quién es. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_payments', function (Blueprint $table) {
            $table->string('target_label', 160)->nullable()->after('target_id');   // «Pedido #1042», como se veía al confirmarlo
            $table->string('outcome', 10)->nullable()->after('record_id');
        });
    }

    public function down(): void
    {
        Schema::table('bank_payments', function (Blueprint $table) {
            $table->dropColumn(['target_label', 'outcome']);
        });
    }
};
