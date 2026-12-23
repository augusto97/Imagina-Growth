<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * De qué paquete salió una cita (0.83.0, docs/diseno/paquetes-sesiones.md §6.2): lleva `payment_status = package` y no suma dinero (la
 * venta ya contó al comprarlo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->char('package_purchase_id', 26)->nullable();
            $table->index(['package_purchase_id', 'starts_at'], 'appointments_package');
        });
    }

    public function down(): void
    {
        // La versión de antes no conoce ese estado: para ella es una cita que no se cobró al agendar.
        DB::table('appointments')->where('payment_status', 'package')->update(['payment_status' => null]);
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_package');
            $table->dropColumn('package_purchase_id');
        });
    }
};
