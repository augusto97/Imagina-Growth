<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El «ask» de Caddy (App\Support\Net\TlsAsk) busca cada nombre nuevo del TLS en `sites.tracking_domain`; sin índice,
 * cada handshake con un nombre al azar recorría la tabla entera (0.67.0, auditoría F4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->index('tracking_domain', 'sites_tracking_domain_index');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropIndex('sites_tracking_domain_index');
        });
    }
};
