<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La última entrega y el último error de cada envío de una cuenta de anuncios (0.77.0, modelo-de-datos.md §7): Google
 * manda a Analytics y a Google Ads por separado, y con un solo `last_error` lo que llegaba bien a uno borraba el error
 * del otro. Las cuentas que ya estaban empiezan vacías y se llenan con su siguiente envío.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ad_destinations', function (Blueprint $table) {
            $table->json('deliveries')->nullable()->after('last_delivered_at'); // {envío: {delivered_at, error, error_at}}
        });
    }

    public function down(): void
    {
        Schema::table('ad_destinations', function (Blueprint $table) {
            $table->dropColumn('deliveries');
        });
    }
};
