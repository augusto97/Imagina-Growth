<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Al conectar una dirección nueva se pregunta si es una tienda que ya estaba (0.84.0, S37): `replaces_site_id` es la tienda
 * que cambió de dirección y `new_site` dice que es otra. Sin respuesta (un código de antes), los dos quedan vacíos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_connect_codes', function (Blueprint $table) {
            $table->char('replaces_site_id', 26)->nullable()->after('name');
            $table->boolean('new_site')->default(false)->after('replaces_site_id');
        });
    }

    public function down(): void
    {
        Schema::table('site_connect_codes', function (Blueprint $table) {
            $table->dropColumn(['replaces_site_id', 'new_site']);
        });
    }
};
