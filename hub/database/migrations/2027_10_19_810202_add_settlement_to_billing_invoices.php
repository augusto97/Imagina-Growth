<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.81.0 (modulos.md M21): quién marcó a mano una factura como pagada o anulada, cuándo y con qué medio. Con eso se puede
 * deshacer; lo que cobró una pasarela no lleva nada aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_invoices', function (Blueprint $table) {
            $table->string('paid_method', 16)->nullable()->after('paid_at'); // transfer | cash | card | other
            $table->char('settled_by', 26)->nullable()->after('paid_method');
            $table->timestamp('settled_at')->nullable()->after('settled_by');
        });
    }

    public function down(): void
    {
        Schema::table('billing_invoices', fn (Blueprint $table) => $table->dropColumn(['paid_method', 'settled_by', 'settled_at']));
    }
};
