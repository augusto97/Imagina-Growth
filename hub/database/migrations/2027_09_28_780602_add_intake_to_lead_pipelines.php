<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Qué leads nuevos entran solos a un embudo propio (0.78.0, modulos.md M18): `lead_pipelines.intake` guarda
 * `{services: [], origins: []}` (`Services\Leads\Support\Pipelines::forNew`). Vacío, solo entran los que una persona pone
 * ahí, y lo que no coincide con ninguno va al principal, como antes. Sin datos personales.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_pipelines', function (Blueprint $table) {
            $table->json('intake')->nullable()->after('stage_rules');
        });
    }

    public function down(): void
    {
        Schema::table('lead_pipelines', function (Blueprint $table) {
            $table->dropColumn('intake');
        });
    }
};
