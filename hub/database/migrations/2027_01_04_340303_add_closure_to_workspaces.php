<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Cerrar este negocio» (0.34.0, revisión de módulos A14, modulos.md M01, cumplimiento.md §10): el dueño cierra el
 * espacio de trabajo (`status = closed`) y desde ese momento corren los plazos de la especificación: 30 días para
 * descargar sus datos o volver a abrirlo y el borrado completo a los 60 (`purge_at`, `igr:workspaces:purge-closed`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('status');
            $table->char('closed_by', 26)->nullable()->after('closed_at');
            $table->timestamp('purge_at')->nullable()->after('closed_by');
            $table->index(['status', 'purge_at']);
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropIndex(['status', 'purge_at']);
            $table->dropColumn(['closed_at', 'closed_by', 'purge_at']);
        });
    }
};
