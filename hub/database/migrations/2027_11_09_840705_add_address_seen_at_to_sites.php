<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cambiar de dirección sin esperar a que alguien responda (0.84.0, docs/api-connector.md §4.3).
 *
 * - `sites.address_seen_at`: la última petición firmada desde la dirección confirmada. En los sitios que ya existían empieza
 *   hoy: antes no se sabía desde dónde enviaban.
 * - `sites.address_auto`: el cambio que se hizo solo y nadie ha confirmado (`{from, url, rest_url, reason, at}`).
 * - `site_addresses.no_auto`: el cambio automático a esa dirección se deshizo; desde ahí solo decide una persona.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->timestamp('address_seen_at')->nullable()->after('last_seen_at');
            $table->json('address_auto')->nullable()->after('address_seen_at');
        });
        Schema::table('site_addresses', function (Blueprint $table) {
            $table->boolean('no_auto')->default(false)->after('decided_by');
        });
        DB::table('sites')->whereNotNull('connected_at')->update(['address_seen_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('site_addresses', function (Blueprint $table) {
            $table->dropColumn('no_auto');
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['address_seen_at', 'address_auto']);
        });
    }
};
