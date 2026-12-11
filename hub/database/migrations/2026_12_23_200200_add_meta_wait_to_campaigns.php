<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campaña de WhatsApp que espera la aprobación de Meta (0.28.0, revisión de módulos M5): mientras espera,
 * `{since, by}`; si Meta rechaza la plantilla y la campaña vuelve a borrador, el motivo para decirlo en el asistente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->json('meta_wait')->nullable()->after('compliance_check');
        });
    }

    public function down(): void
    {
        Schema::table('campaigns', function (Blueprint $table): void {
            $table->dropColumn('meta_wait');
        });
    }
};
