<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué falta borrar en ClickHouse de una solicitud ya ejecutada (0.84.0, cumplimiento.md §9): los identificadores de la
 * persona, cifrados. Está lleno mientras la solicitud está en `erasing` y se vacía cuando el borrado termina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_requests', function (Blueprint $table) {
            $table->longText('erase_pending')->nullable();
            $table->index(['status', 'kind'], 'data_requests_status_kind_idx');
        });
    }

    public function down(): void
    {
        Schema::table('data_requests', function (Blueprint $table) {
            $table->dropIndex('data_requests_status_kind_idx');
            $table->dropColumn('erase_pending');
        });
    }
};
