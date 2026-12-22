<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los leads de anuncios que Meta no entregó y se trajeron después (0.80.0): `recovered` en cada uno, y en la página
 * `checked_at`, hasta cuándo se revisó que no faltara ninguno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_ad_leads', function (Blueprint $table) {
            $table->boolean('recovered')->default(false);
        });
        Schema::table('lead_ad_sources', function (Blueprint $table) {
            $table->timestamp('checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_ad_leads', fn (Blueprint $table) => $table->dropColumn('recovered'));
        Schema::table('lead_ad_sources', fn (Blueprint $table) => $table->dropColumn('checked_at'));
    }
};
