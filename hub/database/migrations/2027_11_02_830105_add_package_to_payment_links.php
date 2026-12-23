<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El paquete que paga un cobro (0.83.0, docs/diseno/paquetes-sesiones.md §3): una compra es un cobro como los demás, con enlace o pagado
 * en el negocio (`provider = manual`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->char('package_purchase_id', 26)->nullable();
            $table->index('package_purchase_id', 'payment_links_package_idx');
        });
    }

    public function down(): void
    {
        Schema::table('payment_links', function (Blueprint $table) {
            $table->dropIndex('payment_links_package_idx');
            $table->dropColumn('package_purchase_id');
        });
    }
};
