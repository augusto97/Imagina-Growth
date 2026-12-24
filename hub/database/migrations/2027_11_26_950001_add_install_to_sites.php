<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Una web se conecta con el plugin de WordPress o con una línea de código (0.95.0, docs/diseno/en-cualquier-web.md §7).
 *
 * - `install`: `plugin` o `script`. Qué puede cada una lo dice `SiteCapabilities`, y nadie más mira esta columna ni `platform`.
 * - `platform` suma `shopify`, `tiendanube`, `wix`, `webflow`, `squarespace` y `other`.
 * - `script_seen_at`: la última vez que se vio la línea funcionando en la web, por una visita o porque la app la buscó.
 * - `secret` puede ir vacía: con la línea nada se firma, así que no hay una clave que cuidar ni que alguien pueda robar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('install', 10)->default('plugin')->after('platform');
            $table->timestamp('script_seen_at')->nullable()->after('last_event_at');
            $table->text('secret')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn(['install', 'script_seen_at']));
    }
};
