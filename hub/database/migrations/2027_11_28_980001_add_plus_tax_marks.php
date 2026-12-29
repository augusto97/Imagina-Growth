<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La marca «lleva IVA» (0.98.0) de los planes, los servicios, los paquetes y los productos: el precio se muestra con «+ IVA» al final y se cobra
 * igual. Empieza apagada para todos, menos los planes que se pagan: el dueño de la plataforma pidió que todos lo digan.
 */
return new class extends Migration
{
    private const TABLES = ['plans', 'booking_services', 'booking_packages', 'products'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->boolean('plus_tax')->default(false));
        }
        DB::table('plans')->where('price_usd', '>', 0)->update(['plus_tax' => true]);
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('plus_tax'));
        }
    }
};
