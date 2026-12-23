<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 0.84.0 (modulos.md M18): sacar un lead de «Ganado» y devolverlo contaba la venta dos veces. `leads.last_win` recuerda la
 * venta con la que se había ganado mientras está fuera: `{at, left, order?}` (cuándo se ganó, cuándo lo sacaron y el pedido que
 * la pagó). Se borra al volver a ganarse.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->json('last_win')->nullable()->after('won_order_id'));
    }

    public function down(): void
    {
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('last_win'));
    }
};
